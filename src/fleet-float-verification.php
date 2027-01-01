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
        foreach ($db->sql("SELECT v FROM kv WHERE k LIKE 'float-verify-input:%' ORDER BY rowid") as $row) {
            $request=json_decode($row['v'],true,12,JSON_THROW_ON_ERROR);
            $rows[$request['fid']]=$request;
        }
        return $rows;
    }

    public function submitPoolCheck(int $fid,string $ip,int $now,?array $checks=null,string $target='',bool $inPlace=false): void
    {
        $db=$this->db;
        $f=array_column($db->get('inventory')['floats']??[],null,'id')[$fid]??[];
        ensureFleet(App::publicIPv4($ip) && ($f['ip']??null)===$ip && !$f['blocked'],'شناور تأیید نشد. فهرست هتزنر را بازخوانی کنید.');
        if ($inPlace) {
            ensureFleet($f['server']>0 && in_array($f['server'],array_column($this->api->cfg['nodes'],'serverId'),true),
                'سرور فعلی شناور در پایش ثبت نشده است.');
        } else {
            ensureFleet($target==='' || $target==='alternate' || isset($this->api->cfg['nodes'][$target]),'سرور تست نامعتبر است.');
        }
        // Inbox writes are independent of the fleet lock. The worker rechecks live ownership before reservation.
        $item=['fid'=>$fid,'ip'=>$ip,'next'=>$now,'checks'=>self::checks($checks),'testNode'=>$target,'manual'=>true];
        if ($inPlace) { $item['inPlace']=$f['server']; }
        $db->sql('INSERT OR IGNORE INTO kv(k,v) VALUES(?,?)',['float-verify-input:'.$fid,json_encode($item,JSON_THROW_ON_ERROR)]);
    }

    private function assertFreeTest(array $float,array $used,bool $manual): bool
    {
        $fid=$float['id'];
        $ip=$float['ip'];
        $reservation=$used[$ip]??null;
        ensureFleet($float['server']===null,'در انتظار آزاد شدن شناور در هتزنر.');
        ensureFleet($float['zone']!=='','در انتظار بازخوانی منطقهٔ شناور از هتزنر.');
        ensureFleet(!in_array($this->db->get('reviews')[$fid]['stage']??null,['checking','pending','hold'],true),
            'در انتظار پایان بازآزمایی یا آزادسازی قبلی همین IP.');
        $activeRotation=$this->db->sql("SELECT 1 FROM kv WHERE k GLOB 'job:*'
            AND (json_extract(v,'$.old')=? OR json_extract(v,'$.new')=?) LIMIT 1",[$ip,$ip])->fetchColumn();
        ensureFleet($activeRotation===false,'در انتظار پایان تعویض فعال همین IP.');
        if ($reservation===null || $reservation===self::VERIFY_RESERVATION) { return false; }

        // A completed or closed rotation can leave its owner marker behind. Recheck the
        // individual allocation before using it, even when the inventory lists it as free.
        ensureFleet($manual,'در انتظار آزاد شدن رزرو تعویض IP.');
        $fresh=$this->api->hc('floating_ips/'.$fid)['floating_ip']??[];
        ensureFleet(($fresh['id']??null)===$fid && ($fresh['ip']??null)===$ip && ($fresh['name']??null)===$float['name']
            && array_key_exists('server',$fresh) && $fresh['server']===null && ($fresh['blocked']??true)===false,
            'در انتظار تأیید آزاد بودن همین شناور در هتزنر.');
        return true;
    }

    private function drainVerificationInbox(int $now,int $limit,?array &$inventory): void
    {
        foreach (self::verificationInbox($this->db) as $fid=>$item) {
            if ($item['next']>$now) { continue; }
            if ($limit--<=0) { break; }
            $key='float-verify-input:'.$fid;
            try {
                $inventory??=$this->api->inventory();
                $float=array_column($inventory['floats'],null,'id')[$fid]??[];
                if (($float['ip']??null)!==$item['ip'] || $float['blocked']) {
                    $this->db->sql('DELETE FROM kv WHERE k=?',[$key]);
                    $this->db->event('Hetzner','float-verify-inbox',$item['ip'].' • شناور دیگر در دسترس نیست.',false);
                    continue;
                }
                $this->queuePoolCheck($fid,$item['ip'],$now,$item+['manual'=>true],$inventory);
                $this->db->sql('DELETE FROM kv WHERE k=?',[$key]);
            } catch (Throwable $failure) {
                $item['error']=FleetEngine::error($failure);
                $item['next']=$now+30;
                $this->db->set($key,$item);
            }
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
                $quality[$row['fid']]=array_intersect_key($item,array_flip(['ip','answer','testedAt','networks','monitorNetworks','metrics',
                    'nodeName','detail','testRoute','verification','originName','manualApprovedAt','checks','probes','sid']));
            }
        }
        return $quality;
    }

    public static function testHistory(FleetStore $db,array $inventory,bool $compact=false): array
    {
        $ips=array_column($inventory['floats']??[],'ip','id');
        if (!$ips) { return []; }
        $placeholders=implode(',',array_fill(0,count($ips),'?'));
        $history=[];
        $seen=[];
        foreach ($db->sql("SELECT fid,payload FROM float_check_history WHERE fid IN ($placeholders) ORDER BY at DESC,rowid DESC",array_keys($ips)) as $row) {
            $fid=$row['fid'];
            $item=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            if (($item['ip']??null)!==$ips[$fid]) { continue; }
            if ($compact) {
                $checks=$item['checks']??[];
                if (!array_diff($checks,$seen[$fid]??[])) { continue; }
                $seen[$fid]=array_merge($seen[$fid]??[],$checks);
                // Live reports KB/s. Keep only per-test means in list views.
                foreach (['upload','download'] as $key) {
                    if (!in_array($key,$checks,true)) { continue; }
                    $rates=array_filter(array_column($item['metrics']??[],$key),
                        static fn($v)=>is_numeric($v) && is_finite((float)$v) && $v>0);
                    if ($rates) { $item['meanKBps'][$key]=round(array_sum($rates)/count($rates),2); }
                }
                unset($item['metrics'],$item['networks']);
            }
            $history[$fid][]=$item;
        }
        return $history;
    }

    private function recordCheck(array $run,int $now): void
    {
        if (empty($run['ticket'])) { return; }
        $item=array_intersect_key($run,array_flip(['ip','node','nodeName','answer','detail','testRoute','networks',
            'monitorNetworks','metrics','probes','inPlace','retiredAttempt']));
        $item+=['sid'=>$run['identity'][0],'checks'=>$run['checks']??self::CHECKS,'testedAt'=>$now];
        $this->db->sql('INSERT OR IGNORE INTO float_check_history(fid,ticket,at,payload) VALUES(?,?,?,?)',
            [$run['fid'],$run['ticket'],$now,json_encode($item,JSON_THROW_ON_ERROR)]);
        $this->db->sql('DELETE FROM float_check_history WHERE fid=? AND rowid NOT IN
            (SELECT rowid FROM float_check_history WHERE fid=? ORDER BY at DESC,rowid DESC LIMIT 12)',[$run['fid'],$run['fid']]);
    }

    public function queuePoolCheck(int $fid,string $ip,int $now,array $options=[],?array $inventory=null): void
    {
        $db=$this->db;
        $used=$db->get('used');
        $queue=$db->get('float-verification-queue');
        $active=array_column(self::activeVerifications($db),null,'fid')[$fid]??[];
        $scan=$db->get('float-scan');
        $item=$this->result($fid);
        if (($queue[$fid]['ip']??null)===$ip || (($active['fid']??null)===$fid && $active['stage']!=='done' && $active['ip']===$ip)) { return; }
        ensureFleet(!isset($db->get('float-free-deletes')[$fid]),'در انتظار تأیید حذف قبلی همین IP.');
        ensureFleet(!isset($db->get('float-scan-requests')[$fid]),'در انتظار درخواست بازآزمایی یا تأیید قبلی همین IP.');
        $inv=$inventory??$this->api->inventory();
        $f=array_column($inv['floats'],null,'id')[$fid]??[];
        $quarantined=($used[$ip]??null)===self::VERIFY_RESERVATION && !empty($item['verification'])
            && ($item['ip']??null)===$ip && empty($item['deletedAt']);
        ensureFleet(App::publicIPv4($ip) && ($f['ip']??null)===$ip && !$f['blocked'],'هویت شناور تأیید نشد.');
        if (($scan['stage']??'done')!=='done') {
            $lanes=$scan['lanes']??[$scan];
            $sameBatch=isset($scan['batch']) && $scan['batch']===($item['batch']??null);
            ensureFleet(!in_array($fid,array_column($lanes,'fid'),true) && !in_array($f['name'],array_column($lanes,'name'),true)
                && ($scan['fid']??null)!==$fid
                && (!$sameBatch || (empty($item['pendingPublish']) && empty($scan['finishRequested']))),
                'در انتظار پایان عملیات روی همین IP در دور اسکن.');
        }
        $inPlace=$options['inPlace']??null;
        $reclaim=false;
        if ($inPlace!==null) {
            ensureFleet($inPlace>0 && $f['server']===$inPlace,'تخصیص شناور از زمان درخواست تغییر کرده است.');
        } else {
            $reclaim=$this->assertFreeTest($f,$used,!empty($options['manual']));
            $this->api->checkUnused($ip);
        }
        $request=['fid'=>$fid,'ip'=>$ip,'name'=>$f['name'],'zone'=>$f['zone'],'next'=>$now,
            'checks'=>self::checks($options['checks']??null),'testNode'=>$options['testNode']??''];
        if (!empty($options['manual'])) {
            $request+=['manual'=>true,'keepReservation'=>isset($used[$ip])];
        }
        if ($inPlace!==null) { $request['inPlace']=$inPlace; }
        if ($inPlace===null && $request['testNode']==='alternate') {
            $last=self::testHistory($db,['floats'=>[$f]])[$fid][0]??$item;
            ensureFleet(($last['sid']??0)>0,'برای انتخاب سرور دیگر، ابتدا یک سرور مشخص برای تست انتخاب کنید.');
            $request['excludeSid']=$last['sid'];
            $request['testNode']='';
        }
        if ($quarantined && isset($item['originSid']) && empty($options['testNode'])) {
            $request['excludeSid']=$item['originSid'];
            $request['originName']=$item['originName']??'';
        }
        $db->db->beginTransaction();
        try {
            $this->enqueueVerification($request);
            if ($reclaim) {
                $db->event('Hetzner','float-verify-reservation-reclaimed',$ip.' • رزرو قبلی به رزرو بررسی مجدد تبدیل شد.',false);
            }
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
    }

    // The rotation transaction queues this only after reading the new authoritative DNS value.
    public function queueRetired(string $id,array $node,array $job,int $when): void
    {
        $schedule=[];
        if (isset($job['retiredAt'])) {
            $policy=self::retiredPolicy($this->db,$id);
            if (!in_array($policy,['release','delete'],true)) { return; }
            $fid=$job['previousFid'];
            $queued=$this->db->get('float-verification-queue')[$fid]??null;
            if (($queued && (isset($queued['retiredAt']) || ($queued['origin']??null)!==$id || ($queued['ip']??null)!==$job['old']))
                || in_array($fid,array_column(self::activeVerifications($this->db),'fid'),true)) { return; }
            $schedule=['retiredAt'=>$job['retiredAt'],'retiredAttempt'=>1,'autoRetire'=>$policy==='delete',
                'replacement'=>$job['new']];
            $when=max($when,$job['retiredAt']+3600);
        }
        $this->enqueueVerification(['fid'=>$job['previousFid'],'ip'=>$job['old'],'name'=>$job['oldName'],
            'origin'=>$id,'originName'=>$node['name'],'excludeSid'=>$node['serverId'],
            'originIdentity'=>self::identity($node),'next'=>$when]+$schedule+
            (isset($job['reviewLink'])?['reviewLink'=>$job['reviewLink']]:[])+
            (!empty($job['autoRetire'])?['autoRetire'=>true,'replacement'=>$job['new'],'stableAt'=>$when]:[]));
    }

    public static function retiredPolicy(FleetStore $db,string $id,string $default='delete'): string
    {
        $policy=$default;
        foreach (FleetCatalog::reviewLinks($db) as $link) {
            if (($link['node']??null)!==$id) { continue; }
            if (in_array($link['policy'],['off','audit'],true)) { return $link['policy']; }
            if ($link['policy']==='release') { $policy='release'; }
            if ($link['policy']==='delete' && $policy==='off') { $policy='delete'; }
        }
        return $policy;
    }

    private function enqueueVerification(array $request): void
    {
        $queue=$this->db->get('float-verification-queue');
        $used=$this->db->get('used');
        $queue[$request['fid']]=$request;
        $this->db->set('float-verification-queue',$queue);
        if (empty($request['inPlace'])) {
            $used[$request['ip']]=self::VERIFY_RESERVATION;
            $this->db->set('used',$used);
        }
    }

    private function verificationView(): array
    {
        $inbox=self::verificationInbox($this->db);
        $rows=$this->db->get('float-verification-queue')+$inbox;
        foreach (self::activeVerifications($this->db) as $active) { $rows[$active['fid']]=$active; }
        foreach ($rows as &$row) {
            $canCancel=($row['stage']??'queued')==='queued' && (!empty($row['manual']) || isset($inbox[$row['fid']]));
            $row=array_intersect_key($row,array_flip(['fid','ip','name','nodeName','originName','stage','next','error','networks',
                'monitorNetworks','checks','inPlace','retiredAttempt','retiredAt']));
            $row['stage']??='queued';
            $row['canCancel']=$canCancel;
        }
        unset($row);
        return $rows;
    }

    public function cancelPoolCheck(int $fid,string $ip): void
    {
        $db=$this->db;
        $queue=$db->get('float-verification-queue');
        $input=self::verificationInbox($db)[$fid]??[];
        $request=$queue[$fid]??[];
        ensureFleet(($input['ip']??null)===$ip || (!empty($request['manual']) && ($request['ip']??null)===$ip),
            'این تست شروع شده یا دیگر در صف نیست.');
        $db->db->beginTransaction();
        try {
            if (($input['ip']??null)===$ip) { $db->sql('DELETE FROM kv WHERE k=?',['float-verify-input:'.$fid]); }
            if (!empty($request['manual']) && ($request['ip']??null)===$ip) {
                unset($queue[$fid]);
                $db->set('float-verification-queue',$queue);
                $used=$db->get('used');
                if (empty($request['keepReservation']) && empty($request['inPlace']) && ($used[$ip]??null)===self::VERIFY_RESERVATION) {
                    unset($used[$ip]);
                    $db->set('used',$used);
                }
            }
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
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
        $keys=empty($this->api->base['backup_monitor_url'])?[self::VERIFY_KEYS[0]]:self::VERIFY_KEYS;
        $active=self::activeVerifications($db);
        foreach ($active as $key=>$run) {
            if ($this->automation?->paused()) { return; }
            $this->verification=$key;
            try { $this->advanceItem($run,$now); }
            finally { $this->verification=null; }
        }
        $active=self::activeVerifications($db);
        $available=array_values(array_diff($keys,array_keys($active)));
        $inventory=null;
        if ($this->automation?->paused()) { return; }
        $this->drainVerificationInbox($now,count($keys)+1,$inventory);
        if (!$available) { return; }
        $queue=$db->get('float-verification-queue');
        $attempts=count($keys)+1;
        foreach ($queue as $fid=>$request) {
            if ($this->automation?->paused()) { return; }
            if ($request['next']>$now) { continue; }
            if (!$available || $attempts--<=0) { break; }
            try {
                $inventory??=$this->api->inventory();
                $r=$this->prepareVerification($request,$now,$inventory,array_column(array_column($active,'identity'),0));
                $db->db->beginTransaction();
                try {
                    $slot=$available[0];
                    $db->set($slot,$r);
                    unset($queue[$fid]);
                    $db->set('float-verification-queue',$queue);
                    $db->db->commit();
                } catch (Throwable $failure) {
                    $db->db->rollBack();
                    throw $failure;
                }
                array_shift($available);
                $active[$slot]=$r;
            } catch (Throwable $failure) {
                $queue[$fid]['next']=$now+30;
                $queue[$fid]['error']=FleetEngine::error($failure);
                $db->set('float-verification-queue',$queue);
            }
        }
    }

    private function prepareVerification(array $request,int $now,array $inv,array $occupied): array
    {
        $api=$this->api;
        $f=array_column($inv['floats'],null,'id')[$request['fid']]??[];
        $inPlace=$request['inPlace']??null;
        ensureFleet(($f['ip']??null)===$request['ip'] && ($f['name']??null)===$request['name'] && !$f['blocked']
            && ($inPlace!==null ? $f['server']===$inPlace : ($f['server']===null || $f['server']===($request['originIdentity'][0]??null)))
            && $f['zone']!=='',
            'مالکیت، نام یا وضعیت شناور برای بازآزمایی تغییر کرده است.');
        $raw=$api->hc('floating_ips/'.$request['fid'])['floating_ip']??[];
        $loc=$raw['home_location']['name']??'';
        ensureFleet($loc!=='' && ($raw['ip']??null)===$request['ip'],'لوکیشن شناور قابل تأیید نیست.');
        $target=$this->selectTestTarget($request,$inv,$f['zone'],$now,$occupied);
        return array_replace($request,$target,[
            'stage'=>$inPlace!==null?'attached-check':(isset($request['origin'])?'origin-release':'unassigned-new'),
            'verification'=>true,'originSid'=>$request['excludeSid']??null,'loc'=>$loc,
            'next'=>$now,'deadline'=>$now+180,'done'=>0,'total'=>1,'remaining'=>1,
            'retest'=>$request['fid'],'error'=>null,
        ]);
    }

    private function selectTestTarget(array $request,array $inv,string $zone,int $now,array $occupied=[]): array
    {
        $api=$this->api;
        $inPlace=$request['inPlace']??null;
        $explicit=$request['testNode']??'';
        $catalog=(new FleetCatalog($this->db))->view()['entries'];
        $links=FleetCatalog::reviewLinks($this->db);
        $servers=array_column($inv['servers'],null,'id');
        $nodes=$api->cfg['nodes'];
        if ($inPlace===null && $explicit==='' && $occupied) {
            $load=array_count_values($occupied);
            uasort($nodes,static fn($a,$b)=>($load[$a['serverId']]??0)<=>($load[$b['serverId']]??0));
        }
        foreach ($nodes as $id=>$node) {
            if (($inPlace===null && ($node['mode']!=='live' || $node['user']!=='root'))
                || ($inPlace!==null && $node['serverId']!==$inPlace)
                || ($explicit!=='' && $explicit!==$id) || $node['serverId']===($request['excludeSid']??null)
                || ($inPlace===null && $explicit==='' && !self::automaticTestHost($node))
                || ($servers[$node['serverId']]['zone']??null)!==$zone) { continue; }
            $recordIp=$inPlace!==null?$api->record($node)['content']:null;
            $refs=[];
            foreach ($links as $link) {
                if (($link['node']??null)===$id && !empty($link['entry'])) { $refs[]=$link['entry']; }
            }
            foreach ($catalog as $entry) {
                if (in_array($entry['panel'].':'.$entry['host'],$node['hosts'],true)) { $refs[]=$entry['id']; }
            }
            foreach (array_unique($refs) as $ref) {
                $run=['node'=>$id,'nodeName'=>$node['name'],'zone'=>$zone,'identity'=>self::identity($node),
                    'entry'=>$ref,'prefix'=>$api->cfg['prefix'],'recordIp'=>$recordIp,'inPlace'=>$inPlace,
                    'directOnly'=>$inPlace===null && $explicit===''];
                if (!self::source($this->db,$run,$now)) { continue; }
                try {
                    if ($inPlace===null) {
                        $server=$api->server($node,$inv);
                        $this->approveProvisioning($run,$node,$now,$server);
                        $api->ssh($node,$server);
                    }
                } catch (Throwable $failure) {
                    Diagnostics::write($this->db->base,'fleet.verification_target_wait',
                        Diagnostics::error($failure)+['node'=>$node['name']]);
                    continue;
                }
                return $run;
            }
        }
        throw new FleetError(match(true) {
            $inPlace!==null=>'منتظر کانفیگ منطبق با DNS سرور فعلی هستیم.',
            $explicit!==''=>'سرور انتخاب‌شده یا کانفیگ تست آن در این منطقه آماده نیست.',
            isset($request['excludeSid'])=>'در انتظار سرور مستقیم دیگری در همین منطقه با کانفیگ منطبق هستیم.',
            default=>'در انتظار سرور مستقیم سالم در همین منطقه با کانفیگ منطبق هستیم.',
        });
    }

    private function originContext(array $run,bool $requirePolicy=true): array
    {
        $node=$this->api->cfg['nodes'][$run['origin']]??null;
        ensureFleet($node && self::identity($node)===$run['originIdentity'] && $node['user']==='root'
            && !$this->db->get('job:'.$run['origin']) && !$this->db->get('reboot:'.$run['origin']),
            'هویت سرور قبلی تغییر کرده یا عملیات دیگری روی آن فعال است.');
        $record=$this->api->record($node);
        if ($requirePolicy && isset($run['reviewLink'])) {
            ensureFleet(in_array($run['reviewLink'],FleetCatalog::reviewLinks($this->db),true),
                'سیاست بازآزمایی سرور قبلی تغییر کرده است.');
        }
        if ($requirePolicy && isset($run['retiredAt'])) {
            ensureFleet($node['mode']==='live' && in_array(self::retiredPolicy($this->db,$run['origin']),['release','delete'],true),
                'سیاست بازآزمایی سرور قبلی تغییر کرده است.');
        }
        ensureFleet($record['content']!==$run['ip'],'شناور هنوز روی DNS سرور قبلی است.');
        $this->api->checkUnused($run['ip']);
        return [$node,$record['content']];
    }

    private function startAttachedCheck(array &$run,array $node,int $now): void
    {
        $remote=$this->floating($run);
        ensureFleet($remote['server']===$node['serverId'] && $this->api->record($node)['content']===$run['recordIp'],
            'تخصیص شناور یا DNS سرور از زمان درخواست تغییر کرده است.');
        $entry=self::source($this->db,$run,$now);
        ensureFleet($entry!==null,'کانفیگ فعال این سرور هنوز با داده‌های مانیتورینگ منطبق نیست.');
        $this->enterLive($run,$entry,$now);
    }

    private function finishAttachedCheck(array &$run,array $node,int $now,string $answer): void
    {
        try {
            $remote=$this->floating($run);
            ensureFleet($remote['server']===$node['serverId'] && $this->api->record($node)['content']===$run['recordIp'],
                'تخصیص شناور یا DNS سرور حین تست تغییر کرد.');
        } catch (Throwable $failure) {
            $answer='retry';
            $run['detail']=FleetEngine::error($failure);
            unset($run['networks'],$run['monitorNetworks'],$run['metrics'],$run['probes']);
        }
        $run['answer']=$answer;
        $run['stage']='done';
        $this->db->db->beginTransaction();
        try {
            $this->recordCheck($run,$now);
            $this->db->set('result:'.$run['fid'],[]);
            $this->save($run);
            $this->db->db->commit();
        } catch (Throwable $failure) {
            $this->db->db->rollBack();
            throw $failure;
        }
        if ($answer==='green' && $run['recordIp']!==$run['ip']) {
            try {
                (new FleetReview($this->db,$this->api))->releaseAttachedGreen($run['node'],$node,$remote,$run['recordIp'],$now);
            } catch (Throwable $failure) {
                Diagnostics::write($this->db->base,'fleet.review_error',['ip'=>$run['ip']]+Diagnostics::error($failure));
            }
        }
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
        [$origin,$ip]=$this->originContext($run,false);
        if ($this->floating($run)['server']!==null) { $this->wait($run,$now); return; }
        $inv=$this->api->inventory();
        $server=$this->api->server($origin,$inv);
        $assigned=array_column(array_filter($inv['floats'],static fn($f)=>$f['server']===$server['id'] && !$f['blocked']),'ip');
        ensureFleet($ip===$server['ip'] || in_array($ip,$assigned,true),'IP فعلی سرور قبلی در هتزنر تطبیق ندارد.');
        $result=$this->api->persistFloating($origin,$server,$assigned,[$run['ip']]);
        ensureFleet(!in_array($run['ip'],$result['present'],true),'آدرس قبلی هنوز روی سرور نخست است.');
        $this->transition($run,'unassigned-new',$now);
    }

    private function finishVerification(array $run,bool $batchReview=false): void
    {
        $released=$run['answer']==='green' || !empty($run['deletedAt']);
        if (!$released && !$batchReview) { return; }
        $used=$this->db->get('used');
        if (($used[$run['ip']]??null)===self::VERIFY_RESERVATION) { unset($used[$run['ip']]); }
        $this->db->set('used',$used);
        if (!$released) { return; }
        $this->db->set('retired:'.$run['ip'],[]);
        if (isset($run['retiredAt'])) {
            $history=$this->db->get('float-review-history');
            array_unshift($history,['ip'=>$run['ip'],'node'=>$run['originName'],'action'=>empty($run['deletedAt'])?'released':'deleted',
                'at'=>$run['deletedAt']??$run['testedAt']]);
            $this->db->set('float-review-history',array_slice($history,0,12));
        }
        $this->db->event($run['originName']??$run['nodeName'],'float-verified',$run['ip'].(!empty($run['deletedAt'])
            ?' • فیلتری در بازآزمایی تأیید شد و حذف از هتزنر بازخوانی شد.'
            :' • تست سالم بود و شناور به مخزن برگشت.'),false);
    }

    private function finishRetiredAttempt(array &$run,int $now): void
    {
        if ($run['retiredAttempt']===1) {
            $run['retiredRetryAt']=max($run['retiredAt']+7200,$now+300);
            $run['detail']='نتیجهٔ دور اول ثبت شد و بازآزمایی دوم در صف است.';
        } elseif ($run['answer']==='red') {
            $run['detail']='نتیجهٔ قرمز ثبت شد و شرایط حذف خودکار تأیید نشد.';
        }
        $this->complete($run,$now);
    }

    private function deleteVerifiedRetired(array &$run,int $now): void
    {
        [$origin,$current]=$this->originContext($run);
        $state=$this->db->get('state:'.$run['origin']);
        if (isset($run['retiredAt'])) {
            $green=($state['ip']??null)===$current && ($state['at']??0)>=$now-90
                && FleetEngine::freshRotationGreen($origin,$state,max($now-300,$run['retiredAt'],
                    $state['lastChange']??0,$state['repairAt']??0))!==null;
            $secondRed=$run['retiredAttempt']===2 && ($run['firstRetiredAnswer']??null)==='red'
                && $run['identity'][0]!==$origin['serverId'];
            $confirmed=self::retiredPolicy($this->db,$run['origin'])==='delete' && ($green || $secondRed)
                && self::source($this->db,$run,$now)!==null;
            if (!$confirmed) {
                $this->finishRetiredAttempt($run,$now);
                return;
            }
            $inventory=$this->api->inventory();
            $server=$this->api->server($origin,$inventory);
            $owned=array_filter($inventory['floats'],static fn($float)=>$float['server']===$server['id'] && !$float['blocked']);
            ensureFleet($current===$server['ip'] || in_array($current,array_column($owned,'ip'),true),
                'مالکیت IP فعلی سرور مبدأ در هتزنر تأیید نشد.');
        } elseif ($current!==$run['replacement'] || ($state['ip']??null)!==$current || ($state['signal']??'')!=='healthy'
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
        try { $this->api->retireFloat($run['fid'],true); }
        catch (Throwable $failure) {
            $run['error']=FleetEngine::error($failure);
            if (empty($run['retiredDeleteRetried'])) { $run['retiredDeleteRetryAt']=$now+20; }
            $this->save($run);
            Diagnostics::write($this->db->base,'fleet.review_error',['ip'=>$run['ip']]+Diagnostics::error($failure));
        }
    }

    private function confirmVerifiedRetired(array &$run,int $now): void
    {
        if (!in_array($run['fid'],array_column($this->api->inventory()['floats'],'id'),true)) {
            $run['deletedAt']=$now;
            $this->complete($run,$now);
            return;
        }
        if (isset($run['retiredDeleteRetryAt']) && $run['retiredDeleteRetryAt']<=$now && $now<$run['deadline']) {
            unset($run['retiredDeleteRetryAt']);
            $run['retiredDeleteRetried']=true;
            $this->save($run);
            $this->deleteVerifiedRetired($run,$now);
            return;
        }
        $this->wait($run,$now);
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
