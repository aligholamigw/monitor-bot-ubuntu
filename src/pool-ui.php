<?php
declare(strict_types=1);

trait PoolUi
{
    private function importPoolDocument(array $document): void
    {
        $input = $this->state['ui']['input'] ?? [];
        $inputRows = [[['📄 افزودن فهرست', 'input-add']], [['بازگشت به مخزن', 'pool']]];
        if (($input['action'] ?? '') !== 'input-add' || ($input['expires'] ?? 0) <= time()) {
            $this->screen('برای ثبت فایل، «افزودن فهرست» را بزنید و فایل متنی را بفرستید.', $inputRows);
            return;
        }
        $limit = 256 * 1024;
        $id = $document['file_id'] ?? '';
        $name = $document['file_name'] ?? '';
        if (!is_string($id) || $id === '' || !is_string($name) || !str_ends_with(strtolower($name), '.txt')
            || ($document['file_size'] ?? 0) > $limit) {
            $this->screen('یک فایل ‎.txt‎ تا ۲۵۶ کیلوبایت بفرستید.', $inputRows);
            return;
        }
        try {
            $text = $this->api->telegramFile($id, $limit);
        } catch (Throwable $e) {
            $this->screen('دریافت فایل انجام نشد. فایل را دوباره بفرستید.', $inputRows);
            return;
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) { $text = substr($text, 3); }
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            $this->screen('فایل را با قالب متن ساده و کدگذاری UTF-8 ذخیره کنید و دوباره بفرستید.', $inputRows);
            return;
        }
        $unique = [];
        $invalid = 0;
        $duplicates = 0;
        foreach (preg_split('/[\s,،;؛]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (!self::publicIPv4($part)) { $invalid++; continue; }
            if (isset($unique[$part])) { $duplicates++; continue; }
            $unique[$part] = true;
        }
        $ips = array_keys($unique);
        if (!$ips) {
            $this->screen('هیچ IPv4 عمومی معتبری در فایل پیدا نشد.', $inputRows);
            return;
        }
        unset($this->state['ui']['input']);
        $notice = $invalid || $duplicates ? "{$invalid} ورودی نامعتبر و {$duplicates} تکرار داخل فایل کنار گذاشته شدند." : '';
        if (count($ips) <= 100) {
            $this->addPoolIPs($ips, notice: $notice);
            return;
        }
        $token = bin2hex(random_bytes(8));
        $this->state['ui']['pool_file'] = ['token' => $token, 'ips' => $ips, 'expires' => time() + 3600,
            'selected' => [], 'page' => 0, 'notice' => $notice];
        $this->poolFileAction('page', $token, 0, []);
    }

    private function poolFileAction(string $action, string $token, int $index, array $message): void
    {
        $file = $this->state['ui']['pool_file'] ?? null;
        if (!$file || $file['expires'] <= time() || $file['token'] !== $token) {
            if ($file && $file['expires'] <= time()) { unset($this->state['ui']['pool_file']); }
            $this->showMenu('manual', $message, 'این فایل دیگر در دسترس نیست. فایل را دوباره بفرستید.');
            return;
        }
        $total = count($file['ips']);
        $batches = intdiv($total + 99, 100);
        $pageSize = 8;
        if ($action === 'add') {
            if ($index >= $batches || !empty($file['selected'][$index])) {
                $this->showMenu('manual', $message, 'این بخش قبلاً انتخاب شده یا در فایل وجود ندارد.');
                return;
            }
            $this->state['ui']['pool_file']['selected'][$index] = true;
            $this->state['ui']['pool_file']['page'] = intdiv($index, $pageSize);
            $this->addPoolIPs(array_slice($file['ips'], $index * 100, 100), $message, 'بخش ' . ($index + 1) . ' انتخاب شد.');
            return;
        }
        $page = min($index, intdiv($batches - 1, $pageSize));
        $this->state['ui']['pool_file']['page'] = $page;
        $rows = [];
        $first = $page * $pageSize;
        for ($batch = $first; $batch < min($first + $pageSize, $batches); $batch++) {
            if (!empty($file['selected'][$batch])) { continue; }
            $start = $batch * 100 + 1;
            $end = min($total, ($batch + 1) * 100);
            $label = 'بخش ' . ($batch + 1) . " · آدرس‌های {$start} تا {$end}";
            $rows[] = [[$label, "pool-file-add:{$token}:{$batch}"]];
        }
        $nav = [];
        if ($page > 0) { $nav[] = ['صفحهٔ قبل', "pool-file-page:{$token}:" . ($page - 1)]; }
        if ($first + $pageSize < $batches) { $nav[] = ['صفحهٔ بعد', "pool-file-page:{$token}:" . ($page + 1)]; }
        if ($nav) { $rows[] = $nav; }
        $rows[] = [['بازگشت به صف دستی', 'manual']];
        $left = $batches - count($file['selected']);
        $text = "<b>انتخاب بخش فایل</b>\n\n{$total} آدرس معتبر در {$batches} بخش";
        $text .= $left ? "\n{$left} بخش باقی مانده. بخش موردنظر را انتخاب کنید." : "\nهمهٔ بخش‌ها انتخاب شده‌اند.";
        if ($file['notice'] !== '') { $text .= "\n\n" . self::html($file['notice']); }
        $this->screen($text, $rows, $message, true);
    }

    private function poolCopyScreen(int $page, array $message): void
    {
        $groups = ['complete' => [], 'unknown' => [], 'fallback' => []];
        $badges = ['complete' => '🟢', 'unknown' => '⚪', 'fallback' => '🟡'];
        foreach ($this->state['pool'] as $ip => $entry) {
            if (($entry['status'] ?? '') !== 'available') { continue; }
            $group = $this->poolDownloadGroup($entry);
            $groups[$group][] = [$badges[$group] . ' ' . $ip, ['copy_text' => ['text' => $ip]]];
        }
        $ips = array_merge($groups['complete'], $groups['unknown'], $groups['fallback']);
        $pageSize = 12;
        $pages = max(1, intdiv(count($ips) + $pageSize - 1, $pageSize));
        $page = min($page, $pages - 1);
        $rows = array_chunk(array_slice($ips, $page * $pageSize, $pageSize), 2);
        $nav = [];
        if ($page > 0) { $nav[] = ['قبلی', 'pool-copy:' . ($page - 1)]; }
        if ($page + 1 < $pages) { $nav[] = ['بعدی', 'pool-copy:' . ($page + 1)]; }
        if ($nav) { $rows[] = $nav; }
        $rows[] = [['بازگشت به مخزن', 'pool']];
        $text = $ips ? 'برای کپی روی IP بزنید. صفحهٔ ' . ($page + 1) . ' از ' . $pages : 'مخزن IP آماده ندارد.';
        if ($ips) { $text .= "\n\n🟢 دانلود تأییدشده\n🟡 ذخیره\n⚪ دانلود نامشخص"; }
        $this->screen("<b>آدرس‌های آماده</b>\n\n" . $text, $rows, $message, true);
    }
}
