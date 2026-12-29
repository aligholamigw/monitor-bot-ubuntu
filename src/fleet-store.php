<?php
declare(strict_types=1);
require_once __DIR__.'/diagnostics.php';

final class FleetError extends RuntimeException {}
function ensureFleet(bool $ok, string $message): void {
    if (!$ok) { throw new FleetError($message); }
}

final class FleetStore {
    public PDO $db;
    private string $key;

    public function __construct(public array $base) {
        $key = file_get_contents($base['fleet_key']);
        ensureFleet(strlen((string)$key) === 32, 'کلید ذخیره‌سازی معتبر نیست.');
        $this->key = $key;
        $this->db = new PDO('sqlite:' . $base['data_dir'] . '/fleet.db', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        $this->db->exec("PRAGMA busy_timeout=3000; PRAGMA journal_mode=WAL;
            CREATE TABLE IF NOT EXISTS kv(k TEXT PRIMARY KEY,v TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS events(id INTEGER PRIMARY KEY,at INTEGER,node TEXT,kind TEXT,msg TEXT,sent INTEGER);
            CREATE INDEX IF NOT EXISTS event_time ON events(at);
            CREATE TABLE IF NOT EXISTS metrics(at INTEGER,node TEXT,mbps REAL,base REAL,PRIMARY KEY(at,node));
            CREATE TABLE IF NOT EXISTS float_filter_history(
                evidence_id TEXT PRIMARY KEY, ip TEXT NOT NULL, fid INTEGER, node TEXT NOT NULL,
                source TEXT NOT NULL, detected_at INTEGER NOT NULL, deleted_at INTEGER
            );
            CREATE INDEX IF NOT EXISTS float_filter_history_date ON float_filter_history(detected_at DESC);
            CREATE INDEX IF NOT EXISTS float_filter_history_ip ON float_filter_history(ip);
            CREATE TABLE IF NOT EXISTS float_scan_results(fid INTEGER PRIMARY KEY, at INTEGER NOT NULL, payload TEXT NOT NULL);
            CREATE INDEX IF NOT EXISTS float_scan_results_date ON float_scan_results(at DESC);
            CREATE TABLE IF NOT EXISTS float_check_history(
                fid INTEGER NOT NULL,ticket TEXT NOT NULL,at INTEGER NOT NULL,payload TEXT NOT NULL,PRIMARY KEY(fid,ticket)
            );
            CREATE INDEX IF NOT EXISTS float_check_history_date ON float_check_history(fid,at DESC);");
    }
    public function sql(string $sql, array $values=[]): PDOStatement {
        $q=$this->db->prepare($sql); $q->execute($values); return $q;
    }
    public function get(string $name, mixed $default=[]): mixed {
        $s=$this->sql('SELECT v FROM kv WHERE k=?',[$name])->fetchColumn();
        return $s===false ? $default : json_decode($s,true,64,JSON_THROW_ON_ERROR);
    }
    public function set(string $name, mixed $value): void {
        $this->sql('INSERT OR REPLACE INTO kv VALUES(?,?)',[$name,json_encode($value,JSON_THROW_ON_ERROR)]);
    }
    public function recordFilteredFloat(string $key,string $ip,?int $fid,string $node,string $source,int $at): void {
        $this->sql('INSERT OR IGNORE INTO float_filter_history(evidence_id,ip,fid,node,source,detected_at) VALUES(?,?,?,?,?,?)',
            [$key,$ip,$fid,$node,$source,$at]);
    }
    public function recordFloatDeletion(string $key,int $at): void {
        $this->sql('UPDATE float_filter_history SET deleted_at=? WHERE evidence_id=? AND deleted_at IS NULL',[$at,$key]);
    }
    public function seedFilteredFloatHistory(): void {
        if ($this->get('float-filter-history-seeded',false)) { return; }
        $rows=$this->sql("SELECT id,at,node,msg FROM events WHERE kind='float-reviewed' AND msg LIKE '%حذف در هتزنر تأیید شد.'");
        foreach ($rows->fetchAll() as $row) {
            $ip=explode(' • ',$row['msg'],2)[0];
            if (!App::publicIPv4($ip)) { continue; }
            $at=(int)$row['at'];
            if ($this->sql('SELECT 1 FROM float_filter_history WHERE ip=? AND deleted_at BETWEEN ? AND ?',
                [$ip,$at-60,$at+60])->fetchColumn()) { continue; }
            $key='previous:'.$row['id'];
            $this->recordFilteredFloat($key,$ip,null,$row['node'],'previous',$at);
            $this->recordFloatDeletion($key,$at);
        }
        $this->set('float-filter-history-seeded',true);
    }
    public function event(string $node,string $kind,string $msg,bool $notify=true): void {
        $this->sql('INSERT INTO events(at,node,kind,msg,sent) VALUES(?,?,?,?,?)',[time(),$node,$kind,$msg,(int)!$notify]);
        Diagnostics::write($this->base,'fleet.event',['node'=>$node,'kind'=>$kind,'message'=>$msg,'notify'=>$notify]);
    }
    public function locked(callable $fn): mixed {
        $f=fopen($this->base['data_dir'].'/fleet.lock','c');
        try {
            ensureFleet(flock($f,LOCK_EX|LOCK_NB),'بررسی سرورها در جریان است. چند ثانیه دیگر تلاش کنید.');
            return $fn();
        } finally { fclose($f); }
    }
    public function settings(): array {
        $raw=$this->get('settings',null);
        if ($raw===null) {
            return ['hetzner'=>'','prefix'=>'Monitor-','p1'=>'','p2'=>'','zones'=>[], 'nodes'=>[],
                'cdnToken'=>'','cdnZone'=>'','cdnTemplate'=>'','cdnMain'=>'','cdnBackup'=>'','revision'=>0];
        }
        return $this->openSecret($raw);
    }
    public function openSecret(string $raw): array {
        $data=base64_decode($raw,true);
        $plain=sodium_crypto_secretbox_open(substr($data,24),substr($data,0,24),$this->key);
        ensureFleet($plain!==false,'باز کردن تنظیمات ممکن نیست.');
        return json_decode($plain,true,64,JSON_THROW_ON_ERROR);
    }
    public function saveSettings(array $c): void {
        $c['revision']++;
        $this->set('settings',$this->seal($c));
    }
    public function seal(array $c): string {
        $nonce=random_bytes(24);
        return base64_encode($nonce.sodium_crypto_secretbox(json_encode($c,JSON_THROW_ON_ERROR),$nonce,$this->key));
    }
    public static function visible(array $c): array {
        foreach (['hetzner','p1','p2','cdnToken','cdnTemplate','cdnMain','cdnBackup'] as $k) {
            $c[$k]=$c[$k]!=='';
        }
        foreach ($c['nodes'] as &$n) {
            foreach (['edgeToken','password','pgToken'] as $k) { $n[$k]=!empty($n[$k]); }
        }
        unset($n);
        foreach ($c['zones'] as &$z) { $z['token']=!empty($z['token']); }
        return $c;
    }
    public static function applyCdn(array $config,array $c): array {
        foreach (['cdnMain'=>'monitor_url','cdnBackup'=>'backup_monitor_url','cdnToken'=>'cloudflare_token',
            'cdnZone'=>'cloudflare_zone_id','cdnTemplate'=>'live_template'] as $k=>$field) {
            if (!empty($c[$k])) { $config[$field]=$c[$k]; }
        }
        return $config;
    }
    public function dashboardReport(): array {
        $today=new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran'));
        $rotations=['cdn'=>0,'floating'=>0];
        // CDN events use the target domain as node. Fleet events use the Hetzner server name.
        $rows=$this->sql("SELECT node,COUNT(*) AS total FROM events
            WHERE at>=? AND at<? AND kind='rotate' GROUP BY node",
            [$today->getTimestamp(),$today->modify('+1 day')->getTimestamp()]);
        foreach ($rows as $row) {
            $kind=in_array($row['node'],$this->base['domains'],true)?'cdn':'floating';
            $rotations[$kind]+=(int)$row['total'];
        }
        $events=$this->sql('SELECT at,node,kind,msg FROM events ORDER BY id DESC LIMIT 4')->fetchAll();
        return compact('rotations','events');
    }
    public function report(int $days=14,string $filter=''): array {
        $days=min(90,max(1,$days));
        $tz=new DateTimeZone('Asia/Tehran');
        $start=(new DateTimeImmutable('today',$tz))->modify('-'.($days-1).' days');
        $daily=[]; $hourly=array_fill(0,24,0); $weights=$hourly; $dates=[];
        for($i=0;$i<$days;$i++) { $daily[$start->modify("+$i days")->format('Y-m-d')]=[0,0]; }
        $args=[$start->getTimestamp()]; $where='at>=?';
        if ($filter!=='') { $where.=' AND node=?'; $args[]=$filter; }
        $rows=$this->sql("SELECT at,kind FROM events WHERE $where AND kind IN ('filter','rotate')",$args);
        foreach($rows as $row) {
            $t=(new DateTimeImmutable('@'.$row['at']))->setTimezone($tz);
            $d=$t->format('Y-m-d'); $h=(int)$t->format('G');
            if ($row['kind']==='rotate') { $daily[$d][1]++; continue; }
            $daily[$d][0]++; $hourly[$h]++; $dates[$d]=1;
            $weights[$h]+=pow(0.5,(time()-$row['at'])/604800);
        }
        $eligible=array_filter($weights,fn($i)=>$hourly[$i]>=2,ARRAY_FILTER_USE_KEY);
        $peak=count($dates)>=3 && array_sum($hourly)>=5 && $eligible ? array_search(max($eligible),$eligible,true) : null;
        $events=$this->sql("SELECT at,node,kind,msg FROM events WHERE $where ORDER BY id DESC LIMIT 150",$args)->fetchAll();
        return compact('daily','hourly','peak','events');
    }
}

function fleetConfig(array $base): array {
    $file=getenv('MONITOR_BOT_CONFIG') ?: '/etc/monitor-bot/config.php';
    $key=dirname($file).'/fleet.key';
    if (is_file($key) && ($base['telegram_mode']??'')==='polling') {
        $base['fleet_key']=$key;
        $db=new FleetStore($base);
        $base=FleetStore::applyCdn($base,$db->settings());
    }
    return $base;
}
