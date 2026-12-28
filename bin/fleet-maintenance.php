<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
while (true) {
    $started=microtime(true);
    try {
        $db->locked(function() use ($db,$base) {
            $config=$db->settings();
            $engine=new FleetEngine($db,new FleetApi($config,FleetStore::applyCdn($base,$config)));
            $now=time();
            if (!$engine->watchReboots($now) && !$engine->maintainPasarGuard($now)) {
                $engine->maintainFloating($now);
                if (time()-$now<2) {
                    try { (new FleetReview($db,$engine->api))->maintain(time()); }
                    catch (Throwable $e) { Diagnostics::write($base,'fleet.review_worker',Diagnostics::error($e)); }
                    if (time()-$now<2) {
                        try { (new FleetFloatScan($db,$engine->api))->advance(time()); }
                        catch (Throwable $e) { Diagnostics::write($base,'fleet.scan_worker',Diagnostics::error($e)); }
                    }
                }
            }
        });
    } catch (FleetError) {
        // The regular worker or dashboard is in the middle of a server operation.
    }
    usleep((int)(max(0.25,5-(microtime(true)-$started))*1000000));
}
