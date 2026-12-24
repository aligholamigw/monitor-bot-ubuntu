<?php
declare(strict_types=1);

trait Dashboard
{
    private static function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function progress(array $stats, int $left): string
    {
        $done = array_sum($stats);
        $total = $done + $left;
        if (!$total) { return 'هنوز آدرسی ثبت نشده است.'; }
        $bars = (int)floor(12 * $done / $total);
        $pct = round(100 * $done / $total, 2);
        $green = $stats['green'] ?? 0;
        $fallback = $stats['fallback'] ?? 0;
        $failed = $stats['failed'] ?? 0;
        $unknown = $stats['unknown'] ?? 0;
        $tested = $green + $fallback + $failed + $unknown;
        $percent = static fn(int $n) => $tested ? round(100 * $n / $tested, 1) . '%' : '—';
        $rate = $percent($green + $fallback);
        $bar = str_repeat('█', $bars) . str_repeat('░', 12 - $bars);
        $accepted = $green + $fallback;
        $text = "{$bar}  {$pct}%\nپردازش {$done} از {$total}  ·  باقی‌مانده {$left}"
            . "\n\n🟢 تأیید {$green}    🟡 ذخیره {$fallback}    🔴 رد {$failed}"
            . "\n⚪ نامشخص {$unknown}    ⏭ بدون تست " . ($stats['skipped'] ?? 0)
            . "\nپذیرش {$accepted} از {$tested} تست  ·  {$rate}"
            . "\nسهم سبز " . $percent($green) . "   ·   سهم قرمز " . $percent($failed);
        if (!empty($stats['legacy'])) { $text .= "\n🕓 بدون جزئیات از نسخهٔ قبل " . $stats['legacy']; }
        return $text;
    }

    private function rangeProgress(array $ranges): string
    {
        $stats = []; $left = 0;
        foreach ($ranges as $r) {
            $counts = $r['stats'] ?? [];
            $counts['legacy'] = max(0, $r['next'] - $r['start'] - array_sum($counts));
            foreach ($counts as $key => $n) { $stats[$key] = ($stats[$key] ?? 0) + $n; }
            $left += max(0, $r['end'] - $r['next'] + 1);
        }
        return $this->progress($stats, $left);
    }

    private function manualIPs(): array
    {
        return array_keys(array_filter($this->state['pool'], fn($p) => $p['status'] === 'queued'));
    }

    private function queueManualIP(string $ip): void
    {
        if (!in_array('queued', array_column($this->state['pool'], 'status'), true) && ($this->state['live']['active']['purpose'] ?? '') !== 'manual') {
            $this->state['manual']['stats'] = [];
            unset($this->state['manual']['last']);
        }
        $this->state['manual']['paused'] = true;
        $this->state['pool'][$ip] = ['status' => 'queued', 'added_at' => time()];
    }

    private function manualPanel(array &$rows): string
    {
        $ips = $this->manualIPs();
        $manual = $this->state['manual'];
        $job = $this->state['live']['active'];
        $running = ($job['purpose'] ?? '') === 'manual';
        $count = count($ips);
        $title = $manual['paused'] ? '⏸ منتظر شروع' : '▶️ فعال';
        if (!$count && $running) { $title = '🔬 آخرین تست'; }
        if (!$count && !$running) { $title = $manual['stats'] ? '🏁 پایان' : 'صف خالی'; }
        $text = "🧾 فهرست دستی  ·  {$title}\n\n" . $this->progress($manual['stats'], $count + (int)$running);
        if ($running) { $text .= "\n🔬 تست جاری  {$job['ip']}"; }
        if (!empty($manual['last'])) { $text .= "\n📋 آخرین نتیجه  " . $manual['last']; }
        if ($ips) {
            $text .= "\n\nدر صف  ·  {$count}\n" . implode("\n", array_slice($ips, 0, 12));
            if ($count > 12) { $text .= "\n… و " . ($count - 12) . ' آدرس دیگر'; }
            $rows[] = [$manual['paused'] ? ['▶️ شروع تست', 'manual-start', 'success'] : ['⏸ توقف پس از تست جاری', 'manual-pause']];
        }
        $text .= "\n\nهر بار تا ۱۰۰ IP بفرستید و «شروع تست» را بزنید. فقط نتیجهٔ تأییدشده وارد مخزن آماده می‌شود."
            . "\nتست نهایی تعویض اولویت دارد. پس از آن فهرست دستی و سپس رنج اجرا می‌شود.";
        if ($this->state['live']['blocked_until'] > time()) { $text .= "\n⏳ در انتظار سهمیه یا پاسخ API"; }
        $rows[] = [['➕ افزودن فهرست', 'input-add'], ['🔄 تازه‌سازی', 'manual']];
        $rows[] = [['↩️ مخزن IP', 'pool'], ['🔎 اسکن', 'scan']];
        return $text;
    }

    private function domainStatus(): string
    {
        $now = time();
        $last = $this->state['last_run'] ?? 0;
        $mode = $this->state['paused'] ? '⏸ متوقف' : ($this->state['dry_run'] ? '🧪 شبیه‌سازی' : '⚡ واقعی');
        $policy = $this->config['operator_policy'] === 'all' ? 'همهٔ پاسخ‌دهنده‌ها' : 'حداقل یک شبکهٔ اصلی';
        $text = "📡 وضعیت دامنه‌ها  ·  {$mode}\nتعویض خودکار  ·  {$this->state['threshold']} قرمز متوالی روی {$policy}"
            . "\nآخرین دریافت  ·  " . ($last ? max(0, $now - $last) . ' ثانیه قبل' : 'هنوز ثبت نشده');
        foreach ($this->config['domains'] as $domain) {
            $t = $this->state['targets'][$domain] ?? [];
            $text .= "\n\n🌐 {$domain}  •  " . ($t['current_ip'] ?? 'نامشخص');
            $answered = 0;
            $orange = 0;
            foreach ($this->config['live_workers'] as $id) {
                $sample = $t['samples'][$id] ?? [];
                $age = $now - ($sample['ts'] ?? 0);
                $status = $age <= $this->config['max_sample_age'] && $age >= -30 ? ($sample['status'] ?? '') : '';
                $red = in_array($status, $this->config['red_statuses'], true);
                if (in_array($id, LiveResult::PRIMARY, true) && ($red || in_array($status, ['ok', 'weak'], true))) { $answered++; }
                $label = match (true) {
                    $red => '🔴 قطع' . (in_array($id, LiveResult::PRIMARY, true) ? '  ' . ($sample['count'] ?? 0) . '/' . $this->state['threshold'] : ' · کمکی'),
                    $status === 'ok' => '🟢 وصل',
                    $status === 'weak' && in_array($id, LiveResult::SOFT, true) && ++$orange === 1 => '🟢 کند · پذیرفتنی',
                    $status === 'weak' => '🟠 کند',
                    default => '⚪ بی‌نتیجه',
                };
                $text .= "\n" . strtoupper($id) . "   {$label}" . (!empty($sample['ts']) ? '  ·  ' . max(0, $age) . ' ثانیه قبل' : '');
            }
            $text .= "\n📶 پاسخ شبکه‌های اصلی  {$answered} از ۳";
            if (!empty($t['check_now'])) { $text .= "\n⏳ درخواست فوری در حال بررسی است."; }
            if (!empty($t['pending'])) { $text .= "\n⏳ در انتظار تأیید جایگزین یا تطبیق DNS"; }
            if (!empty($t['rotation_note'])) { $text .= "\nℹ️ " . $t['rotation_note']; }
            if (($t['not_before'] ?? 0) > $now) { $text .= "\n⏱ مهلت DNS  " . ($t['not_before'] - $now) . ' ثانیه'; }
        }
        return $text . "\n\n«الان تعویض کن» با یک قرمز معتبر روی IP فعلی و پس از تست جایگزین اجرا می‌شود.";
    }

    private function requestCheck(string $domain): string
    {
        $this->target($domain);
        $t = &$this->state['targets'][$domain];
        if ($this->state['paused'] || $this->state['dry_run']) { return 'برای تعویض، حالت واقعی و پایش فعال را در تنظیمات DNS انتخاب کنید.'; }
        if (!($this->config['require_live_preflight'] ?? true)) { return 'ابتدا تست نهایی جایگزین را در تنظیمات سرور فعال کنید.'; }
        if ($t['pending'] || !empty($t['check_now'])) { return 'درخواست این دامنه در حال بررسی است.'; }
        if (!$t['current_ip']) { $this->state['live']['needs_monitor'] = true; return 'ابتدا IP فعلی از Cloudflare خوانده می‌شود. سپس دوباره درخواست بدهید.'; }
        if ($t['not_before'] > time()) { return 'مهلت انتشار DNS هنوز تمام نشده است.'; }
        $t['check_now'] = ['ip' => $t['current_ip'], 'after' => array_map(fn($s) => $s['ts'] ?? 0, $t['samples']),
            'requested' => time(), 'expires' => time() + 180];
        $this->state['live']['needs_monitor'] = true;
        return "🔎 بررسی فوری {$domain} ثبت شد. تا ۳ دقیقه برای تأیید خرابی و تست جایگزین فرصت دارد.";
    }
}
