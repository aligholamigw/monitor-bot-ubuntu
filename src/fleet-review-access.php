<?php
declare(strict_types=1);

require_once __DIR__.'/fleet-review-diagnostics.php';

final class FleetReviewAccess
{
    private const KEY='panel-review-access';
    private const LIFETIME=7200;

    public function __construct(private FleetStore $db) {}

    public function issue(int $now,bool $diagnostics=false): array
    {
        $token=bin2hex(random_bytes(32));
        $expires=$now+self::LIFETIME;
        $this->db->set(self::KEY,['hash'=>hash('sha256',$token),'expires'=>$expires,'diagnostics'=>$diagnostics]);
        return compact('token','expires','diagnostics');
    }

    public function revoke(): void
    {
        $this->db->set(self::KEY,[]);
    }

    public function status(int $now): array
    {
        $grant=$this->db->get(self::KEY);
        $expires=$grant['expires']??0;
        return $expires>$now?['expires'=>$expires,'diagnostics'=>($grant['diagnostics']??false)===true]:['expires'=>0];
    }

    public function allows(string $header,int $now): bool
    {
        return $this->scope($header,$now)!==null;
    }

    public function scope(string $header,int $now): ?string
    {
        if (!preg_match('/^Bearer ([0-9a-f]{64})$/D',$header,$match)) { return null; }
        $grant=$this->db->get(self::KEY);
        if (($grant['expires']??0)<=$now || !is_string($grant['hash']??null)
            || !hash_equals($grant['hash'],hash('sha256',$match[1]))) { return null; }
        return ($grant['diagnostics']??false)===true?'diagnostics':'status';
    }

    public function snapshot(int $now,bool $diagnostics=false): array
    {
        $cfg=$this->db->settings();
        $base=$this->db->base;
        $state=(new Store($base['data_dir']))->read($base);
        $cdn=[];
        foreach ($base['domains'] as $domain) {
            $target=$state['targets'][$domain]??[];
            $samples=[];
            foreach ($target['samples']??[] as $worker=>$sample) {
                if (!in_array($worker,FleetEngine::WORKERS,true)) { continue; }
                $samples[$worker]=array_intersect_key($sample,array_flip(['ts','status','count']));
            }
            $cdn[$domain]=['ip'=>$target['current_ip']??null,'networks'=>$samples,
                'emergencyActive'=>!empty($target['emergency_active'])];
        }
        $nodes=[];
        foreach ($cfg['nodes'] as $id=>$node) {
            $status=$this->db->get('state:'.$id);
            $edges=$status['edge']??[];
            $watch=$status['rotationWatch']??[];
            $nodes[$node['name']]=[
                'mode'=>$node['mode'],'threshold'=>$node['threshold'],
                'observedIp'=>$status['ip']??null,'at'=>$status['at']??null,
                'signal'=>$status['signal']??null,'streak'=>$status['streak']??0,
                'networks'=>$status['votes']??[],
                'traffic'=>array_intersect_key($edges,array_flip(['at','mbps','base','connections','load','memory',
                    'download_mbs','upload_mbs','total_mbs'])),
                'recovery'=>array_intersect_key($watch,array_flip(['stage','confirmed','dnsAt','restartAt','restartConfirmed','checkAt'])),
                'lastRecoveryHealth'=>array_intersect_key($status['rotationLocal']??[],
                    array_flip(['at','afterRestart','service','mem_available_pct','load_per_cpu','service_memory_bytes',
                        'syn_recv_host','syn_sent_host','listen_overflows_host','listen_drops_host'])),
            ];
        }
        $connections=[];
        $health=$this->db->get('health');
        foreach (['p1','p2'] as $key) {
            $fallback=$key==='p1'?'backup_monitor_url':'monitor_url';
            $feed=$this->db->get('feed:'.$key);
            $checked=$feed['at']??0;
            $status=match(true) {
                !$cfg[$key] && empty($base[$fallback])=>'unconfigured',
                !$checked || ($feed['revision']??null)!==$cfg['revision'] || $now-$checked>65=>'stale',
                ($feed['status']??null)==='متصل'=>'connected',
                default=>'unavailable',
            };
            $connections[$key]=['status'=>$status,'at'=>$checked];
        }
        $inventoryAt=$this->db->get('inventory')['at']??0;
        $connections['hetzner']=['status'=>match(true) {
            !$cfg['hetzner']=>'unconfigured',
            isset($health['hetzner']) && $health['hetzner']!=='متصل'=>'unavailable',
            !$inventoryAt || $now-$inventoryAt>360=>'stale',
            default=>'connected',
        },'at'=>$inventoryAt];
        $recent=$this->recentEvents($diagnostics);
        $snapshot=['time'=>$now,'workerAt'=>$this->db->get('beat',0),'connections'=>$connections,'nodes'=>$nodes,
            'cdn'=>['lastRun'=>$state['last_run']??0,'maxSampleAge'=>$base['max_sample_age']??300,'domains'=>$cdn],
            'recent'=>$recent];
        if ($diagnostics) {
            $snapshot['diagnostics']=true;
            $snapshot['live']=(new FleetReviewDiagnostics($this->db))->liveContext($state);
        }
        return $snapshot;
    }

    private function recentEvents(bool $diagnostics): array
    {
        $kinds=['rotate','recover','emergency-on','rotation-haproxy-restart','rotation-haproxy-unconfirmed','rotation-stable',
            'rotation-watch-timeout','reboot-request','reboot-restored','reboot-healthy','outage-restart'];
        if ($diagnostics) {
            $kinds=[...$kinds,'edge-first-warning','edge-first-recovered','outage-reload','outage','repair','reboot-timeout'];
        }
        $markers=implode(',',array_fill(0,count($kinds),'?'));
        $events=$this->db->sql("SELECT at,node,kind,msg FROM events WHERE kind IN ($markers)
            ORDER BY id DESC LIMIT ?",[...$kinds,$diagnostics?40:20])->fetchAll();
        foreach ($events as &$event) {
            if ($diagnostics && $event['kind']==='reboot-request') {
                $event['trigger']=array_search($event['msg'],FleetEngine::REBOOT_MESSAGES,true)?:'unknown';
            }
            unset($event['msg']);
        }
        unset($event);
        return $events;
    }
}
