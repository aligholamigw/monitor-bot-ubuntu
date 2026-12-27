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
$lock=fopen($base['data_dir'].'/pg-observer-'.$panel.'.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { exit; }
$previous=[];
$next=0;
$interval=ServerTelemetry::INTERVAL;
while (true) {
    $now=time();
    try {
        $config=$observer->config($panel);
        if ($config!==$previous) { $next=0; $interval=ServerTelemetry::INTERVAL; $previous=$config; }
        if (!empty($config['enabled']) && $now>=$next) {
            $ok=$observer->collect($panel,$now);
            $interval=$ok?ServerTelemetry::INTERVAL:min(300,max(60,$interval*2));
            $next=max(time()+5,$now+$interval);
        }
    } catch (Throwable $failure) {
        Diagnostics::write($base,'telemetry.worker',['panel'=>$panel]+Diagnostics::error($failure));
        $next=$now+120;
    }
    sleep(5);
}
