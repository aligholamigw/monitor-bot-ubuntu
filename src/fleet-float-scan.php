<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-float-verification.php';

final class FleetFloatScan
{
    use FleetFloatVerification;
    public const ACCOUNT_LIMIT=100;
    private const MANUAL_PROBE_TTL=300;
    private const RETEST_DELAY=3600;
    private const WINDOW_SECONDS=3600;
    public const LIVE_SLOTS=['floating_active','floating_active_2'];
    public const CHECKS=['upload'];
    public const AVAILABLE_CHECKS=['upload','download','jitter'];
    private const CANDIDATE_FIELDS=['stage','next','deadline','resume','error','fid','ip','name','ticket',
        'digest','answer','testedAt','readyName','evidence','createdAt','detail','skippedAt','priorTestedAt','testRoute',
        'networks','monitorNetworks','metrics','probes','manualApprovedAt','retest',
        'node','nodeName','entry','identity','directOnly','provisionedSid'];
    private ?string $lane=null;

    public function __construct(private FleetStore $db,private FleetApi $api,private ?AutomationPause $automation=null) {}

    public static function checks(mixed $checks): array
    {
        if ($checks===null) { return self::CHECKS; }
        ensureFleet(is_array($checks) && array_is_list($checks) && count($checks)>=1 && count($checks)<=3
            && !array_filter($checks,static fn($check)=>!in_array($check,self::AVAILABLE_CHECKS,true)),
            'حداقل یکی از تست‌های آپلود، دانلود یا جیتر را انتخاب کنید.');
        return array_values(array_intersect(self::AVAILABLE_CHECKS,$checks));
    }

    public static function isTemporary(string $name): bool
    {
        return preg_match('/^mbscan-[a-f0-9]{24}$/D',$name)===1;
    }

    public static function automaticTestHost(array $node): bool
    {
        return empty($node['edge']);
    }

    public function view(int $offset=0,array $live=[],array $inventory=[],?array $quality=null): array
    {
        $run=$this->db->get('float-scan');
        $batch=$run['batch']??null;
        $scope=$batch!==null?"json_extract(payload,'$.batch')=?":'fid=?';
        $key=$batch??($run['fid']??0);
        $total=(int)$this->db->sql("SELECT COUNT(*) FROM float_scan_results WHERE $scope",[$key])->fetchColumn();
        $offset=max(0,min($offset,max(0,intdiv($total-1,20)*20)));
        $results=$this->db->sql("SELECT payload FROM float_scan_results WHERE $scope ORDER BY at DESC,fid DESC LIMIT 20 OFFSET ?",
            [$key,$offset])->fetchAll();
        $current=[];
        $candidates=$run['lanes']??[$run];
        foreach ($candidates as $candidate) {
            if (!in_array($candidate['stage']??null,['creating','unassigned-new','assigning','live','detaching','hold'],true)
                || (isset($run['endReason']) && !isset($candidate['name']))) { continue; }
            $row=array_intersect_key($candidate,array_flip(['fid','stage','ip','answer','createdAt','error','networks','monitorNetworks','retest','nodeName']));
            foreach (['active',...self::LIVE_SLOTS] as $slot) {
                $active=$live[$slot]??[];
                if (($active['purpose']??null)==='floating' && $active['ticket']===($candidate['ticket']??null)
                    && $active['fid']===($candidate['fid']??null)) {
                    $row+=['testRoute'=>empty($active['backup'])?'primary':'backup','testPhase'=>$active['phase']??null];
                    break;
                }
            }
            $current[]=$row;
        }
        $visibleStage=$run['stage']??null;
        if (in_array('hold',array_column($current,'stage'),true)) { $visibleStage='hold'; }
        $routes=[];
        foreach (['primary'=>$live,'backup'=>$live['backup']??[]] as $name=>$state) {
            if (empty($state['observed_at'])) { continue; }
            $routes[$name]=array_intersect_key($state,array_flip(['observed_at','observed_used','capacity','limit','scan_ceiling']));
            $routes[$name]['observed_used']=max($routes[$name]['observed_used']??0,
                count(array_filter($state['history']??[],static fn($at)=>$at>time()-3600)));
        }
        $visible=array_intersect_key($run,array_flip(['stage','nodeName','loc','remaining','total','done','next','error','batch',
            'retest','goal','green','red','review','unknown','skipped','budget','built','endReason','published','deleted',
            'windowEnds','stopRequested','finishRequested','checks','retestFiltered']));
        if ($visibleStage!==null) { $visible['stage']=$visibleStage; }
        $visible['canContinue']=self::canContinue($run);
        $visible['canArchive']=self::canArchive($run);
        $visible['continueFreshWindow']=$visible['canContinue'] && self::nearEnd($run,time());
        $requests=$this->db->get('float-scan-requests');
        $verification=$this->verificationView();
        $leftovers=$batch!==null && !empty($run['endReason'])?count($this->leftovers($run)):0;
        $visible['awaitingReview']=$leftovers>0;
        $visible['canFinish']=$this->canFinish($run) && !$this->hasBatchRequests($run,$requests+$verification);
        $deleting=$this->db->get('float-free-deletes');
        $busy=$run && $run['stage']!=='done'?array_column($candidates,'fid'):[];
        $results=array_map(function (array $row) use ($requests,$busy,$deleting,$run): array {
            $item=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            if (isset($requests[$item['fid']])) {
                $item['request']=$requests[$item['fid']]['kind'];
                $item['requestError']=$requests[$item['fid']]['error']??null;
            }
            $item['busy']=in_array($item['fid'],$busy,true);
            if (isset($deleting[$item['fid']]) || (($run['stage']??null)==='batch-deleting' && ($run['fid']??null)===$item['fid'])) {
                $item['request']='delete';
            }
            $item['canApprove']=self::canApprove($item);
            $item['canRetest']=self::canRetest($item,time());
            return $item;
        },$results);
        return ['run'=>$visible,'current'=>$current,'verification'=>$verification,
            'quality'=>$quality??self::quality($this->db,$inventory),'testHistory'=>self::testHistory($this->db,$inventory,true),
            'results'=>$results,'freeDeletable'=>$this->freeDeletable($inventory,$run,$requests+$deleting+self::verificationInbox($this->db)),
            'freeDeleting'=>array_keys($deleting),
            'offset'=>$offset,'total'=>$total,'routes'=>$routes,'queued'=>count($requests)];
    }

    private function save(array $run): void
    {
        if ($this->verification) {
            $this->db->set($this->verification,$run);
            return;
        }
        if ($this->lane!==null) {
            $batch=$this->db->get('float-scan');
            $batch['lanes'][$this->lane]=array_intersect_key($run,array_flip(self::CANDIDATE_FIELDS));
            $run=$batch;
        }
        $this->db->set('float-scan',$run);
    }

    private static function identity(array $node): array
    {
        return [$node['serverId'],$node['dns'],$node['hostKey'],$node['port'],$node['name'],$node['iface']];
    }

    private function node(array $run): array
    {
        $manual=self::manualHetznerNode($this->db,$run);
        if ($manual) {
            foreach ($this->api->cfg['nodes'] as $id=>$node) {
                if ($node['serverId']!==$manual['serverId']) { continue; }
                ensureFleet(!$this->db->get('job:'.$id) && !$this->db->get('reboot:'.$id)
                    && empty($this->db->get('pg:'.$id)['job']),'سرور تست عملیات ناتمام دارد.');
            }
            return $manual;
        }
        $node=$this->api->cfg['nodes'][$run['node']]??null;
        ensureFleet($node && self::identity($node)===$run['identity'] && (!empty($run['inPlace']) || $node['user']==='root')
            && !$this->db->get('job:'.$run['node']) && !$this->db->get('reboot:'.$run['node']),
            'سرور تست تغییر کرده یا عملیات دیگری دارد.');
        return $node;
    }

    private static function source(FleetStore $db,array $run,int $now): ?array
    {
        if (isset($run['manualPrimary']) && self::manualTarget($run)) {
            $entry=self::catalogEntry($db,$run['entry']);
            return $entry && hash('sha256',$entry['source'])===($run['manualSourceDigest']??null)?$entry:null;
        }
        $cfg=$db->settings();
        $node=$cfg['nodes'][$run['node']]??null;
        if (!$node || self::identity($node)!==$run['identity']) { return null; }
        // Older queued runs may lack directOnly. In-place checks and named targets are explicit.
        $directOnly=$run['directOnly']??(!empty($run['retest']) && empty($run['testNode']) && empty($run['inPlace']));
        if ($directOnly && !self::automaticTestHost($node)) { return null; }
        $link=['node'=>$run['node'],'entry'=>$run['entry'],'sid'=>$node['serverId'],'dns'=>$node['dns'],
            'hostPin'=>hash('sha256',$node['hostKey'])];
        $state=$db->get('state:'.$run['node']);
        if (!empty($run['inPlace'])) { $state['ip']=$run['recordIp']; }
        $manual=self::manualTarget($run);
        if ($manual && !empty($db->get('pg:'.$run['node'])['job'])) { return null; }
        $matched=(new FleetReview($db,new FleetApi($cfg,$db->base)))
            ->matched($link,$node,$state,$now,empty($run['inPlace']),$manual);
        $digest=$run['manualSourceDigest']??$run['manualCheck'][1]??null;
        if ($manual && $digest!==null && (!$matched || hash('sha256',$matched['source'])!==$digest)) { return null; }
        return $matched;
    }

    private static function manualTarget(array $run): bool
    {
        return isset($run['manualSelection']) && $run['manualSelection']===[$run['node'],$run['entry']];
    }

    private static function catalogEntry(FleetStore $db,string $id): ?array
    {
        $catalog=new FleetCatalog($db);
        return $catalog->read('p1')['entries'][$id]??$catalog->read('p2')['entries'][$id]??null;
    }

    private static function manualHetznerNode(FleetStore $db,array $run): ?array
    {
        if (!isset($run['manualPrimary'])) { return null; }
        $sealed=$db->get('float-scan-ssh:'.$run['batch'],null);
        ensureFleet(is_string($sealed),'دسترسی SSH این دور در دسترس نیست.');
        $node=$db->openSecret($sealed);
        ensureFleet(self::identity($node)===$run['identity'],'مشخصات SSH این دور تغییر کرده است.');
        return $node;
    }

    private function hetznerTarget(string $id,string $entry,string $zone,array $inventory,array $ssh): array
    {
        $sid=(int)substr($id,3);
        $server=array_column($inventory['servers'],null,'id')[$sid]??[];
        ensureFleet(($server['status']??null)==='running' && App::publicIPv4($server['ip']??'')
            && $zone!=='' && ($server['zone']??null)===$zone,'سرور روشن با IPv4 اصلی و لوکیشن هم‌منطقه لازم است.');
        $item=self::catalogEntry($this->db,$entry);
        ensureFleet($item!==null,'کانفیگ انتخابی در اشتراک ذخیره‌شده پیدا نشد.');
        VlessTemplate::source($item['source'],$server['ip'],'scan-probe');
        $node=[];
        foreach ($this->api->cfg['nodes'] as $key=>$configured) {
            if ($configured['serverId']!==$sid) { continue; }
            ensureFleet(!$this->db->get('job:'.$key) && !$this->db->get('reboot:'.$key)
                && empty($this->db->get('pg:'.$key)['job']),'سرور تست عملیات ناتمام دارد.');
            if (self::hasScanSsh($configured) && empty($ssh['override'])) {
                $node=array_intersect_key($configured,array_flip(['hostKey','port','iface','auth','password']));
            }
            break;
        }
        if (!$node) {
            $auth=$ssh['auth']??'key';
            ensureFleet(in_array($auth,['key','password'],true),'نوع دسترسی SSH معتبر نیست.');
            $pin=implode(' ',array_slice(preg_split('/\s+/',trim((string)($ssh['hostKey']??''))),0,2));
            $node=['hostKey'=>$pin,'port'=>filter_var($ssh['port']??22,FILTER_VALIDATE_INT),
                'iface'=>trim((string)($ssh['iface']??'eth0')),'auth'=>$auth,
                'password'=>$auth==='password'?FleetPanel::secret($ssh,'password'):''];
        }
        $node+=['serverId'=>$sid,'name'=>$server['name'],'dns'=>$item['host'],'user'=>'root'];
        ensureFleet(self::hasScanSsh($node),'کلید عمومی میزبان، پورت و رابط شبکهٔ SSH را بررسی کنید.');
        ensureFleet($this->api->cfg['prefix']!=='','پیشوند مخزن شناور را تنظیم کنید.');
        $this->api->ssh($node,$server);
        $digest=hash('sha256',$item['source']);
        $identity=self::identity($node);
        return [['node'=>$id,'nodeName'=>$server['name'],'entry'=>$entry,'identity'=>$identity,
            'zone'=>$zone,'manualPrimary'=>$server['ip'],'manualSelection'=>[$id,$entry],'manualSourceDigest'=>$digest,
            'prefix'=>$this->api->cfg['prefix'],'directOnly'=>false],[$server['ip'],$digest,$identity],$node];
    }

    public static function hasScanSsh(array $node): bool
    {
        return ($node['user']??null)==='root'
            && preg_match('/^ssh-ed25519 [a-zA-Z0-9+\/=]{50,120}$/D',$node['hostKey']??'')===1
            && is_int($node['port']??null) && $node['port']>=1 && $node['port']<=65535
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}$/D',$node['iface']??'')===1
            && (($node['auth']??null)==='key' || (($node['auth']??null)==='password' && !empty($node['password'])));
    }

    private function targetServer(array $run,array $node,array $inventory): array
    {
        $server=$this->api->server($node,$inventory);
        ensureFleet(!isset($run['manualPrimary']) || ($server['ip']===$run['manualPrimary'] && $server['zone']===$run['zone']),
            'IPv4 یا منطقهٔ سرور تست عوض شده است.');
        return $server;
    }

    private function namedTarget(string $nodeId,string $entry,string $zone,array $inventory,int $now,bool $manual): array
    {
        $node=$this->api->cfg['nodes'][$nodeId]??null;
        ensureFleet($node && ($manual || $node['mode']==='live') && $node['user']==='root',
            'سرور تست با SSH کاربر root لازم است.');
        $server=$this->api->server($node,$inventory);
        ensureFleet($zone===$server['zone'],'لوکیشن باید در منطقهٔ شبکهٔ سرور باشد.');
        $target=['node'=>$nodeId,'nodeName'=>$node['name'],'entry'=>$entry,'identity'=>self::identity($node),
            'zone'=>$zone,'prefix'=>$this->api->cfg['prefix'],'directOnly'=>false];
        if ($manual) { $target['manualSelection']=[$nodeId,$entry]; }
        $matched=self::source($this->db,$target,$now);
        ensureFleet($matched!==null,'کانفیگ انتخابی، IP فعلی و سلامت تازهٔ سرور تست باید در مانیتورینگ تأیید شوند.');
        $checked=[];
        if ($manual) {
            $target['manualSourceDigest']=hash('sha256',$matched['source']);
            $checked=[$server['ip'],$target['manualSourceDigest']];
            ensureFleet($target['prefix']!=='','پیشوند مخزن شناور را تنظیم کنید.');
        }
        $this->api->ssh($node,$server);
        return [$target,$checked];
    }

    public function probeManual(string $id,string $entry,string $location,int $now,array $ssh=[]): array
    {
        ensureFleet($id!=='' && $entry!=='','سرور و کانفیگ تست را انتخاب کنید.');
        $zone=array_column($this->api->floatingLocations(),null,'name')[$location]['network_zone']??'';
        ensureFleet($zone!=='','لوکیشن معتبر هتزنر انتخاب کنید.');
        $inventory=$this->api->inventory();
        [, $checked]=preg_match('/^hc:[1-9][0-9]{0,15}$/D',$id)?$this->hetznerTarget($id,$entry,$zone,$inventory,$ssh):
            $this->namedTarget($id,$entry,$zone,$inventory,$now,true);
        $token=bin2hex(random_bytes(16));
        $this->db->set('float-scan-probe:'.$id,[
            'token'=>$token,'entry'=>$entry,'location'=>$location,'checked'=>$checked,
            'revision'=>$this->api->cfg['revision'],'expires'=>$now+self::MANUAL_PROBE_TTL,
        ]);
        return ['probe'=>$token,'message'=>'اتصال SSH و اعتبار کانفیگ انتخابی تأیید شدند.'];
    }

    public static function pausedBatch(FleetStore $db): array
    {
        $run=$db->get('float-scan');
        if (!isset($run['batch']) || $run['stage']==='hold' || !self::manualTarget($run)
            || $db->get('float-scan-pause-allow',null)!==$run['batch']) { return []; }
        return $run['stage']!=='done' || in_array($run['batch'],array_column($db->get('float-scan-requests'),'batch'),true)?$run:[];
    }

    public function allowWhilePaused(): void
    {
        $run=$this->db->get('float-scan');
        if (isset($run['batch']) && self::manualTarget($run) && (new AutomationPause($this->db->base['data_dir']))->paused()) {
            $this->db->set('float-scan-pause-allow',$run['batch']);
        }
    }

    public static function intent(FleetStore $db,int $now,array $usedTickets=[],bool $manualOnly=false): ?array
    {
        $batch=$manualOnly?self::pausedBatch($db):$db->get('float-scan');
        $verifications=$manualOnly?[]:self::activeVerifications($db);
        foreach ([...array_values($verifications),...array_map(
            static fn($lane)=>array_replace($batch,$lane),array_values($batch['lanes']??[$batch]))] as $candidate) {
            if (($candidate['stage']??'')!=='live' || $candidate['deadline']<=$now
                || in_array($candidate['ticket'],$usedTickets,true)
                || ($db->get('result:'.$candidate['fid'])['ticket']??null)===$candidate['ticket']) { continue; }
            $entry=self::source($db,$candidate,$now);
            if ($entry && hash('sha256',$entry['source'])===$candidate['digest']) {
                return [['purpose'=>'floating','ip'=>$candidate['ip'],'domain'=>null,'fid'=>$candidate['fid'],
                    'ticket'=>$candidate['ticket'],'checks'=>$candidate['checks']??self::CHECKS],$entry['source']];
            }
        }
        return null;
    }

    public function start(string $nodeId,string $entry,string $location,int $count,int $retest,int $now,?int $budget=null,
        ?array $checks=null,bool $retestFiltered=false,?string $manualProbe=null,array $ssh=[]): void
    {
        $previous=$this->db->get('float-scan');
        ensureFleet(!isset($previous['stage']) || $previous['stage']==='done','ابتدا اسکن جاری را تکمیل کنید.');
        if ($manualProbe!==null) {
            $probe=$this->db->get('float-scan-probe:'.$nodeId);
            ensureFleet($retest===0 && $nodeId!=='' && is_string($probe['token']??null) && hash_equals($probe['token'],$manualProbe)
                && $probe['entry']===$entry && $probe['location']===$location
                && $probe['revision']===$this->api->cfg['revision'] && $now<$probe['expires'],
                'ابتدا اتصال همین سرور و کانفیگ را بررسی کنید.');
        }
        $inventory=$this->api->inventory();
        if ($retest>0) {
            $item=$this->result($retest);
            ensureFleet(self::canRetest($item,$now),'IP برای بازآزمایی آماده نیست.');
            $location=$item['loc'];
            $count=1;
        }
        $locations=array_column($this->api->floatingLocations(),null,'name');
        $zone=$locations[$location]['network_zone']??'';
        ensureFleet($zone!=='' && $count>=1 && $count<=self::ACCOUNT_LIMIT,'لوکیشن و هدف ۱ تا ۱۰۰ IP سالم را انتخاب کنید.');
        $privateNode=null;
        if ($nodeId==='') {
            $target=$this->selectTestTarget([],$inventory,$zone,$now);
        } else {
            if ($manualProbe!==null && preg_match('/^hc:[1-9][0-9]{0,15}$/D',$nodeId)) {
                [$target,$checked,$privateNode]=$this->hetznerTarget($nodeId,$entry,$zone,$inventory,$ssh);
            } else {
                [$target,$checked]=$this->namedTarget($nodeId,$entry,$zone,$inventory,$now,$manualProbe!==null);
            }
            if ($manualProbe!==null) {
                ensureFleet($checked===$probe['checked'],'IP اصلی سرور یا کانفیگ عوض شده است. اتصال را دوباره بررسی کنید.');
            }
        }
        $run=$target+['stage'=>'ready','loc'=>$location,
            'remaining'=>$count,'total'=>$count,'done'=>0,'next'=>$now,'retest'=>$retest,
            'checks'=>self::checks($checks??($item['checks']??null))];
        ensureFleet($run['prefix']!=='','پیشوند مخزن شناور را تنظیم کنید.');
        if ($retest>0) {
            foreach (['fid','ip','name'] as $key) { $run[$key]=$item[$key]; }
            if (isset($item['createdAt'])) { $run['createdAt']=$item['createdAt']; }
            $this->floating($run,[],true);
        } else {
            $available=max(0,self::ACCOUNT_LIMIT-$this->api->floatingCount());
            $budget??=$count;
            ensureFleet($budget>=$count && $budget<=$available,
                'سقف ساخت باید حداقل برابر هدف و در ظرفیت آزاد حساب باشد. ظرفیت آزاد فعلی '.$available.' است.');
            $run=array_replace($run,['batch'=>bin2hex(random_bytes(12)),'goal'=>$count,'budget'=>$budget,'total'=>$budget,
                'remaining'=>$budget,'built'=>0,'green'=>0,'red'=>0,'published'=>0,'deleted'=>0,'greenIds'=>[],'redIds'=>[],
                'firstHour'=>true,'stage'=>'scanning','lanes'=>[],'unknown'=>0,'review'=>0,'skipped'=>0,'retestFiltered'=>$retestFiltered]);
        }
        $db=$this->db;
        $db->db->beginTransaction();
        try {
            if (isset($previous['manualPrimary'])) { $db->set('float-scan-ssh:'.$previous['batch'],null); }
            if ($privateNode!==null) { $db->set('float-scan-ssh:'.$run['batch'],$db->seal($privateNode)); }
            $this->save($run);
            if ($manualProbe!==null) {
                $db->set('float-scan-probe:'.$nodeId,[]);
                $this->allowWhilePaused();
            }
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
    }

    private function result(int $fid): array
    {
        $raw=$this->db->sql('SELECT payload FROM float_scan_results WHERE fid=?',[$fid])->fetchColumn();
        return $raw===false?[]:json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    }

    private static function canApprove(array $item): bool
    {
        return empty($item['verification']) && ($item['answer']??null)==='review' && empty($item['deletedAt'])
            && self::isTemporary($item['name']??'')
            && in_array('green',array_intersect_key($item['probes']['connect']??$item['networks']??[],
                array_flip(LiveResult::PRIMARY)),true);
    }

    private static function canRetest(array $item,int $now): bool
    {
        return empty($item['verification']) && empty($item['deletedAt']) && (in_array($item['answer']??null,['review','retry'],true)
            || (($item['answer']??null)==='red' && ($item['retryAt']??PHP_INT_MAX)<=$now));
    }

    public function request(int $fid,string $kind,int $now,?int $testedAt=null): void
    {
        ensureFleet(in_array($kind,['approve','retest'],true),'عملیات ناشناخته است.');
        $item=$this->result($fid);
        $run=$this->db->get('float-scan');
        $requests=$this->db->get('float-scan-requests');
        ensureFleet(!isset($item['batch']) || !$this->db->get('float-scan-archive:'.$item['batch']),
            'این دور بایگانی شده است. برای بررسی دوباره از فهرست IPهای آزاد استفاده کنید.');
        ensureFleet(empty($run['finishRequested']) || !isset($item['batch']) || ($run['batch']??null)!==$item['batch'],
            'پاک‌سازی این دور تأیید شده است و درخواست تازه ثبت نمی‌شود.');
        ensureFleet($testedAt===null || ($item['testedAt']??null)===$testedAt,
            'نتیجهٔ تست تغییر کرده است. کارت IP را دوباره بررسی کنید.');
        ensureFleet(!isset($this->db->get('float-free-deletes')[$fid]),'حذف این IP در انتظار تأیید است.');
        ensureFleet(!isset($this->verificationView()[$fid]),'بازآزمایی این IP در صف بررسی شناورهاست.');
        if (($requests[$fid]['kind']??null)===$kind) { return; }
        ensureFleet(!isset($requests[$fid]) && (($run['stage']??'')==='done'
            || (($run['fid']??null)!==$fid && !in_array($fid,array_column($run['lanes']??[],'fid'),true))),
            'این IP همین حالا در صف یا در حال بررسی است.');
        ensureFleet($kind==='approve'?self::canApprove($item):self::canRetest($item,$now),
            'نتیجهٔ این IP برای عملیات انتخاب‌شده آماده نیست.');
        $requests[$fid]=['kind'=>$kind,'next'=>$now,'testedAt'=>$item['testedAt']??null,'batch'=>$item['batch']??null];
        $this->db->set('float-scan-requests',$requests);
    }

    private function processRequests(array $run,int $now,bool $sameBatchOnly=false): array
    {
        $requests=$this->db->get('float-scan-requests');
        $idle=!isset($run['stage']) || $run['stage']==='done';
        $width=empty($this->api->base['backup_monitor_url'])?1:count(self::LIVE_SLOTS);
        foreach ($requests as $fid=>$request) {
            if ($this->automation?->paused()) { break; }
            if ($sameBatchOnly && ($request['batch']??null)!==($run['batch']??null)) { continue; }
            if ($request['next']>$now) { continue; }
            if (!$idle && (($run['retest']??null)===(int)$fid
                || in_array((int)$fid,array_column($run['lanes']??[],'fid'),true))) {
                unset($requests[$fid]);
                $this->db->set('float-scan-requests',$requests);
                continue;
            }
            $item=$this->result((int)$fid);
            $approve=$request['kind']==='approve';
            $sameBatch=isset($item['batch']) && $item['batch']===($run['batch']??null);
            if (($request['testedAt']??null)!==($item['testedAt']??null)
                || ($approve?!self::canApprove($item):!self::canRetest($item,$now))) {
                unset($requests[$fid]);
                $this->db->set('float-scan-requests',$requests);
                continue;
            }
            if (!$idle && (($run['stage']??null)!=='scanning' || !$sameBatch
                || (!$approve && (self::nearEnd($run,$now) || !empty($run['stopRequested']) || !empty($run['finishRequested'])
                    || count($run['lanes'])>=$width)))) { continue; }
            try {
                if ($approve) { $run=$this->accept($run,$item,$idle,$now); }
                elseif ($idle && !$sameBatch) {
                    $this->start('','','',0,(int)$fid,$now);
                    $run=$this->db->get('float-scan');
                } else {
                    $this->floating($item,[],true);
                    $inventory=$this->api->inventory();
                    if (isset($run['manualPrimary'])) {
                        $this->targetServer($run,$this->node($run),$inventory);
                        $target=$run;
                    } else { $target=$this->selectTestTarget([],$inventory,$run['zone'],$now); }
                    if ($idle) {
                        $run['retakeReason']=$run['endReason']??'stopped';
                        unset($run['endReason']);
                        $run['stage']='scanning';
                        $run['lanes']=[];
                    }
                    $run['lanes'][$item['name']]=array_intersect_key($target,array_flip(['node','nodeName','entry','identity','directOnly']))+
                        array_intersect_key($item,array_flip(['fid','ip','name','createdAt']))+
                        ['stage'=>'unassigned-new','next'=>$now,'deadline'=>$now+180,'retest'=>(int)$fid,'provisionedSid'=>$run['identity'][0]];
                    $this->save($run);
                }
                unset($requests[$fid]);
                $this->db->set('float-scan-requests',$requests);
                break;
            } catch (Throwable $failure) {
                $requests[$fid]['error']=FleetEngine::error($failure);
                $requests[$fid]['next']=$now+30;
                $this->db->set('float-scan-requests',$requests);
            }
        }
        return $run;
    }

    private function accept(array $run,array $item,bool $idle,int $now): array
    {
        $this->floating($item,[],true);
        $this->api->checkUnused($item['ip']);
        $sameBatch=isset($item['batch']) && $item['batch']===($run['batch']??null);
        if ($idle && !$sameBatch) {
            $node=$this->api->cfg['nodes'][$item['node']]??null;
            ensureFleet($node && $node['serverId']===$item['sid'],'مقصد اصلی IP تغییر کرده است.');
            $run=['stage'=>'batch-publish','next'=>$now,'deadline'=>$now+180,'node'=>$item['node'],'nodeName'=>$item['nodeName'],
                'loc'=>$item['loc'],'prefix'=>$this->api->cfg['prefix'],'identity'=>self::identity($node),'endReason'=>'approved',
                'batch'=>bin2hex(random_bytes(12)),'done'=>1,'total'=>1,'published'=>0,'deleted'=>0,'greenIds'=>[],'redIds'=>[]];
            $item['batch']=$run['batch'];
            unset($item['provisionedSid']);
        } else {
            $run['review']=max(0,($run['review']??0)-1);
            $run['green']++;
            if ($idle) { $run['stage']='batch-publish'; }
        }
        ensureFleet($run['prefix']!=='' && $run['prefix']===$this->api->cfg['prefix'],'پیشوند مخزن تغییر کرده است.');
        $run['greenIds'][]=$item['fid'];
        $item['answer']='green';
        $item['pendingPublish']=true;
        $item['manualApprovedAt']=$now;
        unset($item['detail']);
        $this->finishBatchItem($run,$item,$run['stage'],$now);
        Diagnostics::write($this->db->base,'fleet.scan_approved',['ip'=>$item['ip'],'node'=>$item['nodeName'],
            'networks'=>$item['networks']??[]]);
        return $run;
    }

    public function stop(int $now,?string $batch=null): void
    {
        $run=$batch!==null?$this->selectedBatch($batch):$this->db->get('float-scan');
        ensureFleet($run && $run['stage']!=='done','اسکن فعالی وجود ندارد.');
        $run['remaining']=0;
        if (isset($run['batch']) && !isset($run['endReason'])) {
            $run['stopRequested']=true;
            if ($run['stage']==='scanning' && (!$run['lanes'] || $run['greenIds'])) {
                $this->finishBatch($run,$now,'stopped');
                return;
            }
        }
        if ($run['stage']==='ready' && !isset($run['batch'])) { $run['stage']='done'; }
        $run['next']=$now;
        $this->save($run);
    }

    private static function canContinue(array $run): bool
    {
        return ($run['stage']??null)==='done' && ($run['endReason']??null)==='stopped' && isset($run['batch'],$run['budget'])
            && $run['built']<$run['budget'] && $run['green']<$run['goal'] && empty($run['finishRequested']);
    }

    private static function canArchive(array $run): bool
    {
        return !empty($run['batch']) && in_array($run['stage'],['done','hold'],true) && empty($run['lanes']);
    }

    public function archiveBatch(string $batch,int $now): void
    {
        $run=$this->selectedBatch($batch);
        ensureFleet(self::canArchive($run),'برای بایگانی، ابتدا عملیات فعال این دور باید پایان یابد.');
        $db=$this->db;
        $requests=$db->get('float-scan-requests');
        $archived=[];
        foreach ($requests as $fid=>$request) {
            if (($this->result((int)$fid)['batch']??null)!==$batch) { continue; }
            $archived[$fid]=$request;
            unset($requests[$fid]);
        }
        $db->db->beginTransaction();
        try {
            $db->set('float-scan-archive:'.$batch,['at'=>$now,'run'=>$run,'requests'=>$archived]);
            $db->set('float-scan-requests',$requests);
            $db->set('float-scan-capacity',[]);
            $db->set('float-scan',[]);
            if (isset($run['manualPrimary'])) { $db->set('float-scan-ssh:'.$batch,null); }
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
        Diagnostics::write($db->base,'fleet.scan_archived',['node'=>$run['nodeName']??null,'stage'=>$run['stage'],
            'built'=>$run['built']??null]);
    }

    private function canFinish(array $run): bool
    {
        return isset($run['batch'],$run['budget']) && empty($run['finishRequested'])
            && (in_array($run['stage'],['ready','scanning'],true)
                || ($run['stage']==='done' && $this->leftovers($run)!==[]));
    }

    private function selectedBatch(string $batch): array
    {
        $run=$this->db->get('float-scan');
        ensureFleet($batch!=='' && ($run['batch']??null)===$batch,'دور اسکن عوض شده است. صفحه را تازه کنید.');
        return $run;
    }

    private function hasBatchRequests(array $run,array $requests): bool
    {
        if (!isset($run['batch'])) { return false; }
        $activeFids=array_column($run['lanes']??[],'fid');
        foreach (array_keys($requests) as $fid) {
            if (in_array((int)$fid,$activeFids,true) || ($this->result((int)$fid)['batch']??null)===$run['batch']) { return true; }
        }
        return false;
    }

    public function continueBatch(string $batch,int $now): void
    {
        $run=$this->selectedBatch($batch);
        ensureFleet(self::canContinue($run),'برای این دور امکان ادامهٔ ساخت وجود ندارد.');
        $run['remaining']=$run['budget']-$run['built'];
        $run['redIds']=array_column($this->leftovers($run,['red']),'fid');
        $run['lanes']=[];
        if (self::nearEnd($run,$now)) { unset($run['windowEnds']); }
        unset($run['endReason'],$run['stopRequested'],$run['closeReason']);
        $this->db->set('float-scan-capacity',[]);
        $this->transition($run,'scanning',$now);
    }

    public function finalize(string $batch,int $now): void
    {
        $run=$this->selectedBatch($batch);
        ensureFleet($this->canFinish($run),'این دور برای تکمیل آماده نیست.');
        ensureFleet(!$this->hasBatchRequests($run,$this->db->get('float-scan-requests')+$this->verificationView()),
            'ابتدا منتظر نتیجهٔ بررسی یا تأییدهای در صف همین دور بمانید.');
        $run['finishRequested']=true;
        $run['remaining']=0;
        if ($run['stage']==='done' || ($run['stage']==='scanning' && (!$run['lanes'] || $run['greenIds']))) {
            $this->finishBatch($run,$now,'finalized');
        } else {
            $run['next']=$now;
            $this->save($run);
        }
    }

    private function leftovers(array $run,array $answers=['red','retry','review']): array
    {
        $rows=$this->db->sql('SELECT payload FROM float_scan_results WHERE json_extract(payload,\'$.batch\')=? ORDER BY at,fid',
            [$run['batch']])->fetchAll();
        $items=[];
        $deleting=$this->db->get('float-free-deletes');
        foreach ($rows as $row) {
            $item=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            if (empty($item['deletedAt']) && !isset($deleting[$item['fid']])
                && ($item['provisionedSid']??$item['sid']??null)===$run['identity'][0]
                && self::isTemporary($item['name']??'') && in_array($item['answer']??null,$answers,true)) { $items[]=$item; }
        }
        return $items;
    }

    private function freeDeletable(array $inventory,array $run,array $requests): array
    {
        $used=$this->db->get('used');
        $pool=array_column(FleetEngine::pool($inventory,$this->api->cfg['prefix'],$used),null,'id');
        $reviews=$this->db->get('reviews');
        $active=isset($run['stage']) && $run['stage']!=='done';
        $activeFids=$active?array_column($run['lanes']??[$run],'fid'):[];
        $activeNames=$active?array_column($run['lanes']??[$run],'name'):[];
        $ids=[];
        foreach ($inventory['floats']??[] as $float) {
            $fid=$float['id'];
            $reservation=$used[$float['ip']]??null;
            $inUse=$reservation!==null && ($reservation!==self::VERIFY_RESERVATION || !$this->releaseQuarantineAllowed($fid,$float['ip']));
            if ($float['server']!==null || $float['blocked'] || isset($pool[$fid]) || $inUse || isset($requests[$fid])
                || in_array($reviews[$fid]['stage']??'',['checking','pending','hold'],true)
                || in_array($fid,$activeFids,true) || in_array($float['name'],$activeNames,true)) { continue; }
            if ($active && isset($run['batch']) && self::isTemporary($float['name'])
                && ($this->result($fid)['batch']??null)===$run['batch']) { continue; }
            $ids[]=$fid;
        }
        return $ids;
    }

    public function deleteFree(int $fid,string $ip,int $now): bool
    {
        $run=$this->db->get('float-scan');
        $pending=$this->db->get('float-free-deletes');
        $inventory=$this->api->inventory();
        $float=array_column($inventory['floats'],null,'id')[$fid]??[];
        ensureFleet(App::publicIPv4($ip) && ($float['ip']??null)===$ip
            && in_array($fid,$this->freeDeletable($inventory,$run,$this->db->get('float-scan-requests')+$pending+
                self::verificationInbox($this->db)),true),
            'IP آزاد و خارج از مخزن تأیید نشد یا در عملیات جاری رزرو شده است.');
        $this->assertFreeDeletion($fid,$ip,$float['name'],allowQuarantine:true);
        $pending[$fid]=['ip'=>$ip,'next'=>$now+12,'deadline'=>$now+90];
        $this->db->set('float-free-deletes',$pending);
        try { $this->api->retireFloat($fid,true); }
        catch (Throwable $failure) {
            Diagnostics::write($this->db->base,'fleet.float_free_delete',Diagnostics::error($failure)+['ip'=>$ip]);
        }
        try { $inventory=$this->api->inventory(); }
        catch (Throwable $failure) { return false; }
        if (!self::absent($inventory,$fid,$ip)) { return false; }
        $this->confirmFreeDeletion($fid,$ip,$inventory,$now);
        return true;
    }

    public function approveFree(int $fid,string $ip,int $now): void
    {
        $db=$this->db;
        $inventory=$this->api->inventory();
        $float=array_column($inventory['floats'],null,'id')[$fid]??[];
        $prefix=$this->api->cfg['prefix'];
        ensureFleet(App::publicIPv4($ip) && ($float['ip']??null)===$ip && $float['server']===null
            && !$float['blocked'] && $float['zone']!=='' && $prefix!=='','شناور آزاد یا پیشوند مخزن تأیید نشد.');
        $used=$db->get('used');
        $ready=(bool)FleetEngine::pool(['floats'=>[$float]],$prefix,$used);
        if (!$ready) {
            $requests=$db->get('float-scan-requests')+$db->get('float-free-deletes')+self::verificationInbox($db);
            ensureFleet(in_array($fid,$this->freeDeletable($inventory,$db->get('float-scan'),$requests),true),
                'ابتدا عملیات جاری این IP را تکمیل کنید.');
        }
        $this->api->checkUnused($ip);
        $remote=$this->api->hc('floating_ips/'.$fid)['floating_ip']??[];
        $name=$float['name'];
        $location=$remote['home_location']['name']??'';
        ensureFleet(($remote['id']??null)===$fid && ($remote['ip']??null)===$ip && ($remote['name']??null)===$name
            && array_key_exists('server',$remote) && $remote['server']===null && ($remote['blocked']??true)===false
            && $location!=='','نام، هویت یا مالکیت شناور تغییر کرده است.');
        if (!str_starts_with($name,$prefix) || self::isTemporary($name)) {
            $name=$prefix.'manual-'.$fid.'-'.bin2hex(random_bytes(4));
            ensureFleet(!in_array($name,array_column($inventory['floats'],'name'),true),'نام پیشنهادی مخزن آزاد نیست.');
            try { $this->api->renameFloating($fid,$name); }
            catch (Throwable $error) {
                Diagnostics::write($db->base,'fleet.float_free_approve',Diagnostics::error($error)+['ip'=>$ip]);
            }
            $this->floating(['fid'=>$fid,'ip'=>$ip,'name'=>$name,'loc'=>$location],[],true);
        }

        $db->db->beginTransaction();
        try {
            $item=$this->result($fid);
            if (($item['ip']??null)===$ip && empty($item['deletedAt'])) {
                $item['name']=$name;
                $item['manualApprovedAt']??=$now;
                unset($item['pendingPublish']);
                $db->sql('UPDATE float_scan_results SET payload=? WHERE fid=?',[json_encode($item,JSON_THROW_ON_ERROR),$fid]);
            }
            if (($used[$ip]??null)===self::VERIFY_RESERVATION) {
                unset($used[$ip]);
                $db->set('used',$used);
                $db->set('retired:'.$ip,[]);
            }
            foreach ($inventory['floats'] as &$row) {
                if ($row['id']===$fid) { $row['name']=$name; break; }
            }
            unset($row);
            $db->set('inventory',$inventory);
            if (!$ready) { $db->event('Hetzner','float-free-approved',$ip.' • با تأیید دستی به مخزن اضافه شد.',false); }
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
    }

    private function confirmFreeDeletion(int $fid,string $ip,array $inventory,int $now): void
    {
        $db=$this->db;
        $run=$db->get('float-scan');
        $item=$this->result($fid);
        $pending=$db->get('float-free-deletes');
        $db->db->beginTransaction();
        try {
            if (($item['ip']??null)===$ip && empty($item['deletedAt'])) {
                $this->saveDeletion($item,$now);
                if (isset($run['batch']) && ($item['batch']??null)===$run['batch']) {
                    $run['deleted']=($run['deleted']??0)+1;
                    $this->save($run);
                }
            }
            $used=$db->get('used');
            if (($used[$ip]??null)===self::VERIFY_RESERVATION) {
                unset($used[$ip]);
                $db->set('used',$used);
                $db->set('retired:'.$ip,[]);
            }
            unset($pending[$fid]);
            $db->set('float-free-deletes',$pending);
            $db->set('inventory',$inventory);
            $db->event('Hetzner','float-free-deleted',$ip.' • حذف دستی IP آزاد تأیید شد.',false);
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
    }

    private function reconcileFreeDeletions(int $now): void
    {
        $pending=$this->db->get('float-free-deletes');
        if (!array_filter($pending,static fn($item)=>$item['next']<=$now)) { return; }
        try { $inventory=$this->api->inventory(); }
        catch (Throwable $failure) {
            foreach ($pending as &$item) { $item['next']=max($now+12,$item['next']); }
            unset($item);
            $this->db->set('float-free-deletes',$pending);
            return;
        }
        foreach ($pending as $id=>$item) {
            if ($item['next']>$now) { continue; }
            if (self::absent($inventory,(int)$id,$item['ip'])) {
                $this->confirmFreeDeletion((int)$id,$item['ip'],$inventory,$now);
                unset($pending[$id]);
            } elseif ($now>=$item['deadline']) {
                unset($pending[$id]);
                $this->db->event('Hetzner','float-free-delete-unconfirmed',$item['ip'].' • حذف دستی هنوز تأیید نشده است.',false);
            } else {
                $pending[$id]['next']=$now+12;
            }
        }
        $this->db->set('float-free-deletes',$pending);
        $this->db->set('inventory',$inventory);
    }

    private static function absent(array $inventory,int $fid,string $ip): bool
    {
        return !in_array($fid,array_column($inventory['floats'],'id'),true)
            && !in_array($ip,array_column($inventory['floats'],'ip'),true);
    }

    private function assertFreeDeletion(int $fid,string $ip,string $name,?string $location=null,bool $allowQuarantine=false): void
    {
        $reservation=$this->db->get('used')[$ip]??null;
        ensureFleet($reservation===null || ($allowQuarantine && $reservation===self::VERIFY_RESERVATION
            && $this->releaseQuarantineAllowed($fid,$ip)),'این IP برای عملیات دیگری رزرو شده است.');
        $this->api->checkUnused($ip);
        $fresh=$this->api->hc('floating_ips/'.$fid)['floating_ip']??[];
        ensureFleet(($fresh['id']??null)===$fid && ($fresh['ip']??null)===$ip && ($fresh['name']??null)===$name
            && ($location===null || ($fresh['home_location']['name']??null)===$location)
            && array_key_exists('server',$fresh) && $fresh['server']===null && ($fresh['blocked']??true)===false
            && ($fresh['protection']['delete']??true)===false,'آزاد بودن IP یا مجوز حذف هتزنر تأیید نشد.');
    }

    public function resume(int $now): void
    {
        $run=$this->db->get('float-scan');
        if (in_array($run['stage']??null,['scanning','batch-publish','batch-publishing'],true)) {
            $held=false;
            foreach ($run['lanes'] as &$lane) {
                if ($lane['stage']!=='hold') { continue; }
                $this->resumeItem($lane,$now);
                $held=true;
            }
            unset($lane);
            ensureFleet($held,'عملیات در وضعیت بررسی دستی نیست.');
            $this->save($run);
            return;
        }
        ensureFleet(($run['stage']??'')==='hold' && isset($run['resume']),'عملیات در وضعیت بررسی دستی نیست.');
        if ($run['resume']==='batch-deleting' && ($run['endReason']??null)==='finalized') {
            $this->clearCurrent($run);
            $run['resume']='batch-delete';
        }
        $this->resumeItem($run,$now);
        $this->save($run);
    }

    private function resumeItem(array &$run,int $now): void
    {
        $run['stage']=$run['resume'];
        $run['next']=$now;
        $run['deadline']=$now+180;
        unset($run['error']);
    }

    private function wait(array &$run,int $now): void
    {
        if ($now>=($run['deadline']??PHP_INT_MAX)) {
            $run['resume']=$run['stage'];
            $run['stage']='hold';
            $run['error']=$run['error']??'پاسخ هتزنر یا سرور هنوز تأیید نشده است.';
        }
        $run['next']=$now+12;
        $this->save($run);
    }

    private function floating(array $run,array $allowedNames=[],bool $unassigned=false): array
    {
        $f=$this->api->hc('floating_ips/'.$run['fid'])['floating_ip']??[];
        ensureFleet(($f['id']??null)===$run['fid'] && ($f['ip']??null)===$run['ip']
            && ($f['blocked']??true)===false && array_key_exists('server',$f)
            && ($f['home_location']['name']??null)===$run['loc']
            && in_array($f['name']??null,$allowedNames?:[$run['name']],true)
            && (!$unassigned || $f['server']===null),'شناسه، مالکیت یا وضعیت IP شناور تغییر کرده است.');
        return $f;
    }

    private function transition(array &$run,string $stage,int $now,int $timeout=180): void
    {
        $run['stage']=$stage;
        $run['deadline']=$now+$timeout;
        $run['next']=$now+4;
        unset($run['error']);
        $this->save($run);
    }

    private function ready(array &$run,array $node,int $now): void
    {
        if ($run['remaining']===0) {
            if (isset($run['batch'])) { $this->finishBatch($run,$now,!empty($run['finishRequested'])?'finalized':
                (!empty($run['stopRequested'])?'stopped':'budget')); }
            else { $run['stage']='done'; $this->save($run); }
            return;
        }
        if (self::nearEnd($run,$now)) { $this->finishBatch($run,$now,'time'); return; }
        if (!empty($run['firstHour'])) {
            $capacity=$this->db->get('float-scan-capacity');
            if (($capacity['batch']??null)!==$run['batch'] || empty($capacity['allowed']) || ($capacity['at']??0)<$now-40) {
                $run['error']='در انتظار سهمیهٔ آزاد Live. هنوز IP جدیدی برای این نوبت ساخته نشده است.';
                $run['next']=$now+8;
                $this->save($run);
                return;
            }
        }
        $this->approveProvisioning($run,$node,$now);
        if ($run['retest']) {
            $this->transition($run,'unassigned-new',$now);
            return;
        }
        if (isset($run['batch']) && $this->api->floatingCount()>=self::ACCOUNT_LIMIT) {
            $this->finishBatch($run,$now,'capacity');
            return;
        }
        $run['name']='mbscan-'.bin2hex(random_bytes(12));
        $run['remaining']--;
        if (isset($run['batch'])) { $run['built']++; }
        $run['createdAt']=$now;
        if (!empty($run['firstHour'])) {
            $run['windowEnds']??=$now+self::WINDOW_SECONDS;
            $this->db->set('float-scan-capacity',[]);
        }
        // Persist the name before POST. An ambiguous response is recovered by name.
        $this->transition($run,'creating',$now,300);
        $this->api->hc('floating_ips',['type'=>'ipv4','home_location'=>$run['loc'],'name'=>$run['name']]);
    }

    private function approveProvisioning(array $run,array $node,int $now,?array $server=null): void
    {
        ensureFleet(self::source($this->db,$run,$now)!==null,'در انتظار کانفیگ منطبق و وضعیت سالم سرور تست هستیم.');
        $server??=$this->targetServer($run,$node,$this->api->inventory());
        if (!self::manualTarget($run)) {
            $active=$this->db->get('state:'.$run['node'])['ip']??'';
            ensureFleet($this->api->record($node)['content']===$active,'DNS سرور تست تغییر کرده است.');
        }
        ensureFleet($server['zone']===$run['zone'] && $this->api->cfg['prefix']===$run['prefix'],
            'منطقهٔ شبکه یا پیشوند مخزن تغییر کرده است.');
    }

    private function findCreated(array &$run,int $now): void
    {
        $list=$this->api->hc('floating_ips?name='.rawurlencode($run['name']))['floating_ips']??[];
        if (!$list) { $this->wait($run,$now); return; }
        $f=$list[0];
        ensureFleet(count($list)===1 && ($f['name']??null)===$run['name'] && ($f['type']??null)==='ipv4'
            && is_int($f['id']??null) && App::publicIPv4($f['ip']??''),'IP ساخته‌شده قابل تأیید نیست.');
        $run['fid']=$f['id'];
        $run['ip']=$f['ip'];
        $created=is_string($f['created']??null)?strtotime($f['created']):false;
        if ($created!==false && $created>0) { $run['createdAt']=min($run['createdAt']??$now,$created); }
        $prior=isset($run['batch']) && empty($run['retestFiltered'])?$this->db->sql(
            'SELECT detected_at FROM float_filter_history WHERE ip=? AND deleted_at IS NOT NULL
            ORDER BY deleted_at DESC LIMIT 1',[$run['ip']])->fetchColumn():false;
        if ($prior!==false) {
            // Keep this new allocation until batch cleanup so the provider cannot reissue it in this batch.
            $this->floating($run,[],true);
            $run['answer']='red';
            $run['skippedAt']=$now;
            $run['priorTestedAt']=(int)$prior;
            $run['evidence']='scan-history:'.$run['name'];
            $this->complete($run,$now);
            return;
        }
        $this->transition($run,'unassigned-new',$now);
    }

    private function assign(array &$run,array $node,int $now): void
    {
        ensureFleet(self::source($this->db,$run,$now)!==null,'در انتظار سلامت سرور تست هستیم.');
        if (isset($run['manualPrimary'])) { $this->targetServer($run,$node,$this->api->inventory()); }
        $this->floating($run,[],true);
        $this->api->checkUnused($run['ip']);
        $this->transition($run,'assigning',$now);
        $this->api->hc('floating_ips/'.$run['fid'].'/actions/assign',['server'=>$node['serverId']]);
    }

    private function attach(array &$run,array $node,int $now): void
    {
        $f=$this->floating($run);
        if ($f['server']!==$node['serverId']) { $this->wait($run,$now); return; }
        $entry=self::source($this->db,$run,$now);
        if (!$entry) {
            $run['detail']='کانفیگ یا وضعیت سالم سرور قبل از ارسال به Live قابل تأیید نبود.';
            $this->detach($run,$node,$now,'retry');
            return;
        }
        $server=$this->targetServer($run,$node,$this->api->inventory());
        $this->api->restoreFloating($node,$server,[$run['ip']]);
        $this->enterLive($run,$entry,$now);
    }

    private function enterLive(array &$run,array $entry,int $now): void
    {
        unset($run['networks'],$run['monitorNetworks'],$run['probes'],$run['metrics'],$run['detail']);
        $run['ticket']=bin2hex(random_bytes(12));
        $run['digest']=hash('sha256',$entry['source']);
        $this->db->set('result:'.$run['fid'],[]);
        $liveTimeout=isset($run['windowEnds'])?max(30,min(600,$run['windowEnds']-$now-self::cleanupLead($run))):600;
        $this->transition($run,'live',$now,$liveTimeout);
    }

    private function detach(array &$run,array $node,int $now,string $answer): void
    {
        $f=$this->floating($run);
        ensureFleet($f['server']===$node['serverId'] && (isset($run['manualPrimary']) || $this->api->record($node)['content']!==$run['ip']),
            'IP تست به مقصد فعلی DNS یا سرور دیگری تبدیل شده است.');
        $this->api->checkUnused($run['ip']);
        $run['answer']=$answer;
        $run['testedAt']=$now;
        if ($answer==='red') {
            $run['evidence']='scan:'.$run['ticket'];
            $this->db->recordFilteredFloat($run['evidence'],$run['ip'],$run['fid'],$node['name'],'scan',$now);
        }
        $this->transition($run,'detaching',$now);
        $this->api->retireFloat($run['fid'],false);
    }

    private function cleanup(array &$run,array $node,int $now): void
    {
        if ($this->floating($run)['server']!==null) { $this->wait($run,$now); return; }
        ensureFleet(isset($run['manualPrimary']) || $this->api->record($node)['content']!==$run['ip'],'آدرس تست در DNS به کار رفته است.');
        $this->api->checkUnused($run['ip']);
        $inventory=$this->api->inventory();
        $server=$this->targetServer($run,$node,$inventory);
        if (isset($run['manualPrimary'])) { $this->api->removeScanFloating($node,$server,$run['ip']); }
        else {
            $assigned=array_column(array_filter($inventory['floats'],static fn($f)=>$f['server']===$server['id'] && !$f['blocked']),'ip');
            $result=$this->api->persistFloating($node,$server,$assigned,[$run['ip']]);
            ensureFleet(!in_array($run['ip'],$result['present'],true),'پاک‌سازی IP روی سرور تأیید نشد.');
        }
        if (isset($run['retiredAt']) && $run['answer']!=='green') {
            if (!empty($run['autoRetire']) && $run['answer']==='red') { $this->transition($run,'verify-delete',$now); }
            else { $this->finishRetiredAttempt($run,$now); }
            return;
        }
        if (!empty($run['autoRetire']) && $run['answer']==='red' && !empty($run['firstRedTicket'])) {
            $this->transition($run,'verify-delete',$now);
            return;
        }
        if (isset($run['batch'])) {
            $this->complete($run,$now);
            return;
        }
        if ($run['answer']==='green' && $run['prefix']===$this->api->cfg['prefix'] && $run['prefix']!=='') {
            $this->floating($run,[],true);
            if (!empty($run['verification']) && str_starts_with($run['name'],$run['prefix']) && !self::isTemporary($run['name'])) {
                $this->complete($run,$now);
                return;
            }
            $run['readyName']=$run['prefix'].'scan-'.(!empty($run['verification'])?bin2hex(random_bytes(12)):substr($run['name'],7));
            $this->transition($run,'publishing',$now);
            $this->api->renameFloating($run['fid'],$run['readyName']);
            return;
        }
        if ($run['answer']==='green') { $run['answer']='retry'; }
        $this->complete($run,$now);
    }

    private function complete(array $run,int $now): void
    {
        $result=array_intersect_key($run,array_flip(['fid','ip','name','loc','node','nodeName','entry','answer','testedAt','evidence','batch','createdAt',
            'detail','skippedAt','priorTestedAt','testRoute','networks','monitorNetworks','metrics','probes','checks',
            'manualApprovedAt','verification','originName','originSid','deletedAt','provisionedSid']));
        $result['sid']=$run['identity'][0];
        $result['retryAt']=($run['testedAt']??$run['skippedAt'])+self::RETEST_DELAY;
        if ($run['answer']==='green' && isset($run['readyName'])) { $result['name']=$run['readyName']; }
        if (isset($run['batch']) && $run['answer']==='green') { $result['pendingPublish']=true; }
        $db=$this->db;
        $db->db->beginTransaction();
        try {
            $verifying=!empty($run['verification']);
            $prior=$verifying || ($this->lane!==null && !empty($run['retest']))?$this->result($run['fid']):[];
            $batchReview=$verifying && isset($prior['batch']) && !isset($run['origin']) && empty($prior['deletedAt'])
                && ($prior['ip']??null)===$run['ip'] && ($prior['name']??null)===$run['name'] && self::isTemporary($run['name']);
            if ($batchReview) {
                $result+=['batch'=>$prior['batch'],'provisionedSid'=>$prior['provisionedSid']??$prior['sid']];
                if (isset($prior['createdAt'])) { $result['createdAt']=$prior['createdAt']; }
                unset($result['verification']);
            }
            $db->sql('INSERT OR REPLACE INTO float_scan_results(fid,at,payload) VALUES(?,?,?)',
                [$run['fid'],$now,json_encode($result,JSON_THROW_ON_ERROR)]);
            $this->recordCheck($run,$now);
            if (!empty($run['deletedAt']) && !empty($run['evidence'])) { $db->recordFloatDeletion($run['evidence'],$run['deletedAt']); }
            if (isset($run['skippedAt'])) {
                $db->recordFilteredFloat($run['evidence'],$run['ip'],$run['fid'],$run['nodeName'],'scan-history',$run['priorTestedAt']);
            }
            $db->set('result:'.$run['fid'],[]);
            if ($this->lane!==null) {
                $batch=$db->get('float-scan');
                unset($batch['lanes'][$this->lane]);
                $this->countResult($batch,$run,$prior);
                $db->set('float-scan',$batch);
            } elseif (isset($run['batch'])) {
                $this->countResult($run,$run);
                $reason=match(true) {
                    !empty($run['finishRequested'])=>'finalized',
                    $run['green']>=$run['goal']=>'goal',
                    !empty($run['stopRequested'])=>'stopped',
                    self::nearEnd($run,$now)=>'time',
                    $run['remaining']===0=>'budget',
                    default=>null,
                };
                $this->clearCurrent($run);
                if ($reason!==null) { $this->finishBatch($run,$now,$reason); }
                else { $this->transition($run,'ready',$now); }
            } elseif (!$run['retest'] && $run['answer']!=='retry' && $run['remaining']>0) {
                $run['done']++;
                $this->clearCurrent($run);
                $this->transition($run,'ready',$now);
            } else {
                $run['done']++;
                $run['stage']='done';
                $this->save($run);
                if ($verifying) { $this->finishVerification($run,$batchReview); }
                if (isset($run['retiredRetryAt'])) {
                    $request=array_intersect_key($run,array_flip(['fid','ip','name','origin','originName','excludeSid',
                        'originIdentity','retiredAt','autoRetire','replacement','checks']));
                    $this->enqueueVerification($request+['next'=>$run['retiredRetryAt'],'retiredAttempt'=>2,
                        'firstRetiredAnswer'=>$run['answer']]);
                }
                if ($batchReview) {
                    $batch=$db->get('float-scan');
                    if (($batch['batch']??null)===$prior['batch']) {
                        $this->countResult($batch,$run,$prior);
                        if ($run['answer']==='green') {
                            $batch['published']++;
                            $batch['greenIds']=array_values(array_diff($batch['greenIds'],[$run['fid']]));
                        }
                        $db->set('float-scan',$batch);
                    }
                }
            }
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
        if (($result['answer']==='green' && empty($result['pendingPublish'])) || !empty($result['deletedAt'])) {
            (new FleetEngine($db,$this->api))->refreshPool();
        }
    }

    private function countResult(array &$batch,array $run,array $prior=[]): void
    {
        if (!$prior) { $batch['done']++; }
        if (($prior['answer']??null)==='review') { $batch['review']=max(0,($batch['review']??0)-1); }
        if (($prior['answer']??null)==='retry') { $batch['unknown']=max(0,($batch['unknown']??0)-1); }
        if (($prior['answer']??null)==='red') {
            $batch['red']=max(0,$batch['red']-1);
            $batch['redIds']=array_values(array_diff($batch['redIds'],[$run['fid']]));
            if (isset($prior['skippedAt'])) { $batch['skipped']=max(0,$batch['skipped']-1); }
        }
        if ($run['answer']==='green') { $batch['green']++; $batch['greenIds'][]=$run['fid']; }
        if ($run['answer']==='red') { $batch['red']++; $batch['redIds'][]=$run['fid']; }
        if ($run['answer']==='retry') { $batch['unknown']=($batch['unknown']??0)+1; }
        if ($run['answer']==='review') { $batch['review']=($batch['review']??0)+1; }
        if (isset($run['skippedAt'])) { $batch['skipped']=($batch['skipped']??0)+1; }
    }

    private function clearCurrent(array &$run): void
    {
        foreach (['fid','ip','name','ticket','digest','answer','testedAt','readyName','evidence','createdAt','detail',
            'skippedAt','priorTestedAt','testRoute','networks','monitorNetworks','metrics','probes','manualApprovedAt',
            'deleteRetryAt','deleteRetried'] as $key) { unset($run[$key]); }
    }

    private static function cleanupLead(array $run): int
    {
        return 90+12*(count($run['greenIds']??[])+max(1,count($run['lanes']??[])));
    }

    private static function nearEnd(array $run,int $now): bool
    {
        return isset($run['windowEnds']) && $now+max(240,self::cleanupLead($run)+150)>=$run['windowEnds'];
    }

    private function finishBatch(array &$run,int $now,string $reason): void
    {
        unset($run['retakeReason']);
        $run['endReason']=$reason;
        $run['remaining']=0;
        $this->transition($run,'batch-publish',$now);
    }

    private function batchItem(array $run,int $fid,string $answer): array
    {
        $payload=$this->db->sql('SELECT payload FROM float_scan_results WHERE fid=?',[$fid])->fetchColumn();
        $item=$payload!==false?json_decode($payload,true,16,JSON_THROW_ON_ERROR):[];
        ensureFleet(($item['batch']??null)===$run['batch'] && ($item['provisionedSid']??$item['sid']??null)===$run['identity'][0]
            && ($item['answer']??null)===$answer && is_string($item['name']??null)
            && self::isTemporary($item['name']) && empty($item['deletedAt']),'سابقهٔ IP با این اسکن منطبق نیست.');
        return $item;
    }

    private function publishBatch(array &$run,int $now): void
    {
        if (!$run['greenIds']) {
            if (!empty($run['lanes'])) { return; }
            if ($run['endReason']==='finalized') { $this->transition($run,'batch-delete',$now); }
            else { $this->closeBatch($run); }
            return;
        }
        ensureFleet($this->api->cfg['prefix']===$run['prefix'],'پیشوند مخزن پس از شروع اسکن تغییر کرده است.');
        $item=$this->batchItem($run,$run['greenIds'][0],'green');
        $this->floating($item,[],true);
        $this->api->checkUnused($item['ip']);
        $name=$run['prefix'].'scan-'.bin2hex(random_bytes(12));
        $names=$this->api->hc('floating_ips?name='.rawurlencode($name));
        ensureFleet(($names['floating_ips']??null)===[],'نام پیشنهادی در هتزنر آزاد نیست.');
        $run['readyName']=$name;
        $run['fid']=$item['fid']; $run['ip']=$item['ip'];
        $this->transition($run,'batch-publishing',$now);
        $this->api->renameFloating($item['fid'],$name);
    }

    private function confirmBatchPublication(array &$run,int $now): void
    {
        $item=$this->batchItem($run,$run['greenIds'][0],'green');
        $remote=$this->floating($item,[$item['name'],$run['readyName']],true);
        if ($remote['name']!==$run['readyName']) { $this->wait($run,$now); return; }
        $item['name']=$run['readyName'];
        unset($item['pendingPublish']);
        $run['published']++;
        array_shift($run['greenIds']);
        $this->clearCurrent($run);
        $this->finishBatchItem($run,$item,'batch-publish',$now);
        $inventory=$this->db->get('inventory');
        $floats=array_column($inventory['floats']??[],null,'id');
        $floats[$item['fid']]=['id'=>$item['fid'],'name'=>$item['name'],'ip'=>$item['ip'],'server'=>null,'blocked'=>false,
            'zone'=>$remote['home_location']['network_zone']??$run['zone']??($floats[$item['fid']]['zone']??'')];
        $inventory['floats']=array_values($floats);
        $this->db->set('inventory',$inventory);
    }

    private function deleteBatch(array &$run,int $now): void
    {
        $item=$run['endReason']==='finalized'?($this->leftovers($run)[0]??null):null;
        if (!$item) {
            $this->closeBatch($run);
            return;
        }
        try {
            $this->assertFreeDeletion($item['fid'],$item['ip'],$item['name'],$item['loc']);
        } catch (Throwable $failure) {
            if (in_array($item['fid'],array_column($this->api->inventory()['floats'],'id'),true)) { throw $failure; }
            $this->finishDeletion($run,$item,$now);
            return;
        }
        $run['fid']=$item['fid']; $run['ip']=$item['ip'];
        $this->transition($run,'batch-deleting',$now);
        $this->sendBatchDelete($run,$now);
    }

    private function closeBatch(array &$run): void
    {
        $run['stage']='done';
        $this->save($run);
        (new FleetEngine($this->db,$this->api))->refreshPool();
    }

    private function sendBatchDelete(array &$run,int $now): void
    {
        try { $this->api->retireFloat($run['fid'],true); }
        catch (Throwable $failure) {
            if (empty($run['deleteRetried'])) { $run['deleteRetryAt']=$now+20; }
            $run['error']=FleetEngine::error($failure);
            $this->save($run);
            Diagnostics::write($this->db->base,'fleet.scan_delete_error',['ip'=>$run['ip']]+Diagnostics::error($failure));
        }
    }

    private function confirmBatchDeletion(array &$run,int $now): void
    {
        $stored=$this->result($run['fid']);
        $item=$this->batchItem($run,$run['fid'],$run['endReason']==='finalized'?($stored['answer']??''):'red');
        ensureFleet(in_array($item['answer'],['red','retry','review'],true) && $item['ip']===$run['ip'],
            'این IP برای حذف در این دور ثبت نشده است.');
        $inventory=$this->api->inventory();
        if (!in_array($item['fid'],array_column($inventory['floats'],'id'),true)) {
            $this->finishDeletion($run,$item,$now);
            $this->db->set('inventory',$inventory);
            return;
        }
        if (isset($run['deleteRetryAt']) && $now>=$run['deleteRetryAt'] && $now<$run['deadline']) {
            $this->assertFreeDeletion($item['fid'],$item['ip'],$item['name'],$item['loc']);
            $run['deleteRetried']=true;
            unset($run['deleteRetryAt'],$run['error']);
            $this->save($run);
            $this->sendBatchDelete($run,$now);
        }
        $this->wait($run,$now);
    }

    private function finishDeletion(array &$run,array $item,int $now): void
    {
        $item['deletedAt']=$now;
        $run['deleted']++;
        $run['redIds']=array_values(array_diff($run['redIds'],[$item['fid']]));
        $this->clearCurrent($run);
        $this->finishBatchItem($run,$item,'batch-delete',$now);
    }

    private function finishBatchItem(array &$run,array $item,string $next,int $now): void
    {
        $db=$this->db;
        $db->db->beginTransaction();
        try {
            if (!empty($item['deletedAt'])) { $this->saveDeletion($item,$item['deletedAt']); }
            else { $this->saveResult($item); }
            $this->transition($run,$next,$now);
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
    }

    private function saveResult(array $item): void
    {
        $this->db->sql('UPDATE float_scan_results SET payload=? WHERE fid=?',
            [json_encode($item,JSON_THROW_ON_ERROR),$item['fid']]);
    }

    private function saveDeletion(array $item,int $now): void
    {
        $item['deletedAt']=$now;
        $this->saveResult($item);
        if ($item['answer']==='red' && !empty($item['evidence'])) {
            $this->db->recordFloatDeletion($item['evidence'],$now);
        }
    }

    public static function provisionRoom(array $batch,int $now): int
    {
        $lanes=$batch['lanes']??[];
        if (($batch['stage']??'')!=='scanning' || !empty($batch['closeReason']) || !empty($batch['stopRequested'])
            || !empty($batch['finishRequested']) || !empty($batch['retakeReason'])
            || self::nearEnd($batch,$now) || in_array('hold',array_column($lanes,'stage'),true)) { return 0; }
        return max(0,min(count(self::LIVE_SLOTS)-count($lanes),$batch['remaining'],$batch['goal']-$batch['green']-count($lanes)));
    }

    private function advanceLanes(array $batch,int $now): array
    {
        foreach (array_keys($batch['lanes']) as $lane) {
            if ($this->automation?->paused()) { break; }
            $batch=$this->db->get('float-scan');
            $this->lane=$lane;
            $candidate=array_replace($batch,$batch['lanes'][$lane]);
            if (!empty($batch['retakeReason'])) { unset($candidate['windowEnds']); }
            try { $this->advanceItem($candidate,$now); }
            finally { $this->lane=null; }
        }
        return $this->db->get('float-scan');
    }

    private function advanceBatch(array $batch,int $now): void
    {
        $batch=$this->advanceLanes($batch,$now);
        if ($this->automation?->paused()) { return; }
        $reason=match(true) {
            !empty($batch['finishRequested'])=>'finalized',
            !empty($batch['stopRequested'])=>'stopped',
            isset($batch['retakeReason'])=>$batch['retakeReason'],
            $batch['green']>=$batch['goal']=>'goal',
            self::nearEnd($batch,$now)=>'time',
            isset($batch['closeReason'])=>$batch['closeReason'],
            $batch['remaining']===0=>'budget',
            default=>null,
        };
        if ($reason!==null && (!$batch['lanes']
            || ($batch['greenIds'] && in_array($reason,['stopped','finalized'],true)))) {
            $this->finishBatch($batch,$now,$reason);
            return;
        }
        $room=self::provisionRoom($batch,$now);
        if ($room===0 || $batch['next']>$now) { return; }
        $capacity=$this->db->get('float-scan-capacity');
        $slots=($capacity['batch']??null)===$batch['batch'] && ($capacity['at']??0)>=$now-40?(int)($capacity['slots']??0):0;
        // A single Live endpoint continues to process one paid allocation at a time.
        $count=min($room,$slots,max(0,(int)($capacity['width']??1)-count($batch['lanes'])));
        if ($count<1) {
            if (!$batch['lanes']) {
                $batch['error']='در انتظار سهمیهٔ آزاد یا آمادگی هر پنج نود Live. هنوز IP جدیدی ساخته نشده است.';
                $batch['next']=$now+8;
                $this->save($batch);
            }
            return;
        }
        try {
            $this->approveProvisioning($batch,$this->node($batch),$now);
            $pending=count(array_filter($batch['lanes'],static fn($lane)=>$lane['stage']==='creating'));
            $free=self::ACCOUNT_LIMIT-$this->api->floatingCount()-$pending;
        } catch (Throwable $failure) {
            $batch['error']=FleetEngine::error($failure);
            $batch['next']=$now+12;
            $this->save($batch);
            return;
        }
        if ($free<=0) {
            if (!$pending) {
                $batch['closeReason']='capacity';
                $this->save($batch);
            }
            return;
        }
        $this->db->set('float-scan-capacity',[]);
        for ($i=0;$i<min($count,$free);$i++) {
            if ($this->automation?->paused()) { break; }
            $name='mbscan-'.bin2hex(random_bytes(12));
            $batch['lanes'][$name]=['stage'=>'creating','name'=>$name,'createdAt'=>$now,'next'=>$now+4,'deadline'=>$now+300];
            $batch['windowEnds']??=$now+self::WINDOW_SECONDS;
            $batch['remaining']--;
            $batch['built']++;
            unset($batch['error']);
            // Persist each request separately before POST. Never replay a lost response.
            $this->save($batch);
            try {
                $this->api->hc('floating_ips',['type'=>'ipv4','home_location'=>$batch['loc'],'name'=>$name]);
            } catch (Throwable $failure) {
                $detail=FleetEngine::error($failure);
                $batch['lanes'][$name]['error']=$detail;
                $this->save($batch);
                Diagnostics::write($this->db->base,'fleet.scan_wait',['stage'=>'creating','detail'=>$detail]);
                break;
            }
        }
    }

    public function advance(int $now): void
    {
        $this->reconcileFreeDeletions($now);
        if ($this->automation?->paused()) { return; }
        $this->advanceVerification($now);
        if ($this->automation?->paused()) { return; }
        $this->advanceRun($this->processRequests($this->db->get('float-scan'),$now),$now);
    }

    public function advanceWhilePaused(int $now): void
    {
        $run=self::pausedBatch($this->db);
        if ($run) { $this->advanceRun($this->processRequests($run,$now,true),$now); }
    }

    private function advanceRun(array $run,int $now): void
    {
        if (($run['stage']??'')==='scanning') { $this->advanceBatch($run,$now); return; }
        if (in_array($run['stage']??null,['batch-publish','batch-publishing'],true) && !empty($run['lanes'])) {
            $run=$this->advanceLanes($run,$now);
        }
        if (!$this->automation?->paused()) { $this->advanceItem($run,$now); }
    }

    private function advanceItem(array $run,int $now): void
    {
        if (!$run || in_array($run['stage'],['done','hold'],true) || $run['next']>$now) { return; }
        try {
            $node=in_array($run['stage'],['batch-publish','batch-publishing','batch-delete','batch-deleting'],true)
                ?[]:$this->node($run);
            switch ($run['stage']) {
                case 'ready': $this->ready($run,$node,$now); break;
                case 'origin-release': $this->releaseOrigin($run,$node,$now); break;
                case 'origin-cleanup': $this->cleanupOrigin($run,$now); break;
                case 'verify-delete': $this->deleteVerifiedRetired($run,$now); break;
                case 'verify-delete-confirm': $this->confirmVerifiedRetired($run,$now); break;
                case 'creating': $this->findCreated($run,$now); break;
                case 'unassigned-new': $this->assign($run,$node,$now); break;
                case 'assigning': $this->attach($run,$node,$now); break;
                case 'attached-check': $this->startAttachedCheck($run,$node,$now); break;
                case 'live':
                    $result=$this->db->get('result:'.$run['fid']);
                    if (($result['ticket']??null)===$run['ticket']) {
                        if (isset($result['route'])) { $run['testRoute']=$result['route']; }
                        $entry=self::source($this->db,$run,$now);
                        $fresh=$entry && hash('sha256',$entry['source'])===$run['digest'] && $result['at']>=$now-120
                            && $result['at']<=$run['deadline'];
                        $answer=$fresh && in_array($result['answer'],['green','red','review'],true)?$result['answer']:'retry';
                        if ($fresh && is_array($result['networks']??null)) { $run['networks']=$result['networks']; }
                        if ($fresh && is_array($result['monitorNetworks']??null)) { $run['monitorNetworks']=$result['monitorNetworks']; }
                        if ($fresh && is_array($result['metrics']??null)) { $run['metrics']=$result['metrics']; }
                        if ($fresh && is_array($result['probes']??null)) { $run['probes']=$result['probes']; }
                        if (!isset($run['retiredAt']) && !empty($run['autoRetire']) && $answer==='red' && empty($run['firstRedTicket'])) {
                            $this->recordCheck($run+['answer'=>'red'],$now);
                            $run['firstRedTicket']=$run['ticket'];
                            $this->transition($run,'assigning',$now);
                            $run['next']=$now+20;
                            $this->save($run);
                            break;
                        }
                        if (in_array($answer,['retry','review'],true)) {
                            $run['detail']=$fresh?($result['detail']??'نتیجهٔ شبکه‌ها قطعی نبود.'):
                                'زمان یا تطابق کانفیگ و وضعیت سرور قابل تأیید نبود.';
                        }
                        if (!empty($run['inPlace'])) { $this->finishAttachedCheck($run,$node,$now,$answer); }
                        else { $this->detach($run,$node,$now,$answer); }
                    } elseif ($now>=$run['deadline']) {
                        $run['detail']='تا پایان مهلت، نتیجه‌ای از Live دریافت نشد.';
                        if (!empty($run['inPlace'])) { $this->finishAttachedCheck($run,$node,$now,'retry'); }
                        else { $this->detach($run,$node,$now,'retry'); }
                    }
                    break;
                case 'detaching': $this->cleanup($run,$node,$now); break;
                case 'batch-publish': $this->publishBatch($run,$now); break;
                case 'batch-publishing': $this->confirmBatchPublication($run,$now); break;
                case 'batch-delete': $this->deleteBatch($run,$now); break;
                case 'batch-deleting': $this->confirmBatchDeletion($run,$now); break;
                case 'publishing':
                    $f=$this->floating($run,[$run['name'],$run['readyName']],true);
                    if ($f['name']===$run['readyName']) { $this->complete($run,$now); }
                    else { $this->wait($run,$now); }
                    break;
            }
        } catch (Throwable $failure) {
            $latest=$this->db->get($this->verification??'float-scan');
            if ($this->lane!==null) {
                if (!isset($latest['lanes'][$this->lane])) { return; }
                $latest=array_replace($latest,$latest['lanes'][$this->lane]);
            }
            if ($latest['stage']==='done' || $latest['done']!==$run['done']) { return; }
            $run=$latest;
            $run['error']=FleetEngine::error($failure);
            if ($run['stage']==='ready') { $run['deadline']??=$now+180; }
            $this->wait($run,$now);
            Diagnostics::write($this->db->base,'fleet.scan_wait',['stage'=>$run['stage'],'detail'=>$run['error']]);
        }
    }
}
