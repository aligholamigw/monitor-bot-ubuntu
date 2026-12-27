<?php
declare(strict_types=1);

final class FleetCatalog
{
    public function __construct(private FleetStore $db) {}

    public static function parse(string $body,string $panel): array
    {
        $body=trim($body);
        if (!str_contains($body,'vless://')) {
            $body=base64_decode(strtr($body,'-_','+/'),true) ?: '';
        }
        $entries=[];
        foreach (preg_split('/\r\n|\n|\r/',$body) as $line) {
            $line=trim($line);
            if (strlen($line)>16384 || !preg_match('~^vless://[^@\s]+@([a-zA-Z0-9.-]+):(\d{1,5})(\?[^#\s]*)?(?:#(.*))?$~D',$line,$m)) { continue; }
            $host=strtolower(rtrim($m[1],'.')); $port=(int)$m[2];
            if (!$port || $port>65535 || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) { continue; }
            $name=trim(preg_replace('/[\x00-\x1f\x7f]/',' ',rawurldecode($m[4]??'')));
            if (strlen($name)>300 || !preg_match('//u',$name)) { $name=''; }
            $source=explode('#',$line,2)[0];
            if (!str_contains($source,'?')) { $source.='?'; }
            $id=substr(hash('sha256',"$panel\n$host\n$port\n$name"),0,24);
            if (isset($entries[$id]) && $entries[$id]['source']!==$source) {
                $id=substr(hash('sha256',$id.$source),0,24);
                $name.=' · '.substr($id,0,4);
            }
            $entries[$id]=compact('id','panel','host','port','name','source');
            ensureFleet(count($entries)<=500,'تعداد کانفیگ‌ها بیشتر از ۵۰۰ است.');
        }
        ensureFleet((bool)$entries,'کانفیگ VLESS معتبری دریافت نشد. داده‌های قبلی حفظ شدند.');
        return $entries;
    }

    public function read(string $panel): array
    {
        try {
            $raw=$this->db->get('subscription:'.$panel,null);
            if ($raw===null || $raw===false || $raw==='') { return ['entries'=>[],'at'=>0]; }
            ensureFleet(is_string($raw),'قالب ذخیره‌شدهٔ اشتراک معتبر نیست.');
            $sub=$this->db->openSecret($raw);
            ensureFleet(is_array($sub['entries']??null),'فهرست اشتراک معتبر نیست.');
            return $sub+['at'=>0];
        } catch (Throwable $error) {
            Diagnostics::write($this->db->base,'subscription.read_error',['panel'=>$panel]+Diagnostics::error($error));
            return ['entries'=>[],'at'=>0,'error'=>'اشتراک ذخیره‌شده خوانده نشد. لینک همین پنل را دوباره وارد کنید.'];
        }
    }

    public function refresh(string $panel,string $url): void
    {
        ensureFleet(in_array($panel,['p1','p2'],true),'پنل معتبر نیست.');
        $url=trim($url)?:($this->read($panel)['url']??'');
        $uri=parse_url($url);
        ensureFleet(strlen($url)<=4096 && ($uri['scheme']??'')==='https' && ($uri['port']??443)>0
            && !isset($uri['user']) && !isset($uri['fragment']) && filter_var($url,FILTER_VALIDATE_URL)
            && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/iD',$uri['host']??'')
            && filter_var($uri['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME),'لینک HTTPS اشتراک را وارد کنید.');
        $host=$uri['host'];
        $port=$uri['port']??443;
        $ip=gethostbyname($host);
        ensureFleet(App::publicIPv4($ip),'آدرس عمومی اشتراک پیدا نشد.');
        $ch=curl_init($url); $body='';
        curl_setopt_array($ch,[CURLOPT_RESOLVE=>["$host:$port:$ip"],CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_USERAGENT=>'v2rayNG/1.9.7',CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$body) {
                if (strlen($body)+strlen($part)>2097152) { return 0; }
                $body.=$part; return strlen($part);
            }]);
        $success=curl_exec($ch);
        $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        if ($success===false) { throw new FleetError('اتصال HTTPS اشتراک برقرار نشد (cURL '.curl_errno($ch).').'); }
        ensureFleet($http===200,'سرویس اشتراک پاسخ HTTP '.$http.' داد. لینک و اعتبار حساب را بررسی کنید.');
        $entries=self::parse($body,$panel);
        $this->db->locked(fn()=>$this->db->set('subscription:'.$panel,$this->db->seal(compact('url','entries')+['at'=>time()])));
    }

    public function view(): array
    {
        $subscriptions=$entries=[];
        foreach (['p1','p2'] as $p) {
            $sub=$this->read($p);
            $subscriptions[$p]=['at'=>$sub['at'],'count'=>count($sub['entries']),'error'=>$sub['error']??''];
            $feed=$this->db->get('feed:'.$p)['data']??[];
            $active=self::activeRows(is_array($feed)?$feed:[]);
            foreach ($sub['entries'] as $item) {
                if (!is_array($item) || !is_string($item['id']??null) || !is_string($item['host']??null)
                    || !is_int($item['port']??null)) { continue; }
                $entries[]=['id'=>$item['id'],'panel'=>$p,'host'=>$item['host'],'port'=>$item['port'],
                    'name'=>is_string($item['name']??null)?$item['name']:'',
                    'monitor'=>$active[$item['host'].':'.$item['port']]??[]];
            }
        }
        return compact('subscriptions','entries');
    }

    public static function activeRows(array $feed): array
    {
        $enabled=[];
        foreach ((array)($feed['sources']??[]) as $source) {
            if (is_array($source) && (is_int($source['id']??null) || is_string($source['id']??null)) && !empty($source['enabled'])) {
                $enabled[$source['id']]=true;
            }
        }
        $rows=[];
        foreach ((array)($feed['configs']??[]) as $row) {
            if (!is_array($row) || empty($row['enabled']) || !is_string($row['address']??null)
                || !is_numeric($row['port']??null) || (!is_int($row['source_id']??null) && !is_string($row['source_id']??null))
                || !isset($enabled[$row['source_id']])) { continue; }
            $key=strtolower(rtrim($row['address'],'.')).':'.(int)$row['port'];
            $rows[$key][]=['name'=>is_string($row['name']??null)?$row['name']:'',
                'ip'=>is_string($row['entry_ip']??null)?$row['entry_ip']:''];
        }
        return $rows;
    }

    public static function reviewLinks(FleetStore $db): array
    {
        $direct=$db->get('float-profiles');
        $links=array_filter($db->get('links'),static fn($l)=>!isset($direct[$l['node']??'']));
        foreach ($direct as $id=>$profile) { $links['fleet:'.$id]=$profile; }
        return $links;
    }

    public function profile(string $id,array $input): void
    {
        $db=$this->db;
        $db->locked(function() use ($db,$id,$input) {
            $node=$db->settings()['nodes'][$id]??null;
            ensureFleet($node && $node['serverId']>0 && $node['hostKey']!=='','ابتدا مقصد هتزنر و SSH را در پنل پایش سرور تکمیل کنید.');
            $ref=(string)($input['entry']??'');
            $policy=$input['policy']??'off';
            ensureFleet(in_array($policy,['off','audit','release','delete'],true),'سیاست بازیابی نامعتبر است.');
            $catalog=array_column($this->view()['entries'],null,'id');
            $entry=$catalog[$ref]??null;
            ensureFleet($ref==='' || ($entry && in_array($entry['panel'].':'.$entry['host'],$node['hosts'],true)),
                'کانفیگی از دامنه‌های ثبت‌شدهٔ همین سرور انتخاب کنید.');
            ensureFleet($policy==='off' || ($entry && $node['mode']==='live' && ($input['confirm']??false)===true),
                'کانفیگ، حالت واقعی و تأیید سیاست تست لازم است.');
            ensureFleet(!in_array($policy,['release','delete'],true) || $node['user']==='root','پاکسازی شناور به SSH کاربر root نیاز دارد.');
            $profiles=$db->get('float-profiles');
            $profiles[$id]=['node'=>$id,'entry'=>$ref,'policy'=>$policy,'sid'=>$node['serverId'],
                'dns'=>$node['dns'],'hostPin'=>hash('sha256',$node['hostKey'])];
            $db->set('float-profiles',$profiles);
            $db->event($node['name'],'float-profile','تنظیم کانفیگ و سیاست بازآزمایی شناور ثبت شد • '.$policy,false);
        });
    }

    public function profiles(?array $entries=null): array
    {
        $links=self::reviewLinks($this->db);
        if (!$links) { return []; }
        $catalog=array_column($entries??$this->view()['entries'],null,'id');
        $profiles=[];
        foreach ($links as $link) {
            if (empty($link['node'])) { continue; }
            $match=$catalog[$link['entry']]??null;
            $profiles[$link['node']]=['entry'=>$link['entry'],'policy'=>$link['policy'],
                'label'=>$match ? ($match['name']?:$match['host']).' · '.$match['host'].':'.$match['port'] : ''];
        }
        return $profiles;
    }

    public function bind(array $host,array $d): void
    {
        $db=$this->db;
        $db->locked(function() use ($host,$d,$db) {
            $cfg=$db->settings(); $node=(string)($d['node']??'');
            $n=$cfg['nodes'][$node]??null;
            $ref=(string)($d['entry']??''); $policy=$d['policy']??'off';
            ensureFleet(in_array($policy,['off','audit','release','delete'],true),'سیاست بازیابی نامعتبر است.');
            $entry=null;
            if ($ref!=='') {
                foreach (['p1','p2'] as $p) {
                    $entry=$this->read($p)['entries'][$ref]??null;
                    if ($entry) { break; }
                }
                ensureFleet((bool)$entry,'اشتراک به‌روز شده است. دوباره انتخاب کنید.');
            }
            $link=['node'=>$node,'entry'=>$ref,'policy'=>$policy];
            if ($node!=='') {
                ensureFleet($n && $n['serverId']>0 && $n['hostKey']===$host['host_key'],'اثر انگشت مقصد با سرور پایش برابر نیست.');
                $inv=$db->get('inventory');
                $server=array_column($inv['servers']??[],null,'id')[$n['serverId']]??null;
                ensureFleet($server && $server['ip']===$host['ip'] && $server['name']===$n['name'],
                    'IP اصلی هتزنر و نام مقصد را بررسی و مخزن را بازخوانی کنید.');
                ensureFleet(!$entry || in_array($entry['panel'].':'.$entry['host'],$n['hosts'],true),'کانفیگ متعلق به این پایش نیست.');
                ensureFleet($policy==='off' || $n['mode']==='live','برای تست خودکار، حالت پایش سرور باید واقعی باشد.');
                ensureFleet(!in_array($policy,['release','delete'],true) || $n['user']==='root','پاکسازی شناور به دسترسی root در پایش سرور نیاز دارد.');
                $link+=['sid'=>$n['serverId'],'dns'=>$n['dns'],'hostPin'=>hash('sha256',$host['host_key'])];
                foreach ($db->get('links') as $other=>$l) {
                    ensureFleet($other===$host['id'] || $l['node']!==$node,'این پایش به کارت دیگری متصل است.');
                }
            }
            ensureFleet($policy==='off' || ($n && $entry && ($d['confirm']??false)===true),'پیوند و تأیید سیاست بازیابی لازم است.');
            ensureFleet((bool)$db->sql('SELECT 1 FROM inventory_hosts WHERE id=?',[$host['id']])->fetchColumn(),'کارت سرور دیگر در دسترس نیست.');
            $links=$db->get('links');
            $links[$host['id']]=$link;
            $db->set('links',$links);
            $db->event($host['name'],'link','پیوند پایش و سیاست شناور ثبت شد • '.$policy,false);
        });
    }
}
