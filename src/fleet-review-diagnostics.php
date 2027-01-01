<?php
declare(strict_types=1);

final class FleetReviewDiagnostics
{
    private const EVENTS=[
        'live'=>['cdn.live_wait','cdn.live_submit','cdn.live_submit_error','cdn.live_poll_error',
            'cdn.live_checks','cdn.live_verdict','fleet.live_checks','fleet.live_result','fleet.scan_wait','fleet.verification_target_wait'],
        'connection'=>['api.http','fleet.feed','ssh.result','fleet.pool','fleet.pool_error','telemetry.worker',
            'subscription.read_error','subscription.daily_error'],
        'fleet'=>['fleet.round','fleet.event','fleet.scan_approved','fleet.review_error','fleet.float_free_delete',
            'fleet.rotation_health','fleet.rotation_health_error','fleet.rotation_restart_error','fleet.local_health',
            'fleet.local_health_error','fleet.outage_probe','fleet.edge_first_health','fleet.edge_first_error','fleet.outage_reload_error',
            'fleet.floating_sync','fleet.floating_sync_error','fleet.reboot_wait',
            'fleet.manual_rotate_pending','fleet.manual_reboot_unknown','fleet.scan_delete_error','fleet.scan_worker','fleet.review_worker',
            'fleet.server_switch_dns_pending','fleet.retired_socket_drain','fleet.retired_socket_drain_error','fleet.scan_archived'],
        'cdn'=>['cdn.match','cdn.dns_request','cdn.dns_error','cdn.dns_read_error','cdn.emergency_error',
            'cdn.round','cdn.runner_error'],
        'haproxy'=>['fleet.rotation_health','fleet.rotation_health_error','fleet.rotation_restart_error',
            'fleet.local_health','fleet.local_health_error','fleet.edge_first_health','fleet.edge_first_error','fleet.outage_probe',
            'fleet.outage_reload_error','fleet.reboot_wait','fleet.event','ssh.result',
            'fleet.retired_socket_drain','fleet.retired_socket_drain_error'],
    ];
    private const CHECKS=['connect','upload','download','jitter'];
    private const COLORS=['green','yellow','orange','red','unknown','pending'];
    private const PURPOSES=['manual','scan','preflight','floating'];
    private const STAGES=['creating','scanning','submitting','running','assigning','checking','testing',
        'verifying','restoring','pending','hold','paused','stopping','finalizing','complete','done','failed',
        'ready','direct','edge_unavailable','recovered','batch-publish','unassigned-new'];
    private const DECISIONS=['monitor','rotate','error','waiting_for_new_domain','waiting_for_reboot_restore',
        'waiting_for_pasarguard','full_outage','check_owned_addresses','check_haproxy_health','no_filter_pattern',
        'await_independent_rounds','automatic_rotation_off','recovery_grace','rotation_retry_delay','rotation_eligible'];
    private const KINDS=['rotate','recover','emergency-on','emergency-off','rotation-haproxy-restart',
        'rotation-haproxy-unconfirmed','rotation-stable','rotation-watch-timeout','reboot-request',
        'reboot-restored','reboot-healthy','outage-restart','outage-reload','outage','repair','reboot-timeout',
        'edge-first-warning','edge-first-recovered','floating-cleanup','float-verify-reservation-reclaimed','server-switch'];
    private const OPERATIONS=['status','live','live_poll','dns','getUpdates','getFile','answerCallbackQuery',
        'sendMessage','sendRichMessage','editMessageText','other','request','boot_id','haproxy_health',
        'persist_floating','pasarguard_swap','restart_haproxy','haproxy_first_data','haproxy_retired_sockets','configure_ip','check'];
    private const NUMBERS=['http','curl','retry_after','duration_ms','used','limit','done','attempt','generated_at',
        'configs','servers','free','assigned','exit_code','threshold','streak','streak_before','drop_percent','low_reads',
        'grace_until','retry_at','capacity','observed_at','observed_used','scan_ceiling','blocked_until',
        'floating_wait_until','submit_at','created_at','poll_at','goal','built','green','red','review','unknown',
        'skipped','published','deleted','at','matched','eligible','closed','listeners','mem_before_kib','mem_after_kib'];
    private const FLAGS=['from_cache','matches','proxied','paused','scan_paused','manual_paused','audited','before_restart',
        'critical','persistent','broad','notify','full','scan_quota_wait','ok'];
    private const ERROR_TYPES=['HttpFailure','JsonException','RuntimeException','FleetError','InvalidArgumentException',
        'PDOException','TypeError','Error'];
    private const SERVICE=['active','inactive','failed','activating','deactivating','reloading','unknown'];

    private array $nodes;

    public function __construct(private FleetStore $db)
    {
        $this->nodes=array_column($db->settings()['nodes'],'name');
    }

    public function read(array $query,int $now): array
    {
        $category=$query['category']??'all';
        $hours=filter_var($query['hours']??'6',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>72]]);
        $until=filter_var($query['until']??$now,FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>$now-7200,'max_range'=>$now]]);
        $target=$query['target']??'';
        $node=$query['node']??'';
        $limit=filter_var($query['limit']??100,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
        ensureFleet(is_string($category) && ($category==='all' || isset(self::EVENTS[$category])) && $hours && $until
            && is_string($target) && ($target==='' || self::ip($target)!==null || self::tag($target)!==null)
            && ($node==='' || in_array($node,$this->nodes,true)) && $limit,
            'بازه، دسته یا شناسهٔ جست‌وجو معتبر نیست.');
        $from=$until-$hours*3600;
        $before=filter_var($query['before']??$until+1,FILTER_VALIDATE_FLOAT);
        ensureFleet($before!==false && is_finite($before) && $before>=$from && $before<=$until+1,'زمان صفحه معتبر نیست.');
        $events=$category==='all'?array_merge(...array_values(self::EVENTS)):self::EVENTS[$category];
        $result=Diagnostics::recent($this->db->base,$before,$from,function(array $entry) use($events,$target,$node,$category): ?array {
            $event=$entry['event']??null;
            if (!in_array($event,$events,true)) { return null; }
            $data=$this->fields(is_array($entry['data']??null)?$entry['data']:[]);
            if ($node!=='' && ($data['node']??null)!==$node) { return null; }
            if ($category==='haproxy' && $event==='ssh.result'
                && !in_array($data['operation']??null,['haproxy_health','restart_haproxy','haproxy_first_data','haproxy_retired_sockets','boot_id'],true)) { return null; }
            if ($event==='fleet.event' && ($data['kind']??null)==='reboot-request') {
                $data['trigger']=array_search($entry['data']['message']??null,FleetEngine::REBOOT_MESSAGES,true)?:'unknown';
            }
            if ($target!=='' && !in_array($target,[...array_values(array_intersect_key($data,
                array_flip(['ip','old','new','dns_ip','monitor_ip','tag']))),...($data['ips']??[])],true)) { return null; }
            return ['ts'=>$entry['ts'],'event'=>$event,'data'=>$data];
        },$limit);
        return ['from'=>$from,'until'=>$until,'category'=>$category]+$result;
    }

    public function liveContext(array $state): array
    {
        $live=$state['live']??[];
        $routes=[];
        foreach (['primary'=>$live,'backup'=>$live['backup']??[]] as $key=>$route) {
            $routes[$key]=['configured'=>!empty($this->db->base[$key==='primary'?'monitor_url':'backup_monitor_url'])]
                +$this->fields(array_intersect_key($route,array_flip(['capacity','limit','observed_at','observed_used',
                    'scan_ceiling','blocked_until','floating_wait_until','submit_at','full','scan_quota_wait'])));
        }
        $jobs=[];
        foreach (['active',...FleetFloatScan::LIVE_SLOTS] as $slot) {
            $job=$live[$slot]??null;
            if (!is_array($job)) { continue; }
            $jobs[]=['slot'=>$slot,'route'=>empty($job['backup'])?'primary':'backup']
                +$this->fields(array_intersect_key($job,array_flip(['ip','tag','domain','phase','purpose','workers','checks','created_at','poll_at'])));
        }
        $connections=[];
        foreach (['status','live'] as $key) {
            $status=$state['connection'][$key]??[];
            $connections[$key]=$this->fields(array_intersect_key($status,array_flip(['at','ok','detail'])));
        }
        $scan=$this->db->get('float-scan');
        return ['routes'=>$routes,'jobs'=>$jobs,'connections'=>$connections,
            'floatingScan'=>$this->fields(array_intersect_key($scan,array_flip([
                'stage','goal','built','green','red','review','unknown','skipped','published','deleted'])))];
    }

    private function fields(array $source): array
    {
        $data=[];
        foreach ($source as $key=>$value) {
            $safe=match ($key) {
                'ip','old','new','dns_ip','monitor_ip'=>self::ip($value),
                'tag'=>self::tag($value),
                'node'=>in_array($value,$this->nodes,true)?$value:null,
                'domain'=>in_array($value,$this->db->base['domains']??[],true)?$value:null,
                'purpose'=>self::choice($value,self::PURPOSES),
                'route'=>self::choice($value,['primary','backup']),
                'panel'=>self::choice($value,['p1','p2']),
                'provider'=>self::choice($value,['monitor','cloudflare','telegram','other']),
                'operation'=>self::choice($value,self::OPERATIONS),
                'method'=>self::choice($value,['GET','POST','PUT','PATCH','DELETE']),
                'verdict'=>self::choice($value,array_column(LiveVerdict::cases(),'name')),
                'answer'=>self::choice($value,['green','red','review','retry']),
                'status'=>$value==='متصل'?'connected':null,
                'kind'=>self::choice($value,self::KINDS),
                'decision'=>self::choice($value,self::DECISIONS),
                'mode'=>self::choice($value,['live','dry_run','off','observe']),
                'signal'=>self::choice($value,['missing','healthy','pattern','outage','outage_suspect','degraded','partial','mixed']),
                'stage','phase'=>self::choice($value,self::STAGES),
                'type'=>self::choice($value,self::ERROR_TYPES),
                'reason','detail'=>self::reason($value),
                'workers'=>is_array($value)?array_values(array_filter(FleetEngine::WORKERS,
                    static fn($worker)=>in_array($worker,$value,true))):null,
                'ips'=>is_array($value)?array_values(array_filter(array_slice($value,0,100),
                    static fn($ip)=>self::ip($ip)!==null)):null,
                'checks'=>self::checks($value),
                'networks','monitorNetworks'=>self::colors($value),
                'votes'=>self::votes($value),
                'probes','metrics'=>self::measurements($key,$value),
                'local','traffic'=>self::resources($value),
                'error'=>is_array($value)?$this->fields(array_intersect_key($value,array_flip(['type','http','curl','retry_after']))):self::reason($value),
                default=>match(true) {
                    in_array($key,self::NUMBERS,true)=>self::number($value),
                    in_array($key,self::FLAGS,true) && is_bool($value)=>$value,
                    default=>null,
                },
            };
            if ($safe!==null) { $data[$key]=$safe; }
        }
        return $data;
    }

    private static function choice(mixed $value,array $allowed): ?string
    {
        return is_string($value) && in_array($value,$allowed,true)?$value:null;
    }

    private static function ip(mixed $value): ?string
    {
        return is_string($value) && filter_var($value,FILTER_VALIDATE_IP)!==false?$value:null;
    }

    private static function tag(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^mb-[0-9a-f]{20}$/D',$value)?$value:null;
    }

    private static function number(mixed $value): int|float|null
    {
        return (is_int($value) || is_float($value)) && is_finite($value)?$value:null;
    }

    public static function reason(mixed $value): ?string
    {
        if (!is_string($value) || $value==='') { return null; }
        if (preg_match('/\b(HTTP|cURL) ([0-9]{1,3})\b/u',$value,$match)) {
            return strtolower($match[1]).'-'.$match[2];
        }
        return match ($value) {
            'سهمیهٔ تست پر است.','سهمیهٔ مجاز تست پر است.'=>'quota',
            'برای تست شناور هر پنج نود باید آماده باشند.'=>'workers-unavailable',
            'پاسخ JSON معتبر نیست.'=>'invalid-json',
            'بودجهٔ درخواست شبکه در این اجرای ربات تمام شد.'=>'request-budget',
            'قالب کانفیگ هنگام تست تغییر کرد'=>'template-changed',
            'نشانی API تست تغییر کرده است.'=>'route-changed',
            'مهلت تست لایو تمام شد.'=>'job-timeout',
            'هویت یا دادهٔ تست Live قابل تأیید نبود.'=>'unverified-result',
            'نتیجهٔ معتبر و کامل دریافت نشد.'=>'incomplete-result',
            'تست شبکه‌ها با معیارهای پذیرش سازگار نبود.'=>'acceptance',
            'اتصال روی شبکهٔ اصلی برقرار است و نتیجهٔ تست‌ها ترکیبی است.'=>'mixed-result',
            'شبکه‌های اصلی نتیجهٔ سبز تأییدشده ندارند.'=>'no-primary-green',
            'در انتظار پایان تعویض فعال همین IP.','در انتظار آزاد شدن رزرو تعویض IP.'=>'rotation-reservation',
            'در انتظار پایان بازآزمایی یا آزادسازی قبلی همین IP.'=>'review-reservation',
            'در انتظار آزاد شدن شناور در هتزنر.','در انتظار تأیید آزاد بودن همین شناور در هتزنر.'=>'provider-assignment',
            'در انتظار بازخوانی منطقهٔ شناور از هتزنر.'=>'provider-location',
            'این IP هنوز در DNS استفاده می‌شود یا پاسخ ناقص است.'=>'dns-in-use-or-unverified',
            default=>str_starts_with($value,'نودهای آماده‌نبوده:')?'workers-unavailable':'unclassified',
        };
    }

    private static function checks(mixed $value): ?array
    {
        if (!is_array($value)) { return null; }
        $checks=[];
        foreach (array_slice($value,0,40) as $check) {
            if (self::choice($check,self::CHECKS)!==null) { $checks[]=$check; continue; }
            if (!is_array($check) || self::choice($check['worker']??null,FleetEngine::WORKERS)===null
                || self::choice($check['name']??null,self::CHECKS)===null) { continue; }
            $checks[]=['worker'=>$check['worker'],'name'=>$check['name'],
                'status'=>self::choice($check['status']??null,['ok','weak','down','blocked','error','timeout','other']),
                'value'=>self::number($check['value']??null)];
        }
        return $checks;
    }

    private static function colors(mixed $value): ?array
    {
        if (!is_array($value)) { return null; }
        return array_filter(array_intersect_key($value,array_flip(FleetEngine::WORKERS)),
            static fn($color)=>self::choice($color,self::COLORS)!==null);
    }

    private static function votes(mixed $value): ?array
    {
        if (!is_array($value)) { return null; }
        $votes=[];
        foreach (FleetEngine::WORKERS as $worker) {
            $vote=$value[$worker]??null;
            if (!is_array($vote)) { continue; }
            $numbers=array_intersect_key($vote,array_flip([
                'ts','red_hosts','up_hosts','degraded_hosts','degraded_at','weak_hosts','weak_at']));
            $votes[$worker]=['state'=>self::choice($vote['state']??null,['up','red','missing'])]
                +array_filter($numbers,static fn($number)=>self::number($number)!==null);
        }
        return $votes;
    }

    private static function measurements(string $type,mixed $value): ?array
    {
        if (!is_array($value)) { return null; }
        $keys=$type==='probes'?self::CHECKS:FleetEngine::WORKERS;
        $data=[];
        foreach ($keys as $key) {
            if (!is_array($value[$key]??null)) { continue; }
            $data[$key]=$type==='probes'?self::colors($value[$key]):array_filter(
                array_intersect_key($value[$key],array_flip(['latency','upload','download','jitter'])),
                static fn($metric)=>self::number($metric)!==null);
        }
        return $data;
    }

    private static function resources(mixed $value): ?array
    {
        if (!is_array($value)) { return null; }
        $data=array_filter(array_intersect_key($value,array_flip(['at','mbps','base','connections','load',
            'memory','mem_available_pct','load_per_cpu','service_memory_bytes','syn_recv_host','syn_sent_host',
            'listen_overflows_host','listen_drops_host'])),
            static fn($metric)=>self::number($metric)!==null);
        $service=self::choice($value['service']??null,self::SERVICE);
        return $service===null?$data:$data+['service'=>$service];
    }
}
