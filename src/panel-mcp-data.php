<?php
declare(strict_types=1);

require_once __DIR__.'/fleet-review-access.php';
require_once __DIR__.'/pasarguard-observer.php';

final class PanelMcpData
{
    private const FLOAT_PROOF=['answer','testedAt','checks','metrics','probes','monitorNetworks','networks',
        'nodeName','sid','testRoute','meanKBps','retiredAttempt','manualApprovedAt'];

    public function __construct(private FleetStore $db) {}

    public function status(?string $node,int $now): array
    {
        $view=(new FleetReviewAccess($this->db))->snapshot($now,true);
        if ($node!==null) {
            ensureFleet(isset($view['nodes'][$node]),'Unknown server. Use get_monitor_status without a filter.');
            $view['nodes']=[$node=>$view['nodes'][$node]];
        }
        return $view;
    }

    public function operations(int $now): array
    {
        $db=$this->db;
        $base=$db->base;
        $state=(new Store($base['data_dir']))->read($base);
        $live=(new FleetReviewDiagnostics($db))->liveContext($state);
        $settings=$db->settings();
        foreach (['primary'=>'cdnMain','backup'=>'cdnBackup'] as $route=>$setting) {
            $live['routes'][$route]['configured']=$live['routes'][$route]['configured'] || !empty($settings[$setting]);
        }
        $nodes=[];
        foreach ($settings['nodes'] as $id=>$node) {
            $rotation=self::only($db->get('job:'.$id),['stage','old','new','at','manual','nextVerify']);
            $reboot=self::only($db->get('reboot:'.$id),['ip','at','next']);
            $repair=self::only($db->get('pg:'.$id)['job']??[],['stage','at','next','reason']);
            if ($rotation || $reboot || $repair) { $nodes[$node['name']]=compact('rotation','reboot','repair'); }
        }
        $checks=$db->get('float-verification-queue')+FleetFloatScan::verificationInbox($db);
        foreach (FleetFloatScan::activeVerifications($db) as $row) { $checks[$row['fid']]=$row; }
        $verification=[];
        foreach ($checks as $row) {
            $verification[]=self::only($row,['fid','ip','next','checks','nodeName','originName','retiredAttempt','monitorNetworks'])
                +['stage'=>$row['stage']??'queued','reason'=>FleetReviewDiagnostics::reason($row['error']??null)];
        }
        $scan=$db->get('float-scan');
        $lanes=[];
        foreach ($scan['lanes']??[] as $lane) {
            $lanes[]=self::only($lane,['fid','ip','stage','createdAt','next','monitorNetworks'])
                +['reason'=>FleetReviewDiagnostics::reason($lane['error']??null)];
        }
        $deleting=[];
        foreach ($db->get('float-free-deletes') as $id=>$row) {
            $deleting[]=self::only($row,['ip','next','deadline'])+['fid'=>$id];
        }
        $cdn=self::only($state,['threshold','dry_run','paused','last_run']);
        $counts=array_count_values(array_column($state['pool'],'status'));
        $cdn['manual_queue']=['queued'=>$counts['queued']??0,'ready'=>$counts['available']??0,
            'paused'=>(bool)($state['manual']['paused']??true),'last_worker_at'=>$state['live']['last_step']??null,
            'active'=>($state['live']['active']['purpose']??null)==='manual'?$state['live']['active']['ip']:null];
        $cdn['targets']=[];
        foreach ($base['domains'] as $domain) {
            $target=$state['targets'][$domain]??[];
            $cdn['targets'][$domain]=self::only($target,['current_ip','changed_at','not_before','emergency_active'])
                +['pending'=>self::only($target['pending']??[],['old','new','at','stage','from_emergency'])];
        }
        return ['time'=>$now,'automation'=>(new AutomationPause($base['data_dir']))->status(),
            'nodes'=>$nodes,'cdn'=>$cdn,'live'=>$live,'floating'=>[
            'scan'=>self::only($scan,['stage','goal','built','done','green','red','review','unknown','published','deleted',
                'nodeName','loc','next','windowEnds','stopRequested','finishRequested','checks']),
            'lanes'=>$lanes,'verification'=>$verification,'deleting'=>$deleting,
        ]];
    }

    public function floating(array $args): array
    {
        $db=$this->db;
        $inventory=$db->get('inventory');
        $floats=$inventory['floats']??[];
        $used=$db->get('used');
        $ready=array_column(FleetEngine::pool($inventory,$db->settings()['prefix'],$used),null,'id');
        $servers=array_column($inventory['servers']??[],'name','id');
        if (isset($args['ip'])) {
            ensureFleet(filter_var($args['ip'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false,'Invalid IPv4 address.');
            $floats=array_values(array_filter($floats,static fn($float)=>$float['ip']===$args['ip']));
        }
        $offset=$args['offset']??0;
        $limit=$args['limit']??20;
        $page=['floats'=>array_slice($floats,$offset,$limit)];
        $quality=FleetFloatScan::quality($db,$page);
        $history=FleetFloatScan::testHistory($db,$page,!isset($args['ip']));
        $reviews=$db->get('reviews');
        $rows=[];
        foreach ($page['floats'] as $float) {
            $id=$float['id'];
            $rows[]=self::only($float,['id','ip','name','zone','server','blocked'])+[
                'serverName'=>$float['server']!==null?($servers[$float['server']]??null):null,'ready'=>isset($ready[$id]),
                'reserved'=>isset($used[$float['ip']]),
                'review'=>self::only($reviews[$id]??[],['stage','next','at','operation']),
                'quality'=>self::only($quality[$id]??[],self::FLOAT_PROOF),
                'history'=>array_map(static fn($row)=>self::only($row,self::FLOAT_PROOF),$history[$id]??[]),
            ];
        }
        $result=['inventoryAt'=>$inventory['at']??null,'total'=>count($floats),'items'=>$rows,
            'nextOffset'=>$offset+$limit<count($floats)?$offset+$limit:null];
        if (isset($args['ip'])) {
            $result['filterHistory']=$db->sql('SELECT fid,ip,node,source,detected_at,deleted_at FROM float_filter_history
                WHERE ip=? ORDER BY detected_at DESC LIMIT 20',[$args['ip']])->fetchAll();
        }
        return $result;
    }

    public function metrics(array $args,int $now): array
    {
        $sources=$this->telemetrySources();
        $target=$args['target']??null;
        if ($target===null) {
            $offset=$args['offset']??0;
            $limit=$args['limit']??40;
            return ['targets'=>array_slice(array_values($sources),$offset,$limit),
                'nextOffset'=>$offset+$limit<count($sources)?$offset+$limit:null];
        }
        $matches=isset($sources[$target])?[$sources[$target]]:array_values(array_filter($sources,
            static fn($source)=>$source['name']===$target));
        ensureFleet(count($matches)===1,'Unknown or ambiguous telemetry target. List targets first.');
        $source=$matches[0];
        $until=$args['until']??$now;
        ensureFleet($until<=$now,'Telemetry end time is in the future.');
        $history=(new ServerTelemetry($this->db))->history($source['target'],$until-3600*($args['hours']??6),
            $until,$now,$args['compare_previous_day']??false);
        if (!($args['include_series']??false)) { unset($history['series'],$history['previous']['series']); }
        return ['source'=>$source,'units'=>['rx'=>'bytes/s','tx'=>'bytes/s','ram'=>'percent',
            'cpu'=>$source['kind']==='haproxy'?'load average':'percent'],
            'series_columns'=>['unix_time','rx','tx','cpu','ram','ok_samples','missing_samples','traffic_drop']]+$history;
    }

    private function telemetrySources(): array
    {
        $sources=[];
        foreach ($this->db->settings()['nodes'] as $id=>$node) {
            if (empty($node['edge'])) { continue; }
            $target='edge:'.$id;
            $sources[$target]=['target'=>$target,'kind'=>'haproxy','name'=>$node['name']];
        }
        foreach ((new PasarGuardObserver($this->db))->view() as $panel=>$data) {
            foreach ($data['nodes'] as $node) {
                if (empty($node['key'])) { continue; }
                $sources[$node['key']]=['target'=>$node['key'],'kind'=>'pasarguard','name'=>$node['name'],'panel'=>$panel];
            }
        }
        if ($this->db->sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='inventory_hosts'")->fetchColumn()) {
            foreach ($this->db->sql('SELECT id,name FROM inventory_hosts ORDER BY name,id') as $host) {
                $target='ssh:'.$host['id'];
                $sources[$target]=['target'=>$target,'kind'=>'ssh','name'=>$host['name']];
            }
        }
        return $sources;
    }

    private static function only(array $row,array $keys): array
    {
        return array_intersect_key($row,array_flip($keys));
    }
}
