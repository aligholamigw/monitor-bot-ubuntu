<?php
declare(strict_types=1);

final class AutomationPause
{
    public function __construct(private string $dataDir) {}

    public function paused(): bool
    {
        $marker=$this->dataDir.'/automation-paused';
        clearstatcache(true,$marker);
        return is_dir($marker);
    }

    public function setPaused(bool $paused): void
    {
        $marker=$this->dataDir.'/automation-paused';
        if ($paused) { @mkdir($marker,0700); }
        else { @rmdir($marker); }
        if ($this->paused()!==$paused) { throw new FleetError('ذخیرهٔ وضعیت توقف عملیات خودکار ممکن نشد.'); }
    }

    private function lock()
    {
        $lock=fopen($this->dataDir.'/automation.lock','c');
        if (!$lock) { throw new RuntimeException('Cannot open automation lock.'); }
        return $lock;
    }

    public function status(): string
    {
        if (!$this->paused()) { return 'running'; }
        $lock=$this->lock();
        try {
            return flock($lock,LOCK_EX|LOCK_NB)?'paused':'stopping';
        } finally { fclose($lock); }
    }

    public function run(callable $operation): mixed
    {
        if ($this->paused()) { return null; }
        $lock=$this->lock();
        try {
            // Check again with the lease held so a pause can account for every admitted operation.
            if (!flock($lock,LOCK_SH) || $this->paused()) { return null; }
            return $operation();
        } finally { fclose($lock); }
    }
}
