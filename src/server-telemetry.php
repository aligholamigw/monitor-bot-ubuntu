<?php
declare(strict_types=1);

final class ServerTelemetry
{
    private static ?WeakMap $initialized=null;
    public const RETENTION = 8 * 86400;
    public const INTERVAL = 30;

    public function __construct(private FleetStore $db)
    {
        self::$initialized??=new WeakMap();
        if (isset(self::$initialized[$db])) { return; }
        $db->db->exec('CREATE TABLE IF NOT EXISTS server_samples (
            target TEXT NOT NULL, at INTEGER NOT NULL, rx REAL, tx REAL, cpu REAL, ram REAL,
            status INTEGER NOT NULL, PRIMARY KEY(target,at)
        ) WITHOUT ROWID;
        CREATE INDEX IF NOT EXISTS server_samples_time ON server_samples(at);');
        self::$initialized[$db]=true;
    }

    public static function number(mixed $value, float $max=1e15): ?float
    {
        return is_numeric($value) && is_finite((float)$value) && $value>=0 && $value<=$max ? (float)$value : null;
    }

    public function write(string $target,int $at,array $sample,bool $available): void
    {
        $this->db->sql('INSERT INTO server_samples VALUES(?,?,?,?,?,?,?) ON CONFLICT(target,at) DO UPDATE SET
            rx=excluded.rx,tx=excluded.tx,cpu=excluded.cpu,ram=excluded.ram,status=excluded.status
            WHERE excluded.status=1 OR server_samples.status=0',[
            $target,intdiv($at,self::INTERVAL)*self::INTERVAL,$sample['rx']??null,$sample['tx']??null,
            $sample['cpu']??null,$sample['ram']??null,(int)$available,
        ]);
    }

    public function trim(int $now): void
    {
        $this->db->sql('DELETE FROM server_samples WHERE at<?',[$now-self::RETENTION]);
    }

    public function history(string $target,int $from,int $until,int $now,bool $compare=false): array
    {
        $until=min($now,$until ?: $now);
        $from=max($from ?: $until-3600,$now-self::RETENTION);
        ensureFleet($until-$from>=300,'بازه باید دست‌کم پنج دقیقه و در هشت روز اخیر باشد.');
        $step=max(self::INTERVAL,(int)ceil(($until-$from)/(300*self::INTERVAL))*self::INTERVAL);
        $start=intdiv($from,$step)*$step;
        $result=$this->readHistory($target,$from,$until,$step,$start,$now-self::RETENTION);
        if ($compare) {
            $result['previous']=$this->readHistory($target,$from-86400,$until-86400,$step,$start-86400,$now-self::RETENTION);
        }
        return $result;
    }

    public function fleetHistory(array $panels,int $hours,int $now,bool $compare): array
    {
        $targets=$this->fleetTargets($panels);
        $from=$now-$hours*3600;
        $step=max(60,(int)ceil($hours*3600/(300*60))*60);
        $start=intdiv($from,$step)*$step;
        $result=$this->fleetSeries($targets,$from,$now,$step,$start,$now);
        if ($compare) {
            $result['previous']=$this->fleetSeries($targets,$from-86400,$now-86400,$step,$start-86400,$now);
        }
        return $result;
    }

    private function fleetTargets(array $panels): array
    {
        $db=$this->db;
        $servers=array_column($db->get('inventory')['servers']??[],null,'id');
        $links=$db->get('links');
        $targets=[];
        $identity=static function(string $address,string $fallback): string {
            $address=strtolower(rtrim(trim($address),'.'));
            $packed=inet_pton($address);
            return $address===''?$fallback:'addr:'.($packed!==false?inet_ntop($packed):$address);
        };
        foreach ($db->settings()['nodes'] as $id=>$node) {
            if (empty($node['edge'])) { continue; }
            $key='edge:'.$id;
            $targets[$key]=[$identity($servers[$node['serverId']??0]['ip']??'',$key),0];
        }
        foreach ($panels as $panel) {
            if (!$panel['enabled']) { continue; }
            foreach ($panel['nodes'] as $node) {
                if (empty($node['key'])) { continue; }
                $targets[$node['key']]=[$identity($node['address'],$node['key']),1];
            }
        }
        if ($db->sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='inventory_hosts'")->fetchColumn()) {
            foreach ($db->sql('SELECT id,ip FROM inventory_hosts') as $host) {
                $key='ssh:'.$host['id'];
                $edge=$targets['edge:'.($links[$host['id']]['node']??'')]??null;
                $targets[$key]=[$edge[0]??$identity($host['ip'],$key),2];
            }
        }
        return $targets;
    }

    private function fleetSeries(array $targets,int $from,int $until,int $step,int $start,int $now): array
    {
        $expected=count(array_unique(array_column($targets,0)));
        $series=[];
        $summary=['samples'=>0,'peak'=>null];
        $rows=[];
        if ($expected) {
            // Average each source first so a faster sampler cannot inflate a host's share of a graph bucket.
            $rows=$this->db->sql("WITH sources AS (
                SELECT key AS target,json_extract(value,'$[0]') AS host,json_extract(value,'$[1]') AS priority FROM json_each(?)
            ), source_means AS (
                SELECT (s.at-?)/? AS bucket,p.host,p.priority,s.target,AVG(s.rx) AS rx,AVG(s.tx) AS tx
                FROM sources p JOIN server_samples s ON s.target=p.target AND s.at BETWEEN ? AND ?
                WHERE s.status=1 AND s.rx IS NOT NULL AND s.tx IS NOT NULL
                GROUP BY s.target,bucket
            ), ranked AS (
                SELECT bucket,rx,tx,ROW_NUMBER() OVER (PARTITION BY bucket,host ORDER BY priority,target) AS position
                FROM source_means
            ) SELECT bucket,ROUND(SUM(rx),1) AS rx,ROUND(SUM(tx),1) AS tx,COUNT(*) AS covered
              FROM ranked WHERE position=1 GROUP BY bucket",
                [json_encode($targets,JSON_THROW_ON_ERROR),$start,$step,max($from,$now-self::RETENTION),$until])
                ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        }
        for ($time=$start,$i=0;$time<=$until;$time+=$step,$i++) {
            $row=$rows[$i]??null;
            $covered=(int)($row['covered']??0);
            $series[]=[$time,$row?(float)$row['rx']:null,$row?(float)$row['tx']:null,null,null,$covered,$row?$expected-$covered:0,false];
            if ($row) {
                $summary['samples']++;
                $summary['peak']=max($summary['peak'],(float)$row['rx']+(float)$row['tx']);
            }
        }
        return compact('from','until','step','series','summary','expected');
    }

    private function readHistory(string $target,int $from,int $until,int $step,int $start,int $floor): array
    {
        $points=[];
        $events=[];
        $recent=[];
        $incident=null;
        $summary=['samples'=>0,'missing'=>0,'peak'=>null,'cpu'=>null,'ram'=>null,'drops'=>0,'mean'=>null];
        $rates=0;
        $rateTotal=0.0;
        $rows=$this->db->sql('SELECT at,rx,tx,cpu,ram,status FROM server_samples
            WHERE target=? AND at BETWEEN ? AND ? ORDER BY at',[$target,max($from,$floor),$until]);
        foreach ($rows as $row) {
            $time=(int)$row['at'];
            $bucket=intdiv($time-$start,$step);
            $point=$points[$bucket]??['values'=>[[],[],[],[]],'ok'=>0,'missing'=>0,'drop'=>false];
            $availability=$row['status']?'ok':'missing';
            $point[$availability]++;
            $summary[$row['status']?'samples':'missing']++;
            $rate=$row['rx']!==null && $row['tx']!==null ? $row['rx']+$row['tx'] : null;
            while ($recent && $recent[0][0]<$time-600) { array_shift($recent); }
            $baseline=count($recent)>=5 ? array_sum(array_column($recent,1))/count($recent) : null;
            $continuing=$incident && $time-$incident['end']<=60 && $rate!==null && $rate<=$incident['baseline']*.7;
            $drop=$continuing || ($rate!==null && $baseline>=100000 && $rate<=$baseline*.5);
            if ($drop) {
                $point['drop']=true;
                if (!$incident || $time-$incident['end']>60) {
                    if ($incident) { $events[]=$incident; }
                    $summary['drops']++;
                    $incident=['at'=>$time,'end'=>$time,'lowest'=>$rate,'baseline'=>$baseline,'cpu'=>null,'ram'=>null];
                }
                $incident['end']=$time;
                $incident['lowest']=min($incident['lowest'],$rate);
                foreach (['cpu','ram'] as $key) {
                    if ($row[$key]!==null) { $incident[$key]=max($incident[$key],$row[$key]); }
                }
            } else {
                if ($incident) { $events[]=$incident; $incident=null; }
                if ($rate!==null) { $recent[]=[$time,$rate]; }
            }
            if ($rate!==null) { $summary['peak']=max($summary['peak'],$rate); $rates++; $rateTotal+=$rate; }
            foreach (['cpu','ram'] as $key) {
                if ($row[$key]!==null) { $summary[$key]=max($summary[$key],$row[$key]); }
            }
            foreach (['rx','tx','cpu','ram'] as $i=>$key) {
                if ($row[$key]!==null) { $point['values'][$i][]=$row[$key]; }
            }
            $points[$bucket]=$point;
        }
        if ($incident) { $events[]=$incident; }
        if ($rates>0) { $summary['mean']=$rateTotal/$rates; }
        $series=[];
        for ($time=$start,$i=0;$time<=$until;$time+=$step,$i++) {
            $point=$points[$i]??null;
            $values=$point ? array_map(static fn($values,$i)=>$values
                ? round($i<2 ? array_sum($values)/count($values) : max($values),1) : null,$point['values'],[0,1,2,3])
                : [null,null,null,null];
            $series[]=[$time,...$values,$point['ok']??0,$point['missing']??0,$point['drop']??false];
        }
        return compact('from','until','step','series','summary')+['events'=>array_slice(array_reverse($events),0,100),
            'partial'=>$from<$floor];
    }
}
