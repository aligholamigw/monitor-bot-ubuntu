<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/src/bootstrap.php';
umask(0077);
[$base]=application();
$db=new FleetStore($base);
$lock=fopen($base['data_dir'].'/fleet-worker.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { exit; }
$automation=new AutomationPause($base['data_dir']);
$stock=$clean=$revision=-1; $health=[];
while(true) {
    $start=time();
    $automation->run(function() use ($automation,$db,$base,$start,&$stock,&$clean,&$revision,&$health) {
        $cfg=$db->settings(); $api=new FleetApi($cfg,FleetStore::applyCdn($base,$cfg));
        $engine=new FleetEngine($db,$api,$automation);
        if ($revision!==$cfg['revision']) { $stock=-1; $revision=$cfg['revision']; }
        $feeds=[];
        foreach (['p1','p2'] as $p) {
            $feed=$db->get('feed:'.$p);
            $current=($feed['revision']??null)===$revision && ($feed['at']??0)>=$start-65;
            $feeds[$p]=$current?$feed['data']:[];
            $health[$p]=$current?$feed['status']:'در انتظار دریافت نمونهٔ تازه';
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
        if ($automation->paused()) { return; }
        try {
            $db->locked(function() use ($db,$engine,$feeds,$revision) {
                if ($revision===$db->settings()['revision']) { $engine->tick($feeds,time()); }
            });
        } catch (FleetError) { /* A settings update holds the lock. */ }
        $db->set('beat',time());
        foreach($db->sql('SELECT * FROM events WHERE sent=0 ORDER BY id LIMIT 4')->fetchAll() as $e) {
            if ($automation->paused()) { return; }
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
            (new ServerTelemetry($db))->trim($start);
            $db->sql('DELETE FROM metrics WHERE at<?',[$start-172800]);
            $db->sql('DELETE FROM events WHERE at<?',[$start-180*86400]);
            $clean=$start;
        }
    });
    sleep(max(1,8-(time()-$start)));
}
