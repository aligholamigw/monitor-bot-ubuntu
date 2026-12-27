<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$db->seedFilteredFloatHistory();
(new FleetCatalog($db))->refreshDue(time());
