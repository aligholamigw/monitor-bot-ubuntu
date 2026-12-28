<?php
declare(strict_types=1);

final class FleetFloatScan
{
    public const ACCOUNT_LIMIT=100;
    private const RETEST_DELAY=3600;
    private const WINDOW_SECONDS=3600;

    public function __construct(private FleetStore $db,private FleetApi $api) {}

    public static function isTemporary(string $name): bool
    {
        return preg_match('/^mbscan-[a-f0-9]{24}$/D',$name)===1;
    }

    public function view(int $offset=0,array $live=[]): array
    {
        $run=$this->db->get('float-scan');
        $total=(int)$this->db->sql('SELECT COUNT(*) FROM float_scan_results')->fetchColumn();
        $offset=max(0,min($offset,max(0,intdiv($total-1,20)*20)));
        $results=$this->db->sql('SELECT payload FROM float_scan_results ORDER BY at DESC,fid DESC LIMIT 20 OFFSET ?',[$offset])->fetchAll();
        $active=$live['floating_active']??$live['active']??[];
        $current=($active['purpose']??null)==='floating' && ($run['ticket']??null)===($active['ticket']??null)
            && ($run['fid']??null)===($active['fid']??null);
        $routes=[];
        foreach (['primary'=>$live,'backup'=>$live['backup']??[]] as $name=>$state) {
            if (empty($state['observed_at'])) { continue; }
            $routes[$name]=array_intersect_key($state,array_flip(['observed_at','observed_used','capacity','limit','scan_ceiling']));
            $routes[$name]['observed_used']=max($routes[$name]['observed_used']??0,
                count(array_filter($state['history']??[],static fn($at)=>$at>time()-3600)));
        }
        return ['run'=>array_intersect_key($run,array_flip(['stage','nodeName','loc','remaining','total','done','ip','next','error','name','retest','goal','green','red','budget','built','endReason','published','deleted',
                'createdAt','windowEnds','answer']))+
                ['testRoute'=>$current?(!empty($active['backup'])?'backup':'primary'):null,'testPhase'=>$current?($active['phase']??null):null],
            'results'=>array_map(static fn($row)=>json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR),$results),
            'offset'=>$offset,'total'=>$total,'routes'=>$routes];
    }

    private function save(array $run): void { $this->db->set('float-scan',$run); }

    private static function identity(array $node): array
    {
        return [$node['serverId'],$node['dns'],$node['hostKey'],$node['port'],$node['name'],$node['iface']];
    }

    private function node(array $run): array
    {
        $node=$this->api->cfg['nodes'][$run['node']]??null;
        ensureFleet($node && self::identity($node)===$run['identity'] && $node['user']==='root'
            && !$this->db->get('job:'.$run['node']) && !$this->db->get('reboot:'.$run['node']),
            'سرور تست تغییر کرده یا عملیات دیگری دارد.');
        return $node;
    }

    private static function source(FleetStore $db,array $run,int $now): ?array
    {
        $cfg=$db->settings();
        $node=$cfg['nodes'][$run['node']]??null;
        if (!$node || self::identity($node)!==$run['identity']) { return null; }
        $link=['node'=>$run['node'],'entry'=>$run['entry'],'sid'=>$node['serverId'],'dns'=>$node['dns'],
            'hostPin'=>hash('sha256',$node['hostKey'])];
        return (new FleetReview($db,new FleetApi($cfg,$db->base)))->matched($link,$node,$db->get('state:'.$run['node']),$now);
    }

    public static function intent(FleetStore $db,int $now): ?array
    {
        $run=$db->get('float-scan');
        if (($run['stage']??'')!=='live' || $run['deadline']<=$now) { return null; }
        if (($db->get('result:'.$run['fid'])['ticket']??null)===$run['ticket']) { return null; }
        $entry=self::source($db,$run,$now);
        if (!$entry || hash('sha256',$entry['source'])!==$run['digest']) { return null; }
        return [['purpose'=>'floating','ip'=>$run['ip'],'domain'=>null,'fid'=>$run['fid'],'ticket'=>$run['ticket']],$entry['source']];
    }

    public function start(string $nodeId,string $entry,string $location,int $count,int $retest,int $now,?int $budget=null): void
    {
        $previous=$this->db->get('float-scan');
        ensureFleet(!isset($previous['stage']) || $previous['stage']==='done','ابتدا اسکن جاری را تکمیل کنید.');
        $node=$this->api->cfg['nodes'][$nodeId]??null;
        if ($retest>0) {
            $raw=$this->db->sql('SELECT payload FROM float_scan_results WHERE fid=?',[$retest])->fetchColumn();
            $item=$raw!==false?json_decode($raw,true,16,JSON_THROW_ON_ERROR):null;
            ensureFleet($item && empty($item['deletedAt']) && in_array($item['answer'],['red','retry'],true) && $item['retryAt']<=$now,
                'IP برای بازآزمایی آماده نیست.');
            $nodeId=$item['node'];
            $entry=$item['entry'];
            $location=$item['loc'];
            $count=1;
            $node=$this->api->cfg['nodes'][$nodeId]??null;
            ensureFleet($node && $node['serverId']===$item['sid'],'مقصد اصلی بازآزمایی تغییر کرده است.');
        }
        ensureFleet($node && $node['mode']==='live' && $node['user']==='root' && $count>=1 && $count<=self::ACCOUNT_LIMIT,
            'سرور تست واقعی با SSH کاربر root و هدف ۱ تا ۱۰۰ IP سالم را انتخاب کنید.');
        $server=$this->api->server($node,$this->api->inventory());
        $locations=array_column($this->api->floatingLocations(),null,'name');
        ensureFleet(($locations[$location]['network_zone']??null)===$server['zone'],'لوکیشن باید در منطقهٔ شبکهٔ سرور باشد.');
        $run=['stage'=>'ready','node'=>$nodeId,'nodeName'=>$node['name'],'loc'=>$location,'entry'=>$entry,
            'identity'=>self::identity($node),'zone'=>$server['zone'],'prefix'=>$this->api->cfg['prefix'],
            'remaining'=>$count,'total'=>$count,'done'=>0,'next'=>$now,'retest'=>$retest];
        ensureFleet(($run['prefix']??'')!=='' && self::source($this->db,$run,$now)!==null,
            'کانفیگ فعال، IP فعلی و سلامت تازهٔ سرور تست باید در مانیتورینگ تأیید شوند.');
        $this->api->ssh($node,$server);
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
                'firstHour'=>true]);
        }
        $this->save($run);
    }

    public function stop(int $now): void
    {
        $run=$this->db->get('float-scan');
        ensureFleet($run && $run['stage']!=='done','اسکن فعالی وجود ندارد.');
        $run['remaining']=0;
        if (isset($run['batch']) && !isset($run['endReason'])) { $run['stopRequested']=true; }
        if ($run['stage']==='ready' && !isset($run['batch'])) { $run['stage']='done'; }
        $run['next']=$now;
        $this->save($run);
    }

    public function resume(int $now): void
    {
        $run=$this->db->get('float-scan');
        ensureFleet(($run['stage']??'')==='hold' && isset($run['resume']),'عملیات در وضعیت بررسی دستی نیست.');
        $run['stage']=$run['resume'];
        $run['next']=$now;
        $run['deadline']=$now+180;
        unset($run['error']);
        $this->save($run);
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
            if (isset($run['batch'])) { $this->finishBatch($run,$now,!empty($run['stopRequested'])?'stopped':'budget'); }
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
        $entry=self::source($this->db,$run,$now);
        ensureFleet($entry!==null,'در انتظار کانفیگ منطبق و وضعیت سالم سرور تست هستیم.');
        $server=$this->api->server($node,$this->api->inventory());
        $active=$this->db->get('state:'.$run['node'])['ip']??'';
        ensureFleet($this->api->record($node)['content']===$active && $server['zone']===$run['zone']
            && $this->api->cfg['prefix']===$run['prefix'],'DNS، منطقه یا پیشوند مخزن تغییر کرده است.');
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
        $this->transition($run,'unassigned-new',$now);
    }

    private function assign(array &$run,array $node,int $now): void
    {
        ensureFleet(self::source($this->db,$run,$now)!==null,'در انتظار سلامت سرور تست هستیم.');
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
            $this->detach($run,$node,$now,'retry');
            return;
        }
        $server=$this->api->server($node,$this->api->inventory());
        $this->api->restoreFloating($node,$server,[$run['ip']]);
        $run['ticket']=bin2hex(random_bytes(12));
        $run['digest']=hash('sha256',$entry['source']);
        $this->db->set('result:'.$run['fid'],[]);
        $liveTimeout=isset($run['windowEnds'])?max(30,min(600,$run['windowEnds']-$now-self::cleanupLead($run))):600;
        $this->transition($run,'live',$now,$liveTimeout);
    }

    private function detach(array &$run,array $node,int $now,string $answer): void
    {
        $f=$this->floating($run);
        ensureFleet($f['server']===$node['serverId'] && $this->api->record($node)['content']!==$run['ip'],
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
        ensureFleet($this->api->record($node)['content']!==$run['ip'],'آدرس تست در DNS به کار رفته است.');
        $this->api->checkUnused($run['ip']);
        $inventory=$this->api->inventory();
        $server=$this->api->server($node,$inventory);
        $assigned=array_column(array_filter($inventory['floats'],static fn($f)=>$f['server']===$server['id'] && !$f['blocked']),'ip');
        $result=$this->api->persistFloating($node,$server,$assigned,[$run['ip']]);
        ensureFleet(!in_array($run['ip'],$result['present'],true),'پاک‌سازی IP روی سرور تأیید نشد.');
        if (isset($run['batch'])) {
            $this->complete($run,$now);
            return;
        }
        if ($run['answer']==='green' && $run['prefix']===$this->api->cfg['prefix']) {
            $this->floating($run,[],true);
            $run['readyName']=$run['prefix'].'scan-'.substr($run['name'],7);
            $this->transition($run,'publishing',$now);
            $this->api->renameFloating($run['fid'],$run['readyName']);
            return;
        }
        if ($run['answer']==='green') { $run['answer']='retry'; }
        $this->complete($run,$now);
    }

    private function complete(array $run,int $now): void
    {
        $result=array_intersect_key($run,array_flip(['fid','ip','name','loc','node','nodeName','entry','answer','testedAt','evidence','batch','createdAt']));
        $result['sid']=$run['identity'][0];
        $result['retryAt']=$run['testedAt']+self::RETEST_DELAY;
        if ($run['answer']==='green' && isset($run['readyName'])) { $result['name']=$run['readyName']; }
        if (isset($run['batch']) && $run['answer']==='green') { $result['pendingPublish']=true; }
        $db=$this->db;
        $db->db->beginTransaction();
        try {
            $db->sql('INSERT OR REPLACE INTO float_scan_results(fid,at,payload) VALUES(?,?,?)',
                [$run['fid'],$now,json_encode($result,JSON_THROW_ON_ERROR)]);
            $db->set('result:'.$run['fid'],[]);
            $run['done']++;
            if (isset($run['batch'])) {
                if ($run['answer']==='green') { $run['green']++; $run['greenIds'][]=$run['fid']; }
                if ($run['answer']==='red') { $run['red']++; $run['redIds'][]=$run['fid']; }
                $reason=match(true) {
                    $run['green']>=$run['goal']=>'goal',
                    !empty($run['stopRequested'])=>'stopped',
                    self::nearEnd($run,$now)=>'time',
                    $run['answer']==='retry'=>'inconclusive',
                    $run['remaining']===0=>'budget',
                    default=>null,
                };
                $this->clearCurrent($run);
                if ($reason!==null) { $this->finishBatch($run,$now,$reason); }
                else { $this->transition($run,'ready',$now); }
            } elseif (!$run['retest'] && $run['answer']!=='retry' && $run['remaining']>0) {
                $this->clearCurrent($run);
                $this->transition($run,'ready',$now);
            } else {
                $run['stage']='done';
                $this->save($run);
            }
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
        if ($result['answer']==='green' && empty($result['pendingPublish'])) { (new FleetEngine($db,$this->api))->refreshPool(); }
    }

    private function clearCurrent(array &$run): void
    {
        foreach (['fid','ip','name','ticket','digest','answer','testedAt','readyName','evidence','createdAt'] as $key) { unset($run[$key]); }
    }

    private static function cleanupLead(array $run): int
    {
        return 90+12*(count($run['greenIds']??[])+count($run['redIds']??[])+1);
    }

    private static function nearEnd(array $run,int $now): bool
    {
        return isset($run['windowEnds']) && $now+max(240,self::cleanupLead($run)+150)>=$run['windowEnds'];
    }

    private function finishBatch(array &$run,int $now,string $reason): void
    {
        $run['endReason']=$reason;
        $run['remaining']=0;
        $this->transition($run,'batch-publish',$now);
    }

    private function batchItem(array $run,int $fid,string $answer): array
    {
        $payload=$this->db->sql('SELECT payload FROM float_scan_results WHERE fid=?',[$fid])->fetchColumn();
        $item=$payload!==false?json_decode($payload,true,16,JSON_THROW_ON_ERROR):[];
        ensureFleet(($item['batch']??null)===$run['batch'] && ($item['sid']??null)===$run['identity'][0]
            && ($item['answer']??null)===$answer && is_string($item['name']??null)
            && self::isTemporary($item['name']) && empty($item['deletedAt']),'سابقهٔ IP با این اسکن منطبق نیست.');
        return $item;
    }

    private function publishBatch(array &$run,int $now): void
    {
        if (!$run['greenIds']) { $this->transition($run,'batch-delete',$now); return; }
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
    }

    private function deleteBatch(array &$run,int $now): void
    {
        if (!in_array($run['endReason'],['goal','time'],true) || !$run['redIds']) {
            $run['stage']='done';
            $this->save($run);
            (new FleetEngine($this->db,$this->api))->refreshPool();
            return;
        }
        $item=$this->batchItem($run,$run['redIds'][0],'red');
        $remote=$this->floating($item,[],true);
        ensureFleet(($remote['protection']['delete']??true)===false && !empty($item['evidence']),
            'محافظت هتزنر یا نبود سابقهٔ تست مانع حذف IP شد.');
        $this->api->checkUnused($item['ip']);
        $run['fid']=$item['fid']; $run['ip']=$item['ip'];
        $this->transition($run,'batch-deleting',$now);
        $this->api->retireFloat($item['fid'],true);
    }

    private function confirmBatchDeletion(array &$run,int $now): void
    {
        $item=$this->batchItem($run,$run['redIds'][0],'red');
        foreach ($this->api->inventory()['floats'] as $f) {
            if ($f['id']===$item['fid'] || $f['ip']===$item['ip']) { $this->wait($run,$now); return; }
        }
        $item['deletedAt']=$now;
        $run['deleted']++;
        array_shift($run['redIds']);
        $this->clearCurrent($run);
        $this->finishBatchItem($run,$item,'batch-delete',$now);
    }

    private function finishBatchItem(array &$run,array $item,string $next,int $now): void
    {
        $db=$this->db;
        $db->db->beginTransaction();
        try {
            $db->sql('UPDATE float_scan_results SET payload=? WHERE fid=?',[json_encode($item,JSON_THROW_ON_ERROR),$item['fid']]);
            if (!empty($item['deletedAt'])) { $db->recordFloatDeletion($item['evidence'],$item['deletedAt']); }
            $this->transition($run,$next,$now);
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
    }

    public function advance(int $now): void
    {
        $run=$this->db->get('float-scan');
        if (!$run || in_array($run['stage'],['done','hold'],true) || $run['next']>$now) { return; }
        try {
            $node=$this->node($run);
            switch ($run['stage']) {
                case 'ready': $this->ready($run,$node,$now); break;
                case 'creating': $this->findCreated($run,$now); break;
                case 'unassigned-new': $this->assign($run,$node,$now); break;
                case 'assigning': $this->attach($run,$node,$now); break;
                case 'live':
                    $result=$this->db->get('result:'.$run['fid']);
                    if ($now>=$run['deadline']) { $this->detach($run,$node,$now,'retry'); break; }
                    if (($result['ticket']??null)===$run['ticket']) {
                        $entry=self::source($this->db,$run,$now);
                        $fresh=$entry && hash('sha256',$entry['source'])===$run['digest'] && $result['at']>=$now-120;
                        $answer=$fresh && in_array($result['answer'],['green','red'],true)?$result['answer']:'retry';
                        $this->detach($run,$node,$now,$answer);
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
            $latest=$this->db->get('float-scan');
            if ($latest['stage']==='done' || $latest['done']!==$run['done']) { return; }
            $run=$latest;
            $run['error']=FleetEngine::error($failure);
            if ($run['stage']==='ready') { $run['deadline']??=$now+180; }
            $this->wait($run,$now);
            Diagnostics::write($this->db->base,'fleet.scan_wait',['stage'=>$run['stage'],'detail'=>$run['error']]);
        }
    }
}
