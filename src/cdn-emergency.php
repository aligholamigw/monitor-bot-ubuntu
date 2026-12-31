<?php
declare(strict_types=1);

trait CdnEmergency
{
    private static function dnsHost(string $host): string
    {
        return strtolower(rtrim(trim($host),'.'));
    }

    public function configureCdnEmergency(string $domain,string $host): string
    {
        ensureFleet(in_array($domain,$this->config['domains'],true),'دامنهٔ CDN معتبر نیست.');
        $this->target($domain);
        $target=&$this->state['targets'][$domain];
        $host=self::dnsHost($host);
        if ($host!=='') {
            ensureFleet(strlen($host)<=253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)===1
                && !in_array($host,$this->config['domains'],true),'نام کامل یک دامنهٔ پشتیبان خارج از فهرست CDN را وارد کنید.');
        }
        if ($change=$target['emergency_change']??null) {
            ensureFleet(time()>=($target['emergency_probe_at']??0)+60,'یک دقیقه برای تطبیق درخواست DNS صبر کنید.');
            $record=$this->dns($domain);
            $this->observeCdnEmergency($domain,$record,time());
            ensureFleet($record['type']==='A' && $record['id']===$change['record_id'] && $record['content']===$change['old'],
                'تغییر دامنهٔ اضطراری تا تأیید وضعیت رکورد A ممکن نیست.');
            unset($target['emergency_change']);
        }
        ensureFleet(empty($target['emergency_active']),'تا بازگشت رکورد A، دامنهٔ اضطراری قابل تغییر نیست.');
        if ($host==='') {
            unset($target['emergency_host'],$target['emergency_probe_at']);
            return 'پشتیبان اضطراری غیرفعال شد.';
        }
        $target['emergency_host']=$host;
        unset($target['emergency_probe_at']);
        return 'دامنهٔ اضطراری ذخیره شد. هنگام قطعی تأییدشده و خالی بودن مخزن استفاده می‌شود.';
    }

    private static function matchesEmergencyRecord(array $record,array $journal): bool
    {
        return ($record['type']??null)==='CNAME' && isset($journal['record_id'],$journal['host'])
            && $record['id']===$journal['record_id'] && self::dnsHost($record['content']??'')===$journal['host'];
    }

    public function setCdnEmergencyIp(string $domain,string $host,string $ip): string
    {
        ensureFleet(in_array($domain,$this->config['domains'],true) && self::publicIPv4($ip),
            'دامنهٔ CDN و IPv4 عمومی معتبر وارد کنید.');
        ensureFleet(!$this->state['dry_run'] && $this->api instanceof CdnDnsGateway,
            'برای تغییر رکورد DNS حالت واقعی لازم است.');
        $target=&$this->state['targets'][$domain];
        $active=$target['emergency_active']??[];
        ensureFleet(!empty($active['host']) && $active['host']===$host,'وضعیت اضطراری تغییر کرده است. صفحه را تازه کنید.');
        $record=$this->dns($domain);
        ensureFleet(self::matchesEmergencyRecord($record,$active),'رکورد CNAME اضطراری در Cloudflare تأیید نشد.');
        $pending=$target['pending']??[];
        ensureFleet(empty($pending['attempts']) || (!empty($pending['manual_override']) && $ip===$pending['new']),
            'ابتدا وضعیت درخواست DNS قبلی را با «تلاش دوبارهٔ DNS» مشخص کنید.');
        foreach ($this->config['domains'] as $other) {
            if ($other===$domain) { continue; }
            $otherRecord=$this->dns($other);
            $otherState=$this->state['targets'][$other]??[];
            ensureFleet($otherRecord['content']!==$ip && ($otherState['pending']['new']??null)!==$ip
                && !in_array($ip,$otherState['emergency_active']['ips']??$otherState['emergency_change']['ips']??[],true),
                'این IP روی دامنهٔ دیگر CDN استفاده یا رزرو شده است.');
        }
        $samePending=($pending['new']??null)===$ip;
        ensureFleet(($samePending || !$this->poolIPProtected($ip)) && !in_array($ip,$active['ips']??[],true),
            'این IP در حال استفاده، رزرو یا تست است. یک IP آزاد انتخاب کنید.');
        $record=$this->dns($domain);
        ensureFleet(self::matchesEmergencyRecord($record,$active),'رکورد DNS در حین بررسی تغییر کرد. صفحه را تازه کنید.');
        $now=time();
        if (!$samePending && $pending) { $this->cancelUnsent($domain); }
        $this->state['pool'][$ip]['status']='reserved';
        $target['pending']=[
            'old'=>$active['host'],'new'=>$ip,'record_id'=>$record['id'],'from_emergency'=>true,'manual_override'=>true,
            'created_at'=>$now,'attempts'=>0,'reason'=>'بازگشت دستی از CNAME اضطراری',
        ];
        $this->save();
        $this->reconcile($domain,$record,$now,true,true);
        return empty($target['pending'])
            ? 'رکورد A در Cloudflare تأیید شد و حالت اضطراری پایان یافت.'
            : 'درخواست ثبت شد. تا تأیید Cloudflare، وضعیت DNS در حال تطبیق می‌ماند.';
    }

    private function observeCdnEmergency(string $domain,array $record,int $now): void
    {
        $target=&$this->state['targets'][$domain];
        $change=$target['emergency_change']??[];
        if (self::matchesEmergencyRecord($record,$change)) {
            $target['emergency_active']=$change+['at'=>$now];
            unset($target['emergency_change'],$target['check_now'],$target['manual_sample_after']);
            $target['current_ip']=null;
            $target['samples']=[];
            $target['awaiting_health']=false;
            $target['changed_at']=$now;
            $this->state['pool'][$change['old']]=['status'=>'retired','domain'=>$domain,'retired_at'=>$now];
            $this->cdnEvent($domain,'emergency-on','CNAME موقت به '.$change['host'].' تأیید شد.');
            $this->queue("🟠 پشتیبان اضطراری {$domain} فعال شد. پس از تست IP تازه، رکورد A بازگردانده می‌شود.");
            $this->save();
        } elseif ($record['type']==='A' && !empty($target['emergency_active']) && empty($target['pending'])) {
            unset($target['emergency_active']);
            $this->observeManualDnsChange($domain,$record,$now);
        }
    }

    private function activateCdnEmergency(string $domain,array $record,int $now): void
    {
        $target=&$this->state['targets'][$domain];
        if ($this->state['paused'] || $this->state['dry_run'] || !($this->api instanceof CdnDnsGateway)) { return; }
        $change=$target['emergency_change']??null;
        if ($change && ($record['id']!==$change['record_id'] || $record['content']!==$change['old'])) {
            $target['rotation_note']='رکورد در حین تغییر اضطراری عوض شده است. بررسی Cloudflare لازم است.';
            return;
        }
        if ($change && $change['attempts']>=3) {
            $target['rotation_note']='تغییر اضطراری تأیید نشد. وضعیت رکورد را در Cloudflare بررسی کنید.';
            return;
        }
        if ($now<($target['emergency_probe_at']??0)+60) { return; }
        $target['emergency_probe_at']=$now;
        $host=$change['host']??$target['emergency_host'];
        $ips=$this->api->cdnDestinationIps($host);
        if (!$ips || in_array($record['content'],$ips,true)) {
            $target['rotation_note']='دامنهٔ اضطراری باید به یک IPv4 عمومی متفاوت برسد.';
            return;
        }
        $change??=['host'=>$host,'old'=>$record['content'],'record_id'=>$record['id'],'attempts'=>0];
        $change['attempts']++;
        $change['ips']=$ips;
        $target['emergency_change']=$change;
        $target['rotation_note']='در انتظار تأیید CNAME اضطراری در Cloudflare.';
        $this->save();
        try {
            $this->api->replaceCdnRecord($record,'CNAME',$host);
            $this->observeCdnEmergency($domain,$this->dns($domain),$now);
        } catch (Throwable $error) {
            Diagnostics::write($this->config,'cdn.emergency_error',['domain'=>$domain]+Diagnostics::error($error));
            $this->alert('emergency-'.$domain,"⚠️ تغییر اضطراری {$domain} هنوز تأیید نشده است. وضعیت رکورد دوباره خوانده می‌شود.");
        }
    }

    private function restoreCdnEmergency(array $dns,int $now): void
    {
        if ($this->state['paused'] || $this->state['dry_run'] || !($this->api instanceof CdnDnsGateway)
            || count($dns)!==count($this->config['domains'])) { return; }
        foreach ($dns as $domain=>$record) {
            $target=&$this->state['targets'][$domain];
            $active=$target['emergency_active']??[];
            if (!self::matchesEmergencyRecord($record,$active)) { continue; }
            $target['rotation_note']='CNAME اضطراری فعال است. آماده شدن IP جایگزین بررسی می‌شود.';
            if (!empty($target['pending'])) {
                $target['pending']['eligible_until']=$now+60;
                $this->reconcile($domain,$record,$now);
                continue;
            }
            $candidate=$this->poolCandidate(array_column($dns,'content'));
            if ($candidate===null) { continue; }
            $this->state['pool'][$candidate]['status']='reserved';
            $target['pending']=[
                'old'=>$active['host'],'new'=>$candidate,'record_id'=>$record['id'],'from_emergency'=>true,
                'created_at'=>$now,'attempts'=>0,'reason'=>'بازگشت از CNAME اضطراری','eligible_until'=>$now+60,
            ];
            $this->save();
            $this->reconcile($domain,$record,$now);
        }
    }
}
