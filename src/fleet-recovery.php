<?php
declare(strict_types=1);

trait FleetRecovery
{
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
            if (!empty($n['rebootOnOutage']) && $confirmedTarget && ($freshFull || $freshBroad || $badReads>=2)) {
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

    private function startReboot(string $id, array $n, array $server, array &$st, int $now,bool $manual=false): void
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
        // Record the attempt before POST. A dropped response must never queue another reboot.
        $this->db->set('reboot:'.$id,$job);
        $this->db->set('state:'.$id,$st);
        $this->db->event($n['name'],'reboot-request',$manual?'درخواست دستی ری‌بوت ثبت شد.'
            :'اختلال بعد از ترمیم سرویس ادامه دارد. درخواست ری‌بوت ثبت شد.');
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
            if (!$this->db->get('reboot:'.$id)) { continue; }
            $active=true;
            $st=$this->db->get('state:'.$id);
            $this->finishReboot($id,$n,$st,$now);
            $this->db->set('state:'.$id,$st);
        }
        return $active;
    }

    private function finishReboot(string $id, array $n, array &$st, int $now): bool
    {
        $job=$this->db->get('reboot:'.$id);
        if (!$job) { return false; }
        if ($now<$job['next']) { return true; }
        if ($now-$job['at']>=900) {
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
