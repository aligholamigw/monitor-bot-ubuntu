<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
try {
    ensureFleet($argc===3 && $argv[1]==='inspect','Usage: haproxy-retired-sockets.php inspect SERVER');
    if (!getenv('MONITOR_BOT_CONFIG') && is_readable('/etc/monitor-bot/config.php')) {
        putenv('MONITOR_BOT_CONFIG=/etc/monitor-bot/config.php');
    }
    [$base]=application();
    $cfg=(new FleetStore($base))->settings();
    $nodes=array_values(array_filter($cfg['nodes'],static fn($node)=>$node['edge'] && $node['name']===$argv[2]));
    ensureFleet(count($nodes)===1,'نام سرور HAProxy ثبت‌شده را دقیق وارد کنید.');
    $api=new FleetApi($cfg,$base);
    $result=$api->haproxyRetiredSockets($nodes[0],$api->server($nodes[0],$api->inventory()));
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
