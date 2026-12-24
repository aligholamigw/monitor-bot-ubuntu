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

    private function rangeTotals(array $ranges): array
    {
        $stats = []; $left = 0;
        foreach ($ranges as $r) {
            $counts = $r['stats'] ?? [];
            $counts['legacy'] = max(0, $r['next'] - $r['start'] - array_sum($counts));
            foreach ($counts as $key => $n) { $stats[$key] = ($stats[$key] ?? 0) + $n; }
            $left += max(0, $r['end'] - $r['next'] + 1);
        }
        return [$stats, $left];
    }

    private function rangeProgress(array $ranges): string
    {
        return $this->progress(...$this->rangeTotals($ranges));
    }

    private static function ltr(string $value): string
    {
        return '<code>&#8294;' . self::html($value) . '&#8297;</code>';
    }

    private static function table(array $head, array $rows): string
    {
        $table = '<table bordered compact><tr><th>' . implode('</th><th>', array_map(self::html(...), $head)) . '</th></tr>';
        foreach ($rows as $row) { $table .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>'; }
        return $table . '</table>';
    }

    private static function embedded(array $rows): string
    {
        $html = '';
        foreach ($rows as $row) {
            $html .= '<tg-button-row align="right">';
            foreach ($row as $button) {
                [$label, $action] = $button;
                $style = $button[2] ?? 'primary';
                $html .= '<tg-button type="callback_data" data="' . self::html($action) . '" style="' . self::html($style)
                    . '">' . self::html($label) . '</tg-button>';
            }
            $html .= '</tg-button-row>';
        }
        return $html;
    }

    private function scanPhase(?array $range = null): string
    {
        $scan = $this->state['scan'];
        $live = $this->state['live'];
        $active = $live['active'];
        $running = $range ? $this->scanRangeRunning($range) : ($active['purpose'] ?? '') === 'scan';
        $paused = $scan['paused'] || !empty($range['paused']);
        $left = $range ? max(0, $range['end'] - $range['next'] + 1) : $this->scanRemaining();
        if (!$left) { return ($range || $scan['ranges']) ? '✓ تکمیل‌شده' : 'صف خالی'; }
        if ($running && $paused) { return '⏸ توقف پس از نتیجهٔ جاری'; }
        if ($paused) { return '⏸ متوقف'; }
        if (time() - ($live['last_step'] ?? 0) >= 120) { return '⚠️ منتظر اجرا · کرون اخیراً ثبت نشده'; }
        if ($running) {
            return ($active['phase'] ?? '') === 'submitting' ? '🔬 در حال ثبت تست' : '🔬 منتظر نتیجهٔ تست';
        }
        if ($range) {
            foreach ($scan['ranges'] as $other) {
                if ($this->scanRangeId($other) === $this->scanRangeId($range)) { break; }
                if (empty($other['paused']) && $other['next'] <= $other['end']) { return '⏳ در صف پس از رنج قبلی'; }
            }
        } elseif (!array_filter($scan['ranges'], fn($r) => empty($r['paused']) && $r['next'] <= $r['end'])) {
            return '⏸ همهٔ رنج‌های باقی‌مانده متوقف‌اند';
        }
        if ($active || !$this->state['manual']['paused']) { return '⏳ منتظر پایان تست با اولویت بالاتر'; }
        if (!empty($live['waiting']) && max($live['blocked_until'], $live['backup']['blocked_until'] ?? 0) > time()) {
            return '⏳ ' . $live['waiting'];
        }
        if ($live['next_submit_at'] > time()) { return '⏳ فاصلهٔ بین دو تست'; }
        return '▶️ آمادهٔ شروع تست بعدی';
    }

    private function progressTable(array $ranges): string
    {
        [$stats, $left] = $this->rangeTotals($ranges);
        $done = array_sum($stats);
        $total = $done + $left;
        if (!$total) { return ''; }
        $pct = round($done * 100 / $total, 1);
        $filled = intdiv(10 * $done, $total);
        $tested = ($stats['green'] ?? 0) + ($stats['fallback'] ?? 0) + ($stats['failed'] ?? 0) + ($stats['unknown'] ?? 0);
        $rows = [];
        foreach (['green' => '🟢 تأییدشده', 'fallback' => '🟡 ذخیره', 'failed' => '🔴 ردشده',
            'unknown' => '⚪ نامشخص', 'skipped' => '⏭ عبور بدون تست', 'legacy' => 'بدون سابقهٔ جزئی', 'left' => 'باقی‌مانده'] as $key => $label) {
            $n = $key === 'left' ? $left : ($stats[$key] ?? 0);
            if ($key === 'legacy' && !$n) { continue; }
            $rows[] = [$label, (string)$n, self::ltr(round($n * 100 / $total, 1) . '%')];
        }
        $qualified = ($stats['green'] ?? 0) + ($stats['fallback'] ?? 0);
        $pass = $tested ? '<p>نرخ پذیرش از تست‌های ثبت‌شده <b>' . self::ltr(round($qualified * 100 / $tested, 1) . '%') . '</b></p>' : '';
        return '<p><b>پیشرفت</b> ' . self::ltr($pct . '%') . '　'
            . self::ltr(str_repeat('■', $filled) . str_repeat('□', 10 - $filled)) . '</p>'
            . self::table(['نتیجه', 'تعداد', 'سهم از کل'], $rows) . $pass;
    }

    private function scanControls(): array
    {
        if (!$this->scanRemaining()) { return []; }
        return $this->state['scan']['paused'] ? [['▶️ ادامهٔ اسکن همهٔ رنج‌ها', 'scan-resume', 'success']]
            : [['⏸ توقف اسکن همهٔ رنج‌ها', 'scan-stop', 'danger']];
    }

    private function operationalScreen(string $page, array $message, string $notice): void
    {
        $back = [['منوی اصلی', 'home', 'primary']];
        $intro = $notice === '' ? '' : '<p><b>' . self::html($notice) . '</b></p>';
        switch ($page) {
            case 'status':
                $rows = [[['تازه‌سازی', 'status', 'primary'], ['اتصال API', 'connection', 'primary']]];
                $rich = $this->domainStatus(true);
                $fallback = $this->domainStatus();
                foreach ($this->config['domains'] as $i => $domain) {
                    $rows[] = [['الان تعویض کن · ' . $domain, 'check-now:' . $i, 'primary']];
                }
                $rich .= self::embedded([$rows[0], $back]);
                break;
            case 'scan-ranges':
                $rows = []; $rich = '<h2>مدیریت رنج‌ها</h2>';
                $fallback = '<b>مدیریت رنج‌ها</b>';
                foreach ($this->state['scan']['ranges'] as $range) {
                    $state = $this->scanPhase($range);
                    $percent = round(100 * ($range['next'] - $range['start']) / ($range['end'] - $range['start'] + 1), 1) . '%';
                    $line = self::ltr($range['label']) . '　' . self::ltr($percent) . '　' . self::html($state);
                    $rich .= '<p>' . $line . '</p>';
                    $fallback .= "\n\n" . $line;
                    $rows[] = [['باز کردن ' . "\u{2066}" . $range['label'] . "\u{2069}", 'range-view:' . $this->scanRangeId($range), 'primary']];
                    $rich .= self::embedded([end($rows)]);
                }
                if (!$rows) { $rich .= '<p>رنجی ثبت نشده است.</p>'; }
                $rows[] = [['افزودن رنج', 'input-scan', 'success'], ['بازگشت به اسکن', 'scan', 'primary']];
                $rich .= self::embedded([end($rows)]);
                break;
            default:
                $phase = $this->scanPhase();
                $rows = [];
                if ($control = $this->scanControls()) { $rows[] = $control; }
                $rows[] = [['تازه‌سازی', 'scan', 'primary'], ['مدیریت رنج‌ها', 'scan-ranges', 'primary']];
                $rich = '<h2>اسکن رنج‌ها</h2><p><b>' . self::html($phase) . '</b></p>' . self::embedded($rows);
                $job = $this->state['live']['active'];
                if (($job['purpose'] ?? '') === 'scan') {
                    $rich .= '<p>IP جاری ' . self::ltr($job['ip']) . ' · API ' . (!empty($job['backup']) ? 'پشتیبان' : 'اصلی') . '</p>';
                }
                $rich .= $this->progressTable($this->state['scan']['ranges']) . '<h3>سهمیهٔ ساعتی</h3>' . $this->quotaTable();
                $rows[] = [['افزودن رنج', 'input-scan', 'success'], ['صف فهرست دستی', 'manual', 'primary']];
                $rich .= self::embedded([end($rows), $back]);
                // Only the progress bar uses monospace in the regular HTML view.
                $parts = explode("\n", self::html($this->rangeProgress($this->state['scan']['ranges'])), 2);
                $fallback = '<b>اسکن رنج‌ها</b>' . "\n" . self::html($phase) . "\n\n"
                    . '<code>' . $parts[0] . '</code>' . (isset($parts[1]) ? "\n" . $parts[1] : '');
        }
        $rows[] = $back;
        $this->screen(($notice === '' ? '' : self::html($notice) . "\n\n") . $fallback, $rows, $message, true, $intro . $rich);
    }

    private function quotaTable(): string
    {
        $live = $this->state['live'];
        $primary = $live['observed_used'] . ' / ' . $live['limit'];
        $rows = [['اصلی', self::ltr($primary), self::ltr((string)max(0, $live['limit'] - $this->config['live_scan_reserve']))]];
        if (!empty($this->config['backup_monitor_url'])) {
            $backup = $live['backup'];
            $rows[] = ['پشتیبان', $backup['limit'] ? self::ltr($backup['observed_used'] . ' / ' . $backup['limit']) : 'هنوز خوانده نشده',
                $backup['limit'] ? self::ltr((string)intdiv($backup['limit'], 2)) : self::ltr('50%')];
        }
        return self::table(['مسیر', 'مصرف API', 'سقف اسکن'], $rows);
    }

    private function rangeScreen(array $range, array $message): void
    {
        $id = $this->scanRangeId($range);
        $running = $this->scanRangeRunning($range);
        $phase = $this->scanPhase($range);
        $rows = [];
        if ($range['next'] <= $range['end']) {
            $rows[] = empty($range['paused']) ? [['⏸ توقف این رنج', 'range-pause:' . $id, 'danger']]
                : [['▶️ ادامهٔ این رنج', 'range-resume:' . $id, 'success']];
        }
        if ($this->state['scan']['paused'] && $range['next'] <= $range['end']) {
            $rows[] = $this->scanControls();
        }
        $rows[] = [['تازه‌سازی', 'range-view:' . $id, 'primary'], ['فهرست رنج‌ها', 'scan-ranges', 'primary']];
        $rich = '<h2>وضعیت رنج</h2><p>' . self::ltr($range['label']) . '</p><p><b>' . self::html($phase) . '</b></p>'
            . self::embedded($rows);
        if ($range['next'] <= $range['end']) {
            $rich .= '<p>' . ($running ? 'IP جاری ' : 'IP بعدی ') . self::ltr(long2ip($range['next'])) . '</p>';
        }
        $rich .= $this->progressTable([$range]);
        if (!$running) {
            $rows[] = [['شروع از ابتدا', 'range-restart:' . $id, 'primary'], ['حذف رنج', 'range-remove:' . $id, 'danger']];
            $rich .= self::embedded([end($rows)]);
        }
        $this->screen('<b>وضعیت رنج</b>' . "\n" . self::ltr($range['label']) . "\n" . self::html($phase) . "\n\n"
            . self::html($this->rangeProgress([$range])), $rows, $message, true, $rich);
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

    private function domainStatus(bool $rich = false): string
    {
        $now = time();
        $last = $this->state['last_run'] ?? 0;
        $mode = $this->state['paused'] ? '⏸ متوقف' : ($this->state['dry_run'] ? '🧪 شبیه‌سازی' : '⚡ واقعی');
        $policy = $this->config['operator_policy'] === 'all' ? 'همهٔ پاسخ‌دهنده‌ها' : 'حداقل یک شبکهٔ اصلی';
        $text = "<b>📡 وضعیت دامنه‌ها  ·  {$mode}</b>\nتعویض خودکار  ·  {$this->state['threshold']} قرمز متوالی روی {$policy}"
            . "\nآخرین دریافت  ·  " . ($last ? max(0, $now - $last) . ' ثانیه قبل' : 'هنوز ثبت نشده');
        if ($rich) {
            $text = '<h2>وضعیت دامنه‌ها</h2><p>' . self::html($mode . ' · آستانه ' . $this->state['threshold'] . ' قرمز متوالی روی ' . $policy)
                . '</p><footer>' . ($last ? 'آخرین دریافت ' . max(0, $now - $last) . ' ثانیه قبل' : 'وضعیتی دریافت نشده') . '</footer>';
        }
        foreach ($this->config['domains'] as $index => $domain) {
            $t = $this->state['targets'][$domain] ?? [];
            $heading = $domain . '  •  ' . ($t['current_ip'] ?? 'نامشخص');
            $netRows = []; $lines = [];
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
                    $status === 'weak' && in_array($id, LiveResult::SOFT, true) && ++$orange === 1 => '🟢 قابل‌قبول',
                    $status === 'weak' => '🟠 کند',
                    default => '⚪ بی‌نتیجه',
                };
                $ageLabel = empty($sample['ts']) ? '—' : ($age >= 60 ? intdiv($age, 60) . ' د' : max(0, $age) . ' ث');
                $netRows[] = [self::ltr(strtoupper($id)), self::html($label), self::html($ageLabel)];
                $lines[] = self::ltr(strtoupper($id)) . '  ' . self::html($label . ' · ' . $ageLabel);
            }
            $detail = "پاسخ شبکه‌های اصلی {$answered} از ۳";
            if (!empty($t['pending'])) { $detail = 'منتظر تأیید جایگزین یا تطبیق DNS'; }
            elseif (!empty($t['check_now'])) { $detail = 'درخواست فوری در حال بررسی است'; }
            elseif (($t['not_before'] ?? 0) > $now) { $detail = 'مهلت DNS · ' . ($t['not_before'] - $now) . ' ثانیه'; }
            if ($rich) {
                $text .= '<hr/><h3>' . self::ltr($domain) . '</h3><p>رکورد فعلی ' . self::ltr($t['current_ip'] ?? '—') . '</p>'
                    . self::table(['شبکه', 'وضعیت', 'عمر تست'], $netRows)
                    . '<footer>' . self::html($detail) . '</footer>'
                    . self::embedded([[['الان تعویض کن', 'check-now:' . $index, 'primary']]]);
                if (!empty($t['rotation_note'])) { $text .= '<p>' . self::html($t['rotation_note']) . '</p>'; }
            } else {
                $text .= "\n\n" . self::ltr($heading) . "\n<blockquote>" . implode("\n", $lines)
                    . "\n" . self::html($detail) . '</blockquote>';
            }
        }
        return $text;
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
