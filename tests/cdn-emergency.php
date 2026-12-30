<?php
declare(strict_types=1);

function cdnRound(FakeAPI $api,array $config,int $now,array $statuses): void
{
    $workers=array_map(static fn($id)=>['id'=>$id,'online'=>true,'last_seen'=>$now],LiveResult::FLOAT_NETWORKS);
    $feed=['now'=>$now,'sources'=>[['id'=>'s','name'=>$config['source_name'],'enabled'=>true]],
        'workers'=>$workers,'configs'=>[],'latest'=>[]];
    foreach ($config['domains'] as $i=>$domain) {
        $feed['configs'][]=['id'=>'cdn-'.$i,'source_id'=>'s','address'=>$domain,'enabled'=>true,
            'entry_ip'=>$api->dns[$domain][0]['content']];
        foreach (LiveResult::FLOAT_NETWORKS as $worker) {
            $sample=$i===0?($statuses[$worker]??'ok'):'ok';
            $feed['latest']['s:cdn-'.$i][$worker]=is_array($sample)?$sample:['ts'=>$now,'status'=>$sample];
        }
    }
    $api->payload=$feed;
}

$tests['CDN threshold one requires fresh red from each of the three primary workers']=function(): void {
    [$app,$api,$cfg]=context(['failure_threshold'=>1]);
    $now=time()+40;
    $red=['mci-thr'=>'down','mkh-thr'=>'blocked','rightel'=>'down'];
    cdnRound($api,$cfg,$now,['mci-thr'=>'down']);
    $app->tick($now);
    cdnRound($api,$cfg,$now+10,['mci-thr'=>['ts'=>$now,'status'=>'down'],'mkh-thr'=>'blocked']);
    $app->tick($now+10);
    check(!$api->patches,'one or two red networks must never trigger threshold one');
    cdnRound($api,$cfg,$now+20,array_replace($red,['mci-thr'=>['ts'=>$now-500,'status'=>'down']]));
    $app->tick($now+20);
    check(!$api->patches,'a stale third red must not count');
    cdnRound($api,$cfg,$now+30,$red);
    $app->tick($now+30);
    check(count($api->patches)===1,'one current red on all three networks should trigger once');
};

$tests['emergency alias reconciles lost response and returns to a tested A record during Status outage']=function(): void {
    [$app,$api,$cfg,$dir]=context(['failure_threshold'=>1,'require_live_preflight'=>true,
        'live_template'=>'vless://test@cdn.example.org:2053?type=ws']);
    [$domain,$other]=$cfg['domains'];
    $app->configureCdnEmergency($domain,'Backup.Example.ORG.');
    $now=time()+40;
    $red=array_fill_keys(LiveResult::PRIMARY,'down');
    cdnRound($api,$cfg,$now,$red);
    $app->tick($now);
    check(!$api->cdnTypeChanges,'the regular pool has priority');
    $app->state['targets'][$domain]['pending']=null;
    $app->state['pool']=[];
    $app->state['dry_run']=true;
    cdnRound($api,$cfg,$now+10,$red);
    $app->tick($now+10);
    check(!$api->cdnTypeChanges,'dry run must not change record type');
    $app->state['dry_run']=false;
    $api->patchMode='lost-response';
    cdnRound($api,$cfg,$now+20,$red);
    $app->tick($now+20);
    check(count($api->cdnTypeChanges)===1 && !empty($app->state['targets'][$domain]['emergency_change']),
        'activation must be journaled before a possibly ambiguous request');
    unset($app);
    $app=new App($cfg,new Store($dir),$api);
    $api->monitorFail=true;
    $api->patchMode='ok';
    $app->tick($now+30);
    check(!empty($app->state['targets'][$domain]['emergency_active']) && count($api->cdnTypeChanges)===1,
        'the confirmed managed alias must be adopted without a duplicate write');
    $app->state['pool']['9.9.9.9']=['status'=>'available'];
    $app->tick($now+40);
    check(count($api->cdnTypeChanges)===1 && ($app->state['targets'][$domain]['pending']['from_emergency']??false),
        'a replenished pool must reserve a candidate and wait for Live proof');
    $api->liveNow=$now+41;
    $app->liveStep($now+41);
    $api->liveNow=$now+60;
    $app->liveStep($now+60);
    $api->patchMode='lost-response';
    $app->tick($now+61);
    $app->tick($now+62);
    check($api->cdnTypeChanges===[['record-0','CNAME','backup.example.org'],['record-0','A','9.9.9.9']]
        && $api->dns[$domain][0]['type']==='A' && $api->dns[$domain][0]['ttl']===120 && $api->dns[$other][0]['content']==='1.1.1.1'
        && empty($app->state['targets'][$domain]['emergency_active'])
        && $app->state['pool']['9.9.9.9']['status']==='used',
        'confirmed A return must finalize the reservation and preserve DNS settings');
};

$tests['CDN refuses direct backup loops and conflicting aliases']=function(): void {
    [$app,$api,$cfg]=context(['failure_threshold'=>1]);
    [$domain,$other]=$cfg['domains'];
    foreach ([$domain,$other,'https://backup.example.org'] as $invalid) {
        try {
            $app->configureCdnEmergency($domain,$invalid);
            throw new RuntimeException('invalid target accepted');
        } catch (FleetError) {}
    }
    $app->configureCdnEmergency($domain,'backup.example.org');
    $app->state['pool']=[];
    $now=time()+40;
    $red=array_fill_keys(LiveResult::PRIMARY,'down');
    $api->cdnEmergencyIps=['8.8.8.8'];
    cdnRound($api,$cfg,$now,$red);
    $app->tick($now);
    check(!$api->cdnTypeChanges,'an alias resolving to the failed origin must not be used');
    $api->dns[$domain][0]['type']='CNAME';
    $api->dns[$domain][0]['content']='foreign.example.org';
    $api->cdnEmergencyIps=['4.2.2.2'];
    cdnRound($api,$cfg,$now+120,$red);
    $app->tick($now+120);
    check(!$api->cdnTypeChanges,'an untracked alias must not be overwritten');
};

$tests['Live display colors come from the monitor summary, independently of pool policy']=function(): void {
    $now=time();
    $workers=LiveResult::FLOAT_NETWORKS;
    $fake=new FakeAPI();
    $fake->liveCreate(['source'=>'vless://test@9.9.9.9:2053?type=ws#color-fixture','checks'=>['upload','download'],'workers'=>$workers]);
    $job=$fake->jobs['job-1'];
    $active=['workers'=>$workers,'job_id'=>'job-1','created_at'=>$now,'ip'=>'9.9.9.9','tag'=>'color-fixture',
        'port'=>2053,'checks'=>['upload','download']];
    $job['results'][0]['checks'][1]['status']='weak';
    $job['results'][1]['summary']='weak';
    $job['results'][2]['summary']='down';
    $cdn=LiveResult::networkIndicators($job,$active,['upload','download'],$now,90);
    $float=LiveResult::floatingScan($job,$active,$now,90);
    check($cdn===$float['monitorNetworks'] && array_slice(array_values($cdn),0,3)===['green','yellow','red']
        && $float['networks']['mtn-mashhad']==='yellow',
        'display mapping should agree on the raw result and keep validation separate');
};
