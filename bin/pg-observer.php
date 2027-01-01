<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !in_array($argv[1]??'',['p1','p2'],true)) { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/pasarguard-observer.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$panel=$argv[1];
$observer=new PasarGuardObserver($db);
$automation=new AutomationPause($base['data_dir']);
$lock=fopen($base['data_dir'].'/pg-observer-'.$panel.'.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { exit; }
$previous=[];
$last=0;
$backoff=0;
while (true) {
    $now=time();
    try {
        $config=$observer->config($panel);
        if ($config!==$previous) { $last=0; $backoff=0; $previous=$config; }
        if (!empty($config['enabled']) && $now-$last>=max($backoff,$observer->interval($panel,$now))) {
            $ok=$automation->run(fn()=>$observer->collect($panel,$now));
            if ($ok!==null) {
                $last=$now;
                $backoff=$ok?0:min(300,max(60,$backoff*2));
            }
        }
    } catch (Throwable $failure) {
        Diagnostics::write($base,'telemetry.worker',['panel'=>$panel]+Diagnostics::error($failure));
        $last=$now;
        $backoff=120;
    }
    sleep(2);
}
