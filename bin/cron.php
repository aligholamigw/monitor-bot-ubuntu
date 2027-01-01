<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
umask(0077);
try {
    [$config, $store, $api] = application();
    $runner = fopen($config['data_dir'] . '/runner.lock', 'c');
    if (!$runner || !flock($runner, LOCK_EX | LOCK_NB)) { exit(0); }
    unset($store, $api);
    $automation = new AutomationPause($config['data_dir']);
    // One bounded minute slice. Sleep without the state lock, so webhooks can respond.
    $until = microtime(true) + 50;
    do {
        $iteration = microtime(true);
        try {
            $run=function(bool $observeOnly) use ($automation,$until) {
                [$config, $store, $api] = application(max(0.5, min(32, $until - microtime(true))));
                $app = new App($config, $store, $api);
                $now = time();
                if ($now - ($app->state['last_monitor_poll'] ?? 0) >= 60 || $app->state['live']['needs_monitor']) {
                    $app->state['last_monitor_poll'] = $now;
                    $app->state['live']['needs_monitor'] = false;
                    try { $app->tick($now,$observeOnly?null:$automation,$observeOnly); }
                    finally {
                        $state=$app->state;
                        $targets=[];
                        foreach ($state['targets'] as $domain=>$target) {
                            $targets[$domain]=array_intersect_key($target,array_flip(['samples','rotation_note','current_ip','not_before','changed_at','awaiting_health']));
                            $targets[$domain]['pending']=array_intersect_key($target['pending']??[],array_flip(['old','new','attempts','eligible_until','live_retry_after']));
                        }
                        Diagnostics::write($config,'cdn.round',['mode'=>$state['dry_run']?'dry_run':'live','paused'=>$state['paused'],
                            'threshold'=>$state['threshold'],'operator_policy'=>$config['operator_policy'],'targets'=>$targets,
                            'connections'=>$state['connection']??[], 'pool'=>array_count_values(array_column($state['pool'],'status')),
                            'scan_paused'=>$state['scan']['paused'],'manual_paused'=>$state['manual']['paused']]);
                    }
                }
                $manual=$observeOnly && isset($config['fleet_key']) && FleetFloatScan::pausedBatch(new FleetStore($config));
                if ($manual || (!$observeOnly && !$automation->paused())) { $app->liveStep(time(),$observeOnly); }
                if ($observeOnly || $automation->paused()) { $app->save(); }
                else { $app->flush(); }
                return !$observeOnly || $manual;
            };
            if (!$automation->run(fn()=>$run(false)) && !$run(true)) { break; }
        } catch (Throwable $e) {
            if ($e->getMessage() !== 'BUSY') { throw $e; }
        }
        $sleep = max(0, 10 - (microtime(true) - $iteration));
        if (microtime(true) + $sleep + 0.5 >= $until) { break; }
        if ($sleep > 0) { usleep((int)($sleep * 1000000)); }
    } while (microtime(true) < $until);
} catch (Throwable $e) {
    if ($e->getMessage() === 'BUSY') { exit(0); }
    Diagnostics::write($config??[],'cdn.runner_error',Diagnostics::error($e));
    fwrite(STDERR, date('c') . ' Cron failed (' . get_class($e) . "). Check configuration, data directory and APIs.\n");
    exit(1);
}
