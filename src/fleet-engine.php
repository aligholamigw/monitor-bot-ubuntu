<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-api.php';

final class FleetEngine {
    const WORKERS=['mci-thr','mkh-thr','rightel','mtn-mashhad','mtn-asiatech'];
    public function __construct(public FleetStore $db,public FleetApi $api) {}
    public static function error(Throwable $e): string {
        return $e instanceof FleetError ? $e->getMessage() : ($e instanceof HttpFailure?'HTTP '.$e->status.' / cURL '.$e->curlCode:'پاسخ یا اتصال معتبر نیست.');
    }
    public static function signal(array $n,array $feeds,int $now): array {
        $rows=[]; $times=[]; $ips=[]; $types=[];
        foreach ($n['hosts'] as $host) {
            [$panel,$domain]=explode(':',$host);
            $d=$feeds[$panel]??[];
            $src=array_column($d['sources']??[],null,'id');
            $workers=array_column($d['workers']??[],null,'id');
            $list=array_filter($d['configs']??[],fn($c)=>($c['enabled']??false)===true && strtolower($c['address']??'')===$domain
                && ($src[$c['source_id']]['enabled']??false)===true);
            if (!$list) { $types[]='missing'; $rows[]=['host'=>$host,'values'=>[]]; continue; }
            foreach($list as $c) {
                $ip=$c['entry_ip']??''; $ips[]=$ip;
                $key=$c['source_id'].':'.$c['id']; $values=[]; $sampleTimes=[];
                foreach(self::WORKERS as $i=>$id) {
                    $w=$workers[$id]??[]; $s=$d['latest'][$key][$id]??[]; $ts=(int)($s['ts']??0);
                    $valid=($w['online']??false)===true && abs($now-($w['last_seen']??0))<=300 && $ts<=$now+30 && $ts>=$now-300;
                    $state=$valid ? ($s['status']??'') : '';
                    $values[]=match($state){'ok'=>'ok','weak'=>'weak','blocked','down'=>'red',default=>'missing'};
                    $times[$host.':'.$key.':'.$id]=$ts;
                    $sampleTimes[$id]=$ts;
                }
                $rows[]=['host'=>$host,'ip'=>is_string($ip)&&App::publicIPv4($ip)?$ip:null,'values'=>$values,'sample_times'=>$sampleTimes];
                $red=count(array_keys($values,'red',true));
                $types[]=match(true) {
                    in_array('missing',$values,true)=>'missing',
                    $red===5=>'outage',
                    $red===3 && array_slice($values,0,3)===['red','red','red']=>'pattern',
                    $red===0=>'healthy',default=>'mixed'
                };
            }
        }
        $type=count(array_unique($types))===1?$types[0]:'mixed';
        if (!$times || in_array('missing',$types,true) || count(array_unique($ips))!==1 || !App::publicIPv4($ips[0]??'')) {
            $type='missing';
        } elseif (max($times)-min($times)>180) { $type='skew'; }
        return ['signal'=>$type,'rows'=>$rows,'times'=>$times,'ip'=>count(array_unique($ips))===1?$ips[0]:'','at'=>$now];
    }
    public static function countRound(array &$st,array $signal,int $floor): void {
        $prev=$st['counted']??[]; $times=$signal['times'];
        if (($st['ip']??'')!==$signal['ip'] || array_diff_key($prev,$times) || array_diff_key($times,$prev)) {
            $prev=[]; $st['streak']=0;
        }
        $st=array_replace($st,$signal);
        if ($signal['signal']!=='pattern' || !$times || min($times)<=$floor) {
            $st['streak']=0; $st['counted']=$times;
            return;
        }
        $gaps=[];
        foreach($times as $k=>$ts) { $gaps[]=$ts-($prev[$k]??0); }
        if (min($gaps)<0 || max($gaps)>420) { $st['streak']=0; }
        if (min($gaps)<=0) { return; }
        $st['counted']=$times;
        $st['streak']=($st['streak']??0)+1;
    }
    public static function drop(array &$st,array $edge,array $n,int $time): string {
        $old=$st['edge']??[];
        if (empty($edge['stamp']) || ($old['stamp']??'')===$edge['stamp']) {
            $st['low']=0;
            return 'stale';
        }
        if (($old['at']??0)<$time-45) { $st['low']=0; }
        $st['edge']=$edge+['at'=>$time];
        $base=$st['incident']['base']??$edge['base'];
        $low=$base>=10 && $edge['mbps']<=$base*(1-$n['drop']/100);
        $st['low']=$low?($st['low']??0)+1:0;
        if (!empty($st['incident']) && $edge['mbps']>=$base*0.8) {
            unset($st['incident']);
            $st['grace']=$time+180; $st['streak']=0;
            return 'recovered';
        }
        if ($st['low']<2 || $time<($st['grace']??0)) { return 'watch'; }
        $st['incident']??=['base'=>$base,'since'=>$time,'attempts'=>0,'wait'=>0,'success'=>false];
        $inc=$st['incident'];
        if ($time<$inc['wait']) { return 'wait'; }
        if ($inc['attempts']<$n['reloads']) { return 'reload'; }
        return $inc['success']?'persistent':'failed';
    }
    public static function pool(array $inventory,string $prefix,array $used): array {
        $list=array_filter($inventory['floats']??[],fn($f)=>$prefix!=='' && str_starts_with($f['name'],$prefix)
            && $f['server']===null && !$f['blocked'] && !isset($used[$f['ip']]) && $f['zone']!=='');
        usort($list,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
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
    private function reload(string $id,array $n,array &$st,int $now): void {
        $st['incident']['attempts']++;
        $st['incident']['lastReload']=$now;
        $st['incident']['wait']=$now+180;
        $this->db->set('state:'.$id,$st);
        if ($n['mode']==='live') {
            $this->api->edge($n,true);
            $st['incident']['success']=true;
            $this->db->event($n['name'],'reload','HAProxy ریلود شد. سه دقیقه برای بازیابی صبر می‌کنیم.');
        } else {
            $this->db->event($n['name'],'preview','افت پایدار ترافیک • در حالت واقعی HAProxy ریلود می‌شد.');
        }
    }
    public function manualRestart(string $id,array $n): void {
        $db=$this->db;
        ensureFleet($n['edge'] && !$db->get('job:'.$id),'ری‌استارت در عملیات ناتمام یا روی سرور مستقیم مجاز نیست.');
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
    private function rotate(string $id,array $n,array &$st): void {
        $api=$this->api; $db=$this->db;
        $inv=$this->refreshPool(); $server=$api->server($n,$inv);
        $record=$api->record($n); $old=$record['content'];
        ensureFleet($old===$st['ip'],'IP مانیتورینگ با رکورد فعلی یکسان نیست.');
        $assigned=array_filter($inv['floats'],fn($f)=>$f['server']===$server['id'] && $f['ip']===$old);
        ensureFleet(count($assigned)===1,'IP فعلی روی همین سرور هتزنر تأیید نشد.');
        $used=$db->get('used');
        $pool=self::pool($inv,$api->cfg['prefix'],$used);
        $candidate=null;
        foreach($pool as $f) { if ($f['zone']===$server['zone']) { $candidate=$f; break; } }
        ensureFleet($candidate!==null,'مخزن IP سازگار با منطقهٔ سرور خالی است.');
        $api->ssh($n,$server);
        $new=$candidate['ip']; $fid=$candidate['id'];
        $fresh=$api->hc("floating_ips/$fid")['floating_ip']??[];
        ensureFleet(array_key_exists('server',$fresh) && $fresh['server']===null && ($fresh['blocked']??true)===false
            && $fresh['ip']===$new && $fresh['name']===$candidate['name'],'وضعیت IP انتخابی تغییر کرد.');
        ensureFleet(time()-min($st['times'])<=300,'تست‌ها پیش از تخصیص منقضی شدند.');
        $job=['old'=>$old,'new'=>$new,'fid'=>$fid,'sid'=>$server['id'],'record'=>$record['id'],'dns'=>$n['dns'],'stage'=>'assign','at'=>time()];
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
        $this->complete($id,$n,$st,$job);
    }
    public function complete(string $id,array $n,array &$st,array $job): void {
        $api=$this->api; $db=$this->db;
        $server=$api->server($n,$api->inventory());
        $f=$api->hc('floating_ips/'.$job['fid'])['floating_ip']??[];
        ensureFleet($n['mode']==='live' && $n['dns']===$job['dns'] && $server['id']===$job['sid'] && ($f['server']??null)===$server['id']
            && ($f['ip']??null)===$job['new'] && ($f['blocked']??true)===false,'مالکیت IP یا مقصد عملیات تأیید نشد.');
        $job['stage']='ssh'; $db->set('job:'.$id,$job);
        $api->ssh($n,$server,$job['new']);
        $a=$api->record($n);
        ensureFleet($a['id']===$job['record'] && in_array($a['content'],[$job['old'],$job['new']],true),'DNS خارج از ربات تغییر کرده است.');
        if ($a['content']===$job['old']) {
            ensureFleet(time()-$job['at']<=900 && ($st['signal']??'')==='pattern' && $st['ip']===$job['old']
                && $st['streak']>=$n['threshold'] && time()-min($st['times'])<=300,
                'شواهد قبلی منقضی شده‌اند. رکورد تغییر نکرد.');
            if ($n['edge']) {
                $t=$api->edge($n);
                ensureFleet($t['mbps']<=($st['incident']['base']??0)*(1-$n['drop']/100),'ترافیک برگشته است. DNS متوقف شد.');
            }
            $job['stage']='dns'; $db->set('job:'.$id,$job);
            $db->event($n['name'],'dns-request',$n['dns'].' • '.$job['old'].' → '.$job['new'],false);
            $api->patch($n,$a['id'],$job['new']);
            ensureFleet($api->record($n)['content']===$job['new'],'بازخوانی DNS تأیید نشد.');
        }
        $st['grace']=time()+max(600,180+(int)($a['ttl']??0)); $st['streak']=0; $st['low']=0;
        $st['lastChange']=time(); $st['newIp']=$job['new'];
        unset($st['incident'],$st['error']);
        $db->db->beginTransaction();
        try {
            $db->set('state:'.$id,$st); $db->set('job:'.$id,[]);
            $db->event($n['name'],'rotate',$n['dns']."\n".$job['old'].' → '.$job['new'].' • DNS تأیید شد');
            $db->db->commit();
        } catch(Throwable $e) { $db->db->rollBack(); throw $e; }
    }
    public function repair(string $id,array $n,string $expected,int $now,array &$st): bool {
        ensureFleet($n['mode']==='live' && !$this->db->get('job:'.$id),'ترمیم فقط در حالت خودکار و بدون عملیات ناتمام مجاز است.');
        $inv=$this->api->inventory();
        $server=$this->api->server($n,$inv);
        $ip=$this->api->record($n)['content'];
        ensureFleet($ip===$expected && $ip!==$server['ip'] && count(array_filter($inv['floats'],
            fn($f)=>$f['server']===$server['id'] && !$f['blocked'] && $f['ip']===$ip))===1,
            'ترمیم متوقف شد. IP مانیتورینگ، DNS و مالکیت شناور تطبیق ندارند.');
        $added=$this->api->ssh($n,$server,$ip);
        $st['ipCheck']=['at'=>$now,'ip'=>$ip,'added'=>$added];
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
    private function checkOutage(string $id,array $n,array &$st,int $now,bool $pending): void {
        if ($st['signal']!=='outage') {
            unset($st['repairError'],$st['outageCheck']);
            $st['outage']=false;
            return;
        }
        if (empty($st['outage'])) {
            $this->db->event($n['name'],'outage','هر پنج شبکه قطع‌اند. تعویض IP انجام نمی‌شود.');
        }
        $st['outage']=true;
        if ($pending || $n['mode']!=='live' || min($st['times'])<=$n['floor']) { return; }
        $latest=max($st['times']);
        $last=$st['outageCheck']??[];
        $retry=!empty($st['repairError']);
        if (($last['ip']??null)===$st['ip'] && ($now-$last['at']<45 || (!$retry && $latest<=$last['ts']))) {
            if ($retry) { throw new FleetError($st['repairError']); }
            return;
        }
        $st['outageCheck']=['at'=>$now,'ts'=>$latest,'ip'=>$st['ip']];
        try {
            $this->repair($id,$n,$st['ip'],$now,$st);
        } catch (Throwable $e) {
            $st['repairError']=self::error($e);
            throw $e;
        }
    }
    public function tick(array $feeds,int $now): void {
        $db=$this->db;
        foreach($this->api->cfg['nodes'] as $id=>$n) {
            $st=$db->get('state:'.$id); $previous=$st['error']??'';
            $job=$db->get('job:'.$id);
            $before=$st['streak']??0;
            $previousRows=$st['rows']??null;
            $decision='monitor';
            try {
                $signal=self::signal($n,$feeds,$now);
                self::countRound($st,$signal,max($n['floor'],$st['grace']??0));
                // Reach the primary IP even when the edge panel went down with the floating IP.
                $this->checkOutage($id,$n,$st,$now,(bool)$job);
                if ($st['signal']==='healthy' && isset($st['newIp']) && $st['ip']===$st['newIp']) {
                    unset($st['newIp']); $db->event($n['name'],'recover','سلامت IP جدید تأیید شد.');
                }
                if ($st['signal']==='healthy') { unset($st['alarm']); }
                $phase='direct';
                if ($n['edge']) {
                    $edge=$this->api->edge($n);
                    $phase=self::drop($st,$edge,$n,$now);
                    if ($phase==='recovered') { $db->event($n['name'],'recover','ترافیک برگشت. سه دقیقه مهلت بازیابی شبکه.'); }
                    if ($phase==='reload' && $n['mode']!=='paused' && !$job) { $this->reload($id,$n,$st,$now); $phase='wait'; }
                    $db->sql('INSERT OR REPLACE INTO metrics VALUES(?,?,?,?)',[$now,$id,$edge['mbps'],$edge['base']]);
                }
                $st['phase']=$phase;
                $pattern=$st['signal']==='pattern' && $st['streak']>=$n['threshold'];
                $afterReload=$pattern && $phase==='persistent' && min($st['times'])>($st['incident']['lastReload']??0);
                $likely=$pattern && (!$n['edge'] || $afterReload || ($n['mode']==='observe' && $st['low']>=2));
                $decision=match(true) {
                    $st['signal']==='outage'=>'full_outage',
                    $st['signal']!=='pattern'=>'no_filter_pattern',
                    !$pattern=>'await_independent_rounds',
                    !$likely=>'await_traffic_or_reload_evidence',
                    $n['mode']!=='live'=>'automatic_rotation_off',
                    $now<($st['grace']??0)=>'recovery_grace',
                    $now<($st['retry']??0)=>'rotation_retry_delay',
                    default=>'rotation_eligible'
                };
                if ($likely && ($st['alarm']??'')!==$st['ip']) {
                    $st['alarm']=$st['ip'];
                    $db->event($n['name'],'filter','الگوی احتمالی فیلترینگ • '.$st['ip'].' • '.$n['threshold'].' دور • '.['live'=>'واقعی','observe'=>'فقط گزارش','paused'=>'متوقف'][$n['mode']]);
                }
                if ($job) { throw new FleetError('عملیات ناتمام • '.$job['stage'].' • نیاز به بررسی در پنل'); }
                if ($phase==='failed' && $n['mode']==='live') { throw new FleetError('ریلود تأیید نشد. تعویض مسدود است.'); }
                if ($phase==='stale') { throw new FleetError('خوانش تازهٔ ترافیک دریافت نشد.'); }
                if ($likely && $n['mode']==='live' && $now>=($st['grace']??0) && $now>=($st['retry']??0)) {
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
                'pending'=>array_intersect_key($pending,array_flip(['old','new','stage','at']))
            ]);
        }
    }
}
