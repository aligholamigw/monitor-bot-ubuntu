<?php
declare(strict_types=1);

class ReviewApi extends FleetApi {
    public array $changes=[];
    public bool $used=false;
    public string $dns='1.1.1.1';
    public array $removed=[];
    public function inventory(): array {
        $inv=['at'=>time(),'servers'=>[['id'=>7,'name'=>'test','zone'=>'eu','ip'=>'1.1.1.1','status'=>'running']],
              'floats'=>[['id'=>42,'ip'=>'1.1.1.2','name'=>'Monitor-2','zone'=>'eu','server'=>7,'blocked'=>false]]];
        if ($this->changes===[false]) { $inv['floats'][0]['server']=null; }
        if ($this->changes===[false,true]) { $inv['floats']=[]; }
        return $inv;
    }
    public function restoreFloating(array $n,array $s,array $ips): bool { return true; }
    public function ssh(array $n,array $s,?string $ip=null): bool { return true; }
    public function record(array $n): array { return ['content'=>$this->dns]; }
    public function persistFloating(array $n,array $server,array $assigned,array $remove): array {
        $this->removed=$remove;
        return ['present'=>$assigned,'removed'=>$remove];
    }
    public function hc(string $path,?array $body=null): array {
        return ['floating_ip'=>$this->inventory()['floats'][0]+['protection'=>['delete'=>false]]];
    }
    public function checkUnused(string $ip): void { ensureFleet(!$this->used,'still in DNS'); }
    public function retireFloat(int $id,bool $delete): void {
        check($id===42,'wrong floating id');
        if ($delete) { check($this->changes===[false] && $this->removed===['1.1.1.2'],'delete requires completed unassign and cleanup'); }
        $this->changes[]=$delete;
    }
}

foreach (['green','red','mixed','quota','stale','inuse','audit','changed','missing','manual-delete','manual-active'] as $case) {
    $tests['floating lifecycle '.$case]=function() use ($case): void {
        [$a,$live,$base,$dir]=liveContext();
        $now=time();
        $a->config['data_dir']=$dir;
        $a->config['fleet_key']=$dir.'/fleet.key';
        file_put_contents($a->config['fleet_key'],random_bytes(32));
        $db=new FleetStore($a->config);
        $cfg=$db->settings();
        $cfg['nodes']['x']=['name'=>'test','serverId'=>7,'user'=>'root','hostKey'=>'pin','mode'=>'live',
            'dns'=>'relay.example.org','hosts'=>['p1:relay.example.org']];
        $db->saveSettings($cfg);
        $api=new ReviewApi($db->settings(),$a->config);
        $flow=new FleetReview($db,$api);
        $db->set('inventory',$api->inventory());
        $db->set('used',['1.1.1.2'=>'x']);
        $db->set('retired:1.1.1.2',['id'=>'x','sid'=>7,'dns'=>'relay.example.org','at'=>$now-3599]);
        $feed=['sources'=>[['id'=>3,'enabled'=>true]],'configs'=>[['address'=>'relay.example.org','name'=>'Region',
            'source_id'=>3,'port'=>2053,'enabled'=>true,'entry_ip'=>'1.1.1.1']]];
        $body='vless://test-secret@relay.example.org:2053?type=ws&host=origin.example.org#Region';
        $entries=FleetCatalog::parse(base64_encode($body),'p1');
        $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>$now,'url'=>'private-url']));
        $db->set('feed:p1',['data'=>$feed+['now'=>$now]]);
        $db->db->exec("CREATE TABLE inventory_hosts (id TEXT PRIMARY KEY); INSERT INTO inventory_hosts VALUES ('a')");
        $catalog=new FleetCatalog($db);
        $settings=['node'=>'x','entry'=>array_key_first($entries),'policy'=>$case==='audit'?'audit':'delete','confirm'=>true];
        if ($case==='green') {
            $catalog->bind(['id'=>'a','name'=>'card','ip'=>'1.1.1.1','host_key'=>'pin'],$settings);
        } else {
            $catalog->profile('x',$settings);
        }
        $db->set('subscription:p2',$db->seal(['entries'=>null]));
        $feed['configs'][]=['source_id'=>3,'enabled'=>true,'address'=>['invalid'],'port'=>2053];
        $run=function($t) use ($db,$flow,$feed) {
            $db->set('feed:p1',['data'=>$feed+['now'=>$t]]);
            $db->set('state:x',['at'=>$t,'ip'=>'1.1.1.1','signal'=>'healthy']);
            $flow->maintain($t);
        };
        $run($now);
        if (str_starts_with($case,'manual-')) {
            if ($case==='manual-active') {
                $api->dns='1.1.1.2';
                try { $flow->manualDelete('x',42,'1.1.1.2'); throw new RuntimeException('Active IP accepted'); }
                catch (FleetError) { check(!$api->changes,'active IP reached provider mutation'); }
            } else {
                $flow->manualDelete('x',42,'1.1.1.2');
                check($api->changes===[false],'manual action did not begin with unassign');
                $run($now+11);
                check($api->changes===[false,true],'manual action did not confirm unassign before delete');
                $run($now+23);
                $archive=$db->sql('SELECT ip,source,detected_at,deleted_at FROM float_filter_history')->fetch();
                check($archive && $archive['ip']==='1.1.1.2' && $archive['source']==='manual' &&
                    $archive['detected_at']>0 && $archive['deleted_at']>=$archive['detected_at'],'manual evidence not preserved');
            }
            foreach (glob($dir.'/diagnostics/*') as $file) { unlink($file); }
            rmdir($dir.'/diagnostics');
            return;
        }
        check(!FleetReview::intent($db,$now),'early test');
        $visible=json_encode($catalog->view());
        check(str_contains($visible,'Region') && !str_contains($visible,'test-secret') && !str_contains($visible,'private-url'),'catalog leaked');
        check($catalog->view()['subscriptions']['p2']['error']!=='','invalid cached subscription blocked repair UI');
        $pool=$a->state['pool'];
        if ($case==='quota') { $live->liveMode='429'; }
        if ($case==='missing') { $live->liveOverrides=['workers'=>[4=>['online'=>false]]]; }
        foreach ($case==='red'?[2,200]:[2] as $i=>$delta) {
            $t=$now+$delta;
            $run($t);
            check((bool)FleetReview::intent($db,$t),'no scheduled intent');
            step($a,$live,$t);
            if (!in_array($case,['quota','missing'],true)) {
                $job=&$live->jobs['job-'.($i+1)];
                check(str_contains($job['_source'],'@1.1.1.2:2053?type=ws&host=origin.example.org#'),'wrong template');
                if ($case==='red' || $case==='mixed') {
                    foreach ($job['results'] as &$r) {
                        if (in_array($r['worker_id'],LiveResult::PRIMARY,true) || $case==='mixed') {
                            $r['summary']='down'; $r['checks'][0]['status']='down';
                        }
                    }
                    unset($r);
                }
                if ($case==='stale') { $job['results'][0]['config']['name']='wrong'; }
                step($a,$live,$t+10);
            }
            if ($case==='changed') { $api->dns='1.1.1.2'; }
            if ($case==='inuse') { $api->used=true; }
            $run($t+12);
            check($a->state['pool']===$pool && !$live->patches,'CDN modified');
            if ($case==='red' && !$i) { check(!$api->changes,'removed on first red'); }
        }
        $expected=match($case){ 'green','red'=>[false],default=>[] };
        check($api->changes===$expected,'wrong mutation '.json_encode($db->get('reviews')));
        $run($t+28);
        if ($case==='red') {
            $expected=[false,true];
            check(isset($db->get('used')['1.1.1.2']),'released address entered pool before deletion confirmation');
            $run($t+44);
            $archive=$db->sql('SELECT * FROM float_filter_history')->fetch();
            check($archive && $archive['ip']==='1.1.1.2' && $archive['source']==='live' &&
                $archive['deleted_at']>=$archive['detected_at'],'live evidence and deletion missing from archive');
        }
        check($api->changes===$expected && (bool)$api->removed===(bool)$expected,'cleanup or duplicate mutation');
        check(isset($db->get('used')['1.1.1.2'])===!$expected,'incorrect quarantine');
        foreach (glob($dir.'/diagnostics/*') as $file) { unlink($file); }
        rmdir($dir.'/diagnostics');
    };
}
