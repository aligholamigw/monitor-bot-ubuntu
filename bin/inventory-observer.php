<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/server-inventory.php';
umask(0077);
[$base]=application();
$inventory=new ServerInventory(new FleetStore($base));
while (true) {
    $now=time();
    try { $inventory->collectDue($now); }
    catch (Throwable $failure) { Diagnostics::write($base,'telemetry.ssh_error',Diagnostics::error($failure)); }
    sleep(max(1,10-(time()-$now)));
}
