<?php
declare(strict_types=1);

final class FloatScanProvider extends FleetApi
{
    public array $steps=[];
    public array $floating=[];
    public array $additionalServers=[];
    public array $floatingReadOverrides=[];
    public array $records=[];
    public array $assignments=[];
    public array $dnsChanges=[];
    public bool $loseCreateResponse=false;
    public bool $lostBeforeCreate=false;
    public bool $deferDelete=false;
    public bool $failDeleteOnce=false;
    public bool $failSsh=false;
    public int $existingCount=10;
    public string $allocationLocation='fsn1';
    private int $nextId=55;

    public function inventory(): array
    {
        $floats=array_values(array_map(static fn($f)=>array_intersect_key($f,array_flip(['id','name','ip','server','blocked']))+
            ['zone'=>'eu'],$this->floating));
        return ['at'=>time(),'servers'=>[['id'=>7,'name'=>'test','ip'=>'1.1.1.1','zone'=>'eu','status'=>'running'],...$this->additionalServers],'floats'=>$floats];
    }

    public function record(array $node): array { return $this->records[$node['dns']]??['content'=>'1.1.1.1']; }
    public function patch(array $node,string $id,string $ip): void {
        check($this->records[$node['dns']]['id']===$id,'wrong DNS record');
        $this->records[$node['dns']]['content']=$ip;
        $this->dnsChanges[]=[$node['dns'],$ip];
    }
    public function checkUnused(string $ip): void {
        check(in_array($ip,array_column($this->floating,'ip'),true),'active IP can never enter the scan');
        ensureFleet(!in_array($ip,array_column($this->records,'content'),true),'still in DNS');
    }
    public function ssh(array $node,array $server,?string $ip=null): bool {
        ensureFleet(!$this->failSsh,'fixture SSH unavailable');
        return true;
    }
    public function floatingLocations(): array {
        return [['name'=>'fsn1','network_zone'=>'eu'],['name'=>'ash','network_zone'=>'us']];
    }
    public function floatingCount(): int { return $this->existingCount+count($this->floating); }
    public function hc(string $path,?array $body=null): array {
        if ($path==='floating_ips' && $body!==null) {
            $this->steps[]='create';
            check($body['home_location']===$this->allocationLocation && FleetFloatScan::isTemporary($body['name']),'wrong paid allocation');
            if ($this->lostBeforeCreate) { throw new FleetError('timeout'); }
            $id=$this->nextId++;
            $this->floating[$id]=['name'=>$body['name'],'id'=>$id,'ip'=>'1.1.1.'.($id-53),'type'=>'ipv4','server'=>null,
                'home_location'=>['name'=>$this->allocationLocation],'blocked'=>false,'protection'=>['delete'=>false]];
            if ($this->loseCreateResponse) { throw new FleetError('response lost'); }
            return ['floating_ip'=>$this->floating[$id]];
        }
        if (str_starts_with($path,'floating_ips?name=')) {
            $name=rawurldecode(explode('=',$path,2)[1]);
            return ['floating_ips'=>array_values(array_filter($this->floating,fn($f)=>$f['name']===$name))];
        }
        if (preg_match('~^floating_ips/(\d+)$~',$path,$m)) {
            return ['floating_ip'=>$this->floatingReadOverrides[(int)$m[1]]??$this->floating[(int)$m[1]]??[]];
        }
        if (preg_match('~^floating_ips/(\d+)/actions/assign$~',$path,$m)) {
            $this->steps[]='assign';
            $this->floating[(int)$m[1]]['server']=$body['server'];
            $this->assignments[]=[(int)$m[1],$body['server']];
            return ['action'=>['id'=>100+(int)$m[1],'status'=>'success']];
        }
        throw new RuntimeException('unexpected provider operation '.$path);
    }
    public function restoreFloating(array $node,array $server,array $ips): bool {
        $item=array_column($this->floating,null,'ip')[$ips[0]]??[];
        check(($item['server']??null)===$server['id'],'attach before assignment');
        $this->steps[]='attach';
        return true;
    }
    public function retireFloat(int $id,bool $delete): void {
        check(isset($this->floating[$id]),'unknown allocation');
        if ($delete) {
            check($this->floating[$id]['server']===null,'deleted an assigned address');
            if ($this->failDeleteOnce) {
                $this->failDeleteOnce=false;
                $this->steps[]='delete-failed';
                throw new FleetError('خطای API • HTTP 429');
            }
            $this->steps[]='delete';
            if (!$this->deferDelete) { unset($this->floating[$id]); }
            return;
        }
        $this->steps[]='unassign';
        $this->floating[$id]['server']=null;
    }
    public function persistFloating(array $node,array $server,array $assigned,array $remove): array {
        $item=array_column($this->floating,null,'ip')[$remove[0]]??null;
        check($item && $item['server']===null,'cleanup before unassignment');
        $this->steps[]='cleanup';
        return ['present'=>[],'removed'=>$remove];
    }
    public function removeScanFloating(array $node,array $server,string $ip): void {
        $item=array_column($this->floating,null,'ip')[$ip]??null;
        check($item && $item['server']===null && $node['serverId']===$server['id'],'manual cleanup crossed its target');
        $this->steps[]='temporary-cleanup';
    }
    public function renameFloating(int $id,string $name): void {
        check(isset($this->floating[$id]) && $this->floating[$id]['server']===null && str_starts_with($name,'Monitor-'),'early pool publication');
        $this->steps[]='rename';
        $this->floating[$id]['name']=$name;
    }
}

foreach (['green','red','unknown','lost-create','create-unconfirmed','wrong-location','target-with-red','capacity',
    'no-live-capacity','first-hour','parallel-cdn','live-fallback','two-monitors','parallel-stop','known-deleted','known-not-deleted',
    'retest-filter-history','archive-held-batch','paused-manual-scan','manual-scan-dns-protection','unregistered-us-during-global-pause',
    'mixed-approve','mixed-approve-idle','mixed-retest','mixed-retest-idle','partial-primary','foreign-result',
    'stop-continue','manual-finish','manual-finish-active','close-live','free-delete','free-approve',
    'verify-ready','verify-outside','verify-previous','verify-no-alternate','verify-quarantine','verify-retired-delete',
    'verify-retired-delete-retry','verify-retired-unstable','verify-retired-second-green',
    'verify-pool-double','verify-pool-busy','verify-stale-reservation','verify-scan-leftover','verify-queue-same-batch','selectable-checks',
    'assigned-readonly','assigned-green-release','assigned-green-backfill','alternate-checks','manual-selection',
    'automatic-direct','alternate-direct','explicit-edge','only-edge-available','history-direct','new-scan-direct',
    'retired-edge-direct','retired-edge-audit','batch-retest-direct'] as $case) {
    $tests['floating scan '.$case]=function() use ($case): void {
        [$app,$live,$base,$dir]=liveContext();
        if (in_array($case,['parallel-cdn','live-fallback','two-monitors','parallel-stop','verify-pool-double','verify-pool-busy'],true)) {
            $app->config['backup_monitor_url']='https://backup.example.org/api/u/test/status';
        }
        $app->config['data_dir']=$dir;
        $app->config['fleet_key']=$dir.'/fleet.key';
        file_put_contents($app->config['fleet_key'],random_bytes(32));
        $db=new FleetStore($app->config);
        $cfg=$db->settings();
        $cfg['nodes']['x']=['name'=>'test','serverId'=>7,'user'=>'root','hostKey'=>'pin','mode'=>'live',
            'dns'=>'relay.example.org','hosts'=>['p1:relay.example.org'],'port'=>22,'iface'=>'eth0'];
        $db->saveSettings($cfg);
        $provider=new FloatScanProvider($db->settings(),$app->config);
        $provider->loseCreateResponse=$case==='lost-create';
        $provider->lostBeforeCreate=$case==='create-unconfirmed';
        if ($case==='capacity') { $provider->existingCount=95; }
        $scanner=new FleetFloatScan($db,$provider);
        $entries=FleetCatalog::parse('vless://fixture@relay.example.org:2053?type=ws&host=origin.example.org#Region','p1');
        $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>time()]));
        $now=time();
        $manual=in_array($case,['paused-manual-scan','manual-scan-dns-protection'],true);
        $monitorIp=$manual?'1.1.1.9':'1.1.1.1';
        $fresh=function(int $t) use ($db,$monitorIp): void {
            $db->set('state:x',['at'=>$t,'ip'=>$monitorIp,'signal'=>'healthy']);
            $db->set('feed:p1',['data'=>['now'=>$t,'sources'=>[['id'=>1,'enabled'=>true]],
                'configs'=>[['address'=>'relay.example.org','port'=>2053,'name'=>'Region','source_id'=>1,'enabled'=>true,'entry_ip'=>$monitorIp]]]]);
        };
        $advance=function(int $t) use ($fresh,$scanner,$app,$live): void {
            $fresh($t);
            $view=$scanner->view();
            if (in_array($view['run']['stage']??null,['ready','scanning'],true) || $view['current']) {
                step($app,$live,$t);
            }
            $scanner->advance($t);
        };
        try {
            $fresh($now);
            if ($case==='unregistered-us-during-global-pause') {
                $provider->additionalServers=[
                    ['id'=>18,'name'=>'virginia','ip'=>'8.8.4.4','zone'=>'us','location'=>'ash','status'=>'running'],
                    ['id'=>19,'name'=>'offline-us','ip'=>'8.8.8.8','zone'=>'us','location'=>'ash','status'=>'off'],
                ];
                $provider->allocationLocation='ash';
                $unmatched=FleetCatalog::parse('vless://private-fixture@manual.example.org:8443?type=ws&host=manual.example.org#USA','p2');
                $db->set('subscription:p2',$db->seal(['entries'=>$unmatched,'at'=>$now]));
                $panel=new FleetPanel($db,$provider);
                $panel->run('automation-set',['paused'=>true]);
                $options=$panel->run('float-scan-options',[]);
                check(array_column($options['servers'],'id')===[7,18,19] && !$options['servers'][1]['savedSsh']
                    && in_array(array_key_first($unmatched),array_column($options['entries'],'id'),true),'manual options excluded cloud hosts or unmatched subscription entries');
                $choice=['id'=>'hc:18','entry'=>array_key_first($unmatched),'loc'=>'ash','revision'=>$provider->cfg['revision'],
                    'ssh'=>['auth'=>'password','password'=>'fixture-password','hostKey'=>'ssh-ed25519 '.str_repeat('A',68).' test','port'=>22,'iface'=>'eth0']];
                foreach ([array_replace($choice,['loc'=>'fsn1']),array_replace($choice,['id'=>'hc:19'])] as $invalid) {
                    try { $panel->run('float-scan-probe',$invalid); throw new RuntimeException('invalid cloud target accepted'); }
                    catch (FleetError) {}
                }
                $probe=$panel->run('float-scan-probe',$choice)['probe'];
                $start=$choice+['count'=>1,'budget'=>1,'confirm'=>true,'selection'=>'manual','probe'=>$probe];
                $panel->run('float-scan-start',$start);
                $run=FleetFloatScan::pausedBatch($db);
                check($run['identity'][0]===18 && !str_contains(json_encode($run),'fixture-password')
                    && !str_contains(json_encode($db->get('float-scan-ssh:'.$run['batch'])),'fixture-password'),'only this manual batch should be authorized and its SSH secret encrypted');
                $app->state['pool']['8.8.8.8']=['status'=>'queued'];
                $app->state['manual']['paused']=false;
                for ($delay=4;$delay<=180;$delay+=8) {
                    if (isset($live->jobs['job-1'])) {
                        foreach ($live->jobs['job-1']['results'] as &$result) { $result['config']['port']=8443; }
                        unset($result);
                    }
                    $live->liveNow=$now+$delay;
                    $app->liveStep($now+$delay,true);
                    $scanner->advanceWhilePaused($now+$delay);
                }
                check($provider->steps===['create','assign','attach','unassign','temporary-cleanup','rename']
                    && $provider->assignments===[[55,18]] && !$provider->dnsChanges && count($live->liveRequests)===1
                    && str_contains($live->jobs['job-1']['_source'],'@1.1.1.2:8443?type=ws&host=manual.example.org')
                    && ($app->state['pool']['8.8.8.8']['status']??null)==='queued',
                    'the US scan did not complete in pause or touched an unrelated automatic queue');
                $panel->run('automation-set',['paused'=>false]);
                $panel->run('automation-set',['paused'=>true]);
                check(!$db->get('float-scan-pause-allow',null),'a new pause reused the old override');
                return;
            }
            if ($manual) {
                $cfg=$db->settings();
                $cfg['nodes']['x']['mode']='paused';
                $db->saveSettings($cfg);
                $cfg=$provider->cfg=$db->settings();
                $panel=new FleetPanel($db,$provider);
                $choice=['id'=>'x','entry'=>array_key_first($entries),'loc'=>'fsn1','revision'=>$cfg['revision']];
                $start=$choice+['count'=>1,'budget'=>1,'confirm'=>true];
                foreach ([$start,$start+['selection'=>'manual'],array_replace($start,['id'=>''])] as $unverified) {
                    try { $panel->run('float-scan-start',$unverified); throw new RuntimeException('paused node accepted without a check'); }
                    catch (FleetError) {}
                }
                $provider->records['relay.example.org']=['id'=>'test-record','content'=>$monitorIp];
                $provider->failSsh=true;
                try { $panel->run('float-scan-probe',$choice); throw new RuntimeException('unreachable SSH accepted'); }
                catch (FleetError) {}
                $provider->failSsh=false;
                $probe=$panel->run('float-scan-probe',$choice)['probe'];
                check(!$provider->steps && !$db->get('float-scan') && strlen($probe)===32,'checking connectivity must not create an IP or start a scan');
                $start+=['selection'=>'manual','probe'=>$probe];
                try { $panel->run('float-scan-start',array_replace($start,['loc'=>'ash'])); throw new RuntimeException('changed selection accepted'); }
                catch (FleetError) {}
                $provider->records['relay.example.org']['content']='1.1.1.10';
                $panel->run('float-scan-start',$start);
                check(!$db->get('float-scan-probe:x') && $db->settings()['nodes']['x']['mode']==='paused',
                    'manual selection should consume its check and preserve the paused mode');
                foreach ([4,20,36,52,64] as $delay) { $advance($now+$delay); }
                if ($case==='manual-scan-dns-protection') {
                    $provider->records['relay.example.org']['content']='1.1.1.2';
                    foreach ([76,84,92,100,108] as $delay) { $advance($now+$delay); }
                    check(count($live->liveRequests)===1 && $provider->floating[55]['server']===7
                        && !array_intersect(['unassign','delete','rename'],$provider->steps),
                        'a manual candidate that starts serving DNS must not be detached or deleted');
                    return;
                }
                foreach ([76,84,92,100,108] as $delay) { $advance($now+$delay); }
                check(count($live->liveRequests)===1 && str_contains($live->jobs['job-1']['_source'],'@1.1.1.2:2053')
                    && in_array('attach',$provider->steps,true) && in_array('rename',$provider->steps,true) && !$provider->dnsChanges
                    && $db->settings()['nodes']['x']['mode']==='paused',
                    'the manual scan should publish its healthy candidate even when the domain points to another address');
                return;
            }
            if ($case==='archive-held-batch') {
                $held=['batch'=>'held-round','stage'=>'hold','resume'=>'batch-delete','endReason'=>'finalized',
                    'finishRequested'=>true,'identity'=>[7],'nodeName'=>'test','budget'=>2,'built'=>1,'lanes'=>[]];
                $name='mbscan-'.str_repeat('a',24);
                $provider->floating[60]=['id'=>60,'ip'=>'1.1.1.60','name'=>$name,'server'=>null,'blocked'=>false];
                $result=['fid'=>60,'ip'=>'1.1.1.60','name'=>$name,'batch'=>'held-round','answer'=>'review','sid'=>7];
                $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[60,$now-30,json_encode($result,JSON_THROW_ON_ERROR)]);
                $db->recordFilteredFloat('prior','1.1.1.2',51,'test','scan',$now-7200);
                $db->recordFloatDeletion('prior',$now-7000);
                $db->set('float-scan-requests',[60=>['kind'=>'approve','next'=>$now],70=>['kind'=>'retest','next'=>$now]]);
                $db->set('used',['1.1.1.60'=>'other']);
                $db->set('float-scan-capacity',['batch'=>'held-round','slots'=>2]);
                $db->set('float-scan',array_replace($held,['stage'=>'scanning']));
                $panel=new FleetPanel($db,$provider);
                $archive=['batch'=>'held-round','confirm'=>true];
                try { $panel->run('float-scan-archive',$archive); throw new RuntimeException('active round archived'); }
                catch (FleetError) {}
                $db->set('float-scan',$held);
                check($scanner->view()['run']['canArchive'] && count($scanner->view()['results'])===1,
                    'held cleanup should expose the archive action');
                foreach ([['batch'=>'different-round','confirm'=>true],['batch'=>'held-round','confirm'=>false]] as $invalid) {
                    try { $panel->run('float-scan-archive',$invalid); throw new RuntimeException('invalid archive accepted'); }
                    catch (FleetError) {}
                }
                $panel->run('float-scan-archive',$archive);
                check(!$db->get('float-scan') && !$scanner->view()['results']
                    && $db->get('float-scan-archive:held-round')['run']===$held
                    && array_keys($db->get('float-scan-archive:held-round')['requests'])===[60]
                    && array_keys($db->get('float-scan-requests'))===[70] && !$db->get('float-scan-capacity'),
                    'archive must clear the visible round and isolate only its unstarted requests');
                check((int)$db->sql('SELECT COUNT(*) FROM float_scan_results')->fetchColumn()===1
                    && (int)$db->sql('SELECT COUNT(*) FROM float_filter_history')->fetchColumn()===1
                    && $db->get('used')===['1.1.1.60'=>'other'] && isset($provider->floating[60]) && !$provider->steps,
                    'archive must retain IP history, ownership reservations and cloud resources');
                try { $scanner->request(60,'retest',$now); throw new RuntimeException('old card reopened an archived round'); }
                catch (FleetError) {}
                $panel->run('float-scan-start',['id'=>'x','entry'=>array_key_first($entries),'loc'=>'fsn1',
                    'count'=>1,'budget'=>1,'retestFiltered'=>true,'confirm'=>true]);
                check(!empty($db->get('float-scan')['retestFiltered']) && !$scanner->view()['results'],
                    'archival should permit a fresh round with the requested policy');
                return;
            }
            if (in_array($case,['automatic-direct','alternate-direct','explicit-edge','only-edge-available','history-direct',
                'new-scan-direct','retired-edge-direct','retired-edge-audit','batch-retest-direct'],true)) {
                $cfg['nodes']['x']['edge']=true;
                $extra=['y'=>['name'=>'direct','serverId'=>8,'ip'=>'8.8.4.4'],
                    'z'=>['name'=>'another-direct','serverId'=>9,'ip'=>'4.2.2.2']];
                foreach ($extra as $id=>$server) {
                    $host=$server['name'].'.example.org';
                    $cfg['nodes'][$id]=array_replace($cfg['nodes']['x'],[
                        'name'=>$server['name'],'serverId'=>$server['serverId'],'edge'=>false,'dns'=>$host,'hosts'=>['p1:'.$host],
                    ]);
                    $provider->additionalServers[]=['id'=>$server['serverId'],'name'=>$server['name'],'ip'=>$server['ip'],
                        'zone'=>'eu','status'=>'running'];
                    $provider->records[$host]=['content'=>$server['ip']];
                    $entries+=FleetCatalog::parse('vless://fixture@'.$host.':2053?type=ws#'.$server['name'],'p1');
                }
                $db->saveSettings($cfg);
                $provider->cfg=$db->settings();
                $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>$now]));
                $feed=$db->get('feed:p1');
                if ($case!=='only-edge-available') {
                    foreach ($extra as $id=>$server) {
                        $db->set('state:'.$id,['at'=>$now,'ip'=>$server['ip'],'signal'=>'healthy']);
                        $feed['data']['configs'][]=['address'=>$server['name'].'.example.org','port'=>2053,'id'=>$id,
                            'name'=>$server['name'],'source_id'=>1,'enabled'=>true,'entry_ip'=>$server['ip']];
                    }
                }
                $db->set('feed:p1',$feed);
                if ($case==='new-scan-direct') {
                    $scanner->start('','','fsn1',1,0,$now);
                    check($scanner->view()['run']['nodeName']==='direct','automatic provisioning selected HAProxy');
                    return;
                }
                $name=in_array($case,['history-direct','batch-retest-direct'],true)?'mbscan-'.str_repeat('a',24):'Monitor-Ready';
                $provider->floating[55]=['id'=>55,'ip'=>'1.1.1.2','name'=>$name,'server'=>null,'blocked'=>false,
                    'home_location'=>['name'=>'fsn1'],'type'=>'ipv4','protection'=>['delete'=>false]];
                if (str_starts_with($case,'retired-edge-')) {
                    $provider->floating[55]['server']=7;
                    $provider->records['relay.example.org']=['content'=>'1.1.1.1'];
                    $db->set('used',['1.1.1.2'=>'x']);
                    $db->set('inventory',$provider->inventory());
                    $db->set('retired:1.1.1.2',['id'=>'x','sid'=>7,'dns'=>'relay.example.org','fid'=>55,'at'=>$now-4000]);
                    $link=['node'=>'x','entry'=>array_key_first($entries),'policy'=>$case==='retired-edge-audit'?'audit':'release',
                        'sid'=>7,'dns'=>'relay.example.org','hostPin'=>hash('sha256','pin')];
                    $db->set('float-profiles',['x'=>$link]);
                    if ($case==='retired-edge-direct') {
                        $db->set('state:x',['at'=>$now,'ip'=>'1.1.1.1','signal'=>'outage']);
                        $retired=$db->get('retired:1.1.1.2');
                        $db->set('retired:1.1.1.2',$retired+['cross'=>true]);
                    }
                    (new FleetReview($db,$provider))->maintain($now);
                    if ($case==='retired-edge-audit') {
                        check(!$provider->steps && !$db->get('float-verification-queue') && !$db->get('review-slot')
                            && ($db->get('reviews')[55]['stage']??'')==='direct-only','audit moved or tested an address on HAProxy');
                    } else {
                        $request=$db->get('float-verification-queue')[55];
                        check($request['excludeSid']===7 && $request['retiredAt']===$now-4000,
                            'a previously recorded retirement was not scheduled while its replacement was red');
                        foreach ([0,5,10,15] as $delay) { $scanner->advance($now+$delay); }
                        check($provider->assignments===[[55,8]] && !$db->get('review-slot')
                            && !$provider->dnsChanges,'retired HAProxy address was not tested on a direct server');
                    }
                    return;
                }
                if (in_array($case,['history-direct','batch-retest-direct'],true)) {
                    $result=['fid'=>55,'ip'=>'1.1.1.2','name'=>$name,'loc'=>'fsn1','node'=>'x','sid'=>7,
                        'entry'=>array_key_first($entries),'answer'=>'retry','testedAt'=>$now-60];
                    if ($case==='batch-retest-direct') {
                        $scanner->start('x',array_key_first($entries),'fsn1',1,0,$now,1);
                        $batch=array_replace($db->get('float-scan'),['remaining'=>0,'done'=>1,'built'=>1,'unknown'=>1]);
                        $db->set('float-scan',$batch);
                        $result['batch']=$batch['batch'];
                    }
                    $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[55,$now-60,json_encode($result,JSON_THROW_ON_ERROR)]);
                    $scanner->request(55,'retest',$now);
                    $scanner->advance($now);
                    if ($case==='batch-retest-direct') {
                        $scanner->advance($now+5);
                        step($app,$live,$now+6);
                        step($app,$live,$now+25);
                        foreach ([26,32,38,44,50] as $delay) { $scanner->advance($now+$delay); }
                        $view=$scanner->view();
                        check($provider->assignments===[[55,8]] && $view['run']['published']===1
                            && $view['results'][0]['sid']===8 && !$live->patches,
                            'retesting on a direct server lost batch ownership or publication');
                    } else {
                        check($scanner->view()['run']['nodeName']==='direct' && !$provider->steps,'history reused the previous HAProxy');
                    }
                    return;
                }
                if ($case==='alternate-direct') {
                    $prior=['sid'=>8,'ip'=>'1.1.1.2','testedAt'=>$now-60];
                    $db->sql('INSERT INTO float_check_history VALUES(?,?,?,?)',[55,'prior',$now-60,json_encode($prior,JSON_THROW_ON_ERROR)]);
                }
                $db->set('inventory',$provider->inventory());
                $options=(new FleetPanel($db,$provider))->run('float-test-options',['fid'=>55]);
                check(array_column($options['nodes'],'automatic','id')===['x'=>false,'y'=>true,'z'=>true],
                    'popup must distinguish manual-only HAProxy from direct targets');
                $target=match($case) {'explicit-edge'=>'x','alternate-direct'=>'alternate',default=>''};
                $scanner->submitPoolCheck(55,'1.1.1.2',$now,['upload'],$target);
                $scanner->advance($now);
                $scanner->advance($now+5);
                $destination=match($case) {'explicit-edge'=>7,'alternate-direct'=>9,'only-edge-available'=>null,default=>8};
                check($provider->assignments===($destination===null?[]:[[55,$destination]]),'unexpected floating test destination');
                if ($destination===null) {
                    check(!empty($scanner->view()['verification'][55]['error']),'request is not visibly waiting for a direct server');
                }
                return;
            }
            if ($case==='selectable-checks') {
                $scanner->start('x',array_key_first($entries),'fsn1',1,0,$now,1,['download','jitter']);
                foreach ([0,16,32,48] as $offset) { $advance($now+$offset); }
                step($app,$live,$now+55);
                check($live->liveRequests[0]['checks']===['download','jitter'] && $live->liveRequests[0]['rounds']===1,
                    'paid scan sent a check other than the selected profile');
                foreach ($live->jobs['job-1']['results'][0]['checks'] as &$probe) {
                    if ($probe['name']==='download') { $probe['status']='error'; }
                }
                unset($probe);
                step($app,$live,$now+67);
                $advance($now+69);
                $advance($now+75);
                $item=$scanner->view()['results'][0];
                check($item['answer']==='review' && count(array_keys($item['probes']['download'],'red',true))===1
                    && count(array_keys($item['probes']['jitter'],'green',true))===5 && !isset($item['probes']['upload']),
                    'download failure lost its independent result or included unchecked upload');
                return;
            }
            if (in_array($case,['assigned-readonly','assigned-green-release','assigned-green-backfill','alternate-checks','manual-selection'],true)) {
                $count=$case==='manual-selection'?3:1;
                for ($i=0;$i<$count;$i++) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                }
                foreach ($provider->floating as $fid=>&$f) { $f['name']='Monitor-'.$fid; }
                unset($f);
                if ($case==='manual-selection') {
                    $provider->floating[55]['server']=7;
                    $provider->records['relay.example.org']=['id'=>'record','content'=>'1.1.1.2','ttl'=>60];
                    $engine=new FleetEngine($db,$provider);
                    $preview=$engine->manualChoices('x',$cfg['nodes']['x']);
                    check(array_column($preview['choices'],'id')===[56,57],'preview omitted compatible replacements');
                    $provider->floating[57]['server']=9;
                    try {
                        $engine->manualRotate('x',$cfg['nodes']['x'],'1.1.1.2',57);
                        throw new RuntimeException('rotation silently substituted another IP');
                    } catch (FleetError) {}
                    check(!$provider->assignments && !$provider->dnsChanges,'preview replay mutated DNS after a candidate was taken');
                    $provider->floating[57]['server']=null;
                    $engine->manualRotate('x',$cfg['nodes']['x'],'1.1.1.2',57);
                    check($provider->assignments===[[57,7]] && $provider->dnsChanges===[['relay.example.org','1.1.1.4']],
                        'manual rotation ignored the selected replacement');
                    return;
                }
                $assigned=str_starts_with($case,'assigned-');
                $activeAssigned=$case==='assigned-readonly';
                if ($assigned) {
                    $provider->floating[55]['server']=7;
                    $provider->records['relay.example.org']=['id'=>'record','content'=>$activeAssigned?'1.1.1.2':'1.1.1.1','ttl'=>60];
                    $db->set('float-profiles',['x'=>['node'=>'x','entry'=>array_key_first($entries),'policy'=>'delete',
                        'sid'=>7,'dns'=>'relay.example.org','hostPin'=>hash('sha256','pin')]]);
                } else {
                    $cfg['nodes']['y']=array_replace($cfg['nodes']['x'],['name'=>'other','serverId'=>8,
                        'dns'=>'other.example.org','hosts'=>['p1:other.example.org']]);
                    $db->saveSettings($cfg);
                    $provider->cfg=$db->settings();
                    $provider->additionalServers[]=['id'=>8,'name'=>'other','ip'=>'8.8.4.4','zone'=>'eu','status'=>'running'];
                    $provider->records['other.example.org']=['id'=>'other','content'=>'8.8.4.4','ttl'=>60];
                    $entries+=FleetCatalog::parse('vless://fixture2@other.example.org:2053?type=ws&host=other-origin.example.org#Other','p1');
                    $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>$now]));
                    $before=['ip'=>'1.1.1.2','sid'=>7,'checks'=>['upload'],'nodeName'=>'test','testedAt'=>$now-60,
                        'probes'=>['upload'=>array_fill_keys(LiveResult::FLOAT_NETWORKS,'green')]];
                    $db->sql('INSERT INTO float_check_history VALUES(?,?,?,?)',[55,'prior',$now-60,json_encode($before,JSON_THROW_ON_ERROR)]);
                }
                $db->set('inventory',$provider->inventory());
                if ($case==='assigned-green-backfill') {
                    $prior=['ip'=>'1.1.1.2','sid'=>7,'inPlace'=>7,'answer'=>'green','testedAt'=>$now-60];
                    $db->sql('INSERT INTO float_check_history VALUES(?,?,?,?)',[55,'prior',$now-60,json_encode($prior,JSON_THROW_ON_ERROR)]);
                    $provider->steps=[];
                    $reviews=new FleetReview($db,$provider);
                    $reviews->maintain($now);
                    check($provider->steps===['unassign'],'a recent successful test did not start safe release of the extra IP');
                    $reviews->maintain($now+11);
                    check($provider->steps===['unassign','cleanup'] && $db->get('float-review-history')[0]['action']==='released'
                        && !$live->liveRequests && !$provider->dnsChanges,'existing proof was not used to return the spare to the pool');
                    return;
                }
                $panel=new FleetPanel($db,$provider);
                $options=$panel->run('float-test-options',['fid'=>55]);
                check($options['assigned']===$assigned && count($options['nodes'])===($assigned?1:2),'incorrect test targets in popup');
                $provider->steps=[];
                $panel->run('float-pool-test',['fid'=>55,'ip'=>'1.1.1.2','checks'=>$assigned?['upload','download']:['download'],
                    'assigned'=>$assigned,'target'=>$assigned?'':'alternate','confirm'=>true]);
                $refresh=function(int $at) use ($db,$fresh,$assigned,$activeAssigned): void {
                    $fresh($at);
                    $feed=$db->get('feed:p1');
                    if ($activeAssigned) {
                        $db->set('state:x',['at'=>$at,'ip'=>'1.1.1.2','signal'=>'pattern']);
                        $feed['data']['configs'][0]['entry_ip']='1.1.1.2';
                    } elseif (!$assigned) {
                        $db->set('state:y',['at'=>$at,'ip'=>'8.8.4.4','signal'=>'healthy']);
                        $feed['data']['configs'][]=['address'=>'other.example.org','port'=>2053,'source_id'=>1,'enabled'=>true,
                            'entry_ip'=>'8.8.4.4','name'=>'Other'];
                    }
                    $db->set('feed:p1',$feed);
                };
                foreach ([0,5,10,15] as $delta) { $refresh($now+$delta); $scanner->advance($now+$delta); }
                step($app,$live,$now+16);
                check(count($live->liveRequests)===1 && $live->liveRequests[0]['checks']===($assigned?['upload','download']:['download'])
                    && str_contains($live->jobs['job-1']['_source'],$assigned?'@1.1.1.2:2053':'other-origin.example.org'),
                    'test used the wrong profile or server');
                step($app,$live,$now+28);
                foreach ([29,35,41] as $delta) { $refresh($now+$delta); $scanner->advance($now+$delta); }
                $history=FleetFloatScan::testHistory($db,$provider->inventory())[55];
                $compact=FleetFloatScan::testHistory($db,$provider->inventory(),true)[55];
                check(($compact[0]['meanKBps']['download']??0)==100 && !isset($compact[0]['metrics'])
                    && ($assigned ? ($compact[0]['meanKBps']['upload']??0)==100 : !isset($compact[0]['meanKBps']['upload'])),
                    'list speeds must be scoped to the actual checks on each server');
                check($history[0]['answer']==='green' && $history[0]['sid']===($assigned?7:8)
                    && count(array_keys($history[0]['probes']['download'],'green',true))===5 && !$provider->dnsChanges,
                    'read-only or alternate result was not stored with its exact server');
                if ($activeAssigned) {
                    check(!$provider->steps && $provider->floating[55]['server']===7 && !$db->get('used'),
                        'in-place Live check modified the active IP');
                } elseif ($assigned) {
                    check($provider->steps===['unassign'] && !empty($db->get('used')['1.1.1.2']),
                        'green spare did not start release or was made selectable before cleanup');
                    (new FleetReview($db,$provider))->maintain($now+50);
                    check($provider->steps===['unassign','cleanup'] && !$db->get('used') && !$provider->dnsChanges
                        && array_column(FleetEngine::pool($db->get('inventory'),'Monitor-',[]),'id')===[55],
                        'green spare was not returned to the ready pool after cleanup');
                } else {
                    check($provider->assignments===[[55,8]] && $provider->floating[55]['server']===null
                        && $history[1]['sid']===7 && $history[1]['checks']===['upload'],
                        'alternate test reused the old server or dropped the older proof');
                }
                return;
            }
            if ($case==='verify-queue-same-batch') {
                foreach ([55,56,57] as $fid) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                    if ($fid===56) { $provider->floating[$fid]['name']='Monitor-Ready'; }
                }
                $db->set('inventory',$provider->inventory());
                $db->set('used',['1.1.1.2'=>FleetFloatScan::VERIFY_RESERVATION]);
                $db->set('float-scan',['stage'=>'scanning','batch'=>'ongoing','remaining'=>1,'goal'=>2,'green'=>0,
                    'lanes'=>[$provider->floating[57]['name']=>['stage'=>'hold','fid'=>57,'name'=>$provider->floating[57]['name']]]]);
                foreach ([55=>'retry',56=>'green'] as $fid=>$answer) {
                    $float=$provider->floating[$fid];
                    $history=['fid'=>$fid,'ip'=>$float['ip'],'name'=>$float['name'],'answer'=>$answer,
                        'batch'=>'ongoing','sid'=>7,'testedAt'=>$now-60];
                    $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[$fid,$now-60,json_encode($history,JSON_THROW_ON_ERROR)]);
                    $scanner->submitPoolCheck($fid,$float['ip'],$now);
                }
                $db->set('float-scan-requests',[56=>['kind'=>'retest','next'=>$now,'testedAt'=>$now-61]]);
                $scanner->submitPoolCheck(57,$provider->floating[57]['ip'],$now);
                foreach ([0,5,10,15] as $delta) { $fresh($now+$delta); $scanner->advance($now+$delta); }
                step($app,$live,$now+17);
                check($provider->assignments===[[55,7]] && $live->createRoutes===[false]
                    && !isset($db->get('float-scan-requests')[56]),'a completed address was blocked by the ongoing batch or obsolete request');
                check(!empty($scanner->view()['verification'][57]['error']),
                    'an unfinished scan lane became eligible for a second test');
                return;
            }
            if ($case==='verify-stale-reservation') {
                $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                $provider->floating[55]['name']='Monitor-55';
                $db->set('inventory',$provider->inventory());
                $db->set('used',['1.1.1.2'=>'x']);
                $db->set('reviews',[55=>['stage'=>'hold']]);
                $provider->floatingReadOverrides[55]=array_replace($provider->floating[55],['server'=>7]);
                $provider->records['another.example.org']=['content'=>'1.1.1.2'];
                $scanner->submitPoolCheck(55,'1.1.1.2',$now);

                check(($scanner->view()['verification'][55]['stage']??null)==='queued','manual request was not stored');
                $scanner->advance($now);
                check(str_contains($scanner->view()['verification'][55]['error'],'آزادسازی قبلی'),'pending cleanup lost its reservation');
                $db->set('reviews',[]);
                $scanner->advance($now+30);
                check(str_contains($scanner->view()['verification'][55]['error'],'هتزنر'),'inventory overrode the individual allocation');
                unset($provider->floatingReadOverrides[55]);
                $scanner->advance($now+60);
                check($scanner->view()['verification'][55]['error']==='still in DNS' && !$provider->assignments
                    && $db->get('used')['1.1.1.2']==='x','an address still in DNS lost its reservation');
                unset($provider->records['another.example.org']);

                foreach ([90,95,100] as $delta) { $fresh($now+$delta); $scanner->advance($now+$delta); }
                step($app,$live,$now+101);
                check($provider->assignments===[[55,7]] && $live->createRoutes===[false]
                    && $db->get('used')['1.1.1.2']===FleetFloatScan::VERIFY_RESERVATION
                    && !FleetFloatScan::verificationInbox($db),'persisted request did not resume or lost its test reservation');
                step($app,$live,$now+113);
                foreach ([114,120,126] as $delta) { $fresh($now+$delta); $scanner->advance($now+$delta); }
                $inventory=$provider->inventory();
                $quality=FleetFloatScan::quality($db,$inventory);
                check(($quality[55]['answer']??null)==='green' && $provider->floating[55]['server']===null
                    && array_column(FleetEngine::pool($inventory,'Monitor-',$db->get('used'),$quality),'id')===[55],
                    'healthy result did not return the address to the pool');
                return;
            }
            if (in_array($case,['verify-pool-double','verify-pool-busy'],true)) {
                foreach ([55,56] as $fid) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                    $provider->floating[$fid]['name']='Monitor-'.$fid;
                }
                if ($case==='verify-pool-busy') {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                    $provider->floating[57]['name']='Monitor-57';
                    $db->set('used',['1.1.1.2'=>'rotation']);
                    $db->set('job:rotation',['old'=>'4.2.2.2','new'=>'1.1.1.2']);
                    $cfg['nodes']['y']=array_replace($cfg['nodes']['x'],['name'=>'other','serverId'=>8,
                        'dns'=>'other.example.org','hosts'=>['p1:other.example.org']]);
                    $db->saveSettings($cfg);
                    $provider->cfg=$db->settings();
                    $provider->additionalServers[]=['id'=>8,'name'=>'other','ip'=>'8.8.4.4','zone'=>'eu','status'=>'running'];
                    $provider->records['other.example.org']=['content'=>'8.8.4.4'];
                    $entries+=FleetCatalog::parse('vless://fixture2@other.example.org:2053?type=ws#Other','p1');
                    $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>$now]));
                }
                $db->set('inventory',$provider->inventory());
                $db->locked(function() use ($scanner,$now,$case) {
                    $scanner->submitPoolCheck(55,'1.1.1.2',$now);
                    $scanner->submitPoolCheck(56,'1.1.1.3',$now);
                    if ($case==='verify-pool-busy') { $scanner->submitPoolCheck(57,'1.1.1.4',$now); }
                });
                foreach ([0,5,10,15] as $delta) {
                    $at=$now+$delta;
                    $fresh($at);
                    if ($case==='verify-pool-busy') {
                        $db->set('state:y',['at'=>$at,'ip'=>'8.8.4.4','signal'=>'healthy']);
                        $feed=$db->get('feed:p1');
                        $feed['data']['configs'][]=['address'=>'other.example.org','port'=>2053,'name'=>'Other',
                            'source_id'=>1,'enabled'=>true,'entry_ip'=>'8.8.4.4'];
                        $db->set('feed:p1',$feed);
                    }
                    $scanner->advance($at);
                }
                step($app,$live,$now+17);
                $verification=$scanner->view()['verification'];
                check($live->createRoutes===[false,true] && count($verification)===($case==='verify-pool-busy'?3:2),
                    'back-to-back pool requests were blocked or did not use independent routes');
                if ($case==='verify-pool-busy') {
                    check(($verification[55]['canCancel']??false) && $verification[55]['stage']==='queued'
                        && $provider->assignments===[[56,7],[57,8]],'a waiting IP blocked other jobs or both tests chose the same server');
                    step($app,$live,$now+29);
                    foreach ([40,80,160,320,500] as $delta) { $scanner->advance($now+$delta); }
                    check(($scanner->view()['verification'][55]['canCancel']??false),'reserved IP was dropped before becoming free');
                    (new FleetPanel($db,$provider))->run('float-pool-test-cancel',['fid'=>55,'ip'=>'1.1.1.2']);
                    check(!isset($scanner->view()['verification'][55]) && $db->get('used')['1.1.1.2']==='rotation',
                        'cancelling a waiting test released another operation’s reservation');
                    $scanner->submitPoolCheck(55,'1.1.1.2',$now+501);
                    $fresh($now+501);
                    $scanner->advance($now+501);
                    $db->set('job:rotation',[]);
                    foreach ([532,537] as $delta) { $fresh($now+$delta); $scanner->advance($now+$delta); }
                    check($provider->assignments[array_key_last($provider->assignments)]===[55,7],
                        'the waiting test did not start on its own when the reservation ended');
                }
                return;
            }
            if (in_array($case,['verify-ready','verify-outside','verify-scan-leftover','verify-previous','verify-no-alternate',
                'verify-quarantine','verify-retired-delete','verify-retired-delete-retry','verify-retired-unstable','verify-retired-second-green'],true)) {
                $retirement=str_starts_with($case,'verify-retired-');
                $originDown=in_array($case,['verify-retired-unstable','verify-retired-second-green'],true);
                $alternate=$case==='verify-previous' || $retirement;
                $cross=$alternate || $case==='verify-no-alternate';
                for ($i=0;$i<($cross?3:1);$i++) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                }
                foreach ($provider->floating as $fid=>&$f) { $f['name']='Monitor-'.$fid; }
                unset($f);
                if (in_array($case,['verify-outside','verify-scan-leftover'],true)) {
                    $provider->floating[55]['name']=$case==='verify-outside'?'Outside':'mbscan-'.str_repeat('a',24);
                    $db->set('inventory',$provider->inventory());
                    check(!FleetEngine::pool($db->get('inventory'),'Monitor-',[]),'fixture was already in the pool');
                }
                if ($case==='verify-scan-leftover') {
                    $prior=['fid'=>55,'name'=>$provider->floating[55]['name'],'ip'=>'1.1.1.2','sid'=>7,
                        'loc'=>'fsn1','batch'=>'old-scan','answer'=>'retry'];
                    $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[55,$now,json_encode($prior,JSON_THROW_ON_ERROR)]);
                }
                if ($cross) {
                    $provider->floating[55]['server']=7;
                    $provider->records['relay.example.org']=['id'=>'old','content'=>'1.1.1.2','ttl'=>60];
                    if ($alternate) {
                        $cfg['nodes']['y']=array_replace($cfg['nodes']['x'],['name'=>'other','serverId'=>8,
                            'dns'=>'other.example.org','hosts'=>['p1:other.example.org']]);
                        $db->saveSettings($cfg);
                        $provider->cfg=$db->settings();
                        $provider->additionalServers[]=['id'=>8,'name'=>'other','ip'=>'8.8.4.4','zone'=>'eu','status'=>'running'];
                        $provider->records['other.example.org']=['id'=>'other','content'=>'8.8.4.4','ttl'=>60];
                        $entries+=FleetCatalog::parse('vless://fixture2@other.example.org:2053?type=ws&host=other-origin.example.org#Other','p1');
                        $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>$now]));
                    }
                    foreach ([56=>120,57=>240] as $fid=>$rate) {
                        $q=['fid'=>$fid,'ip'=>$provider->floating[$fid]['ip'],'answer'=>'green','testedAt'=>$now,
                            'networks'=>array_fill_keys(LiveResult::FLOAT_NETWORKS,'green'),
                            'metrics'=>['rightel'=>['latency'=>25,'upload'=>$rate]]];
                        $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[$fid,$now,json_encode($q,JSON_THROW_ON_ERROR)]);
                    }
                    $db->set('state:x',['at'=>$now,'ip'=>'1.1.1.1','signal'=>'missing']);
                    $engine=new FleetEngine($db,$provider);
                    check($engine->manualCurrent('x',$cfg['nodes']['x'])==='1.1.1.2','manual check incorrectly depends on the monitor');
                    $engine->manualRotate('x',$cfg['nodes']['x'],'1.1.1.2');
                    check($provider->dnsChanges===[['relay.example.org','1.1.1.4']]
                        && $provider->assignments===[[57,7]] && $provider->floating[55]['server']===7,
                        'manual rotation ignored quality or moved the old IP before confirming DNS');
                    $next=$db->get('float-verification-queue')[55]['next'];
                    check($next>=$now+3600,'the first retirement check was scheduled before the hour elapsed');
                    $scanner->advance($next-1);
                    check($provider->floating[55]['server']===7 && !FleetFloatScan::activeVerifications($db),
                        'retirement started moving the IP before its scheduled time');
                } else {
                    if (in_array($case,['verify-outside','verify-scan-leftover'],true)) {
                        (new FleetPanel($db,$provider))->run('float-pool-test',['fid'=>55,'ip'=>'1.1.1.2','confirm'=>true]);
                        check(isset(FleetFloatScan::verificationInbox($db)[55]),'outside IP was not queued from the panel');
                    } else {
                        $scanner->queuePoolCheck(55,'1.1.1.2',$now);
                    }
                    check(FleetEngine::pool($provider->inventory(),'Monitor-',$db->get('used'))===[],
                        'queued verification IP was still eligible for rotation');
                    $next=$now;
                }
                $stopped=['stage'=>'done','batch'=>'old-scan','endReason'=>'stopped','budget'=>4,'built'=>1,'green'=>0,'goal'=>1,
                    'identity'=>[7]];
                if ($case==='verify-scan-leftover') {
                    $stopped+=['done'=>1,'published'=>0,'deleted'=>0,'unknown'=>1,'red'=>0,'redIds'=>[],'greenIds'=>[]];
                }
                $db->set('float-scan',$stopped);
                $refresh=function(int $at) use ($fresh,$db,$cross,$alternate,$originDown): void {
                    $fresh($at);
                    if ($cross) {
                        $db->set('state:x',['at'=>$at,'ip'=>'1.1.1.4','signal'=>$originDown?'outage':'healthy',
                            'votes'=>array_fill_keys(LiveResult::FLOAT_NETWORKS,['ts'=>$at,'state'=>'up'])]);
                        $db->set('state:y',['at'=>$at,'ip'=>'8.8.4.4','signal'=>'healthy']);
                        $feed=$db->get('feed:p1');
                        $feed['data']['configs'][0]['entry_ip']='1.1.1.4';
                        if ($alternate) {
                            $feed['data']['configs'][]=['address'=>'other.example.org','port'=>2053,'name'=>'Other',
                                'source_id'=>1,'enabled'=>true,'entry_ip'=>'8.8.4.4'];
                        }
                        $db->set('feed:p1',$feed);
                    }
                };
                $refresh($next);
                $scanner->advance($next);
                if ($case==='verify-no-alternate') {
                    check($provider->floating[55]['server']===7 && !empty($db->get('float-verification-queue')[55]['error'])
                        && !$live->liveRequests,'cross-server queue fell back to the original host');
                    return;
                }
                foreach ([5,10,15,20,25] as $offset) {
                    $refresh($next+$offset);
                    $scanner->advance($next+$offset);
                }
                $run=$db->get('float-verification');
                check($run['stage']==='live','verification failed before Live '.json_encode($run));
                step($app,$live,$next+26);
                check(str_contains($live->jobs['job-1']['_source'],$cross?'other-origin.example.org':'origin.example.org')
                    && $live->liveRequests[0]['checks']===['upload'],'wrong verification template or checks');
                if ($case==='verify-quarantine' || $case==='verify-scan-leftover' || $retirement) {
                    foreach ($live->jobs['job-1']['results'] as &$row) {
                        if (!in_array($row['worker_id'],LiveResult::PRIMARY,true)) { continue; }
                        $row['summary']='down';
                        $row['checks'][0]['status']='down';
                    }
                    unset($row);
                }
                step($app,$live,$next+38);
                if ($case==='verify-retired-delete-retry') { $provider->failDeleteOnce=true; }
                foreach ([40,45,50,55] as $offset) {
                    $refresh($next+$offset);
                    $scanner->advance($next+$offset);
                }
                if ($retirement) {
                    if (!$originDown) {
                        if ($case==='verify-retired-delete-retry') {
                            check(isset($provider->floating[55]) && in_array('delete-failed',$provider->steps,true),
                                'a temporary provider failure was treated as deletion');
                            foreach ([60,65,70,75,80,85,90,95] as $offset) {
                                $refresh($next+$offset);
                                $scanner->advance($next+$offset);
                            }
                        }
                        check(!isset($provider->floating[55]) && count($live->liveRequests)===1
                            && (int)$db->sql('SELECT deleted_at FROM float_filter_history')->fetchColumn()>0,
                            'first independently red test was not removed with a fully healthy replacement');
                        return;
                    }
                    $queued=$db->get('float-verification-queue')[55]??[];
                    $second=$queued['next']??0;
                    check(isset($provider->floating[55]) && $provider->floating[55]['server']===null
                        && !in_array('delete',$provider->steps,true) && ($queued['retiredAttempt']??0)===2
                        && $second===$next+3600,'a red replacement did not defer removal to the two-hour check');
                    $refresh($second-1); $scanner->advance($second-1);
                    check(count($live->liveRequests)===1 && !FleetFloatScan::activeVerifications($db),'second check started before it was due');
                    foreach ([0,5,10,15,20,25] as $offset) { $refresh($second+$offset); $scanner->advance($second+$offset); }
                    step($app,$live,$second+26);
                    if ($case==='verify-retired-unstable') {
                        foreach ($live->jobs['job-2']['results'] as &$row) {
                            if (!in_array($row['worker_id'],LiveResult::PRIMARY,true)) { continue; }
                            $row['summary']='down';
                            $row['checks'][0]['status']='down';
                        }
                        unset($row);
                    }
                    step($app,$live,$second+38);
                    foreach ([40,45,50,55,60] as $offset) { $refresh($second+$offset); $scanner->advance($second+$offset); }
                    if ($case==='verify-retired-second-green') {
                        check($provider->floating[55]['server']===null && !isset($db->get('used')['1.1.1.2'])
                            && !in_array('delete',$provider->steps,true),'a healthy second test failed to return to the pool');
                        return;
                    }
                    check(!isset($provider->floating[55]) && count($live->liveRequests)===2
                        && (int)$db->sql('SELECT MAX(deleted_at) FROM float_filter_history')->fetchColumn()>0
                        && (int)$db->sql('SELECT COUNT(*) FROM float_filter_history')->fetchColumn()===2,
                        'second independently red test did not delete and archive the retired IP '.json_encode([
                            'run'=>array_intersect_key($db->get('float-verification'),array_flip([
                                'stage','answer','retiredAttempt','firstRetiredAnswer','detail','error'])),
                            'steps'=>$provider->steps,'requests'=>count($live->liveRequests),
                        ],JSON_UNESCAPED_UNICODE));
                    return;
                }
                $proof=FleetFloatScan::quality($db,$provider->inventory())[55];
                if ($case==='verify-scan-leftover') {
                    $view=$scanner->view();
                    check($view['run']['canFinish'] && $view['results'][0]['batch']==='old-scan'
                        && $view['results'][0]['answer']==='red' && !isset($db->get('used')['1.1.1.2']),
                        'retesting a stopped scan IP lost its original batch or prevented cleanup');
                    return;
                }
                if ($case==='verify-quarantine') {
                    check($proof['answer']==='red' && $provider->floating[55]['server']===null
                        && $db->get('used')['1.1.1.2']===FleetFloatScan::VERIFY_RESERVATION
                        && !in_array('delete',$provider->steps,true),'unsuitable verification was released or deleted unexpectedly');
                    $scanner->queuePoolCheck(55,'1.1.1.2',$next+56);
                    check(!empty($db->get('float-verification-queue')[55]),'quarantined address could not be queued for another test');
                    return;
                }
                check($proof['answer']==='green' && count($proof['metrics'])===5 && !isset($db->get('used')['1.1.1.2'])
                    && $provider->floating[55]['server']===null && $db->get('float-scan')===$stopped
                    && $provider->assignments[array_key_last($provider->assignments)]===[55,$cross?8:7],
                    'verification did not return the same healthy IP or modified the stopped scan');
                if ($case==='verify-outside') {
                    check(str_starts_with($provider->floating[55]['name'],'Monitor-'),'healthy outside IP was not published');
                }
                return;
            }
            if ($case==='free-approve') {
                for ($i=0;$i<4;$i++) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                }
                $provider->floating[55]['name']='External';
                $provider->floating[55]['protection']['delete']=true;
                $provider->floating[56]['name']='Monitor-Quarantined';
                $provider->floating[57]['server']=7;
                $provider->records['still-in-use.example.org']=['content'=>'1.1.1.5'];
                $db->set('used',['1.1.1.3'=>FleetFloatScan::VERIFY_RESERVATION]);
                $db->set('retired:1.1.1.3',['fid'=>56]);
                $proof=['fid'=>56,'ip'=>'1.1.1.3','name'=>'Monitor-Quarantined','answer'=>'red','verification'=>true];
                $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[56,$now,json_encode($proof,JSON_THROW_ON_ERROR)]);
                $panel=new FleetPanel($db,$provider);
                foreach ([[55,'1.1.1.2',false],[55,'1.1.1.99',true],[57,'1.1.1.4',true],[58,'1.1.1.5',true]] as [$fid,$ip,$confirm]) {
                    try { $panel->run('float-free-approve',compact('fid','ip','confirm')); }
                    catch (FleetError) { continue; }
                    throw new RuntimeException('unsafe manual approval allowed');
                }
                foreach ([55=>'1.1.1.2',56=>'1.1.1.3'] as $fid=>$ip) {
                    $panel->run('float-free-approve',['fid'=>$fid,'ip'=>$ip,'confirm'=>true]);
                }
                $panel->run('float-free-approve',['fid'=>55,'ip'=>'1.1.1.2','confirm'=>true]);
                $pool=FleetEngine::pool($db->get('inventory'),'Monitor-',$db->get('used'));
                check(array_column($pool,'id')===[55,56] && !$db->get('retired:1.1.1.3')
                    && !isset(FleetFloatScan::quality($db,$db->get('inventory'))[55])
                    && FleetFloatScan::quality($db,$db->get('inventory'))[56]['answer']==='red'
                    && count(array_keys($provider->steps,'rename',true))===1 && !$provider->assignments && !$provider->dnsChanges,
                    'manual approval did not publish, preserve proof, or remain idempotent');
                return;
            }
            if ($case==='free-delete') {
                for ($i=0;$i<4;$i++) {
                    $provider->hc('floating_ips',['home_location'=>'fsn1','name'=>'mbscan-'.bin2hex(random_bytes(12))]);
                }
                $provider->floating[55]['name']='Extra';
                $provider->floating[56]['name']='Monitor-Ready';
                $provider->floating[57]['server']=7;
                $provider->floating[58]['protection']['delete']=true;
                $view=$scanner->view(0,[],$provider->inventory());
                check(in_array(55,$view['freeDeletable'],true) && !in_array(56,$view['freeDeletable'],true)
                    && !in_array(57,$view['freeDeletable'],true),'delete action offered for a pool member or an assigned IP');
                foreach ([55=>'1.1.1.99',56=>'1.1.1.3',57=>'1.1.1.4',58=>'1.1.1.5'] as $fid=>$ip) {
                    try { $scanner->deleteFree($fid,$ip,$now); }
                    catch (FleetError) { continue; }
                    throw new RuntimeException('unsafe manual delete allowed');
                }
                $scanner->deleteFree(55,'1.1.1.2',$now);
                check(!isset($provider->floating[55]) && count($provider->floating)===3 && count($db->get('inventory')['floats'])===3
                    && !(int)$db->sql('SELECT COUNT(*) FROM float_filter_history')->fetchColumn(),
                    'manual deletion did not refresh inventory or mislabeled the address as filtered');
                $provider->floating[58]['protection']['delete']=false;
                $provider->deferDelete=true;
                check(!$scanner->deleteFree(58,'1.1.1.5',$now) && $scanner->view()['freeDeleting']===[58],
                    'a delayed provider response was treated as confirmed');
                unset($provider->floating[58]);
                $scanner->advance($now+13);
                check(!$scanner->view()['freeDeleting'] && count($db->get('inventory')['floats'])===2
                    && count(array_keys($provider->steps,'delete',true))===2,'delayed deletion was not reconciled without a retry');
                return;
            }
            if ($case==='wrong-location') {
                try { $scanner->start('x',array_key_first($entries),'ash',1,0,$now); }
                catch (FleetError) { check(!$provider->steps,'incompatible zone caused provider mutation'); return; }
                throw new RuntimeException('incompatible location allowed');
            }
            if ($case==='capacity') {
                try { $scanner->start('x',array_key_first($entries),'fsn1',1,0,$now,6); }
                catch (FleetError) { check(!$provider->steps,'budget above free slots caused mutation'); return; }
                throw new RuntimeException('account capacity was ignored');
            }
            $goal=in_array($case,['two-monitors','parallel-stop','manual-finish'],true)?2:1;
            $budget=in_array($case,['target-with-red','first-hour','live-fallback','unknown','known-deleted','two-monitors',
                'mixed-approve','mixed-retest','stop-continue','manual-finish','manual-finish-active'],true)?3:$goal;
            if (in_array($case,['known-deleted','known-not-deleted','retest-filter-history'],true)) {
                $db->recordFilteredFloat('prior','1.1.1.2',51,'test','review',$now-7200);
                if ($case!=='known-not-deleted') { $db->recordFloatDeletion('prior',$now-7000); }
            }
            if ($case==='manual-finish') {
                $old=['fid'=>44,'batch'=>'older-batch','ip'=>'1.1.1.44','answer'=>'red'];
                $db->sql('INSERT INTO float_scan_results VALUES(?,?,?)',[44,$now-500,json_encode($old,JSON_THROW_ON_ERROR)]);
            }
            $scanner->start('x',array_key_first($entries),'fsn1',$goal,0,$now,$budget,null,$case==='retest-filter-history');
            check($scanner->view()['results']===[],'new scan included results from another round');
            if ($case==='no-live-capacity') { $live->liveOverrides['used_last_hour']=50; }
            if ($case==='live-fallback') {
                $live->liveOverrides['used_last_hour']=50;
                $live->backupOverrides['used_last_hour']=29;
            }
            $advance($now);
            if ($case==='no-live-capacity') {
                check($provider->steps===[] && $scanner->view()['run']['stage']==='scanning','paid provisioning ignored Live reserve');
                return;
            }
            $advance($now+16);
            if ($case==='create-unconfirmed') {
                $advance($now+320);
                check($scanner->view()['run']['stage']==='hold','ambiguous creation not held');
                $scanner->resume($now+321);
                $advance($now+322);
                check($provider->steps===['create'],'ambiguous creation was sent twice');
                return;
            }
            $advance($now+32);
            $advance($now+48);
            if ($case==='close-live') {
                $batch=$db->get('float-scan');
                $batch['stage']='batch-publish';
                $batch['endReason']='stopped';
                $batch['remaining']=0;
                $db->set('float-scan',$batch);
                $fresh($now+55);
                step($app,$live,$now+55);
                check($live->createRoutes===[false] && count(array_keys($provider->steps,'create',true))===1,
                    'closing skipped a test already reserved for a paid IP');
                return;
            }
            if (in_array($case,['two-monitors','parallel-stop'],true)) {
                check($provider->steps===['create','create','assign','assign','attach','attach'],'two candidates were not provisioned together');
                $fresh($now+55);
                step($app,$live,$now+55);
                $active=$scanner->view(0,$app->state['live'])['current'];
                check($live->createRoutes===[false,true] && array_column($active,'testRoute')===['primary','backup']
                    && array_column($active,'ip')===['1.1.1.2','1.1.1.3'],'parallel job routing or UI binding is incorrect');
                $live->jobs['job-1']['status']='running';
                $live->jobs['job-2']['status']='running';
                $domain=$app->config['domains'][0];
                $app->state['targets'][$domain]['pending']=['new'=>'9.9.9.9','attempts'=>0,'eligible_until'=>$now+180];
                step($app,$live,$now+66);
                check($live->createRoutes===[false,true,false] && ($app->state['live']['active']['purpose']??null)==='preflight',
                    'parallel scanning exhausted the CDN reserve');
                $live->jobs['job-2']['status']='done';
                $advance($now+78);
                $advance($now+86);
                $run=$scanner->view()['run'];
                check($run['green']===1 && $run['stage']==='scanning' && $run['built']===2,'out-of-order completion created another paid IP');
                if ($case==='parallel-stop') {
                    $scanner->stop($now+87);
                    foreach ([92,97] as $delay) { $advance($now+$delay); }
                    check($scanner->view()['run']['published']===1
                        && str_starts_with($provider->floating[56]['name'],'Monitor-')
                        && $live->jobs['job-1']['status']==='running',
                        'stop waited for an unfinished test before publishing an already healthy IP');
                }
                $live->jobs['job-1']['status']='done';
                foreach ([98,106,114,122,130,138,146,154] as $delay) { $advance($now+$delay); }
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['published']===2 && $run['built']===2
                    && array_slice($live->pollRoutes,0,2)===[false,true],'two valid candidates were not independently published '.json_encode($run));
                return;
            }
            if ($case==='known-deleted') {
                $first=$scanner->view()['results'][0];
                check($first['answer']==='red' && $first['priorTestedAt']===$now-7200 && !isset($first['testedAt'])
                    && $live->createRoutes===[] && !in_array('assign',$provider->steps,true)
                    && $provider->floating[55]['server']===null,'archived and deleted IP was sent to a new test');
                $advance($now+56);
                $advance($now+64);
                $fresh($now+72); step($app,$live,$now+72);
                check(str_contains($live->jobs['job-1']['_source'],'@1.1.1.3:2053'),'next IP did not reach Live');
                foreach ([84,92,100,108,116,124,132,140] as $delay) { $advance($now+$delay); }
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['skipped']===1 && $run['published']===1 && $run['deleted']===0
                    && $run['awaitingReview'],'history match was deleted before confirmation');
                $scanner->finalize($run['batch'],$now+145);
                foreach ([150,158,166,174,182] as $delay) { $advance($now+$delay); }
                check($scanner->view()['run']['deleted']===1 && !isset($provider->floating[55]),
                    'explicit cleanup did not remove the history match');
                return;
            }
            if ($case==='retest-filter-history') {
                $fresh($now+55);
                step($app,$live,$now+55);
                check($provider->steps===['create','assign','attach'] && count($live->liveRequests)===1
                    && str_contains($live->jobs['job-1']['_source'],'@1.1.1.2:2053')
                    && (int)$db->sql('SELECT deleted_at FROM float_filter_history WHERE evidence_id=?',['prior'])->fetchColumn()>0,
                    'the historical red address should reach a real Live request without deleting its old evidence');
                return;
            }
            check($provider->steps===['create','assign','attach'],'incorrect provisioning sequence');
            $temporary=$provider->inventory();
            $temporary['floats'][0]['server']=null;
            check(!FleetEngine::pool($temporary,'mbscan-',[]),'unassigned temporary name is eligible');
            $scanLive=function(int $t,string $answer,int $jobNo,string $ip='1.1.1.2') use ($live,$app,$advance,$fresh,$db): void {
                $fresh($t);
                check(FleetFloatScan::intent($db,$t)!==null,'live job unavailable');
                step($app,$live,$t);
                $job=&$live->jobs['job-'.$jobNo];
                check(str_contains($job['_source'],'@'.$ip.':2053?type=ws&host=origin.example.org#'),'test changed more than address or tag');
                if ($answer!=='green') {
                    foreach ($job['results'] as &$r) {
                        if ($answer==='unknown' || in_array($r['worker_id'],LiveResult::PRIMARY,true)) {
                            $r['summary']='down'; $r['checks'][0]['status']='down';
                        }
                    }
                    unset($r);
                }
                step($app,$live,$t+12);
                $advance($t+14);
                $advance($t+22);
            };
            $drain=function(int $t) use ($advance): void {
                for ($i=30;$i<=80;$i+=8) { $advance($t+$i); }
            };
            if (in_array($case,['stop-continue','manual-finish','manual-finish-active'],true)) {
                $batch=$scanner->view()['run']['batch'];
                if ($case==='manual-finish-active') {
                    $scanner->finalize($batch,$now+52);
                    $scanLive($now+55,'red',1);
                    $drain($now+55);
                    $run=$scanner->view()['run'];
                    check($run['stage']==='done' && $run['endReason']==='finalized' && $run['built']===1 && $run['deleted']===1
                        && (int)$db->sql('SELECT deleted_at FROM float_filter_history')->fetchColumn()>0,
                        'active completion did not drain or archive the filtered IP');
                    return;
                }
                if ($case==='stop-continue') {
                    $scanner->stop($now+52);
                    $scanLive($now+55,'red',1);
                    $drain($now+55);
                    $run=$scanner->view()['run'];
                    check($run['stage']==='done' && $run['canContinue'] && $run['canFinish'] && isset($provider->floating[55]),
                        'manual stop removed red addresses or lost continuation');
                    try { $scanner->continueBatch('stale-batch',$now+3999); throw new RuntimeException('stale batch allowed'); }
                    catch (FleetError) {}
                    $scanner->continueBatch($batch,$now+4000);
                    foreach ([4005,4013,4021,4029] as $delay) { $advance($now+$delay); }
                    $scanLive($now+4040,'green',2,'1.1.1.3');
                    $drain($now+4040);
                    $run=$scanner->view()['run'];
                    check($run['stage']==='done' && $run['batch']===$batch && $run['budget']===3 && $run['built']===2
                        && $run['published']===1 && $run['deleted']===0 && $run['windowEnds']>$now+7000
                        && $run['canFinish'] && isset($provider->floating[55]),
                        'continuation lost the original scope, or deleted a result without confirmation');
                    return;
                }
                $scanLive($now+55,'unknown',1);
                foreach ([85,93,101,109] as $delay) { $advance($now+$delay); }
                $scanner->stop($now+111);
                $scanLive($now+125,'green',2,'1.1.1.3');
                $drain($now+125);
                $run=$scanner->view()['run'];
                check($run['endReason']==='stopped' && $run['published']===1 && $run['canFinish'] && isset($provider->floating[55]),
                    'stopping did not preserve the unresolved allocation while publishing the healthy one');
                $provider->failDeleteOnce=true;
                $scanner->finalize($batch,$now+209);
                $drain($now+209);
                foreach ([295,303,311] as $delay) { $advance($now+$delay); }
                $view=$scanner->view();
                $old=array_column($view['results'],null,'fid')[55];
                check($view['run']['stage']==='done' && $view['run']['published']===1 && $view['run']['deleted']===1
                    && !$view['run']['canContinue'] && !$view['run']['canFinish'] && !isset($provider->floating[55])
                    && !in_array(44,array_column($view['results'],'fid'),true)
                    && count(array_keys($provider->steps,'delete-failed',true))===1
                    && str_starts_with($provider->floating[56]['name'],'Monitor-')
                    && $old['answer']==='retry' && !empty($old['deletedAt'])
                    && !(int)$db->sql('SELECT COUNT(*) FROM float_filter_history')->fetchColumn(),
                    'finalization did not preserve the pool or invented a filtered result for the unknown IP');
                return;
            }
            if ($case==='parallel-cdn') {
                $fresh($now+55);
                step($app,$live,$now+55);
                $live->jobs['job-1']['status']='running';
                $domain=$app->config['domains'][0];
                $app->state['targets'][$domain]['pending']=['new'=>'9.9.9.9','attempts'=>0,'eligible_until'=>$now+180];
                step($app,$live,$now+56);
                check($live->createRoutes===[false,true]
                    && ($app->state['live']['active']['purpose']??null)==='preflight'
                    && ($app->state['live']['floating_active']['purpose']??null)==='floating',
                    'CDN preflight was blocked by the floating test or was sent to its busy route');
                check($live->liveRequests[0]['checks']===['upload'] && $live->liveRequests[0]['rounds']===1
                    && $live->liveRequests[1]['checks']===$app->config['live_checks'],
                    'scan profile changed the emergency CDN checks');
                return;
            }
            if (in_array($case,['mixed-approve','mixed-approve-idle','mixed-retest','mixed-retest-idle','partial-primary','foreign-result'],true)) {
                $fresh($now+55);
                step($app,$live,$now+55);
                $job=&$live->jobs['job-1'];
                check($live->liveRequests[0]['rounds']===1 && $live->liveRequests[0]['checks']===['upload'],
                    'floating scan requested extras or additional rounds');
                foreach ($job['results'] as &$probe) {
                    foreach ($probe['checks'] as &$check) {
                        if ($check['name']==='download') { $check['status']='error'; $check['detail']='HTTP 429'; }
                    }
                    unset($check);
                    if ($probe['worker_id']==='mci-thr') { $probe['summary']='down'; $probe['checks'][0]['status']='down'; }
                    if ($probe['worker_id']==='mkh-thr') { $probe['summary']='weak'; }
                }
                unset($probe);
                if ($case==='partial-primary') {
                    $job['results']=array_values(array_filter($job['results'],static fn($r)=>$r['worker_id']==='rightel'));
                    $job['workers_done']=1;
                }
                if ($case==='foreign-result') { $job['results'][0]['config']['address']='9.9.9.9'; }
                $live->liveOverrides['used_last_hour']=50;
                $advance($now+67);
                $advance($now+77);
                $item=$scanner->view()['results'][0];
                if ($case==='foreign-result') {
                    check($item['answer']==='retry' && !$item['canApprove'] && !isset($item['networks']),
                        'response for a mismatched address allowed approval');
                    return;
                }
                check($item['answer']==='review' && $item['networks']['rightel']==='green'
                    && $item['networks']['mkh-thr']===($case==='partial-primary'?'unknown':'yellow')
                    && $item['networks']['mci-thr']===($case==='partial-primary'?'unknown':'red')
                    && $item['canApprove'] && $item['canRetest'] && !$item['busy'],
                    'mixed Live results lost verified network states or manual actions');
                if ($case==='partial-primary') { return; }
                $batch=$scanner->view()['run']['batch'];
                if (in_array($case,['mixed-approve-idle','mixed-retest-idle'],true)) { $drain($now+77); }
                $action=in_array($case,['mixed-retest','mixed-retest-idle'],true)?'retest':'approve';
                if ($action==='approve') {
                    $staleRejected=false;
                    try { $scanner->request(55,$action,$now+160,$item['testedAt']-1); }
                    catch (FleetError) { $staleRejected=true; }
                    check($staleRejected,'manual approval accepted evidence from a different test');
                }
                $scanner->request(55,$action,$now+160,$item['testedAt']);
                $scanner->request(55,$action,$now+160);
                check($scanner->view()['queued']===1,'duplicate action was not idempotent');
                try { $scanner->finalize($batch,$now+160); throw new RuntimeException('cleanup started with pending review'); }
                catch (FleetError) {}
                if ($action==='retest') {
                    $live->liveOverrides['used_last_hour']=9;
                    $advance($now+161);
                    $advance($now+169);
                    check($scanner->view()['results'][0]['busy'],'the queued retest did not join the active scan');
                    $rescan=$now+181;
                    $scanLive($rescan,'green',2);
                    $drain($rescan);
                } else {
                    foreach ([161,169,177,185,193,201] as $delay) { $advance($now+$delay); }
                }
                $view=$scanner->view();
                $item=$view['results'][0];
                check($view['run']['stage']==='done' && $view['run']['published']===1 && $view['queued']===0
                    && $view['run']['batch']===$batch
                    && (bool)($item['manualApprovedAt']??0)===($action==='approve')
                    && ($action!=='retest' || ($view['run']['done']===1 && $view['run']['review']===0))
                    && $item['answer']==='green' && str_starts_with($provider->floating[55]['name'],'Monitor-')
                    && count(array_keys($provider->steps,'create',true))===1 && !$live->patches,
                    'the existing IP was not released and published correctly after the review action');
                return;
            }
            $answer=match($case) {'red','target-with-red','first-hour','live-fallback'=>'red','unknown'=>'unknown',default=>'green'};
            $scanLive($now+55,$answer,1);
            if ($case==='unknown') {
                $view=$scanner->view();
                check($view['run']['stage']==='scanning' && $view['run']['unknown']===1 && $view['results'][0]['answer']==='retry'
                    && !empty($view['results'][0]['detail']) && $provider->floating[55]['server']===null,
                    'inconclusive test was not archived without ending the scan');
                foreach ([85,93,101,109] as $delay) { $advance($now+$delay); }
                $scanLive($now+125,'green',2,'1.1.1.3');
                $drain($now+125);
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['published']===1 && $run['built']===2 && $run['deleted']===0,
                    'scan did not recover after inconclusive result');
                return;
            }
            if ($case==='first-hour') {
                $advance($now+3361);
                $drain($now+3361);
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['endReason']==='time' && $run['deleted']===0 &&
                    isset($provider->floating[55]) && $run['canFinish'] && count(array_keys($provider->steps,'create',true))===1,
                    'first-hour deadline failed to stop buying or deleted an IP before review');
                return;
            }
            if (in_array($case,['target-with-red','live-fallback'],true)) {
                check(count($provider->floating)===1 && !in_array('delete',$provider->steps,true)
                    && !in_array('rename',$provider->steps,true),'IP was deleted or published before the healthy goal');
                if ($case==='live-fallback') {
                    check($live->createRoutes===[true],'backup capacity was not used');
                    $live->liveOverrides['used_last_hour']=9;
                    foreach ([125,133,141,149] as $delay) { $advance($now+$delay); }
                    $scanLive($now+165,'green',2,'1.1.1.3');
                    check($live->createRoutes===[true,false],'primary was not preferred after recovery');
                    $drain($now+165);
                } else {
                    foreach ([85,93,101,109] as $delay) { $advance($now+$delay); }
                    $scanLive($now+125,'green',2,'1.1.1.3');
                    check(!in_array('delete',$provider->steps,true) && !in_array('rename',$provider->steps,true),'batch finalized early');
                    $drain($now+125);
                }
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['published']===1 && $run['deleted']===0
                    && $run['awaitingReview'] && isset($provider->floating[55]),'normal completion skipped review');
                $scanner->finalize($run['batch'],$now+252);
                $drain($now+252);
                $run=$scanner->view()['run'];
                $archive=$db->sql("SELECT deleted_at FROM float_filter_history WHERE ip='1.1.1.2'")->fetchColumn();
                check($run['stage']==='done' && $run['green']===1 && $run['published']===1 && $run['deleted']===1
                    && !isset($provider->floating[55]) && isset($provider->floating[56]) && (int)$archive>0
                    && array_slice($provider->steps,-2)===['rename','delete']
                    && count(array_keys($provider->steps,'create',true))===2 && !$live->patches,
                    'batch did not publish healthy, archive reds, or stop buying at the goal');
                return;
            }
            $drain($now+55);
            $view=$scanner->view();
            $expected=$answer==='unknown'?'retry':$answer;
            check($view['run']['stage']==='done' && $view['results'][0]['answer']===$expected,'unexpected result '.json_encode($view));
            check(in_array('rename',$provider->steps,true)===($expected==='green'),'quarantine or publication incorrect');
            check(!$live->patches,'scan altered DNS');
            if ($expected==='red') {
                check($db->sql("SELECT source FROM float_filter_history WHERE ip='1.1.1.2'")->fetchColumn()==='scan','filtered IP not archived');
                $later=$now+3720;
                $fresh($later);
                $scanner->start('','','',0,55,$later);
                $advance($later);
                $advance($later+10);
                $advance($later+20);
                $scanLive($later+25,'green',2);
                $drain($later+25);
                check(count(array_keys($provider->steps,'create',true))===1 && $scanner->view()['results'][0]['answer']==='green',
                    'retest created a new IP or did not publish');
            }
        } finally {
            if ($case==='unregistered-us-during-global-pause') { (new AutomationPause($dir))->setPaused(false); }
            foreach (glob($dir.'/diagnostics/*') ?: [] as $file) { unlink($file); }
            if (is_dir($dir.'/diagnostics')) { rmdir($dir.'/diagnostics'); }
        }
    };
}
