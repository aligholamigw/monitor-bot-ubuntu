<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$automation=new AutomationPause($base['data_dir']);
$nextTask=0;
while (true) {
    $started=microtime(true);
    try {
        $ran=$automation->run(function() use ($db,$base,$automation,&$nextTask) {
            $db->locked(function() use ($db,$base,$automation,&$nextTask) {
                $config=$db->settings();
                $engine=new FleetEngine($db,new FleetApi($config,FleetStore::applyCdn($base,$config)),$automation);
                $now=time();
                if (!$engine->watchReboots($now) && !$automation->paused() && !$engine->maintainPasarGuard($now)) {
                    $tasks=[
                        'fleet.floating_sync_error'=>fn()=>$engine->maintainFloating(time()),
                        'fleet.review_worker'=>fn()=>(new FleetReview($db,$engine->api,$automation))->maintain(time()),
                        'fleet.scan_worker'=>fn()=>(new FleetFloatScan($db,$engine->api,$automation))->advance(time()),
                    ];
                    $ordered=array_slice($tasks,$nextTask,null,true)+array_slice($tasks,0,$nextTask,true);
                    $nextTask=($nextTask+1)%count($tasks);
                    foreach ($ordered as $event=>$task) {
                        if ($automation->paused()) { break; }
                        try { $task(); }
                        catch (Throwable $e) { Diagnostics::write($base,$event,Diagnostics::error($e)); }
                        if (time()-$now>=2) { break; }
                    }
                }
            });
            return true;
        });
        if (!$ran && FleetFloatScan::pausedBatch($db)) {
            $db->locked(function() use ($db,$base) {
                $config=$db->settings();
                $scan=new FleetFloatScan($db,new FleetApi($config,FleetStore::applyCdn($base,$config)));
                $scan->advanceWhilePaused(time());
            });
        }
    } catch (FleetError) {
        // The regular worker or dashboard is in the middle of a server operation.
    }
    usleep((int)(max(0.25,5-(microtime(true)-$started))*1000000));
}
