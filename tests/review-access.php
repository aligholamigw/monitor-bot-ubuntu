<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/app.php';
require_once dirname(__DIR__).'/src/fleet-review-access.php';

function assertReview(bool $condition,string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

$root=sys_get_temp_dir().'/monitor-review-test-'.bin2hex(random_bytes(8));
mkdir($root,0700);
try {
    $config=require dirname(__DIR__).'/config.example.php';
    $config['data_dir']=$root;
    $config['fleet_key']=$root.'/fleet.key';
    file_put_contents($config['fleet_key'],random_bytes(32));
    $db=new FleetStore($config);
    $now=1780401600;
    $access=new FleetReviewAccess($db);
    $previous=str_repeat('a',64);
    $db->set('panel-review-access',['hash'=>hash('sha256',$previous),'expires'=>$now+30]);
    assertReview($access->scope('Bearer '.$previous,$now)==='status','legacy token gained diagnostic access');
    $grant=$access->issue($now,true);
    $header='Bearer '.$grant['token'];
    assertReview($access->scope($header,$now+7199)==='diagnostics','diagnostics grant inaccessible');
    assertReview(!$access->allows($header,$now+7200),'expired grant accepted');
    assertReview(!$access->allows('Bearer '.$previous,$now),'old grant survived reissue');
    assertReview(!str_contains(json_encode($db->get('panel-review-access')),$grant['token']),'plaintext token persisted');
    $access->revoke();
    assertReview(!$access->allows($header,$now),'revoked grant accepted');

    $diagnostics=new FleetReviewDiagnostics($db);
    $secret='fixture-secret-marker';
    foreach (FleetEngine::REBOOT_MESSAGES as $message) { $db->event('demo','reboot-request',$message); }
    $db->event('demo','reboot-request',$secret);
    $recent=$access->snapshot($now,true)['recent'];
    assertReview(array_column($recent,'trigger')===['unknown','after_outage_repair','after_rotation','manual']
        && !str_contains(json_encode($recent),$secret),'reboot trigger or safe event projection is incorrect');
    assertReview(!isset($access->snapshot($now)['recent'][0]['trigger']),'status-only snapshot contains diagnostic trigger');
    $tag='mb-'.str_repeat('b',20);
    $context=$diagnostics->liveContext(['live'=>['observed_used'=>0,'backup'=>['blocked_until'=>$now+20],
        'active'=>['tag'=>$tag,'purpose'=>'floating','phase'=>'running','workers'=>['rightel',$secret],
            'job_id'=>$secret,'template_hash'=>$secret]],
        'connection'=>['status'=>['at'=>$now,'ok'=>false,'detail'=>'private '.$secret]]]);
    assertReview($context['routes']['primary']['observed_used']===0 && !$context['connections']['status']['ok']
        && $context['jobs'][0]['tag']===$tag,'stored recent context lost zero, false, or test tag');
    assertReview(!str_contains(json_encode($context),$secret),'private job and connection data exposed');
    assertReview($diagnostics->read([],$now)['entries']===[],'empty historical window returned live writes');

    $rootLogs=$root.'/diagnostics';
    touch($rootLogs.'/write.lock');
    $date=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d');
    $path=$rootLogs.'/'.$date.'.jsonl';
    $line=static fn(float $ts,string $event,array $data)=>json_encode(compact('ts','event','data'),JSON_THROW_ON_ERROR);
    file_put_contents($path.'.1',$line($now-.8,'fleet.live_result',['tag'=>$tag,'ip'=>'1.1.1.1','answer'=>'review',
        'networks'=>['rightel'=>'yellow','mci-thr'=>$secret],
        'monitorNetworks'=>['rightel'=>'green'],'metrics'=>['rightel'=>['download'=>0,'hidden'=>$secret]],
        'detail'=>'private '.$secret,'token'=>$secret])."\n");
    $lines=[];
    for ($i=0;$i<100;$i++) {
        $lines[]=$line($now-.7+$i/1000,'cdn.live_checks',['tag'=>$tag,'ip'=>'1.1.1.1',
            'checks'=>[['worker'=>'rightel','name'=>'download','status'=>'ok','value'=>0,'url'=>$secret]],
            'unrecognized'=>str_repeat('x',400)]);
    }
    $lines[]=$line($now-.5,'api.http',['provider'=>'monitor','operation'=>'live','http'=>429,'retry_after'=>60,'url'=>$secret]);
    $lines[]=$line($now-.48,'fleet.event',['kind'=>'reboot-request','message'=>FleetEngine::REBOOT_MESSAGES['manual']]);
    $lines[]=$line($now-.47,'fleet.round',['votes'=>['rightel'=>['state'=>'red','ts'=>$now-20,'up_hosts'=>0,'source'=>$secret]]]);
    $lines[]=$line($now-.4,'cdn.alert',['tag'=>$tag,'message'=>$secret]);
    $lines[]=$line($now-.3,'cdn.live_submit',['tag'=>$tag]); // Unterminated record.
    file_put_contents($path,implode("\n",$lines));

    $filter=['category'=>'live','hours'=>'1','target'=>$tag];
    $first=$diagnostics->read($filter,$now);
    assertReview(count($first['entries'])===100 && $first['nextBefore']!==null,'log page did not cap at 100');
    assertReview($first['entries'][0]['ts']>$first['entries'][99]['ts']
        && $first['entries'][0]['event']==='cdn.live_checks','logs not newest-first or partial line returned');
    $next=$diagnostics->read($filter+['until'=>$first['until'],'before'=>$first['nextBefore']],$now+5);
    $result=$next['entries'][0]['data']??[];
    assertReview(count($next['entries'])===1 && $next['nextBefore']===null && $result['metrics']['rightel']['download']===0
        && $result['monitorNetworks']['rightel']==='green' && $result['networks']['rightel']==='yellow',
        'pagination lost rotated result, zero metric, or independent monitor color');
    assertReview(!str_contains(json_encode([$first,$next]),$secret),'raw diagnostic value leaked');
    $connection=$diagnostics->read(['category'=>'connection'],$now);
    assertReview(count($connection['entries'])===1 && $connection['entries'][0]['data']['http']===429
        && $connection['entries'][0]['data']['retry_after']===60,'HTTP observation missing from connection log');
    $fleet=$diagnostics->read(['category'=>'fleet'],$now);
    assertReview($fleet['entries'][0]['data']['votes']['rightel']===['state'=>'red','ts'=>$now-20,'up_hosts'=>0]
        && $fleet['entries'][1]['data']['trigger']==='manual'
        && !str_contains(json_encode($fleet),$secret),'fleet votes or reboot origin missing or overexposed');
    assertReview($diagnostics->read(['target'=>'1.1.1.2'],$now)['entries']===[],'IP filter returned an unrelated result');
    echo "PASS scoped review, archived log pages, filtering and sensitive-field exclusion\n";
} finally {
    unset($access,$diagnostics,$db);
    foreach (glob($root.'/diagnostics/*')?:[] as $file) { unlink($file); }
    if (is_dir($root.'/diagnostics')) { rmdir($root.'/diagnostics'); }
    foreach (glob($root.'/*')?:[] as $file) { unlink($file); }
    rmdir($root);
}
