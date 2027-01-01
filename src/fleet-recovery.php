<?php
declare(strict_types=1);

trait FleetRecovery
{
    public static function freshRotationGreen(array $node,array $state,int $floor): ?int
    {
        $votes=$state['votes']??[];
        if (($state['signal']??null)!=='healthy' || count($votes)!==5) { return null; }
        $majority=intdiv(count(array_unique($node['hosts'])),2)+1;
        foreach ($votes as $vote) {
            if (($vote['state']??null)!=='up' || ($vote['ts']??0)<=$floor
                || ($vote['up_hosts']??$majority)-($vote['weak_hosts']??0)<$majority) { return null; }
        }
        return min(array_column($votes,'ts'));
    }

    private function newRotationWatch(string $id,array $node,array $job,array $record,int $now): array
    {
        $durations=$this->db->get('rotation-delays:'.$id);
        sort($durations);
        $expected=count($durations)>=3 ? $durations[(int)floor(.8*(count($durations)-1))]+60 : 480;
        $ttl=(int)($record['ttl']??0);
        $dnsAt=$now+($ttl>1?$ttl:300);
        $watch=['job'=>$job,'confirmed'=>$now,'dnsAt'=>$dnsAt,'checkAt'=>max($dnsAt+180,$now+max(360,min(900,$expected))),
            'stage'=>'waiting','until'=>$now+max(2400,$ttl+1800)];
        $enabled=$node['drainRetiredSockets']??in_array($node['name'],['8gb-doko','8gb-doko-2'],true);
        if ($enabled && $node['user']==='root' && empty($job['manual'])) {
            $watch['retiredDrain']=['attempts'=>0,'nextAt'=>$now+10,'closed'=>0];
        }
        return $watch;
    }

    private function drainRetiredEdge(string $id,array $node,array &$st,int $now): bool
    {
        $watch=$st['rotationWatch'];
        $drain=$watch['retiredDrain'];
        if ($now<$drain['nextAt']) { return true; }
        if ($drain['attempts']>=3 || !empty($drain['done'])) { return false; }
        $job=$watch['job'];
        $drain['attempts']++;
        $drain['nextAt']=$now+25;
        $st['rotationWatch']['retiredDrain']=$drain;
        // Count an attempt before the remote call. A lost SSH reply can follow a successful closure.
        $this->db->set('state:'.$id,$st);
        $data=['node'=>$node['name'],'old'=>$job['old'],'new'=>$job['new'],'attempt'=>$drain['attempts']];
        try {
            $inventory=$this->api->inventory();
            $server=$this->api->server($node,$inventory);
            $record=$this->api->record($node);
            $floats=array_column($inventory['floats'],null,'id');
            $old=$floats[$job['previousFid']]??[];
            $new=$floats[$job['fid']]??[];
            ensureFleet($server['id']===$job['sid'] && $node['dns']===$job['dns']
                && $record['id']===$job['record'] && $record['content']===$job['new']
                && ($old['ip']??null)===$job['old'] && ($new['ip']??null)===$job['new']
                && ($old['server']??null)===$server['id'] && ($new['server']??null)===$server['id']
                && empty($old['blocked']) && empty($new['blocked']),
                'مالکیت شناورهای قبلی و جدید یا تغییر DNS تأیید نشد.');
            $this->api->checkUnused($job['old']);
            $result=$this->api->haproxyRetiredSockets($node,$server,$job['old'],$job['new']);
            $drain['closed']+=$result['closed'];
            if ($result['matched']===0 && $drain['attempts']>=2) { $drain['done']=true; }
            Diagnostics::write($this->db->base,'fleet.retired_socket_drain',$data+$result);
        } catch (Throwable $error) {
            Diagnostics::write($this->db->base,'fleet.retired_socket_drain_error',$data+Diagnostics::error($error));
        }
        $st['rotationWatch']['retiredDrain']=$drain;
        $this->db->set('state:'.$id,$st);
        return true;
    }

    private function watchRotatedEdge(string $id,array $node,array &$st,int $now): bool
    {
        $watch=$st['rotationWatch']??[];
        if (!$watch || empty($node['edge'])) { return false; }
        $expired=$now>=$watch['until'];
        if ($expired && empty($watch['expiryReported'])) {
            $watch['expiryReported']=true;
            $watch['stage']='expired';
            $st['rotationWatch']=$watch;
            $this->db->event($node['name'],'rotation-watch-timeout','پایداری IP جدید در مهلت بررسی تأیید نشد. IP قبلی محفوظ است.');
        }
        if ($this->db->get('reboot:'.$id)) { return true; }
        if (!$expired && isset($watch['retiredDrain']) && empty($watch['restartAt'])
            && empty($this->db->get('pg:'.$id)['job']) && $this->drainRetiredEdge($id,$node,$st,$now)) { return true; }
        $job=$watch['job'];
        $floor=max($watch['dnsAt'],$st['repairAt']??0,$watch['restartAt']??0);
        $same=($st['ip']??null)===$job['new'];
        $sample=$same?self::freshRotationGreen($node,$st,$floor):null;
        if ($sample!==null) {
            unset($watch['redSample']);
            if (empty($watch['healthyAt'])) {
                $watch['healthyAt']=$now;
                $watch['healthySample']=$sample;
                $watch['stage']='stabilizing';
            }
            $st['rotationWatch']=$watch;
            if ($now-$watch['healthyAt']>=120 && $sample>=$watch['healthySample']+45) {
                if ($now<($watch['confirmAfter']??0)) { return true; }
                $watch['confirmAfter']=$now+20;
                $st['rotationWatch']=$watch;
                $record=$this->api->record($node);
                ensureFleet($record['id']===$job['record'] && $record['content']===$job['new'],'DNS در بازخوانی سلامت مستقر نیست.');
                $db=$this->db;
                $db->db->beginTransaction();
                try {
                    if (empty($watch['attempted']) && empty($watch['restartAt'])) {
                        $duration=$watch['healthyAt']-$watch['confirmed'];
                        $db->set('rotation-delays:'.$id,array_slice([...$db->get('rotation-delays:'.$id),$duration],-20));
                    }
                    unset($st['rotationWatch']);
                    $db->set('state:'.$id,$st);
                    $db->event($node['name'],'rotation-stable','پایداری IP جدید در مانیتورینگ تأیید شد.');
                    $db->db->commit();
                } catch (Throwable $e) {
                    $db->db->rollBack();
                    $st['rotationWatch']=$watch;
                    throw $e;
                }
            }
            return true;
        }
        unset($watch['healthyAt'],$watch['healthySample']);
        if ($expired) { $watch['stage']='expired'; }
        elseif ($watch['stage']==='stabilizing') {
            $watch['stage']=!empty($watch['attempted'])?'reboot':(!empty($watch['restartAt'])?'after-restart':'waiting');
        }
        $st['rotationWatch']=$watch;
        if ($expired) { return false; }
        if (!empty($watch['attempted']) || !empty($this->db->get('pg:'.$id)['job'])) { return true; }

        $restarted=!empty($watch['restartAt']);
        // A confirmed automatic swap after a measured drop can use local health immediately.
        // Other cases need two independent monitor samples on the replacement IP.
        $early=!$restarted && $now<$watch['confirmed']+120 && !empty($job['edgeDrop']);
        $sample=$same?self::rotationFailureSample($st,max($floor,$now-180)):null;
        if ($sample===null) {
            unset($st['rotationWatch']['redSample']);
        } elseif (!isset($watch['redSample'])) {
            $st['rotationWatch']['redSample']=$sample;
        }
        $persistent=$sample!==null && isset($watch['redSample']) && $sample>=$watch['redSample']+45;
        if ((!$early && !$persistent) || $now<($watch['lastProbe']??0)+20) { return true; }
        if ($restarted && (isset($watch['retiredDrain']) || empty($node['rebootOnOutage']) || $now<max($watch['checkAt'],$watch['restartAt']+90)
            || $now-($st['last_reboot']??0)<1800)) { return true; }

        $st['rotationWatch']['lastProbe']=$now;
        $inventory=$this->api->inventory();
        $server=$this->api->server($node,$inventory);
        $record=$this->api->record($node);
        ensureFleet(($job['sid']??$server['id'])===$server['id'] && ($job['dns']??$node['dns'])===$node['dns']
            && $record['id']===$job['record'] && $record['content']===$job['new']
            && in_array($job['new'],self::assignedIps($inventory,$server),true),'هویت DNS یا شناور جدید تأیید نشد.');
        $local=$this->api->haproxyHealth($node,$server);
        $st['rotationLocal']=['at'=>$now,'afterRestart'=>$restarted]+$local;
        $critical=self::serviceUnhealthy($local) || $local['mem_available_pct']<5;
        $broad=in_array($st['signal'],['outage','outage_suspect','degraded'],true) && ($st['outage_ts']??0)>$floor;
        Diagnostics::write($this->db->base,'fleet.rotation_health',[
            'node'=>$node['name'],'before_restart'=>!$restarted,'local'=>$local,
            'critical'=>$critical,'persistent'=>$persistent,'broad'=>$broad,
        ]);
        if (!$persistent && !$critical) { return true; }
        if (!$critical && !(!empty($job['testedGreen']) && $broad)) { return true; }
        if (!$restarted) {
            $this->restartAfterRotation($id,$node,$server,$st,$job['new'],$now);
            return true;
        }
        $this->startReboot($id,$node,$server,$st,$now,false,true);
        return true;
    }

    private static function rotationFailureSample(array $st,int $floor): ?int
    {
        $times=[];
        foreach (array_slice($st['votes']??[],0,3) as $vote) {
            if ($vote['state']==='red' && $vote['ts']>$floor) { $times[]=$vote['ts']; }
        }
        if (count($times)===3) { return min($times); }
        $outage=$st['outage_ts']??0;
        return count($times)>=2 && $outage>$floor
            && in_array($st['signal'],['outage','outage_suspect','degraded'],true)
            ?min($outage,min($times)):null;
    }

    private function restartAfterRotation(string $id,array $node,array $server,array &$st,string $ip,int $now): void
    {
        $st['rotationWatch']['restartAt']=$now;
        $st['rotationWatch']['stage']='after-restart';
        unset($st['rotationWatch']['redSample']);
        // An interrupted SSH response may mean the restart already happened.
        $this->db->set('state:'.$id,$st);
        try {
            $this->api->restartHaproxy($node,$server,$ip);
            $st['rotationWatch']['restartConfirmed']=true;
            $this->db->event($node['name'],'rotation-haproxy-restart',
                'پس از تعویض شناور، HAProxy برای آزادسازی اتصال‌های مانده ری‌استارت شد. سرویس فعال است و منتظر تست تازه هستیم.');
        } catch (Throwable $error) {
            Diagnostics::write($this->db->base,'fleet.rotation_restart_error',['node'=>$node['name']]+Diagnostics::error($error));
            $this->db->event($node['name'],'rotation-haproxy-unconfirmed',
                'ری‌استارت HAProxy تأیید نشد. وضعیت حافظه و شبکه دوباره بررسی می‌شود.');
        }
        $st['rotationWatch']['restartAt']=max($now,time());
        $this->db->set('state:'.$id,$st);
        if (!empty($st['rotationWatch']['restartConfirmed'])) {
            try {
                $health=$this->api->haproxyHealth($node,$server);
                $st['rotationLocal']=['at'=>max($now,time()),'afterRestart'=>true]+$health;
                Diagnostics::write($this->db->base,'fleet.rotation_health',['node'=>$node['name'],'before_restart'=>false,'local'=>$health]);
            } catch (Throwable $error) {
                Diagnostics::write($this->db->base,'fleet.rotation_health_error',['node'=>$node['name']]+Diagnostics::error($error));
            }
        }
    }

    private static function assignedIps(array $inventory, array $server, string $current=''): array
    {
        $ips=[];
        foreach ($inventory['floats'] as $item) {
            if ($item['server']===$server['id'] && !$item['blocked'] && $item['ip']!==$server['ip']) {
                $ips[]=$item['ip'];
            }
        }
        $ips=array_values(array_unique($ips));
        if (in_array($current,$ips,true)) { $ips=[$current,...array_values(array_diff($ips,[$current]))]; }
        return $ips;
    }

    private function checkOutage(string $id, array $n, array &$st, int $now, bool $pending): void
    {
        if (!in_array($st['signal'],['outage','outage_suspect','degraded'],true)) {
            if ($st['signal']==='healthy') {
                unset($st['outage_recovery'],$st['repairError'],$st['outageCheck']);
                $st['outage']=false;
            }
            return;
        }
        if (empty($st['outage'])) {
            $this->db->event($n['name'],'outage',$st['signal']==='degraded'
                ?'افت هم‌زمان چند شبکه ثبت شد. شناورها و وضعیت محلی HAProxy بررسی می‌شوند.'
                :'الگوی قطعی مشترک پنج شبکه ثبت شد. شناورها بررسی می‌شوند.');
        }
        $st['outage']=true;
        if ($pending || $n['mode']!=='live') { return; }
        $firstSample=$st['outage_ts'];
        if ($firstSample<=($n['floor']??0)) { return; }
        $attempt=$st['outage_recovery']??[];
        if (($attempt['ip']??'')!==$st['ip']) { $attempt=['ip'=>$st['ip']]; }
        $early=$st['early_haproxy']??[];
        if (!isset($attempt['service_at']) && !empty($early['confirmed']) && $now-($early['at']??0)<120) {
            $attempt['service_at']=$early['at'];
            $attempt['baseline']=$early['baseline'];
            $attempt['next']=$early['at']+15;
        }
        if (($now<($attempt['next']??0) && isset($attempt['checked_sample'])) || !empty($attempt['reboot_attempted'])) { return; }
        $recheck=isset($attempt['service_at']);
        if ($recheck && empty($n['rebootOnOutage']) && isset($attempt['addresses_checked_at'])) { return; }
        if (isset($attempt['addresses_at']) && $firstSample<=$attempt['addresses_at']) { return; }
        if ($firstSample===($attempt['checked_sample']??0) && $st['signal']===($attempt['checked_signal']??null)
            && empty($st['repairError']) && !$recheck) { return; }

        $attempt['next']=$now+20;
        $attempt['checked_sample']=$firstSample;
        $attempt['checked_signal']=$st['signal'];
        $st['outage_recovery']=$attempt;
        try {
            $inventory=$this->api->inventory();
            $server=$this->api->server($n,$inventory);
            // Inventory and pinned SSH identify the destination even when the status page still has the old DNS result.
            $current='';
            try { $current=$this->api->record($n)['content']; }
            catch (Throwable $e) {
                Diagnostics::write($this->db->base,'fleet.outage_dns_error',['node'=>$n['name']]+Diagnostics::error($e));
            }
            $ips=self::assignedIps($inventory,$server,$current);
            $added=$ips && !isset($attempt['addresses_checked_at']) && $this->api->restoreFloating($n,$server,$ips);
            $st['outage_recovery']['addresses_checked_at']=$now;
            $st['ipCheck']=['at'=>$now,'ip'=>$current ?: $st['ip'],'added'=>$added,'ips'=>$ips];
            unset($st['repairError']);
            Diagnostics::write($this->db->base,'fleet.outage_probe',['node'=>$n['name'],'monitor_ip'=>$st['ip'],
                'dns_ip'=>$current,'assigned'=>$ips,'added'=>$added,'service_attempt_at'=>$attempt['service_at']??null]);
            if ($added) {
                $st['outage_recovery']['addresses_at']=$now;
                $st['grace']=max($st['grace']??0,$now+60);
                $st['repairAt']=$now;
                $st['newIp']=$current ?: $st['ip'];
                $this->db->event($n['name'],'repair','آدرس‌های شناور اختصاص‌یافته روی کارت شبکه بررسی و بازیابی شدند.');
                return;
            }

            if (!in_array($st['signal'],['outage','degraded'],true) || !$n['edge']) {
                return;
            }
            if ($recheck && $now<$attempt['service_at']+15) {
                $st['outage_recovery']['next']=$attempt['service_at']+15;
                return;
            }
            $confirmedTarget=$current===$st['ip'] && ($current===$server['ip'] || in_array($current,$ips,true));
            $local=null;
            try { $local=$this->api->haproxyHealth($n,$server); }
            catch (Throwable $error) {
                Diagnostics::write($this->db->base,'fleet.local_health_error',['node'=>$n['name']]+Diagnostics::error($error));
            }
            $critical=self::serviceUnhealthy($local);
            Diagnostics::write($this->db->base,'fleet.local_health',['node'=>$n['name'],'local'=>$local,
                'critical'=>$critical,'after_service'=>$recheck,'dns_matches'=>$confirmedTarget]);
            if (!$recheck) {
                if ((!$critical && !$confirmedTarget) || $now-($st['outage_service_at']??0)<60) { return; }
                $st['outage_service_at']=$now;
                $st['outage_recovery']['service_at']=$now;
                $st['outage_recovery']['next']=$now+15;
                $st['outage_recovery']['baseline']=$st['incident']['base']??$st['edge']['base']??0;
                $this->db->set('state:'.$id,$st);
                if ($critical) {
                    $this->api->restartHaproxy($n,$server);
                    $this->db->event($n['name'],'outage-restart','خرابی محلی سرویس یا منابع تأیید شد و HAProxy از SSH راه‌اندازی مجدد شد.');
                    return;
                }
                try {
                    $this->api->edge($n,true);
                    $this->db->event($n['name'],'outage-reload','برای رفع قطعی کامل HAProxy ریلود شد.');
                } catch (Throwable $error) {
                    Diagnostics::write($this->db->base,'fleet.outage_reload_error',['node'=>$n['name']]+Diagnostics::error($error));
                    $this->api->restartHaproxy($n,$server);
                    $this->db->event($n['name'],'outage-restart','API ریلود ناموفق بود و HAProxy از SSH راه‌اندازی مجدد شد.');
                }
                return;
            }
            // Same monitor samples may justify a reboot only when new, independent local evidence
            // confirms the service remains unhealthy after attempting to repair it.
            $badReads=$critical?($attempt['badReads']??0)+1:0;
            $st['outage_recovery']['badReads']=$badReads;
            $st['outage_recovery']['next']=$now+10;
            $freshFull=$st['signal']==='outage' && $firstSample>$attempt['service_at'] && $now-$attempt['service_at']>=35;
            $traffic=$st['edge']??[];
            $baseline=$attempt['baseline']??0;
            $lowTraffic=($traffic['at']??0)>=$now-20 && $baseline>=10
                && ($traffic['mbps']??INF)<=$baseline*(1-max(50,$n['drop']??50)/100);
            $freshBroad=$st['signal']==='degraded' && $firstSample>$attempt['service_at']
                && $now-$attempt['service_at']>=35 && $lowTraffic;
            $rotation=$st['rotationWatch']??[];
            $drainIncident=isset($rotation['retiredDrain']) && $current===($rotation['job']['new']??null);
            if (!$drainIncident && !empty($n['rebootOnOutage']) && $confirmedTarget && ($freshFull || $freshBroad || $badReads>=2)) {
                $this->startReboot($id,$n,$server,$st,$now);
            }
        } catch (Throwable $error) {
            $st['repairError']=self::error($error);
            throw $error;
        }
    }

    private static function serviceUnhealthy(?array $health): bool
    {
        return $health!==null && (in_array($health['service'],['failed','inactive'],true)
            || ($health['mem_available_pct']<3 && $health['load_per_cpu']>=1.5)
            || $health['load_per_cpu']>=6);
    }

    public function manualReboot(string $id,array $n,int $now): void
    {
        ensureFleet(!$this->db->get('job:'.$id) && !$this->db->get('reboot:'.$id),
            'این سرور در حال بازیابی یا تغییر IP است.');
        $inventory=$this->api->inventory();
        $server=$this->api->server($n,$inventory);
        $st=$this->db->get('state:'.$id);
        $this->startReboot($id,$n,$server,$st,$now,true);
    }

    private function startReboot(string $id, array $n, array $server, array &$st, int $now,bool $manual=false,bool $rotation=false): void
    {
        if ($now-($st['last_reboot']??0)<($manual?90:1800)) {
            if ($manual) { throw new FleetError('درخواست ری‌بوت قبلی به‌تازگی ثبت شده است.'); }
            return;
        }
        $boot=$this->api->bootId($n,$server);
        $localBoot=$this->api->localBootId();
        ensureFleet($localBoot!=='' && $boot!==$localBoot,'ری‌بوت خودکار روی میزبان ربات مجاز نیست.');
        $job=['server'=>$server['id'],'target'=>$server,'boot'=>$boot,'ip'=>$st['ip']??'','at'=>$now,'next'=>$now+5];
        $st['last_reboot']=$now;
        $st['outage_recovery']['reboot_attempted']=true;
        if ($rotation) {
            $st['rotationWatch']['attempted']=true;
            $st['rotationWatch']['stage']='reboot';
        }
        // Record the attempt before POST. A dropped response must never queue another reboot.
        $this->db->set('reboot:'.$id,$job);
        $this->db->set('state:'.$id,$st);
        $trigger=$manual?'manual':($rotation?'after_rotation':'after_outage_repair');
        $this->db->event($n['name'],'reboot-request',self::REBOOT_MESSAGES[$trigger]);
        $action=$this->api->rebootServer($server);
        if (($action['status']??null)==='error') {
            $this->db->set('reboot:'.$id,[]);
            throw new FleetError('هتزنر درخواست ری‌بوت را رد کرد.');
        }
        if (!empty($action['id'])) {
            $job['action']=(int)$action['id'];
            $this->db->set('reboot:'.$id,$job);
        }
    }

    public function watchReboots(int $now): bool
    {
        $active=false;
        foreach ($this->api->cfg['nodes'] as $id=>$n) {
            if ($this->automation?->paused()) { break; }
            if (!$this->db->get('reboot:'.$id)) { continue; }
            $active=true;
            $this->reconcileReboot($id,$n,$now);
        }
        return $active;
    }

    public function reconcileReboot(string $id,array $n,int $now,bool $manual=false): bool
    {
        $st=$this->db->get('state:'.$id);
        $this->finishReboot($id,$n,$st,$now,$manual);
        $this->db->set('state:'.$id,$st);
        return (bool)$this->db->get('reboot:'.$id);
    }

    private function finishReboot(string $id, array $n, array &$st, int $now,bool $manual): bool
    {
        $job=$this->db->get('reboot:'.$id);
        if (!$job) { return false; }
        if ($now<$job['next']) { return true; }
        if (!$manual && $now-$job['at']>=900) {
            $this->db->set('reboot:'.$id,[]);
            $this->db->event($n['name'],'reboot-timeout','تا ۱۵ دقیقه بازگشت سرور و شناورها تأیید نشد. بررسی دستی لازم است.');
            return false;
        }
        $job['next']=$now+5;
        $this->db->set('reboot:'.$id,$job);
        try {
            $server=$job['target']??$this->api->server($n,$this->api->inventory());
            ensureFleet($server['id']===$job['server'],'مقصد بازیابی تغییر کرده است.');
            if ($this->api->bootId($n,$server)===$job['boot']) { return true; }
            $inventory=$this->api->inventory();
            $server=$this->api->server($n,$inventory);
            ensureFleet($server['id']===$job['server'],'مقصد بازیابی تغییر کرده است.');
            $ips=self::assignedIps($inventory,$server);
            $added=$this->api->restoreFloating($n,$server,$ips);
            $st['repairAt']=$now;
            $st['grace']=max($st['grace']??0,$now+60);
            $st['streak']=0; $st['counters']=[];
            $st['ipCheck']=['at'=>$now,'ip'=>$job['ip'],'added'=>$added,'ips'=>$ips];
            $st['await_monitor_after_reboot']=$now;
            unset($st['repairError']);
            $this->db->set('reboot:'.$id,[]);
            $this->db->event($n['name'],'reboot-restored','راه‌اندازی مجدد و بازگشت '.count($ips).' آدرس شناور تأیید شد.');
        } catch (Throwable $error) {
            $st['repairError']=self::error($error);
            Diagnostics::write($this->db->base,'fleet.reboot_wait',['node'=>$n['name']]+Diagnostics::error($error));
        }
        return true;
    }
}
