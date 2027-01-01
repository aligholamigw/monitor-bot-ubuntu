<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/app.php';
require dirname(__DIR__).'/src/pasarguard-observer.php';

function verifyTelemetry(bool $valid,string $description): void
{
    if (!$valid) { throw new RuntimeException($description); }
    echo 'PASS '.$description.PHP_EOL;
}

final class TelemetryFixture extends FleetApi
{
    public array $requests=[];
    public bool $fail=false;
    public function http(string $url,string $token='',string $method='GET',?array $body=null,int $timeout=6,string $scheme='Bearer'): array
    {
        $path=parse_url($url,PHP_URL_PATH);
        $panel=parse_url($url,PHP_URL_HOST);
        $this->requests[]=[$method,$path,$scheme];
        if ($this->fail) { throw new FleetError('HTTP 429'); }
        if ($path==='/api/nodes') {
            return ['total'=>3,'nodes'=>[
                ['id'=>12,'name'=>$panel,'address'=>'192.0.2.1','status'=>'connected'],
                ['id'=>13,'name'=>'offline','address'=>'192.0.2.2','status'=>'error'],
                ['id'=>14,'name'=>'disabled','address'=>'192.0.2.3','status'=>'disabled'],
            ]];
        }
        if ($path!=='/api/nodes/realtime_stats') { throw new RuntimeException('Unexpected endpoint'); }
        return [12=>['cpu_usage'=>0,'cpu_cores'=>4,'mem_total'=>800,'mem_used'=>200,
            'incoming_bandwidth_speed'=>1200000,'outgoing_bandwidth_speed'=>4900000],13=>null];
    }
}

$dir=sys_get_temp_dir().'/monitor-telemetry-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
file_put_contents($dir.'/fleet.key',random_bytes(32));
$base=['data_dir'=>$dir,'fleet_key'=>$dir.'/fleet.key'];
$db=new FleetStore($base);
$api=new TelemetryFixture([],$base);
$observer=new PasarGuardObserver($db,$api);
$telemetry=new ServerTelemetry($db);
$now=intdiv(time(),30)*30;
try {
    foreach (['p1','p2'] as $panel) {
        $observer->configure($panel,['url'=>'https://'.$panel.'.example.org','key'=>'fixture-secret','enabled'=>true]);
        $observer->collect($panel,$now);
    }
    $observer->collect('p1',$now+30);
    verifyTelemetry(array_count_values(array_column($api->requests,1))===
        ['/api/nodes'=>2,'/api/nodes/realtime_stats'=>3] && array_unique(array_column($api->requests,2))===['ApiKey'],
        'one stats request per panel cycle, inventory cached, read-only API key');
    $observer->noteViewer($now+60);
    verifyTelemetry($observer->interval('p1',$now+65)===6 && $observer->interval('p1',$now+85)===30,
        'active viewers share fast sampling and idle interval returns to thirty seconds');
    $panels=$observer->view();
    $first=$panels['p1']['nodes'];
    verifyTelemetry(count($first)===2 && $first[0]['key']!==$panels['p2']['nodes'][0]['key'],'disabled node excluded and overlapping IDs isolated');
    verifyTelemetry($first[0]['sample']['cpu']===0 && $first[0]['sample']['ram']===25 && $first[1]['sample']['cpu']===null &&
        $first[1]['sample']['rx']===null && !str_contains(json_encode($panels),'fixture-secret'),'valid zeros, null nodes, and hidden credentials');
    $api->fail=true;
    verifyTelemetry(!$observer->collect('p1',$now+60) && count($observer->view()['p1']['nodes'])===2,'API failure retains inventory and lowers worker frequency');
    $key='ssh:fixture';
    for ($i=12;$i>=0;$i--) {
        $low=in_array($i,[4,3,2],true);
        if ($i===1) { continue; }
        $telemetry->write($key,$now-30*$i,['rx'=>$low?100000:1000000,'tx'=>0,'cpu'=>$low?95:4,'ram'=>$low?90:22],true);
    }
    $history=$telemetry->history($key,$now-600,$now,$now);
    verifyTelemetry(count($history['events'])===1 && $history['events'][0]['cpu']==95 && $history['summary']['peak']===1000000.0 &&
        count(array_filter($history['series'],fn($point)=>$point[5]===0))>0,'traffic drop shows resource peaks and missing buckets');
    $telemetry->write($key,$now-86400-100,['rx'=>1400000,'tx'=>600000,'cpu'=>70,'ram'=>74],true);
    $comparison=$telemetry->history($key,$now-37800,$now,$now,true);
    verifyTelemetry($comparison['previous']['summary']['mean']===2000000.0
        && count($comparison['series'])===count($comparison['previous']['series'])
        && $comparison['series'][0][0]-$comparison['previous']['series'][0][0]===86400
        && $comparison['previous']['summary']['ram']===74.0,'prior day aligns the same hours and shares graph bucket width');
    $partial=$telemetry->history($key,$now-ServerTelemetry::RETENTION,$now,$now,true);
    verifyTelemetry($partial['previous']['partial'] && count($partial['series'])===count($partial['previous']['series']),
        'prior-day slots outside retention remain empty and aligned');
    $telemetry->write($key,$now-ServerTelemetry::RETENTION-60,['rx'=>10],true);
    $telemetry->trim($now);
    verifyTelemetry(!$db->sql('SELECT 1 FROM server_samples WHERE at<?',[$now-ServerTelemetry::RETENTION])->fetchColumn(),'bounded history retention');
    $pg=$panels['p1']['nodes'][0]['key'];
    $duplicate=$panels['p2']['nodes'][0]['key'];
    $other=$panels['p1']['nodes'][1]['key'];
    $oldAt=$now-6*86400;
    $telemetry->write($pg,$oldAt,['rx'=>200,'tx'=>100],true);
    $telemetry->write($duplicate,$oldAt,['rx'=>200,'tx'=>100],true);
    $telemetry->write($other,$oldAt,['rx'=>0,'tx'=>400],true);
    $telemetry->write($other,$oldAt,[],false);
    $rollup=$telemetry->fleetHistory($panels,168,$now,true);
    $bucket=array_values(array_filter($rollup['series'],fn($p)=>$p[0]<=$oldAt && $oldAt<$p[0]+$rollup['step']))[0];
    verifyTelemetry($rollup['expected']===2 && $bucket[1]===200.0 && $bucket[2]===500.0 && $bucket[5]===2 && !$bucket[6] &&
        count($rollup['series'])===count($rollup['previous']['series']) && $rollup['series'][0][0]-$rollup['previous']['series'][0][0]===86400,
        'weekly total keeps old traffic, preserves zero, deduplicates hosts and aligns prior-day comparison');
    verifyTelemetry(count(array_filter($rollup['series'],fn($p)=>$p[1]===null && $p[2]===null))>0,
        'unmeasured fleet buckets remain gaps rather than zero traffic');
    $observer->configure('p1',['enabled'=>false]);
    $before=count($api->requests);
    $observer->collect('p1',$now+90);
    verifyTelemetry(count($api->requests)===$before && $observer->view()['p2']['enabled'],'pausing one panel leaves the other enabled');
} finally {
    unset($observer,$telemetry,$db);
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    rmdir($dir);
}
