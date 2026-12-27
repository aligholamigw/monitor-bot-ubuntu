<?php
declare(strict_types=1);

class InventorySsh
{
    public function __construct(private string $directory) {}

    public static function hostKey(string $key): array
    {
        ensureFleet(preg_match('~^(ssh-ed25519|ecdsa-sha2-nistp(?:256|384|521)|ssh-rsa) ([A-Za-z0-9+/=]{40,1400})$~D',$key,$parts)===1,
            'کلید میزبان SSH معتبر نیست.');
        $blob=base64_decode($parts[2],true);
        ensureFleet($blob!==false && str_starts_with($blob,pack('N',strlen($parts[1])).$parts[1]),'کلید میزبان SSH معتبر نیست.');
        $file=match($parts[1]) { 'ssh-ed25519'=>'ed25519','ssh-rsa'=>'rsa',default=>'ecdsa' };
        return ['key'=>$key,'fingerprint'=>'SHA256:'.rtrim(base64_encode(hash('sha256',$blob,true)),'='),
            'file'=>'/etc/ssh/ssh_host_'.$file.'_key.pub'];
    }

    public static function hostField(array $host): string
    {
        return $host['port']===22?$host['ip']:'['.$host['ip'].']:'.$host['port'];
    }

    public function inspect(array $host): array
    {
        [,$output]=$this->finish($this->start(['/usr/bin/timeout','6','/usr/bin/ssh-keyscan',
            '-T','4','-t','ed25519,ecdsa,rsa','-p',(string)$host['port'],$host['ip']]));
        $keys=[];
        foreach (explode("\n",$output) as $line) {
            $parts=explode(' ',trim($line),3);
            if (count($parts)===3 && $parts[0]===self::hostField($host)) { $keys[$parts[1]]=$parts[1].' '.$parts[2]; }
        }
        foreach (['ssh-ed25519','ecdsa-sha2-nistp256','ecdsa-sha2-nistp384','ecdsa-sha2-nistp521','ssh-rsa'] as $type) {
            if (isset($keys[$type])) { return self::hostKey($keys[$type]); }
        }
        throw new FleetError('SSH پاسخ نداد. آدرس، پورت و مسیر شبکه را بررسی کنید.');
    }

    public function keyPath(string $id): string
    {
        ensureFleet(preg_match('/^[a-f0-9]{24}$/D',$id)===1,'شناسهٔ سرور معتبر نیست.');
        return $this->directory.'/'.$id;
    }

    public function createKey(string $id): string
    {
        ensureFleet(is_dir($this->directory) || @mkdir($this->directory,0700),'پوشهٔ کلیدهای مانیتورینگ قابل ساخت نیست.');
        $key=$this->keyPath($id);
        [$code]=$this->finish($this->start(['/usr/bin/ssh-keygen','-q','-t','ed25519','-N','','-f',$key,'-C','monitor-inventory-'.$id]));
        ensureFleet($code===0 && is_file($key.'.pub'),'ساخت کلید SSH ممکن نشد.');
        $public=trim((string)file_get_contents($key.'.pub'));
        ensureFleet(preg_match('~^ssh-ed25519 [A-Za-z0-9+/=]{60,80} monitor-inventory-'.$id.'$~D',$public)===1,
            'کلید مانیتورینگ معتبر نیست.');
        return $public;
    }

    public function forgetKey(string $id): void
    {
        $path=$this->keyPath($id);
        foreach ([$path,$path.'.pub'] as $file) {
            if (is_file($file)) { ensureFleet(unlink($file),'حذف کلید محلی SSH ممکن نشد.'); }
        }
    }

    private function connect(array $host,?string $password=null,?string $script=null,bool $shell=false): array
    {
        $known=tempnam($this->directory,'pin-');
        ensureFleet($known!==false,'فایل موقت کلید میزبان قابل ساخت نیست.');
        try {
            ensureFleet(file_put_contents($known,self::hostField($host).' '.$host['host_key']."\n")!==false,
                'کلید میزبان قابل ثبت نیست.');
            $args=['/usr/bin/timeout',$password===null?'8':'16'];
            if ($password!==null) { array_push($args,'/usr/bin/sshpass','-d','3'); }
            array_push($args,'/usr/bin/ssh','-F','/dev/null','-T','-o','StrictHostKeyChecking=yes',
                '-o','UserKnownHostsFile='.$known,'-o','GlobalKnownHostsFile=/dev/null',
                '-o','CheckHostIP=no','-o','ConnectTimeout=4','-o','ConnectionAttempts=1',
                '-o','NumberOfPasswordPrompts=1','-o','IdentityAgent=none','-o','ClearAllForwardings=yes',
                '-o','IdentitiesOnly=yes','-p',(string)$host['port']);
            $method=$password===null?['-o','BatchMode=yes','-i',$this->keyPath($host['id']).($shell?'.shell':'')]
                :['-o','PreferredAuthentications=password,keyboard-interactive','-o','PubkeyAuthentication=no'];
            array_push($args,...$method);
            array_push($args,$host['user'].'@'.$host['ip'],$script===null?'inventory-metrics':'/bin/sh -s');
            return $this->start($args,$script,$password,$known);
        } catch (Throwable $error) {
            unlink($known);
            throw $error;
        }
    }

    private function start(array $args,?string $input=null,?string $password=null,?string $known=null): array
    {
        $descriptors=[0=>$input===null?['file','/dev/null','r']:['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']];
        if ($password!==null) { $descriptors[3]=['pipe','r']; }
        $proc=proc_open($args,$descriptors,$pipes);
        ensureFleet(is_resource($proc),'اجرای SSH روی میزبان پنل ممکن نیست.');
        if ($password!==null) { fwrite($pipes[3],$password."\n"); fclose($pipes[3]); }
        if ($input!==null) { fwrite($pipes[0],$input); fclose($pipes[0]); }
        return [$proc,$pipes[1],$known];
    }

    private function finish(array $task): array
    {
        [$proc,$stdout,$known]=$task;
        try {
            $output=stream_get_contents($stdout,16384);
            fclose($stdout);
            return [proc_close($proc),trim((string)$output)];
        } finally {
            if ($known!==null) { unlink($known); }
        }
    }

    public static function provisionScript(string $id,string $public,string $collector): string
    {
        $setup=<<<'SH'
set -eu
umask 077
cd "$HOME"
[ ! -L .ssh ]
mkdir -p .ssh/monitor-inventory
[ ! -L .ssh/monitor-inventory ] && [ ! -L .ssh/authorized_keys ]
chmod 700 .ssh .ssh/monitor-inventory
exec 9>.ssh/monitor-inventory/.lock
flock -x 9
touch .ssh/authorized_keys
chmod 600 .ssh/authorized_keys
key='restrict,command="/bin/sh .ssh/monitor-inventory/@ID@.sh" @PUBLIC@'
target=.ssh/monitor-inventory/@ID@.sh
tmp=$(mktemp .ssh/monitor-inventory/.collector.XXXXXX)
trap 'rm -f -- "$tmp"' EXIT
cat > "$tmp" <<'MONITOR_INVENTORY_COLLECTOR'
@COLLECTOR@
MONITOR_INVENTORY_COLLECTOR
mv -- "$tmp" "$target"
if ! grep -Fxq -- "$key" .ssh/authorized_keys; then
    printf '\n%s\n' "$key" >> .ssh/authorized_keys
fi
printf 'monitor-inventory-enrolled\n'
SH;
        return strtr($setup,['@ID@'=>$id,'@PUBLIC@'=>$public,'@COLLECTOR@'=>trim($collector)])."\n";
    }

    public function provision(array $host,string $password,string $public): void
    {
        $collector=file_get_contents(__DIR__.'/inventory-collector.sh');
        ensureFleet(is_string($collector) && $collector!=='','فایل جمع‌آوری آمار نصب نشده است.');
        $script=self::provisionScript($host['id'],$public,$collector);
        [$code,$response]=$this->finish($this->connect($host,$password,$script));
        $message=match($code) {
            5=>'نام کاربری یا رمز SSH پذیرفته نشد.',
            6,7=>'کلید میزبان با مقدار تأییدشده منطبق نیست.',
            124=>'زمان اتصال یا ثبت کلید به پایان رسید.',
            default=>'ثبت کلید انجام نشد. دسترسی SSH با رمز و امکان نوشتن در پوشهٔ کاربر را بررسی کنید.'
        };
        ensureFleet($code===0 && str_ends_with($response,'monitor-inventory-enrolled'),$message);
    }

    public function undoProvision(array $host,string $password,string $public): void
    {
        $script=<<<'SH'
set -eu
umask 077
cd "$HOME"
[ ! -L .ssh ] && [ ! -L .ssh/monitor-inventory ] && [ ! -L .ssh/authorized_keys ]
exec 9>.ssh/monitor-inventory/.lock
flock -x 9
key='restrict,command="/bin/sh .ssh/monitor-inventory/@ID@.sh" @PUBLIC@'
tmp=$(mktemp .ssh/.inventory-revoke.XXXXXX)
trap 'rm -f -- "$tmp"' EXIT
awk -v enrolled="$key" '$0!=enrolled' .ssh/authorized_keys > "$tmp"
mv -- "$tmp" .ssh/authorized_keys
rm -f -- .ssh/monitor-inventory/@ID@.sh
SH;
        $this->finish($this->connect($host,$password,strtr($script,['@ID@'=>$host['id'],'@PUBLIC@'=>$public])."\n"));
    }

    public function shellReady(string $id): bool
    {
        return is_file($this->keyPath($id).'.shell');
    }

    public function shellCommand(array $host,string $script): string
    {
        ensureFleet($this->shellReady($host['id']),'ابتدا ورود سریع SSH را برای این سرور فعال کنید.');
        [$code,$output]=$this->finish($this->connect($host,null,$script,true));
        ensureFleet($code===0,'اجرای دستور با کلید ترمینال تأیید نشد.');
        return $output;
    }

    public function enableShell(array $host,string $password): void
    {
        $id=$host['id'];
        $key=$this->keyPath($id).'.shell';
        ensureFleet(!file_exists($key),'ورود سریع قبلاً فعال شده است.');
        [$code]=$this->finish($this->start(['/usr/bin/ssh-keygen','-q','-t','ed25519','-N','','-f',$key,'-C','monitor-shell-'.$id]));
        ensureFleet($code===0 && is_file($key.'.pub'),'ساخت کلید ترمینال ممکن نشد.');
        $public=trim((string)file_get_contents($key.'.pub'));
        ensureFleet(preg_match('~^ssh-ed25519 [A-Za-z0-9+/=]{60,80} monitor-shell-'.$id.'$~D',$public)===1,'کلید ترمینال معتبر نیست.');
        $script=<<<'SH'
set -eu
cd "$HOME"
[ ! -L .ssh ] && [ ! -L .ssh/authorized_keys ]
umask 077
exec 9>.ssh/monitor-inventory/.lock
flock -x 9
printf '\nrestrict,pty %s\n' '@KEY@' >> .ssh/authorized_keys
echo shell-ready
SH;
        try {
            [$status,$result]=$this->finish($this->connect($host,$password,str_replace('@KEY@',$public,$script)."\n"));
            ensureFleet($status===0 && str_ends_with($result,'shell-ready'),'ثبت کلید ترمینال با رمز واردشده انجام نشد.');
            ensureFleet($this->shellCommand($host,"echo key-ok\n")==='key-ok','ورود سریع تأیید نشد.');
        } catch (Throwable $error) {
            $this->forgetShell($id);
            throw $error;
        }
    }

    public function forgetShell(string $id): void
    {
        $key=$this->keyPath($id).'.shell';
        foreach ([$key,$key.'.pub'] as $path) {
            if (is_file($path)) { ensureFleet(unlink($path),'حذف کلید محلی ممکن نشد.'); }
        }
    }

    public function revokeShell(array $host): void
    {
        $key=$this->keyPath($host['id']).'.shell';
        $public=trim((string)file_get_contents($key.'.pub'));
        ensureFleet(preg_match('~^ssh-ed25519 [A-Za-z0-9+/=]{60,80} monitor-shell-'.$host['id'].'$~D',$public)===1,'کلید معتبر نیست.');
        $script=<<<'SH'
set -eu
cd "$HOME"
[ ! -L .ssh ] && [ ! -L .ssh/authorized_keys ]
umask 077
exec 9>.ssh/monitor-inventory/.lock
flock -x 9
tmp=$(mktemp .ssh/.revoke.XXXXXX)
awk '$0!="restrict,pty @KEY@"' .ssh/authorized_keys > "$tmp"
mv -- "$tmp" .ssh/authorized_keys
echo revoked
SH;
        ensureFleet($this->shellCommand($host,str_replace('@KEY@',$public,$script)."\n")==='revoked','لغو ورود تأیید نشد.');
        $this->forgetShell($host['id']);
    }

    public static function metrics(string $raw): array
    {
        $pattern='/^monitor-bot-inventory-v1\r?\n([a-zA-Z0-9_.:@-]{1,32})\r?\n([0-9. ]+)\r?\n([0-9. ]+)$/D';
        ensureFleet(preg_match($pattern,$raw,$match)===1,'خروجی آمار سرور معتبر نیست.');
        $first=explode(' ',$match[2]);
        $second=explode(' ',$match[3]);
        foreach ([$first,$second] as $sample) {
            ensureFleet(count($sample)===11 && !array_filter($sample,fn($value)=>!is_numeric($value) || !is_finite((float)$value)),
                'نمونهٔ آمار ناقص است.');
        }
        $interval=(float)$second[0]-(float)$first[0];
        $cpu=(float)$second[1]-(float)$first[1];
        ensureFleet($interval>=0.5 && $interval<=8 && $cpu>0 && $second[7]>0,'بازهٔ نمونه‌برداری سرور معتبر نیست.');
        $percent=static fn(float $value): float=>round(max(0,min(100,100*$value)),1);
        $rate=static fn(int $i,int $flag,int $multiplier): ?float=>$first[$flag]==='1' && $second[$flag]==='1'
            ? max(0,((float)$second[$i]-(float)$first[$i])*$multiplier/$interval) : null;
        return ['cpu'=>$percent(1-((float)$second[2]-(float)$first[2])/$cpu),
            'ram'=>$percent(1-(float)$second[8]/(float)$second[7]),'uptime'=>(int)$second[0],
            'rx'=>$rate(3,9,1),'tx'=>$rate(4,9,1),'read'=>$rate(5,10,512),'write'=>$rate(6,10,512),'iface'=>$match[1]];
    }

    public function samples(array $hosts): array
    {
        $tasks=[]; $results=[];
        foreach ($hosts as $host) {
            try { $tasks[$host['id']]=$this->connect($host); }
            catch (Throwable) { $results[$host['id']]=['error'=>'SSH قابل اجرا نیست.']; }
        }
        foreach ($tasks as $id=>$task) {
            try {
                [$code,$output]=$this->finish($task);
                ensureFleet($code===0,'اتصال با کلید مانیتورینگ برقرار نشد.');
                $results[$id]=self::metrics($output)+['at'=>time()];
            } catch (Throwable $e) {
                $results[$id]=['error'=>$e instanceof FleetError?$e->getMessage():'دریافت آمار ممکن نشد.'];
            }
        }
        return $results;
    }
}
