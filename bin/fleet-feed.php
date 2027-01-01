<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !in_array($argv[1]??'',['p1','p2'],true)) { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$automation=new AutomationPause($base['data_dir']);
$source=$argv[1];
$key='feed:'.$source;
$last=0;
$revision=-1;
$feeds=[];
while (true) {
    $started=microtime(true);
    $cfg=$db->settings();
    if ($revision!==$cfg['revision']) {
        $last=0;
        $feeds=[];
        $revision=$cfg['revision'];
    }
    $interval=in_array('live',array_column($cfg['nodes'],'mode'),true)?8:50;
    if ($cfg['nodes'] && $started-$last>=$interval) {
        $automation->run(function() use ($db,$base,$cfg,$source,$key,$started,$revision,&$last,&$feeds) {
            $last=$started;
            $error=null;
            try {
                $api=new FleetApi($cfg,$base);
                $feeds=array_intersect_key($api->panel($source),array_flip(['now','configs','sources','latest','workers']));
                $status='متصل';
            } catch (Throwable $e) {
                if ($started-(int)($feeds['now']??0)>60) { $feeds=[]; }
                $status=FleetEngine::error($e);
                $error=Diagnostics::error($e);
            }
            $db->set($key,['revision'=>$revision,'at'=>(int)$started,'status'=>$status,'data'=>$feeds]);
            Diagnostics::write($base,'fleet.feed',['panel'=>$source,'generated_at'=>(int)($feeds['now']??0),
                'configs'=>count($feeds['configs']??[]),'duration_ms'=>(int)round((microtime(true)-$started)*1000),
                'status'=>$status,'error'=>$error,'from_cache'=>$error!==null && !empty($feeds)]);
        });
    }
    usleep((int)(max(0.1,min(1.0,($last+$interval)-microtime(true)))*1000000));
}
