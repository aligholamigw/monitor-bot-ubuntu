<?php
declare(strict_types=1);

final class Diagnostics
{
    private const MAX_FILE_BYTES = 24 * 1024 * 1024;
    private const MAX_LINE_BYTES = 64 * 1024;

    private static function date(int $time): string
    {
        return (new DateTimeImmutable('@'.$time))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d');
    }

    private static function encode(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
    }

    // Only pass fields selected at the call site. Never pass a config, URL, raw API response or exception message.
    public static function write(array $config, string $event, array $data = []): void
    {
        if (!isset($config['fleet_key'])) { return; }
        $root = $config['data_dir'].'/diagnostics';
        $lock = $stream = null;
        try {
            if (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root)) {
                throw new RuntimeException('directory');
            }
            $lock = @fopen($root.'/write.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('lock'); }
            $now = microtime(true);
            $entry = ['time_utc'=>gmdate('Y-m-d\TH:i:s', (int)$now).sprintf('.%03dZ', (int)(($now-(int)$now)*1000)),
                'ts'=>$now, 'event'=>$event, 'pid'=>getmypid(), 'data'=>$data];
            $line = self::encode($entry);
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $entry['data'] = ['omitted'=>'entry size exceeded'];
                $line = self::encode($entry);
            }
            $path = $root.'/'.self::date((int)$now).'.jsonl';
            clearstatcache(true, $path);
            if (is_file($path) && filesize($path)+strlen($line)>self::MAX_FILE_BYTES) {
                if (!@rename($path, $path.'.1')) { throw new RuntimeException('rotate'); }
            }
            $stream = @fopen($path, 'ab');
            if (!$stream || fwrite($stream, $line)!==strlen($line) || !fflush($stream)) {
                throw new RuntimeException('write');
            }
            $cleanup = $root.'/cleanup';
            if (!is_file($cleanup) || filemtime($cleanup)<(int)$now-3600) {
                $cutoff = self::date((int)$now-6*86400);
                foreach (glob($root.'/*.jsonl*') ?: [] as $old) {
                    if (preg_match('/^(\d{4}-\d{2}-\d{2})\.jsonl(?:\.1)?$/D', basename($old), $m) && $m[1]<$cutoff) {
                        @unlink($old);
                    }
                }
                @touch($cleanup);
            }
        } catch (Throwable) {
            static $lastWarning = 0;
            if (time()-$lastWarning>=300) {
                $lastWarning = time();
                error_log('Monitor Bot diagnostics could not be written.');
            }
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            if (is_resource($lock)) { fclose($lock); }
        }
    }

    public static function error(Throwable $error): array
    {
        return ['type'=>get_class($error)] + ($error instanceof HttpFailure ? [
            'http'=>$error->status, 'curl'=>$error->curlCode, 'retry_after'=>$error->retryAfter
        ] : []);
    }

    // Read complete lines newest-first, including the rotated file. The writer stays unlocked while parsing.
    public static function recent(array $config,float $before,int $from,callable $project,int $limit=100): array
    {
        $rows=[];
        $scannedBytes=0;
        $last=null;
        $directory=$config['data_dir'].'/diagnostics';
        $files=self::snapshotFiles($directory,$from,(int)$before);
        try {
            foreach (array_reverse($files) as [$file,$size]) {
                foreach (self::reverseLines($file,$size) as $line) {
                    $entry=json_decode($line,true,24);
                    $at=$entry['ts']??null;
                    if ((is_int($at) || is_float($at)) && $at<$before) {
                        if ($at<$from) { return ['entries'=>$rows,'nextBefore'=>null]; }
                        $scannedBytes+=strlen($line)+1;
                        $last=(float)$at;
                        $row=$project($entry);
                        if ($row!==null) { $rows[]=$row; }
                        if (count($rows)>=$limit || $scannedBytes>=16*1024*1024) {
                            return ['entries'=>$rows,'nextBefore'=>$last];
                        }
                    }
                }
            }
        } finally {
            foreach ($files as [$file]) { fclose($file); }
        }
        return ['entries'=>$rows,'nextBefore'=>null];
    }

    private static function reverseLines($file,int $size): Generator
    {
        $tail='';
        $skipTail=true;
        for ($end=$size;$end>0;$end=$start) {
            $start=max(0,$end-32768);
            if (fseek($file,$start)!==0) { return; }
            $chunk=fread($file,$end-$start);
            if ($chunk===false || strlen($chunk)!==$end-$start) { return; }
            $lines=explode("\n",$chunk.$tail);
            $tail=array_shift($lines);
            // Skip a trailing partial line and avoid accumulating an oversized invalid row.
            if ($skipTail && $lines) {
                array_pop($lines);
                $skipTail=false;
            }
            foreach (array_reverse($lines) as $line) {
                if ($line!=='' && strlen($line)<=self::MAX_LINE_BYTES) { yield $line; }
            }
            if (strlen($tail)>self::MAX_LINE_BYTES) { $tail=str_repeat(' ',self::MAX_LINE_BYTES+1); }
        }
        if (!$skipTail && $tail!=='' && strlen($tail)<=self::MAX_LINE_BYTES) { yield $tail; }
    }

    private static function snapshotFiles(string $root,int $from,int $until): array
    {
        if (!is_file($root.'/write.lock')) { return []; }
        $files=[];
        $lock=@fopen($root.'/write.lock','rb');
        if (!$lock || !flock($lock,LOCK_SH)) {
            if (is_resource($lock)) { fclose($lock); }
            throw new FleetError('باز کردن فایل گزارش ممکن نیست.');
        }
        try {
            $dates=[self::date($from),self::date($until)];
            for ($t=$from+86400;$t<$until;$t+=86400) { $dates[]=self::date($t); }
            $dates=array_unique($dates);
            sort($dates);
            foreach ($dates as $date) {
                foreach (['.jsonl.1','.jsonl'] as $suffix) {
                    $path=$root.'/'.$date.$suffix;
                    if (is_file($path) && ($file=@fopen($path,'rb'))) {
                        $files[]=[$file,(int)fstat($file)['size']];
                    }
                }
            }
        } finally { fclose($lock); }
        return $files;
    }

    public static function download(array $config, array $context, int $hours=24): never
    {
        $now = time();
        ensureFleet($hours>=1 && $hours<=144,'بازهٔ گزارش باید بین ۱ تا ۱۴۴ ساعت باشد.');
        $from = $now-$hours*3600;
        $files=self::snapshotFiles($config['data_dir'].'/diagnostics',$from,$now);
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Content-Disposition: attachment; filename="monitor-diagnostics-'.gmdate('Ymd-His', $now).'Z.jsonl"');
        echo self::encode(['event'=>'export', 'format'=>1, 'from_utc'=>gmdate('c',$from),
            'until_utc'=>gmdate('c',$now), 'timezone'=>'Asia/Tehran', 'context'=>$context, 'files'=>count($files)]);
        $count = 0;
        foreach ($files as [$fd, $size]) {
            while (ftell($fd)<$size && ($line = fgets($fd, self::MAX_LINE_BYTES+1))!==false) {
                if (ftell($fd)>$size) { break; }
                $entry = json_decode($line, true);
                if (is_array($entry) && ($entry['ts']??0)>=$from && $entry['ts']<$now+1) {
                    echo $line;
                    $count++;
                }
            }
            fclose($fd);
        }
        echo self::encode(['event'=>'export_end','entries'=>$count]);
        exit;
    }
}
