<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-store.php';

class FleetApi {
    public function __construct(public array $cfg, public array $base) {}
    public function http(string $url,string $token='',string $method='GET',?array $body=null,int $timeout=6): array {
        $curl=curl_init($url);
        $headers=['Accept: application/json','Cache-Control: no-cache'];
        if ($token!=='') {
            ensureFleet(strpbrk($token,"\r\n")===false && str_starts_with($url,'https://'),'کلید یا نشانی امن معتبر نیست.');
            $headers[]='Authorization: Bearer '.$token;
        }
        if ($body!==null) {
            $headers[]='Content-Type: application/json';
            curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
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
    private function listing(string $resource): array {
        $all=[];
        for ($i=1;$i<=100;$i++) {
            $d=$this->hc($resource.'?per_page=50&page='.$i);
            ensureFleet(is_array($d[$resource]??null),'فهرست هتزنر ناقص است.');
            array_push($all,...$d[$resource]);
            if (empty($d['meta']['pagination']['next_page'])) { return $all; }
        }
        throw new FleetError('فهرست هتزنر بیش از حد طولانی است.');
    }
    public function inventory(): array {
        $servers=[]; $floats=[];
        foreach($this->listing('servers') as $s) {
            $servers[]=['id'=>(int)$s['id'],'name'=>$s['name'],'ip'=>$s['public_net']['ipv4']['ip']??'',
                'zone'=>$s['location']['network_zone']??$s['datacenter']['location']['network_zone']??'','status'=>$s['status']];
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
    public function restartHaproxy(array $n,array $s): void {
        ensureFleet($n['edge'],'این سرور برای HAProxy تعریف نشده است.');
        $this->runSsh($n,$s,null,true);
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
    public function rebootServer(array $s): array {
        ensureFleet($this->cfg['hetzner']!=='','توکن هتزنر وارد نشده است.');
        return $this->http('https://api.hetzner.cloud/v1/servers/'.(int)$s['id'].'/actions/reboot',
            $this->cfg['hetzner'],'POST',null,10)['action']??[];
    }
    public function localBootId(): string {
        return trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id'));
    }
    private function runSsh(array $n,array $s,?string $ip,bool $restart,array $ips=[],bool $boot=false): bool|string {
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
            if ($restart) {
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
            $proc=proc_open(array_merge(['/usr/bin/timeout',$restart?'40':'18'], $args),
                [0=>['file','/dev/null','r'],1=>$boot?['pipe','w']:['file','/dev/null','w'],
                    2=>['file','/dev/null','w'],3=>['pipe','r']],$pipes);
            ensureFleet(is_resource($proc),'SSH اجرا نشد.');
            if ($password) { fwrite($pipes[3],$n['password']."\n"); }
            fclose($pipes[3]);
            $output='';
            if ($boot) { $output=trim((string)stream_get_contents($pipes[1],256)); fclose($pipes[1]); }
            $code=proc_close($proc);
            Diagnostics::write($this->base,'ssh.result',['node'=>$n['name'],
                'operation'=>$boot?'boot_id':($restart?'restart_haproxy':($ips?'configure_ip':'check')),
                'ips'=>$ips,'exit_code'=>$code,'duration_ms'=>(int)round((microtime(true)-$started)*1000)]);
            if ($restart) {
                $message=match($code) {
                    27=>'systemctl نتوانست HAProxy را ری‌استارت کند.',
                    28=>'بعد از ری‌استارت، فعال بودن HAProxy تأیید نشد.',
                    124,255=>'پاسخ نهایی ری‌استارت تأیید نشد. وضعیت HAProxy را بررسی کنید.',
                    default=>'دسترسی SSH یا تطبیق کارت شبکه ناموفق بود • کد '.$code
                };
                ensureFleet($code===0,$message);
            }
            if ($ips && $code===42) { return true; }
            ensureFleet($code===0,'خطای SSH یا عدم تطبیق کارت شبکه • کد '.$code);
            return $boot?$output:false;
        } finally { unlink($known); }
    }
}
