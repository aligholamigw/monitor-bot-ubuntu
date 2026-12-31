<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/app.php';
require dirname(__DIR__).'/src/panel-mcp.php';

function checkMcp(bool $ok,string $failure): void
{
    if (!$ok) { throw new RuntimeException($failure); }
}

$dir=sys_get_temp_dir().'/monitor-mcp-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $base=require dirname(__DIR__).'/config.example.php';
    $base['data_dir']=$dir;
    $base['fleet_key']=$dir.'/fleet.key';
    file_put_contents($base['fleet_key'],random_bytes(32));
    $db=new FleetStore($base);
    $mcp=new PanelMcp($db);
    $secret='mcp-test-private-fixture';
    $now=time();
    checkMcp($mcp->status($now)===['active'=>false,'expires'=>0,'permanent'=>false],'MCP starts enabled');
    $legacy=str_repeat('a',64);
    $db->set('panel-mcp-access',['hash'=>hash('sha256',$legacy),'expires'=>$now+30]);
    checkMcp($mcp->allows('Bearer '.$legacy,$now+29) && !$mcp->allows('Bearer '.$legacy,$now+30)
        && !$mcp->status($now)['permanent'],'an existing finite grant changed lifetime');
    $db->set('panel-mcp-access',['hash'=>hash('sha256',$legacy),'expires'=>null]);
    checkMcp(!$mcp->allows('Bearer '.$legacy,$now),'a missing expiry became permanent without explicit selection');
    $token=$mcp->issue($now)['token'];
    $review=(new FleetReviewAccess($db))->issue($now,true)['token'];
    checkMcp($mcp->allows('Bearer '.$token,$now+86399) && !$mcp->allows('Bearer '.$token,$now+86400),
        'Bearer expiry was not enforced');
    checkMcp(!str_contains(json_encode($db->get('panel-mcp-access')),$token) && !$mcp->allows('Bearer '.$review,$now)
        && !(new FleetReviewAccess($db))->allows('Bearer '.$token,$now),'Bearer leaked or crossed into a different scope');
    $permanent=$mcp->issue($now,true);
    $new=$permanent['token'];
    $later=$now+10*365*86400;
    checkMcp(!$mcp->allows('Bearer '.$token,$now) && $mcp->allows('Bearer '.$new,$later)
        && $permanent['expires']===null && $mcp->status($later)===['active'=>true,'expires'=>null,'permanent'=>true]
        && !str_contains(json_encode($db->get('panel-mcp-access')),$new),'permanent key expired, leaked, or left an older key active');
    $mcp->revoke();
    checkMcp(!$mcp->allows('Bearer '.$new,$later) && !$mcp->status($now)['active']
        && (new FleetReviewAccess($db))->allows('Bearer '.$review,$now),
        'revocation did not remain scoped to MCP');

    $settings=$db->settings();
    $node=['mode'=>'live','edge'=>true,'threshold'=>3,'hostKey'=>$secret,'pgToken'=>$secret,'password'=>$secret];
    $settings['nodes']=['doko'=>$node+['name'=>'8gb-doko'],'other'=>$node+['name'=>'8gb-doko-2']];
    $db->saveSettings($settings);
    $db->set('state:doko',['ip'=>'1.1.1.1','at'=>$now,'signal'=>'healthy','rotationLocal'=>[
        'service'=>'active','mem_available_pct'=>12,'syn_recv_host'=>62,'password'=>$secret,
    ]]);
    $db->set('job:doko',['stage'=>'dns','new'=>'1.1.1.2','old'=>'1.1.1.1','token'=>$secret]);
    $db->set('float-verify-input:42',['fid'=>42,'ip'=>'1.1.1.2','next'=>$now,'error'=>'در انتظار آزاد شدن رزرو تعویض IP.']);
    $db->set('inventory',['at'=>$now,'floats'=>[['id'=>42,'name'=>'Monitor-test','ip'=>'1.1.1.2','server'=>null,'zone'=>'eu-central','blocked'=>false]]]);
    $db->recordFilteredFloat('fixture-filter-history','1.1.1.2',42,'8gb-doko','live',$now-300);
    (new ServerTelemetry($db))->write('edge:doko',$now-600,['ram'=>52,'cpu'=>0.8,'rx'=>40000000,'tx'=>35000000],true);
    Diagnostics::write($base,'fleet.rotation_health',['node'=>'8gb-doko',
        'local'=>['service'=>'active','syn_recv_host'=>62,'password'=>$secret],'detail'=>$secret]);
    Diagnostics::write($base,'fleet.rotation_health',['node'=>'8gb-doko-2','local'=>['service'=>'active','syn_recv_host'=>14]]);
    $now=time();

    $rpc=static function(string $method,array $params=[],?int $id=1,string $version='2025-11-25',?string $nameHeader=null)
        use($mcp,$now): array {
        $post=['jsonrpc'=>'2.0','method'=>$method,'params'=>(object)$params];
        if ($id!==null) { $post['id']=$id; }
        return $mcp->request(json_encode($post,JSON_THROW_ON_ERROR),$version,$method,$nameHeader,$now);
    };
    [$status,$initialize]=$rpc('initialize',['protocolVersion'=>'2025-06-18'],version:'');
    checkMcp($status===200 && $initialize['result']->protocolVersion==='2025-06-18'
        && $rpc('notifications/initialized',id:null)===[202,null],'legacy handshake or notification failed');
    [$status,$result]=$rpc('tools/list');
    checkMcp($status===200 && count($result['result']->tools)===5 && array_reduce($result['result']->tools,
        static fn($ok,$tool)=>$ok && $tool['annotations']['readOnlyHint'],true),'tool discovery has an unexpected capability');
    [$status,$discover]=$rpc('server/discover',version:'2026-07-28');
    checkMcp($status===200 && $discover['result']->supportedVersions[0]==='2026-07-28','modern discovery failed');
    $meta=(object)['io.modelcontextprotocol/protocolVersion'=>'2026-07-28'];
    $modernArgs=['_meta'=>$meta,'name'=>'get_monitor_status'];
    checkMcp($rpc('tools/call',$modernArgs,version:'2026-07-28',nameHeader:'get_active_operations')[1]['error']['code']===-32020
        && $rpc('tools/call',$modernArgs,version:'2026-07-28',nameHeader:'get_monitor_status')[0]===200,'modern tool metadata not checked');
    checkMcp($rpc('tools/list',version:'2060-01-01')[1]['error']['code']===-32022
        && $mcp->request('[]','',null,null,$now)[0]===400,'invalid versions or JSON-RPC batches accepted');

    $call=static function(string $name,array $args=[]) use($rpc,$secret): array {
        [$status,$response]=$rpc('tools/call',['name'=>$name,'arguments'=>(object)$args]);
        $reply=json_encode($response,JSON_THROW_ON_ERROR);
        checkMcp($status===200 && empty($response['result']->isError) && !str_contains($reply,$secret),
            'tool returned an error or private fixture: '.$name);
        return (array)$response['result']->structuredContent;
    };
    $statusView=$call('get_monitor_status',['node'=>'8gb-doko']);
    checkMcp(array_keys($statusView['nodes'])===['8gb-doko']
        && $statusView['nodes']['8gb-doko']['lastRecoveryHealth']['syn_recv_host']===62,'server status is incomplete');
    $operations=$call('get_active_operations');
    checkMcp($operations['nodes']['8gb-doko']['rotation']['stage']==='dns'
        && $operations['floating']['verification'][0]['reason']==='rotation-reservation','active queue state missing');
    $logs=$call('read_diagnostics',['category'=>'haproxy','node'=>'8gb-doko','limit'=>1]);
    checkMcp(count($logs['entries'])===1 && $logs['entries'][0]['data']['local']['syn_recv_host']===62,
        'HAProxy diagnostics missing or server filter failed');
    $metrics=$call('get_server_metrics',['target'=>'8gb-doko','hours'=>1]);
    checkMcp($metrics['summary']['ram']===52.0 && !isset($metrics['series']),'memory history missing or series was returned by default');
    $floating=$call('list_floating_ips',['ip'=>'1.1.1.2']);
    checkMcp($floating['items'][0]['id']===42 && $floating['filterHistory'][0]['source']==='live',
        'floating inventory or filtering history not exposed');
    checkMcp($rpc('tools/call',['name'=>'restart_haproxy'])[1]['error']['code']===-32602
        && $rpc('tools/call',['name'=>'read_diagnostics','arguments'=>(object)['hours'=>73]])[1]['error']['code']===-32602
        && $db->get('job:doko')['stage']==='dns','mutation tool or unbounded parameters accepted');
    echo "PASS MCP authorization, legacy and modern protocol, read-only tools, diagnostics and secret exclusion\n";
} finally {
    unset($call,$rpc,$mcp,$db);
    foreach (glob($dir.'/diagnostics/*')?:[] as $file) { unlink($file); }
    if (is_dir($dir.'/diagnostics')) { rmdir($dir.'/diagnostics'); }
    foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
    rmdir($dir);
}
