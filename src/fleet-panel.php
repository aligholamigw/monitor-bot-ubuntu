<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-engine.php';

final class FleetPanel {
    public function __construct(public FleetStore $db,private ?FleetApi $providedApi=null) {}
    public static function url(string $url,bool $edge=false): string {
        $url=rtrim(trim($url),'/');
        $pattern=$edge?'~^https://[a-zA-Z0-9.-]+(:[0-9]{1,5})?$~D':'~^https?://[a-zA-Z0-9.-]+(:[0-9]{1,5})?/api/u/[a-zA-Z0-9_-]+/status(\?hours=1)?$~D';
        ensureFleet($url==='' || (filter_var($url,FILTER_VALIDATE_URL) && preg_match($pattern,$url)),'نشانی پنل نادرست است.');
        return $url;
    }
    public static function secret(array $data,string $field,string $fallback=''): string {
        if (!is_string($data[$field]??null) || $data[$field]==='') { return $fallback; }
        $v=$data[$field];
        ensureFleet(strlen($v)<=4096 && !preg_match('/[\x00-\x1f]/',$v),'مقدار واردشده معتبر نیست.');
        return $v;
    }
    public static function node(array $d,array $old=[]): array {
        $n=[];
        foreach (['name','dns','zone','iface','user','auth','mode','hostKey'] as $k) { $n[$k]=trim((string)($d[$k]??'')); }
        foreach(['serverId','threshold','reloads','drop','port'] as $k) { $n[$k]=(int)($d[$k]??0); }
        $n['edge']=!empty($d['edge']); $n['edgeUrl']=self::url($d['edgeUrl']??'',true);
        $n['drainRetiredSockets']=$old['drainRetiredSockets']
            ?? in_array($old['name']??$n['name'],['8gb-doko','8gb-doko-2'],true);
        $n['rebootOnOutage']=$n['edge'] && in_array($d['rebootOnOutage']??$old['rebootOnOutage']??false,[true,'1',1],true);
        $n['hosts']=array_values(array_unique(array_filter(array_map('trim',$d['hosts']??[]))));
        $n['hostKey']=implode(' ',array_slice(preg_split('/\s+/',$n['hostKey']),0,2));
        $same=($old['serverId']??-1)===$n['serverId'] && ($old['hostKey']??'')===$n['hostKey'] && ($old['name']??'')===$n['name'];
        $n['password']=$n['auth']==='password'?self::secret($d,'password',$same?$old['password']:''):'';
        $n['edgeToken']=self::secret($d,'edgeToken',($old['edgeUrl']??'')===$n['edgeUrl']?($old['edgeToken']??''):'');
        if ($n['edge']) {
            $n['pgUrl']=self::url($d['pgUrl']??'',true);
            if ($n['pgUrl']!=='') {
                $n['pgToken']=self::secret($d,'pgToken',($old['pgUrl']??'')===$n['pgUrl']?($old['pgToken']??''):'');
                $n['pgNodeId']=(int)($d['pgNodeId']??0);
                $n['pgNodeName']=trim((string)($d['pgNodeName']??''));
                $n['pgHost']=trim((string)($d['pgHost']??''));
                $n['pgTarget']=trim((string)($d['pgTarget']??''));
                $n['pgSwap']=in_array($d['pgSwap']??false,[true,1,'1'],true);
                $n['pgAfternoon']=in_array($d['pgAfternoon']??false,[true,1,'1'],true);
                $night=(string)($d['pgNight']??'');
                ensureFleet($night==='' || (ctype_digit($night) && (int)$night<=50),'دقیقهٔ زمان‌بندی باید بین صفر تا ۵۰ باشد.');
                $n['pgNight']=$night===''?null:(int)$night;
                ensureFleet($n['pgToken'] && $n['pgNodeId']>0 && $n['pgNodeName']!=='' && strlen($n['pgNodeName'])<=128,
                    'توکن، شناسه و نام دقیق نود پاسارگارد را وارد کنید.');
                ensureFleet((!$n['pgTarget'] && !$n['pgSwap']) || $n['pgHost']!=='','برای ری‌استارت سرویس یا Swap، سرور نود را انتخاب کنید.');
                if ($n['pgTarget']!=='') { PasarGuardMaintenance::restartScript($n['pgTarget']); }
            }
        }
        ensureFleet(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,62}$/D',$n['name']) && $n['hosts'] && count($n['hosts'])<=25,'نام سرور یا فهرست دامنه‌ها نادرست است.');
        foreach($n['hosts'] as $host) { ensureFleet(preg_match('/^p[12]:[a-z0-9.-]+\.[a-z]+$/D',$host)===1,'هر دامنه با p1: یا p2: شروع می‌شود.'); }
        ensureFleet(filter_var($n['dns'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && str_ends_with($n['dns'],'.'.$n['zone'])
            && preg_match('/^[a-z0-9.-]+\.[a-z]+$/D',$n['zone']),'دامنهٔ مرجع با منطقهٔ DNS منطبق نیست.');
        ensureFleet(in_array($n['mode'],['observe','paused','live'],true) && in_array($n['auth'],['key','password'],true)
            && $n['threshold']>=2 && $n['threshold']<=4 && $n['reloads']>=1 && $n['reloads']<=2 && $n['drop']>=20
            && $n['drop']<=90 && $n['port']>=1 && $n['port']<=65535,'مقادیر تنظیمات خارج از محدوده‌اند.');
        if ($n['mode']==='live') {
            ensureFleet($n['serverId']>0 && $n['hostKey']!=='' && (!$n['edge'] || ($n['edgeToken'] && $n['edgeUrl'])), 'اتصال سرور، SSH و پنل را کامل کنید.');
        }
        $n['floor']=time();
        return $n;
    }
    public static function checkUnique(array $nodes): void {
        foreach (['name','dns','serverId'] as $k) {
            $keys=array_filter(array_column($nodes,$k));
            ensureFleet(count($keys)===count(array_unique($keys)),'تخصیص تکراری سرور یا رکورد DNS مجاز نیست.');
        }
        $hosts=[]; $pgNodes=[];
        foreach($nodes as $n) {
            ensureFleet(!array_intersect($hosts,$n['hosts']),'دامنهٔ مانیتورینگ تکراری است.');
            array_push($hosts,...$n['hosts']);
            if (!empty($n['pgToken'])) {
                $mapping=strtolower($n['pgUrl']).'/'.$n['pgNodeId'];
                ensureFleet(!isset($pgNodes[$mapping]),'این نود پاسارگارد قبلاً به سرور دیگری متصل شده است.');
                $pgNodes[$mapping]=true;
                ensureFleet(empty($n['pgHost']) || isset($nodes[$n['pgHost']]),'سرور مقصد نود پاسارگارد در فهرست سرورها نیست.');
            }
        }
    }
    private static function ownsRecord(array $server,array $inv,string $ip): bool {
        return $server['ip']===$ip || count(array_filter($inv['floats'],
            fn($f)=>$f['ip']===$ip && $f['server']===$server['id'] && !$f['blocked']))===1;
    }
    public function probe(array $n,FleetApi $api,?array $context=null): string {
        [$inv,$server,$a]=$context??$this->dnsContext($n,$api);
        ensureFleet(self::ownsRecord($server,$inv,$a['content']),"IP رکورد ".$n['dns']." (".$a['content'].") به ".$server['name']." متصل نیست.");
        $feeds=[];
        foreach ($n['hosts'] as $h) {
            $p=explode(':',$h)[0]; $feeds[$p]??=$api->panel($p);
        }
        $result=FleetEngine::signal($n,$feeds,time());
        ensureFleet($result['ip']===$a['content'] && $result['signal']!=='missing','مانیتورینگ ناقص است یا با DNS تطبیق ندارد.');
        if ($n['edge']) { $api->edge($n); }
        $api->ssh($n,$server);
        return 'ارتباط هتزنر، مانیتورینگ، DNS و SSH تأیید شد.'.($n['edge']?' پنل ترافیک هم پاسخ داد.':'');
    }
    private function dnsContext(array $n,FleetApi $api): array {
        $inv=$api->inventory();
        $server=$api->server($n,$inv);
        return [$inv,$server,$api->record($n)];
    }
    private function domainMove(array $old,array $new,FleetApi $api,array $context): array {
        [$inv,$server,$record]=$context;
        ensureFleet($new['dns']!==$old['dns'] && $new['serverId']===$old['serverId'] && $new['name']===$old['name'],
            'انتقال DNS فقط برای ساب‌دامین جدید روی همان سرور ثبت‌شده انجام می‌شود.');
        $source=$api->record($old);
        ensureFleet(self::ownsRecord($server,$inv,$source['content']),
            'IP دامنهٔ قبلی روی همین سرور تأیید نشد. اتصال DNS و مالکیت شناور را بررسی کنید.');
        return ['from'=>$old['dns'],'to'=>$new['dns'],'server'=>$server['name'],
            'targetIp'=>$source['content'],'recordIp'=>$record['content'],'recordId'=>$record['id'],'sourceId'=>$source['id']];
    }
    private function switchOptions(array $config,string $id,FleetApi $api): array {
        $node=$config['nodes'][$id]??null;
        ensureFleet($node!==null,'پروفایل پایش پیدا نشد.');
        $inventory=$api->inventory();
        $record=$api->record($node);
        $registered=array_column($config['nodes'],'serverId');
        $servers=[];
        foreach ($inventory['servers'] as $server) {
            if ($server['status']!=='running' || !App::publicIPv4($server['ip']) || !$server['zone']
                || in_array($server['id'],$registered,true)) { continue; }
            $ips=[$server['ip']];
            foreach ($inventory['floats'] as $float) {
                if (!$float['blocked'] && $float['server']===$server['id'] && $float['zone']===$server['zone']) {
                    $ips[]=$float['ip'];
                }
            }
            $servers[]=$server+['ips'=>array_values(array_unique($ips))];
        }
        return ['servers'=>$servers,'dns'=>$node['dns'],'ip'=>$record['content'],'record'=>$record['id'],
            'source'=>$node['serverId'],'revision'=>$config['revision'],'edge'=>$node['edge'],'iface'=>$node['iface']];
    }

    private function switchServer(array $config,string $id,array $input,FleetApi $api): array {
        $db=$this->db;
        $old=$config['nodes'][$id]??null;
        ensureFleet($old && ($input['confirm']??false)===true && ($input['source']??null)===$old['serverId']
            && is_int($input['serverId']??null) && $input['serverId']>0 && $input['serverId']!==$old['serverId']
            && is_string($input['ip']??null) && App::publicIPv4($input['ip'])
            && is_string($input['recordIp']??null) && App::publicIPv4($input['recordIp'])
            && is_string($input['record']??null),'مبدأ، مقصد و تأیید سوئیچ را بررسی کنید.');
        ensureFleet(!$db->get('job:'.$id) && !$db->get('reboot:'.$id) && empty($db->get('pg:'.$id)['job']),
            'این پروفایل عملیات ناتمام دارد. ابتدا آن عملیات را تعیین تکلیف کنید.');
        foreach ([$db->get('float-scan'),...FleetFloatScan::activeVerifications($db)] as $run) {
            $busy=($run['node']??null)===$id || ($run['origin']??null)===$id
                || in_array($run['identity'][0]??null,[$old['serverId'],$input['serverId']],true);
            ensureFleet(!$busy || in_array($run['stage']??null,['hold','done'],true),
                'آزمون شناور روی یکی از دو سرور در جریان است.');
        }
        $inventory=$api->inventory();
        $servers=array_column($inventory['servers'],null,'id');
        $target=$servers[$input['serverId']]??null;
        ensureFleet($target!==null,'سرور جایگزین در هتزنر پیدا نشد.');
        $new=self::node(array_replace($old,[
            'name'=>$target['name'],'serverId'=>$target['id'],'mode'=>'observe','rebootOnOutage'=>false,
            'hostKey'=>$input['hostKey']??'','user'=>$input['user']??'root','auth'=>$input['auth']??'key',
            'port'=>$input['port']??22,'iface'=>$input['iface']??'', 'password'=>$input['password']??'',
            'edgeUrl'=>$old['edge']?($input['edgeUrl']??''):'','edgeToken'=>$old['edge']?($input['edgeToken']??''):'',
        ]),array_replace($old,['edgeToken'=>'','edgeUrl'=>'']));
        $config['nodes'][$id]=$new;
        self::checkUnique($config['nodes']);
        $target=$api->server($new,$inventory);
        $ip=$input['ip'];
        $record=$api->record($new);
        $source=$servers[$old['serverId']]??null;
        ensureFleet(self::ownsRecord($target,$inventory,$ip) && $record['id']===$input['record']
            && in_array($record['content'],[$input['recordIp'],$ip],true)
            && ($record['content']===$ip || ($source && self::ownsRecord($source,$inventory,$record['content']))),
            'مالکیت IP یا مقصد فعلی DNS پس از باز کردن فرم تغییر کرده است. فهرست را تازه کنید.');
        ensureFleet($new['edgeUrl']==='' || $new['edgeToken']!=='','توکن پنل HAProxy مقصد را وارد کنید.');
        $api->ssh($new,$target);
        if ($new['edge']) {
            ensureFleet($api->haproxyHealth($new,$target)['service']==='active','سرویس HAProxy روی سرور جایگزین فعال نیست.');
            if ($new['edgeUrl']!=='') { $api->edge($new); }
        }
        if ($ip!==$target['ip']) { $api->ssh($new,$target,$ip); }
        if ($record['content']!==$ip) {
            $fresh=$api->record($new);
            ensureFleet($fresh['id']===$record['id'] && $fresh['content']===$record['content'],'رکورد DNS تغییر کرد. دوباره بررسی کنید.');
            try { $api->patch($new,$record['id'],$ip); }
            catch (Throwable $error) {
                Diagnostics::write($db->base,'fleet.server_switch_dns_pending',['node'=>$old['name']]+Diagnostics::error($error));
            }
            $fresh=$api->record($new);
            ensureFleet($fresh['id']===$record['id'] && $fresh['content']===$ip,
                'تغییر DNS تأیید نشد. فرم را دوباره بررسی کنید.');
        }
        $now=time();
        $new['floor']=$now;
        $new['domainPending']=['ip'=>$ip,'at'=>$now];
        $config['nodes'][$id]=$new;
        $db->db->beginTransaction();
        try {
            $db->saveSettings($config);
            foreach (['state:','floats:','rotation-delays:'] as $key) { $db->set($key.$id,[]); }
            $db->set('server-switch-at:'.$id,$now);
            $db->set('inventory',$inventory);
            $db->set('dns:'.$id,['domain'=>$new['dns'],'ip'=>$ip,'at'=>$now]);
            $db->event($new['name'],'server-switch',$old['name'].' → '.$new['name'].' • '.$new['dns'].' • '.$ip,false);
            $db->db->commit();
        } catch (Throwable $error) {
            $db->db->rollBack();
            throw $error;
        }
        return ['message'=>'سرور جایگزین ثبت شد. تعویض خودکار از تنظیمات سرور و پس از تأیید اتصال فعال می‌شود.'];
    }
    public function snapshot(array $c,array $input): array {
        $view=$input['view']??'';
        $dashboard=$view==='servers';
        $stockView=$view==='stock';
        $db=$this->db; $states=[]; $jobs=[]; $dnsRecords=[]; $inventory=$db->get('inventory');
        foreach(($dashboard || $stockView || !$view)?$c['nodes']:[] as $id=>$n) {
            $jobs[$id]=$db->get('job:'.$id);
            if ($db->get('reboot:'.$id)) { $jobs[$id]['reboot']=true; }
            $cachedDns=$db->get('dns:'.$id);
            if (($cachedDns['domain']??null)===$n['dns']) { $dnsRecords[$id]=$cachedDns; }
            if ($stockView) { continue; }
            $states[$id]=$db->get('state:'.$id);
            if (isset($states[$id]['rotationWatch'])) {
                $states[$id]['rotationWatch']=array_intersect_key($states[$id]['rotationWatch'],
                    array_flip(['stage','confirmed','checkAt','healthyAt']));
            }
            $states[$id]['domain_waiting']=FleetEngine::domainAwaiting($n,$states[$id]);
            $pg=$db->get('pg:'.$id);
            $states[$id]['pasarguard']=['phase'=>$pg['job']['phase']??null,'last'=>$pg['last']??null,'swap'=>$pg['swap']??null];
            $states[$id]['floating_sync']=array_intersect_key($db->get('floats:'.$id),
                array_flip(['at','assigned','missing','unmanaged','error']));
        }
        $quality=$stockView?FleetFloatScan::quality($db,$inventory):[];
        $pool=($dashboard || $stockView || !$view)?FleetEngine::pool($inventory,$c['prefix'],$db->get('used'),$quality):[];
        $inventory['floats']=array_values($inventory['floats']??[]);
        if ($view && !$stockView) { unset($inventory['floats']); }
        $base=$db->base;
        $state=($dashboard || $stockView || $view==='cdn' || !$view)?(new Store($base['data_dir']))->read($base):[];
        $cdn=['targets'=>array_fill_keys($base['domains'],[])];
        if ($dashboard || $view==='cdn' || !$view) { $cdn=self::cdnSummary($base,$state,$dashboard); }
        $report=$dashboard?$db->dashboardReport():(($view==='reports' || !$view)
            ?$db->report((int)($input['days']??14),(string)($input['filter']??'')):[]);
        $metrics=($dashboard || !$view)?$db->sql('SELECT node,CAST(at/60 AS INTEGER)*60 AS t,ROUND(AVG(mbps),1) AS v,ROUND(AVG(base),1) AS b FROM metrics WHERE at>=? GROUP BY node,t ORDER BY t',[time()-3600])->fetchAll():[];
        $pub=dirname($base['fleet_key']).'/id_ed25519.pub';
        $reviews=[];
        foreach (($stockView || !$view)?$db->get('reviews'):[] as $fid=>$review) {
            $reviews[$fid]=array_intersect_key($review,array_flip(['stage','next','at','operation','delete']));
        }
        $reviewHistory=($stockView || !$view)?$db->get('float-review-history'):[];
        $floatScan=$stockView?(new FleetFloatScan($db,new FleetApi($c,$base)))
            ->view((int)($input['scanOffset']??0),$state['live']??[],$inventory,$quality):null;
        $subscriptionsView=$view==='settings'?(new FleetCatalog($db))->view():null;
        $floatProfiles=$stockView?(new FleetCatalog($db))->profiles():[];
        if ($floatProfiles) {
            foreach ($inventory['floats'] as $float) {
                if (!$float['server'] || isset($reviews[$float['id']])) { continue; }
                $retired=$db->get('retired:'.$float['ip']);
                $id=$retired['id']??'';
                if ($id==='' || ($retired['sid']??null)!==$float['server'] || ($retired['fid']??$float['id'])!==$float['id']
                    || ($retired['dns']??null)!==($c['nodes'][$id]['dns']??null) || empty($retired['at'])) { continue; }
                $due=$retired['at']+3600;
                $reviews[$float['id']]=['stage'=>$due>time()?'wait':'recorded','next'=>$due>time()?$due:0];
            }
        }
        return compact('reviews','reviewHistory','floatProfiles','subscriptionsView','floatScan','states','inventory','jobs','pool','cdn','report','metrics','dnsRecords')+['config'=>FleetStore::visible($c),'health'=>$db->get('health'),
            'automation'=>(new AutomationPause($base['data_dir']))->status(),
            'key'=>is_file($pub)?trim(file_get_contents($pub)):'','time'=>time(),'beat'=>$db->get('beat',0),
            'sources'=>[!empty($base['backup_monitor_url']),!empty($base['monitor_url'])]];
    }

    private static function cdnSummary(array $base,array $state,bool $brief): array {
        $cdn=array_intersect_key($state,array_flip(['threshold','paused','dry_run','last_run']));
        $cdn['maxAge']=$base['max_sample_age']??300;
        $cdn['targets']=[];
        foreach($base['domains'] as $domain) {
            $target=$state['targets'][$domain]??[];
            $cdn['targets'][$domain]=array_intersect_key($target,array_flip(['current_ip','samples','rotation_note','changed_at','not_before']));
            $cdn['targets'][$domain]['emergency']=[
                'host'=>$target['emergency_host']??null,
                'active'=>!empty($target['emergency_active']),
                'pending'=>!empty($target['emergency_change']),
                'restoring'=>!empty($target['pending']['from_emergency']),
            ];
        }
        if ($brief) { return $cdn; }
        $cdn+=array_intersect_key($state,array_flip(['scan','manual']));
        $cdn['pool']=array_count_values(array_column($state['pool'],'status'));
        $cdn['ready']=array_keys(array_filter($state['pool'],fn($p)=>$p['status']==='available'));
        $cdn['readyProofs']=[];
        foreach ($cdn['ready'] as $ip) {
            $entry=$state['pool'][$ip];
            if (!empty($entry['monitorNetworks']) || !empty($entry['networks']) || !empty($entry['download_group'])) {
                $cdn['readyProofs'][$ip]=['monitorNetworks'=>$entry['monitorNetworks']??null,'at'=>$entry['verified_at']??null,
                    'group'=>$entry['download_group']??null];
            }
        }
        foreach ($cdn['scan']['ranges']??[] as $i=>$r) {
            $cdn['scan']['ranges'][$i]['id']??=substr(hash('sha256',$r['start'].':'.$r['end']),0,16);
        }
        $cdn['active']=$state['live']['active']['ip']??null;
        $cdn['purpose']=$state['live']['active']['purpose']??null;
        $cdn['manualQueue']=array_keys(array_filter($state['pool'],static fn($ip)=>$ip['status']==='queued'));
        $cdn['manualActive']=($state['live']['active']['purpose']??null)==='manual'?$cdn['active']:null;
        $cdn['manualPhase']=$cdn['manualActive']?($state['live']['active']['phase']??'running'):null;
        $cdn['manualWait']=!empty($cdn['manual']['paused'])?'':($state['live']['waiting']??'');
        $cdn['quota']=$state['live']['observed_used']??0;
        return $cdn;
    }
    public function run(string $action,array $d): array {
        $db=$this->db; $c=$db->settings(); $base=$db->base;
        if ($action==='snapshot') { return $this->snapshot($c,$d); }
        if ($action==='automation-status' || $action==='automation-set') {
            $automation=new AutomationPause($base['data_dir']);
            if ($action==='automation-status') { return ['automation'=>$automation->status()]; }
            ensureFleet(is_bool($d['paused']??null),'وضعیت عملیات خودکار معتبر نیست.');
            if ($automation->paused()!==$d['paused']) { $db->set('float-scan-pause-allow',null); }
            $automation->setPaused($d['paused']);
            $status=$automation->status();
            $message=match($status) {
                'paused'=>'عملیات خودکار متوقف شد.',
                'stopping'=>'شروع کار خودکار جدید متوقف شد. کارهای در جریان در حال پایان‌اند.',
                default=>'عملیات خودکار فعال شد.',
            };
            $db->event('Panel','control',$message,false);
            return ['automation'=>$status,'message'=>$message];
        }
        if ($action==='cdn') {
            $app=new App($base,new Store($base['data_dir']),new Network($base));
            if (($d['cmd']??'')==='emergency') {
                ensureFleet(is_string($d['domain']??null) && is_string($d['value']??null),'مقدار دامنه معتبر نیست.');
                $msg=$app->configureCdnEmergency($d['domain'],$d['value']);
            } elseif (($d['cmd']??'')==='emergency-restore') {
                ensureFleet(($d['confirm']??false)===true && is_string($d['domain']??null)
                    && is_string($d['host']??null) && is_string($d['value']??null),'تأیید و مقصد تغییر DNS لازم است.');
                $msg=$app->setCdnEmergencyIp($d['domain'],$d['host'],trim($d['value']));
            } else {
                if (($d['cmd']??'')==='manual-replace') {
                    ensureFleet(($d['confirm']??false)===true && is_string($d['value']??null),
                        'تأیید پاک‌سازی صف و فهرست جدید لازم است.');
                }
                $msg=$app->panelCommand($d['cmd']??'',trim($d['value']??''));
            }
            $app->save(); $db->event('CDN','control',$msg,false);
            return ['message'=>$msg];
        }
        $id=$d['id']??'';
        $n=$c['nodes'][$id]??null;
        $api=$this->providedApi??new FleetApi($c,$base);
        if ($action==='server-switch-options') { return $this->switchOptions($c,$id,$api); }
        if ($action==='float-test-options') {
            $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
            $inventory=$db->get('inventory');
            $f=array_column($inventory['floats']??[],null,'id')[$fid]??null;
            ensureFleet($f && !$f['blocked'],'شناور در فهرست پیدا نشد. فهرست را بازخوانی کنید.');
            $servers=array_column($inventory['servers']??[],null,'id');
            $nodes=[];
            foreach ($c['nodes'] as $nodeId=>$node) {
                if ($f['server']!==null) {
                    if ($node['serverId']!==$f['server']) { continue; }
                } elseif ($node['mode']!=='live' || $node['user']!=='root' || ($servers[$node['serverId']]['zone']??null)!==$f['zone']) {
                    continue;
                }
                $nodes[]=['id'=>$nodeId,'sid'=>$node['serverId'],'name'=>$node['name'],
                    'automatic'=>FleetFloatScan::automaticTestHost($node)];
            }
            $history=FleetFloatScan::testHistory($db,['floats'=>[$f]])[$fid]??[];
            $last=$history[0]??(FleetFloatScan::quality($db,['floats'=>[$f]])[$fid]??null);
            return ['fid'=>$fid,'ip'=>$f['ip'],'assigned'=>$f['server']!==null,'nodes'=>$nodes,'history'=>$history,'last'=>$last];
        }
        if ($action==='float-pool-test') {
            $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
            ensureFleet(($d['confirm']??false)===true && $fid!==false && $fid>0 && is_string($d['ip']??null),
                'تأیید و شناسهٔ شناور لازم است.');
            ensureFleet(is_string($d['target']??''),'سرور تست نامعتبر است.');
            (new FleetFloatScan($db,$api))->submitPoolCheck($fid,$d['ip'],time(),FleetFloatScan::checks($d['checks']??null),
                $d['target']??'',($d['assigned']??false)===true);
            return ['message'=>'IP در صف بررسی قرار گرفت. نتیجه روی کارت آن نمایش داده می‌شود.'];
        }
        if ($action==='float-pool-test-cancel') {
            $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
            ensureFleet($fid!==false && $fid>0 && is_string($d['ip']??null),'شناسهٔ شناور معتبر نیست.');
            $db->locked(fn()=>(new FleetFloatScan($db,$api))->cancelPoolCheck($fid,$d['ip']));
            return ['message'=>'درخواست بررسی از صف خارج شد.'];
        }
        if ($action==='float-rotate-preview') {
            ensureFleet((bool)$n,'سرور در پایش ثبت نشده است.');
            return (new FleetEngine($db,$api))->manualChoices($id,$n);
        }
        if ($action==='float-scan-options') {
            $catalog=new FleetCatalog($db);
            $servers=$api->inventory()['servers'];
            $registered=array_column($c['nodes'],null,'serverId');
            foreach ($servers as &$server) {
                $server['savedSsh']=FleetFloatScan::hasScanSsh($registered[$server['id']]??[]);
                $server['mode']=$registered[$server['id']]['mode']??null;
            }
            unset($server);
            return $catalog->view(true)+['locations'=>$api->floatingLocations(),'servers'=>$servers,
                'slots'=>max(0,FleetFloatScan::ACCOUNT_LIMIT-$api->floatingCount())];
        }
        if (in_array($action,['float-scan-start','float-scan-probe','float-scan-retest','float-scan-approve','float-scan-stop','float-scan-resume',
            'float-scan-continue','float-scan-finalize','float-scan-archive','float-free-delete','float-free-approve'],true)) {
            return $db->locked(function() use ($db,$api,$c,$action,$d,$id) {
                ensureFleet($db->settings()['revision']===$c['revision'],'تنظیمات سرور تغییر کرده است.');
                $scan=new FleetFloatScan($db,$api);
                if ($action==='float-scan-probe') {
                    ensureFleet(($d['revision']??null)===$c['revision'] && is_string($d['entry']??null)
                        && is_string($d['loc']??null),'تنظیمات یا انتخاب سرور تغییر کرده است. فرم را دوباره باز کنید.');
                    return $scan->probeManual($id,$d['entry'],$d['loc'],time(),is_array($d['ssh']??null)?$d['ssh']:[]);
                }
                if ($action==='float-scan-stop') {
                    ensureFleet(!isset($d['batch']) || is_string($d['batch']),'شناسهٔ دور اسکن نامعتبر است.');
                    $scan->stop(time(),$d['batch']??null);
                    return ['message'=>'ساخت IP جدید متوقف شد. IPهای سالم به مخزن منتقل می‌شوند و بقیه برای بررسی می‌مانند.'];
                }
                if ($action==='float-scan-resume') {
                    $scan->resume(time());
                    $scan->allowWhilePaused();
                    return ['message'=>'بررسی وضعیت عملیات از سر گرفته شد.'];
                }
                ensureFleet(($d['confirm']??false)===true,'تأیید اسکن لازم است.');
                if ($action==='float-scan-archive') {
                    ensureFleet(is_string($d['batch']??null),'شناسهٔ دور اسکن نامعتبر است.');
                    $scan->archiveBatch($d['batch'],time());
                    return ['message'=>'دور قبلی بایگانی شد. اسکن تازه آمادهٔ تنظیم است.'];
                }
                if ($action==='float-scan-continue' || $action==='float-scan-finalize') {
                    ensureFleet(is_string($d['batch']??null),'شناسهٔ دور اسکن نامعتبر است.');
                    if ($action==='float-scan-continue') {
                        $scan->continueBatch($d['batch'],time());
                        $scan->allowWhilePaused();
                        return ['message'=>'همین دور با سقف باقی‌مانده ادامه پیدا می‌کند.'];
                    }
                    $scan->finalize($d['batch'],time());
                    $scan->allowWhilePaused();
                    return ['message'=>'تکمیل دور ثبت شد. بعد از انتقال سالم‌ها، IPهای ردشده و تأییدنشدهٔ همین دور حذف می‌شوند.'];
                }
                if ($action==='float-free-delete' || $action==='float-free-approve') {
                    $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
                    ensureFleet($fid!==false && $fid>0 && is_string($d['ip']??null),'شناسه یا آدرس IP نامعتبر است.');
                    $effective=FleetStore::applyCdn($db->base,$c);
                    $scan=new FleetFloatScan($db,$this->providedApi??new FleetApi($c,$effective));
                    if ($action==='float-free-approve') {
                        $scan->approveFree($fid,$d['ip'],time());
                        return ['message'=>'IP با تأیید شما به فهرست آمادهٔ تحویل اضافه شد.'];
                    }
                    $deleted=$scan->deleteFree($fid,$d['ip'],time());
                    return ['message'=>$deleted?'حذف IP آزاد در هتزنر تأیید شد.':'درخواست حذف ثبت شد. نتیجه از هتزنر بازخوانی می‌شود.'];
                }
                if ($action==='float-scan-retest' || $action==='float-scan-approve') {
                    $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
                    ensureFleet($fid!==false && $fid>0,'شناسهٔ IP نامعتبر است.');
                    $approve=$action==='float-scan-approve';
                    $testedAt=$approve?filter_var($d['testedAt']??null,FILTER_VALIDATE_INT):null;
                    ensureFleet(!$approve || ($testedAt!==false && $testedAt>0),'زمان نتیجه را از کارت IP دوباره دریافت کنید.');
                    $scan->request($fid,$approve?'approve':'retest',time(),$testedAt);
                    return ['message'=>$approve?'تأیید شما برای انتقال به مخزن ثبت شد.':'بازآزمایی IP موجود در صف قرار گرفت.'];
                }
                $count=filter_var($d['count']??0,FILTER_VALIDATE_INT);
                $budget=filter_var($d['budget']??$d['count']??0,FILTER_VALIDATE_INT);
                $manual=($d['selection']??null)==='manual';
                ensureFleet(!$manual || (is_string($d['probe']??null) && $d['probe']!==''),'ابتدا اتصال سرور را بررسی کنید.');
                $scan->start($id,(string)($d['entry']??''),(string)($d['loc']??''),$count===false?0:$count,
                    0,time(),$budget===false?0:$budget,FleetFloatScan::checks($d['checks']??null),
                    ($d['retestFiltered']??false)===true,$manual?$d['probe']:null,is_array($d['ssh']??null)?$d['ssh']:[]);
                return ['message'=>'اسکن شناور ثبت شد.'];
            });
        }
        if ($action==='float-delete') {
            ensureFleet(($d['confirm']??false)===true && is_string($d['ip']??null),'تأیید IP برای حذف لازم است.');
            $db->locked(function() use ($db,$api,$c,$id,$d) {
                ensureFleet($db->settings()['revision']===$c['revision'],'تنظیمات سرور تغییر کرده است. صفحه را تازه کنید.');
                (new FleetReview($db,$api))->manualDelete($id,(int)($d['fid']??0),$d['ip']);
            });
            return ['message'=>'درخواست ثبت شد. حذف بعد از تأیید لغو تخصیص و پاک‌سازی انجام می‌شود.'];
        }
        if ($action==='float-mark-retired') {
            $db->locked(fn()=>(new FleetReview($db,$api))->markRetired($id,(int)($d['fid']??0),($d['confirm']??false)===true));
            return ['message'=>'IP قبلی برای بازآزمایی ثبت شد.'];
        }
        if ($action==='stock-dns' && $n) {
            $cached=$db->get('dns:'.$id);
            $force=($d['force']??false)===true;
            if (!$force && ($cached['domain']??'')===$n['dns'] && time()-($cached['at']??0)<120 && empty($cached['error'])) {
                return ['dns'=>$cached];
            }
            try {
                $record=$api->record($n);
                $cached=['domain'=>$n['dns'],'ip'=>$record['content'],'at'=>time()];
            } catch (Throwable $error) {
                $cached=['domain'=>$n['dns'],'error'=>FleetEngine::error($error),'at'=>time()];
            }
            $current=$db->get('dns:'.$id);
            if ($db->settings()['revision']===$c['revision'] && ($current['at']??0)<=$cached['at']) {
                $db->set('dns:'.$id,$cached);
            }
            return ['dns'=>$cached];
        }
        if ($action==='probe') {
            ensureFleet((bool)$n,'ابتدا تنظیمات را ذخیره کنید.');
            $message=$this->probe($n,$api);
            if (!empty($n['pgToken'])) {
                $api->pasarGuardNode($n);
                $message.=' شناسه و نام نود پاسارگارد هم تأیید شد.';
            }
            return ['message'=>$message];
        }
        if ($action==='discover') {
            $test=$c; $test['hetzner']=self::secret($d,'hetzner',$c['hetzner']);
            $inv=(new FleetApi($test,$base))->inventory();
            return ['servers'=>$inv['servers'],'message'=>count($inv['servers']).' سرور پیدا شد.'];
        }
        if ($action==='node' && ($d['node']['mode']??'')==='live' && !isset($d['domainMove'])) {
            $new=self::node($d['node'],$n??[]);
            $context=$this->dnsContext($new,$api);
            [$inv,$server,$record]=$context;
            if ($n && $n['dns']!==$new['dns'] && !self::ownsRecord($server,$inv,$record['content'])) {
                ensureFleet((int)($d['revision']??-1)===$c['revision'],'تنظیمات تغییر کرده‌اند. صفحه را تازه کنید.');
                ensureFleet(!$db->get('job:'.$id) && !$db->get('reboot:'.$id),'ابتدا عملیات ناتمام را بررسی کنید.');
                self::checkUnique(array_replace($c['nodes'],[$id=>$new]));
                return ['domainMove'=>$this->domainMove($n,$new,$api,$context)];
            }
            $this->probe($new,$api,$context);
        }
        return $db->locked(function() use ($db,$base,$action,$d,$id,$n,$c,$api) {
            ensureFleet($db->settings()['revision']===$c['revision'] && (int)($d['revision']??-1)===$c['revision'],'تنظیمات تغییر کرده‌اند. صفحه را تازه کنید.');
            if ($action==='server-switch') { return $this->switchServer($c,$id,$d,$api); }
            $move=null;
            if ($action==='float-rotate-manual') {
                $selected=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
                ensureFleet($n && ($d['confirm']??false)===true && is_string($d['ip']??null) && $selected!==false && $selected>0,
                    'انتخاب شناور و تأیید تعویض لازم است.');
                $effective=FleetStore::applyCdn($base,$c);
                $engine=new FleetEngine($db,$this->providedApi??new FleetApi($c,$effective));
                try { $engine->manualRotate($id,$n,$d['ip'],$selected); }
                catch (Throwable $failure) {
                    if (empty($db->get('job:'.$id)['manual'])) { throw $failure; }
                    Diagnostics::write($base,'fleet.manual_rotate_pending',Diagnostics::error($failure)+['node'=>$n['name']]);
                    return ['message'=>'درخواست تعویض ثبت شد. تخصیص و DNS در پس‌زمینه بازخوانی می‌شوند.'];
                }
                return ['message'=>'IP جدید روی DNS تأیید شد. شناور قبلی برای تست روی سرور دیگری رزرو شد.'];
            }
            if ($action==='float-verification-resume') {
                $fid=filter_var($d['fid']??null,FILTER_VALIDATE_INT);
                ensureFleet(($d['confirm']??false)===true && $fid!==false && $fid>0,'تأیید و شناسهٔ شناور لازم است.');
                $scan=new FleetFloatScan($db,$this->providedApi??new FleetApi($c,FleetStore::applyCdn($base,$c)));
                $scan->resumeVerification($fid,time());
                return ['message'=>'پیگیری بازآزمایی ادامه پیدا کرد.'];
            }
            if ($action==='refresh') {
                (new FleetEngine($db,$api))->refreshPool();
                return ['message'=>'مخزن از هتزنر دریافت شد.'];
            }
            if ($action==='restart-haproxy') {
                ensureFleet($n && $n['edge'] && ($d['confirm']??false)===true,'درخواست ری‌استارت معتبر نیست.');
                (new FleetEngine($db,$api))->manualRestart($id,$n);
                return ['message'=>'HAProxy راه‌اندازی مجدد شد و فعال است.'];
            }
            if ($action==='reboot-server') {
                ensureFleet($n && ($d['confirm']??'')===$n['name'],'نام سرور و تأیید ری‌بوت را بررسی کنید.');
                $paused=(new AutomationPause($base['data_dir']))->paused();
                $followUp=$paused?' پس از بوت، «بررسی و بازیابی پس از ری‌بوت» را روی همین سرور بزنید.'
                    :' وضعیت بوت و بازیابی شناورها در پس‌زمینه بررسی می‌شود.';
                try {
                    (new FleetEngine($db,$api))->manualReboot($id,$n,time());
                } catch (Throwable $error) {
                    if (!$db->get('reboot:'.$id)) { throw $error; }
                    Diagnostics::write($base,'fleet.manual_reboot_unknown',['node'=>$n['name']]+Diagnostics::error($error));
                    return ['message'=>'پاسخ هتزنر قطعی نیست.'.$followUp];
                }
                return ['message'=>'درخواست ری‌بوت ثبت شد.'.$followUp];
            }
            if ($action==='reboot-follow-up') {
                ensureFleet($n && ($d['confirm']??false)===true && $db->get('reboot:'.$id),'درخواست ری‌بوت در انتظار بررسی نیست.');
                $pending=(new FleetEngine($db,$api))->reconcileReboot($id,$n,time(),true);
                return ['message'=>$pending?'بازگشت سرور و شناورها هنوز تأیید نشده است. دوباره بررسی کنید.'
                    :'بازگشت سرور و شناورها تأیید شد.'];
            }
            if ($action==='repair' && $n) {
                $st=$db->get('state:'.$id);
                $added=(new FleetEngine($db,$api))->repair($id,$n,$d['ip']??'',time(),$st);
                return ['message'=>$added?'IP فعلی روی کارت شبکه بازیابی شد.':'IP از قبل روی کارت شبکه وجود داشت.'];
            }
            if ($action==='retry' || $action==='close') {
                $job=$db->get('job:'.$id);
                ensureFleet($job && $job['new']===($d['ip']??''),'عملیات پیدا نشد.');
                $st=$db->get('state:'.$id);
                if ($action==='retry') {
                    (new FleetEngine($db,$api))->complete($id,$n,$st,$job);
                } else {
                    $st['grace']=time()+600; $st['streak']=0; $db->set('state:'.$id,$st);
                    $db->set('job:'.$id,[]); $c['nodes'][$id]['mode']='paused'; $db->saveSettings($c);
                    $db->event($n['name'],'control','عملیات بسته شد. IP در قرنطینه و تعویض متوقف است.');
                }
                return ['message'=>'وضعیت عملیات ثبت شد.'];
            }
            $reset=[];
            if ($action==='connections') {
                foreach(['p1','p2','cdnMain','cdnBackup'] as $k) { $c[$k]=self::url(self::secret($d,$k,$c[$k])); }
                foreach(['hetzner','cdnToken','cdnZone','cdnTemplate','prefix'] as $k) { $c[$k]=self::secret($d,$k,$c[$k]); }
                ensureFleet(preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$c['prefix']) && (!$c['cdnTemplate'] || str_starts_with($c['cdnTemplate'],'vless://')),'پیشوند یا قالب تست معتبر نیست.');
                $effective=FleetStore::applyCdn($base,$c);
                if (!empty($effective['backup_monitor_url'])) { Network::validateBackupUrl($effective['backup_monitor_url'],$effective['monitor_url']); }
                foreach (['monitor_url','cloudflare_token','cloudflare_zone_id','live_template'] as $field) {
                    ensureFleet(!str_contains($effective[$field]??'','CHANGE_ME'),'مقدار نمونه را با تنظیم واقعی جایگزین کنید.');
                }
                if (array_diff_assoc(array_intersect_key($effective,array_flip(['monitor_url','backup_monitor_url',
                    'cloudflare_zone_id','cloudflare_token','live_template'])),$base)) {
                    $store=new Store($base['data_dir']); $store->acquire(); $state=$store->read($base);
                    $activeSlots=array_intersect_key($state['live'],array_flip(['active',...FleetFloatScan::LIVE_SLOTS]));
                    ensureFleet(!array_filter($activeSlots) && !array_filter(array_column($state['targets'],'pending')),
                        'پیش از تغییر اتصال CDN، منتظر پایان عملیات جاری بمانید.');
                }
                foreach($d['zones']??[] as $z) {
                    $domain=strtolower(trim($z['domain']));
                    if (!$domain || (empty($z['id']) && empty($z['token']) && !isset($c['zones'][$domain]))) { continue; }
                    ensureFleet(preg_match('/^[a-z0-9.-]+\.[a-z]+$/D',$domain) && preg_match('/^[a-f0-9]{32}$/iD',$z['id']),'نام دامنه یا Zone ID معتبر نیست.');
                    $c['zones'][$domain]=['id'=>$z['id'],'token'=>self::secret($z,'token',$c['zones'][$domain]['token']??'')];
                }
                foreach($c['nodes'] as $key=>&$node) {
                    ensureFleet(!$db->get('job:'.$key) && !$db->get('reboot:'.$key),'پیش از تغییر اتصال‌ها عملیات ناتمام را بررسی کنید.');
                    if ($node['mode']==='live') { $node['mode']='observe'; }
                    $node['floor']=time(); $reset[]=$key;
                }
                unset($node);
                $db->set('inventory',[]);
            } elseif ($action==='profile') {
                ensureFleet(!$c['nodes'],'برای حفظ تنظیمات، ورود گروهی فقط در فهرست خالی مجاز است.');
                $profile=$d['profile'];
                foreach(['p1','p2'] as $p) { $c[$p]=self::url($profile[$p]??''); }
                foreach ($profile['nodes'] as $item) {
                    $item['mode']='observe'; $item['serverId']=0;
                    $c['nodes'][bin2hex(random_bytes(6))]=self::node($item);
                }
            } elseif ($action==='node') {
                ensureFleet($n || $id==='','سرور پیدا نشد.');
                $id=$id?:bin2hex(random_bytes(6));
                ensureFleet(!$db->get('reboot:'.$id),'بازیابی پس از ری‌بوت در حال انجام است.');
                $new=self::node($d['node'],$n??[]);
                if ($db->get('job:'.$id)) {
                    foreach (['serverId','dns','name','zone','hosts','edge','edgeUrl'] as $k) { ensureFleet($new[$k]===$n[$k],'ابتدا عملیات ناتمام را بررسی کنید.'); }
                }
                if (isset($d['domainMove'])) {
                    ensureFleet($n && $new['mode']==='live' && !$db->get('job:'.$id)
                        && ($d['confirmed']??false)===true && is_array($d['domainMove']),'تأیید انتقال DNS لازم است.');
                    self::checkUnique(array_replace($c['nodes'],[$id=>$new]));
                    $context=$this->dnsContext($new,$api);
                    $move=$this->domainMove($n,$new,$api,$context);
                    $expected=$d['domainMove'];
                    $expectedRecordIp=$expected['recordIp']??'';
                    $alreadyChanged=$move['recordIp']===$move['targetIp'];
                    ensureFleet($move===$expected
                        || ($alreadyChanged && array_replace($move,['recordIp'=>$expectedRecordIp])===$expected),
                        'DNS یا مقصد تغییر کرده است. انتقال را دوباره بررسی کنید.');
                    $api->ssh($new,$context[1]);
                    if ($new['edge']) { $api->edge($new); }
                    if (!$alreadyChanged) {
                        $api->patch($new,$move['recordId'],$move['targetIp']);
                        $readback=$api->record($new);
                        ensureFleet($readback['id']===$move['recordId'] && $readback['content']===$move['targetIp'],
                            'نتیجهٔ تغییر DNS تأیید نشد. دوباره وضعیت رکورد را بررسی کنید.');
                    }
                    $new['domainPending']=['ip'=>$move['targetIp'],'at'=>time()];
                }
                $c['nodes'][$id]=$new; $reset[]=$id;
            } elseif ($action==='remove' && $n) {
                ensureFleet(!$db->get('job:'.$id) && !$db->get('reboot:'.$id),'عملیات ناتمام است.');
                unset($c['nodes'][$id]); $reset[]=$id;
            } elseif (in_array($action,['pause','observe'],true) && $n) {
                $c['nodes'][$id]['resumeLive']=$action==='pause' && ($n['mode']==='live' || !empty($n['resumeLive']));
                $c['nodes'][$id]['mode']=$action==='pause'?'paused':'observe';
                $c['nodes'][$id]['floor']=time(); $reset[]=$id;
            } elseif ($action==='resume' && $n && $n['mode']==='paused' && !empty($n['resumeLive'])) {
                ensureFleet(!$db->get('job:'.$id),'ابتدا وضعیت عملیات ناتمام را در پنل بررسی کنید.');
                unset($c['nodes'][$id]['resumeLive']);
                $c['nodes'][$id]['mode']='live';
                $c['nodes'][$id]['floor']=time(); $reset[]=$id;
            } else { throw new FleetError('درخواست معتبر نیست.'); }
            ensureFleet(count($c['nodes'])<=30,'حداکثر ۳۰ سرور پشتیبانی می‌شود.');
            self::checkUnique($c['nodes']);
            if ($action==='connections') {
                foreach($c['nodes'] as &$node) { unset($node['resumeLive']); }
                unset($node);
            }
            $db->db->beginTransaction();
            try {
                foreach ($reset as $key) {
                    $old=$db->get('state:'.$key);
                    $keep=$move===null?['grace','lastChange','newIp','alarm','restart_at','last_reboot','outage_recovery','outage_service_at','domain_verified']
                        :['restart_at','last_reboot'];
                    $db->set('state:'.$key,array_intersect_key($old,array_flip($keep)));
                }
                if ($move!==null) {
                    $db->set('dns:'.$id,['domain'=>$move['to'],'ip'=>$move['targetIp'],'at'=>time()]);
                    $db->event($n['name'],'domain-move','رکورد '.$move['to'].' روی '.$move['targetIp'].' تنظیم شد. در انتظار نمونهٔ تازهٔ مانیتورینگ.',false);
                }
                $db->saveSettings($c);
                $db->event($n['name']??'Panel','control','تنظیمات ذخیره شد • '.$action,false);
                $db->db->commit();
            } catch (Throwable $e) { $db->db->rollBack(); throw $e; }
            return ['message'=>$move===null?'تنظیمات ذخیره شد.':'دامنه منتقل شد. عملیات خودکار پس از تأیید نمونهٔ تازه شروع می‌شود.'];
        });
    }
}
