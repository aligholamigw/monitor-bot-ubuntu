<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-catalog.php';

/** The maintenance worker owns the queue. The shared Live scheduler only publishes results. */
final class FleetReview
{
    public function __construct(private FleetStore $db,private FleetApi $api,private ?AutomationPause $automation=null) {}

    public static function verdict(LiveVerdict $verdict,array $job): string
    {
        $results=$job['results']??[];
        if (count($results)!==5 || $verdict===LiveVerdict::Inconclusive) { return 'retry'; }
        $states=[];
        foreach ($results as $r) {
            $key=$r['worker_id'];
            $checks=array_column($r['checks'],'status','name');
            $summary=$r['summary']??'';
            if (in_array($summary,['blocked','down'],true) && in_array($checks['connect']??'',['blocked','down'],true)) {
                $states[$key]='red';
            } elseif ($summary==='ok' && ($checks['connect']??'')==='ok' && ($checks['upload']??'')==='ok') {
                $states[$key]='green';
            }
        }
        if (count($states)!==5) { return 'retry'; }
        $red=array_keys($states,'red',true);
        if (!$red && $verdict===LiveVerdict::Green) { return 'green'; }
        return $verdict===LiveVerdict::Unsuitable && count($red)===3 && !array_diff(LiveResult::PRIMARY,$red)?'red':'retry';
    }

    public static function intent(FleetStore $db,int $now): ?array
    {
        $slot=$db->get('review-slot');
        if (!$slot || $slot['until']<$now || $db->get('result:'.$slot['fid'])) { return null; }
        $row=$db->get('reviews')[$slot['fid']]??[];
        if (($row['ticket']??'')!==$slot['ticket'] || ($row['stage']??'')!=='checking') { return null; }
        $link=FleetCatalog::reviewLinks($db)[$row['host']]??[];
        $node=$db->settings()['nodes'][$row['id']]??null;
        $state=$db->get('state:'.$row['id']);
        if (!$node || !FleetFloatScan::automaticTestHost($node) || ($state['ip']??'')!==$row['active'] || ($state['signal']??'')!=='healthy'
            || ($state['at']??0)<$now-90 || $node['mode']!=='live' || $db->get('job:'.$row['id']) || $db->get('reboot:'.$row['id'])
            || $slot['revision']!==$db->settings()['revision'] || $link!==$row['link']) { return null; }
        $entry=(new FleetCatalog($db))->read($row['panel'])['entries'][$link['entry']]??null;
        if (!$entry || hash('sha256',$entry['source'])!==$row['digest']) { return null; }
        return [['purpose'=>'floating','ip'=>$row['ip'],'domain'=>null,'fid'=>$row['fid'],'ticket'=>$row['ticket']],$entry['source']];
    }

    public function matched(array $link,array $node,array $state,int $now,bool $requireHealthy=true,bool $manualScan=false): ?array
    {
        if (($requireHealthy && !$manualScan && $node['mode']!=='live') || $link['sid']!==$node['serverId'] || $node['dns']!==$link['dns']
            || $link['hostPin']!==hash('sha256',$node['hostKey']) || FleetEngine::domainAwaiting($node,$state)
            || ($requireHealthy && (($state['signal']??'')!=='healthy' || ($state['at']??0)<$now-90)) || empty($state['ip'])
            || $this->db->get('reboot:'.$link['node']) || $this->db->get('job:'.$link['node'])) { return null; }
        foreach (['p1','p2'] as $panel) {
            $entry=(new FleetCatalog($this->db))->read($panel)['entries'][$link['entry']]??null;
            if (!$entry || !in_array($panel.':'.$entry['host'],$node['hosts'],true)) { continue; }
            $feed=$this->db->get('feed:'.$panel)['data']??[];
            if (abs($now-($feed['now']??0))>90) { continue; }
            $rows=FleetCatalog::matchEntry($entry,FleetCatalog::activeRows($feed));
            if (in_array($state['ip'],array_column($rows,'ip'),true)) { return $entry; }
        }
        return null;
    }

    private function unused(array $row,array $node,array $state): array
    {
        $api=$this->api; $ip=$row['ip'];
        $inv=$api->inventory();
        $server=$api->server($node,$inv);
        $f=array_column($inv['floats'],null,'id')[$row['fid']]??null;
        ensureFleet($f && $f['ip']===$ip && $f['server']===$server['id'] && $f['name']===$row['name'] && !$f['blocked']
            && $server['ip']!==$ip && (!empty($row['manual']) ||
                ($api->cfg['prefix']!=='' && str_starts_with($f['name'],$api->cfg['prefix']))),'تخصیص شناور تغییر کرده است.');
        ensureFleet($ip!==$state['ip'] && $api->record($node)['content']===$state['ip'],'آدرس فعال تغییر کرده است.');
        if (!empty($row['attachedGreen'])) {
            $assigned=array_filter($inv['floats'],static fn($float)=>$float['server']===$server['id'] && !$float['blocked']);
            ensureFleet($state['ip']===$server['ip'] || in_array($state['ip'],array_column($assigned,'ip'),true),
                'IP فعلی دامنه روی همین سرور تأیید نشد.');
        }
        foreach ($api->cfg['nodes'] as $id=>$other) {
            $job=$this->db->get('job:'.$id);
            ensureFleet(!in_array($ip,[$job['old']??'',$job['new']??'',$this->db->get('state:'.$id)['ip']??''],true),'شناور در حال استفاده است.');
        }
        return [$server,$inv];
    }

    public function manualDelete(string $id,int $fid,string $ip): void
    {
        $db=$this->db;
        $node=$this->api->cfg['nodes'][$id]??null;
        $state=$db->get('state:'.$id);
        $review=$db->get('reviews')[$fid]??[];
        ensureFleet($fid>0 && App::publicIPv4($ip) && $node && $node['mode']==='live' && !empty($state['ip'])
            && !$db->get('job:'.$id) && !$db->get('reboot:'.$id)
            && ($db->get('used')[$ip]??null)!==FleetFloatScan::VERIFY_RESERVATION
            && !in_array($review['stage']??'',['pending','hold','checking'],true),
            'سرور یا شناور در وضعیت مناسب برای حذف دستی نیست.');
        $float=array_column($db->get('inventory')['floats']??[],null,'id')[$fid]??null;
        ensureFleet($float && $float['ip']===$ip && $float['server']===$node['serverId'],'فهرست شناورها را بازخوانی کنید.');
        ensureFleet(!FleetFloatScan::isTemporary($float['name']),'این IP در گردش اسکن شناور است.');
        $row=['id'=>$id,'fid'=>$fid,'ip'=>$ip,'name'=>$float['name'],'manual'=>true,'delete'=>true,'link'=>[
            'sid'=>$node['serverId'],'dns'=>$node['dns'],'hostPin'=>hash('sha256',$node['hostKey'])
        ]];
        $now=time();
        $row['evidence']=$review['evidence']??'manual:'.bin2hex(random_bytes(12));
        $this->beginUnassign($row,$node,$state,$now);
        $db->event($node['name'],'float-delete-request',$ip.' • درخواست دستی حذف ثبت شد.',false);
    }

    private function beginUnassign(array &$row,array $node,array $state,int $now): void
    {
        $db=$this->db;
        $fid=$row['fid']; $ip=$row['ip'];
        [$server]=$this->unused($row,$node,$state);
        ensureFleet($node['user']==='root','پاک‌سازی شناور به دسترسی SSH کاربر root نیاز دارد.');
        $this->api->ssh($node,$server);
        $this->api->checkUnused($ip);
        $fresh=$this->api->hc('floating_ips/'.$fid)['floating_ip']??[];
        ensureFleet(($fresh['id']??0)===$fid && ($fresh['ip']??null)===$ip && ($fresh['name']??null)===$row['name']
            && ($fresh['server']??null)===$server['id'] && ($fresh['blocked']??true)===false
            && (!$row['delete'] || ($fresh['protection']['delete']??true)===false),'مالکیت یا محافظت حذف تغییر کرده است.');
        $row=array_replace($row,['stage'=>'pending','at'=>$now,'next'=>$now+10,'operation'=>'unassign']);
        $used=$db->get('used'); $used[$ip]=$row['id'];
        $reviews=$db->get('reviews'); $reviews[$fid]=$row;
        $db->db->beginTransaction();
        try {
            if (!empty($row['manual'])) { $db->recordFilteredFloat($row['evidence'],$ip,$fid,$node['name'],'manual',$now); }
            $db->set('used',$used);
            $db->set('reviews',$reviews);
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
        try { $this->api->retireFloat($fid,false); }
        catch (Throwable $failure) {
            Diagnostics::write($db->base,'fleet.float_unassign_unknown',['ip'=>$ip]+Diagnostics::error($failure));
        }
    }

    public function markRetired(string $id,int $fid,bool $confirmed): void
    {
        $db=$this->db;
        $node=$this->api->cfg['nodes'][$id]??null;
        $state=$db->get('state:'.$id);
        $reviews=$db->get('reviews');
        ensureFleet($confirmed && $fid>0 && $node && $node['mode']==='live' && !empty($state['ip'])
            && !$db->get('job:'.$id) && !$db->get('reboot:'.$id) && !isset($reviews[$fid]),
            'وضعیت سرور یا شناور برای ثبت IP قبلی مناسب نیست.');
        $f=array_column($db->get('inventory')['floats']??[],null,'id')[$fid]??null;
        ensureFleet($f && $f['server']===$node['serverId'],'شناور اختصاص‌یافته را در مخزن بازخوانی کنید.');
        ensureFleet(!FleetFloatScan::isTemporary($f['name']),'این IP در گردش اسکن شناور است.');
        $ip=$f['ip'];
        $existing=$db->get('retired:'.$ip);
        ensureFleet(empty($existing['id']),'این آدرس از قبل به‌عنوان IP قبلی ثبت شده است.');
        $this->unused(['fid'=>$fid,'ip'=>$ip,'name'=>$f['name']],$node,$state);
        $this->api->checkUnused($ip);
        $now=time();
        $at=$now-3600;
        $db->db->beginTransaction();
        try {
            $db->set('retired:'.$ip,['id'=>$id,'sid'=>$node['serverId'],'dns'=>$node['dns'],'fid'=>$fid,'at'=>$at]);
            (new FleetFloatScan($db,$this->api))->queueRetired($id,$node,[
                'previousFid'=>$fid,'old'=>$ip,'oldName'=>$f['name'],'new'=>$state['ip'],'retiredAt'=>$at,
            ],$now);
            $db->db->commit();
        } catch (Throwable $failure) {
            $db->db->rollBack();
            throw $failure;
        }
        $db->event($node['name'],'float-retired',$ip.' • با تأیید مدیر برای بازآزمایی ثبت شد.',false);
    }

    public function releaseAttachedGreen(string $id,array $node,array $float,string $active,int $now): bool
    {
        $db=$this->db;
        $fid=$float['id'];
        $ip=$float['ip'];
        $review=$db->get('reviews')[$fid]??[];
        $prefix=$this->api->cfg['prefix'];
        if ($node['mode']!=='live' || $node['user']!=='root' || !App::publicIPv4($active) || $ip===$active
            || $float['server']!==$node['serverId'] || $float['blocked'] || $prefix==='' || !str_starts_with($float['name'],$prefix)
            || FleetFloatScan::isTemporary($float['name'])
            || !in_array(FleetFloatScan::retiredPolicy($db,$id,'off'),['release','delete'],true)
            || in_array($review['stage']??null,['checking','pending','hold'],true)
            || isset($db->get('float-verification-queue')[$fid]) || isset($db->get('float-free-deletes')[$fid])
            || isset(FleetFloatScan::verificationInbox($db)[$fid])
            || in_array($fid,array_column(FleetFloatScan::activeVerifications($db),'fid'),true)
            || !in_array($db->get('used')[$ip]??null,[null,$id],true)
            || $db->get('job:'.$id) || $db->get('reboot:'.$id)) { return false; }
        $row=['id'=>$id,'fid'=>$fid,'ip'=>$ip,'name'=>$float['name'],'attachedGreen'=>true,'delete'=>false,
            'link'=>['sid'=>$node['serverId'],'dns'=>$node['dns'],'hostPin'=>hash('sha256',$node['hostKey'])]];
        $this->beginUnassign($row,$node,['ip'=>$active],$now);
        $db->event($node['name'],'float-release-request',$ip.' • پس از تست سبز، فرایند بازگشت به مخزن شروع شد.',false);
        return true;
    }

    // Never repeat a provider mutation after a timeout. Resolve its outcome by reading inventory.
    private function reconcile(array $row,int $now): bool
    {
        $db=$this->db; $api=$this->api; $ip=$row['ip'];
        $node=$api->cfg['nodes'][$row['id']]??null;
        if (!$node || $node['mode']!=='live' || $row['link']['hostPin']!==hash('sha256',$node['hostKey']) || $node['serverId']!==$row['link']['sid'] || $node['dns']!==$row['link']['dns']
            || $db->get('job:'.$row['id']) || $db->get('reboot:'.$row['id'])) { return false; }
        $inv=$api->inventory(); $server=$api->server($node,$inv);
        $current=array_column($inv['floats'],null,'id')[$row['fid']]??null;
        $deleting=($row['operation']??null)==='delete';
        $olderDelete=!isset($row['operation']) && $row['delete'];
        if ($deleting || $olderDelete) {
            if ($current || in_array($ip,array_column($inv['floats'],'ip'),true)) { return false; }
        } elseif (!$current || $current['ip']!==$ip || $current['name']!==$row['name']
            || $current['server']!==null || $current['blocked']) { return false; }
        if (!$deleting) {
            ensureFleet($api->record($node)['content']!==$ip,'رکورد دوباره فعال شده است.');
            $api->checkUnused($ip);
            $assigned=[];
            foreach ($inv['floats'] as $f) {
                if ($f['server']===$server['id'] && !$f['blocked']) { $assigned[]=$f['ip']; }
            }
            $result=$api->persistFloating($node,$server,$assigned,[$ip]);
            ensureFleet(!in_array($ip,$result['present'],true),'پاکسازی آدرس از سرور تأیید نشد.');
        }
        if ($row['delete'] && !$deleting && !$olderDelete) {
            ensureFleet(!empty($row['manual']) || (FleetCatalog::reviewLinks($db)[$row['host']]??[])===$row['link'],
                'سیاست حذف تغییر کرده است. IP برای بررسی دستی نگه داشته شد.');
            $fresh=$api->hc('floating_ips/'.$row['fid'])['floating_ip']??[];
            ensureFleet(($fresh['id']??0)===$row['fid'] && ($fresh['ip']??null)===$ip && ($fresh['name']??null)===$row['name']
                && array_key_exists('server',$fresh) && $fresh['server']===null && ($fresh['blocked']??true)===false
                && ($fresh['protection']['delete']??true)===false,'آزادسازی یا مجوز حذف IP در هتزنر تأیید نشد.');
            $reviews=$db->get('reviews');
            $reviews[$row['fid']]=array_replace($row,['operation'=>'delete','at'=>$now,'next'=>$now+10]);
            $db->set('reviews',$reviews);
            $api->retireFloat($row['fid'],true);
            return false;
        }
        $used=$db->get('used'); unset($used[$ip]);
        $db->set('inventory',$inv);
        $db->set('retired:'.$ip,[]);
        $db->set('used',$used);
        if ($row['delete']) {
            $key=$row['evidence']??'legacy:'.$row['fid'].':'.$row['at'];
            $db->recordFilteredFloat($key,$ip,$row['fid'],$node['name'],'live',$row['at']);
            $db->recordFloatDeletion($key,$now);
        }
        $history=$db->get('float-review-history');
        array_unshift($history,['ip'=>$ip,'node'=>$node['name'],'action'=>$row['delete']?'deleted':'released','at'=>$now]);
        $db->set('float-review-history',array_slice($history,0,12));
        $db->event($node['name'],'float-reviewed',$ip.($row['delete']?' • حذف در هتزنر تأیید شد.':' • آزاد شد و به مخزن برگشت.'));
        return true;
    }

    private function scheduleRecordedRetirements(array $inventory,array &$reviews,int $now): bool
    {
        $db=$this->db;
        $cfg=$this->api->cfg;
        $queued=$db->get('float-verification-queue');
        $active=array_column(FleetFloatScan::activeVerifications($db),null,'fid');
        $owners=[];
        foreach ($cfg['nodes'] as $id=>$node) { $owners[$node['serverId']]=[$id,$node]; }
        foreach ($inventory['floats'] as $float) {
            $sid=$float['server'];
            [$id,$node]=$owners[$sid]??[null,null];
            $fid=$float['id'];
            $ip=$float['ip'];
            $row=$reviews[$fid]??[];
            if (!$node || $node['mode']!=='live' || $node['user']!=='root' || $float['blocked']
                || isset($active[$fid]) || isset($queued[$fid]['retiredAt']) || FleetFloatScan::isTemporary($float['name'])
                || in_array($row['stage']??null,['pending','hold'],true)
                || (($row['stage']??null)==='checking' && ($row['at']??0)>$now-600)) { continue; }
            $dns=$db->get('dns:'.$id);
            $knownActive=($dns['domain']??null)===$node['dns'] && ($dns['ip']??null)===$ip && ($dns['at']??0)>=$now-90;
            if (!$knownActive && !isset($queued[$fid]) && in_array(FleetFloatScan::retiredPolicy($db,$id,'off'),['release','delete'],true)
                && $cfg['prefix']!=='' && str_starts_with($float['name'],$cfg['prefix'])) {
                $payload=$db->sql('SELECT payload FROM float_check_history WHERE fid=? AND at BETWEEN ? AND ?
                    ORDER BY at DESC,rowid DESC LIMIT 1',[$fid,$now-3600,$now])->fetchColumn();
                $proof=is_string($payload)?json_decode($payload,true,16,JSON_THROW_ON_ERROR):[];
                if (($proof['ip']??null)===$ip && ($proof['inPlace']??null)===$sid && ($proof['answer']??null)==='green') {
                    try {
                        $current=$this->api->record($node)['content'];
                        if ($this->releaseAttachedGreen($id,$node,$float,$current,$now)) { return true; }
                    } catch (Throwable $failure) {
                        Diagnostics::write($db->base,'fleet.review_error',['ip'=>$ip]+Diagnostics::error($failure));
                    }
                }
            }
            $old=$db->get('retired:'.$ip);
            $at=($old['id']??null)===$id && ($old['sid']??null)===$sid && ($old['dns']??null)===$node['dns']
                && ($old['fid']??null)===$fid?(int)($old['detectedAt']??$old['at']??0):0;
            if (!$at && empty($old['active']) && $cfg['prefix']!=='' && str_starts_with($float['name'],$cfg['prefix'])) {
                $at=(int)$db->sql("SELECT MAX(at) FROM events WHERE node=? AND kind='rotate' AND instr(msg,?)=1",
                    [$node['name'],$node['dns']."\n".$ip.' → '])->fetchColumn();
            }
            if ($at<=0 || $at>$now || !in_array(FleetFloatScan::retiredPolicy($db,$id),['release','delete'],true)
                || $db->get('job:'.$id) || $db->get('reboot:'.$id)) { continue; }
            try {
                $replacement=$this->api->record($node)['content'];
                if ($replacement===$ip || !App::publicIPv4($replacement)) { continue; }
                $db->db->beginTransaction();
                try {
                    (new FleetFloatScan($db,$this->api))->queueRetired($id,$node,[
                        'previousFid'=>$fid,'old'=>$ip,'oldName'=>$float['name'],'new'=>$replacement,'retiredAt'=>$at,
                    ],$now);
                    $scheduled=isset($db->get('float-verification-queue')[$fid]['retiredAt']);
                    if ($scheduled) {
                        unset($reviews[$fid]);
                        $db->set('reviews',$reviews);
                        if (($db->get('review-slot')['fid']??null)===$fid) { $db->set('review-slot',[]); }
                    }
                    $db->db->commit();
                } catch (Throwable $failure) {
                    $db->db->rollBack();
                    throw $failure;
                }
                if (!$scheduled) { continue; }
                return true;
            } catch (Throwable $failure) {
                Diagnostics::write($db->base,'fleet.review_error',['ip'=>$ip]+Diagnostics::error($failure));
                return true;
            }
        }
        return false;
    }

    public function maintain(int $now): void
    {
        $db=$this->db; $cfg=$this->api->cfg;
        $reviews=$db->get('reviews'); $links=FleetCatalog::reviewLinks($db);
        foreach ($reviews as $fid=>$row) {
            if ($row['stage']!=='pending' || $row['next']>$now) { continue; }
            try { $done=$this->reconcile($row,$now); }
            catch (Throwable $e) { $done=false; }
            $latest=$db->get('reviews');
            if ($latest!==$reviews) { return; }
            if ($done) { unset($reviews[$fid]); }
            else {
                if ($now-$row['at']>=600) {
                    $reviews[$fid]['stage']='hold';
                    $db->event('Hetzner','float-hold','نتیجهٔ آزادسازی یا پاکسازی '.$row['ip'].' تأیید نشد. بررسی دستی لازم است.');
                }
                $reviews[$fid]['next']=$now+30;
            }
            $db->set('reviews',$reviews);
            return;
        }
        $inv=$db->get('inventory');
        if (empty($inv['floats']) || ($inv['at']??0)<$now-600) { return; }
        if ($this->scheduleRecordedRetirements($inv,$reviews,$now) || (!$links && !$reviews)) { return; }
        $original=$reviews;
        foreach ($reviews as $fid=>$row) {
            if (!in_array($row['stage'],['pending','hold'],true) && ($links[$row['host']]??null)!==$row['link']) {
                unset($reviews[$fid]);
            }
        }
        $slot=$db->get('review-slot');
        $used=$db->get('used');
        foreach ($links as $host=>$link) {
            if ($this->automation?->paused()) { break; }
            $id=$link['node']; $node=$cfg['nodes'][$id]??null;
            if (!$node || $link['policy']==='off') { continue; }
            $state=$db->get('state:'.$id);
            $entry=$this->matched($link,$node,$state,$now);
            if (!$entry) { continue; }
            foreach ($inv['floats'] as $f) {
                if ($this->automation?->paused()) { break 2; }
                $fid=$f['id']; $ip=$f['ip'];
                if ($f['server']!==$node['serverId'] || $f['blocked'] || $cfg['prefix']==='' || !str_starts_with($f['name'],$cfg['prefix'])) { continue; }
                $old=$db->get('retired:'.$ip);
                if (!empty($old['cross']) || ($used[$ip]??null)===FleetFloatScan::VERIFY_RESERVATION) { continue; }
                $row=$reviews[$fid]??[];
                if (in_array($row['stage']??'',['pending','hold'],true)) { continue; }
                if ($ip===$state['ip']) {
                    if ($row || !empty($db->get('retired:'.$ip)['id'])) {
                        $db->set('retired:'.$ip,['active'=>true,'id'=>'']);
                        unset($reviews[$fid]);
                    }
                    continue;
                }
                if (!$old && ($used[$ip]??'')===$id) {
                    // Backfill only confirmed past rotations, never arbitrary secondary addresses.
                    $at=$db->sql("SELECT MAX(at) FROM events WHERE node=? AND kind='rotate' AND instr(msg,?)>0",
                        [$node['name'],$node['dns']."\n".$ip.' → '])->fetchColumn();
                    if ($at) { $old=['id'=>$id,'sid'=>$node['serverId'],'dns'=>$node['dns'],'at'=>(int)$at]; }
                }
                if (!$old || ($old['fid']??$fid)!==$fid || $old['id']!==$id || $old['sid']!==$node['serverId'] || $old['dns']!==$node['dns']) { continue; }
                $digest=hash('sha256',$entry['source']);
                $identity=compact('host','link','fid','ip','id','digest')+['panel'=>$entry['panel'],'name'=>$f['name'],'retired'=>$old['at'],'active'=>$state['ip']];
                $fast=!empty($node['edge']) && $state['ip']===($state['last_rotated_ip']??null)
                    && FleetEngine::freshRotationGreen($node,$state,max($now-300,$state['lastChange']??0,$state['repairAt']??0))!==null
                    && $now>=max(($state['lastChange']??0)+180,$state['grace']??0);
                if (array_intersect_key($row,$identity)!==$identity) {
                    $row=$identity+['stage'=>'wait','next'=>$old['at']+($fast?180:3600),'at'=>$now];
                }
                if ($fast && $row['stage']==='wait') { $row['next']=min($row['next'],max($now,$old['at']+180)); }
                if (!FleetFloatScan::automaticTestHost($node) && $row['next']<=$now) {
                    if ($link['policy']==='audit') {
                        // A read-only policy cannot move the address to a different server.
                        $row['stage']='direct-only';
                        $reviews[$fid]=$row;
                    } else {
                        try {
                            $this->unused($row,$node,$state);
                            $db->db->beginTransaction();
                            try {
                                (new FleetFloatScan($db,$this->api))->queueRetired($id,$node,[
                                    'previousFid'=>$fid,'old'=>$ip,'oldName'=>$f['name'],'new'=>$state['ip'],
                                    'autoRetire'=>$link['policy']==='delete','reviewLink'=>$link,
                                ],$now);
                                $db->db->commit();
                            } catch (Throwable $failure) {
                                $db->db->rollBack();
                                throw $failure;
                            }
                            unset($reviews[$fid]);
                        } catch (Throwable $failure) {
                            $row['next']=$now+30;
                            $reviews[$fid]=$row;
                            Diagnostics::write($db->base,'fleet.review_error',['ip'=>$ip]+Diagnostics::error($failure));
                        }
                    }
                    if (($slot['fid']??null)===$fid) {
                        $db->set('review-slot',[]);
                        $slot=[];
                    }
                    continue;
                }
                if ($fast && $row['stage']==='blocked' && $row['next']<=$now && $link['policy']==='delete' && !empty($row['evidence'])) {
                    try { $this->beginUnassign($row,$node,$state,$now); }
                    catch (Throwable $error) {
                        if ($row['stage']==='blocked') { $row['next']=$now+30; }
                        Diagnostics::write($db->base,'fleet.review_error',['ip'=>$ip,'detail'=>FleetEngine::error($error)]);
                    }
                    $reviews[$fid]=$row;
                    continue;
                }
                if ($row['next']>$now || in_array($row['stage'],['green','blocked'],true)) { $reviews[$fid]=$row; continue; }
                try {
                    if ($row['stage']==='checking') {
                        $result=$db->get('result:'.$fid);
                        if (($result['ticket']??null)!==$row['ticket'] && $now-$row['at']<600) { continue; }
                        $db->set('result:'.$fid,[]);
                        if (($slot['ticket']??null)===$row['ticket']) { $db->set('review-slot',[]); $slot=[]; }
                        $answer=($result['ticket']??null)===$row['ticket'] && abs($now-$result['at'])<120?$result['answer']:'retry';
                        if (!in_array($answer,['green','red'],true)) { $answer='retry'; }
                        $gap=$fast?20:180;
                        $confirmed=$answer==='red' && isset($row['firstRed']) && $now-$row['firstRed']>=$gap && $now-$row['firstRed']<1800;
                        if ($answer==='retry' || ($answer==='red' && !$confirmed)) {
                            if ($answer==='red') { $row['firstRed']=$now; } else { unset($row['firstRed']); }
                            $row['stage']=$answer; $row['next']=$now+($answer==='red'?$gap:900);
                        } elseif ($answer==='green' || $confirmed) {
                            $delete=$confirmed;
                            $row['stage']=$delete?'blocked':'green'; $row['next']=0;
                            if ($delete) {
                                $row['evidence']='live:'.$row['ticket'];
                                $db->recordFilteredFloat($row['evidence'],$ip,$fid,$node['name'],'live',$now);
                            }
                            $db->event($node['name'],'float-test',$ip.($delete?' • دو بار الگوی فیلتری ثبت شد.':' • هر پنج شبکه سبز بودند.'));
                            if ($link['policy']==='delete' || (!$delete && $link['policy']==='release')) {
                                $row['delete']=$delete;
                                $this->beginUnassign($row,$node,$state,$now);
                            }
                        }
                    } elseif (($slot['until']??0)<$now) {
                        [$server]=$this->unused($row,$node,$state);
                        $this->api->restoreFloating($node,$server,[$ip]);
                        $ticket=bin2hex(random_bytes(12));
                        $row['stage']='checking'; $row['ticket']=$ticket; $row['at']=$now; $row['next']=0;
                        $slot=compact('ticket','fid')+['until'=>$now+540,'revision'=>$cfg['revision']];
                        $db->set('result:'.$fid,[]);
                        $db->set('review-slot',$slot);
                    }
                } catch (Throwable $e) {
                    if ($row['stage']!=='pending') { $row['stage']='retry'; $row['next']=$now+900; unset($row['firstRed']); }
                    Diagnostics::write($db->base,'fleet.review_error',['ip'=>$ip,'stage'=>$row['stage'],'detail'=>FleetEngine::error($e)]);
                }
                $reviews[$fid]=$row;
            }
        }
        if ($original!==$reviews) { $db->set('reviews',$reviews); }
    }
}
