<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);

try {
    $action=$argv[1]??'';
    $name=$argv[2]??'';
    $frontend=$argv[3]??'';
    ensureFleet($name!=='' && (($action==='inspect' && $argc===3) || (in_array($action,['plan','apply'],true) && $argc===4)),
        'Usage: haproxy-first-data.php inspect SERVER | haproxy-first-data.php {plan|apply} SERVER TCP_FRONTEND');
    if (!getenv('MONITOR_BOT_CONFIG') && is_readable('/etc/monitor-bot/config.php')) {
        putenv('MONITOR_BOT_CONFIG=/etc/monitor-bot/config.php');
    }
    [$base]=application();
    $db=new FleetStore($base);
    $run=static function() use ($db,$base,$action,$name,$frontend): string {
        $cfg=$db->settings();
        $nodes=array_values(array_filter($cfg['nodes'],static fn($node)=>!empty($node['edge']) && $node['name']===$name));
        ensureFleet(count($nodes)===1,'نام یک سرور HAProxy ثبت‌شده را دقیق وارد کنید.');
        $api=new FleetApi($cfg,$base);
        $server=$api->server($nodes[0],$api->inventory());
        return $api->haproxyFirstData($nodes[0],$server,$action,$frontend);
    };
    echo ($action==='apply'?$db->locked($run):$run()).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
