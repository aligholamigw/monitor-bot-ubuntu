<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/app.php';
final class FakeAPI implements CdnDnsGateway
{
    public array $payload = [];
    public array $dns = [];
    public array $patches = [];
    public array $messages = [];
    public array $telegramResults = [];
    public bool $monitorFail = false;
    public bool $telegramFail = false;
    public string $patchMode = 'ok';
    public array $dnsFail = [];
    public array $liveRequests = [];
    public array $jobs = [];
    public string $liveMode = 'ok';
    public array $liveOverrides = [];
    public array $backupOverrides = [];
    public array $createRoutes = [];
    public array $pollRoutes = [];
    public bool $richUnsupported = false;
    public array $telegramFiles = [];
    public array $downloadedFiles = [];
    public int $liveNow = 0;
    public function liveMeta(bool $backup = false): array
    {
        return array_replace_recursive(['limits' => ['per_hour' => 60, 'cooldown_s' => 8, 'max_rounds' => 5],
            'used_last_hour' => count($this->liveRequests), 'checks' => ['upload', 'download', 'jitter'],
            'workers' => array_map(fn($id) => ['id' => $id, 'online' => true], ['mtn-mashhad', 'mci-thr', 'mkh-thr', 'mtn-asiatech', 'rightel']),
            'recent' => array_map(fn($j) => ['id' => $j['id'], 'source_kind' => 'link', 'source_label' => $j['_source']], array_values($this->jobs))], $backup ? $this->backupOverrides : $this->liveOverrides);
    }
    public function liveCreate(array $body, bool $backup = false): array
    {
        $this->createRoutes[] = $backup;
        if (!$backup && $this->liveMode === '429') { throw new HttpFailure(429, 120); }
        if ($this->liveMode === '400') { throw new HttpFailure(400); }
        $this->liveRequests[] = $body;
        $id = 'job-' . count($this->liveRequests);
        $tag = parse_url($body['source'], PHP_URL_FRAGMENT);
        $ip = parse_url($body['source'], PHP_URL_HOST);
        $results = [];
        foreach ($body['workers'] as $worker) {
            $checks = [];
            foreach (['connect', 'upload', 'download', 'jitter'] as $name) { $checks[] = ['name' => $name, 'status' => 'ok', 'value' => 100]; }
            $results[] = ['worker_id' => $worker, 'round' => 1, 'summary' => 'ok',
                'config' => ['name' => $tag, 'address' => $ip, 'protocol' => 'vless', 'port' => 2053], 'checks' => $checks];
        }
        $this->jobs[$id] = ['id' => $id, 'status' => 'done', 'created' => $this->liveNow ?: time(), 'rounds' => 1,
            'worker_ids' => $body['workers'], 'checks' => $body['checks'], 'workers_done' => count($body['workers']), 'workers_total' => count($body['workers']),
            'claims' => array_fill_keys($body['workers'], ['status' => 'done', 'count' => 1]), 'results' => $results, '_source' => $body['source']];
        if ($this->liveMode === 'lost-response') { throw new RuntimeException('timeout after creating'); }
        return ['job_id' => $id];
    }
    public function liveJob(string $id, bool $backup = false): array
    {
        $this->pollRoutes[] = $backup;
        return $this->jobs[$id];
    }
    public function monitor(): array { if ($this->monitorFail) { throw new RuntimeException('offline'); } return $this->payload; }
    public function records(string $domain): array { if (in_array($domain, $this->dnsFail, true)) { throw new RuntimeException('offline'); } return $this->dns[$domain]; }
    public function patch(string $id, string $ip): void
    {
        $this->patches[] = [$id, $ip];
        if ($this->patchMode === 'reject') { throw new RuntimeException('rejected'); }
        foreach ($this->dns as &$records) {
            foreach ($records as &$r) { if ($r['id'] === $id) { $r['content'] = $ip; } } unset($r);
        } unset($records);
        if ($this->patchMode === 'lost-response') { throw new RuntimeException('timeout after applying'); }
    }
    public array $cdnTypeChanges = [];
    public array $cdnEmergencyIps = ['4.2.2.2'];
    public function cdnDestinationIps(string $hostname): array { return $this->cdnEmergencyIps; }
    public function replaceCdnRecord(array $record,string $type,string $content): void
    {
        $this->cdnTypeChanges[]=[$record['id'],$type,$content];
        if ($this->patchMode==='reject') { throw new RuntimeException('rejected'); }
        foreach ($this->dns[$record['name']] as &$current) {
            if ($current['id']!==$record['id']) { continue; }
            $current['type']=$type;
            $current['content']=$type==='CNAME'?$content.'.':$content;
        }
        if ($this->patchMode==='lost-response') { throw new RuntimeException('timeout after applying'); }
    }
    public function telegramFile(string $id, int $maxBytes): string
    {
        $this->downloadedFiles[] = $id;
        $text = $this->telegramFiles[$id] ?? throw new RuntimeException('Telegram file not found');
        if (strlen($text) > $maxBytes) { throw new RuntimeException('Telegram file is too large'); }
        return $text;
    }
    public function telegram(string $method, array $data): array
    {
        if ($this->telegramFail) { throw new RuntimeException('offline'); }
        $this->messages[] = [$method, $data];
        if ($this->richUnsupported && isset($data['rich_message'])) { throw new HttpFailure(400); }
        return $this->telegramResults[$method] ?? ['ok' => true];
    }
}
$dirs = [];
register_shutdown_function(function() use (&$dirs): void {
    $tmp = realpath(sys_get_temp_dir());
    foreach ($dirs as $dir) {
        $real = realpath($dir);
        if (!$real || !str_starts_with($real, $tmp . DIRECTORY_SEPARATOR . 'monitor-bot-test-')) { continue; }
        foreach (glob($real . DIRECTORY_SEPARATOR . '*') as $file) { if (is_file($file)) { unlink($file); } }
        rmdir($real);
    }
});
function context(array $overrides = []): array
{
    global $dirs;
    $config = array_replace(require dirname(__DIR__) . '/config.example.php', [
        'initial_paused' => false, 'initial_dry_run' => false, 'admin_user_ids' => ['12345'], 'telegram_chat_id' => '12345',
        'require_live_preflight' => false], $overrides);
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monitor-bot-test-' . bin2hex(random_bytes(8));
    $dirs[] = $dir;
    $api = new FakeAPI();
    foreach ($config['domains'] as $i => $domain) {
        $api->dns[$domain] = [['id' => 'record-' . $i, 'name' => $domain, 'type' => 'A',
            'content' => $i === 0 ? '8.8.8.8' : '1.1.1.1', 'proxied' => false, 'ttl' => 120]];
    }
    $app = new App($config, new Store($dir), $api);
    foreach (['9.9.9.9', '208.67.222.222', '208.67.220.220', '8.8.4.4', '149.112.112.112', '1.0.0.1'] as $ip) {
        $app->state['pool'][$ip] = ['status' => 'available', 'added_at' => time()];
    }
    return [$app, $api, $config, $dir];
}

function liveContext(): array {
    return context(['live_template'=>'vless://test@cdn.example.org:2053?type=ws']);
}
function step(App $app,FakeAPI $api,int $now): void { $api->liveNow=$now; $app->liveStep($now); }
function check(bool $condition,string $message): void { if (!$condition) { throw new RuntimeException($message); } }
$tests=[];
require __DIR__.'/review.php';
require __DIR__.'/float-scan.php';
require __DIR__.'/cdn-emergency.php';
foreach ($tests as $name=>$test) {
    $test();
    echo "PASS $name\n";
}
