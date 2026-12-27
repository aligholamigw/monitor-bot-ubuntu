<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/app.php';

class DemoApi extends FleetApi {
    public int $owner=0, $reloads=0, $patches=0, $assigns=0, $tick=0, $restarts=0;
    public float $traffic=10;
    public string $ip='1.1.1.1';
    public bool $breakSSH=false, $ambiguous=false, $missing=false, $edgeOffline=false, $wrongOwner=false;
    public array $steps=[];
    public function inventory(): array {
        return ['servers'=>[['name'=>'test','id'=>77,'status'=>'running','zone'=>'eu-central','ip'=>'1.0.0.1']],
            'floats'=>[
                ['ip'=>'1.1.1.1','id'=>100,'name'=>'Monitor-1','server'=>$this->wrongOwner?88:77,'blocked'=>false,'zone'=>'eu-central'],
                ['ip'=>'1.1.1.2','id'=>101,'name'=>'Other-1','server'=>null,'blocked'=>false,'zone'=>'eu-central'],
                ['ip'=>'1.1.1.3','id'=>102,'name'=>'Monitor-2','server'=>null,'blocked'=>true,'zone'=>'eu-central'],
                ['ip'=>'1.1.1.4','id'=>103,'name'=>'Monitor-3','server'=>$this->owner?:null,'blocked'=>false,'zone'=>'eu-central'],
                ['ip'=>'1.1.1.5','id'=>104,'name'=>'Monitor-10','server'=>null,'blocked'=>false,'zone'=>'us-west']
            ]];
    }
    public function hc(string $path,?array $body=null): array {
        if ($path==='floating_ips/103/actions/assign') {
            $this->owner=$body['server']; $this->assigns++; $this->steps[]='assign';
            return ['action'=>['id'=>1,'status'=>'success']];
        }
        if ($path!=='floating_ips/103') { throw new Exception('unexpected API '.$path); }
        return ['floating_ip'=>$this->inventory()['floats'][3]];
    }
    public function ssh(array $n,array $s,?string $ip=null): bool {
        $this->steps[]=$ip?'add':'check';
        if ($ip && $this->breakSSH) { throw new FleetError('mock SSH'); }
        if ($ip==='1.1.1.1') {
            if (!$this->missing) { return false; }
            $this->missing=false;
            return true;
        }
        return $ip!==null;
    }
    public function record(array $n): array { return ['id'=>'abc','content'=>$this->ip]; }
    public function restartHaproxy(array $n,array $s): void {
        $this->restarts++;
        if ($this->breakSSH) { throw new FleetError('mock restart error'); }
    }
    public function patch(array $n,string $id,string $ip): void {
        $this->patches++; $this->ip=$ip; $this->steps[]='patch';
        if ($this->ambiguous) { throw new FleetError('mock timeout'); }
    }
    public function edge(array $n,bool $reload=false): array {
        if ($reload) { $this->reloads++; return []; }
        if ($this->edgeOffline) { throw new FleetError('edge offline'); }
        return ['base'=>100,'mbps'=>$this->traffic,'stamp'=>(string)++$this->tick];
    }
}
function sample(int $t,array $status=['down','blocked','down','weak','ok']): array {
    $p=['sources'=>[['id'=>'s','enabled'=>true]],'configs'=>[['id'=>1,'enabled'=>true,'source_id'=>'s','entry_ip'=>'1.1.1.1','address'=>'a.example.com']]];
    foreach (FleetEngine::WORKERS as $i=>$w) {
        $p['workers'][]=['id'=>$w,'online'=>true,'last_seen'=>$t];
        $p['latest']['s:1'][$w]=['ts'=>$t,'status'=>$status[$i]];
    }
    return ['p1'=>$p];
}
function checkFleet(bool $ok,string $note): void {
    static $count=0;
    if (!$ok) { throw new Exception('FAIL '.$note); }
    echo 'PASS '.(++$count).' '.$note.PHP_EOL;
}
$dir=sys_get_temp_dir().'/fleet-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
file_put_contents($dir.'/fleet.key',random_bytes(32));
$base=['data_dir'=>$dir,'fleet_key'=>$dir.'/fleet.key'];
$db=new FleetStore($base);
$c=$db->settings(); $c['hetzner']='sample-secret';
$node=FleetPanel::node(['hosts'=>['p1:a.example.com'],'dns'=>'a.example.com','zone'=>'example.com','name'=>'test',
    'auth'=>'key','port'=>22,'user'=>'root','iface'=>'eth0','mode'=>'live','serverId'=>77,'threshold'=>2,'drop'=>50,'reloads'=>1,'hostKey'=>'ssh-ed25519 test']);
$now=time(); $node['floor']=$now-900;
$c['nodes']['demo']=$node;
$db->saveSettings($c);
checkFleet(!str_contains($db->get('settings'),'sample-secret') && $db->settings()['hetzner']==='sample-secret','encrypted settings roundtrip');
checkFleet(!str_contains(json_encode(FleetStore::visible($c)),'sample-secret'),'masked response');
$sig=FleetEngine::signal($node,sample($now),$now);
checkFleet($sig['signal']==='pattern','three red and two non-red');
$st=[]; FleetEngine::countRound($st,$sig,0); FleetEngine::countRound($st,$sig,0);
checkFleet($st['streak']===1,'same timestamps never count twice');
$partial=$sig; $partial['times'][array_key_first($partial['times'])]++;
FleetEngine::countRound($st,$partial,0);
checkFleet($st['streak']===1,'partial update cannot advance');
checkFleet(FleetEngine::signal($node,sample($now-301),$now)['signal']==='missing','old samples');
checkFleet(FleetEngine::signal($node,sample($now,array_fill(0,5,'down')),$now)['signal']==='outage','full outage classification');
checkFleet(FleetEngine::signal($node,sample($now,['down','ok','down','ok','ok']),$now)['signal']==='mixed','two red fail closed');
$both=$node; $both['hosts'][]='p2:a.example.com';
checkFleet(FleetEngine::signal($both,sample($now),$now)['signal']==='missing','second panel required');
$feeds=sample($now); $feeds['p2']=$feeds['p1']; $feeds['p2']['configs'][0]['entry_ip']='8.8.8.8';
checkFleet(FleetEngine::signal($both,$feeds,$now)['signal']==='missing','inconsistent entry IP');
foreach (['normal','ssh','timeout','outage','changed','observe','edge','recover','paused'] as $case) {
    foreach (['used','state:demo','job:demo'] as $key) { $db->set($key,[]); }
    $n=$node;
    if (in_array($case,['edge','recover'])) { $n['edge']=true; }
    if (in_array($case,['observe','paused'])) { $n['mode']=$case; }
    $c['nodes']['demo']=$n;
    $api=new DemoApi($c,$base);
    $engine=new FleetEngine($db,$api);
    $api->breakSSH=$case==='ssh'; $api->ambiguous=$case==='timeout';
    if ($case==='changed') { $api->ip='1.0.0.2'; }
    foreach([$now-215,$now-205,$now-105,$now-15,$now-5] as $i=>$t) {
        $feed=sample($t);
        if ($case==='outage') { $feed=sample($t,array_fill(0,5,'down')); }
        if ($case==='recover' && $i>1) { $api->traffic=85; }
        $engine->tick($feed,$t);
    }
    if ($case==='normal' || $case==='edge') {
        checkFleet($api->steps===['check','assign','add','patch'] && $api->ip==='1.1.1.4',$case.' ordered, single rotation');
        checkFleet($api->reloads===(int)$n['edge'],$case.' reload count');
        checkFleet(!$db->get('job:demo') && isset($db->get('used')['1.1.1.1']),'retire old IP and finish');
    } elseif (in_array($case,['ssh','timeout'])) {
        $job=$db->get('job:demo'); $st=$db->get('state:demo');
        checkFleet($job && $api->assigns===1 && $api->patches===(int)($case==='timeout'),$case.' uncertain action held');
        $api->breakSSH=false; $engine->complete('demo',$n,$st,$job);
        checkFleet($api->assigns===1 && $api->patches===1 && !$db->get('job:demo'),$case.' reconcile same IP');
    } else { checkFleet($api->assigns===0 && $api->patches===0,$case.' prevents writes'); }
}
foreach([0,1,2,3,4] as $days) {
    $db->sql('INSERT INTO events(at,node,kind,msg,sent) VALUES(?,?,?,?,1)',[$now-$days*86400,'risk','filter','test']);
}
checkFleet(is_int($db->report(7,'risk')['peak']) && $db->report(2,'risk')['peak']===null,'history and minimum data');
$ui=new FleetPanel($db);
$ui->run('pause',['id'=>'demo','revision'=>1]);
checkFleet($db->settings()['nodes']['demo']['mode']==='paused','pause preserves opt-in');
$blocked=false;
try { $ui->run('resume',['id'=>'demo','revision'=>1]); } catch(FleetError) { $blocked=true; }
checkFleet($blocked,'stale resume action denied');
$ui->run('resume',['id'=>'demo','revision'=>2]);
checkFleet($db->settings()['nodes']['demo']['mode']==='live','resume confirmed paused server');
$ui->run('connections',['revision'=>3,'prefix'=>'Monitor-','zones'=>[['domain'=>'example.com','id'=>'','token'=>'']]]);
checkFleet($db->settings()['nodes']['demo']['mode']==='observe','global credential change invalidates real mode');
$n=$node; $n['edge']=true; $n['reloads']=2;
$c['nodes']['demo']=$n; $api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
$db->set('state:demo',[]);
foreach(range(0,42) as $step) {
    $t=$now-420+$step*10;
    $engine->tick(sample($t,array_fill(0,5,'down')),$t);
}
checkFleet($api->reloads===2 && !$api->assigns,'two reload limit and full outage never changes DNS');
$n['threshold']=4;
$c['nodes']['demo']=$n;
$db->set('state:demo',[]); $db->set('used',[]);
$api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
foreach(range(0,24) as $step) {
    $t=$now-240+$step*10;
    $engine->tick(sample($t),$t);
}
checkFleet($api->reloads===2 && !$api->assigns,'wait after second reload even when red threshold reached');
foreach (['reboot','present','dns','owner','observe','paused','pending','offline','ssh','stale','partial'] as $case) {
    $n=$node;
    $n['threshold']=4;
    $n['edge']=in_array($case,['offline','reboot'],true);
    if ($case==='observe' || $case==='paused') { $n['mode']=$case; }
    $c['nodes']['demo']=$n;
    $db->set('state:demo',[]); $db->set('used',[]);
    $db->set('job:demo',$case==='pending'?['stage'=>'assign']:[]);
    $api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
    $api->missing=$case!=='present';
    $api->edgeOffline=$case==='offline';
    $api->wrongOwner=$case==='owner';
    $api->breakSSH=$case==='ssh';
    if ($case==='dns') { $api->ip='8.8.8.8'; }
    $feed=sample($case==='stale'?$now-310:$now,array_fill(0,5,'down'));
    if ($case==='partial') { unset($feed['p1']['latest']['s:1']['rightel']); }
    $engine->tick($feed,$now);
    $st=$db->get('state:demo');
    $added=in_array($case,['reboot','offline'],true);
    checkFleet(!empty($st['ipCheck']['added'])===$added && (!$added || $st['grace']===$now+180),'first round repair '.$case);
    $engine->tick($feed,$now+10);
    $engine->tick($feed,$now+60);
    $expected=in_array($case,['reboot','offline','present'],true)?1:($case==='ssh'?2:0);
    checkFleet(count($api->steps)===$expected && !$api->assigns && !$api->patches && !$api->reloads && !$db->get('used'),'isolation and repeat safety '.$case);
}
unset($ui);
$n=$node;
$n['edge']=true;
$api=new DemoApi($c,$base);
$engine=new FleetEngine($db,$api);
$db->set('state:demo',['streak'=>4]);
$engine->manualRestart('demo',$n);
$blocked=false;
try { $engine->manualRestart('demo',$n); } catch(FleetError) { $blocked=true; }
$state=$db->get('state:demo');
checkFleet($blocked && $api->restarts===1 && $api->reloads===0 && $state['streak']===0 && $state['grace']>=time()+179,
    'manual restart is separate from reload and resets evidence with cooldown');
$db->set('job:demo',['stage'=>'ssh']); $db->set('state:demo',[]);
$blocked=false;
try { $engine->manualRestart('demo',$n); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && $api->restarts===1,'manual restart blocked during IP operation');
$db->set('job:demo',[]); $api->breakSSH=true;
$failed=false;
try { $engine->manualRestart('demo',$n); } catch(FleetError) { $failed=true; }
$trace='';
foreach (glob($dir.'/diagnostics/*.jsonl') as $file) { $trace.=file_get_contents($file); }
checkFleet($failed && $api->restarts===2 && str_contains($trace,'"kind":"restart-error"') && str_contains($trace,'"event":"fleet.round"')
    && !str_contains($trace,'sample-secret'),'restart failure and monitor rounds logged without exposing fixture secret');
unset($db,$engine);
foreach(glob($dir.'/diagnostics/*') as $file) { unlink($file); }
rmdir($dir.'/diagnostics');
foreach(glob($dir.'/*') as $file) { unlink($file); }
rmdir($dir);
