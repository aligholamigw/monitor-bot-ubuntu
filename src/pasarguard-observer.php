<?php
declare(strict_types=1);
require_once __DIR__.'/server-telemetry.php';

final class PasarGuardObserver
{
    public const PANELS = ['p1','p2'];
    public const LIVE_INTERVAL = 6;
    private const VIEW_TIMEOUT = 24;

    public function __construct(private FleetStore $db,private ?FleetApi $api=null) {}

    public function noteViewer(int $now): void
    {
        if ((int)$this->db->get('telemetry-view',0)<$now-9) { $this->db->set('telemetry-view',$now); }
    }

    public function interval(string $panel,int $now): int
    {
        if ((int)$this->db->get('telemetry-view',0)<$now-self::VIEW_TIMEOUT) { return ServerTelemetry::INTERVAL; }
        $nodes=$this->db->get('pg-nodes:'.$panel)['nodes']??[];
        return count($nodes)<=24?self::LIVE_INTERVAL:12;
    }

    public function config(string $panel): array
    {
        ensureFleet(in_array($panel,self::PANELS,true),'پنل معتبر نیست.');
        $raw=$this->db->get('pg-observer:'.$panel,null);
        return $raw ? $this->db->openSecret($raw) : [];
    }

    public function configure(string $panel,array $input): array
    {
        $old=$this->config($panel);
        $url=FleetPanel::url($input['url']??'',true) ?: ($old['url']??'');
        $same=($old['url']??null)===$url;
        $key=FleetPanel::secret($input,'key',$same?($old['key']??''):'');
        $enabled=($input['enabled']??false)===true;
        ensureFleet(!$enabled || ($url && $key),'نشانی HTTPS و کلید API را وارد کنید.');
        ensureFleet(!$url || $key,'برای این نشانی کلید API لازم است.');
        $scope=$same?$old['scope']:bin2hex(random_bytes(8));
        $config=compact('url','key','scope','enabled');
        $this->db->set('pg-observer:'.$panel,$this->db->seal($config));
        return ['message'=>$enabled?'اتصال ذخیره شد. نتیجهٔ اولین نمونه در بخش سرورها نمایش داده می‌شود.':'نمونه‌گیری این پنل متوقف شد.'];
    }

    private function get(array $config,string $path): array
    {
        return ($this->api??new FleetApi([],$this->db->base))->http($config['url'].$path,$config['key'],'GET',null,8,'ApiKey');
    }

    public function discover(array $config): array
    {
        $nodes=[];
        for ($offset=0;$offset<1000;$offset+=100) {
            $page=$this->get($config,'/api/nodes?limit=100&offset='.$offset);
            $total=$page['total']??null;
            ensureFleet(is_int($total) && $total>=0 && $total<=1000 && is_array($page['nodes']??null),'فهرست نودهای پاسارگارد ناقص است.');
            foreach ($page['nodes'] as $node) {
                ensureFleet(is_int($node['id']??null) && $node['id']>0 && is_string($node['name']??null) &&
                    is_string($node['address']??null) && is_string($node['status']??null),'ساختار نود پاسارگارد معتبر نیست.');
                ensureFleet(!isset($nodes[$node['id']]),'شناسهٔ تکراری در فهرست پاسارگارد.');
                $nodes[$node['id']]=array_intersect_key($node,array_flip(['id','name','address','status']));
            }
            if (count($nodes)===$total) { return array_filter($nodes,static fn($n)=>$n['status']!=='disabled'); }
            ensureFleet(count($page['nodes'])===100 && count($nodes)<$total,'صفحه‌بندی پاسارگارد ناقص است.');
        }
        throw new FleetError('فهرست نودها بیش از حد طولانی است.');
    }

    public static function normalize(?array $raw): array
    {
        $total=ServerTelemetry::number($raw['mem_total']??null);
        $used=ServerTelemetry::number($raw['mem_used']??null);
        return ['rx'=>ServerTelemetry::number($raw['incoming_bandwidth_speed']??null),
            'tx'=>ServerTelemetry::number($raw['outgoing_bandwidth_speed']??null),
            'cpu'=>ServerTelemetry::number($raw['cpu_usage']??null,100),
            'cores'=>ServerTelemetry::number($raw['cpu_cores']??null,8192),
            'memUsed'=>$used,'memTotal'=>$total,
            'ram'=>$used!==null && $total>0 && $used<=$total ? round(100*$used/$total,1) : null,
            'uptime'=>ServerTelemetry::number($raw['uptime']??null)];
    }

    public function collect(string $panel,int $now): bool
    {
        $config=$this->config($panel);
        if (empty($config['enabled'])) { return true; }
        $cache=$this->db->get('pg-nodes:'.$panel);
        if (($cache['scope']??null)!==$config['scope']) { $cache=[]; }
        $nodes=$cache['nodes']??[];
        $at=$cache['at']??0;
        $inventoryError='';
        if ($now-$at>=300) {
            try { $nodes=$this->discover($config); $at=$now; }
            catch (Throwable $error) { $inventoryError=FleetEngine::error($error); }
        }
        $stats=[];
        $error=$inventoryError;
        $statsOk=false;
        if ($nodes) {
            try {
                $stats=$this->get($config,'/api/nodes/realtime_stats');
                foreach ($stats as $id=>$row) {
                    ensureFleet(ctype_digit((string)$id) && ($row===null || is_array($row)),'پاسخ آمار لحظه‌ای معتبر نیست.');
                }
                $statsOk=true;
            } catch (Throwable $failure) { $error=FleetEngine::error($failure); }
        }
        if ($config!==$this->config($panel)) { return true; }
        $telemetry=new ServerTelemetry($this->db);
        $saveHistory=intdiv($now,ServerTelemetry::INTERVAL)!==($cache['historySlot']??null);
        $db=$this->db->db;
        $db->beginTransaction();
        try {
            foreach ($nodes as $id=>&$node) {
                $key='pg:'.$panel.':'.$config['scope'].':'.$id;
                $node['key']=$key;
                if ($statsOk) {
                    $sample=is_array($stats[$id]??null)?$stats[$id]:null;
                    $values=self::normalize($sample);
                    $node['sample']=$values+['at'=>$now,'ok'=>$sample!==null];
                    if ($saveHistory) { $telemetry->write($key,$now,$values,$sample!==null); }
                } elseif ($saveHistory) {
                    $telemetry->write($key,$now,[],false);
                }
            }
            unset($node);
            $this->db->set('pg-nodes:'.$panel,['scope'=>$config['scope'],'at'=>$at,'nodes'=>$nodes,'error'=>$error,'checked'=>$now,
                'historySlot'=>intdiv($now,ServerTelemetry::INTERVAL)]);
            $db->commit();
        } catch (Throwable $failure) { $db->rollBack(); throw $failure; }
        return $error==='';
    }

    public function view(): array
    {
        $result=[];
        foreach (self::PANELS as $panel) {
            $config=$this->config($panel);
            $cache=$this->db->get('pg-nodes:'.$panel);
            if (($cache['scope']??null)!==($config['scope']??null)) { $cache=[]; }
            $result[$panel]=['configured'=>!empty($config['key']),'enabled'=>!empty($config['enabled']),
                'nodes'=>array_values($cache['nodes']??[]),'checked'=>$cache['checked']??0,'error'=>$cache['error']??''];
        }
        return $result;
    }
}
