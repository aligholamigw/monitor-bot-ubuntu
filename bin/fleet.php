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
    $interval=in_array('live',array_column($cfg['nodes'],'mode'),true)?20:50;
    if ($cfg['nodes'] && $start-$last>=$interval) {
        $last=$start;
        foreach(['p1','p2'] as $p) {
            try { $feeds[$p]=$api->panel($p); $health[$p]='متصل'; }
            catch(Throwable $e) { $feeds[$p]=[]; $health[$p]=FleetEngine::error($e); }
        }
    }
    if ($cfg['hetzner'] && $start-$stock>=300) {
        $stock=$start;
        try { $engine->refreshPool(); $health['hetzner']='متصل'; }
        catch(Throwable $e) { $health['hetzner']=FleetEngine::error($e); }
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
        } catch(Throwable) { break; }
    }
    if ($start-$clean>=3600) {
        $db->sql('DELETE FROM metrics WHERE at<?',[$start-172800]);
        $db->sql('DELETE FROM events WHERE at<?',[$start-180*86400]);
        $clean=$start;
    }
    sleep(max(1,10-(time()-$start)));
}
