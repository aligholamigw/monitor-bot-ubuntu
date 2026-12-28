<?php
declare(strict_types=1);

trait FleetFloatVerification
{
    public const VERIFY_RESERVATION='verification';
    public const VERIFY_KEYS=['float-verification','float-verification-2'];
    private ?string $verification=null;

    public static function activeVerifications(FleetStore $db): array
    {
        $runs=[];
        foreach (self::VERIFY_KEYS as $key) {
            $run=$db->get($key);
            if ($run && $run['stage']!=='done') { $runs[$key]=$run; }
        }
        return $runs;
    }

    public static function verificationInbox(FleetStore $db): array
    {
        $rows=[];
        foreach ($db->sql("SELECT v FROM kv WHERE k LIKE 'float-verify-input:%'") as $row) {
            $request=json_decode($row['v'],true,12,JSON_THROW_ON_ERROR);
            $rows[$request['fid']]=$request;
        }
        return $rows;
    }

    public function submitPoolCheck(int $fid,string $ip,int $now): void
    {
        $db=$this->db;
        $f=array_column($db->get('inventory')['floats']??[],null,'id')[$fid]??[];
        $used=$db->get('used')[$ip]??null;
        ensureFleet(App::publicIPv4($ip) && ($f['ip']??null)===$ip && $f['server']===null && !$f['blocked']
            && (($used===null && (bool)FleetEngine::pool(['floats'=>[$f]],$this->api->cfg['prefix'],[]))
                || ($used===self::VERIFY_RESERVATION && $this->releaseQuarantineAllowed($fid,$ip))),
            'شناور آزاد در مخزن تأیید نشد. فهرست هتزنر را بازخوانی کنید.');
        // Inbox writes are independent of the fleet lock. The worker rechecks live ownership before reservation.
        $db->set('float-verify-input:'.$fid,['fid'=>$fid,'ip'=>$ip,'next'=>$now]);
    }

    private function drainVerificationInbox(int $now): void
    {
        foreach (self::verificationInbox($this->db) as $fid=>$item) {
            if ($item['next']>$now) { continue; }
            $key='float-verify-input:'.$fid;
            try {
                $this->queuePoolCheck($fid,$item['ip'],$now);
                $this->db->sql('DELETE FROM kv WHERE k=?',[$key]);
            } catch (Throwable $failure) {
                $item['error']=FleetEngine::error($failure);
                $item['next']=$now+30;
                if (($item['failedAt']??$now)+300<=$now) {
                    $this->db->sql('DELETE FROM kv WHERE k=?',[$key]);
                    $this->db->event('Hetzner','float-verify-inbox',$item['ip'].' • '.$item['error'],false);
                } else {
                    $item['failedAt']??=$now;
                    $this->db->set($key,$item);
                }
            }
            break;
        }
    }

    public static function quality(FleetStore $db,array $inventory): array
    {
        $ids=array_column($inventory['floats']??[],'id');
        if (!$ids) { return []; }
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $quality=[];
        foreach ($db->sql("SELECT fid,payload FROM float_scan_results WHERE fid IN ($placeholders)",$ids) as $row) {
            $item=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            if (empty($item['deletedAt'])) {
                $quality[$row['fid']]=array_intersect_key($item,array_flip(['ip','answer','testedAt','networks','metrics',
                    'nodeName','detail','testRoute','verification','originName','manualApprovedAt']));
            }
        }
        return $quality;
    }

    public function queuePoolCheck(int $fid,string $ip,int $now): void
    {
        $db=$this->db;
        $used=$db->get('used');
        $queue=$db->get('float-verification-queue');
        $active=array_column(self::activeVerifications($db),null,'fid')[$fid]??[];
        $scan=$db->get('float-scan');
        $item=$this->result($fid);
        if (($queue[$fid]['ip']??null)===$ip || (($active['fid']??null)===$fid && $active['stage']!=='done' && $active['ip']===$ip)) { return; }
        ensureFleet(!isset($db->get('float-free-deletes')[$fid]) && !isset($db->get('float-scan-requests')[$fid])
            && (($scan['stage']??'done')==='done' || empty($scan['batch']) || ($item['batch']??null)!==$scan['batch']),
            'ابتدا عملیات جاری این IP را تکمیل کنید.');
        $inv=$this->api->inventory();
        $pool=array_column(FleetEngine::pool($inv,$this->api->cfg['prefix'],$used),null,'id');
        $f=array_column($inv['floats'],null,'id')[$fid]??[];
        $quarantined=($used[$ip]??null)===self::VERIFY_RESERVATION && !empty($item['verification'])
            && ($item['ip']??null)===$ip && empty($item['deletedAt']);
        ensureFleet(App::publicIPv4($ip) && ($f['ip']??null)===$ip && $f['server']===null && !$f['blocked']
            && (isset($pool[$fid]) || $quarantined),'IP باید آزاد و عضو مخزن یا قرنطینهٔ بازآزمایی باشد.');
        $this->api->checkUnused($ip);
        $request=['fid'=>$fid,'ip'=>$ip,'name'=>$f['name'],'zone'=>$f['zone'],'next'=>$now];
        if ($quarantined && isset($item['originSid'])) {
            $request['excludeSid']=$item['originSid'];
            $request['originName']=$item['originName']??'';
        }
        $db->db->beginTransaction();
        try {
            $this->enqueueVerification($request);
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
    }

    // The rotation transaction queues this only after reading the new authoritative DNS value.
    public function queueRetired(string $id,array $node,array $job,int $when): void
    {
        $this->enqueueVerification(['fid'=>$job['previousFid'],'ip'=>$job['old'],'name'=>$job['oldName'],
            'origin'=>$id,'originName'=>$node['name'],'excludeSid'=>$node['serverId'],
            'originIdentity'=>self::identity($node),'next'=>$when]+
            (!empty($job['autoRetire'])?['autoRetire'=>true,'replacement'=>$job['new'],'stableAt'=>$when]:[]));
    }

    private function enqueueVerification(array $request): void
    {
        $queue=$this->db->get('float-verification-queue');
        $used=$this->db->get('used');
        $queue[$request['fid']]=$request;
        $used[$request['ip']]=self::VERIFY_RESERVATION;
        $this->db->set('float-verification-queue',$queue);
        $this->db->set('used',$used);
    }

    private function verificationView(): array
    {
        $rows=$this->db->get('float-verification-queue')+self::verificationInbox($this->db);
        foreach (self::activeVerifications($this->db) as $active) { $rows[$active['fid']]=$active; }
        foreach ($rows as &$row) {
            $row=array_intersect_key($row,array_flip(['fid','ip','name','nodeName','originName','stage','next','error','networks']));
            $row['stage']??='queued';
        }
        unset($row);
        return $rows;
    }

    private function releaseQuarantineAllowed(int $fid,string $ip): bool
    {
        if (isset($this->db->get('float-verification-queue')[$fid])
            || in_array($fid,array_column(self::activeVerifications($this->db),'fid'),true)) { return false; }
        $result=$this->result($fid);
        return !empty($result['verification']) && ($result['ip']??null)===$ip && empty($result['deletedAt']);
    }

    private function advanceVerification(int $now): void
    {
        $db=$this->db;
        $this->drainVerificationInbox($now);
        $active=self::activeVerifications($db);
        foreach ($active as $key=>$run) {
            $this->verification=$key;
            try { $this->advanceItem($run,$now); }
            finally { $this->verification=null; }
        }
        $keys=empty($this->api->base['backup_monitor_url'])?[self::VERIFY_KEYS[0]]:self::VERIFY_KEYS;
        $available=array_values(array_diff($keys,array_keys(self::activeVerifications($db))))[0]??null;
        if ($available===null) { return; }
        $queue=$db->get('float-verification-queue');
        foreach ($queue as $fid=>$request) {
            if ($request['next']>$now) { continue; }
            try {
                $r=$this->prepareVerification($request,$now);
                $db->db->beginTransaction();
                try {
                    $db->set($available,$r);
                    unset($queue[$fid]);
                    $db->set('float-verification-queue',$queue);
                    $db->db->commit();
                } catch (Throwable $failure) {
                    $db->db->rollBack();
                    throw $failure;
                }
                return;
            } catch (Throwable $failure) {
                $queue[$fid]['next']=$now+30;
                $queue[$fid]['error']=FleetEngine::error($failure);
                $db->set('float-verification-queue',$queue);
                return;
            }
        }
    }

    private function prepareVerification(array $request,int $now): array
    {
        $api=$this->api;
        $inv=$api->inventory();
        $f=array_column($inv['floats'],null,'id')[$request['fid']]??[];
        ensureFleet(($f['ip']??null)===$request['ip'] && ($f['name']??null)===$request['name'] && !$f['blocked']
            && ($f['server']===null || $f['server']===($request['originIdentity'][0]??null)) && $f['zone']!=='',
            'مالکیت، نام یا وضعیت شناور برای بازآزمایی تغییر کرده است.');
        $raw=$api->hc('floating_ips/'.$request['fid'])['floating_ip']??[];
        $loc=$raw['home_location']['name']??'';
        ensureFleet($loc!=='' && ($raw['ip']??null)===$request['ip'],'لوکیشن شناور قابل تأیید نیست.');
        $catalog=(new FleetCatalog($this->db))->view()['entries'];
        $links=FleetCatalog::reviewLinks($this->db);
        $servers=array_column($inv['servers'],null,'id');
        foreach ($api->cfg['nodes'] as $id=>$node) {
            if ($node['mode']!=='live' || $node['user']!=='root' || $node['serverId']===($request['excludeSid']??null)
                || ($servers[$node['serverId']]['zone']??null)!==$f['zone']) { continue; }
            $refs=[];
            foreach ($links as $link) {
                if (($link['node']??null)===$id && !empty($link['entry'])) { $refs[]=$link['entry']; }
            }
            foreach ($catalog as $entry) {
                if (in_array($entry['panel'].':'.$entry['host'],$node['hosts'],true)) { $refs[]=$entry['id']; }
            }
            foreach (array_unique($refs) as $ref) {
                $run=array_replace($request,['stage'=>isset($request['origin'])?'origin-release':'unassigned-new',
                    'verification'=>true,'originSid'=>$request['excludeSid']??null,'node'=>$id,'nodeName'=>$node['name'],
                    'loc'=>$loc,'zone'=>$f['zone'],'identity'=>self::identity($node),'entry'=>$ref,
                    'prefix'=>$api->cfg['prefix'],'next'=>$now,'deadline'=>$now+180,'done'=>0,'total'=>1,'remaining'=>1,
                    'retest'=>$request['fid']]);
                if (!self::source($this->db,$run,$now)) { continue; }
                try {
                    $this->approveProvisioning($run,$node,$now);
                    $api->ssh($node,$api->server($node,$inv));
                } catch (Throwable $failure) {
                    Diagnostics::write($this->db->base,'fleet.verification_target_wait',
                        Diagnostics::error($failure)+['node'=>$node['name']]);
                    continue;
                }
                unset($run['error']);
                return $run;
            }
        }
        throw new FleetError(isset($request['excludeSid'])
            ?'در انتظار سرور سالم دیگری در همین منطقه با کانفیگ منطبق هستیم.'
            :'در انتظار سرور سالم در همین منطقه با کانفیگ منطبق هستیم.');
    }

    private function originContext(array $run): array
    {
        $node=$this->api->cfg['nodes'][$run['origin']]??null;
        ensureFleet($node && self::identity($node)===$run['originIdentity'] && $node['user']==='root'
            && !$this->db->get('job:'.$run['origin']) && !$this->db->get('reboot:'.$run['origin']),
            'هویت سرور قبلی تغییر کرده یا عملیات دیگری روی آن فعال است.');
        $record=$this->api->record($node);
        ensureFleet($record['content']!==$run['ip'],'شناور هنوز روی DNS سرور قبلی است.');
        $this->api->checkUnused($run['ip']);
        return [$node,$record['content']];
    }

    private function releaseOrigin(array &$run,array $node,int $now): void
    {
        $this->approveProvisioning($run,$node,$now);
        [$origin]=$this->originContext($run);
        $remote=$this->floating($run);
        ensureFleet($remote['server']===null || $remote['server']===$origin['serverId'],'شناور به سرور دیگری اختصاص یافته است.');
        $this->transition($run,'origin-cleanup',$now);
        if ($remote['server']!==null) { $this->api->retireFloat($run['fid'],false); }
    }

    private function cleanupOrigin(array &$run,int $now): void
    {
        [$origin,$ip]=$this->originContext($run);
        if ($this->floating($run)['server']!==null) { $this->wait($run,$now); return; }
        $inv=$this->api->inventory();
        $server=$this->api->server($origin,$inv);
        $assigned=array_column(array_filter($inv['floats'],static fn($f)=>$f['server']===$server['id'] && !$f['blocked']),'ip');
        ensureFleet($ip===$server['ip'] || in_array($ip,$assigned,true),'IP فعلی سرور قبلی در هتزنر تطبیق ندارد.');
        $result=$this->api->persistFloating($origin,$server,$assigned,[$run['ip']]);
        ensureFleet(!in_array($run['ip'],$result['present'],true),'آدرس قبلی هنوز روی سرور نخست است.');
        $this->transition($run,'unassigned-new',$now);
    }

    private function finishVerification(array $run): void
    {
        if ($run['answer']!=='green' && empty($run['deletedAt'])) { return; }
        $used=$this->db->get('used');
        if (($used[$run['ip']]??null)===self::VERIFY_RESERVATION) { unset($used[$run['ip']]); }
        $this->db->set('used',$used);
        $this->db->set('retired:'.$run['ip'],[]);
        $this->db->event($run['nodeName'],'float-verified',$run['ip'].(!empty($run['deletedAt'])
            ?' • بعد از دو تست قرمز و تأیید سلامت مقصد، حذف در هتزنر تأیید شد.'
            :' • تست سالم بود و شناور به مخزن برگشت.'),false);
    }

    private function deleteVerifiedRetired(array &$run,int $now): void
    {
        [$origin,$current]=$this->originContext($run);
        $state=$this->db->get('state:'.$run['origin']);
        if ($current!==$run['replacement'] || ($state['ip']??null)!==$current || ($state['signal']??'')!=='healthy'
            || ($state['at']??0)<$now-90
            || FleetEngine::freshRotationGreen($origin,$state,max($now-300,$run['stableAt']-120,$state['repairAt']??0))===null) {
            $run['detail']='دو تست قرمز ثبت شد. سلامت تازهٔ IP جایگزین هنوز برای حذف تأیید نشده است.';
            $this->complete($run,$now);
            return;
        }
        $f=$this->floating($run,[],true);
        ensureFleet(($f['protection']['delete']??true)===false && ($this->db->get('used')[$run['ip']]??null)===self::VERIFY_RESERVATION,
            'مالکیت یا اجازهٔ حذف شناور قبلی تأیید نشد.');
        $this->transition($run,'verify-delete-confirm',$now);
        $this->api->retireFloat($run['fid'],true);
    }

    private function confirmVerifiedRetired(array &$run,int $now): void
    {
        if (!self::absent($this->api->inventory(),$run['fid'],$run['ip'])) { $this->wait($run,$now); return; }
        $run['deletedAt']=$now;
        $this->complete($run,$now);
    }

    public function resumeVerification(int $fid,int $now): void
    {
        $key=null;
        foreach (self::activeVerifications($this->db) as $slot=>$candidate) {
            if ($candidate['fid']===$fid && $candidate['stage']==='hold') { $key=$slot; $run=$candidate; break; }
        }
        ensureFleet($key!==null,'این بازآزمایی در وضعیت توقف عملیاتی نیست.');
        if ($run['resume']==='origin-cleanup') { $run['resume']='origin-release'; }
        if ($run['resume']==='assigning' && $this->floating($run)['server']===null) {
            $run['resume']='unassigned-new';
        }
        $this->resumeItem($run,$now);
        $this->db->set($key,$run);
    }
}
