<?php
declare(strict_types=1);

trait FleetFloatingSync
{
    private const FLOAT_AUDIT_INTERVAL=43200;

    public static function floatingReconciliation(array $assigned, array $all, array $previous, array $protected,
        bool $allowRemove, int $now): array
    {
        $managed=array_values(array_unique([...(array)($previous['managed']??[]), ...$assigned]));
        $missing=$previous['missing']??[];
        $remove=[];
        foreach ($managed as $ip) {
            if (in_array($ip,$all,true) || in_array($ip,$protected,true)) {
                unset($missing[$ip]);
                continue;
            }
            if (!$allowRemove) { continue; }
            $missing[$ip]??=$now;
            if ($now-$missing[$ip]>=self::FLOAT_AUDIT_INTERVAL) { $remove[]=$ip; }
        }
        return compact('managed','missing','remove');
    }

    private function floatingSync(string $id,array $node,array $server,array $inventory,int $now,bool $scheduled): void
    {
        $db=$this->db;
        $key='floats:'.$id;
        $previous=$db->get($key);
        // Do not carry authority to delete addresses onto a different machine or interface.
        if (($previous['machine']??null)!==[$server['id'],$server['ip'],$node['iface']]) { $previous=[]; }
        $state=$db->get('state:'.$id);
        $current='';
        if ($scheduled && ($state['signal']??'')==='healthy' && $now-($state['at']??0)<=90) {
            try { $current=$this->api->record($node)['content']; }
            catch (Throwable $error) {
                Diagnostics::write($db->base,'fleet.floating_dns_error',['node'=>$node['name']]+Diagnostics::error($error));
            }
        }
        $allowRemove=$scheduled && $current!=='' && $current===($state['ip']??'')
            && $now-($previous['audit_at']??0)>=self::FLOAT_AUDIT_INTERVAL;
        $assigned=self::assignedIps($inventory,$server,$current);
        $all=array_column($inventory['floats'],'ip');
        $protection=[$server['ip'],$current,$state['ip']??'',$state['newIp']??''];
        $plan=self::floatingReconciliation($assigned,$all,$previous,$protection,$allowRemove,$now);
        $result=$this->api->persistFloating($node,$server,$assigned,$plan['remove']);
        $removed=$result['removed'];
        $unmanaged=array_values(array_diff($result['present'],$all,$plan['managed'],$protection));
        foreach ($plan['remove'] as $retired) { unset($plan['missing'][$retired]); }
        $db->set($key,['machine'=>[$server['id'],$server['ip'],$node['iface']],
            'managed'=>array_values(array_diff($plan['managed'],$plan['remove'])),'missing'=>$plan['missing'],
            'assigned'=>$assigned,'at'=>$now,'audit_at'=>$allowRemove?$now:($previous['audit_at']??0),
            'next'=>$now+self::FLOAT_AUDIT_INTERVAL, 'removed'=>$removed,'unmanaged'=>$unmanaged]);
        Diagnostics::write($db->base,'fleet.floating_sync',['node'=>$node['name'],'assigned'=>$assigned,
            'absent_candidates'=>array_keys($plan['missing']),'removed'=>$removed,'unmanaged'=>$unmanaged,'audited'=>$allowRemove]);
        if ($removed) {
            $db->event($node['name'],'floating-cleanup','شناورهای منقضی از کارت شبکه حذف شدند • '.implode('، ',$removed));
        }
    }

    public function maintainFloating(int $now): void
    {
        foreach ($this->api->cfg['nodes'] as $id=>$node) {
            if ($node['mode']!=='live' || $node['user']!=='root' || $this->db->get('job:'.$id)
                || $this->db->get('reboot:'.$id)) { continue; }
            $data=$this->db->get('floats:'.$id);
            $state=$this->db->get('state:'.$id);
            if (self::domainAwaiting($node,$state)) { continue; }
            $auditDue=($state['signal']??'')==='healthy' && $now-($state['at']??0)<=90
                && $now-($data['audit_at']??0)>=self::FLOAT_AUDIT_INTERVAL && $now-($data['at']??0)>=300;
            if (($data['next']??0)>$now
                && !$auditDue
                && ($state['lastChange']??0)<=($data['at']??0)
                && ($state['repairAt']??0)<=($data['at']??0)
                && ($node['floor']??0)<=($data['at']??0)) { continue; }
            // A recent error backs off even when an IP changed since the last successful write.
            if (($data['retry']??0)>$now) { continue; }
            try {
                $inventory=$this->api->inventory();
                $server=$this->api->server($node,$inventory);
                $this->floatingSync($id,$node,$server,$inventory,$now,true);
            } catch (Throwable $error) {
                $detail=self::error($error);
                $this->db->set('floats:'.$id,['retry'=>$now+90,'error'=>$detail]+$data);
                Diagnostics::write($this->db->base,'fleet.floating_sync_error',['node'=>$node['name'],'detail'=>$detail]);
            }
            // Bound SSH work per pass so a queued reboot gets priority on the following pass.
            return;
        }
    }
}
