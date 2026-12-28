<?php
declare(strict_types=1);

final class FloatScanProvider extends FleetApi
{
    public array $steps=[];
    public array $floating=[];
    public bool $loseCreateResponse=false;
    public bool $lostBeforeCreate=false;
    public int $existingCount=10;
    private int $nextId=55;

    public function inventory(): array
    {
        $floats=array_values(array_map(static fn($f)=>array_intersect_key($f,array_flip(['id','name','ip','server','blocked']))+
            ['zone'=>'eu'],$this->floating));
        return ['at'=>time(),'servers'=>[['id'=>7,'name'=>'test','ip'=>'1.1.1.1','zone'=>'eu','status'=>'running']],'floats'=>$floats];
    }

    public function record(array $node): array { return ['content'=>'1.1.1.1']; }
    public function checkUnused(string $ip): void { check(in_array($ip,array_column($this->floating,'ip'),true),'active IP can never enter the scan'); }
    public function ssh(array $node,array $server,?string $ip=null): bool { return true; }
    public function floatingLocations(): array {
        return [['name'=>'fsn1','network_zone'=>'eu'],['name'=>'ash','network_zone'=>'us']];
    }
    public function floatingCount(): int { return $this->existingCount+count($this->floating); }
    public function hc(string $path,?array $body=null): array {
        if ($path==='floating_ips' && $body!==null) {
            $this->steps[]='create';
            check($body['home_location']==='fsn1' && FleetFloatScan::isTemporary($body['name']),'wrong paid allocation');
            if ($this->lostBeforeCreate) { throw new FleetError('timeout'); }
            $id=$this->nextId++;
            $this->floating[$id]=['name'=>$body['name'],'id'=>$id,'ip'=>'1.1.1.'.($id-53),'type'=>'ipv4','server'=>null,
                'home_location'=>['name'=>'fsn1'],'blocked'=>false,'protection'=>['delete'=>false]];
            if ($this->loseCreateResponse) { throw new FleetError('response lost'); }
            return ['floating_ip'=>$this->floating[$id]];
        }
        if (str_starts_with($path,'floating_ips?name=')) {
            $name=rawurldecode(explode('=',$path,2)[1]);
            return ['floating_ips'=>array_values(array_filter($this->floating,fn($f)=>$f['name']===$name))];
        }
        if (preg_match('~^floating_ips/(\d+)$~',$path,$m)) { return ['floating_ip'=>$this->floating[(int)$m[1]]??[]]; }
        if (preg_match('~^floating_ips/(\d+)/actions/assign$~',$path,$m)) {
            $this->steps[]='assign';
            $this->floating[(int)$m[1]]['server']=$body['server'];
            return ['action'=>['status'=>'success']];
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
            $this->steps[]='delete';
            unset($this->floating[$id]);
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
    public function renameFloating(int $id,string $name): void {
        check(isset($this->floating[$id]) && $this->floating[$id]['server']===null && str_starts_with($name,'Monitor-'),'early pool publication');
        $this->steps[]='rename';
        $this->floating[$id]['name']=$name;
    }
}

foreach (['green','red','unknown','lost-create','create-unconfirmed','wrong-location','target-with-red','capacity',
    'no-live-capacity','first-hour','parallel-cdn','live-fallback','two-monitors','known-deleted','known-not-deleted',
    'mixed-approve','mixed-approve-idle','mixed-retest','partial-primary','foreign-result'] as $case) {
    $tests['floating scan '.$case]=function() use ($case): void {
        [$app,$live,$base,$dir]=liveContext();
        if (in_array($case,['parallel-cdn','live-fallback','two-monitors'],true)) {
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
        $fresh=function(int $t) use ($db): void {
            $db->set('state:x',['at'=>$t,'ip'=>'1.1.1.1','signal'=>'healthy']);
            $db->set('feed:p1',['data'=>['now'=>$t,'sources'=>[['id'=>1,'enabled'=>true]],
                'configs'=>[['address'=>'relay.example.org','port'=>2053,'name'=>'Region','source_id'=>1,'enabled'=>true,'entry_ip'=>'1.1.1.1']]]]);
        };
        $advance=function(int $t) use ($fresh,$scanner,$app,$live): void {
            $fresh($t);
            if (in_array($scanner->view()['run']['stage']??null,['ready','scanning'],true)) { step($app,$live,$t); }
            $scanner->advance($t);
        };
        try {
            $fresh($now);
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
            $goal=$case==='two-monitors'?2:1;
            $budget=in_array($case,['target-with-red','first-hour','live-fallback','unknown','known-deleted','two-monitors',
                'mixed-approve','mixed-retest'],true)?3:$goal;
            if (in_array($case,['known-deleted','known-not-deleted'],true)) {
                $db->recordFilteredFloat('prior','1.1.1.2',51,'test','review',$now-7200);
                if ($case==='known-deleted') { $db->recordFloatDeletion('prior',$now-7000); }
            }
            $scanner->start('x',array_key_first($entries),'fsn1',$goal,0,$now,$budget);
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
            if ($case==='two-monitors') {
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
                $live->jobs['job-1']['status']='done';
                foreach ([98,106,114,122,130,138,146,154] as $delay) { $advance($now+$delay); }
                $run=$scanner->view()['run'];
                check($run['stage']==='done' && $run['published']===2 && $run['built']===2
                    && array_slice($live->pollRoutes,0,2)===[false,true],'two valid candidates were not independently published');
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
                check($run['stage']==='done' && $run['skipped']===1 && $run['published']===1 && $run['deleted']===1,
                    'history match was not kept until final cleanup');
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
            if (in_array($case,['mixed-approve','mixed-approve-idle','mixed-retest','partial-primary','foreign-result'],true)) {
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
                if ($case==='mixed-approve-idle') { $drain($now+77); }
                $action=$case==='mixed-retest'?'retest':'approve';
                if ($action==='approve') {
                    $staleRejected=false;
                    try { $scanner->request(55,$action,$now+160,$item['testedAt']-1); }
                    catch (FleetError) { $staleRejected=true; }
                    check($staleRejected,'manual approval accepted evidence from a different test');
                }
                $scanner->request(55,$action,$now+160,$item['testedAt']);
                $scanner->request(55,$action,$now+160);
                check($scanner->view()['queued']===1,'duplicate action was not idempotent');
                if ($case==='mixed-retest') {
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
                check($run['stage']==='done' && $run['endReason']==='time' && $run['deleted']===1 &&
                    !isset($provider->floating[55]) && count(array_keys($provider->steps,'create',true))===1,
                    'first-hour deadline failed to stop buying and delete confirmed red');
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
            foreach (glob($dir.'/diagnostics/*') ?: [] as $file) { unlink($file); }
            if (is_dir($dir.'/diagnostics')) { rmdir($dir.'/diagnostics'); }
        }
    };
}
