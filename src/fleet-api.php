<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-store.php';
require_once __DIR__.'/fleet-boot-plan.php';
require_once __DIR__.'/pasarguard-maintenance.php';

class FleetApi {
    public function __construct(public array $cfg, public array $base) {}
    public function http(string $url,string $token='',string $method='GET',?array $body=null,int $timeout=6,string $scheme='Bearer'): array {
        $curl=curl_init($url);
        $headers=['Accept: application/json','Cache-Control: no-cache'];
        if ($token!=='') {
            ensureFleet(strpbrk($token,"\r\n")===false && str_starts_with($url,'https://'),'کلید یا نشانی امن معتبر نیست.');
            ensureFleet(in_array($scheme,['Bearer','ApiKey'],true),'نوع دسترسی معتبر نیست.');
            $headers[]='Authorization: '.$scheme.' '.$token;
        }
        if ($body!==null) {
            $headers[]='Content-Type: application/json';
            curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body===[]?(object)[]:$body,JSON_THROW_ON_ERROR));
        }
        $data='';
        curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS|CURLPROTO_HTTP,CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($curl,$chunk) use (&$data) {
                if (strlen($data)+strlen($chunk)>8388608) { return 0; }
                $data.=$chunk; return strlen($chunk);
            }]);
        $ok=curl_exec($curl);
        $code=curl_getinfo($curl,CURLINFO_HTTP_CODE);
        ensureFleet($ok!==false,'خطای اتصال cURL '.curl_errno($curl));
        ensureFleet($code>=200 && $code<300,'خطای API • HTTP '.$code);
        if ($method==='DELETE' && $code===204) { return []; }
        $out=json_decode($data,true);
        ensureFleet(is_array($out),'پاسخ JSON معتبر نیست.');
        return $out;
    }
    public function panel(string $panel): array {
        $url=$this->cfg[$panel] ?: ($this->base[$panel==='p1'?'backup_monitor_url':'monitor_url']??'');
        ensureFleet($url!=='','نشانی مانیتورینگ ثبت نشده است.');
        $out=$this->http($url);
        ensureFleet(abs(time()-($out['now']??0))<=300 && isset($out['configs'],$out['sources'],$out['latest'],$out['workers']),'دادهٔ مانیتورینگ قدیمی یا ناقص است.');
        return $out;
    }
    public function edge(array $n,bool $reload=false): array {
        ensureFleet(!empty($n['edgeToken']) && !empty($n['edgeUrl']),'اتصال پنل HAProxy را تکمیل کنید.');
        $out=$this->http($n['edgeUrl'].'/api/v1/'.($reload?'reload':'status'),$n['edgeToken'],$reload?'POST':'GET',null,$reload?15:5);
        ensureFleet(($out['ok']??false)===true,'درخواست پنل HAProxy ناموفق بود.');
        if ($reload) { return []; }
        ensureFleet(($out['server']??'')===$n['name'],'نام سرور پنل با مقصد یکسان نیست.');
        $t=$out['traffic']??[];
        foreach(['total_mbps','baseline_mbps','connections'] as $key) {
            ensureFleet(is_numeric($t[$key]??null) && $t[$key]>=0,'ترافیک پنل نامعتبر است.');
        }
        $mbs = static function(string $field) use ($t): ?float {
            $value=$t[$field.'_mbps']??null;
            return is_numeric($value) && is_finite((float)$value) && $value>=0 ? (float)$value/8 : null;
        };
        return ['mbps'=>(float)$t['total_mbps'],'base'=>(float)$t['baseline_mbps'],'connections'=>(int)$t['connections'],
            'download_mbs'=>$mbs('rx'),'upload_mbs'=>$mbs('tx'),'total_mbs'=>$mbs('total'),
            'stamp'=>substr((string)($out['updated_at']??''),0,32),
            'load'=>is_numeric($out['system']['load1']??null)?(float)$out['system']['load1']:null,
            'memory'=>is_numeric($out['system']['mem_pct']??null)?(float)$out['system']['mem_pct']:null];
    }
    public function hc(string $path,?array $body=null): array {
        ensureFleet($this->cfg['hetzner']!=='','توکن هتزنر وارد نشده است.');
        return $this->http('https://api.hetzner.cloud/v1/'.$path,$this->cfg['hetzner'],$body===null?'GET':'POST',$body,10);
    }
    public function retireFloat(int $id,bool $delete): void {
        ensureFleet($id>0 && $this->cfg['hetzner']!=='','شناسهٔ شناور یا دسترسی هتزنر معتبر نیست.');
        $url='https://api.hetzner.cloud/v1/floating_ips/'.$id;
        if ($delete) { $this->http($url,$this->cfg['hetzner'],'DELETE'); return; }
        $result=$this->http($url.'/actions/unassign',$this->cfg['hetzner'],'POST',[],10);
        ensureFleet(in_array($result['action']['status']??'',['running','success'],true),'درخواست آزادسازی تأیید نشد.');
    }

    public function floatingLocations(): array {
        return array_map(static fn($location)=>array_intersect_key($location,array_flip(['name','city','country','network_zone'])),
            $this->listing('locations'));
    }

    public function floatingCount(): int {
        $result=$this->hc('floating_ips?per_page=1&page=1');
        $count=$result['meta']['pagination']['total_entries']??null;
        ensureFleet(is_int($count) && $count>=0,'تعداد شناورهای هتزنر قابل تأیید نیست.');
        return $count;
    }

    public function renameFloating(int $id,string $name): void {
        $this->http('https://api.hetzner.cloud/v1/floating_ips/'.$id,$this->cfg['hetzner'],'PUT',['name'=>$name],10);
    }

    public function checkUnused(string $ip): void {
        $zones=$this->cfg['zones'];
        if (!empty($this->base['cloudflare_zone_id']) && !in_array($this->base['cloudflare_zone_id'],array_column($zones,'id'),true)) {
            $zones[]=['id'=>$this->base['cloudflare_zone_id'],'token'=>$this->base['cloudflare_token']];
        }
        foreach ($zones as $z) {
            if (empty($z['id'])) { continue; }
            $result=$this->http('https://api.cloudflare.com/client/v4/zones/'.rawurlencode($z['id']).'/dns_records?type=A&content='.rawurlencode($ip).'&per_page=1',$z['token']);
            ensureFleet(($result['success']??false)===true && ($result['result']??null)===[] && ($result['result_info']['total_count']??null)===0,'این IP هنوز در DNS استفاده می‌شود یا پاسخ ناقص است.');
        }
    }
    private function listing(string $resource): array {
        $all=[];
        for ($i=1;$i<=100;$i++) {
            $d=$this->hc($resource.'?per_page=50&page='.$i);
            ensureFleet(is_array($d[$resource]??null),'فهرست هتزنر ناقص است.');
            array_push($all,...$d[$resource]);
            $pages=$d['meta']['pagination']??null;
            ensureFleet(is_array($pages) && array_key_exists('next_page',$pages)
                && (int)($pages['page']??0)===$i,'صفحه‌بندی هتزنر قابل تأیید نیست.');
            if ($pages['next_page']===null) {
                ensureFleet(($pages['total_entries']??count($all))===count($all),'تعداد موارد هتزنر کامل نیست.');
                ensureFleet(count(array_unique(array_column($all,'id')))===count($all),'شناسه‌های هتزنر ناقص یا تکراری‌اند.');
                return $all;
            }
            ensureFleet((int)$pages['next_page']===$i+1,'ترتیب صفحه‌بندی هتزنر معتبر نیست.');
        }
        throw new FleetError('فهرست هتزنر بیش از حد طولانی است.');
    }
    public function inventory(): array {
        $servers=[]; $floats=[];
        foreach($this->listing('servers') as $s) {
            $servers[]=['id'=>(int)$s['id'],'name'=>$s['name'],'ip'=>$s['public_net']['ipv4']['ip']??'',
                'zone'=>$s['location']['network_zone']??$s['datacenter']['location']['network_zone']??'',
                'location'=>$s['location']['name']??$s['datacenter']['location']['name']??'','status'=>$s['status']];
        }
        foreach($this->listing('floating_ips') as $f) {
            if (($f['type']??'')!=='ipv4' || !App::publicIPv4($f['ip'])) { continue; }
            $floats[]=['id'=>(int)$f['id'],'name'=>(string)($f['name']??''),'ip'=>$f['ip'],
                'zone'=>$f['home_location']['network_zone']??'','server'=>array_key_exists('server',$f)?$f['server']:-1,
                'blocked'=>(bool)($f['blocked']??true)];
        }
        return compact('servers','floats')+['at'=>time()];
    }
    public function server(array $n,array $inv): array {
        foreach($inv['servers'] as $s) {
            if ($s['id']===$n['serverId'] && $s['name']===$n['name'] && $s['status']==='running'
                && App::publicIPv4($s['ip']) && $s['zone']!=='') { return $s; }
        }
        throw new FleetError('شناسه، نام، منطقه یا وضعیت سرور هتزنر را بررسی کنید.');
    }
    public function cf(array $n): Network {
        $z=$this->cfg['zones'][$n['zone']]??[];
        ensureFleet(!empty($z['id']) && !empty($z['token']),'اتصال Cloudflare این دامنه ناقص است.');
        return new Network(['cloudflare_zone_id'=>$z['id'],'cloudflare_token'=>$z['token']],12);
    }
    public function record(array $n): array {
        $list=$this->cf($n)->records($n['dns']);
        $addresses=array_values(array_filter($list,fn($r)=>in_array($r['type'],['A','AAAA','CNAME'],true)));
        $a=$addresses[0]??[];
        ensureFleet(count($addresses)===1 && $a['type']==='A' && $a['name']===$n['dns'] && ($a['proxied']??true)===false
            && !empty($a['id']) && App::publicIPv4($a['content']),'یک رکورد A مستقیم و یکتا لازم است.');
        return $a;
    }
    public function patch(array $n,string $id,string $ip): void { $this->cf($n)->patch($id,$ip); }
    // Return true only when this invocation added and verified an address.
    public function ssh(array $n,array $s,?string $ip=null): bool {
        return $this->runSsh($n,$s,$ip,false);
    }
    public function restartHaproxy(array $n,array $s,?string $requiredIp=null): void {
        ensureFleet($n['edge'],'این سرور برای HAProxy تعریف نشده است.');
        $this->runSsh($n,$s,null,true,restartIp:$requiredIp);
    }
    public function restoreFloating(array $n,array $s,array $ips): bool {
        if (!$ips) { return false; }
        return $this->runSsh($n,$s,null,false,$ips);
    }
    public function bootId(array $n,array $s): string {
        $value=$this->runSsh($n,$s,null,false,[],true);
        ensureFleet(is_string($value) && preg_match('/^[0-9a-f-]{36}$/D',$value)===1,'شناسهٔ راه‌اندازی سرور تأیید نشد.');
        return $value;
    }
    public function pasarGuardNode(array $n): array {
        $raw=$this->http($n['pgUrl'].'/api/node/'.$n['pgNodeId'],$n['pgToken']);
        ensureFleet((int)($raw['id']??0)===$n['pgNodeId'] && ($raw['name']??'')===$n['pgNodeName'],
            'شناسه و نام نود پاسارگارد تطبیق ندارند.');
        $status=$raw['status']??'';
        return ['address'=>strtolower(trim((string)($raw['address']??''))),
            'status'=>in_array($status,['connected','connecting','error','disabled','disconnected'],true)?$status:'unknown'];
    }
    public function pasarGuardReconnect(array $n): void {
        $this->http($n['pgUrl'].'/api/node/'.$n['pgNodeId'].'/reconnect',$n['pgToken'],'POST',null,12);
    }
    public function restartPasarGuardNode(array $host,array $server,string $target): void {
        ensureFleet($host['user']==='root','ری‌استارت نود از SSH به کاربر root نیاز دارد.');
        $this->runSsh($host,$server,null,false,[],false,PasarGuardMaintenance::restartScript($target),false,'pasarguard_restart');
    }
    public function preparePasarGuardSwap(array $host,array $server): string {
        ensureFleet($host['user']==='root','فعال‌سازی Swap به SSH با کاربر root نیاز دارد.');
        return $this->runSsh($host,$server,null,false,[],false,PasarGuardMaintenance::swapScript(),false,'pasarguard_swap');
    }
    public function rebootServer(array $s): array {
        ensureFleet($this->cfg['hetzner']!=='','توکن هتزنر وارد نشده است.');
        return $this->http('https://api.hetzner.cloud/v1/servers/'.(int)$s['id'].'/actions/reboot',
            $this->cfg['hetzner'],'POST',null,10)['action']??[];
    }
    public function localBootId(): string {
        return trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id'));
    }
    public function haproxyHealth(array $n,array $server): array {
        ensureFleet($n['edge'],'این مقصد HAProxy ندارد.');
        $out=$this->runSsh($n,$server,null,false,[],false,null,true);
        ensureFleet(is_string($out) && preg_match('/^(active|inactive|failed|activating|deactivating|reloading) ([0-9.]+) ([0-9.]+) ([1-9][0-9]*) (-|[0-9]+)(?: (-|[0-9]+) (-|[0-9]+) (-|[0-9]+) (-|[0-9]+))?$/D',$out,$m)===1,
            'وضعیت محلی HAProxy قابل تأیید نیست.');
        $health=['service'=>$m[1],'mem_available_pct'=>(float)$m[2],'load_per_cpu'=>(float)$m[3]/(int)$m[4],
            'service_memory_bytes'=>$m[5]==='-'?null:(int)$m[5]];
        foreach (['syn_recv_host','syn_sent_host','listen_overflows_host','listen_drops_host'] as $index=>$key) {
            $number=$m[$index+6]??'-';
            if ($number!=='-') { $health[$key]=(int)$number; }
        }
        return $health;
    }
    public function haproxyFirstData(array $n,array $server,string $action,string $frontend): string {
        ensureFleet(!empty($n['edge']) && $n['user']==='root','این عملیات به SSH کاربر root روی مقصد HAProxy نیاز دارد.');
        ensureFleet(($action==='inspect' && $frontend==='') || (in_array($action,['plan','apply'],true)
            && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D',$frontend)===1),'عملیات یا نام ورودی HAProxy معتبر نیست.');
        $body=file_get_contents(dirname(__DIR__).'/deploy/haproxy-first-data.sh');
        ensureFleet($body!==false,'اسکریپت پیکربندی HAProxy نصب نشده است.');
        $marker='MONITOR_BOT_HAPROXY_FIRST_DATA';
        $script="/bin/bash -s -- $action '$frontend' 2>&1 <<'$marker'\n".rtrim($body)."\n$marker\n"
            ."printf '\\nfirst-data-exit:%s\\n' \"\$?\"\n";
        $output=$this->runSsh($n,$server,null,false,[],false,$script,false,'haproxy_first_data');
        ensureFleet(is_string($output) && preg_match('/\A(.*)\nfirst-data-exit:(\d+)\z/s',$output,$parts)===1,
            'پاسخ نهایی پیکربندی تأیید نشد. وضعیت سرور را دوباره بررسی کنید.');
        ensureFleet($parts[2]==='0',trim($parts[1])?:'پیکربندی روی سرور انجام نشد.');
        return trim($parts[1]);
    }
    public function haproxyRetiredSockets(array $node,array $server,?string $old=null,?string $new=null): array {
        ensureFleet(!empty($node['edge']) && $node['user']==='root','بررسی اتصال‌های HAProxy به SSH کاربر root نیاز دارد.');
        $inspect=$old===null && $new===null;
        ensureFleet($inspect || (is_string($old) && is_string($new) && App::publicIPv4($old) && App::publicIPv4($new)
            && $old!==$new && $old!==$server['ip'] && $new!==$server['ip']),'IPهای شناور برای پاک‌سازی معتبر نیستند.');
        $body=file_get_contents(dirname(__DIR__).'/deploy/haproxy-retired-sockets.py');
        ensureFleet($body!==false,'اسکریپت بررسی اتصال‌های HAProxy نصب نشده است.');
        $args=$inspect?"inspect '' ''":"drain $old $new";
        $iface=$node['iface']; // runSsh validates this before sending any remote commands.
        $script="/usr/bin/timeout 18 /usr/bin/python3 - $args $iface <<'MONITOR_RETIRED_SOCKETS'\n"
            .rtrim($body)."\nMONITOR_RETIRED_SOCKETS\n";
        $output=$this->runSsh($node,$server,null,false,[],false,$script,false,'haproxy_retired_sockets');
        $value=json_decode((string)$output,true,8,JSON_THROW_ON_ERROR);
        ensureFleet(is_array($value) && is_int($value['listeners']??null) && $value['listeners']>0,
            'پاسخ بررسی سوکت HAProxy تأیید نشد.');
        if ($inspect) {
            ensureFleet(($value['self_test']??false)===true,'آزمون سوکت محلی تأیید نشد.');
        } else {
            foreach (['matched','eligible','closed','skipped'] as $field) {
                ensureFleet(is_int($value[$field]??null) && $value[$field]>=0,'شمارندهٔ سوکت نامعتبر است.');
            }
        }
        return $value;
    }
    public function persistFloating(array $n,array $server,array $assigned,array $remove): array {
        ensureFleet($n['user']==='root','ثبت شناورها در زمان بوت به SSH با کاربر root نیاز دارد.');
        $script=FleetBootPlan::script($n['iface'],$server['ip'],$assigned,$remove);
        $out=$this->runSsh($n,$server,null,false,[],false,$script);
        $deleted=[]; $present=[];
        foreach (explode("\n",(string)$out) as $line) {
            if (str_starts_with($line,'removed ') && in_array(substr($line,8),$remove,true)) {
                $deleted[]=substr($line,8);
            }
            if (str_starts_with($line,'present ') && App::publicIPv4(substr($line,8))) {
                $present[]=substr($line,8);
            }
        }
        return ['removed'=>$deleted,'present'=>array_values(array_unique($present))];
    }
    public function removeScanFloating(array $node,array $server,string $ip): void {
        ensureFleet($node['user']==='root' && App::publicIPv4($ip) && $ip!==$server['ip'],'آدرس موقت اسکن معتبر نیست.');
        $script="set -eu\ndev=".$node['iface']."\nip=".$ip."\n"
            . <<<'SH'
if ip -4 -o addr show dev "$dev" | grep -Fq " $ip/32 "; then
    ip addr del "$ip/32" dev "$dev"
fi
addresses=$(ip -4 -o addr show)
if printf '%s\n' "$addresses" | grep -Fq " $ip/"; then exit 26; fi
SH;
        $this->runSsh($node,$server,null,false,[],false,$script,false,'remove_scan_ip');
    }
    private function runSsh(array $n,array $s,?string $ip,bool $restart,array $ips=[],bool $boot=false,
        ?string $bootPlan=null,bool $health=false,string $scriptOperation='persist_floating',?string $restartIp=null): bool|string
    {
        ensureFleet(App::publicIPv4($s['ip']) && ($ip===null || App::publicIPv4($ip)),'نشانی SSH معتبر نیست.');
        ensureFleet(preg_match('/^ssh-ed25519 [a-zA-Z0-9+\/=]{50,120}$/D',$n['hostKey'])===1,'کلید عمومی میزبان SSH را ثبت کنید.');
        $dev=$n['iface']; $port=$n['port']; $user=$n['user'];
        ensureFleet(preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}$/D',$dev) && preg_match('/^[a-z_][a-z0-9_-]{0,30}$/D',$user)
            && $port>=1 && $port<=65535,'مشخصات SSH معتبر نیست.');
        $known=tempnam($this->base['data_dir'],'pin-');
        ensureFleet($known!==false,'ساخت فایل کلید میزبان ممکن نشد.');
        try {
            $target=$port===22?$s['ip']:'['.$s['ip'].']:'.$port;
            ensureFleet(file_put_contents($known,$target.' '.$n['hostKey']."\n")!==false,'ثبت موقت کلید ممکن نشد.');
            $password=$n['auth']==='password';
            $args=$password?['/usr/bin/sshpass','-d','3']:[];
            $args=array_merge($args,['/usr/bin/ssh','-F','/dev/null','-o','StrictHostKeyChecking=yes','-o','UserKnownHostsFile='.$known,
                '-o','GlobalKnownHostsFile=/dev/null','-o','HostKeyAlgorithms=ssh-ed25519','-o','ConnectTimeout=5','-o','NumberOfPasswordPrompts=1',
                '-o','IdentitiesOnly=yes','-p',(string)$port]);
            if ($password) {
                ensureFleet(!empty($n['password']),'رمز SSH ثبت نشده است.');
                array_push($args,'-o','PreferredAuthentications=password');
            } else {
                array_push($args,'-o','BatchMode=yes','-i',dirname($this->base['fleet_key']).'/id_ed25519');
            }
            $cmd="ip -4 -o addr show dev $dev | grep -Fq ' ".$s['ip']."/' || exit 22";
            $sudo=$user==='root'?'':'/usr/bin/sudo -n ';
            if ($boot) { $cmd.='; cat /proc/sys/kernel/random/boot_id'; }
            if ($bootPlan!==null) { $cmd.='; exec /bin/sh -s'; }
            if ($health) {
                $cmd.=<<<'SH'
; service=$(systemctl is-active haproxy.service);
mem=$(awk '/^MemTotal:/{t=$2} /^MemAvailable:/{a=$2;seen=1} END{if(t>0 && seen) printf "%.3f", 100*a/t; else exit 1}' /proc/meminfo) || exit 29;
read -r load rest < /proc/loadavg;
cpus=$(getconf _NPROCESSORS_ONLN) || exit 29;
service_mem=$(systemctl show -p MemoryCurrent --value haproxy.service);
case "$service_mem" in ''|*[!0-9]*|18446744073709551615) service_mem=-;; esac;
syn_recv=$(timeout 0.75 /bin/bash -o pipefail -c 'ss -Htn state syn-recv | wc -l' 2>/dev/null) || syn_recv=-;
syn_sent=$(timeout 0.75 /bin/bash -o pipefail -c 'ss -Htn state syn-sent | wc -l' 2>/dev/null) || syn_sent=-;
listen=$(awk '
    /^TcpExt:/ && !header { for(i=2;i<=NF;i++) column[$i]=i; header=1; next }
    /^TcpExt:/ { o=column["ListenOverflows"]; d=column["ListenDrops"];
        print (o && $o ~ /^[0-9]+$/ ? $o : "-"), (d && $d ~ /^[0-9]+$/ ? $d : "-"); exit }
' /proc/net/netstat 2>/dev/null);
printf '%s %s %s %s %s %s %s %s\n' "$service" "$mem" "$load" "$cpus" "$service_mem" "$syn_recv" "$syn_sent" "${listen:-- -}"
SH;
            }
            if ($restart) {
                if ($restartIp!==null) {
                    ensureFleet(App::publicIPv4($restartIp) && $restartIp!==$s['ip'],'شناور بازیابی معتبر نیست.');
                    $cmd.="; ip -4 -o addr show dev $dev | grep -Fq ' $restartIp/32 ' || exit 30";
                }
                $cmd.="; ".$sudo."/usr/bin/systemctl restart haproxy.service || exit 27"
                    ."; /usr/bin/systemctl is-active --quiet haproxy.service || exit 28";
            }
            if ($ip!==null) { $ips=[$ip]; }
            if ($ips) {
                foreach ($ips as $address) {
                    ensureFleet(App::publicIPv4($address) && $address!==$s['ip'],'آدرس شناور معتبر نیست.');
                }
                $cmd.="; changed=0; error=0; for floating in ".implode(' ',$ips)."; do "
                    ."ip -4 -o addr show dev $dev | grep -Fq \" \$floating/\" && continue; "
                    ."all=\$(ip -4 -o addr show) || exit 23; "
                    ."printf '%s\\n' \"\$all\" | grep -Fq \" \$floating/\"; "
                    ."if [ \$? -ne 1 ]; then error=24; continue; fi; "
                    ."if ! ".$sudo."ip addr add \"\$floating/32\" dev $dev; then error=25; continue; fi; "
                    ."if ! ip -4 -o addr show dev $dev | grep -Fq \" \$floating/32 \"; then error=26; continue; fi; changed=1; done; "
                    ."if [ \$error -ne 0 ]; then exit \$error; fi; if [ \$changed -eq 1 ]; then exit 42; fi; exit 0";
            }
            array_push($args,$user.'@'.$s['ip'],$cmd);
            $started=microtime(true);
            $capture=$boot || $health || $bootPlan!==null;
            $limit=$boot?'5':($health?'8':($scriptOperation==='pasarguard_swap'?'45':($restart || $bootPlan!==null?'35':'18')));
            $proc=proc_open(array_merge(['/usr/bin/timeout',$limit], $args),
                [0=>$bootPlan!==null?['pipe','r']:['file','/dev/null','r'],1=>$capture?['pipe','w']:['file','/dev/null','w'],
                    2=>['file','/dev/null','w'],3=>['pipe','r']],$pipes);
            ensureFleet(is_resource($proc),'SSH اجرا نشد.');
            if ($password) { fwrite($pipes[3],$n['password']."\n"); }
            fclose($pipes[3]);
            if ($bootPlan!==null) {
                fwrite($pipes[0],$bootPlan);
                fclose($pipes[0]);
            }
            $output='';
            if ($capture) { $output=trim((string)stream_get_contents($pipes[1],32768)); fclose($pipes[1]); }
            $code=proc_close($proc);
            Diagnostics::write($this->base,'ssh.result',['node'=>$n['name'],
                'operation'=>match(true) {
                    $boot=>'boot_id', $health=>'haproxy_health', $bootPlan!==null=>$scriptOperation,
                    $restart=>'restart_haproxy', !empty($ips)=>'configure_ip', default=>'check'
                },
                'ips'=>$ips,'exit_code'=>$code,'duration_ms'=>(int)round((microtime(true)-$started)*1000)]);
            if ($restart) {
                $message=match($code) {
                    27=>'systemctl نتوانست HAProxy را ری‌استارت کند.',
                    28=>'بعد از ری‌استارت، فعال بودن HAProxy تأیید نشد.',
                    30=>'شناور جدید روی رابط شبکه حاضر نیست. HAProxy ری‌استارت نشد.',
                    124,255=>'پاسخ نهایی ری‌استارت تأیید نشد. وضعیت HAProxy را بررسی کنید.',
                    default=>'دسترسی SSH یا تطبیق کارت شبکه ناموفق بود • کد '.$code
                };
                ensureFleet($code===0,$message);
            }
            if ($ips && $code===42) { return true; }
            ensureFleet($code===0,'خطای SSH یا عدم تطبیق کارت شبکه • کد '.$code);
            return $capture?$output:false;
        } finally { unlink($known); }
    }
}
