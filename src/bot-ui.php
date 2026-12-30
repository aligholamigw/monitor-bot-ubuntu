<?php
declare(strict_types=1);
require_once __DIR__ . '/pool-ui.php';

trait BotUi
{
    use PoolUi;

    private function keyboard(array $rows): array
    {
        return ['inline_keyboard' => array_map(
            fn($row) => array_map(fn($button) => ['text' => $button[0]] + (is_array($button[1]) ? $button[1] : ['callback_data' => $button[1]]) + (isset($button[2]) ? ['style' => $button[2]] : []), $row),
            $rows
        )];
    }

    private function deliver(string|array $entry): void
    {
        $data = is_string($entry) ? ['text' => $entry, 'reply_markup' => $this->keyboard([
            [['🏠 منوی اصلی', 'home'], ['🔌 اتصال API', 'connection']],
            [['📦 مخزن IP', 'pool'], ['🔎 اسکن', 'scan']],
        ])] : $entry;
        $data['chat_id'] = $this->config['telegram_chat_id'];
        if (isset($data['rich_message'])) {
            $rich = array_intersect_key($data, array_flip(['chat_id', 'message_id', 'rich_message']));
            $rich['reply_markup'] = $data['rich_reply_markup'] ?? $data['reply_markup'];
            unset($data['rich_reply_markup']);
            try {
                $this->api->telegram(isset($rich['message_id']) ? 'editMessageText' : 'sendRichMessage', $rich);
                return;
            } catch (HttpFailure $e) {
                if ($e->notModified) { return; }
                if (!in_array($e->status, [400, 404], true)) { throw $e; }
                unset($data['rich_message']);
            }
        }
        if (isset($data['message_id'])) {
            try {
                $this->api->telegram('editMessageText', $data);
                return;
            } catch (HttpFailure $e) {
                if ($e->notModified) { return; }
                if ($e->status !== 400) { throw $e; }
                unset($data['message_id']);
            }
        }
        $this->api->telegram('sendMessage', $data);
    }

    private function screen(string $text, array $rows, array $previous = [], bool $html = false, ?string $rich = null, ?array $richRows = null): void
    {
        $markup = $this->keyboard($rows);
        $visible = $html ? html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8') : $text;
        if ($rich === null && ($previous['text'] ?? null) === $visible && ($previous['reply_markup'] ?? null) === $markup) { return; }
        if (count($this->state['outbox']) >= 150) { array_shift($this->state['outbox']); }
        $data = ['text' => $text, 'reply_markup' => $markup];
        if ($html) { $data['parse_mode'] = 'HTML'; }
        if ($rich !== null) { $data['rich_message'] = ['html' => $rich, 'is_rtl' => true, 'skip_entity_detection' => true]; }
        if ($richRows !== null) { $data['rich_reply_markup'] = $this->keyboard($richRows); }
        if (!empty($previous['message_id'])) { $data['message_id'] = (int)$previous['message_id']; }
        array_unshift($this->state['outbox'], $data);
    }

    private function handleUpdate(array $update): void
    {
        $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? [];
        $from = $callback['from'] ?? $message['from'] ?? [];
        if (($message['chat']['type'] ?? '') !== 'private'
            || (string)($message['chat']['id'] ?? '') !== (string)$this->config['telegram_chat_id']
            || !in_array((string)($from['id'] ?? ''), array_map('strval', $this->config['admin_user_ids']), true)) { return; }
        $id = (string)($update['update_id'] ?? '');
        if ($id === '' || isset($this->state['updates'][$id])) { return; }
        if ($callback) {
            if (empty($callback['id'])) { return; }
            try { $this->api->telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]); }
            catch (Throwable $e) { /* The menu can still be updated after the callback expires. */ }
            $this->menuAction((string)($callback['data'] ?? ''), $message);
        } elseif (is_array($message['document'] ?? null)) {
            $this->importPoolDocument($message['document']);
        } elseif (is_string($message['text'] ?? null)) {
            $this->menuText(trim($message['text']));
        } else { return; }
        $this->state['updates'][$id] = time();
        if (count($this->state['updates']) > 500) {
            $this->state['updates'] = array_slice($this->state['updates'], -500, null, true);
        }
        $this->save();
    }

    private function menuText(string $text): void
    {
        $parts = preg_split('/\s+/', $text);
        $cmd = strtolower(explode('@', array_shift($parts))[0]);
        $routes = [
            '/start' => 'home', '/help' => 'help', '/status' => 'status', '/pool' => 'pool', '/scanstatus' => 'scan',
            'وضعیت' => 'status', 'مخزن' => 'pool', 'وضعیت اسکن' => 'scan', 'راهنما' => 'help',
        ];
        if ($text === 'مخزن IP') { $cmd = 'مخزن'; }
        if ($text === 'وضعیت اسکن') { $cmd = 'وضعیت اسکن'; }
        if (isset($routes[$cmd])) {
            $this->menuAction($routes[$cmd], []);
            if ($cmd === '/start' && empty($this->state['ui']['old_keyboard_removed'])) {
                array_unshift($this->state['outbox'], ['text' => 'منوی ربات زیر پیام نمایش داده می‌شود.', 'reply_markup' => ['remove_keyboard' => true]]);
                $this->state['ui']['old_keyboard_removed'] = true;
            }
            return;
        }
        $input = $this->state['ui']['input'] ?? [];
        if (!str_starts_with($cmd, '/') && ($input['expires'] ?? 0) >= time()) {
            $this->handleMenuInput($input, $text);
            return;
        }
        unset($this->state['ui']['input']);
        if ($cmd === '/add') {
            $this->addPoolIPs($parts);
            return;
        }
        $legacy = ['/scan' => 'scan', '/scanstop' => 'scan', '/scanresume' => 'scan',
            '/remove' => 'pool', '/threshold' => 'dns', '/pause' => 'dns', '/resume' => 'dns',
            '/dryrun' => 'dns', '/live' => 'dns', '/retry' => 'dns'];
        if (isset($legacy[$cmd])) {
            $this->showMenu($legacy[$cmd], [], $this->executeCommand($cmd, $parts));
            return;
        }
        $this->showMenu('home');
    }

    private function menuAction(string $action, array $message): void
    {
        if (str_starts_with($action,'fleet:') && isset($this->config['fleet_key'])) {
            unset($this->state['ui']['input']);
            $this->fleetMenu($action,$message);
            return;
        }
        $prompts = [
            'input-scan' => ['scan', "یک IPv4 یا رنج بفرستید.\nنمونهٔ رنج: 104.16.0.0/24\nنمونهٔ بازه: 104.16.0.10-104.16.0.20"],
            'input-add' => ['manual', "🧾 افزودن فهرست دستی\n\nتا ۱۰۰ نشانی IPv4 عمومی را در پیام بفرستید یا یک فایل ‎.txt‎ پیوست کنید. آدرس‌ها را با فاصله، ویرگول یا خط جدید جدا کنید.\nبعد از ثبت، دکمهٔ «شروع تست» را بزنید."],
            'input-proxy' => ['connection', "آدرس SOCKS5 مورد اعتماد را با پورت بفرستید.\nقالب: socks5h://proxy.example.com:1080\nبرای پروکسی دارای رمز، از فایل خصوصی config.php استفاده کنید."],
        ];
        unset($this->state['ui']['input']);
        if (preg_match('/^pool-(confirm|cancel):([a-f0-9]{16})$/D', $action, $match)) {
            $this->confirmPoolIPs($match[1] === 'confirm', $match[2], $message);
            return;
        }
        unset($this->state['ui']['pool_confirmation']);
        if (preg_match('/^pool-file-(page|add):([a-f0-9]{16}):([0-9]{1,5})$/D', $action, $match)) {
            $this->poolFileAction($match[1], $match[2], (int)$match[3], $message);
            return;
        }
        if (preg_match('/^pool-copy:([0-9]{1,7})$/D', $action, $match)) {
            $this->poolCopyScreen((int)$match[1], $message);
            return;
        }
        if (preg_match('/^check-now:([01])$/D', $action, $match)) {
            $this->showMenu('status', $message, $this->requestCheck($this->config['domains'][(int)$match[1]]));
            return;
        }
        if (in_array($action, ['manual-start', 'manual-pause'], true)) {
            $this->state['manual']['paused'] = $action === 'manual-pause' || !$this->manualIPs();
            $this->showMenu('manual', $message);
            return;
        }
        if (isset($prompts[$action])) {
            [$back, $text] = $prompts[$action];
            $this->state['ui']['input'] = ['action' => $action, 'back' => $back, 'expires' => time() + 600];
            $this->screen($text, [[['↩️ انصراف', $back]]], $message);
            return;
        }
        $commands = [
            'scan-stop' => ['scan', '/scanstop', []], 'scan-resume' => ['scan', '/scanresume', []],
            'dns-pause' => ['dns', '/pause', []], 'dns-resume' => ['dns', '/resume', []],
            'dns-dry' => ['dns', '/dryrun', []], 'dns-confirm-live' => ['dns', '/live', []],
            'threshold-1' => ['dns', '/threshold', ['1']], 'threshold-2' => ['dns', '/threshold', ['2']], 'threshold-3' => ['dns', '/threshold', ['3']],
        ];
        if (isset($commands[$action])) {
            [$page, $cmd, $args] = $commands[$action];
            $this->showMenu($page, $message, $this->executeCommand($cmd, $args));
            return;
        }
        if ($action === 'dns-live') {
            $this->screen('در حالت واقعی، ربات پس از خرابی تأییدشده و تست سبز IP جایگزین، رکورد DNS را تغییر می‌دهد. حالت واقعی فعال شود؟',
                [[['فعال‌کردن حالت واقعی', 'dns-confirm-live']], [['↩️ انصراف', 'dns']]], $message);
            return;
        }
        if (preg_match('/^retry-([01])$/D', $action, $match)) {
            $this->showMenu('dns', $message, $this->executeCommand('/retry', [$this->config['domains'][(int)$match[1]]]));
            return;
        }
        if (preg_match('/^remove-(pick|confirm):([0-9.]+)$/D', $action, $match) && self::publicIPv4($match[2])) {
            if ($match[1] === 'pick') {
                $this->screen("آدرس {$match[2]} از مخزن آماده حذف شود؟", [
                    [['حذف IP', 'remove-confirm:' . $match[2]]], [['↩️ انصراف', 'pool']],
                ], $message);
            } else {
                $this->showMenu('pool', $message, $this->executeCommand('/remove', [$match[2]]));
            }
            return;
        }
        if (preg_match('/^range-(view|restart|remove|confirm-restart|confirm-remove|pause|resume):([a-f0-9]{16})$/D', $action, $match)) {
            $this->scanRangeAction($match[1], $match[2], $message);
            return;
        }
        if ($action === 'probe-direct' || $action === 'probe-current') {
            $proxy = $action === 'probe-direct' ? null : $this->selectedProxy();
            [$report] = $this->probeConnection($proxy);
            $this->showMenu('connection', $message, $report);
            return;
        }
        if ($action === 'proxy-direct' || $action === 'proxy-config') {
            $proxy = $action === 'proxy-config' ? $this->configProxy() : null;
            if ($action === 'proxy-config' && $proxy === null) {
                $this->showMenu('connection', $message, 'آدرس معتبر SOCKS5 در config.php وارد نشده است.');
            } else {
                $this->chooseProxy($action === 'proxy-config' ? 'config' : 'direct', $proxy, $message);
            }
            return;
        }
        $this->showMenu($action, $message);
    }

    private function handleMenuInput(array $input, string $text): void
    {
        if ($input['action'] === 'input-proxy') {
            $proxy = self::normalizeProxy($text);
            if ($proxy === null) {
                $this->showMenu('connection', [], 'آدرس معتبر SOCKS5 همراه پورت وارد کنید. رمز پروکسی را در تلگرام نفرستید.');
                return;
            }
            $this->chooseProxy($proxy, $proxy, []);
            return;
        }
        $parts = preg_split('/[\s,،;؛]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        unset($this->state['ui']['input']);
        if ($input['action'] === 'input-add') {
            $this->addPoolIPs($parts);
            return;
        }
        $reply = $this->executeCommand('/scan', $parts);
        $this->showMenu($input['back'], [], $reply);
    }

    private function showMenu(string $page, array $message = [], string $notice = ''): void
    {
        if (in_array($page, ['status', 'scan', 'scan-ranges'], true)) {
            $this->operationalScreen($page, $message, $notice);
            return;
        }
        $home = [['🏠 منوی اصلی', 'home']];
        $rows = [$home];
        switch ($page) {
            case 'manual':
                $rows = [];
                $text = $this->manualPanel($rows);
                $file = $this->state['ui']['pool_file'] ?? null;
                if ($file && $file['expires'] > time() && count($file['selected']) * 100 < count($file['ips'])) {
                    $rows[] = [['📄 انتخاب بخش دیگر فایل', 'pool-file-page:' . $file['token'] . ':' . $file['page']]];
                }
                break;
            case 'pool':
                $text = "📦 مخزن IP  ·  " . $this->readyCount() . " آماده\n\n" . $this->executeCommand('/pool', []);
                $text .= "\n\n🧾 در صف دستی " . count($this->manualIPs());
                array_unshift($rows, [['➕ افزودن فهرست', 'input-add'], ['🧾 صف و شروع تست', 'manual', 'primary']],
                    [['📋 فهرست و کپی IP', 'pool-copy:0'], ['➖ حذف IP', 'remove']]);
                break;
            case 'dns':
                $mode = $this->state['dry_run'] ? '🧪 شبیه‌سازی' : '⚡ واقعی';
                $running = $this->state['paused'] ? 'متوقف' : 'فعال';
                $threshold = $this->state['threshold'];
                $text = "⚙️ تنظیمات تعویض DNS\n\n{$mode} · تعویض {$running}\n"
                    . ($threshold===1 ? "آستانهٔ ۱ · یک قرمز تازه در هر سه شبکهٔ اصلی\n\n" : "آستانه: {$threshold} تست مستقل قرمزِ متوالی\n\n")
                    . "🧪 شبیه‌سازی: خرابی و IP پیشنهادی را گزارش می‌دهد. رکورد Cloudflare و موجودی مخزن تغییر نمی‌کنند.\n"
                    . "⚡ واقعی: پس از خرابی تأییدشده، IP جایگزین را روی شبکه‌های آماده تست می‌کند و با نتیجهٔ سبز DNS را تغییر می‌دهد.\n"
                    . "⏸ توقف تعویض: پایش و اسکن ادامه دارند. برای تعویض دوباره «ادامهٔ تعویض» را بزنید.";
                array_unshift($rows, [
                    $this->state['dry_run'] ? ['⚡ انتخاب حالت واقعی', 'dns-live'] : ['🧪 انتخاب شبیه‌سازی', 'dns-dry'],
                ], [
                    [($threshold === 1 ? '✓ ' : '') . '۱ قرمز در هر سه شبکه', 'threshold-1'],
                ], [
                    $this->state['paused'] ? ['▶️ ادامهٔ تعویض', 'dns-resume'] : ['⏸ توقف تعویض', 'dns-pause'],
                ], [
                    [($threshold === 2 ? '✓ ' : '') . 'آستانهٔ ۲ قرمز', 'threshold-2'],
                    [($threshold === 3 ? '✓ ' : '') . 'آستانهٔ ۳ قرمز', 'threshold-3'],
                ]);
                foreach ($this->config['domains'] as $index => $domain) {
                    if (!empty($this->state['targets'][$domain]['pending']) || !empty($this->state['targets'][$domain]['emergency_change'])) {
                        array_unshift($rows, [['تلاش دوبارهٔ ' . $domain, 'retry-' . $index]]);
                    }
                }
                break;
            case 'remove':
                $available = array_keys(array_filter($this->state['pool'], fn($p) => $p['status'] === 'available'));
                $text = $available ? 'آدرس موردنظر را برای حذف انتخاب کنید.' : 'مخزن IP آماده‌ای برای حذف ندارد.';
                $rows = $this->removeRows($available, 0);
                break;
            case 'connection':
                $text = $this->connectionScreen();
                array_unshift($rows, [['🧪 آزمون مسیر فعلی', 'probe-current'], ['آزمون مستقیم', 'probe-direct']],
                    [['➕ تنظیم SOCKS5', 'input-proxy'], ['اتصال مستقیم', 'proxy-direct']]);
                if ($this->configProxy() !== null) { array_unshift($rows, [['استفاده از پروکسی فایل تنظیمات', 'proxy-config']]); }
                break;
            case 'help':
                $text = "📖 راهنمای کار\n\n🔎 اسکن رنج\nرنج را ثبت کنید. در مدیریت رنج‌ها درصد، نتیجه‌های همین دور و دکمهٔ شروع مجدد را می‌بینید."
                    . "\n\n🧾 فهرست دستی\nدر مخزن، فهرست را بفرستید و شروع تست را بزنید. IP با خطای دانلود و آپلود معتبر در گروه ذخیره اولویت دوم دارد."
                    . "\n\n📡 وضعیت دامنه‌ها\nMCI، MKH و RIGHTEL برای تشخیص قطعی بررسی می‌شوند. تعویض فوری به قرمز تازه و تست نهایی جایگزین نیاز دارد."
                    . "\n\n🔬 تأیید IP\nهر دو نود MTN و حداقل یک شبکهٔ اصلی باید پاسخ بدهند. از مشهد و رایتل فقط یکی می‌تواند کند باشد. قرمز قابل قبول نیست."
                    . "\n\n⚙️ تنظیمات DNS\nدر شبیه‌سازی فقط پیشنهاد را می‌بینید. در حالت واقعی ربات پس از تأیید، DNS را به‌روز می‌کند.";
                array_unshift($rows, [['🔌 اتصال API', 'connection'], ['🔎 اسکن IP', 'scan']], [['⚙️ تعویض DNS', 'dns']]);
                break;
            default:
                if (preg_match('/^remove-page:(\d{1,5})$/D', $page, $match)) {
                    $available = array_keys(array_filter($this->state['pool'], fn($p) => $p['status'] === 'available'));
                    $this->screen('آدرس موردنظر را برای حذف انتخاب کنید.', $this->removeRows($available, (int)$match[1]), $message);
                    return;
                }
                $text = "🛰 کنترل مانیتورینگ\n\nIP آماده در مخزن: " . $this->readyCount()
                    . "\n" . ($this->state['scan']['paused'] ? 'اسکن متوقف است.'
                        : ($this->scanRemaining() ? 'اسکن فعال است.' : 'صف اسکن خالی است.'))
                    . "\n" . ($this->state['dry_run'] ? 'DNS در حالت شبیه‌سازی است.' : 'DNS در حالت واقعی است.')
                    . ($this->state['paused'] ? ' تعویض متوقف است.' : '');
                $text .= "\n\n🧾 صف دستی  " . count($this->manualIPs()) . "   ·   🔍 رنج  " . $this->scanRemaining() . ' باقی‌مانده';
                $rows = [
                    [['📊 وضعیت دامنه‌ها', 'status'], ['🔌 اتصال API', 'connection']],
                    [['🔎 اسکن IP', 'scan'], ['📦 مخزن IP', 'pool']],
                    [['⚙️ تعویض DNS', 'dns'], ['❔ راهنمای کار', 'help']],
                ];
                if (isset($this->config['fleet_key'])) {
                    $text=str_replace('کنترل مانیتورینگ','مانیتورینگ CDN',$text);
                    array_unshift($rows,[['🖥 سرورها و ترافیک','fleet:list','primary'],['📈 گزارش‌ها','fleet:report']]);
                }
        }
        $lines = explode("\n", self::html($text), 2);
        $text = '<b>' . $lines[0] . '</b>';
        if (isset($lines[1])) {
            $body = preg_replace('/^([█░]+  [0-9.]+%)/mu', '<code>$1</code>', $lines[1]);
            if ($page === 'pool' || $page === 'manual') {
                $body = preg_replace('/^(?:[0-9]{1,3}\\.){3}[0-9]{1,3}(?:\\n(?:[0-9]{1,3}\\.){3}[0-9]{1,3})*$/mu', '<pre>$0</pre>', $body);
            }
            $text .= "\n" . $body;
        }
        $intro = $notice === '' ? '' : self::html($notice);
        $rich = null;
        if (in_array($page, ['home', 'pool', 'manual', 'connection', 'dns', 'help'], true)) {
            $rich = '<h2>' . $lines[0] . '</h2>';
            if ($intro !== '') { $rich .= '<p><b>' . nl2br($intro, false) . '</b></p>'; }
            foreach (explode("\n\n", $lines[1] ?? '') as $section) {
                if (trim($section) !== '') { $rich .= '<p>' . nl2br($section, false) . '</p>'; }
            }
        }
        $this->screen(($intro === '' ? '' : $intro . "\n\n") . $text, $rows, $message, true, $rich);
    }

    private function removeRows(array $available, int $page): array
    {
        $page = min($page, max(0, (int)ceil(count($available) / 10) - 1));
        $rows = array_chunk(array_map(fn($ip) => [$ip, 'remove-pick:' . $ip], array_slice($available, $page * 10, 10)), 2);
        $nav = [];
        if ($page > 0) { $nav[] = ['قبلی', 'remove-page:' . ($page - 1)]; }
        if (($page + 1) * 10 < count($available)) { $nav[] = ['بعدی', 'remove-page:' . ($page + 1)]; }
        if ($nav) { $rows[] = $nav; }
        $rows[] = [['↩️ مخزن IP', 'pool']];
        return $rows;
    }

    private function scanRangeAction(string $action, string $id, array $message): void
    {
        $ranges = &$this->state['scan']['ranges'];
        $index = null;
        foreach ($ranges as $i => $range) {
            if ($this->scanRangeId($range) === $id) { $index = $i; break; }
        }
        if ($index === null) {
            $this->showMenu('scan-ranges', $message, 'این رنج دیگر در فهرست نیست.');
            return;
        }
        if ($action === 'pause' || $action === 'resume') {
            $ranges[$index]['paused'] = $action === 'pause';
            $this->rangeScreen($ranges[$index], $message);
            return;
        }
        $range = $ranges[$index];
        if ($action === 'view' || $this->scanRangeRunning($range)) {
            $this->rangeScreen($range, $message);
            return;
        }
        if ($action === 'restart' || $action === 'remove') {
            $restart = $action === 'restart';
            $prompt = $restart ? 'این رنج به ابتدای صف برمی‌گردد و اسکن فعال می‌شود. IPهای ثبت‌شده در مخزن بررسی دوباره نمی‌شوند.'
                : 'این رنج از فهرست اسکن حذف می‌شود. IPهایی که از آن وارد مخزن شده‌اند، در مخزن می‌مانند.';
            $this->screen($range['label'] . "\n\n" . $prompt, [
                [[($restart ? '✅ شروع دوباره' : 'حذف از صف'), 'range-confirm-' . $action . ':' . $id]],
                [['انصراف', 'range-view:' . $id]],
            ], $message);
            return;
        }
        array_splice($ranges, $index, 1);
        if ($action === 'confirm-restart') {
            unset($range['stats'], $range['paused']);
            $range['next'] = $range['start'];
            array_unshift($ranges, $range);
            $this->state['scan']['paused'] = false;
            $this->state['scan']['completion_reported'] = false;
            $this->showMenu('scan-ranges', $message, '✅ این رنج برای اسکن از ابتدا به اول صف منتقل شد.');
        } else {
            if ($this->scanRemaining() === 0) { $this->state['scan']['paused'] = true; }
            $this->showMenu('scan-ranges', $message, '✅ رنج از فهرست حذف شد.');
        }
    }

    private function poolIPProtected(string $ip): bool
    {
        $entry = $this->state['pool'][$ip] ?? [];
        if (in_array($entry['status'] ?? '', ['reserved', 'testing'], true) || ($this->state['live']['active']['ip'] ?? '') === $ip) { return true; }
        if (isset($this->config['fleet_key'])) {
            foreach (FleetFloatScan::LIVE_SLOTS as $slot) {
                if (($this->state['live'][$slot]['ip'] ?? '') === $ip) { return true; }
            }
        }
        foreach ($this->state['targets'] as $target) {
            if (in_array($ip, [$target['current_ip'] ?? null, $target['pending']['old'] ?? null, $target['pending']['new'] ?? null], true)) { return true; }
            if (in_array($ip,$target['emergency_active']['ips']??$target['emergency_change']['ips']??[],true)) { return true; }
        }
        return false;
    }

    private function addPoolIPs(array $parts, array $message = [], string $notice = ''): void
    {
        unset($this->state['ui']['pool_confirmation']);
        $ips = array_values(array_unique($parts));
        if (!$ips || count($ips) > 100 || array_filter($ips, fn($ip) => !self::publicIPv4($ip))) {
            $this->showMenu('pool', [], 'حداکثر ۱۰۰ آدرس IPv4 عمومی را با فاصله یا سطر جدید بفرستید.');
            return;
        }
        $duplicates = [];
        $added = 0;
        $protected = 0;
        foreach ($ips as $ip) {
            if ($this->poolIPProtected($ip)) { $protected++; continue; }
            if (isset($this->state['pool'][$ip])) { $duplicates[] = $ip; continue; }
            $this->queueManualIP($ip);
            $added++;
        }
        $summary = "{$added} IP وارد صف دستی شد." . ($protected ? "\n{$protected} IP در حال استفاده، تست یا رزرو بود." : '');
        if (count($parts) > count($ips)) { $summary .= "\nتکرارهای داخل پیام حذف شدند: " . (count($parts) - count($ips)); }
        if ($notice !== '') { $summary .= "\n" . $notice; }
        if (!$duplicates) { $this->showMenu('manual', $message, $summary); return; }
        $token = bin2hex(random_bytes(8));
        $this->state['ui']['pool_confirmation'] = ['token' => $token, 'ips' => $duplicates, 'expires' => time() + 600];
        $list = implode("\n", array_slice($duplicates, 0, 20));
        if (count($duplicates) > 20) { $list .= "\n… و " . (count($duplicates) - 20) . ' مورد دیگر'; }
        $this->screen($summary . "\n\n" . count($duplicates) . " IP قبلاً ثبت شده‌اند. با تأیید، موارد ردشده برای تست مجدد به صف می‌روند. آدرس‌های آماده یا در صف تکرار نمی‌شوند.\n\n" . $list,
            [[['✅ تأیید افزودن دوباره', 'pool-confirm:' . $token]], [['انصراف', 'pool-cancel:' . $token]]], $message);
    }

    private function confirmPoolIPs(bool $confirm, string $token, array $message): void
    {
        $request = $this->state['ui']['pool_confirmation'] ?? [];
        if (($request['token'] ?? '') !== $token || ($request['expires'] ?? 0) <= time()) {
            $this->showMenu('pool', $message, 'این تأیید منقضی شده است. آدرس را دوباره بفرستید.');
            return;
        }
        unset($this->state['ui']['pool_confirmation']);
        if (!$confirm) { $this->showMenu('manual', $message, 'موارد تکراری به صف اضافه نشدند.'); return; }
        $restored = 0;
        $already = 0;
        foreach ($request['ips'] as $ip) {
            if ($this->poolIPProtected($ip)) { continue; }
            if (in_array($this->state['pool'][$ip]['status'] ?? '', ['available', 'queued'], true)) { $already++; continue; }
            $this->queueManualIP($ip);
            $restored++;
        }
        $skipped = count($request['ips']) - $restored - $already;
        $this->showMenu('manual', $message, "✅ {$restored} IP به صف تست رفت. {$already} IP قبلاً آماده یا در صف بود."
            . ($skipped ? " {$skipped} IP به دلیل استفاده یا رزرو قابل بازگردانی نبود." : ''));
    }

    public static function normalizeProxy(string $value, bool $allowCredentials = false): ?string
    {
        if (strlen($value) > 512 || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) { return null; }
        $parts = parse_url(str_contains($value, '://') ? $value : 'socks5h://' . $value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['socks5', 'socks5h'], true)
            || empty($parts['port']) || array_intersect(['path', 'query', 'fragment'], array_keys($parts))
            || (!$allowCredentials && (isset($parts['user']) || isset($parts['pass'])))) { return null; }
        $host = $parts['host'] ?? '';
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
            && !preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/iD', $host)) { return null; }
        $credentials = isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '';
        return 'socks5h://' . $credentials . $host . ':' . $parts['port'];
    }

    private function configProxy(): ?string
    {
        return self::normalizeProxy((string)($this->config['monitor_socks_proxy'] ?? ''), true);
    }

    private function selectedProxy(): ?string
    {
        $setting = $this->state['monitor_proxy'] ?? 'config';
        return match ($setting) {
            'direct' => null,
            'config' => $this->configProxy(),
            default => self::normalizeProxy($setting),
        };
    }

    private function applyProxy(): void
    {
        if ($this->api instanceof Network) { $this->api->setMonitorProxy($this->selectedProxy()); }
    }

    private function chooseProxy(string $setting, ?string $proxy, array $message): void
    {
        [$report, $passed] = $this->probeConnection($proxy);
        if ($passed || $setting === 'direct') {
            $this->state['monitor_proxy'] = $setting;
            $this->state['live']['blocked_until'] = 0;
            $this->applyProxy();
            $report .= "\nمسیر جدید برای API مانیتورینگ انتخاب شد.";
        } else {
            $report .= "\nپروکسی ذخیره نشد. هر دو API باید از مسیر جدید پاسخ معتبر بدهند.";
        }
        $this->showMenu('connection', $message, $report);
    }

    private function probeConnection(?string $proxy): array
    {
        // Use an independent budget and the same HTTP client as cron, without submitting live jobs.
        $api = $this->api;
        if ($api instanceof Network) {
            $api = new Network($this->config, 22);
            $api->setMonitorProxy($proxy);
        }
        $lines = [$proxy === null ? 'آزمون از هاست • مستقیم' : 'آزمون از هاست • SOCKS5'];
        $passed = true;
        foreach (['Status' => 'monitor', 'Live' => 'liveMeta'] as $name => $method) {
            try {
                $data = $api->$method();
                $issue = $name === 'Status' ? $this->statusIssue($data, time()) : $this->liveIssue($data);
                $lines[] = $name . ' • ' . ($issue ?? 'پاسخ معتبر');
                if ($name === 'Live' && $issue === null) {
                    $offline = $this->offlineWorkers($data);
                    if ($offline) { $lines[] = 'نودهای آماده‌نبودۀ Live: ' . implode(', ', $offline); }
                }
                $passed = $passed && $issue === null;
            } catch (Throwable $e) {
                $lines[] = $name . ' • ' . $this->safeFailure($e);
                $passed = false;
            }
        }
        return [implode("\n", $lines), $passed];
    }

    private function connectionScreen(): string
    {
        $url = parse_url($this->config['monitor_url']);
        $endpoint = ($url['host'] ?? 'نامشخص') . (isset($url['port']) ? ':' . $url['port'] : '');
        $text = "🔌 اتصال API مانیتورینگ\n\nمقصد {$endpoint}\nمسیر فعلی " . ($this->selectedProxy() === null ? 'مستقیم' : 'SOCKS5');
        foreach (['status' => 'Status', 'live' => 'Live'] as $key => $label) {
            $saved = $this->state['connection'][$key] ?? null;
            $text .= "\n{$label} • " . ($saved['detail'] ?? 'هنوز نتیجه‌ای ثبت نشده') .
                ($saved ? ' (' . max(0, time() - $saved['at']) . ' ثانیه قبل)' : '');
        }
        return $text;
    }

    private function safeFailure(Throwable $e): string
    {
        if ($e instanceof HttpFailure) {
            return match ($e->curlCode) {
                0 => "سرور پاسخ HTTP {$e->status} داد.",
                5 => 'نام پروکسی پیدا نشد (cURL 5).',
                6 => 'نام مقصد پیدا نشد (cURL 6).',
                7 => 'اتصال TCP برقرار نشد (cURL 7).',
                28 => 'مهلت اتصال یا دریافت پاسخ تمام شد (cURL 28).',
                35, 60 => "برقراری TLS ناموفق بود (cURL {$e->curlCode}).",
                97 => 'مذاکره با پروکسی SOCKS ناموفق بود (cURL 97).',
                default => "خطای شبکه (cURL {$e->curlCode}).",
            };
        }
        if ($e instanceof JsonException) { return 'پاسخ JSON معتبر نیست.'; }
        return match ($e->getMessage()) {
            'Network time budget exhausted.' => 'بودجهٔ درخواست شبکه در این اجرای ربات تمام شد.',
            'PHP cURL extension is required.' => 'افزونهٔ cURL روی PHP هاست فعال نیست.',
            default => 'پاسخ یا تنظیمات API قابل پردازش نیست.',
        };
    }

    private function statusIssue(array $data, int $now): ?string
    {
        foreach (['configs', 'workers', 'latest', 'sources'] as $key) {
            if (!is_array($data[$key] ?? null)) { return 'ساختار پاسخ Status معتبر نیست.'; }
        }
        if (!is_numeric($data['now'] ?? null)) { return 'زمان در پاسخ Status وجود ندارد.'; }
        if (abs($now - (int)$data['now']) > $this->config['max_sample_age']) {
            return 'زمان پاسخ Status با ساعت هاست اختلاف دارد.';
        }
        return null;
    }

    private function liveIssue(array $data,?array $checks=null): ?string
    {
        if (!is_array($data['workers'] ?? null) || !is_array($data['checks'] ?? null)
            || !is_numeric($data['limits']['per_hour'] ?? null) || (int)$data['limits']['per_hour'] < 1
            || !is_numeric($data['limits']['cooldown_s'] ?? null) || !is_numeric($data['used_last_hour'] ?? null)) {
            return 'ساختار پاسخ Live معتبر نیست.';
        }
        if (($data['limits']['max_rounds'] ?? 0) < 1 || array_diff($checks??$this->config['live_checks'], $data['checks'])) {
            return 'API لایو همهٔ تست‌های موردنیاز را پشتیبانی نمی‌کند.';
        }
        return null;
    }

    private function offlineWorkers(array $meta): array
    {
        $workers = array_column($meta['workers'], null, 'id');
        return array_values(array_filter($this->config['live_workers'], fn($id) => ($workers[$id]['online'] ?? false) !== true));
    }

    private function recordConnection(string $key, string $detail, bool $ok): void
    {
        $previous = $this->state['connection'][$key] ?? [];
        if (($previous['detail'] ?? '') !== $detail || ($previous['ok'] ?? null) !== $ok) {
            error_log("Monitor API {$key}: {$detail}");
            if ($ok) { unset($this->state['alerts'][$key === 'live' ? 'live-meta' : 'monitor']); }
        }
        $this->state['connection'][$key] = ['detail' => $detail, 'ok' => $ok, 'at' => time()];
    }

    private function connectionFailure(string $key, Throwable $e): string
    {
        $cause = $this->safeFailure($e);
        $this->recordConnection($key, $cause, false);
        return $cause;
    }
}
