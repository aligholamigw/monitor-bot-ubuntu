<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/app.php';

class DemoApi extends FleetApi {
    public int $owner=0, $reloads=0, $patches=0, $assigns=0, $tick=0, $restarts=0;
    public float $traffic=10;
    public string $ip='1.1.1.1';
    public bool $breakSSH=false, $ambiguous=false, $missing=false, $edgeOffline=false, $wrongOwner=false;
    public array $steps=[];
    public array $restored=[];
    public string $boot='aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    public int $reboots=0;
    public bool $lostRebootResponse=false;
    public array $health=['service'=>'active','mem_available_pct'=>30,'load_per_cpu'=>0.3];
    public array $persisted=[];
    public array $pg=['address'=>'1.0.0.1','status'=>'connected'];
    public int $pgReconnects=0, $pgRestarts=0, $pgSwaps=0;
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
    public function restoreFloating(array $n,array $s,array $ips): bool {
        $this->restored=$ips;
        return $ips ? $this->ssh($n,$s,$ips[0]) : false;
    }
    public function bootId(array $n,array $s): string { return $this->boot; }
    public function localBootId(): string { return 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb'; }
    public function rebootServer(array $s): array {
        $this->reboots++;
        if ($this->lostRebootResponse) { throw new FleetError('mock request timeout'); }
        return ['id'=>11,'status'=>'running'];
    }
    public function haproxyHealth(array $n,array $server): array { return $this->health; }
    public function persistFloating(array $n,array $server,array $assigned,array $remove): array {
        $this->persisted=['assigned'=>$assigned,'remove'=>$remove];
        return ['removed'=>$remove,'present'=>$assigned];
    }
    public ?string $restartIp=null;
    public function restartHaproxy(array $n,array $s,?string $requiredIp=null): void {
        $this->restarts++;
        $this->restartIp=$requiredIp;
        if ($this->breakSSH) { throw new FleetError('mock restart error'); }
    }
    public function patch(array $n,string $id,string $ip): void {
        $this->patches++; $this->ip=$ip; $this->steps[]='patch';
        if ($this->ambiguous) { throw new FleetError('mock timeout'); }
    }
    public function edge(array $n,bool $reload=false): array {
        if ($reload) { $this->reloads++; return []; }
        if ($this->edgeOffline) { throw new FleetError('edge offline'); }
        return ['base'=>100,'mbps'=>$this->traffic,'stamp'=>(string)++$this->tick,'download_mbs'=>2.0,'upload_mbs'=>3.0];
    }
    public function pasarGuardNode(array $n): array { return $this->pg; }
    public function pasarGuardReconnect(array $n): void { $this->pgReconnects++; }
    public function restartPasarGuardNode(array $host,array $server,string $target): void { $this->pgRestarts++; }
    public function preparePasarGuardSwap(array $host,array $server): string { $this->pgSwaps++; return 'managed_swap'; }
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
$partial=$sig; $partial['votes']['mci-thr']['ts']+=2;
FleetEngine::countRound($st,$partial,0);
checkFleet($st['streak']===1,'partial update cannot advance');
checkFleet(FleetEngine::signal($node,sample($now-301),$now)['signal']==='missing','old samples');
checkFleet(FleetEngine::signal($node,sample($now,array_fill(0,5,'down')),$now)['signal']==='outage','full outage classification');
checkFleet(FleetEngine::signal($node,sample($now,['down','ok','down','ok','ok']),$now)['signal']==='mixed','two red fail closed');
$both=$node; $both['hosts'][]='p2:a.example.com';
checkFleet(FleetEngine::signal($both,sample($now),$now)['signal']==='missing','second panel required');
$feeds=sample($now); $feeds['p2']=$feeds['p1']; $feeds['p2']['configs'][0]['entry_ip']='8.8.8.8';
checkFleet(FleetEngine::signal($both,$feeds,$now)['signal']==='missing','inconsistent entry IP');
$alias=$node; $alias['hosts'][]='p1:b.example.com'; $alias['hosts'][]='p2:c.example.com';
$group=sample($now,['red','red','red','ok','weak']);
$group['p1']['configs'][]=['id'=>2,'enabled'=>true,'source_id'=>'s','entry_ip'=>'1.1.1.1','address'=>'b.example.com'];
$group['p1']['latest']['s:1']=$group['p1']['latest']['s:2']=sample($now,['down','blocked','down','down','weak'])['p1']['latest']['s:1'];
checkFleet(FleetEngine::signal($alias,$group,$now)['signal']==='pattern','majority of aliases permits one MTN red with working control network');
$group['p1']['latest']['s:1']['mtn-asiatech']['status']='down';
$group['p1']['latest']['s:2']['mtn-asiatech']['status']='down';
checkFleet(FleetEngine::signal($alias,$group,$now)['signal']==='outage_suspect','partial alias outage may repair IPs but cannot authorize a reboot');
$evidence=[];
foreach ([$now-240,$now-120,$now] as $i=>$t) {
    $f=sample($t,['down','blocked','down','weak','ok']);
    if ($i===1) { unset($f['p1']['latest']['s:1']['rightel']); }
    $f['p1']['latest']['s:1']['mtn-asiatech']['ts']=$t-170;
    $s=FleetEngine::signal($node,$f,$t);
    FleetEngine::countRound($evidence,$s,0);
}
checkFleet($evidence['streak']===3 && $evidence['signal']==='pattern','missing worker does not wipe independent red streaks');
foreach (['normal','primary','ssh','timeout','outage','changed','observe','edge','edge-offline','paused'] as $case) {
    foreach (['used','state:demo','job:demo'] as $key) { $db->set($key,[]); }
    $n=$node;
    if (in_array($case,['edge','edge-offline'])) { $n['edge']=true; }
    if (in_array($case,['observe','paused'])) { $n['mode']=$case; }
    $c['nodes']['demo']=$n;
    $api=new DemoApi($c,$base);
    $engine=new FleetEngine($db,$api);
    $api->breakSSH=$case==='ssh'; $api->ambiguous=$case==='timeout';
    $api->edgeOffline=$case==='edge-offline';
    if ($case==='changed') { $api->ip='1.0.0.2'; }
    if ($case==='primary') { $api->ip='1.0.0.1'; }
    foreach([$now-215,$now-205,$now-105,$now-15,$now-5] as $i=>$t) {
        $feed=sample($t);
        if ($case==='outage') { $feed=sample($t,array_fill(0,5,'down')); }
        if ($case==='primary') { $feed['p1']['configs'][0]['entry_ip']='1.0.0.1'; }
        $engine->tick($feed,$t);
    }
    if (in_array($case,['normal','primary','edge','edge-offline'],true)) {
        $expected=in_array($case,['edge','edge-offline'],true)?['check','check','assign','add','patch']:['check','assign','add','patch'];
        checkFleet($api->steps===$expected && $api->ip==='1.1.1.4',$case.' ordered, single rotation');
        checkFleet($api->reloads===(int)$n['edge'],$case.' reload early only on HAProxy');
        checkFleet(!$db->get('job:demo') && isset($db->get('used')['1.1.1.4']),'reserve IP and finish');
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
    $engine->tick(sample($t,array_fill(0,5,'ok')),$t);
}
checkFleet($api->reloads===2 && !$api->assigns,'early reload plus one configured retry for a persistent traffic drop');
$n['threshold']=4;
$c['nodes']['demo']=$n;
$db->set('state:demo',[]); $db->set('used',[]);
$api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
$api->traffic=100;
foreach(range(0,24) as $step) {
    $t=$now-240+$step*10;
    $engine->tick(sample($t),$t);
}
checkFleet($api->reloads===1 && $api->assigns===1,'fresh selective network failures after early reload can rotate');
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
    $added=in_array($case,['reboot','offline','dns'],true);
    checkFleet(!empty($st['ipCheck']['added'])===$added && (!$added || $st['grace']===$now+60),'first round repair '.$case);
    $engine->tick($feed,$now+10);
    $engine->tick($feed,$now+60);
    $expected=in_array($case,['reboot','offline','present','dns'],true)?1:($case==='ssh'?2:0);
    checkFleet(count($api->steps)===$expected && !$api->assigns && !$api->patches && $api->reloads===(int)$n['edge']
        && !$db->get('used'),'isolation and repeat safety '.$case);
}
unset($ui);
$n=$node; $n['edge']=true; $n['rebootOnOutage']=true;
$api=new DemoApi($c,$base);
$c['nodes']['demo']=$n;
$api->cfg=$c;
$engine=new FleetEngine($db,$api);
foreach (['state:demo','job:demo','reboot:demo'] as $name) { $db->set($name,[]); }
$api->owner=77;
$out=array_fill(0,5,'down');
$engine->tick(sample($now-160,$out),$now-160);
$engine->tick(sample($now-160,$out),$now-100);
checkFleet($api->reloads===1 && $api->reboots===0,'five-red outage reloads once without reboot from repeated feed');
$api->lostRebootResponse=true;
$engine->tick(sample($now-85,$out),$now-85);
checkFleet($api->reboots===1 && $db->get('reboot:demo') && !$api->patches,'reboot intent survives lost POST response');
$engine->tick(sample($now-60,$out),$now-60);
checkFleet($api->reboots===1 && $db->get('reboot:demo'),'old boot identity does not clear restore job');
$api->boot='cccccccc-cccc-cccc-cccc-cccccccccccc'; $api->missing=true;
$engine->tick(sample($now-60,$out),$now-40);
checkFleet($api->reboots===1 && !$db->get('reboot:demo') && $api->restored===['1.1.1.1','1.1.1.4'] && !$api->patches && !$api->assigns,
    'restores both old and new owned addresses without changing DNS');
$n['user']='root';
$c['nodes']['demo']=$n;
$api=new DemoApi($c,$base);
$engine=new FleetEngine($db,$api);
foreach (['state:demo','job:demo','reboot:demo','floats:demo'] as $key) { $db->set($key,[]); }
$broad=sample($now-50,['down','blocked','down','down','weak']);
checkFleet(FleetEngine::signal($n,$broad,$now-50)['signal']==='degraded','shared MTN degradation enters recovery branch');
$api->health=['service'=>'failed','mem_available_pct'=>2,'load_per_cpu'=>3];
$engine->tick($broad,$now-50);
checkFleet($api->restarts===1 && $api->reboots===0 && !$api->assigns,'confirmed local failure restarts HAProxy before reboot');
$engine->tick($broad,$now-35);
checkFleet($api->reboots===0,'single post-restart local failure cannot reboot');
$engine->tick($broad,$now-25);
$job=$db->get('reboot:demo');
checkFleet($api->reboots===1 && $job['next']===$now-20 && !$api->patches,'two new local observations can escalate before monitor refresh');
$api->boot='dddddddd-dddd-dddd-dddd-dddddddddddd';
$api->owner=77;
$engine->watchReboots($now-20);
checkFleet($api->restored===['1.1.1.1','1.1.1.4'] && !$db->get('reboot:demo'),'five-second watcher checks changed boot and restores addresses');
$engine->maintainFloating($now);
checkFleet($api->persisted['assigned']===['1.1.1.1','1.1.1.4'] && !$api->persisted['remove'],'persistent boot plan contains all assigned addresses');
$api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
$db->set('state:demo',[]);
$db->sql('DELETE FROM metrics');
foreach (range(1,60) as $i) {
    $db->sql('INSERT INTO metrics VALUES(?,?,?,?)',[$now-90-$i*8,'demo',100,100]);
}
$broad=['down','blocked','down','down','weak'];
$engine->tick(sample($now-90,array_fill(0,5,'ok')),$now-90);
$engine->tick(sample($now-80,$broad),$now-80);
$engine->tick(sample($now-70,$broad),$now-70);
$engine->tick(sample($now-60,$broad),$now-60);
$engine->tick(sample($now-42,$broad),$now-42);
checkFleet($api->reboots===1,'fresh broad degradation and persistent corroborating traffic drop can escalate');
$db->set('reboot:demo',[]);

$n['pgUrl']='https://panel.example.com'; $n['pgToken']='sample-pg-secret'; $n['pgNodeId']=42;
$n['pgNodeName']='backend'; $n['pgHost']='demo'; $n['pgTarget']='systemd:pg-node.service';
$c['nodes']['demo']=$n;
$api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
$api->traffic=110;
$db->set('state:demo',[]); $db->set('pg:demo',[]);
$amber=['down','blocked','down','weak','weak'];
$engine->tick(sample($now,$amber),$now);
checkFleet($api->reloads===1 && !$api->assigns && ($db->get('pg:demo')['job']['reason']??'')==='three_red_two_amber_stable_traffic',
    'stable ten-minute traffic plus both amber networks queues node recovery');
$engine->maintainPasarGuard($now);
$engine->maintainPasarGuard($now+5);
checkFleet($api->pgReconnects===1 && !$api->pgRestarts && $db->get('pg:demo')['last']['result']==='reconnected',
    'acknowledged reconnect and connected status complete recovery without SSH restart');
checkFleet(!str_contains(json_encode(FleetStore::visible($c)),'sample-pg-secret'),'PasarGuard token is masked');

$db->set('pg:demo',[]); $db->set('state:demo',[]);
$api->pg['status']='disconnected';
$engine->tick(sample($now,$amber),$now);
$engine->maintainPasarGuard($now);
$engine->maintainPasarGuard($now+25);
checkFleet($api->pgRestarts===1 && !$api->reboots,'reconnect timeout restarts verified exact node service only');
$api->pg['status']='connected';
$engine->maintainPasarGuard($now+30);
checkFleet(($db->get('pg:demo')['last']['result']??'')==='restarted','panel verifies node connection after fallback');

$db->set('pg:demo',[]); $db->set('state:demo',[]);
$api->pg=['address'=>'8.8.8.8','status'=>'disconnected'];
$engine->tick(sample($now,$amber),$now);
$engine->maintainPasarGuard($now);
$engine->maintainPasarGuard($now+25);
checkFleet($api->pgRestarts===1 && $db->get('pg:demo')['last']['result']==='failed','mismatching node host cannot be restarted');

$n['pgSwap']=true; $c['nodes']['demo']=$n;
$api=new DemoApi($c,$base); $engine=new FleetEngine($db,$api);
$engine->maintainPasarGuard($now);
$engine->maintainPasarGuard($now+5);
checkFleet($api->pgSwaps===1 && $db->get('pg:demo')['swap']['result']==='managed_swap','successful swap check is deduplicated');
$n['pgNight']=15; $n['pgAfternoon']=true; $c['nodes']['demo']=$n;
$api->cfg=$c;
$night=(new DateTimeImmutable('tomorrow 03:15:00',new DateTimeZone('Asia/Tehran')))->getTimestamp();
$engine->maintainPasarGuard($night);
checkFleet($db->get('pg:demo')['job']['reason']==='scheduled_night','night maintenance runs in Tehran schedule');
$engine->maintainPasarGuard($night+5);
$engine->maintainPasarGuard($night+10);
$engine->maintainPasarGuard($night+11*60+100);
checkFleet($api->pgReconnects===1 && empty($db->get('pg:demo')['job']),'night maintenance is not repeated');
$db->set('pg:demo',[]);

$original=['managed'=>['1.1.1.1','1.1.1.2','8.8.8.8','9.9.9.9'],'missing'=>[]];
$plan=FleetEngine::floatingReconciliation(['1.1.1.1'],['1.1.1.1','9.9.9.9'],$original,['8.8.8.8'],true,$now);
checkFleet(!$plan['remove'] && isset($plan['missing']['1.1.1.2']),'first trusted absence cannot remove an address');
$plan=FleetEngine::floatingReconciliation(['1.1.1.1'],['1.1.1.1','9.9.9.9'],$plan,['8.8.8.8'],true,$now+43200);
checkFleet($plan['remove']===['1.1.1.2'],'second absence removes only known orphan and protects current DNS and remaining owned IPs');
$script=FleetBootPlan::script('eth0','1.0.0.1',['1.1.1.1','1.1.1.4'],['1.1.1.2']);
checkFleet(str_contains($script,'Before=haproxy.service') && str_contains($script,'for address in 1.1.1.2')
    && !str_contains($script,'flush'), 'boot service only applies explicit IPv4 additions and removals');
$db->set('state:demo',[]);
$n['edge']=false;
$engine->manualReboot('demo',$n,$now);
$blocked=false;
try { $engine->manualReboot('demo',$n,$now+1); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && $db->get('reboot:demo')['next']===$now+5,'direct server manual reboot schedules immediate recovery watcher');
$db->set('reboot:demo',[]);
$db->set('state:demo',[]);
$pause=new AutomationPause($dir);
$pausePanel=new FleetPanel($db,$api);
checkFleet($pausePanel->run('automation-status',[])['automation']==='running','an existing installation starts with automation enabled');
$pause->run(function() use ($pausePanel) {
    checkFleet($pausePanel->run('automation-set',['paused'=>true])['automation']==='stopping',
        'pause accounts for admitted work before reporting that it stopped');
});
checkFleet((new AutomationPause($dir))->status()==='paused' && $pause->run(fn()=>throw new RuntimeException('admitted paused task'))===null,
    'a new process cannot admit work while paused');
$db->set('dns:demo',['domain'=>$n['dns'],'ip'=>'1.1.1.3','at'=>1]);
checkFleet($pausePanel->run('stock-dns',['id'=>'demo'])['dns']['ip']===$api->ip,
    'read-only DNS status refresh still works during pause');
$observeCfg=$db->settings();
$observeCfg['nodes']['demo']=$n;
$observeCfg['nodes']['demo']['edge']=true;
$observeCfg['nodes']['demo']['mode']='live';
$observeApi=new DemoApi($observeCfg,$base);
$observerEngine=new FleetEngine($db,$observeApi,$pause);
$observerEngine->tick(sample($now),$now,true);
$observerEngine->tick(sample($now+60),$now+60,true);
$observedState=$db->get('state:demo');
checkFleet($observedState['edge']['at']===$now+60 && $observeApi->tick===2
    && (int)$db->sql("SELECT COUNT(*) FROM server_samples WHERE target='edge:demo' AND at>=?",[intdiv($now,30)*30])->fetchColumn()>=2
    && !$observeApi->patches && !$observeApi->reboots && !$observeApi->reloads && !$observeApi->assigns && !$observeApi->steps,
    'paused fleet reads live edge traffic and records history without mutating a server');
$rebootsBefore=$api->reboots;
$pausePanel->run('reboot-server',['id'=>'demo','revision'=>$db->settings()['revision'],'confirm'=>$n['name']]);
checkFleet($api->reboots===$rebootsBefore+1 && $db->get('reboot:demo'),'the pause still allows an explicit reboot');
$reboot=$db->get('reboot:demo');
$reboot['at']=time()-1800;
$reboot['next']=time()-1;
$db->set('reboot:demo',$reboot);
$api->boot='bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
(new FleetEngine($db,$api,$pause))->watchReboots(time());
checkFleet((bool)$db->get('reboot:demo'),'a paused automatic reboot watcher cannot advance the reboot');
$pausePanel->run('reboot-follow-up',['id'=>'demo','revision'=>$db->settings()['revision'],'confirm'=>true]);
checkFleet(!$db->get('reboot:demo') && $api->reboots===$rebootsBefore+1,'the explicit follow-up restores the rebooted server without another reboot');
checkFleet($pausePanel->run('automation-set',['paused'=>false])['automation']==='running'
    && $pause->run(fn()=>true)===true,'resuming reopens the worker gate');
unset($pausePanel,$observerEngine);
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

class DomainDemoApi extends DemoApi {
    public string $other='1.1.1.2';
    public function record(array $n): array {
        return $n['dns']==='a.example.com'?['id'=>'source','content'=>'1.1.1.1']:['id'=>'destination','content'=>$this->other];
    }
    public function patch(array $n,string $id,string $ip): void {
        if ($n['dns']!=='b.example.com' || $id!=='destination') { throw new RuntimeException('wrong DNS destination'); }
        $this->patches++; $this->other=$ip;
    }
}
$c=$db->settings();
$c['nodes']['demo']=$node;
$db->saveSettings($c);
$c=$db->settings();
$changeApi=new DomainDemoApi($c,$base);
$ui=new FleetPanel($db,$changeApi);
$draft=['id'=>'demo','node'=>array_replace($node,['dns'=>'b.example.com','hosts'=>['p1:b.example.com']]),'revision'=>$c['revision']];
$preview=$ui->run('node',$draft)['domainMove'];
checkFleet($preview['targetIp']==='1.1.1.1' && $preview['recordIp']==='1.1.1.2' && !$changeApi->patches
    && $db->settings()['nodes']['demo']['dns']==='a.example.com','moving domain shows an ownership-checked preview before any write');
$blocked=false;
try { $ui->run('node',$draft+['domainMove'=>$preview]); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && !$changeApi->patches,'domain transfer cannot proceed without explicit confirmation');
$changeApi->other='1.1.1.5';
$blocked=false;
try { $ui->run('node',$draft+['domainMove'=>$preview,'confirmed'=>true]); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && !$changeApi->patches,'destination changed since preview so DNS write is denied');
$changeApi->other='1.1.1.2';
$ui->run('node',$draft+['domainMove'=>$preview,'confirmed'=>true]);
$c=$db->settings(); $new=$c['nodes']['demo'];
checkFleet($changeApi->patches===1 && $changeApi->other==='1.1.1.1' && $new['dns']==='b.example.com'
    && $db->get('dns:demo')['ip']==='1.1.1.1' && FleetEngine::domainAwaiting($new,[]),
    'confirmed domain transfer updates only the new A record and holds automatic actions');
$changeApi->cfg=$c;
$engine=new FleetEngine($db,$changeApi);
$at=$new['domainPending']['at'];
$oldSample=sample($at-1); $oldSample['p1']['configs'][0]['address']='b.example.com';
$engine->tick($oldSample,$at+3);
checkFleet(FleetEngine::domainAwaiting($new,$db->get('state:demo')) && !$changeApi->assigns,'pre-transfer samples cannot release the hold');
$freshSample=sample($at+5,array_fill(0,5,'ok')); $freshSample['p1']['configs'][0]['address']='b.example.com';
$engine->tick($freshSample,$at+5);
checkFleet(!FleetEngine::domainAwaiting($new,$db->get('state:demo')),'fresh matching monitor IP releases automatic action hold');
$watchApi=new DemoApi($c,$base);
$watchApi->ip='1.1.1.4'; $watchApi->owner=77;
$watchApi->health=['service'=>'active','mem_available_pct'=>2,'load_per_cpu'=>0.8];
$watchNode=array_replace($node,['edge'=>true,'rebootOnOutage'=>true]);
$watchEngine=new FleetEngine($db,$watchApi);
$db->set('reboot:demo',[]);
$probe=new ReflectionMethod(FleetEngine::class,'watchRotatedEdge');
$watch=['job'=>['old'=>'1.1.1.1','oldName'=>'Monitor-1','previousFid'=>100,'new'=>'1.1.1.4','record'=>'abc','testedGreen'=>true],
    'confirmed'=>$now,'dnsAt'=>$now+60,'checkAt'=>$now+480,'until'=>$now+2400,'stage'=>'waiting'];
$queuedBeforeWatch=$db->get('float-verification-queue');
$liveState=['rotationWatch'=>$watch,'signal'=>'pattern','ip'=>'1.1.1.4'];
$scanWatch=function(int $at,array $colors,string $ip='1.1.1.4') use ($probe,$watchEngine,$watchNode,&$liveState): void {
    $feed=sample($at,$colors);
    $feed['p1']['configs'][0]['entry_ip']=$ip;
    $liveState=array_replace($liveState,FleetEngine::signal($watchNode,$feed,$at));
    $probe->invokeArgs($watchEngine,['demo',$watchNode,&$liveState,$at]);
};
$red=['down','blocked','down','ok','ok'];
$scanWatch($now+460,$red);
$scanWatch($now+485,$red);
$scanWatch($now+515,$red);
checkFleet($watchApi->reboots===0,'post-rotation requires the DNS wait and independent red samples');
$scanWatch($now+535,$red);
$scanWatch($now+585,$red);
checkFleet($watchApi->restarts===1 && $watchApi->restartIp==='1.1.1.4' && !$watchApi->reboots,
    'restart HAProxy on the confirmed replacement IP before rebooting the server');
checkFleet(!$watchApi->reboots,'a repeat or early red on the replacement does not immediately reboot');
$scanWatch($now+625,$red);
$scanWatch($now+649,$red);
$scanWatch($now+680,$red);
checkFleet($watchApi->reboots===1 && $liveState['rotationWatch']['attempted'] && $watchApi->restarts===1,
    'continued red and low memory after service restart use the opt-in reboot once');
$watchApi->boot='cccccccc-cccc-cccc-cccc-cccccccccccc';
$watchConfig=$c; $watchConfig['nodes']['demo']=$watchNode; $watchApi->cfg=$watchConfig;
$watchEngine->watchReboots($now+685);
$liveState=$db->get('state:demo');
checkFleet($watchApi->restored===['1.1.1.1','1.1.1.4'],'post-rotation reboot restores old and new assigned floating IPs');
$scanWatch($now+690,['ok','ok','ok','weak','ok']);
checkFleet(empty($liveState['rotationWatch']['healthyAt']),'weak network alone does not start the stable green window');
$scanWatch($now+700,array_fill(0,5,'ok'));
$scanWatch($now+821,array_fill(0,5,'ok'));
checkFleet(!isset($liveState['rotationWatch']) && $db->get('float-verification-queue')===$queuedBeforeWatch,
    'stability of the replacement does not reschedule the older IP');
$liveState=['rotationWatch'=>array_replace($watch,['job'=>$watch['job']+['edgeDrop'=>true]]),'ip'=>'1.1.1.1'];
$watchApi->ip='1.1.1.1';
$restarts=$watchApi->restarts;
try {
    $scanWatch($now+5,['down','blocked','down','weak','weak'],'1.1.1.1');
    throw new Exception('mismatched DNS was accepted');
} catch (FleetError) {}
checkFleet($watchApi->restarts===$restarts,'mismatched DNS blocks the post-rotation restart');
$liveState['rotationWatch']['lastProbe']=0;
$watchApi->ip='1.1.1.4';
$watchApi->health['mem_available_pct']=22;
$scanWatch($now+30,['down','blocked','down','weak','weak'],'1.1.1.1');
checkFleet($watchApi->restarts===$restarts,'traffic drop and amber MTN without local pressure do not restart after the swap');
$watchApi->health['mem_available_pct']=2;
$scanWatch($now+55,['down','blocked','down','weak','weak'],'1.1.1.1');
checkFleet($watchApi->restarts===$restarts+1 && $watchApi->reboots===1,
    'confirmed DNS plus traffic drop and low local memory restart HAProxy before DNS cache expiry');
$scanWatch($now+86,array_fill(0,5,'ok'));
checkFleet(!empty($liveState['rotationWatch']['healthyAt']) && $watchApi->reboots===1,
    'fresh green evidence after service restart enters stabilization without reboot');
class DrainDemoApi extends DemoApi {
    public int $drains=0;
    public bool $oldDns=false;
    public function inventory(): array {
        $inventory=parent::inventory();
        $inventory['servers'][0]['name']='8gb-doko';
        return $inventory;
    }
    public function checkUnused(string $ip): void {
        if ($this->oldDns) { throw new FleetError('old DNS remains'); }
    }
    public function haproxyRetiredSockets(array $node,array $server,?string $old=null,?string $new=null): array {
        if ($server['id']!==77 || $old!=='1.1.1.1' || $new!=='1.1.1.4') { throw new LogicException('wrong socket scope'); }
        $this->drains++;
        return ['matched'=>15,'eligible'=>8,'closed'=>5,'skipped'=>3,'listeners'=>1];
    }
}
$drainApi=new DrainDemoApi($c,$base);
$drainApi->owner=77;
$drainNode=array_replace($watchNode,['name'=>'8gb-doko']);
unset($drainNode['drainRetiredSockets']); // Exercise an installed profile from before this release.
$drainEngine=new FleetEngine($db,$drainApi);
$makeWatch=new ReflectionMethod(FleetEngine::class,'newRotationWatch');
$job=$watch['job']+['sid'=>77,'fid'=>103,'dns'=>$drainNode['dns'],'edgeDrop'=>true];
$window=$makeWatch->invoke($drainEngine,'demo',$drainNode,$job,['ttl'=>60],$now);
checkFleet(isset($window['retiredDrain']) && !isset($makeWatch->invoke($drainEngine,'demo',$drainNode,
    $job+['manual'=>true],['ttl'=>60],$now)['retiredDrain']),'retired sockets are handled only for a confirmed automatic rotation');
$drainState=['rotationWatch'=>$window,'ip'=>'1.1.1.1','signal'=>'mixed'];
$db->set('reboot:demo',[]);
$drainApi->ip='1.1.1.4';
$probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$now+9]);
$drainApi->oldDns=true;
$probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$now+10]);
$drainApi->oldDns=false;
$drainApi->wrongOwner=true;
$probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$now+35]);
checkFleet(!$drainApi->drains,'a DNS reference or changed ownership protects the old address');
$drainApi->wrongOwner=false;
$probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$now+60]);
$probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$now+100]);
checkFleet($drainApi->drains===1 && $drainState['rotationWatch']['retiredDrain']['closed']===5
    && !$drainApi->restarts,'early drain bypasses the memory gate, counts closures and caps attempts');
$drainState['rotationWatch']['restartAt']=$now+100;
$drainApi->health['mem_available_pct']=2;
foreach ([$now+550,$now+610] as $at) {
    $feed=sample($at,$red);
    $feed['p1']['configs'][0]['entry_ip']='1.1.1.4';
    $drainState=array_replace($drainState,FleetEngine::signal($drainNode,$feed,$at));
    $probe->invokeArgs($drainEngine,['demo',$drainNode,&$drainState,$at]);
}
checkFleet(!$drainApi->reboots,'the retired socket incident does not reboot despite red samples after a service restart');
$db->base['domains']=['cdn.example.org'];
$midnight=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran')))->getTimestamp();
$before=$db->dashboardReport()['rotations'];
foreach ([['cdn.example.org',-1],['cdn.example.org',0],['node',1],['node',2],['node',86400]] as [$name,$offset]) {
    $db->sql("INSERT INTO events(at,node,kind,msg,sent) VALUES(?,?,'rotate','fixture',1)",[$midnight+$offset,$name]);
}
$dashboard=$db->dashboardReport();
checkFleet($dashboard['rotations']===['cdn'=>$before['cdn']+1,'floating'=>$before['floating']+2]
    && count($dashboard['events'])===4,'dashboard separates CDN and floating rotations at Tehran midnight');
class SwitchDemoApi extends DemoApi {
    public function inventory(): array {
        $inventory=parent::inventory();
        $inventory['servers'][]=['name'=>'replacement','id'=>88,'status'=>'running','zone'=>'eu-central','ip'=>'1.0.0.2'];
        $inventory['servers'][]=['name'=>'offline','id'=>89,'status'=>'off','zone'=>'eu-central','ip'=>'1.0.0.3'];
        return $inventory;
    }
}
$switchConfig=$db->settings();
$switchConfig['nodes']['demo']=$watchNode+['edgeUrl'=>'https://old.example.com','edgeToken'=>'old-secret'];
$switchConfig['nodes']['demo']['edgeUrl']='https://old.example.com';
$switchConfig['nodes']['demo']['edgeToken']='old-secret';
$db->saveSettings($switchConfig);
$db->set('reboot:demo',[]);
$db->set('job:demo',[]);
$switchApi=new SwitchDemoApi($db->settings(),$base);
$switchUi=new FleetPanel($db,$switchApi);
$choices=$switchUi->run('server-switch-options',['id'=>'demo']);
checkFleet(array_column($choices['servers'],'id')===[88] && !$switchApi->patches,
    'switch options list unused running Hetzner servers without writes');
$switch=['id'=>'demo','source'=>77,'revision'=>$choices['revision'],'record'=>$choices['record'],'recordIp'=>$choices['ip'],
    'serverId'=>88,'ip'=>'1.0.0.2','hostKey'=>'ssh-ed25519 replacement','iface'=>'eth0','confirm'=>true];
$db->set('job:demo',['stage'=>'ssh']);
$blocked=false;
try { $switchUi->run('server-switch',$switch); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && !$switchApi->patches,'switch cannot overwrite an unfinished rotation');
$db->set('job:demo',[]);
$switchApi->ip='1.1.1.2';
$blocked=false;
try { $switchUi->run('server-switch',$switch); } catch(FleetError) { $blocked=true; }
checkFleet($blocked && !$switchApi->patches,'switch rejects a DNS value that changed after selection');
$switchApi->ip=$choices['ip'];
$switchApi->ambiguous=true;
$switchUi->run('server-switch',$switch);
$switched=$db->settings()['nodes']['demo'];
checkFleet($switchApi->patches===1 && $switchApi->ip==='1.0.0.2' && $switched['serverId']===88
    && $switched['name']==='replacement' && $switched['dns']===$watchNode['dns'] && $switched['hosts']===$watchNode['hosts']
    && $switched['mode']==='observe' && !$switched['rebootOnOutage'] && $switched['edgeToken']===''
    && !$db->get('state:demo') && $db->get('server-switch-at:demo')===$switched['floor']
    && FleetEngine::domainAwaiting($switched,[]),
    'switch verifies the applied DNS update, preserves the profile and clears previous credentials and evidence');
unset($ui,$db,$engine,$watchEngine,$scanWatch,$switchUi,$drainEngine);
foreach(glob($dir.'/diagnostics/*') as $file) { unlink($file); }
rmdir($dir.'/diagnostics');
foreach(glob($dir.'/*') as $file) { unlink($file); }
rmdir($dir);
