<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$lock=fopen($base['data_dir'].'/fleet-worker.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { exit; }
$last=$stock=$clean=$revision=-1; $feeds=[]; $health=[];
while(true) {
    $start=time(); $cfg=$db->settings(); $api=new FleetApi($cfg,FleetStore::applyCdn($base,$cfg));
    $engine=new FleetEngine($db,$api);
    if ($revision!==$cfg['revision']) { $stock=$last=-1; $revision=$cfg['revision']; }
    $interval=in_array('live',array_column($cfg['nodes'],'mode'),true)?8:50;
    if ($cfg['nodes'] && $start-$last>=$interval) {
        $last=$start;
        foreach(['p1','p2'] as $p) {
            $started=microtime(true);
            try { $feeds[$p]=$api->panel($p); $health[$p]='متصل'; $error=null; }
            catch(Throwable $e) {
                if ($start-(int)($feeds[$p]['now']??0)>60) { $feeds[$p]=[]; }
                $health[$p]=FleetEngine::error($e);
                $error=Diagnostics::error($e);
            }
            Diagnostics::write($base,'fleet.feed',['panel'=>$p,'generated_at'=>(int)($feeds[$p]['now']??0),
                'configs'=>count($feeds[$p]['configs']??[]),'duration_ms'=>(int)round((microtime(true)-$started)*1000),
                'status'=>$health[$p],'error'=>$error,'from_cache'=>$error!==null && !empty($feeds[$p])]);
        }
    }
    if ($cfg['hetzner'] && $start-$stock>=300) {
        $stock=$start;
        try { $engine->refreshPool(); $health['hetzner']='متصل'; }
        catch(Throwable $e) {
            $health['hetzner']=FleetEngine::error($e);
            Diagnostics::write($base,'fleet.pool_error',Diagnostics::error($e)+['detail'=>$health['hetzner']]);
        }
    }
    $db->set('health',$health);
    try {
        $db->locked(function() use ($db,$engine,$feeds,$revision) {
            if ($revision===$db->settings()['revision']) { $engine->tick($feeds,time()); }
        });
    } catch (FleetError) { /* A settings update holds the lock. */ }
    $db->set('beat',time());
    foreach($db->sql('SELECT * FROM events WHERE sent=0 ORDER BY id LIMIT 4')->fetchAll() as $e) {
        try {
            (new Network($base,8))->telegram('sendMessage',['chat_id'=>$base['telegram_chat_id'],
                'text'=>'🖥 '.$e['node']."\n".$e['msg'],'reply_markup'=>['inline_keyboard'=>[[
                    ['text'=>'سرورها','callback_data'=>'fleet:list'],['text'=>'گزارش‌ها','callback_data'=>'fleet:report']
                ]]]]);
            $db->sql('UPDATE events SET sent=1 WHERE id=?',[$e['id']]);
            Diagnostics::write($base,'fleet.announcement',['node'=>$e['node'],'kind'=>$e['kind'],'result'=>'sent']);
        } catch(Throwable $error) {
            Diagnostics::write($base,'fleet.announcement',['node'=>$e['node'],'kind'=>$e['kind'],'result'=>'queued']+Diagnostics::error($error));
            break;
        }
    }
    if ($start-$clean>=3600) {
        $db->sql('DELETE FROM metrics WHERE at<?',[$start-172800]);
        $db->sql('DELETE FROM events WHERE at<?',[$start-180*86400]);
        $clean=$start;
    }
    sleep(max(1,8-(time()-$start)));
}
