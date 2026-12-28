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

foreach (['green','red','unknown','lost-create','create-unconfirmed','wrong-location','target-with-red','capacity'] as $case) {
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
        $advance=function(int $t) use ($fresh,$scanner): void { $fresh($t); $scanner->advance($t); };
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
            $goal=$case==='unknown'?2:1;
            $scanner->start('x',array_key_first($entries),'fsn1',$goal,0,$now,$case==='target-with-red'?3:$goal);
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
            $answer=match($case) {'red','target-with-red'=>'red','unknown'=>'unknown',default=>'green'};
            $scanLive($now+55,$answer,1);
            if ($case==='target-with-red') {
                check(count($provider->floating)===1 && !in_array('delete',$provider->steps,true)
                    && !in_array('rename',$provider->steps,true),'IP was deleted or published before the healthy goal');
                foreach ([85,93,101,109] as $delay) { $advance($now+$delay); }
                $scanLive($now+125,'green',2,'1.1.1.3');
                check(!in_array('delete',$provider->steps,true) && !in_array('rename',$provider->steps,true),'batch finalized early');
                $drain($now+125);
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
