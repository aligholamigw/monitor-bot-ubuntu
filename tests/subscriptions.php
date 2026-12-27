<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';

function verifyCatalog(bool $valid,string $description): void
{
    if (!$valid) { throw new RuntimeException($description); }
    echo 'PASS '.$description.PHP_EOL;
}

$directory=sys_get_temp_dir().'/catalog-test-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
file_put_contents($directory.'/fleet.key',random_bytes(32));
$db=new FleetStore(['data_dir'=>$directory,'fleet_key'=>$directory.'/fleet.key']);
try {
    $enabled=['enabled'=>true,'source_id'=>1,'address'=>'origin.example.org','port'=>443];
    $db->set('feed:p1',['data'=>['now'=>time(),'sources'=>[['id'=>1,'enabled'=>true]],'configs'=>[
        $enabled+['name'=>'Node A'],
        array_replace($enabled,['name'=>'Node B','enabled'=>false]),
    ]]]);
    $base=['url'=>'https://example.org/sub/private','entries'=>[],'at'=>1];
    $db->set('subscription:p1',$db->seal(['at'=>1]));
    $fetches=0;
    $fetch=function(string $url) use (&$fetches,$base): string {
        if ($url!==$base['url']) { throw new FleetError('unexpected URL'); }
        $fetches++;
        return base64_encode(implode("\n",[
            'vless://fixture@origin.example.org:443?type=ws#Node%20A',
            'vless://fixture@origin.example.org:443?type=ws#Node%20B',
            'vless://fixture@origin.example.org:443?type=ws#Node%20C',
            'vless://fixture@origin.example.org:8443?type=ws#Node%20A',
        ]));
    };
    $catalog=new FleetCatalog($db,$fetch);
    verifyCatalog($catalog->view()['subscriptions']['p1']['error']!=='','broken legacy record exposes repair state');
    $catalog->refresh('p1',$base['url']);
    $reopened=new FleetCatalog($db,$fetch);
    $sub=$reopened->read('p1');
    $view=$reopened->view();
    verifyCatalog($sub['url']===$base['url'] && count($sub['entries'])===4 && empty($sub['error']),
        'import saves both URL and entries and repairs existing record');
    verifyCatalog(count($view['entries'])===1 && $view['entries'][0]['name']==='Node A'
        && !str_contains(json_encode($view),'fixture@') && !str_contains(json_encode($view),'sub/private'),
        'list includes only active name, host and port matches and omits source credentials');
    $reopened->refreshDue(time());
    verifyCatalog($fetches===1,'automatic refresh skips fresh subscriptions');
    $db->set('subscription:p1',$db->seal(array_replace($sub,['at'=>time()-86401])));
    $failing=new FleetCatalog($db,static function(): never { throw new FleetError('mock failure'); });
    $failing->refreshDue(time());
    verifyCatalog(count($failing->view()['entries'])===1 && $failing->view()['subscriptions']['p1']['error']==='mock failure',
        'failed daily refresh preserves the last catalog and surfaces the error');
    $db->set('subscription-status:p1',[]);
    $reopened->refreshDue(time());
    $reopened->refreshDue(time());
    verifyCatalog($fetches===2 && $reopened->view()['subscriptions']['p1']['error']==='',
        'due subscription refreshes once and clears the error');
    $reopened->refresh('p1','');
    verifyCatalog($fetches===3,'manual update reuses saved URL');
} finally {
    unset($catalog,$reopened,$failing,$db);
    foreach (glob($directory.'/diagnostics/*') as $file) { unlink($file); }
    if (is_dir($directory.'/diagnostics')) { rmdir($directory.'/diagnostics'); }
    foreach (glob($directory.'/*') as $file) { unlink($file); }
    rmdir($directory);
}
