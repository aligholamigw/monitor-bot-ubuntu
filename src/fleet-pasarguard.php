<?php
declare(strict_types=1);

trait FleetPasarGuard
{
    private static function pgMapping(array $n): string
    {
        return hash('sha256',json_encode([$n['pgUrl'],$n['pgNodeId'],$n['pgNodeName'],$n['pgHost']??'',
            $n['pgTarget']??''],JSON_THROW_ON_ERROR));
    }

    private function queuePasarGuard(string $id,array $n,string $reason,int $now): bool
    {
        $key='pg:'.$id;
        $state=$this->db->get($key);
        if (!empty($state['job']) || $now-($state['attempted']??0)<300) { return false; }
        if (empty($n['pgToken'])) {
            if ($now-($state['missing_at']??0)>=900) {
                $state['missing_at']=$now;
                $this->db->set($key,$state);
                $this->db->event($n['name'],'pg-unmapped','احتمال اختلال نود پاسارگارد. اتصال نود را در تنظیمات سرور تکمیل کنید.');
            }
            return false;
        }
        $state['attempted']=$now;
        $state['job']=['mapping'=>self::pgMapping($n),'phase'=>'queued','reason'=>$reason,'next'=>$now];
        $this->db->set($key,$state);
        $this->db->event($n['name'],'pg-queued','بازیابی نود پاسارگارد در صف قرار گرفت.',false);
        return true;
    }

    private function pgHost(array $n,array $remote): array
    {
        $id=$n['pgHost'];
        $host=$this->api->cfg['nodes'][$id]??[];
        ensureFleet($host && $host['mode']==='live' && !$this->db->get('reboot:'.$id) && !$this->db->get('job:'.$id),
            'سرور مقصد نود باید در حالت خودکار و بدون عملیات هم‌زمان باشد.');
        ensureFleet(!self::domainAwaiting($host,$this->db->get('state:'.$id)),'در انتظار تأیید دامنهٔ جدید نود هستیم.');
        $inventory=$this->api->inventory();
        $server=$this->api->server($host,$inventory);
        $addresses=array_column(array_filter($inventory['floats'],fn($f)=>$f['server']===$server['id']),'ip');
        $addresses[]=$server['ip'];
        $remoteAddress=rtrim($remote['address'],'.');
        $resolved=filter_var($remoteAddress,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ? [$remoteAddress]
            : (filter_var($remoteAddress,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ? (gethostbynamel($remoteAddress)?:[]) : []);
        ensureFleet($resolved && !array_diff($resolved,$addresses),'نشانی نود پاسارگارد با IPهای سرور مقصد منطبق نیست.');
        return [$host,$server];
    }

    private function finishPasarGuard(string $id,array $n,array $state,string $result,int $now,?string $error=null): void
    {
        $state['last']=['at'=>$now,'result'=>$result,'reason'=>$state['job']['reason'],'error'=>$error];
        unset($state['job']);
        $this->db->set('pg:'.$id,$state);
        $messages=['reconnected'=>'پنل، اتصال نود پاسارگارد را پس از Reconnect تأیید کرد.',
            'restarted'=>'سرویس نود ری‌استارت شد و پنل اتصال آن را تأیید کرد.',
            'failed'=>'بازیابی نود پاسارگارد کامل نشد.','cancelled'=>'بازیابی نود پس از تغییر تنظیمات لغو شد.'];
        $this->db->event($n['name'],'pg-'.$result,$messages[$result].($error ? ' '.$error : ''),$result==='failed');
    }

    private function runPasarGuard(string $id,array $n,array $state,int $now): void
    {
        $job=$state['job'];
        if ($n['mode']!=='live' || empty($n['pgToken']) || $job['mapping']!==self::pgMapping($n)
            || self::domainAwaiting($n,$this->db->get('state:'.$id))) {
            $this->finishPasarGuard($id,$n,$state,'cancelled',$now);
            return;
        }
        try {
            if ($job['phase']==='queued') {
                $remote=$this->api->pasarGuardNode($n);
                ensureFleet(!in_array($remote['status'],['disabled','unknown'],true),'وضعیت نود برای بازیابی مناسب نیست.');
                $state['job']['phase']='verify_reconnect';
                $state['job']['next']=$now+5;
                $state['job']['deadline']=$now+25;
                $this->db->set('pg:'.$id,$state);
                try {
                    $this->api->pasarGuardReconnect($n);
                    $state['job']['ack']=true;
                } catch (Throwable $error) {
                    $state['job']['request_error']=self::error($error);
                }
            } else {
                $remote=$this->api->pasarGuardNode($n);
                ensureFleet(!in_array($remote['status'],['disabled','unknown'],true),'وضعیت نود برای بازیابی مناسب نیست.');
                if ($remote['status']==='connected' && (!empty($job['ack']) || !empty($job['seen_disconnected']))) {
                    $result=$job['phase']==='verify_reconnect'?'reconnected':'restarted';
                    $this->finishPasarGuard($id,$n,$state,$result,$now);
                    return;
                }
                $state['job']['seen_disconnected']=!empty($job['seen_disconnected']) || $remote['status']!=='connected';
                $state['job']['next']=$now+5;
                if ($now>=$job['deadline']) {
                    ensureFleet($job['phase']==='verify_reconnect' && !empty($n['pgHost']) && !empty($n['pgTarget']),
                        $job['request_error']??'پنل اتصال مجدد نود را تأیید نکرد.');
                    [$host,$server]=$this->pgHost($n,$remote);
                    $state['job']=['phase'=>'verify_restart','next'=>$now+5,'deadline'=>$now+45,
                        'reason'=>$job['reason'],'mapping'=>$job['mapping']];
                    $this->db->set('pg:'.$id,$state);
                    try {
                        $this->api->restartPasarGuardNode($host,$server,$n['pgTarget']);
                        $state['job']['ack']=true;
                    } catch (Throwable $error) {
                        $state['job']['request_error']=self::error($error);
                    }
                }
            }
            $this->db->set('pg:'.$id,$state);
        } catch (Throwable $error) {
            if ($job['phase']!=='queued' && $now<($job['deadline']??0)) {
                $state['job']['next']=$now+5;
                $this->db->set('pg:'.$id,$state);
                return;
            }
            $this->finishPasarGuard($id,$n,$state,'failed',$now,self::error($error));
        }
    }

    public function maintainPasarGuard(int $now): bool
    {
        $nodes=$this->api->cfg['nodes'];
        foreach ($nodes as $id=>$n) {
            $state=$this->db->get('pg:'.$id);
            if (!empty($state['job']) && $state['job']['next']<=$now
                && !$this->db->get('reboot:'.$id) && !$this->db->get('job:'.$id)) {
                $this->runPasarGuard($id,$n,$state,$now);
                return true;
            }
        }
        $clock=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Tehran'));
        $minute=(int)$clock->format('i');
        $hour=(int)$clock->format('G');
        foreach ($nodes as $id=>$n) {
            if ($n['mode']!=='live' || empty($n['pgToken']) || $this->db->get('reboot:'.$id)
                || $this->db->get('job:'.$id) || self::domainAwaiting($n,$this->db->get('state:'.$id))) { continue; }
            $state=$this->db->get('pg:'.$id);
            if (!empty($state['job'])) { continue; }
            $night=$n['pgNight']??null;
            $slot=$hour===3 && $night!==null && $minute>=$night && $minute<$night+5 ? 'night'
                : ($hour===15 && $minute<5 && !empty($n['pgAfternoon']) ? 'afternoon' : '');
            if ($slot!=='') {
                $today=$clock->format('Ymd').':'.$slot;
                if (($state['slot']??'')!==$today && $this->queuePasarGuard($id,$n,'scheduled_'.$slot,$now)) {
                    $state=$this->db->get('pg:'.$id);
                    $state['slot']=$today;
                    $this->db->set('pg:'.$id,$state);
                    return true;
                }
            }
            if (empty($n['pgSwap']) || ($state['swap_next']??0)>$now) { continue; }
            $state['swap_next']=$now+3600;
            $this->db->set('pg:'.$id,$state);
            try {
                $remote=$this->api->pasarGuardNode($n);
                [$host,$server]=$this->pgHost($n,$remote);
                $result=$this->api->preparePasarGuardSwap($host,$server);
                ensureFleet(in_array($result,['managed_swap','existing_swap'],true),'نتیجهٔ بررسی Swap قابل تأیید نیست.');
                $state['swap_next']=$now+43200;
                $state['swap']=['at'=>$now,'result'=>$result];
            } catch (Throwable $error) {
                $state['swap']=['at'=>$now,'result'=>'failed','error'=>self::error($error)];
            }
            $this->db->set('pg:'.$id,$state);
            Diagnostics::write($this->db->base,'fleet.pg_swap',['node'=>$n['name']]+$state['swap']);
            return true;
        }
        return false;
    }
}
