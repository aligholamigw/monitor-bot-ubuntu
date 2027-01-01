<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-api.php';
require_once __DIR__.'/fleet-review.php';
require_once __DIR__.'/fleet-float-scan.php';
require_once __DIR__.'/fleet-signals.php';
require_once __DIR__.'/fleet-recovery.php';
require_once __DIR__.'/fleet-floating-sync.php';
require_once __DIR__.'/fleet-fast-edge.php';
require_once __DIR__.'/fleet-pasarguard.php';
require_once __DIR__.'/server-telemetry.php';

final class FleetEngine {
    use FleetSignals, FleetRecovery, FleetFloatingSync, FleetFastEdge, FleetPasarGuard;
    const WORKERS=['mci-thr','mkh-thr','rightel','mtn-mashhad','mtn-asiatech'];
    public const REBOOT_MESSAGES=[
        'manual'=>'درخواست دستی ری‌بوت ثبت شد.',
        'after_rotation'=>'پس از تعویض شناور، قطعی ادامه داشت. درخواست یک ری‌بوت و بازیابی شناورها ثبت شد.',
        'after_outage_repair'=>'اختلال بعد از ترمیم سرویس ادامه دارد. درخواست ری‌بوت ثبت شد.',
    ];
    public function __construct(public FleetStore $db,public FleetApi $api,private ?AutomationPause $automation=null) {}
    public static function domainAwaiting(array $n,array $st): bool {
        return !empty($n['domainPending']) && ($st['domain_verified']??null)!==$n['domainPending'];
    }
    private static function domainSampleReady(array $n,array $signal,int $now): bool {
        $move=$n['domainPending'];
        if ($signal['ip']!==$move['ip']) { return false; }
        $ready=[];
        foreach ($signal['rows'] as $row) {
            if (($row['ip']??'')!==$move['ip']) { continue; }
            foreach (array_values($row['sample_times']) as $i=>$sample) {
                if ($row['values'][$i]!=='missing' && $sample>max($move['at'],$now-180)) { $ready[$row['host']]=true; }
            }
        }
        return !array_diff($n['hosts'],array_keys($ready));
    }
    public static function error(Throwable $e): string {
        return $e instanceof FleetError ? $e->getMessage() : ($e instanceof HttpFailure?'HTTP '.$e->status.' / cURL '.$e->curlCode:'پاسخ یا اتصال معتبر نیست.');
    }
    public static function drop(array &$st,array $edge,array $n,int $time): string {
        $old=$st['edge']??[];
        if (empty($edge['stamp']) || ($old['stamp']??'')===$edge['stamp']) {
            $st['low']=0;
            return 'stale';
        }
        if (($old['at']??0)<$time-45) { $st['low']=0; }
        $st['edge']=$edge+['at'=>$time];
        $base=$st['incident']['base']??$st['traffic_baseline']??$edge['base'];
        $low=$base>=10 && $edge['mbps']<=$base*(1-$n['drop']/100);
        $st['low']=$low?($st['low']??0)+1:0;
        if (!empty($st['incident']) && $edge['mbps']>=$base*0.8) {
            unset($st['incident']);
            return 'recovered';
        }
        if ($st['low']<2 || $time<($st['grace']??0)) { return 'watch'; }
        $st['incident']??=['base'=>$base,'since'=>$time];
        return 'persistent';
    }
    public static function pool(array $inventory,string $prefix,array $used,array $quality=[]): array {
        $list=array_filter($inventory['floats']??[],fn($f)=>$prefix!=='' && str_starts_with($f['name'],$prefix)
            && !FleetFloatScan::isTemporary($f['name'])
            && $f['server']===null && !$f['blocked'] && !isset($used[$f['ip']]) && $f['zone']!=='');
        usort($list,static function(array $a,array $b) use ($quality): int {
            $rank=static function(array $f) use ($quality): array {
                $q=$quality[$f['id']]??[];
                if (($q['ip']??null)!==$f['ip'] || ($q['answer']??null)!=='green') { return [0,0,0,0,0,0]; }
                $greenNetworks=array_keys($q['networks']??[],'green',true);
                $green=count($greenNetworks);
                $samples=$q['metrics']??[];
                $uploads=array_column($samples,'upload');
                $latencies=array_column($samples,'latency');
                $both=count(array_keys($q['probes']['upload']??[],'green',true))===5
                    && count(array_keys($q['probes']['download']??[],'green',true))===5;
                return [$both?4:($green===5?3:(!empty($q['manualApprovedAt'])?1:2)),count(array_intersect($greenNetworks,LiveResult::PRIMARY)),$green,
                    $uploads?array_sum($uploads)/count($uploads):0,
                    $latencies?-array_sum($latencies)/count($latencies):-PHP_INT_MAX,$q['testedAt']??0];
            };
            return ($rank($b)<=>$rank($a)) ?: strnatcasecmp($a['name'],$b['name']);
        });
        return $list;
    }
    public function refreshPool(): array {
        $inv=$this->api->inventory();
        $this->db->set('inventory',$inv);
        $pool=self::pool($inv,$this->api->cfg['prefix'],$this->db->get('used'));
        Diagnostics::write($this->db->base,'fleet.pool',['servers'=>count($inv['servers']),
            'floating_total'=>count($inv['floats']),'available'=>count($pool),'available_by_zone'=>array_count_values(array_column($pool,'zone'))]);
        $state=count($pool)===0?'empty':(count($pool)<=2?'low':'ok');
        if ($state!=='ok' && $state!==$this->db->get('stock','')) {
            $this->db->event('Hetzner','stock','موجودی کم است • '.count($pool).' آی‌پی شناور آزاد');
        }
        $this->db->set('stock',$state);
        return $inv;
    }
    public function manualRestart(string $id,array $n): void {
        $db=$this->db;
        ensureFleet($n['edge'] && !$db->get('job:'.$id) && !$db->get('reboot:'.$id),
            'ری‌استارت در عملیات ناتمام یا روی سرور مستقیم مجاز نیست.');
        $state=$db->get('state:'.$id);
        ensureFleet(time()>=($state['restart_at']??0)+90,'کمی صبر کنید و وضعیت درخواست قبلی را بررسی کنید.');
        $server=$this->api->server($n,$this->api->inventory());
        $now=time();
        $state['restart_at']=$now;
        $state['grace']=max($now+180,$state['grace']??0);
        $state['streak']=$state['low']=0;
        unset($state['incident']);
        $db->set('state:'.$id,$state);
        $db->event($n['name'],'restart-request','درخواست دستی راه‌اندازی مجدد HAProxy ثبت شد.',false);
        try {
            $this->api->restartHaproxy($n,$server);
        } catch (Throwable $e) {
            $db->event($n['name'],'restart-error',self::error($e));
            throw $e;
        }
        $db->event($n['name'],'restart','HAProxy دستی راه‌اندازی مجدد شد و وضعیت فعال تأیید شد.');
    }
    public function manualCurrent(string $id,array $n): string
    {
        return $this->manualContext($id,$n)[0];
    }

    public function manualChoices(string $id,array $node): array
    {
        [$ip,$inventory,$server]=$this->manualContext($id,$node);
        $quality=FleetFloatScan::quality($this->db,$inventory);
        $pool=$this->compatiblePool($inventory,$server['zone'],$quality);
        $history=FleetFloatScan::testHistory($this->db,['floats'=>$pool],true);
        return ['ip'=>$ip,'choices'=>array_map(static fn($f)=>array_intersect_key($f,array_flip(['id','ip','name','zone']))+
            ['quality'=>$quality[$f['id']]??null,'tests'=>$history[$f['id']]??[]],$pool)];
    }

    private function manualContext(string $id,array $n): array
    {
        ensureFleet($n['mode']==='live' && $n['user']==='root' && !$this->db->get('job:'.$id) && !$this->db->get('reboot:'.$id),
            'تعویض دستی به حالت واقعی، اتصال root و نبود عملیات ناتمام نیاز دارد.');
        $inv=$this->api->inventory();
        $server=$this->api->server($n,$inv);
        $ip=$this->api->record($n)['content'];
        ensureFleet(count(array_filter($inv['floats'],static fn($f)=>$f['ip']===$ip && $f['server']===$server['id'] && !$f['blocked']))===1,
            'IP روی DNS باید یک شناور متصل به همین سرور باشد.');
        return [$ip,$inv,$server];
    }

    public function manualRotate(string $id,array $n,string $expected,?int $selected=null): void
    {
        ensureFleet(App::publicIPv4($expected) && $n['mode']==='live' && $n['user']==='root'
            && !$this->db->get('job:'.$id) && !$this->db->get('reboot:'.$id),
            'تعویض دستی به IP تأییدشده و نبود عملیات ناتمام نیاز دارد.');
        $st=$this->db->get('state:'.$id);
        $this->rotate($id,$n,$st,$expected,$selected);
    }

    private function compatiblePool(array $inventory,string $zone,array $quality): array
    {
        $requested=array_fill_keys(array_column(FleetFloatScan::verificationInbox($this->db),'ip'),true);
        $pool=self::pool($inventory,$this->api->cfg['prefix'],$this->db->get('used')+$requested,$quality);
        return array_values(array_filter($pool,static fn($f)=>$f['zone']===$zone));
    }

    private function rotate(string $id,array $n,array &$st,?string $manualIp=null,?int $selected=null): void {
        $api=$this->api; $db=$this->db;
        $inv=$this->refreshPool(); $server=$api->server($n,$inv);
        $record=$api->record($n); $old=$record['content'];
        ensureFleet($old===($manualIp??($st['ip']??null)),'IP مورد انتظار با رکورد فعلی یکسان نیست.');
        $assigned=array_values(array_filter($inv['floats'],fn($f)=>$f['server']===$server['id'] && $f['ip']===$old && !$f['blocked']));
        ensureFleet(count($assigned)===1 || ($manualIp===null && $old===$server['ip']),'IP فعلی روی همین سرور هتزنر تأیید نشد.');
        if ($manualIp!==null) {
            $review=$db->get('reviews')[$assigned[0]['id']]??[];
            ensureFleet(!in_array($review['stage']??'',['checking','pending','hold'],true),'این شناور در عملیات دیگری است.');
        }
        $quality=FleetFloatScan::quality($db,$inv);
        $pool=$this->compatiblePool($inv,$server['zone'],$quality);
        $candidate=$selected===null?($pool[0]??null):(array_column($pool,null,'id')[$selected]??null);
        ensureFleet($candidate!==null,$selected===null?'مخزن IP سازگار با منطقهٔ سرور خالی است.':
            'IP انتخابی دیگر آزاد یا سازگار نیست. فهرست جایگزین‌ها را دوباره باز کنید.');
        $api->ssh($n,$server);
        $new=$candidate['ip']; $fid=$candidate['id'];
        $fresh=$api->hc("floating_ips/$fid")['floating_ip']??[];
        ensureFleet(array_key_exists('server',$fresh) && $fresh['server']===null && ($fresh['blocked']??true)===false
            && $fresh['ip']===$new && $fresh['name']===$candidate['name'],'وضعیت IP انتخابی تغییر کرد.');
        if ($manualIp!==null) { $api->checkUnused($new); }
        ensureFleet($manualIp!==null || self::filterConfirmed($st,$n,time()) || ($n['edge'] && self::targetedAfterReload($st,time())),
            'تست‌ها پیش از تخصیص منقضی شدند.');
        $job=['old'=>$old,'previousFid'=>$assigned[0]['id']??null,'new'=>$new,'fid'=>$fid,'sid'=>$server['id'],'record'=>$record['id'],'dns'=>$n['dns'],'stage'=>'assign','at'=>time()];
        if ($assigned) { $job['oldName']=$assigned[0]['name']; }
        if ($manualIp!==null) { $job['manual']=true; }
        if ($manualIp===null && !empty($n['edge'])) {
            $traffic=$st['edge']??[];
            $baseline=$st['incident']['base']??$st['traffic_baseline']??$traffic['base']??0;
            $drop=($traffic['at']??0)>=time()-45 && $baseline>=10
                && ($traffic['mbps']??INF)<=$baseline*(1-($n['drop']??50)/100);
            if ($drop) { $job['edgeDrop']=true; }
        }
        $proof=$quality[$fid]??[];
        if (($proof['ip']??null)===$new && count(array_keys($proof['networks']??[],'green',true))===5) { $job['testedGreen']=true; }
        $used=$db->get('used');
        $used[$new]=$used[$old]=$id;
        $db->db->beginTransaction();
        try {
            $db->set('used',$used); $db->set('job:'.$id,$job);
            $db->event($n['name'],'reserve',"$old → $new • رزرو شد",false);
            $db->db->commit();
        } catch(Throwable $e) { $db->db->rollBack(); throw $e; }
        $action=$api->hc("floating_ips/$fid/actions/assign",['server'=>$server['id']])['action']??[];
        ensureFleet(!empty($action['id']) && ($action['status']??'')!=='error','تخصیص هتزنر تأیید نشد.');
        $job['action']=(int)$action['id']; $job['stage']='wait'; $db->set('job:'.$id,$job);
        $db->event($n['name'],'assign-request','درخواست تخصیص شناور '.$new.' در هتزنر ثبت شد.',false);
        for ($i=0;$i<6 && ($action['status']??'')==='running';$i++) {
            sleep(1); $action=$api->hc('floating_ips/actions/'.$job['action'])['action']??[];
        }
        ensureFleet(($action['status']??'')==='success','تخصیص هنوز تأیید نشده است. وضعیت هتزنر را بررسی کنید.');
        $db->event($n['name'],'assign-confirmed','تخصیص شناور '.$new.' در API هتزنر تأیید شد.',false);
        $this->complete($id,$n,$st,$job,$server);
    }
    public function complete(string $id,array $n,array &$st,array $job,?array $server=null): void {
        $api=$this->api; $db=$this->db;
        $server??=$api->server($n,$api->inventory());
        $f=$api->hc('floating_ips/'.$job['fid'])['floating_ip']??[];
        ensureFleet($n['mode']==='live' && $n['dns']===$job['dns'] && $server['id']===$job['sid'] && ($f['server']??null)===$server['id']
            && ($f['ip']??null)===$job['new'] && ($f['blocked']??true)===false,'مالکیت IP یا مقصد عملیات تأیید نشد.');
        $job['stage']='ssh'; $db->set('job:'.$id,$job);
        $api->ssh($n,$server,$job['new']);
        $a=$api->record($n);
        ensureFleet($a['id']===$job['record'] && in_array($a['content'],[$job['old'],$job['new']],true),'DNS خارج از ربات تغییر کرده است.');
        if ($a['content']===$job['old']) {
            ensureFleet(time()-$job['at']<=900 && (!empty($job['manual']) || (($st['ip']??'')===$job['old']
                && (self::filterConfirmed($st,$n,time()) || ($n['edge'] && self::targetedAfterReload($st,time()))))),
                'شواهد قبلی منقضی شده‌اند. رکورد تغییر نکرد.');
            $job['stage']='dns'; $db->set('job:'.$id,$job);
            $db->event($n['name'],'dns-request',$n['dns'].' • '.$job['old'].' → '.$job['new'],false);
            $api->patch($n,$a['id'],$job['new']);
            ensureFleet($api->record($n)['content']===$job['new'],'بازخوانی DNS تأیید نشد.');
        }
        $db->set('dns:'.$id,['domain'=>$n['dns'],'ip'=>$job['new'],'at'=>time()]);
        $st['grace']=time()+max(600,180+(int)($a['ttl']??0)); $st['streak']=0; $st['low']=0;
        $st['lastChange']=time(); $st['newIp']=$job['new']; $st['last_rotated_ip']=$job['new'];
        unset($st['incident'],$st['error']);
        $edgeWatch=!empty($n['edge']) && !empty($job['previousFid']) && isset($job['oldName']);
        if ($edgeWatch) {
            $st['rotationWatch']=$this->newRotationWatch($id,$n,$job,$a,time());
        }
        $db->db->beginTransaction();
        try {
            $db->set('state:'.$id,$st); $db->set('job:'.$id,[]);
            $db->set('retired:'.$job['new'],['active'=>true,'id'=>'']);
            $retired=['id'=>$id,'sid'=>$server['id'],'fid'=>$job['previousFid']??null,'at'=>$st['lastChange'],'dns'=>$n['dns']];
            $retired['detectedAt']=empty($job['manual'])?min($retired['at'],(int)($job['at']??$retired['at'])):$retired['at'];
            if (!empty($job['previousFid']) && isset($job['oldName'])
                && in_array(FleetFloatScan::retiredPolicy($db,$id),['release','delete'],true)) {
                $retired['cross']=true;
                (new FleetFloatScan($db,$api))->queueRetired($id,$n,$job+['retiredAt'=>$retired['detectedAt']],$retired['at']);
            }
            $db->set('retired:'.$job['old'],$retired);
            $db->event($n['name'],'rotate',$n['dns']."\n".$job['old'].' → '.$job['new'].' • DNS تأیید شد');
            $db->db->commit();
        } catch(Throwable $e) { $db->db->rollBack(); throw $e; }
    }
    public function repair(string $id,array $n,string $expected,int $now,array &$st): bool {
        ensureFleet($n['mode']==='live' && !$this->db->get('job:'.$id) && !$this->db->get('reboot:'.$id),
            'ترمیم فقط در حالت خودکار و بدون عملیات ناتمام مجاز است.');
        $inv=$this->api->inventory();
        $server=$this->api->server($n,$inv);
        $ip=$this->api->record($n)['content'];
        $ips=self::assignedIps($inv,$server,$ip);
        ensureFleet($ip===$expected && ($ip===$server['ip'] || in_array($ip,$ips,true)),
            'ترمیم متوقف شد. IP مانیتورینگ، DNS و مالکیت شناور تطبیق ندارند.');
        $added=$this->api->restoreFloating($n,$server,$ips);
        $st['ipCheck']=['at'=>$now,'ip'=>$ip,'added'=>$added,'ips'=>$ips];
        unset($st['repairError']);
        if ($added) {
            $st['grace']=max($st['grace']??0,$now+180);
            $st['streak']=0; $st['low']=0;
            $st['repairAt']=$now; $st['newIp']=$ip;
            unset($st['incident']);
            $this->db->event($n['name'],'repair','IP روی کارت شبکه نبود و دوباره ثبت شد • '.$ip."\nDNS و مخزن تغییری نکردند.");
        }
        $this->db->set('state:'.$id,$st);
        return $added;
    }
    public function tick(array $feeds,int $now,bool $observeOnly=false): void {
        $db=$this->db;
        if (!$observeOnly) { $this->watchReboots($now); }
        foreach($this->api->cfg['nodes'] as $id=>$n) {
            $readOnly=$observeOnly || $this->automation?->paused();
            $st=$db->get('state:'.$id); $previous=$st['error']??'';
            $job=$db->get('job:'.$id);
            $before=$st['streak']??0;
            $previousRows=$st['rows']??null;
            $decision='monitor';
            try {
                $signal=self::signal($n,$feeds,$now);
                if (self::domainAwaiting($n,$st) && self::domainSampleReady($n,$signal,$now)) {
                    $st['domain_verified']=$n['domainPending'];
                    $db->event($n['name'],'domain-ready','دامنه و IP جدید در پایش تأیید شدند.',false);
                }
                $domainWaiting=self::domainAwaiting($n,$st);
                if ($domainWaiting) { $n['mode']='observe'; }
                self::countRound($st,$signal,max($n['floor'],$st['grace']??0));
                // Reach the primary IP even when the edge panel went down with the floating IP.
                $rebootPending=(bool)$db->get('reboot:'.$id);
                $liveEdge=!$readOnly && $n['edge'] && $n['mode']==='live' && !$job && !$rebootPending && $now>=($st['grace']??0);
                if ($st['signal']==='healthy' && isset($st['newIp']) && $st['ip']===$st['newIp']
                    && min(array_column($st['votes'],'ts'))>max($st['lastChange']??0,$st['repairAt']??0)) {
                    unset($st['newIp']); $db->event($n['name'],'recover','سلامت IP جدید تأیید شد.');
                }
                if ($st['signal']==='healthy' && isset($st['await_monitor_after_reboot'])
                    && min(array_column($st['votes'],'ts'))>$st['await_monitor_after_reboot']) {
                    unset($st['await_monitor_after_reboot']);
                    $db->event($n['name'],'reboot-healthy','بعد از ری‌بوت، پایش تازه سلامت مسیرها را تأیید کرد.');
                }
                if ($st['signal']==='healthy') { unset($st['alarm']); }
                if (isset($st['early_haproxy']) && (($st['early_haproxy']['ip']??'')!==$st['ip']
                    || ($st['signal']==='healthy' && min(array_column($st['votes'],'ts'))>$st['early_haproxy']['at']
                        && empty($st['traffic_drop_active'])))) {
                    unset($st['early_haproxy']);
                }
                $phase='direct'; $edgeError=null;
                $pasarReason=null;
                if ($n['edge'] && (!$rebootPending || $readOnly)) {
                    $st['traffic_baseline']=$this->trafficBaseline($id,$now);
                    if ($liveEdge && !$this->automation?->paused() && self::edgeWarning($st,$now,$n['floor'])!==null) {
                        $this->earlyHaproxy($id,$n,$st,null,$now);
                    }
                    try {
                        $edge=$this->api->edge($n);
                        if ($liveEdge && !$this->automation?->paused()) { $this->earlyHaproxy($id,$n,$st,$edge,$now); }
                        $reference=$st['incident']['base']??$st['traffic_baseline']??$edge['base'];
                        if (isset($st['early_haproxy']) && !$st['early_haproxy']['baseline']) {
                            $st['early_haproxy']['baseline']=$reference;
                        }
                        if ($reference>0 && $edge['mbps']>=$reference*0.8) { unset($st['traffic_drop_active']); }
                        $pasarReason=self::pasarGuardReason($n,$st,$st['traffic_baseline'],$edge,$now);
                        $phase=self::drop($st,$edge,$n,$now);
                        if ($phase==='recovered') { $db->event($n['name'],'recover','ترافیک HAProxy بازیابی شد.',false); }
                        if ($phase!=='stale') {
                            $db->sql('INSERT OR REPLACE INTO metrics VALUES(?,?,?,?)',[$now,$id,$edge['mbps'],$edge['base']]);
                            try {
                                (new ServerTelemetry($db))->write('edge:'.$id,$now,[
                                    'rx'=>isset($edge['download_mbs'])?$edge['download_mbs']*1000000:null,
                                    'tx'=>isset($edge['upload_mbs'])?$edge['upload_mbs']*1000000:null,
                                    'ram'=>ServerTelemetry::number($edge['memory']??null,100),
                                ],true);
                            } catch (Throwable $failure) {
                                Diagnostics::write($db->base,'telemetry.edge_error',Diagnostics::error($failure));
                            }
                        }
                    } catch (Throwable $e) {
                        $phase='edge_unavailable';
                        $edgeError=self::error($e);
                    }
                    $pasarReason??=self::pasarGuardReason($n,$st,$st['traffic_baseline'],null,$now);
                }
                $st['phase']=$phase;
                $st['edge_error']=$edgeError;
                if ($readOnly || $this->automation?->paused()) {
                    $db->set('state:'.$id,$st);
                    continue;
                }
                $watching=!$domainWaiting && !$job && $n['mode']==='live' && $this->watchRotatedEdge($id,$n,$st,$now);
                if (!$watching && $pasarReason!==null && !$rebootPending && !$job && $n['mode']==='live') {
                    $this->queuePasarGuard($id,$n,$pasarReason,$now);
                }
                if (!$watching && !$domainWaiting && !$rebootPending && $pasarReason===null) { $this->checkOutage($id,$n,$st,$now,(bool)$job); }
                $rebootPending=(bool)$db->get('reboot:'.$id);
                $pgPending=!empty($db->get('pg:'.$id)['job']);
                $likely=!$domainWaiting && $pasarReason===null && !$pgPending && (self::filterConfirmed($st,$n,$now)
                    || ($n['edge'] && self::targetedAfterReload($st,$now)));
                $decision=match(true) {
                    $domainWaiting=>'waiting_for_new_domain',
                    $rebootPending=>'waiting_for_reboot_restore',
                    $pasarReason!==null=>$pasarReason,
                    $pgPending=>'waiting_for_pasarguard',
                    $st['signal']==='outage'=>'full_outage',
                    $st['signal']==='outage_suspect'=>'check_owned_addresses',
                    $st['signal']==='degraded'=>'check_haproxy_health',
                    $st['signal']!=='pattern'=>'no_filter_pattern',
                    !$likely=>'await_independent_rounds',
                    $n['mode']!=='live'=>'automatic_rotation_off',
                    $now<($st['grace']??0)=>'recovery_grace',
                    $now<($st['retry']??0)=>'rotation_retry_delay',
                    default=>'rotation_eligible'
                };
                if ($likely && ($st['alarm']??'')!==$st['ip']) {
                    $st['alarm']=$st['ip'];
                    $db->event($n['name'],'filter','الگوی احتمالی فیلترینگ • '.$st['ip'].' • '.$n['threshold'].' دور • '.['live'=>'واقعی','observe'=>'فقط گزارش','paused'=>'متوقف'][$n['mode']]);
                }
                if (!empty($job['manual']) && !$rebootPending && $now-$job['at']<=900 && $now>=($job['nextVerify']??0)) {
                    $job['nextVerify']=$now+30;
                    $db->set('job:'.$id,$job);
                    $this->complete($id,$n,$st,$job);
                    $job=[];
                }
                if ($job) { throw new FleetError('عملیات ناتمام • '.$job['stage'].' • نیاز به بررسی در پنل'); }
                if ($likely && !$watching && !$rebootPending && $n['mode']==='live' && $now>=($st['grace']??0) && $now>=($st['retry']??0)) {
                    $decision='rotate';
                    $st['retry']=$now+180; $db->set('state:'.$id,$st);
                    $this->rotate($id,$n,$st);
                }
                if ($now>=($st['retry']??0) || !$likely || !empty($st['newIp'])) { unset($st['error']); }
            } catch (Throwable $e) {
                $decision='error';
                $st['error']=self::error($e);
                if ($previous!==$st['error']) { $db->event($n['name'],'error',$st['error']); }
            }
            $db->set('state:'.$id,$st);
            $pending=$db->get('job:'.$id);
            $traffic=array_intersect_key($st['edge']??[],array_flip(['at','mbps','base','connections',
                'download_mbs','upload_mbs','total_mbs','load','memory']));
            Diagnostics::write($db->base,'fleet.round',[
                'node'=>$n['name'],'mode'=>$n['mode'],'decision'=>$decision,'signal'=>$st['signal']??null,
                'ip'=>App::publicIPv4($st['ip']??'')?$st['ip']:null,'workers'=>self::WORKERS,
                'rows'=>($st['rows']??[])!==$previousRows?($st['rows']??[]):null,
                'streak_before'=>$before,'streak'=>$st['streak']??0,'threshold'=>$n['threshold'],
                'phase'=>$st['phase']??null,'traffic'=>$traffic,'drop_percent'=>$n['drop']??null,
                'low_reads'=>$st['low']??0,'incident'=>$st['incident']??null,'grace_until'=>$st['grace']??null,
                'retry_at'=>$st['retry']??null,'ip_check'=>$st['ipCheck']??null,'error'=>$st['error']??null,
                'edge_error'=>$st['edge_error']??null,'votes'=>$st['votes']??[],'counters'=>$st['counters']??[],
                'early_haproxy'=>$st['early_haproxy']??null,'traffic_baseline'=>$st['traffic_baseline']??null,
                'pending'=>array_intersect_key($pending,array_flip(['old','new','stage','at']))
            ]);
        }
    }
}
