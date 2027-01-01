<?php
declare(strict_types=1);

final class IPv4Range
{
    public static function parse(string $input, int $maximum): array
    {
        if (preg_match('~^([0-9.]+)/([0-9]{1,2})$~D', $input, $m)) {
            if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || (int)$m[2] > 32) { throw new InvalidArgumentException('Invalid CIDR.'); }
            $size = 2 ** (32 - (int)$m[2]);
            $start = (int)(floor(ip2long($m[1]) / $size) * $size); $end = $start + $size - 1;
        } elseif (preg_match('/^([0-9.]+)-([0-9.]+)$/D', $input, $m)) {
            foreach ([$m[1], $m[2]] as $ip) { if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { throw new InvalidArgumentException('Invalid IPv4.'); } }
            $start = ip2long($m[1]); $end = ip2long($m[2]);
        } elseif (filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $start = $end = ip2long($input);
        } else { throw new InvalidArgumentException('Use CIDR, START-END or IPv4.'); }
        if ($end < $start || $end - $start + 1 > $maximum || !App::publicIPv4(long2ip($start)) || !App::publicIPv4(long2ip($end))) {
            throw new InvalidArgumentException('Range must be public, ordered and within configured size.');
        }
        return ['start' => $start, 'end' => $end, 'next' => $start, 'label' => long2ip($start) . '-' . long2ip($end)];
    }
}

final class VlessTemplate
{
    public static function source(string $template, string $address, string $tag): string
    {
        $template = trim($template);
        $template = str_replace('vless\\://', 'vless://', $template);
        $template = rtrim($template, '\\');
        if (!preg_match('~^(vless://[^@\s]+@)([^:/?#\s]+)(:\d+)(\?[^#\s]*)(?:#[^\s]*)?$~D', $template, $m)
            || !App::publicIPv4($address) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $tag)) {
            throw new InvalidArgumentException('Invalid private VLESS template or test address.');
        }
        // Only the connection address and display fragment change. Preserve the raw query
        // byte-for-byte: TLS SNI, Host, xHTTP path, ALPN and encryption must not change.
        return $m[1] . $address . $m[3] . $m[4] . '#' . $tag;
    }
}

enum LiveVerdict
{
    case Green;
    case GreenWithDownloadError;
    case Unsuitable;
    case Inconclusive;
}

final class LiveResult
{
    public const PRIMARY = ['mci-thr', 'mkh-thr', 'rightel'];
    public const SOFT = ['mtn-mashhad', 'rightel'];
    public const FLOAT_NETWORKS = ['mtn-mashhad', 'mci-thr', 'mkh-thr', 'mtn-asiatech', 'rightel'];

    public static function covered(array $workers): bool
    {
        return !array_diff(['mtn-mashhad', 'mtn-asiatech'], $workers) && array_intersect(self::PRIMARY, $workers);
    }

    public static function green(array $job, array $active, array $workers, array $checks, int $now, int $timeout): bool
    {
        return self::verdict($job, $active, $workers, $checks, $now, $timeout) === LiveVerdict::Green;
    }

    public static function verdict(array $job, array $active, array $workers, array $checks, int $now, int $timeout): LiveVerdict
    {
        if (!self::validJob($job,$active,$workers,$checks,$now,$timeout)) { return LiveVerdict::Inconclusive; }
        return self::fullVerdict($job,$active,$workers,$checks);
    }

    private static function validJob(array $job,array $active,array $workers,array $checks,int $now,int $timeout,int $minimum=3): bool
    {
        if (($job['status'] ?? '') !== 'done' || (string)($job['id'] ?? '') !== (string)$active['job_id']
            || ($job['workers_done'] ?? 0) < $minimum || ($job['workers_done'] ?? 0) > count($workers) || ($job['workers_total'] ?? 0) !== count($workers)
            || ($job['rounds'] ?? 0) !== 1 || (int)($job['created'] ?? 0) < $active['created_at'] - 30
            || (int)($job['created'] ?? 0) > $now + 30 || $now - $active['created_at'] > $timeout) { return false; }
        $actualWorkers = $job['worker_ids'] ?? []; $expected = $workers;
        if (!is_array($actualWorkers) || array_filter($actualWorkers, fn($id) => !is_string($id))) { return false; }
        sort($actualWorkers); sort($expected);
        if ($actualWorkers !== $expected || !is_array($job['checks'] ?? null)
            || array_diff($checks, $job['checks'])) { return false; }
        $results = $job['results'] ?? [];
        return is_array($results) && count($results) <= $job['workers_done']
            && count(array_filter($results,'is_array'))===count($results);
    }

    private static function matchesResult(array $job,array $active,array $r): bool
    {
        $worker=$r['worker_id']??null;
        return is_string($worker) && is_array($r['checks']??null) && ($r['round']??0)===1
            && ($r['config']['address']??'')===$active['ip'] && ($r['config']['name']??'')===$active['tag']
            && ($r['config']['protocol']??'')==='vless' && (int)($r['config']['port']??0)===(int)$active['port']
            && ($job['claims'][$worker]['status']??'')==='done';
    }

    public static function floatingScan(array $job,array $active,int $now,int $timeout): ?array
    {
        $workers=$active['workers'];
        $requested=$active['checks']??FleetFloatScan::CHECKS;
        if (count($workers)!==count(self::FLOAT_NETWORKS) || array_diff(self::FLOAT_NETWORKS,$workers)
            || !self::validJob($job,$active,$workers,$requested,$now,$timeout,1)) { return null; }
        $states=array_fill_keys(self::FLOAT_NETWORKS,'unknown');
        $monitorNetworks=$states;
        $expected=['connect',...$requested];
        $probes=array_fill_keys($expected,$states);
        $seen=[];
        $metrics=[];
        foreach ($job['results']??[] as $r) {
            $worker=$r['worker_id']??null;
            if (!is_string($worker) || !isset($states[$worker]) || isset($seen[$worker]) || !self::matchesResult($job,$active,$r)) {
                return null;
            }
            $seen[$worker]=true;
            $checks=[];
            foreach ($r['checks'] as $check) {
                if (!is_array($check) || !in_array($check['name']??null,$expected,true)) { continue; }
                $name=$check['name'];
                if (isset($checks[$name])) { return null; }
                $checks[$name]=$check;
            }
            $summary=$r['summary']??null;
            $monitorNetworks[$worker]=self::monitorColor($summary);
            foreach ($expected as $name) {
                $check=$checks[$name]??[];
                $status=self::probeState($name,$check);
                if ($name==='connect' && $status==='red' && (!in_array($summary,['down','blocked'],true)
                    || !in_array($check['status']??null,['down','blocked'],true))) {
                    $status='unknown';
                }
                $probes[$name][$worker]=$status;
                if (in_array($status,['green','yellow'],true)) {
                    $metrics[$worker][$name==='connect'?'latency':$name]=(float)$check['value'];
                }
            }
            $connect=$probes['connect'][$worker];
            $statuses=array_column($probes,$worker);
            $states[$worker]=match(true) {
                $connect==='red'=>'red',
                $connect==='unknown'=>'unknown',
                in_array($summary,['ok','weak'],true) && count(array_keys($statuses,'green',true))===count($expected)
                    && $summary!=='weak'=>'green',
                default=>'yellow',
            };
        }
        $main=array_intersect_key($states,array_flip(self::PRIMARY));
        $red=array_keys($states,'red',true);
        $green=count(array_keys($states,'green',true));
        $answer=match(true) {
            $green===count($workers)=>'green',
            count($red)===count(self::PRIMARY) && !array_diff(self::PRIMARY,$red) && $green===2=>'red',
            in_array('green',$main,true) || in_array('green',array_intersect_key($probes['connect'],array_flip(self::PRIMARY)),true)=>'review',
            default=>'retry',
        };
        return ['answer'=>$answer,'networks'=>$states,'monitorNetworks'=>$monitorNetworks,'metrics'=>$metrics,'probes'=>$probes];
    }

    private static function probeState(string $name,array $check): string
    {
        $status=$check['status']??null;
        $detail=is_string($check['detail']??null)?$check['detail']:'';
        if (preg_match('/rate.limit|quota|worker.offline|limit.exceeded|job.expired/i',$detail)) { return 'unknown'; }
        if (in_array($status,['down','blocked','error','timeout'],true)) { return 'red'; }
        $value=$check['value']??null;
        if (!in_array($status,['ok','weak'],true) || !is_numeric($value) || !is_finite((float)$value)
            || (float)$value<0 || (in_array($name,['upload','download'],true) && (float)$value<=0)) { return 'unknown'; }
        return $status==='weak'?'yellow':'green';
    }

    private static function monitorColor(mixed $summary): string
    {
        return match($summary) {
            'ok'=>'green',
            'weak','mismatch'=>'yellow',
            'down','blocked','error','timeout'=>'red',
            default=>'unknown',
        };
    }

    public static function networkIndicators(array $job,array $active,array $checks,int $now,int $timeout): array
    {
        $workers=$active['workers']??[];
        if (!self::validJob($job,$active,$workers,$checks,$now,$timeout,1)) { return []; }
        $states=[];
        foreach ($job['results']??[] as $row) {
            $worker=$row['worker_id']??null;
            if (!in_array($worker,$workers,true) || isset($states[$worker]) || !self::matchesResult($job,$active,$row)) { return []; }
            $states[$worker]=self::monitorColor($row['summary']??null);
        }
        return $states;
    }

    private static function fullVerdict(array $job,array $active,array $workers,array $checks): LiveVerdict
    {
        $results=$job['results']??[];
        $seen = [];
        $orange = 0;
        foreach (array_diff($workers, array_column($results, 'worker_id')) as $missing) {
            $claim = $job['claims'][$missing] ?? [];
            if (!is_array($claim)) { return LiveVerdict::Inconclusive; }
            if (!in_array($missing, self::PRIMARY, true) || ($claim['count'] ?? 0) !== 0
                || !in_array($claim['status'] ?? 'missing', ['missing', 'offline', 'timeout', 'done', 'skipped'], true)) {
                return LiveVerdict::Inconclusive;
            }
        }
        $unsuitable = false;
        $downloadError = false;
        foreach ($results as $r) {
            $worker = $r['worker_id'] ?? '';
            if (!is_string($worker) || !in_array($worker,$workers,true) || isset($seen[$worker])
                || !self::matchesResult($job,$active,$r)) { return LiveVerdict::Inconclusive; }
            $seen[$worker] = true;
            $byCheck = [];
            $explicitFailure = false;
            foreach ($r['checks'] ?? [] as $c) {
                if (!is_array($c) || !is_string($c['name'] ?? null) || isset($byCheck[$c['name']])) { return LiveVerdict::Inconclusive; }
                $byCheck[$c['name']] = $c;
                $detail = (string)($c['detail'] ?? '');
                // The worker embeds the download service's HTTP error in this check.
                // A quota error from the Live API itself is handled by the request code.
                $limitedDownloadProbe = ($c['name'] ?? '') === 'download' && ($c['status'] ?? '') === 'error'
                    && preg_match('~https://speed\.cloudflare\.com/__down(?=[?\x22\x27\s]|$)~i', $detail);
                if (!$limitedDownloadProbe && preg_match('/\b429\b|rate.limit|quota|worker.offline|limit.exceeded|job.expired/i', $detail)) {
                    return LiveVerdict::Inconclusive;
                }
                if (in_array($c['name'] ?? '', array_merge(['connect'], $checks), true)
                    && in_array($c['status'] ?? '', ['down', 'blocked'], true)) { $explicitFailure = true; }
            }
            $summary = $r['summary'] ?? '';
            if (in_array($summary, ['down', 'blocked'], true)) {
                // A real probe can stop after a failed check. A bare summary is not evidence.
                if (!$explicitFailure || !isset($byCheck['connect'])) { return LiveVerdict::Inconclusive; }
                $unsuitable = true;
                continue;
            }
            if ($explicitFailure || !in_array($summary, ['ok', 'weak'], true)) { return LiveVerdict::Inconclusive; }
            foreach (array_merge(['connect'], $checks) as $name) {
                $c = $byCheck[$name] ?? [];
                // Only a reported download error can qualify for the secondary group.
                // Connection, upload and jitter still require numeric results on every node.
                if ($name === 'download' && ($c['status'] ?? '') === 'error') {
                    $downloadError = true;
                    continue;
                }
                $allowed = $name === 'connect' && $summary !== 'weak' ? ['ok'] : ['ok', 'weak'];
                if (!in_array($c['status'] ?? '', $allowed, true) || !is_numeric($c['value'] ?? null)
                    || !is_finite((float)$c['value']) || (float)$c['value'] < 0
                    || (in_array($name, ['upload', 'download'], true) && (float)$c['value'] <= 0)) { return LiveVerdict::Inconclusive; }
            }
            if ($summary === 'weak' && (!in_array($worker, self::SOFT, true) || ++$orange > 1)) {
                $unsuitable = true;
            }
        }
        if (!self::covered(array_keys($seen))) { return LiveVerdict::Inconclusive; }
        if ($unsuitable) { return LiveVerdict::Unsuitable; }
        return $downloadError ? LiveVerdict::GreenWithDownloadError : LiveVerdict::Green;
    }
}

trait LiveOperations
{
    private function initLive(): void
    {
        $this->state['live'] ??= ['active' => null, 'next_submit_at' => 0, 'blocked_until' => 0,
            'history' => [], 'observed_used' => 0, 'limit' => 60, 'needs_monitor' => false];
        $this->state['live']['backup'] ??= ['history' => [], 'observed_used' => 0, 'limit' => 0];
        $this->state['manual'] ??= ['paused' => true, 'stats' => []];
        $this->state['scan'] ??= ['paused' => true, 'ranges' => [], 'tested' => 0, 'passed' => 0, 'failed' => 0,
            'skipped' => 0, 'last_report' => 0, 'completion_reported' => false];
    }
    private function templateHash(): string
    {
        return hash('sha256', json_encode([$this->config['live_template'] ?? '', $this->config['live_workers'], $this->config['live_checks'], 1], JSON_THROW_ON_ERROR));
    }
    private function readyCount(): int { return count(array_filter($this->state['pool'], fn($p) => $p['status'] === 'available')); }

    private function poolDownloadGroup(array $entry): string
    {
        return $entry['download_group'] ?? (
            ($entry['via'] ?? '') === 'live-four-workers' && !empty($entry['verified_at']) ? 'complete' : 'unknown'
        );
    }

    private function poolCandidate(array $excluded = [], bool $completeOnly = false): ?string
    {
        $selected = null;
        $priority = 3;
        foreach ($this->state['pool'] as $ip => $entry) {
            if ($entry['status'] !== 'available' || in_array($ip, $excluded, true) || $this->poolIPProtected($ip)) { continue; }
            $rank = match ($this->poolDownloadGroup($entry)) {
                'complete' => 0,
                'fallback' => 2,
                default => 1,
            };
            if ($rank === 0) { return $ip; }
            if (!$completeOnly && $rank < $priority) {
                $selected = $ip;
                $priority = $rank;
            }
        }
        return $selected;
    }
    private function proofFresh(string $domain, int $now): bool
    {
        $pending = $this->state['targets'][$domain]['pending'] ?? [];
        $p = $pending['proof'] ?? [];
        return ($p['ip'] ?? '') === ($pending['new'] ?? '') && !empty($p['passed_at'])
            && $now >= $p['passed_at'] && $now - $p['passed_at'] <= $this->config['live_proof_max_age']
            && ($p['template_hash'] ?? '') === $this->templateHash();
    }
    private function cancelUnsent(string $domain): void
    {
        $p = $this->state['targets'][$domain]['pending'] ?? null;
        if (!$p || $p['attempts'] > 0) { return; } // Preserve ambiguity once a DNS write was sent.
        $active =& $this->state['live']['active'];
        if ($active && ($active['domain'] ?? '') === $domain && $active['ip'] === $p['new']) {
            $active['purpose'] = 'pool'; $active['domain'] = null;
            $this->state['pool'][$p['new']]['status'] = 'testing';
        } else { $this->state['pool'][$p['new']]['status'] = 'available'; }
        $this->state['targets'][$domain]['pending'] = null;
        $this->queue("ℹ️ خرابی {$domain} دیگر تأیید نیست؛ تعویض ارسال‌نشده لغو شد.");
    }
    private function scanRemaining(): int
    {
        return (int)array_sum(array_map(fn($r) => max(0, $r['end'] - $r['next'] + 1), $this->state['scan']['ranges']));
    }

    private function scanRangeId(array $range): string
    {
        return $range['id'] ?? substr(hash('sha256', $range['start'] . ':' . $range['end']), 0, 16);
    }

    private function scanRangeRunning(array $range): bool
    {
        $active = $this->state['live']['active'] ?? [];
        if (($active['purpose'] ?? '') !== 'scan') { return false; }
        $address = ip2long($active['ip']);
        return $address >= $range['start'] && $address <= $range['end'];
    }
    private function scanStatus(): string
    {
        $s = $this->state['scan']; $l = $this->state['live'];
        $current = $l['active'];
        $text = $this->scanRemaining() ? ($s['paused'] ? '⏸ توقف رنج‌ها' : '▶️ رنج‌ها فعال') : '🏁 صف رنج خالی است';
        $text .= "\n" . $this->rangeProgress($s['ranges']);
        if ($current) {
            $kind = match ($current['purpose']) { 'preflight' => 'پیش از تعویض', 'manual' => 'دستی', 'scan' => 'رنج', default => 'مخزن' };
            $text .= "\n\n🔬 تست جاری • {$kind} • {$current['ip']}";
        }
        $text .= "\n\n📦 آماده {$this->readyCount()}   ·   صف دستی " . count($this->manualIPs())
            . "\nسهمیهٔ مصرفی در آخرین گزارش  {$l['observed_used']} / {$l['limit']}";
        if ($l['blocked_until'] > time()) { $text .= "\n⏳ انتظار برای سهمیه یا پاسخ API"; }
        elseif (!$this->state['manual']['paused']) { $text .= "\n⏳ فهرست دستی قبل از رنج اجرا می‌شود."; }
        elseif ($this->scanRemaining() && !$s['paused']) {
            $wait = max(0, $l['next_submit_at'] - time());
            $text .= $wait ? "\n⏱ حداقل {$wait} ثانیه تا نوبت بعد" : "\n⏱ آمادهٔ نوبت بعدی";
        }
        return $text;
    }
    private function scanCommand(string $cmd, array $parts): string
    {
        if ($cmd === '/scanstatus') { return $this->scanStatus(); }
        if ($cmd === '/scanstop') { $this->state['scan']['paused'] = true; return '⏸ شروع IP جدید متوقف شد؛ نتیجه تست جاری دریافت می‌شود. تعویض DNS تنظیم مستقل دارد.'; }
        if ($cmd === '/scanresume') { $this->state['scan']['paused'] = false; return '▶️ اسکن رنج‌های باقی‌مانده ادامه می‌یابد.'; }
        if (!$parts || count($parts) > $this->config['scan_max_ranges']) { return 'یک رنج مثل 104.16.0.0/24 یا 104.16.0.1-104.16.0.20 وارد کنید.'; }
        try { $ranges = array_map(fn($p) => IPv4Range::parse($p, $this->config['scan_max_addresses']), $parts); }
        catch (InvalidArgumentException $e) { return 'رنج نامعتبر است؛ IPv4 عمومی، ترتیب صحیح و حداکثر ' . $this->config['scan_max_addresses'] . ' آدرس در هر رنج لازم است.'; }
        $existing = $this->state['scan']['ranges'];
        foreach ($ranges as $r) {
            foreach ($existing as $old) {
                if (max($r['start'], $old['start']) <= min($r['end'], $old['end'])) {
                    return 'این رنج با یکی از رنج‌های ثبت‌شده هم‌پوشانی دارد. برای اجرای دوباره یا حذف، «مدیریت رنج‌ها» را باز کنید.';
                }
            }
            $r['id'] = bin2hex(random_bytes(8));
            $existing[] = $r;
        }
        if (count($existing) > $this->config['scan_max_ranges']) { return 'تعداد رنج‌ها به سقف رسیده است. از «مدیریت رنج‌ها» موارد قدیمی را حذف کنید.'; }
        $this->state['scan']['ranges'] = $existing;
        $this->state['scan']['paused'] = false; $this->state['scan']['completion_reported'] = false;
        return '✅ رنج به صف اسکن اضافه شد.';
    }
    private function scanIP(): ?string
    {
        // Bounded per invocation even when a large segment is already in the pool.
        $skips = 0;
        foreach ($this->state['scan']['ranges'] as &$range) {
            if (!empty($range['paused'])) { continue; }
            while ($range['next'] <= $range['end']) {
                $ip = long2ip($range['next']);
                $inUse = in_array($ip, array_column($this->state['targets'], 'current_ip'), true);
                if (!App::publicIPv4($ip) || isset($this->state['pool'][$ip]) || $inUse) {
                    $range['stats']['skipped'] = ($range['stats']['skipped'] ?? 0) + 1;
                    $range['next']++; $this->state['scan']['skipped']++;
                    if (++$skips >= 512) { unset($range); return null; }
                    continue;
                }
                unset($range); return $ip;
            }
        }
        unset($range); return null;
    }
    private function advanceScan(string $ip, string $outcome): void
    {
        $n = ip2long($ip);
        foreach ($this->state['scan']['ranges'] as &$range) {
            if ($range['next'] === $n && $n <= $range['end']) {
                $range['stats'][$outcome] = ($range['stats'][$outcome] ?? 0) + 1;
                $range['next']++;
                break;
            }
        }
        unset($range);
    }
    private function deferPreflight(array $intent, int $now, int $delay): void
    {
        $live = &$this->state['live'];
        $live['blocked_until'] = max($live['blocked_until'], $now + $delay);
        $live['scan_quota_wait'] = false;
        if ($intent['purpose'] !== 'preflight') { return; }
        $target = &$this->state['targets'][$intent['domain']];
        if (($target['pending']['new'] ?? null) !== $intent['ip']) { return; }
        if ($target['pending']['attempts'] === 0) {
            $this->state['pool'][$intent['ip']]['status'] = 'available';
            $target['pending'] = null;
        } else {
            // Keep the reservation while a previous DNS mutation may still be in flight.
            $target['pending']['proof'] = null;
            $target['pending']['live_retry_after'] = $now + $delay;
        }
    }

    private function liveFinished(LiveVerdict $verdict, int $now, string $reason, array $job=[], string $slot='active',?array $scan=null): void
    {
        $active = $this->state['live'][$slot]; if (!$active) { return; }
        $ip = $active['ip']; $purpose = $active['purpose']; $domain = $active['domain'] ?? null;
        if (($active['template_hash'] ?? '') !== $this->templateHash()) {
            $verdict = LiveVerdict::Inconclusive;
            $reason = 'قالب کانفیگ هنگام تست تغییر کرد';
            $scan=null;
            $job=[];
        }
        if ($purpose==='floating') {
            if (isset($this->config['fleet_key'])) {
                $answer=$scan['answer']??FleetReview::verdict($verdict,$job);
                $detail=match($answer) {
                    'review'=>'اتصال روی شبکهٔ اصلی برقرار است و نتیجهٔ تست‌ها ترکیبی است.',
                    'retry'=>$scan?'شبکه‌های اصلی نتیجهٔ سبز تأییدشده ندارند.':($verdict===LiveVerdict::Inconclusive?$reason:
                        'نتیجهٔ پنج شبکه با معیار تأیید سلامت یا فیلتری منطبق نبود.'),
                    default=>null,
                };
                $route=empty($active['backup'])?'primary':'backup';
                $db=new FleetStore($this->config);
                $networks=$scan['networks']??null;
                $db->set('result:'.$active['fid'],['ticket'=>$active['ticket'],'answer'=>$answer,'at'=>$now,
                    'detail'=>$detail,'route'=>$route,'networks'=>$networks,'monitorNetworks'=>$scan['monitorNetworks']??null,
                    'metrics'=>$scan['metrics']??null,'probes'=>$scan['probes']??null]);
                Diagnostics::write($this->config,'fleet.live_result',['ip'=>$ip,'answer'=>$answer,'tag'=>$active['tag'],
                    'route'=>$route,'detail'=>$detail,'networks'=>$networks,'monitorNetworks'=>$scan['monitorNetworks']??null,
                    'metrics'=>$scan['metrics']??null,'probes'=>$scan['probes']??null]);
            }
            $this->state['live'][$slot]=null;
            $this->save();
            return;
        }
        $passed = in_array($verdict, [LiveVerdict::Green, LiveVerdict::GreenWithDownloadError], true);
        Diagnostics::write($this->config,'cdn.live_verdict',[
            'ip'=>$ip,'purpose'=>$purpose,'domain'=>$domain,'route'=>empty($active['backup'])?'primary':'backup',
            'tag'=>$active['tag']??null,'verdict'=>$verdict->name,'reason'=>$passed?null:$reason
        ]);
        $group = $verdict === LiveVerdict::GreenWithDownloadError ? 'fallback' : 'complete';
        $downloadLabel = $group === 'fallback' ? 'گروه ذخیره · خطای تست دانلود' : 'دانلود تأییدشده';
        $pending = $domain ? ($this->state['targets'][$domain]['pending'] ?? null) : null;
        if ($purpose === 'preflight' && $pending && empty($pending['manual_override']) && $pending['new'] === $ip) {
            if ($passed) {
                $this->state['pool'][$ip]['download_group'] = $group;
                $this->state['pool'][$ip]['verified_at'] = $now;
                if ($group === 'fallback' && $pending['attempts'] === 0 && $this->poolCandidate(completeOnly: true) !== null) {
                    $this->state['pool'][$ip]['status'] = 'available';
                    $this->state['targets'][$domain]['pending'] = null;
                    $this->queue("↪️ {$ip} در گروه ذخیره ماند. برای {$domain} ابتدا IP دارای دانلود تأییدشده بررسی می‌شود.");
                } else {
                    $this->state['targets'][$domain]['pending']['proof'] = ['ip' => $ip, 'passed_at' => $now,
                        'job_id' => $active['job_id'], 'template_hash' => $this->templateHash(), 'download_group' => $group];
                    $this->queue("✅ تست نهایی {$ip} برای {$domain}: تأیید شبکه‌ها · {$downloadLabel}. در انتظار تأیید تازهٔ خرابی.");
                }
            } elseif ($verdict === LiveVerdict::Inconclusive) {
                $this->deferPreflight($active, $now, 60);
                $this->alert('live-final-inconclusive', "⏳ تست نهایی {$ip} نتیجهٔ قطعی نداشت. {$reason}\nIP در مخزن حفظ شد و ربات بعداً دوباره تلاش می‌کند.");
            } elseif ($pending['attempts'] === 0) {
                $this->state['pool'][$ip]['status'] = 'rejected';
                $this->state['targets'][$domain]['pending'] = null;
                $this->queue("❌ IP {$ip} در تست نهایی شبکه‌ها تأیید نشد؛ DNS تغییر نکرد. {$reason}\nمخزن آماده: " . $this->readyCount());
            } else {
                // A previous PATCH may have succeeded: never release its reservation.
                $this->state['targets'][$domain]['pending']['proof'] = null;
                $this->state['targets'][$domain]['pending']['live_retry_after'] = $now + 300;
                $this->queue("⚠️ تست مجدد IP رزروشده {$ip} تأیید نشد. عملیات DNS قبلی نیاز به تطبیق دارد؛ IP رزرو باقی ماند.");
            }
            $this->state['live']['needs_monitor'] = true;
        } else {
            $networks=LiveResult::networkIndicators($job,$active,$this->config['live_checks'],$now,$this->config['live_job_timeout']);
            if ($passed) {
                // Do not overwrite a reservation or a domain assigned externally during a job.
                $status = $this->state['pool'][$ip]['status'] ?? '';
                if (in_array($status, ['', 'testing'], true) && !in_array($ip, array_column($this->state['targets'], 'current_ip'), true)) {
                    $this->state['pool'][$ip] = ['status' => 'available', 'added_at' => $now, 'verified_at' => $now,
                        'via' => 'live-network-policy', 'download_group' => $group];
                    if ($networks) { $this->state['pool'][$ip]['monitorNetworks']=$networks; }
                    if (array_filter(array_column($this->state['targets'],'emergency_active'))) {
                        $this->state['live']['needs_monitor']=true;
                    }
                    $this->queue("💎 IP به مخزن اضافه شد: {$ip}\nتأیید شبکه‌ها · {$downloadLabel}\nموجودی آمادهٔ مخزن: " . $this->readyCount());
                } elseif ($status === 'testing' && in_array($ip, array_column($this->state['targets'], 'current_ip'), true)) {
                    $this->state['pool'][$ip]['status'] = 'used';
                }
            } elseif (($this->state['pool'][$ip]['status'] ?? '') === 'testing') {
                $previous=$this->state['pool'][$ip]['previous']??null;
                if ($purpose==='manual' && $verdict===LiveVerdict::Inconclusive && $previous
                    && !in_array($ip,array_column($this->state['targets'],'current_ip'),true)) {
                    $this->state['pool'][$ip]=$previous;
                } else {
                    unset($this->state['pool'][$ip]);
                }
            }
            $outcome = match ($verdict) {
                LiveVerdict::Green => 'green',
                LiveVerdict::GreenWithDownloadError => 'fallback',
                LiveVerdict::Unsuitable => 'failed',
                LiveVerdict::Inconclusive => 'unknown',
            };
            if ($passed && ($this->state['pool'][$ip]['status'] ?? '') !== 'available') { $outcome = 'skipped'; }
            if ($purpose === 'manual') {
                $manual = &$this->state['manual'];
                $label = match ($outcome) {
                    'green' => '🟢 تأیید', 'fallback' => '🟡 ذخیره', 'failed' => '🔴 رد', 'unknown' => '⚪ نامشخص', 'skipped' => '⏭ در حال استفاده',
                };
                $manual['last'] = "{$label} · {$ip}";
                $manual['stats'][$outcome] = ($manual['stats'][$outcome] ?? 0) + 1;
                $manual['results'][$ip] = $outcome;
                $manual['results'] = array_slice($manual['results'], -1000, null, true);
                unset($manual['proofs'][$ip]);
                if ($networks) { $manual['proofs'][$ip]=['at'=>$now,'monitorNetworks'=>$networks]; }
                $manual['proofs']=array_intersect_key($manual['proofs']??[],$manual['results']);
                if (!$this->manualIPs()) {
                    $manual['paused'] = true;
                    $this->queue("🏁 فهرست دستی تمام شد.\n" . $this->progress($manual['stats'], 0));
                }
            }
            if ($purpose === 'scan') {
                $this->state['scan']['tested']++;
                $this->state['scan'][$passed ? 'passed' : 'failed']++;
                $this->advanceScan($ip, $outcome);
            }
        }
        $this->state['live']['active'] = null;
        $this->scanReport($now); $this->poolWarning(); $this->save();
    }
    private function scanReport(int $now): void
    {
        if (!$this->scanRemaining() && !$this->state['scan']['completion_reported'] && $this->state['scan']['ranges']) {
            $this->state['scan']['completion_reported'] = true;
            $this->state['scan']['paused'] = true;
            $this->queue("🏁 رنج‌های صف تمام شدند.\n" . $this->scanStatus());
        } elseif (!$this->state['scan']['paused'] && $now - $this->state['scan']['last_report'] >= $this->config['scan_report_seconds']) {
            $this->state['scan']['last_report'] = $now;
            $this->queue("📊 گزارش پیشرفت\n" . $this->scanStatus());
        }
    }
    private function observeMeta(array $meta, int $now, bool $backup = false): void
    {
        if (!isset($meta['limits']['per_hour'], $meta['limits']['cooldown_s'], $meta['used_last_hour'], $meta['workers'])
            || !is_numeric($meta['used_last_hour']) || (int)$meta['limits']['per_hour'] < 1) { throw new RuntimeException('Invalid live limits.'); }
        $route = &$this->state['live'];
        if ($backup) { $route = &$route['backup']; }
        $route['capacity'] = (int)$meta['limits']['per_hour'];
        $route['limit'] = min($route['capacity'], $this->config['live_hourly_limit']);
        $observed = (int)$meta['used_last_hour'];
        $route['observed_used'] = $observed;
        $route['observed_at'] = $now;
        $route['history'] = array_values(array_filter($route['history'], fn($ts) => $ts > $now - 3600));
    }
    private function liveRoute(array $intent, int $now, array $excluded=[], bool $quiet=false): ?array
    {
        $live = &$this->state['live'];
        $preflight = $intent['purpose'] === 'preflight';
        $requireFive=$intent['purpose']==='floating';
        $hasBackup = !empty($this->config['backup_monitor_url']);
        $primaryFull = false;
        $primaryReserved = false;
        $reason = 'سهمیهٔ تست پر است.';
        $retry = 30;
        $cooling=false;
        foreach ($hasBackup ? [false, true] : [false] as $backup) {
            if (in_array($backup,$excluded,true)) { continue; }
            $route = &$live;
            if ($backup) { $route = &$live['backup']; }
            if (($route['submit_at']??0)>$now) { $cooling=true; continue; }
            if ($requireFive && ($route['floating_wait_until']??0)>$now) { continue; }
            $blocked = ($route['blocked_until'] ?? 0) > $now;
            if ($blocked && (!$preflight || empty($route['scan_quota_wait']) || ($backup && !$primaryFull))) {
                if (!$backup) { $primaryFull = !empty($route['full']) && ($route['observed_at'] ?? 0) + 60 >= $now; }
                continue;
            }
            try {
                $meta = $this->api->liveMeta($backup);
                $issue = $this->liveIssue($meta,$intent['checks']??null);
                if ($issue !== null) { throw new RuntimeException($issue); }
                $this->observeMeta($meta, $now, $backup);
                $offline = $this->offlineWorkers($meta);
                $online = array_values(array_diff($this->config['live_workers'], $offline));
                if (!LiveResult::covered($online)) {
                    $reason = 'نودهای آماده‌نبوده: ' . implode(', ', $offline);
                    $route['blocked_until'] = $now + 30;
                    $route['full'] = false;
                    $route['scan_quota_wait'] = false;
                    continue;
                }
                if ($requireFive && count($online)!==5) {
                    $reason='برای تست شناور هر پنج نود باید آماده باشند.';
                    $route['floating_wait_until']=$now+30;
                    continue;
                }
            } catch (Throwable $e) {
                $limited = $e instanceof HttpFailure && $e->status === 429;
                $retry = $limited ? max(60, $e->retryAfter) : 30;
                $route['blocked_until'] = $now + $retry;
                $route['full'] = $limited && $route['observed_used'] >= ($route['capacity'] ?? $route['limit']);
                $route['scan_quota_wait'] = false;
                if (!$backup) { $primaryFull = $route['full']; }
                $reason = $this->safeFailure($e);
                continue;
            }
            $used = max($route['observed_used'], count($route['history']));
            $full = $used >= $route['limit'];
            if (!$backup) { $primaryFull = $route['observed_used'] >= ($route['capacity'] ?? $route['limit']); }
            $ceiling = $backup
                ? intdiv($route['limit'] * ($preflight && $primaryFull ? 60 : 50), 100)
                : $route['limit'] - ($preflight ? 0 : $this->config['live_scan_reserve']);
            if ($requireFive) {
                $ceiling=min($ceiling,max(0,$route['limit']-max(1,$this->config['live_scan_reserve'])));
                $route['scan_ceiling']=$ceiling;
            }
            if ($used < $ceiling) {
                $route['blocked_until'] = 0;
                $route['full'] = false;
                $route['scan_quota_wait'] = false;
                if (!$quiet) { $this->recordConnection('live', 'نودهای آماده روی API ' . ($backup ? 'پشتیبان' : 'اصلی') . ': ' . count($online), true); }
                return [$backup, $meta, $online];
            }
            $reason = 'سهمیهٔ مجاز تست پر است.';
            $retry = 60;
            $route['full'] = $route['observed_used'] >= ($route['capacity'] ?? $route['limit']);
            // Emergency preflights may use the primary reserve or the backup emergency allowance.
            $reserved = !$preflight && !$full;
            if (!$backup) { $primaryReserved = $reserved; }
            $route['scan_quota_wait'] = $reserved;
            $route['blocked_until'] = $now + $retry;
        }
        if ($quiet || ($preflight && $cooling)) { $this->save(); return null; }
        $live['waiting'] = $reason;
        Diagnostics::write($this->config,'cdn.live_wait',$intent+['reason'=>$reason,'retry_after'=>$retry]);
        $this->recordConnection('live', $reason, false);
        $this->alert(($retry === 60 ? 'live-quota-' : 'live-wait-') . $intent['purpose'], "⏳ تست در صف است. {$reason}");
        if (!$hasBackup) {
            $this->deferPreflight($intent, $now, $retry);
            $live['scan_quota_wait'] = $primaryReserved;
        }
        $this->save();
        return null;
    }

    private function recoverSubmission(array $meta, int $now, string $slot): void
    {
        $a =& $this->state['live'][$slot];
        foreach ($meta['recent'] ?? [] as $recent) {
            if (!empty($recent['id']) && ($recent['source_kind'] ?? '') === 'link'
                && str_ends_with((string)($recent['source_label'] ?? ''), '#' . $a['tag'])) {
                $a['job_id'] = (string)$recent['id']; $a['phase'] = 'running'; $this->save(); return;
            }
        }
        if ($now - $a['created_at'] > $this->config['live_job_timeout']) {
            $this->liveFinished(LiveVerdict::Inconclusive, $now, 'نتیجهٔ ارسال درخواست نامشخص ماند.',[],$slot);
        }
    }
    public function liveStep(?int $clock = null,bool $manualOnly=false): void
    {
        $now = $clock ?? time();
        if ($manualOnly) {
            if (!isset($this->config['fleet_key'])) { return; }
            $db=new FleetStore($this->config);
            if (!FleetFloatScan::pausedBatch($db)) { return; }
            foreach (FleetFloatScan::LIVE_SLOTS as $slot) {
                if (!empty($this->state['live'][$slot])) { $this->pollLive($now,$slot); }
            }
            $this->scheduleFloating($now,$db,true);
            return;
        }
        if ($now - ($this->state['live']['last_step'] ?? 0) >= 30) {
            $this->state['live']['last_step'] = $now;
            $this->save();
        }
        if (($this->config['live_template'] ?? '') === '' || str_contains($this->config['live_template'], 'CHANGE_ME')) {
            if (!empty($this->state['live']['active']) || !$this->state['scan']['paused'] || !$this->state['manual']['paused']) { $this->alert('live-template', '⛔ قالب خصوصی VLESS تنظیم نشده؛ اسکن و تست نهایی متوقف است.'); }
            $this->save(); return;
        }
        // Existing panel additions were implicitly paused. Recover that queue during an active fallback.
        if ($this->state['manual']['paused'] && !isset($this->state['manual']['pause_reason']) && $this->manualIPs()
            && array_filter(array_column($this->state['targets'],'emergency_active'))) {
            $this->setManualQueueRunning(true);
            $this->save();
        }
        $regularBusy=!empty($this->state['live']['active']);
        if ($regularBusy) { $this->pollLive($now,'active'); }
        if (isset($this->config['fleet_key'])) {
            foreach (FleetFloatScan::LIVE_SLOTS as $slot) {
                if (!empty($this->state['live'][$slot])) { $this->pollLive($now,$slot); }
            }
        }
        if (!$regularBusy) { $this->scheduleRegular($now); }
        if (isset($this->config['fleet_key'])) { $this->scheduleFloating($now,new FleetStore($this->config)); }
    }

    private function pollLive(int $now,string $slot): void
    {
        $a = $this->state['live'][$slot];
        if ($a) {
            $routeUrl=$this->config[!empty($a['backup'])?'backup_monitor_url':'monitor_url']??'';
            if (($slot!=='active' || !empty($a['backup'])) && ($a['route_id']??'')!==hash('sha256',$routeUrl)) {
                $this->liveFinished(LiveVerdict::Inconclusive, $now, 'نشانی API تست تغییر کرده است.',[],$slot);
                return;
            }
            if ($now - $a['created_at'] > $this->config['live_job_timeout']) {
                $this->liveFinished(LiveVerdict::Inconclusive, $now, 'مهلت تست لایو تمام شد.',[],$slot);
                return;
            }
            if ($now < ($a['poll_at'] ?? 0)) { return; }
            $this->state['live'][$slot]['poll_at'] = $now + 10;
            try {
                if (empty($a['job_id'])) {
                    $backup = $a['backup'] ?? false;
                    $meta = $this->api->liveMeta($backup); $this->observeMeta($meta, $now, $backup); $this->recoverSubmission($meta, $now, $slot);
                } else {
                    $job = $this->api->liveJob($a['job_id'], $a['backup'] ?? false);
                    if (($job['status'] ?? '') === 'done') {
                        if (isset($this->config['fleet_key'])) { $this->logLiveChecks($job,$a); }
                        if (($a['purpose']??null)==='floating' && isset($a['checks'])) {
                            $scan=LiveResult::floatingScan($job,$a,$now,$this->config['live_job_timeout']);
                            $this->liveFinished(LiveVerdict::Inconclusive,$now,'هویت یا دادهٔ تست Live قابل تأیید نبود.',$job,$slot,$scan);
                            return;
                        }
                        $verdict = LiveResult::verdict($job, $a, $a['workers'] ?? $this->config['live_workers'], $this->config['live_checks'], $now, $this->config['live_job_timeout']);
                        $reason = $verdict === LiveVerdict::Unsuitable ? 'تست شبکه‌ها با معیارهای پذیرش سازگار نبود.' : 'نتیجهٔ معتبر و کامل دریافت نشد.';
                        $this->liveFinished($verdict, $now, $reason,$job,$slot);
                        return;
                    }
                }
            } catch (Throwable $e) {
                Diagnostics::write($this->config,'cdn.live_poll_error',['ip'=>$a['ip'],'tag'=>$a['tag']??null]+Diagnostics::error($e));
                if ($e instanceof HttpFailure && $e->status === 429) {
                    $delay = max(60, $e->retryAfter);
                    $this->state['live'][$slot]['poll_at'] = $now + $delay;
                    // Polling stays pinned to the original API and respects its Retry-After.
                }
                $this->alert('live-poll', '⚠️ دریافت نتیجه تست لایو با خطا مواجه شد؛ IP تأیید نشده و DNS از روی این تست تغییر نمی‌کند.');
            }
            $this->save(); return;
        }
    }

    private function logLiveChecks(array $job,array $active): void
    {
        $workers=$active['workers']??$this->config['live_workers'];
        $checks=[];
        foreach (array_slice(is_array($job['results']??null)?$job['results']:[],0,10) as $result) {
            if (!is_array($result) || !in_array($result['worker_id']??null,$workers,true)) { continue; }
            foreach (array_slice(is_array($result['checks']??null)?$result['checks']:[],0,12) as $check) {
                if (!is_array($check) || !in_array($check['name']??null,['connect','upload','download','jitter'],true)) { continue; }
                $checks[]=['worker'=>$result['worker_id'],'name'=>$check['name'],
                    'status'=>in_array($check['status']??null,['ok','weak','down','blocked','error','timeout'],true)?$check['status']:'other',
                    'value'=>is_numeric($check['value']??null)?(float)$check['value']:null];
            }
        }
        $event=$active['purpose']==='floating'?'fleet.live_checks':'cdn.live_checks';
        Diagnostics::write($this->config,$event,['ip'=>$active['ip'],'tag'=>$active['tag']??null,'purpose'=>$active['purpose'],
            'route'=>empty($active['backup'])?'primary':'backup','workers'=>$workers,
            'done'=>(int)($job['workers_done']??0),'checks'=>$checks]);
    }

    private function scheduleRegular(int $now): void
    {
        if ($now < $this->state['live']['next_submit_at']) { return; }
        $intent = null;
        if (!$this->state['paused'] && !$this->state['dry_run']) {
            foreach ($this->config['domains'] as $domain) {
                $p = $this->state['targets'][$domain]['pending'] ?? null;
                if ($p && empty($p['manual_override']) && $p['attempts'] < 3 && ($p['eligible_until'] ?? 0) >= $now && ($p['live_retry_after'] ?? 0) <= $now
                    && !$this->proofFresh($domain, $now)) {
                    $intent = ['purpose' => 'preflight', 'domain' => $domain, 'ip' => $p['new']]; break;
                }
            }
        }
        if (!$intent && !$this->state['manual']['paused']) {
            foreach ($this->manualIPs() as $ip) {
                if ($this->poolIPProtected($ip)) {
                    unset($this->state['pool'][$ip]);
                    $this->state['manual']['stats']['skipped'] = ($this->state['manual']['stats']['skipped'] ?? 0) + 1;
                    $this->state['manual']['results'][$ip]='skipped';
                    $this->state['manual']['results']=array_slice($this->state['manual']['results'],-1000,null,true);
                    continue;
                }
                $intent = ['purpose' => 'manual', 'domain' => null, 'ip' => $ip];
                break;
            }
            if (!$intent) { $this->state['manual']['paused'] = true; $this->save(); }
        }
        if (!$intent && empty($this->config['backup_monitor_url']) && isset($this->config['fleet_key'])
            && FleetFloatScan::intent(new FleetStore($this->config),$now)) { return; }
        if (!$intent && isset($this->config['fleet_key']) && ($this->state['live']['review_after']??0)<=$now) {
            $fleetStore=new FleetStore($this->config);
            $review=FleetReview::intent($fleetStore,$now);
            if ($review) { [$intent,$privateTemplate]=$review; }
        }
        if (!$intent && !$this->state['scan']['paused']) {
            $ip = $this->scanIP();
            if ($ip !== null) { $intent = ['purpose' => 'scan', 'domain' => null, 'ip' => $ip]; }
            else { $this->scanReport($now); $this->save(); return; }
        }
        if (!$intent) { return; }
        $hasBackup = !empty($this->config['backup_monitor_url']);
        if (!$hasBackup && $now < $this->state['live']['blocked_until']
            && !(($this->state['live']['scan_quota_wait'] ?? false) && $intent['purpose'] === 'preflight')) { return; }
        $excluded=[];
        if (isset($this->config['fleet_key'])) {
            foreach (FleetFloatScan::LIVE_SLOTS as $slot) {
                $float=$this->state['live'][$slot]??null;
                if ($float) { $excluded[]=(bool)$float['backup']; }
            }
        }
        $selection=$this->liveRoute($intent,$now,$excluded,(bool)$excluded);
        if (!$selection && $excluded && $intent['purpose']==='preflight') {
            $selection=$this->liveRoute($intent,$now);
        }
        if ($selection) { $this->submitLive($intent,$selection,$privateTemplate??null,$now,'active'); }
    }

    private function scheduleFloating(int $now,FleetStore $db,bool $manualOnly=false): void
    {
        $run=$manualOnly?FleetFloatScan::pausedBatch($db):$db->get('float-scan');
        $stage=$run['stage']??'';
        $verificationLive=$manualOnly?[]:array_filter(FleetFloatScan::activeVerifications($db),static fn($run)=>$run['stage']==='live');
        $scanLive=in_array($stage,['live','scanning'],true)
            || (in_array($stage,['batch-publish','batch-publishing'],true) && in_array('live',array_column($run['lanes']??[],'stage'),true));
        if (!$verificationLive && !$scanLive && $stage!=='ready') { return; }
        $slots=FleetFloatScan::LIVE_SLOTS;
        $excluded=[];
        $tickets=[];
        foreach (['active',...$slots] as $slot) {
            $job=$this->state['live'][$slot]??null;
            if (!$job) { continue; }
            if ($manualOnly && $slot==='active' && $now-($job['created_at']??0)>$this->config['live_job_timeout']) { continue; }
            $excluded[]=(bool)$job['backup'];
            if (($job['purpose']??null)==='floating') { $tickets[]=$job['ticket']; }
        }
        if ($verificationLive || $scanLive) {
            foreach ($slots as $slot) {
                if (!empty($this->state['live'][$slot])) { continue; }
                $review=FleetFloatScan::intent($db,$now,$tickets,$manualOnly);
                if (!$review) { break; }
                [$intent,$source]=$review;
                $selection=$this->liveRoute($intent,$now,$excluded,true);
                if (!$selection) { break; }
                $this->submitLive($intent,$selection,$source,$now,$slot);
                $excluded[]=$selection[0];
                $tickets[]=$intent['ticket'];
            }
        }
        $room=$stage==='ready' && isset($run['batch'])?1:FleetFloatScan::provisionRoom($run,$now);
        if ($room===0) { return; }
        $capacity=$db->get('float-scan-capacity');
        if (($capacity['batch']??null)===$run['batch'] && ($capacity['busy']??null)===$excluded
            && $now-($capacity['at']??0)<15) { return; }
        $busy=$excluded;
        $awaiting=0;
        foreach ($verificationLive as $verification) {
            if (!in_array($verification['ticket'],$tickets,true)
                && ($db->get('result:'.$verification['fid'])['ticket']??null)!==$verification['ticket']) { $awaiting++; }
        }
        foreach ($run['lanes']??[] as $lane) {
            if ($lane['stage']==='detaching') { continue; }
            if ($lane['stage']==='live' && (in_array($lane['ticket'],$tickets,true)
                || ($db->get('result:'.$lane['fid'])['ticket']??null)===$lane['ticket'])) { continue; }
            $awaiting++;
        }
        $proven=0;
        $intent=['purpose'=>'floating','ip'=>null,'checks'=>$run['checks']??FleetFloatScan::CHECKS];
        while ($proven<$room+$awaiting && ($selection=$this->liveRoute($intent,$now,$excluded,true))) {
            $excluded[]=$selection[0];
            $proven++;
        }
        $available=max(0,$proven-$awaiting);
        $db->set('float-scan-capacity',['at'=>$now,'batch'=>$run['batch'],'allowed'=>$available>0,'slots'=>$available,
            'width'=>empty($this->config['backup_monitor_url'])?1:count($slots),'busy'=>$busy]);
        $this->save();
    }

    private function submitLive(array $intent,array $selection,?string $privateTemplate,int $now,string $slot): void
    {
        [$backup, $meta, $online] = $selection;
        $hasBackup=!empty($this->config['backup_monitor_url']);
        if ($intent['purpose']==='floating' && $slot==='active') {
            $this->state['live']['review_after']=$now+60;
            if (count($online)!==5) { $this->save(); return; }
        }
        $route = &$this->state['live'];
        if ($backup) { $route = &$route['backup']; }
        if ($slot==='active') { unset($this->state['live']['waiting']); }
        $tag = 'mb-' . bin2hex(random_bytes(10));
        try { $source = VlessTemplate::source($privateTemplate??$this->config['live_template'], $intent['ip'], $tag); }
        catch (Throwable $e) { $this->alert('bad-template', '⛔ قالب کانفیگ VLESS نامعتبر است؛ فایل خصوصی config.php را بررسی کنید.'); $this->save(); return; }
        $active = $intent + ['backup' => $backup, 'route_id' => hash('sha256',$this->config[$backup?'backup_monitor_url':'monitor_url']??''), 'workers' => $online, 'job_id' => null, 'tag' => $tag, 'port' => (int)parse_url($source, PHP_URL_PORT),
            'created_at' => $now, 'poll_at' => $now + 10, 'phase' => 'submitting', 'template_hash' => $this->templateHash()];
        $this->state['live'][$slot] = $active;
        if (in_array($intent['purpose'],['manual','scan'],true)) {
            $ip=$intent['ip'];
            $previous=$this->state['pool'][$ip]['previous']??null;
            $this->state['pool'][$ip]=['status'=>'testing','added_at'=>$now];
            if ($previous!==null) { $this->state['pool'][$ip]['previous']=$previous; }
        }
        $route['history'][] = $now;
        $route['submit_at']=$now+max(10,$this->config['live_interval_seconds'],(int)$meta['limits']['cooldown_s']);
        if ($slot==='active') { $this->state['live']['next_submit_at']=$route['submit_at']; }
        // Persist unique tag and spent quota BEFORE POST. Recover a lost response by recent jobs.
        $this->save();
        Diagnostics::write($this->config,'cdn.live_submit',$intent+['tag'=>$tag,'workers'=>$online,
            'checks'=>$this->config['live_checks'],
            'route'=>$backup?'backup':'primary','used'=>$route['observed_used']??null,'limit'=>$route['limit']??null]);
        try {
            $created = $this->api->liveCreate(['source' => $source, 'workers' => $online, 'rounds' => 1,
                'checks' => $active['checks']??$this->config['live_checks']], $backup);
            if (empty($created['job_id']) || !is_string($created['job_id'])) { throw new RuntimeException('Missing job ID.'); }
            $this->state['live'][$slot]['job_id'] = $created['job_id'];
            $this->state['live'][$slot]['phase'] = 'running';
        } catch (Throwable $e) {
            Diagnostics::write($this->config,'cdn.live_submit_error',$intent+['tag'=>$tag]+Diagnostics::error($e));
            if ($e instanceof HttpFailure && $e->status >= 400 && $e->status < 500 && $e->status !== 408) {
                // A definite rejection is safe to retry later; do not consume/advance this IP.
                if ($intent['purpose'] === 'scan') { unset($this->state['pool'][$intent['ip']]); }
                if ($intent['purpose'] === 'manual') {
                    $this->state['pool'][$intent['ip']]['status'] = 'queued';
                    if ($e->status !== 429) {
                        $this->state['manual']['paused'] = true;
                        $this->state['manual']['pause_reason']='submission_error';
                    }
                }
                $this->state['live'][$slot] = null;
                $delay = max(60, $e->retryAfter);
                if (!$hasBackup || $e->status !== 429) { $this->deferPreflight($intent, $now, $delay); }
                $route['blocked_until'] = $now + $delay;
                $route['scan_quota_wait'] = false;
                $route['full'] = $e->status === 429 && $route['observed_used'] >= ($route['capacity'] ?? $route['limit']);
                if ($e->status === 429) { array_pop($route['history']); }
                if ($e->status !== 429 && $intent['purpose'] === 'scan') { $this->state['scan']['paused'] = true; }
                $this->alert('live-create-rejected', '⚠️ API ایجاد تست را رد کرد (HTTP ' . $e->status . '). IP مصرف نشد؛ محدودیت یا تنظیمات را بررسی کنید.');
            } else {
                $this->alert('live-create-unknown', '⚠️ پاسخ ایجاد تست نامشخص است؛ ربات ابتدا شناسه تست را از فهرست اخیر بازیابی می‌کند و فوراً تست تکراری نمی‌سازد.');
            }
        }
        $this->save();
    }
}
