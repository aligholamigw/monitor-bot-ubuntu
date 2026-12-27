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
        if ($this->finishReboot($id,$n,$st,$now)) { return; }
        if (!in_array($st['signal'],['outage','outage_suspect'],true)) {
            if ($st['signal']==='healthy') {
                unset($st['outage_recovery'],$st['repairError'],$st['outageCheck']);
                $st['outage']=false;
            }
            return;
        }
        if (empty($st['outage'])) {
            $this->db->event($n['name'],'outage','الگوی قطعی مشترک پنج شبکه ثبت شد. شناورها بررسی می‌شوند.');
        }
        $st['outage']=true;
        if ($pending || $n['mode']!=='live') { return; }
        $firstSample=$st['outage_ts'];
        if ($firstSample<=($n['floor']??0)) { return; }
        $attempt=$st['outage_recovery']??[];
        if (($attempt['ip']??'')!==$st['ip']) { $attempt=['ip'=>$st['ip']]; }
        if ($now<($attempt['next']??0) || !empty($attempt['reboot_attempted'])) { return; }
        if (isset($attempt['service_at']) && $firstSample<=$attempt['service_at']) { return; }
        if (isset($attempt['addresses_at']) && $firstSample<=$attempt['addresses_at']) { return; }
        if ($firstSample===($attempt['checked_sample']??0) && $st['signal']===($attempt['checked_signal']??null)
            && empty($st['repairError'])) { return; }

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
            $added=$ips && $this->api->restoreFloating($n,$server,$ips);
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

            if ($st['signal']!=='outage' || !$n['edge'] || $current!==$st['ip']
                || ($current!==$server['ip'] && !in_array($current,$ips,true))) {
                return;
            }
            if (!isset($attempt['service_at'])) {
                $st['outage_recovery']['service_at']=$now;
                $st['outage_recovery']['next']=$now+35;
                $this->db->set('state:'.$id,$st);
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
            if (!empty($n['rebootOnOutage'])) {
                $this->startReboot($id,$n,$server,$st,$now);
            }
        } catch (Throwable $error) {
            $st['repairError']=self::error($error);
            throw $error;
        }
    }

    private function startReboot(string $id, array $n, array $server, array &$st, int $now): void
    {
        if ($now-($st['last_reboot']??0)<1800) { return; }
        $boot=$this->api->bootId($n,$server);
        $localBoot=$this->api->localBootId();
        ensureFleet($localBoot!=='' && $boot!==$localBoot,'ری‌بوت خودکار روی میزبان ربات مجاز نیست.');
        $job=['server'=>$server['id'],'boot'=>$boot,'ip'=>$st['ip'],'at'=>$now,'next'=>$now+20];
        $st['last_reboot']=$now;
        $st['outage_recovery']['reboot_attempted']=true;
        // Record the attempt before POST. A dropped response must never queue another reboot.
        $this->db->set('reboot:'.$id,$job);
        $this->db->set('state:'.$id,$st);
        $this->db->event($n['name'],'reboot-request','قطعی کامل با نمونهٔ تازه بعد از ترمیم سرویس ادامه دارد. درخواست ری‌بوت ثبت شد.');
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
        $job['next']=$now+15;
        $this->db->set('reboot:'.$id,$job);
        try {
            $inventory=$this->api->inventory();
            $server=$this->api->server($n,$inventory);
            ensureFleet($server['id']===$job['server'],'مقصد بازیابی تغییر کرده است.');
            if ($this->api->bootId($n,$server)===$job['boot']) { return true; }
            $ips=self::assignedIps($inventory,$server);
            $added=$this->api->restoreFloating($n,$server,$ips);
            $st['repairAt']=$now;
            $st['grace']=max($st['grace']??0,$now+60);
            $st['streak']=0; $st['counters']=[];
            $st['ipCheck']=['at'=>$now,'ip'=>$job['ip'],'added'=>$added,'ips'=>$ips];
            $st['newIp']=$job['ip'];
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
