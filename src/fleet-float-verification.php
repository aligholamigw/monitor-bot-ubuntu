<?php
declare(strict_types=1);

trait FleetFloatVerification
{
    public const VERIFY_RESERVATION='verification';
    private bool $verification=false;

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
        $active=$db->get('float-verification');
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
            'originIdentity'=>self::identity($node),'next'=>$when]);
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
        $rows=$this->db->get('float-verification-queue');
        $active=$this->db->get('float-verification');
        if ($active && $active['stage']!=='done') { $rows[$active['fid']]=$active; }
        foreach ($rows as &$row) {
            $row=array_intersect_key($row,array_flip(['fid','ip','name','nodeName','originName','stage','next','error','networks']));
            $row['stage']??='queued';
        }
        unset($row);
        return $rows;
    }

    private function releaseQuarantineAllowed(int $fid,string $ip): bool
    {
        $active=$this->db->get('float-verification');
        if (isset($this->db->get('float-verification-queue')[$fid])
            || (($active['fid']??null)===$fid && $active['stage']!=='done')) { return false; }
        $result=$this->result($fid);
        return !empty($result['verification']) && ($result['ip']??null)===$ip && empty($result['deletedAt']);
    }

    private function advanceVerification(int $now): void
    {
        $db=$this->db;
        $run=$db->get('float-verification');
        if ($run && $run['stage']!=='done') {
            $this->verification=true;
            try { $this->advanceItem($run,$now); }
            finally { $this->verification=false; }
            return;
        }
        $queue=$db->get('float-verification-queue');
        foreach ($queue as $fid=>$request) {
            if ($request['next']>$now) { continue; }
            try {
                $r=$this->prepareVerification($request,$now);
                $db->db->beginTransaction();
                try {
                    $db->set('float-verification',$r);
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
        if ($run['answer']!=='green') { return; }
        $used=$this->db->get('used');
        if (($used[$run['ip']]??null)===self::VERIFY_RESERVATION) { unset($used[$run['ip']]); }
        $this->db->set('used',$used);
        $this->db->set('retired:'.$run['ip'],[]);
        $this->db->event($run['nodeName'],'float-verified',$run['ip'].' • تست سالم بود و شناور به مخزن برگشت.',false);
    }

    public function resumeVerification(int $fid,int $now): void
    {
        $run=$this->db->get('float-verification');
        ensureFleet(($run['stage']??null)==='hold' && $run['fid']===$fid,'این بازآزمایی در وضعیت توقف عملیاتی نیست.');
        if ($run['resume']==='origin-cleanup') { $run['resume']='origin-release'; }
        if ($run['resume']==='assigning' && $this->floating($run)['server']===null) {
            $run['resume']='unassigned-new';
        }
        $this->resumeItem($run,$now);
        $this->db->set('float-verification',$run);
    }
}
