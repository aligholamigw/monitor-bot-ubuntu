<?php
declare(strict_types=1);
require_once __DIR__.'/inventory-ssh.php';
require_once __DIR__.'/fleet-catalog.php';
require_once __DIR__.'/server-telemetry.php';

final class ServerInventory
{
    private InventorySsh $ssh;

    public function __construct(private FleetStore $db,?InventorySsh $ssh=null)
    {
        $this->ssh=$ssh??new InventorySsh($db->base['data_dir'].'/inventory-keys');
        $this->db->db->exec('CREATE TABLE IF NOT EXISTS inventory_hosts (
            id TEXT PRIMARY KEY, name TEXT NOT NULL, ip TEXT NOT NULL, port INTEGER NOT NULL, user TEXT NOT NULL,
            host_key TEXT NOT NULL, added INTEGER NOT NULL, UNIQUE(ip,port,user));
            CREATE TABLE IF NOT EXISTS inventory_layout (
                host TEXT PRIMARY KEY, panel INTEGER NOT NULL CHECK(panel IN (1,2)), position INTEGER NOT NULL)');
    }

    private static function name(mixed $name): string
    {
        $name=is_string($name)?trim($name):'';
        ensureFleet($name!=='' && strlen($name)<=160 && !preg_match('/[\x00-\x1f\x7f]/',$name),'نام سرور معتبر نیست.');
        return $name;
    }

    public static function host(array $data): array
    {
        $packed=inet_pton(trim((string)($data['ip']??'')));
        ensureFleet($packed!==false,'آدرس IPv4 یا IPv6 معتبر وارد کنید.');
        $ip=inet_ntop($packed);
        $port=filter_var($data['port']??22,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        $user=trim((string)($data['user']??''));
        ensureFleet($port!==false && preg_match('/^[a-z_][a-zA-Z0-9_.-]{0,63}$/D',$user)===1,
            'نام کاربری یا پورت SSH معتبر نیست.');
        ensureFleet(!in_array($ip,['0.0.0.0','::','::1','255.255.255.255'],true) && !str_starts_with($ip,'127.')
            && !str_starts_with($ip,'::ffff:') && !str_starts_with($ip,'ff')
            && (strlen($packed)!==4 || ord($packed[0])<224),'آدرس ورودی باید یک میزبان قابل اتصال باشد.');
        return ['name'=>self::name($data['name']??''),'ip'=>$ip,'port'=>$port,'user'=>$user];
    }

    public static function password(mixed $value): string
    {
        ensureFleet(is_string($value) && $value!=='' && strlen($value)<=1024 && !strpbrk($value,"\0\r\n"),
            'رمز SSH معتبر وارد کنید.');
        return $value;
    }

    private function get(mixed $id): array
    {
        ensureFleet(is_string($id) && preg_match('/^[a-f0-9]{24}$/D',$id)===1,'شناسهٔ سرور معتبر نیست.');
        $host=$this->db->sql('SELECT * FROM inventory_hosts WHERE id=?',[$id])->fetch();
        ensureFleet(is_array($host),'سرور پیدا نشد.');
        return $host;
    }

    private static function visible(array $host): array
    {
        unset($host['host_key']);
        return $host;
    }

    private function hosts(): array
    {
        $hosts=$this->db->sql('SELECT h.id,h.name,h.ip,h.port,h.user,h.added,COALESCE(l.panel,1) AS panel
            FROM inventory_hosts h LEFT JOIN inventory_layout l ON l.host=h.id
            ORDER BY panel,l.position IS NULL,l.position,h.added DESC,h.id')->fetchAll();
        $links=$this->db->get('links');
        foreach ($hosts as &$host) {
            if ($this->ssh->shellReady($host['id'])) { $host['shell']=true; }
            if (isset($links[$host['id']])) {
                $host+=array_intersect_key($links[$host['id']],array_flip(['node','entry','policy']));
            }
        }
        return $hosts;
    }

    public function collectDue(int $now): void
    {
        $telemetry=new ServerTelemetry($this->db);
        $hosts=$this->db->sql('SELECT h.*,
            COALESCE((SELECT MAX(at) FROM server_samples WHERE target=\'ssh:\'||h.id),0) AS last_sample
            FROM inventory_hosts h WHERE last_sample<=? ORDER BY last_sample,h.id LIMIT 4',[$now-60])->fetchAll();
        if ($hosts) { $this->collectSamples($hosts,$telemetry); }
    }

    private function collectSamples(array $hosts,ServerTelemetry $telemetry): array
    {
        $samples=$this->ssh->samples($hosts);
        try {
            foreach ($samples as $id=>$sample) {
                $telemetry->write('ssh:'.$id,$sample['at']??time(),$sample,!isset($sample['error']));
            }
        } catch (Throwable $failure) {
            Diagnostics::write($this->db->base,'telemetry.ssh_error',Diagnostics::error($failure));
        }
        return $samples;
    }

    private function move(array $input): array
    {
        $panel=filter_var($input['panel']??null,FILTER_VALIDATE_INT);
        ensureFleet(in_array($panel,[1,2],true),'پنل مقصد معتبر نیست.');
        $db=$this->db->db;
        $db->exec('BEGIN IMMEDIATE');
        try {
            $id=$this->get($input['id']??null)['id'];
            $before=$input['before']??null;
            $order=array_column(array_filter($this->hosts(),fn($h)=>$h['panel']===$panel && $h['id']!==$id),'id');
            $index=$before===null?count($order):array_search($before,$order,true);
            ensureFleet($index!==false,'ترتیب سرورها تغییر کرده است. فهرست را تازه کنید.');
            array_splice($order,$index,0,[$id]);
            $save=$db->prepare('INSERT INTO inventory_layout(host,panel,position) VALUES(?,?,?)
                ON CONFLICT(host) DO UPDATE SET panel=excluded.panel,position=excluded.position');
            foreach ($order as $position=>$host) { $save->execute([$host,$panel,$position]); }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
        return ['hosts'=>$this->hosts()];
    }

    public function run(string $action,array $input,string $owner): array
    {
        if ($action==='inventory-link') {
            (new FleetCatalog($this->db))->bind($this->get($input['id']??null),$input);
            return ['ok'=>true];
        }
        if (in_array($action,['inventory-shell','inventory-revoke'],true)) {
            $host=$this->get($input['id']??null);
            ensureFleet(($input['confirm']??false)===true,'تأیید درخواست لازم است.');
            if ($action==='inventory-shell') { $this->ssh->enableShell($host,self::password($input['password']??null)); }
            else { $this->ssh->revokeShell($host); }
            $this->db->event($host['name'],$action,'تغییر دسترسی ترمینال • '.$action,false);
            return ['ok'=>true];
        }
        if (in_array($action,['inventory-reboot-preview','inventory-reboot'],true)) {
            return $this->db->locked(fn()=>$this->reboot($this->get($input['id']??null),$action,$input));
        }
        if ($action==='inventory-list') {
            return ['hosts'=>$this->hosts()];
        }
        if ($action==='inventory-move') { return $this->move($input); }
        if ($action==='inventory-inspect') {
            $host=self::host($input);
            $this->requireUnique($host);
            return ['host'=>$host]+$this->ssh->inspect($host);
        }
        if ($action==='inventory-enroll') { return $this->enroll($input); }
        if ($action==='inventory-sample') {
            $ids=$input['ids']??[];
            ensureFleet(is_array($ids) && count($ids)>0 && count($ids)<=4,'در هر درخواست حداکثر چهار سرور بررسی می‌شوند.');
            $samples=$this->collectSamples(array_map($this->get(...),array_values(array_unique($ids))),new ServerTelemetry($this->db));
            return ['samples'=>$samples];
        }
        if ($action==='inventory-rename') {
            $host=$this->get($input['id']??null);
            $this->db->sql('UPDATE inventory_hosts SET name=? WHERE id=?',[self::name($input['name']??''),$host['id']]);
            return ['ok'=>true];
        }
        if ($action==='inventory-remove') {
            $host=$this->get($input['id']??null);
            if ($this->ssh->shellReady($host['id'])) { $this->ssh->revokeShell($host); }
            $this->db->locked(function() use ($host) {
                $links=$this->db->get('links'); unset($links[$host['id']]); $this->db->set('links',$links);
                $this->ssh->forgetKey($host['id']);
                $this->db->sql('DELETE FROM inventory_layout WHERE host=?',[$host['id']]);
                $this->db->sql('DELETE FROM inventory_hosts WHERE id=?',[$host['id']]);
            });
            return ['ok'=>true];
        }
        if ($action==='terminal-open') {
            $host=$this->get($input['id']??null);
            return $this->terminal(['action'=>'open','owner'=>$owner,'host'=>$host,
                'password'=>!isset($input['password']) && $this->ssh->shellReady($host['id'])?null:self::password($input['password']??null)]);
        }
        if (in_array($action,['terminal-exchange','terminal-close','terminal-reset'],true)) {
            $id=$input['session']??'';
            ensureFleet($action==='terminal-reset' || (is_string($id) && preg_match('/^[a-f0-9]{32}$/D',$id)===1),
                'شناسهٔ نشست SSH معتبر نیست.');
            $chunk=$input['input']??'';
            ensureFleet(is_string($chunk) && strlen($chunk)<=45000,'ورودی ترمینال بیش از حد طولانی است.');
            return $this->terminal(['action'=>substr($action,9),'owner'=>$owner,'session'=>$id,'input'=>$chunk,
                'cols'=>(int)($input['cols']??80),'rows'=>(int)($input['rows']??24)]);
        }
        throw new FleetError('درخواست فهرست سرورها معتبر نیست.');
    }

    private function requireUnique(array $host): void
    {
        $existing=$this->db->sql('SELECT id FROM inventory_hosts WHERE ip=? AND port=? AND user=?',
            [$host['ip'],$host['port'],$host['user']])->fetchColumn();
        ensureFleet($existing===false,'این آدرس و کاربر SSH از قبل در فهرست سرورها ثبت شده است.');
    }

    private function enroll(array $input): array
    {
        $host=self::host($input);
        $this->requireUnique($host);
        $pin=InventorySsh::hostKey((string)($input['hostKey']??''));
        ensureFleet(($input['confirmed']??null)===true && ($input['fingerprint']??null)===$pin['fingerprint'],
            'ابتدا اثرانگشت SSH را تأیید کنید.');
        $password=self::password($input['password']??null);
        $host['id']=bin2hex(random_bytes(12));
        $host['host_key']=$pin['key'];
        $host['added']=time();
        $registered=false;
        try {
            $public=$this->ssh->createKey($host['id']);
            $this->ssh->provision($host,$password,$public);
            $registered=true;
            $sample=$this->ssh->samples([$host])[$host['id']];
            ensureFleet(!isset($sample['error']),'کلید ثبت شد اما خواندن آمار تأیید نشد. این حساب باید از authorized_keys استاندارد OpenSSH استفاده کند.');
            if (($input['shell']??false)===true) { $this->ssh->enableShell($host,$password); }
            $this->db->sql('INSERT INTO inventory_hosts(id,name,ip,port,user,host_key,added) VALUES(?,?,?,?,?,?,?)',
                [$host['id'],$host['name'],$host['ip'],$host['port'],$host['user'],$host['host_key'],$host['added']]);
            return ['host'=>self::visible($host),'sample'=>$sample];
        } catch (Throwable $error) {
            if ($this->ssh->shellReady($host['id'])) { $this->ssh->forgetShell($host['id']); }
            if ($registered) {
                try { $this->ssh->undoProvision($host,$password,$public); } catch (Throwable) {}
            }
            $this->ssh->forgetKey($host['id']);
            throw $error;
        }
    }

    private function reboot(array $host,string $action,array $input): array
    {
        $db=$this->db; $cfg=$db->settings();
        $api=new FleetApi($cfg,$db->base);
        $inv=$cfg['hetzner']?$api->inventory():['servers'=>[],'floats'=>[]];
        $server=array_column($inv['servers'],null,'ip')[$host['ip']]??null;
        $link=$db->get('links')[$host['id']]??[];
        $id=$link['node']??''; $node=$cfg['nodes'][$id]??null;
        ensureFleet(!in_array($host['ip'],array_column($inv['floats'],'ip'),true),'برای ری‌بوت از IP اصلی استفاده کنید.');
        if ($id!=='') {
            ensureFleet($node && $server && $node['hostKey']===$host['host_key'] && $node['serverId']===$server['id']
                && $link['sid']===$server['id'],'پیوند سرور تغییر کرده است.');
        } else {
            foreach ($cfg['nodes'] as $n) {
                ensureFleet(($n['hostKey']??null)!==$host['host_key'] && (!$server || $server['id']!==$n['serverId']),
                    'ابتدا این سرور را به پایش متناظر پیوند دهید.');
            }
            ensureFleet($this->ssh->shellReady($host['id']) && $host['user']==='root','برای ری‌بوت مستقل ورود سریع کاربر root را فعال کنید.');
        }
        $ips=[];
        foreach ($inv['floats'] as $ip) {
            if ($server && $ip['server']===$server['id'] && !$ip['blocked']) { $ips[]=$ip['ip']; }
        }
        sort($ips);
        $token=hash('sha256',json_encode([$host['id'],$server['id']??null,$ips,$cfg['revision'],$id]));
        if ($action==='inventory-reboot-preview') {
            return ['token'=>$token,'message'=>$host['name'].' • '.$host['ip']."\n".($server?'شناورهای هتزنر • '.(implode(', ',$ips)?:'ندارد'):
                'مقصد در حساب هتزنر پیدا نشد. بازیابی شناورها در دسترس نیست.')."\nاتصال‌های جاری قطع می‌شوند. ری‌بوت شود؟"];
        }
        ensureFleet(($input['confirm']??'')===$token,'مقصد یا فهرست شناورها تغییر کرده است.');
        if ($node) {
            (new FleetEngine($db,$api))->manualReboot($id,$node,time());
            return ['message'=>'درخواست ری‌بوت ثبت شد.'.((new AutomationPause($db->base['data_dir']))->paused()
                ?' پس از بوت، «بررسی و بازیابی پس از ری‌بوت» را در جزئیات سرور در بخش پایش بزنید.'
                :' بازگشت سرور و شناورها در پایش بررسی می‌شود.')];
        }
        $boot=$this->ssh->shellCommand($host,"cat /proc/sys/kernel/random/boot_id\n");
        ensureFleet(preg_match('/^[a-f0-9-]{36}$/D',$boot) && $api->localBootId() && $boot!==$api->localBootId(),'ری‌بوت میزبان پنل مجاز نیست.');
        if ($server && $ips) {
            ensureFleet(App::publicIPv4($server['ip']),'IP اصلی سرور معتبر نیست.');
            $iface=$this->ssh->shellCommand($host,"ip -o -4 addr show | awk -v ip='".$server['ip']."' '{split(\$4,a,\"/\"); if (a[1]==ip) print \$2}'\n");
            $this->ssh->shellCommand($host,FleetBootPlan::script($iface,$server['ip'],$ips,[]));
        }
        $key='inventory-reboot:'.$host['id'];
        ensureFleet(time()-$db->get($key,0)>120,'درخواست ری‌بوت اخیر در حال بررسی است.');
        $db->set($key,time());
        $this->ssh->shellCommand($host,"systemd-run --on-active=3s /usr/bin/systemctl reboot\n");
        $db->event($host['name'],'inventory-reboot','درخواست ری‌بوت دستی با SSH ثبت شد.');
        return ['message'=>'درخواست ری‌بوت ثبت شد.'.($ips?' بازیابی خودکار هنگام بوت نصب شد.':'')];
    }

    private function terminal(array $request): array
    {
        $socket=@stream_socket_client('unix:///run/monitor-bot-terminal/bridge.sock',$errno,$error,2);
        ensureFleet(is_resource($socket),'سرویس ترمینال روی سرور پنل در دسترس نیست.');
        try {
            stream_set_timeout($socket,3);
            $frame=json_encode($request,JSON_THROW_ON_ERROR)."\n";
            $written=0;
            while ($written<strlen($frame)) {
                $count=fwrite($socket,substr($frame,$written));
                ensureFleet(is_int($count) && $count>0,'ارتباط با نشست SSH قطع شد.');
                $written+=$count;
            }
            $line=fgets($socket,150000);
            ensureFleet(is_string($line),'سرویس ترمینال پاسخی نداد.');
            $reply=json_decode($line,true,12,JSON_THROW_ON_ERROR);
            ensureFleet(is_array($reply) && empty($reply['error']),$reply['error']??'پاسخ ترمینال معتبر نیست.');
            return $reply;
        } finally { fclose($socket); }
    }
}
