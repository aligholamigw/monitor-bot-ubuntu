<?php
declare(strict_types=1);

trait FleetSignals
{
    private const NETWORK_VOTE_AGE = 300;
    private const NETWORK_STREAK_GAP = 420;

    public static function signal(array $n, array $feeds, int $now): array
    {
        $rows = $hostsByIp = $votesByIp = $outageByIp = [];
        $outageSampleTimes = [];
        foreach ($n['hosts'] as $host) {
            [$panel, $domain] = explode(':', $host);
            $feed = $feeds[$panel] ?? [];
            $sources = array_column($feed['sources'] ?? [], null, 'id');
            $workers = array_column($feed['workers'] ?? [], null, 'id');
            $found = false;
            foreach ($feed['configs'] ?? [] as $config) {
                if (($config['enabled'] ?? false) !== true || strtolower($config['address'] ?? '') !== $domain
                    || ($sources[$config['source_id'] ?? '']['enabled'] ?? false) !== true) {
                    continue;
                }
                $found = true;
                $ip = $config['entry_ip'] ?? null;
                $ip = is_string($ip) && App::publicIPv4($ip) ? $ip : null;
                $key = $config['source_id'].':'.$config['id'];
                $values = $sampleTimes = [];
                foreach (self::WORKERS as $worker) {
                    $w = $workers[$worker] ?? [];
                    $sample = $feed['latest'][$key][$worker] ?? [];
                    $ts = (int)($sample['ts'] ?? 0);
                    $valid = ($w['online'] ?? false) === true && abs($now-(int)($w['last_seen'] ?? 0))<=300
                        && $ts <= $now+30 && $ts >= $now-self::NETWORK_VOTE_AGE;
                    $status = match ($valid ? ($sample['status'] ?? '') : '') {
                        'ok'=>'ok', 'weak'=>'weak', 'blocked','down'=>'red', default=>'missing'
                    };
                    $values[] = $status;
                    $sampleTimes[$worker] = $ts;
                    if ($ip !== null && $status !== 'missing') {
                        $votesByIp[$ip][$worker][$host][$status] = max($ts, $votesByIp[$ip][$worker][$host][$status] ?? 0);
                    }
                }
                $rows[] = ['host'=>$host, 'ip'=>$ip, 'values'=>$values, 'sample_times'=>$sampleTimes];
                if ($ip !== null) {
                    $hostsByIp[$ip][$host] = true;
                    $allRed = count(array_keys($values, 'red', true)) === count(self::WORKERS);
                    $outageByIp[$ip][$host] = $allRed && ($outageByIp[$ip][$host] ?? true);
                    if ($allRed) { $outageSampleTimes[] = min($sampleTimes); }
                }
            }
            if (!$found) {
                $rows[] = ['host'=>$host, 'values'=>[]];
            }
        }

        $ip = '';
        $majority = intdiv(count(array_unique($n['hosts'])), 2) + 1;
        $eligible = array_keys(array_filter($hostsByIp, fn($hosts) => count($hosts) >= $majority));
        if (count($eligible) === 1) {
            $ip = $eligible[0];
        }

        $votes = [];
        foreach (self::WORKERS as $worker) {
            $red = $positive = $degraded = $weak = [];
            foreach ($votesByIp[$ip][$worker] ?? [] as $statuses) {
                if (isset($statuses['ok']) || isset($statuses['weak'])) {
                    $positive[] = max($statuses['ok'] ?? 0, $statuses['weak'] ?? 0);
                } elseif (isset($statuses['red'])) {
                    $red[] = $statuses['red'];
                }
                if (!isset($statuses['ok']) && (isset($statuses['red']) || isset($statuses['weak']))) {
                    $degraded[]=max($statuses['red']??0,$statuses['weak']??0);
                }
                if (!isset($statuses['ok']) && isset($statuses['weak'])) { $weak[]=$statuses['weak']; }
            }
            $votes[$worker] = ['state'=>$positive ? 'up' : (count($red)>=$majority ? 'red' : 'missing'),
                'ts'=>$positive ? max($positive) : ($red ? max($red) : 0), 'red_hosts'=>count($red),
                'up_hosts'=>count($positive),'degraded_hosts'=>count($degraded),'degraded_at'=>$degraded?min($degraded):0,
                'weak_hosts'=>count($weak),'weak_at'=>$weak?max($weak):0];
        }
        $primary = array_slice($votes, 0, 3, true);
        $mtn = array_slice($votes, 3, 2, true);
        $primaryRed = count(array_filter($primary, fn($v)=>$v['state']==='red'));
        $primaryUp = count(array_filter($primary, fn($v)=>$v['state']==='up'));
        $mtnUp = count(array_filter($mtn, fn($v)=>$v['state']==='up' && $v['ts']>=$now-180));
        $allUp = count(array_filter($votes, fn($v)=>$v['up_hosts']>=$majority))===count(self::WORKERS);
        $broad=$n['edge'] && $primaryRed>=2
            && count(array_filter($mtn, fn($v)=>$v['degraded_hosts']>=$majority && $v['degraded_at']>=$now-180))===2
            && count(array_filter($mtn, fn($v)=>$v['state']==='red'))>=1;
        $outage = count(array_filter($outageByIp[$ip] ?? []))===count(array_unique($n['hosts']))
            && count($hostsByIp)===1;
        // Keep evidence visible, but require same-IP consensus before changing DNS.
        $type = match (true) {
            $ip==='' || count(array_filter($votes,fn($v)=>$v['state']!=='missing'))===0 => 'missing',
            $outage => 'outage',
            count(array_filter($votes,fn($v)=>$v['state']==='red'))===count(self::WORKERS) => 'outage_suspect',
            $broad => 'degraded',
            $primaryRed===3 && $mtnUp>0 => 'pattern',
            $allUp => 'healthy',
            $primaryRed>=2 && $primaryUp===0 && $mtnUp>0 => 'partial',
            default => 'mixed',
        };
        $outageTs = match ($type) {
            'outage' => min($outageSampleTimes),
            'outage_suspect' => min(array_column($votes,'ts')),
            'degraded' => min(array_column($mtn,'degraded_at')),
            default => null
        };
        return ['signal'=>$type,'rows'=>$rows,'votes'=>$votes,'ip'=>$ip,'at'=>$now,'outage_ts'=>$outageTs];
    }

    public static function countRound(array &$st, array $signal, int $floor): void
    {
        $counters = ($st['evidence_ip'] ?? '') === $signal['ip'] || $signal['ip'] === '' ? ($st['counters'] ?? []) : [];
        $st = array_replace($st, $signal);
        if ($signal['ip'] !== '') { $st['evidence_ip'] = $signal['ip']; }

        foreach (array_slice($signal['votes'], 0, 3, true) as $worker=>$vote) {
            if ($signal['ip']==='' || $vote['state']==='missing') { continue; }
            $previous = $counters[$worker] ?? ['ts'=>0,'count'=>0,'state'=>'missing'];
            $ts = $vote['ts'];
            if ($ts <= $floor || $vote['state']==='up') {
                if ($ts >= $previous['ts']) { $counters[$worker] = ['ts'=>$ts,'count'=>0,'state'=>$vote['state']]; }
                continue;
            }
            if ($ts > $previous['ts'] && ($previous['state']!=='red' || $ts-$previous['ts']>=45)) {
                $count = $ts-$previous['ts']<=self::NETWORK_STREAK_GAP ? $previous['count']+1 : 1;
                $counters[$worker] = ['ts'=>$ts,'count'=>$count,'state'=>'red'];
            }
        }
        $st['counters'] = $counters;
        $counts = [];
        foreach ($signal['votes'] as $worker=>$vote) {
            $counter = $counters[$worker] ?? [];
            if ($vote['state']==='red' && ($counter['ts']??0)>$floor && $counter['ts']<=$vote['ts']
                && $counter['state']==='red') {
                $counts[] = $counter['count'];
            }
        }
        rsort($counts);
        $st['streak'] = $counts[1] ?? 0;
    }

    private static function filterConfirmed(array $st, array $n, int $now): bool
    {
        if (($st['signal']??'')!=='pattern' || ($st['streak']??0)<$n['threshold']) { return false; }
        $primary = array_slice($st['votes'],0,3);
        $fresh = array_filter($primary, fn($v)=>$v['state']==='red' && $v['ts']>=$now-180);
        $mtn = array_filter(array_slice($st['votes'],3,2), fn($v)=>$v['state']==='up' && $v['ts']>=$now-180);
        return count($fresh)>=2 && count($mtn)>0;
    }
}
