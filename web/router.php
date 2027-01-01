<?php
declare(strict_types=1);
umask(0077);
ini_set('display_errors','0');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'self' 'unsafe-inline'");
header('Referrer-Policy: no-referrer');
$host=$_SERVER['HTTP_HOST']??'';
if (PHP_SAPI!=='cli-server' || !in_array($_SERVER['REMOTE_ADDR'],['127.0.0.1','::1'],true)) {
    http_response_code(403); exit;
}
$configFile=getenv('MONITOR_BOT_CONFIG') ?: '/etc/monitor-bot/config.php';
$originFile=dirname($configFile).'/web-origin';
$publicOrigin=is_file($originFile) ? trim((string)@file_get_contents($originFile)) : '';
$viaHttps=$publicOrigin!=='' && hash_equals($publicOrigin,'https://'.$host);
if (!$viaHttps && !preg_match('/^(127\.0\.0\.1|localhost):[0-9]{1,5}$/D',$host)) {
    http_response_code(403); exit;
}
$expectedOrigin=$viaHttps ? $publicOrigin : 'http://'.$host;
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$assets=['/'=>'text/html; charset=utf-8','/panel.js'=>'application/javascript','/panel.css'=>'text/css','/vazirmatn.woff2'=>'font/woff2'];
$assets+=['/inventory.js'=>'application/javascript','/vendor/xterm.js'=>'application/javascript','/vendor/xterm.css'=>'text/css'];
$assets['/telemetry.js']='application/javascript';
$assets['/review']='text/html; charset=utf-8';
$assets['/review.js']='application/javascript';
if (isset($assets[$path])) {
    $asset=match($path) {'/'=>'/index.html','/review'=>'/review.html',default=>$path};
    header('Content-Type: '.$assets[$path]); readfile(__DIR__.$asset); exit;
}
header('Content-Type: application/json; charset=utf-8');
function respond(array $reply,int $code=200): never {
    http_response_code($code);
    echo json_encode($reply,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
$review=in_array($path,['/review/status','/review/diagnostics'],true);
$mcp=$path==='/mcp';
if ($review && ($_SERVER['REQUEST_METHOD']!=='GET' || (!$viaHttps && $publicOrigin!==''))) {
    respond(['error'=>'درخواست مجاز نیست.'],403);
}
if ($mcp && ((!$viaHttps && $publicOrigin!=='') || (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN']!==$expectedOrigin))) {
    respond(['error'=>'Invalid MCP origin.'],403);
}
if ($mcp && ($_SERVER['QUERY_STRING']??'')!=='') { respond(['error'=>'MCP does not accept query parameters.'],400); }
if (!$mcp && !$review && ($path!=='/api' || $_SERVER['REQUEST_METHOD']!=='POST' || ($_SERVER['HTTP_ORIGIN']??'')!==$expectedOrigin
    || ($_SERVER['CONTENT_TYPE']??'')!=='application/json' || (int)($_SERVER['CONTENT_LENGTH']??0)>131072)) {
    respond(['error'=>'درخواست مجاز نیست.'],403);
}
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/server-inventory.php';
require dirname(__DIR__).'/src/pasarguard-observer.php';
require dirname(__DIR__).'/src/fleet-review-access.php';
require dirname(__DIR__).'/src/panel-mcp.php';
try {
    $authorization=$_SERVER['HTTP_AUTHORIZATION']??'';
    if ($review && !preg_match('/^Bearer [0-9a-f]{64}$/D',$authorization)) {
        respond(['error'=>'لینک بررسی معتبر نیست یا منقضی شده.'],401);
    }
    [$config]=application();
    $db=new FleetStore($config);
    if ($mcp) {
        $endpoint=new PanelMcp($db);
        $now=time();
        if (!$endpoint->allows($authorization,$now)) {
            header('WWW-Authenticate: Bearer realm="Monitor Bot MCP"');
            respond(['error'=>'MCP access token is missing, invalid or expired.'],401);
        }
        if ($_SERVER['REQUEST_METHOD']!=='POST') {
            header('Allow: POST');
            respond(['error'=>'This MCP endpoint returns JSON responses to POST.'],405);
        }
        $mediaType=strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'',2)[0]));
        if ($mediaType!=='application/json') { respond(['error'=>'Use application/json for MCP requests.'],415); }
        $body=file_get_contents('php://input',false,null,0,32769);
        if ($body===false || strlen($body)>32768) { respond(['error'=>'MCP request exceeds 32 KiB.'],413); }
        [$code,$reply]=$endpoint->request($body,$_SERVER['HTTP_MCP_PROTOCOL_VERSION']??'',
            $_SERVER['HTTP_MCP_METHOD']??null,$_SERVER['HTTP_MCP_NAME']??null,$now);
        if ($reply===null) { http_response_code($code); header('Content-Length: 0'); exit; }
        respond($reply,$code);
    }
    if ($review) {
        $access=new FleetReviewAccess($db);
        $now=time();
        $scope=$access->scope($authorization,$now);
        if ($scope===null) {
            respond(['error'=>'لینک بررسی معتبر نیست یا منقضی شده.'],401);
        }
        if ($path==='/review/diagnostics') {
            if ($scope!=='diagnostics') { respond(['error'=>'این لینک فقط برای مشاهدهٔ وضعیت است.'],403); }
            respond((new FleetReviewDiagnostics($db))->read($_GET,$now));
        }
        respond($access->snapshot($now,$scope==='diagnostics'));
    }
    $d=json_decode(file_get_contents('php://input',false,null,0,131073),true,24,JSON_THROW_ON_ERROR);
    $action=$d['action']??'';
    session_name($viaHttps?'__Host-monitor_fleet':'monitor_fleet');
    ini_set('session.use_strict_mode','1');
    session_save_path($config['data_dir']);
    session_start(['cookie_path'=>'/','cookie_secure'=>$viaHttps,'cookie_httponly'=>true,
        'cookie_samesite'=>'Strict','gc_maxlifetime'=>3600]);
    if ($action==='login') {
        $attempts=array_values(array_filter($db->get('attempts'),fn($x)=>$x>time()-300));
        ensureFleet(count($attempts)<8,'تلاش زیاد بود. پنج دقیقه صبر کنید.');
        $hash=trim(file_get_contents(dirname($config['fleet_key']).'/web.hash'));
        if (!password_verify($d['password']??'',$hash)) {
            $db->set('attempts',[...$attempts,time()]); respond(['error'=>'رمز ورود نادرست است.'],401);
        }
        $db->set('attempts',[]); session_regenerate_id(true);
        $_SESSION=['start'=>time(),'last'=>time(),'csrf'=>bin2hex(random_bytes(24)),'version'=>hash('sha256',$hash)];
    }
    if (time()-($_SESSION['last']??0)>3600 || time()-($_SESSION['start']??0)>28800
        || ($_SESSION['version']??'')!==hash('sha256',trim(file_get_contents(dirname($config['fleet_key']).'/web.hash')))) {
        respond(['error'=>'وارد حساب شوید.'],401);
    }
    $_SESSION['last']=time();
    if ($action==='session' || $action==='login') { respond(['csrf'=>$_SESSION['csrf']]); }
    ensureFleet(hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF']??''),'نشست معتبر نیست.');
    $terminalOwner=hash('sha256',session_id().':'.$_SESSION['csrf']);
    if ($action==='logout') {
        session_destroy();
        try { (new ServerInventory($db))->run('terminal-reset',[],$terminalOwner); } catch (Throwable) {}
        respond(['ok'=>true]);
    }
    session_write_close();
    if (in_array($action,['mcp-access-status','mcp-access-issue','mcp-access-revoke'],true)) {
        $access=new PanelMcp($db);
        $url=($publicOrigin?:$expectedOrigin).'/mcp';
        if ($action==='mcp-access-issue') {
            $duration=$d['duration']??'24h';
            ensureFleet(in_array($duration,['24h','permanent'],true),'مدت اعتبار کلید MCP نامعتبر است.');
            respond($access->issue(time(),$duration==='permanent')+['url'=>$url]);
        }
        if ($action==='mcp-access-revoke') { $access->revoke(); }
        respond($access->status(time())+['url'=>$url]);
    }
    if (in_array($action,['review-access-status','review-access-issue','review-access-revoke'],true)) {
        $access=new FleetReviewAccess($db);
        if ($action==='review-access-revoke') { $access->revoke(); }
        if ($action==='review-access-issue') {
            $grant=$access->issue(time(),($d['diagnostics']??false)===true);
            respond(['expires'=>$grant['expires'],'diagnostics'=>$grant['diagnostics'],
                'url'=>$expectedOrigin.'/review#'.$grant['token']]);
        }
        respond($access->status(time()));
    }
    if ($action==='inventory-catalog' || $action==='inventory-refresh-sub') {
        $catalog=new FleetCatalog($db);
        if ($action==='inventory-refresh-sub') { $catalog->refresh($d['panel']??'',$d['url']??''); }
        $view=$catalog->view();
        respond($view+['profiles'=>$catalog->profiles($view['entries'])]);
    }
    if ($action==='float-profile') {
        (new FleetCatalog($db))->profile($d['id']??'',$d);
        respond(['message'=>'تنظیم کانفیگ و سیاست بازآزمایی ذخیره شد.']);
    }
    if ($action==='telemetry-settings') {
        respond((new PasarGuardObserver($db))->configure($d['panel']??'',$d));
    }
    if ($action==='telemetry-nodes') {
        $observer=new PasarGuardObserver($db);
        if (($d['visible']??false)===true) { $observer->noteViewer(time()); }
        $panels=$observer->view();
        $edges=[];
        foreach ($db->settings()['nodes'] as $id=>$node) {
            if (empty($node['edge'])) { continue; }
            $state=$db->get('state:'.$id);
            $edges[]=['id'=>$id,'key'=>'edge:'.$id,'name'=>$node['name'],'sample'=>$state['edge']??[]];
        }
        respond(compact('panels','edges')+['automation'=>(new AutomationPause($config['data_dir']))->status()]);
    }
    if ($action==='telemetry-history') {
        $key=$d['key']??'';
        ensureFleet(is_string($key) && preg_match('/^(?:pg:p[12]:[0-9a-f]{16}:[0-9]{1,20}|(?:ssh|edge):[a-zA-Z0-9_-]{1,64})$/D',$key),'مقصد نمودار معتبر نیست.');
        respond((new ServerTelemetry($db))->history($key,(int)($d['from']??0),(int)($d['until']??0),time(),($d['compare']??false)===true));
    }
    if ($action==='telemetry-fleet') {
        $hours=$d['hours']??24;
        ensureFleet(is_int($hours) && in_array($hours,[6,24,72,168],true),'بازهٔ ترافیک معتبر نیست.');
        respond((new ServerTelemetry($db))->fleetHistory((new PasarGuardObserver($db))->view(),$hours,time(),($d['compare']??true)===true));
    }
    if (str_starts_with($action,'inventory-') || str_starts_with($action,'terminal-')) {
        respond((new ServerInventory($db))->run($action,$d,$terminalOwner));
    }
    if ($action==='diagnostics-download') {
        $nodes=[];
        foreach ($db->settings()['nodes'] as $node) {
            $nodes[]=array_intersect_key($node,array_flip(['name','hosts','dns','mode','edge','iface','threshold','reloads','drop','rebootOnOutage']));
        }
        Diagnostics::download($config,['fleet_nodes'=>$nodes,'fleet_last_beat'=>$db->get('beat',0),
            'cdn_domains'=>$config['domains'],'cdn_monitor_max_age'=>$config['max_sample_age']??null],(int)($d['hours']??24));
    }
    respond((new FleetPanel($db))->run($action,$d));
} catch(Throwable $e) {
    if ($mcp) { respond(['error'=>'The MCP endpoint is temporarily unavailable.'],503); }
    if ($review) {
        if ($e instanceof FleetError) { respond(['error'=>$e->getMessage()],400); }
        respond(['error'=>'گزارش بررسی در دسترس نیست.'],503);
    }
    if (isset($config) && in_array($action??'',['inventory-catalog','inventory-refresh-sub','float-profile'],true)) {
        Diagnostics::write($config,'subscription.request_error',['action'=>$action]+Diagnostics::error($e));
    }
    respond(['error'=>$e->getMessage()==='BUSY'?'ربات مشغول است. چند ثانیه دیگر تلاش کنید.':FleetEngine::error($e)],400);
}
