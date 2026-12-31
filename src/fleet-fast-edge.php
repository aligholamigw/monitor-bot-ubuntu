<?php
declare(strict_types=1);

trait FleetFastEdge
{
    private function trafficBaseline(string $id,int $now): ?float
    {
        $row=$this->db->sql('SELECT AVG(mbps) AS avg,COUNT(*) AS samples,MIN(at) AS oldest
            FROM metrics WHERE node=? AND at>=? AND at<?',[$id,max($now-600,$this->db->get('server-switch-at:'.$id,0)),$now])->fetch();
        return ($row['samples']??0)>=8 && ($row['oldest']??$now)<=$now-300 && ($row['avg']??0)>=10
            ? (float)$row['avg'] : null;
    }

    public static function edgeWarning(array $st,int $now,int $floor): ?int
    {
        $times=[];
        foreach ($st['votes']??[] as $vote) {
            if ($vote['state']==='red' && $vote['ts']>max($floor,$now-180)) { $times[]=$vote['ts']; }
        }
        return count($times)>=2 ? max($times) : null;
    }

    public static function pasarGuardReason(array $node,array $st,?float $baseline,?array $edge,int $now): ?string
    {
        $primary=array_slice($st['votes']??[],0,3);
        $mtn=array_slice($st['votes']??[],3,2);
        $floor=max($node['floor']??0,$now-180);
        $weak=count(array_filter($mtn,fn($v)=>($v['weak_hosts']??0)>intdiv(count($node['hosts']),2) && $v['weak_at']>$floor));
        $red=count(array_filter($primary,fn($v)=>$v['state']==='red' && $v['ts']>$floor));
        if ($red===3 && $weak===2 && $baseline!==null && $edge!==null && $edge['mbps']>=$baseline*0.8) {
            return 'three_red_two_amber_stable_traffic';
        }
        $changed=$st['lastChange']??0;
        if ($changed>0 && $now-$changed<=900 && ($st['last_rotated_ip']??'')===($st['ip']??'')
            && self::edgeWarning($st,$now,$changed)!==null) {
            return 'failure_after_ip_rotation';
        }
        return null;
    }

    private function earlyHaproxy(string $id,array $node,array &$st,?array $edge,int $now): void
    {
        $redAt=self::edgeWarning($st,$now,max($node['floor']??0,$st['repairAt']??0));
        $baseline=$st['traffic_baseline'];
        $newTraffic=$edge && !empty($edge['stamp']) && $edge['stamp']!==($st['edge']['stamp']??'');
        $reference=$st['incident']['base']??$baseline??($edge['base']??null);
        $dropped=$newTraffic && $reference>=10 && $edge['mbps']<=$reference*(1-$node['drop']/100);
        $previous=$st['early_haproxy']??[];
        if ($redAt===null && !$dropped) { return; }
        if ($st['ip']==='' && !$dropped) { return; }
        $attempts=$previous['attempts']??(empty($previous)?0:1);
        if ($attempts>=($node['reloads']??1) || (!empty($previous['confirmed']) && !$dropped)) { return; }
        if (isset($previous['at']) && $now-$previous['at']<90) { return; }
        if ($redAt!==null && $redAt===($previous['red_at']??null) && !$dropped) { return; }
        $st['early_haproxy']=['at'=>$now,'ip'=>$st['ip'],'red_at'=>$redAt,'baseline'=>$reference??0,
            'attempts'=>$attempts+1,'confirmed'=>false,
            'reason'=>$redAt!==null?'two_fresh_red':'traffic_drop'];
        if ($dropped) { $st['traffic_drop_active']=true; }
        $this->db->set('state:'.$id,$st);
        $this->db->event($node['name'],'edge-first-warning','اولین هشدار ثبت شد. ریلود HAProxy درخواست می‌شود.',false);
        $panelError=null;
        try { $this->api->edge($node,true); }
        catch (Throwable $error) { $panelError=$error; }

        try {
            $inventory=$this->db->get('inventory');
            $server=$this->api->server($node,($inventory['at']??0)>=$now-300?$inventory:$this->api->inventory());
            $health=$panelError?null:$this->api->haproxyHealth($node,$server);
            if ($health!==null) {
                Diagnostics::write($this->db->base,'fleet.edge_first_health',['node'=>$node['name'],'local'=>$health]);
            }
            if (($health['service']??'')!=='active') {
                $this->api->restartHaproxy($node,$server);
                $method='ssh_restart';
            } else {
                $method='panel_reload';
            }
            $st['early_haproxy']['confirmed']=true;
            $st['early_haproxy']['method']=$method;
            $this->db->event($node['name'],'edge-first-recovered','عملیات HAProxy انجام شد و فعال بودن سرویس تأیید شد.',false);
        } catch (Throwable $error) {
            $st['early_haproxy']['error']=self::error($error);
            Diagnostics::write($this->db->base,'fleet.edge_first_error',['node'=>$node['name'],
                'panel'=>($panelError?self::error($panelError):null),'detail'=>$st['early_haproxy']['error']]);
        }
    }

    private static function targetedAfterReload(array $st,int $now): bool
    {
        $action=$st['early_haproxy']??[];
        if (($st['signal']??'')!=='pattern' || empty($action['confirmed']) || $now-($action['at']??0)>300) { return false; }
        $votes=array_slice($st['votes'],0,3);
        return count(array_filter($votes,fn($v)=>$v['state']==='red' && $v['ts']>$now-180))===3
            && count(array_filter($votes,fn($v)=>$v['ts']>$action['at']))>=2
            && (bool)array_filter(array_slice($st['votes'],3,2),fn($v)=>$v['state']==='up' && $v['ts']>$now-180);
    }
}
