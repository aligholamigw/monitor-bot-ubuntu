<?php
declare(strict_types=1);
require_once __DIR__.'/fleet-panel.php';

trait FleetBot {
    private function cdnEvent(string $domain,string $kind,string $message): void {
        if (!isset($this->config['fleet_key'])) { return; }
        try { (new FleetStore($this->config))->event($domain,$kind,$message,false); }
        catch (Throwable) { error_log('CDN event history unavailable'); }
    }
    public function panelCommand(string $cmd,string $value): string {
        if (in_array($cmd,['range-pause','range-resume','range-remove','range-restart'],true)) {
            $ranges=&$this->state['scan']['ranges'];
            foreach ($ranges as $i=>$r) {
                if ($this->scanRangeId($r)!==$value) { continue; }
                if ($cmd==='range-pause' || $cmd==='range-resume') {
                    $ranges[$i]['paused']=$cmd==='range-pause';
                    return 'وضعیت رنج به‌روز شد.';
                }
                ensureFleet(!$this->scanRangeRunning($r),'ابتدا رنج را متوقف کنید و منتظر پایان تست جاری بمانید.');
                array_splice($ranges,$i,1);
                if ($cmd==='range-restart') {
                    unset($r['stats'],$r['paused']);
                    $r['next']=$r['start'];
                    array_unshift($ranges,$r);
                    $this->state['scan']['paused']=false;
                    $this->state['scan']['completion_reported']=false;
                    return 'رنج به ابتدای صف رفت.';
                }
                if (!$this->scanRemaining()) { $this->state['scan']['paused']=true; }
                return 'رنج از صف حذف شد.';
            }
            throw new FleetError('رنج در فهرست نیست.');
        }
        if (in_array($cmd,['pause','resume','dryrun','live','threshold','retry','scanstop','scanresume','scan','remove'],true)) {
            return $this->executeCommand('/'.$cmd,[$value]);
        }
        if ($cmd==='check' && in_array($value,$this->config['domains'],true)) { return $this->requestCheck($value); }
        if ($cmd==='manual') {
            ensureFleet(in_array($value,['start','stop'],true),'فرمان صف تست معتبر نیست.');
            $this->setManualQueueRunning($value==='start');
            return $this->state['manual']['paused']?'صف متوقف یا خالی است.':'آزمایش فهرست شروع شد.';
        }
        if ($cmd==='manual-retest') {
            $previous=$this->state['pool'][$value]??[];
            ensureFleet(self::publicIPv4($value) && ($previous['status']??null)==='available' && !$this->poolIPProtected($value),
                'این IP در حال حاضر برای بازآزمایی آزاد نیست.');
            $this->queueManualIP($value);
            $this->state['pool'][$value]['previous']=$previous;
            $this->setManualQueueRunning(true);
            return 'بازآزمایی IP در صف ثبت شد.';
        }
        if (in_array($cmd,['add','manual-replace'],true)) {
            $ips=array_unique(preg_split('/[\s,،]+/u',$value,-1,PREG_SPLIT_NO_EMPTY));
            ensureFleet($ips && count($ips)<=1000 && !array_filter($ips,fn($ip)=>!self::publicIPv4($ip)),'حداکثر ۱۰۰۰ نشانی IPv4 عمومی وارد کنید.');
            if ($cmd==='manual-replace') {
                ensureFleet($this->state['manual']['paused'],'ابتدا صف تست دستی را متوقف کنید.');
                ensureFleet(($this->state['live']['active']['purpose']??null)!=='manual',
                    'صبر کنید تا تست دستی جاری به پایان برسد.');
                $pool=&$this->state['pool'];
                $eligible=array_filter($ips,fn($ip)=>!$this->poolIPProtected($ip)
                    && (!isset($pool[$ip]) || ($pool[$ip]['status']==='queued' && empty($pool[$ip]['previous']))));
                ensureFleet((bool)$eligible,'فهرست جدید هیچ IP آزاد برای تست ندارد. صف فعلی حفظ شد.');
                foreach ($this->manualIPs() as $ip) {
                    $previous=$pool[$ip]['previous']??[];
                    if (($previous['status']??null)==='available') { $pool[$ip]=$previous; }
                    else { unset($pool[$ip]); }
                }
                $this->state['manual']=['paused'=>true,'stats'=>[]];
            }
            $added=0;
            foreach ($ips as $ip) {
                if (isset($this->state['pool'][$ip]) || $this->poolIPProtected($ip)) { continue; }
                $this->queueManualIP($ip); $added++;
            }
            if ($this->manualIPs() && ($this->state['manual']['pause_reason']??null)!=='operator') {
                $this->setManualQueueRunning(true);
                if ($cmd==='manual-replace') { return 'صف قبلی پاک شد. '.$added.' نشانی در صف اسکن جدید قرار گرفت.'; }
                return $added.' نشانی تازه وارد صف شد. کارگر Live صف را بررسی می‌کند.';
            }
            return $added.' نشانی تازه وارد صف شد.'.($this->manualIPs()?' صف دستی متوقف است.':'');
        }
        throw new FleetError('فرمان معتبر نیست.');
    }
    private function fleetMenu(string $action,array $message): void {
        $db=new FleetStore($this->config);
        [, $page,$id,$revision]=array_pad(explode(':',$action),4,'');
        $c=$db->settings(); $rows=[];
        $modes=['paused'=>'متوقف','live'=>'خودکار','observe'=>'فقط گزارش'];
        $signals=['healthy'=>'🟢 وصل','pattern'=>'🔴 الگوی قطعی','outage'=>'🟠 قطع سراسری','missing'=>'⚪ داده ناقص','mixed'=>'🟡 ترکیبی','skew'=>'⚪ اختلاف زمان'];
        $signals+=['partial'=>'🟡 شواهد ناقص','outage_suspect'=>'🟠 بررسی قطعی مشترک','degraded'=>'🟠 اختلال گسترده'];
        $text="🖥 پایش سرورها\n";
        if (in_array($page,['pause','observe','resume'],true)) {
            try {
                (new FleetPanel($db))->run($page,['id'=>$id,'revision'=>$page==='resume'?(int)$revision:$c['revision']]);
                $c=$db->settings(); $text.="تنظیمات اعمال شد.\n";
            } catch (Throwable $e) { $text.=FleetEngine::error($e)."\n"; }
        }
        if ($page==='report') {
            $r=$db->report(7);
            $text="📈 هفت روز اخیر • تهران\nقطعی احتمالی ".array_sum($r['hourly']).' • تعویض '.array_sum(array_column($r['daily'],1))
                ."\n".($r['peak']===null?'تاریخچه برای برآورد کافی نیست.':'ساعت پرتکرار '.$r['peak'])."\n";
            foreach(array_slice($r['events'],0,10) as $e) {
                $text.="\n".gmdate('m/d H:i',$e['at']+12600).' • '.$e['node']."\n".$e['msg']."\n";
            }
        } elseif ($page==='stock') {
            $inv=$db->get('inventory');
            $list=FleetEngine::pool($inv,$c['prefix'],$db->get('used'),FleetFloatScan::quality($db,$inv));
            $text='📦 مخزن شناور • '.count($list).' آزاد'.(!isset($inv['at'])||time()-$inv['at']>600?' • نیاز به تازه‌سازی':'');
            foreach(array_slice($list,0,25) as $f) { $text.="\n".$f['name'].' • '.$f['ip']; }
        } else {
            if (!$c['nodes']) { $text.="\nابتدا سرورها را در پنل وب تعریف کنید."; }
            if (time()-$db->get('beat',0)>90) { $text.="\n⚠️ آخرین داده ممکن است قدیمی باشد.\n"; }
            foreach ($c['nodes'] as $key=>$n) {
                if ($id!=='' && $key!==$id) { continue; }
                $s=$db->get('state:'.$key);
                $text.="\n".$n['name'].' • '.$modes[$n['mode']]."\n".($signals[$s['signal']??'']??'در انتظار')." • ".($s['streak']??0).'/'.$n['threshold']."\n";
                if (isset($s['edge'])) { $text.=$s['edge']['mbps'].' Mbps • مبنا '.$s['edge']['base']."\n"; }
                if (!empty($s['error'])) { $text.='⚠️ '.$s['error']."\n"; }
                if ($id!=='') {
                    if (isset($s['ipCheck'])) {
                        $text.=gmdate('m/d H:i',$s['ipCheck']['at']+12600).' • '.($s['ipCheck']['added']?'شناور بازیابی شد':'شناور روی کارت شبکه بود')."\n";
                    }
                    $text.=$n['dns']."\n".($s['ip']??'—')."\nهمراه اول، مخابرات، رایتل، مشهد، آسیاتک\n";
                    foreach($s['rows']??[] as $r) {
                        $text.=$r['host']."\n".implode('',array_map(fn($x)=>['red'=>'🔴','ok'=>'🟢','weak'=>'🟡','missing'=>'⚪'][$x],$r['values']))."\n";
                    }
                    $rows[]=[['⏸ توقف عملیات','fleet:pause:'.$key],['👁 فقط گزارش','fleet:observe:'.$key]];
                    if (!empty($n['resumeLive']) && $n['mode']==='paused') {
                        if ($page==='confirm') {
                            $text.="ادامه، تعویض واقعی و ریلود خودکار تنظیم‌شده را پس از دریافت داده‌های تازه فعال می‌کند.\n";
                            $rows[]=[['تأیید ادامهٔ واقعی','fleet:resume:'.$key.':'.$c['revision'],'danger']];
                        } else { $rows[]=[['▶️ ادامهٔ خودکار','fleet:confirm:'.$key]]; }
                    }
                    $rows[]=[['تازه‌سازی','fleet:node:'.$key]];
                } else { $rows[]=[['مدیریت • '.$n['name'],'fleet:node:'.$key]]; }
            }
        }
        $rows[]=[['📦 شناورها','fleet:stock'],['📈 گزارش‌ها','fleet:report']];
        $rows[]=[['🖥 سرورها','fleet:list'],['🏠 کنترل CDN','home']];
        $this->screen($text,$rows,$message);
    }
}
