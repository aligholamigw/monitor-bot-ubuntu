<?php
declare(strict_types=1);

final class FloatScanProvider extends FleetApi
{
    public array $steps=[];
    public array $floating=[];
    public bool $loseCreateResponse=false;
    public bool $lostBeforeCreate=false;

    public function inventory(): array
    {
        $f=$this->floating;
        $floats=$f ? [array_intersect_key($f,array_flip(['id','name','ip','server','blocked']))+['zone'=>'eu']] : [];
        return ['at'=>time(),'servers'=>[['id'=>7,'name'=>'test','ip'=>'1.1.1.1','zone'=>'eu','status'=>'running']],'floats'=>$floats];
    }

    public function record(array $node): array { return ['content'=>'1.1.1.1']; }
    public function checkUnused(string $ip): void { check($ip==='1.1.1.2','active IP can never enter the scan'); }
    public function ssh(array $node,array $server,?string $ip=null): bool { return true; }
    public function floatingLocations(): array {
        return [['name'=>'fsn1','network_zone'=>'eu'],['name'=>'ash','network_zone'=>'us']];
    }
    public function hc(string $path,?array $body=null): array {
        if ($path==='floating_ips' && $body!==null) {
            $this->steps[]='create';
            check($body['home_location']==='fsn1' && FleetFloatScan::isTemporary($body['name']),'wrong paid allocation');
            if ($this->lostBeforeCreate) { throw new FleetError('timeout'); }
            $this->floating=['name'=>$body['name'],'id'=>55,'ip'=>'1.1.1.2','type'=>'ipv4','server'=>null,
                'home_location'=>['name'=>'fsn1'],'blocked'=>false];
            if ($this->loseCreateResponse) { throw new FleetError('response lost'); }
            return ['floating_ip'=>$this->floating];
        }
        if (str_starts_with($path,'floating_ips?name=')) {
            return ['floating_ips'=>$this->floating?[$this->floating]:[]];
        }
        if ($path==='floating_ips/55') { return ['floating_ip'=>$this->floating]; }
        if ($path==='floating_ips/55/actions/assign') {
            $this->steps[]='assign';
            $this->floating['server']=$body['server'];
            return ['action'=>['status'=>'success']];
        }
        throw new RuntimeException('unexpected provider operation '.$path);
    }
    public function restoreFloating(array $node,array $server,array $ips): bool {
        check($this->floating['server']===$server['id'] && $ips===['1.1.1.2'],'attach before assignment');
        $this->steps[]='attach';
        return true;
    }
    public function retireFloat(int $id,bool $delete): void {
        check($id===55 && !$delete,'scan must preserve the allocation');
        $this->steps[]='unassign';
        $this->floating['server']=null;
    }
    public function persistFloating(array $node,array $server,array $assigned,array $remove): array {
        check($this->floating['server']===null && $remove===['1.1.1.2'],'cleanup before unassignment');
        $this->steps[]='cleanup';
        return ['present'=>[],'removed'=>$remove];
    }
    public function renameFloating(int $id,string $name): void {
        check($this->steps[count($this->steps)-1]==='cleanup' && $id===55 && str_starts_with($name,'Monitor-'),'early pool publication');
        $this->steps[]='rename';
        $this->floating['name']=$name;
    }
}

foreach (['green','red','unknown','lost-create','create-unconfirmed','wrong-location'] as $case) {
    $tests['floating scan '.$case]=function() use ($case): void {
        [$app,$live,$base,$dir]=liveContext();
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
        $scanner=new FleetFloatScan($db,$provider);
        $entries=FleetCatalog::parse('vless://fixture@relay.example.org:2053?type=ws&host=origin.example.org#Region','p1');
        $db->set('subscription:p1',$db->seal(['entries'=>$entries,'at'=>time()]));
        $now=time();
        $fresh=function(int $t) use ($db): void {
            $db->set('state:x',['at'=>$t,'ip'=>'1.1.1.1','signal'=>'healthy']);
            $db->set('feed:p1',['data'=>['now'=>$t,'sources'=>[['id'=>1,'enabled'=>true]],
                'configs'=>[['address'=>'relay.example.org','port'=>2053,'name'=>'Region','source_id'=>1,'enabled'=>true,'entry_ip'=>'1.1.1.1']]]]);
        };
        $advance=function(int $t) use ($fresh,$scanner): void { $fresh($t); $scanner->advance($t); };
        try {
            $fresh($now);
            if ($case==='wrong-location') {
                try { $scanner->start('x',array_key_first($entries),'ash',1,0,$now); }
                catch (FleetError) { check(!$provider->steps,'incompatible zone caused provider mutation'); return; }
                throw new RuntimeException('incompatible location allowed');
            }
            $scanner->start('x',array_key_first($entries),'fsn1',$case==='unknown'?2:1,0,$now);
            $advance($now);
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
            check($provider->steps===['create','assign','attach'],'incorrect provisioning sequence');
            $temporary=$provider->inventory();
            $temporary['floats'][0]['server']=null;
            check(!FleetEngine::pool($temporary,'mbscan-',[]),'unassigned temporary name is eligible');
            $scanLive=function(int $t,string $answer,int $jobNo) use ($live,$app,$advance,$fresh,$db): void {
                $fresh($t);
                check(FleetFloatScan::intent($db,$t)!==null,'live job unavailable');
                step($app,$live,$t);
                $job=&$live->jobs['job-'.$jobNo];
                check(str_contains($job['_source'],'@1.1.1.2:2053?type=ws&host=origin.example.org#'),'test changed more than address or tag');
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
                $advance($t+30);
            };
            $answer=match($case) {'red'=>'red','unknown'=>'unknown',default=>'green'};
            $scanLive($now+55,$answer,1);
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
                check(count(array_keys($provider->steps,'create',true))===1 && $scanner->view()['results'][0]['answer']==='green',
                    'retest created a new IP or did not publish');
            }
        } finally {
            foreach (glob($dir.'/diagnostics/*') ?: [] as $file) { unlink($file); }
            if (is_dir($dir.'/diagnostics')) { rmdir($dir.'/diagnostics'); }
        }
    };
}
