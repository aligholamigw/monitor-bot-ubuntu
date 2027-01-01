'use strict';
const $ = (s) => document.querySelector(s),
  esc = (x) =>
    String(x ?? '').replace(
      /[&<>"']/g,
      (s) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[s],
    );
const numberFormat=new Intl.NumberFormat('fa-IR',{maximumFractionDigits:1});
const timeFormat=[false,true].map(day=>new Intl.DateTimeFormat('fa-IR',{
  timeZone:'Asia/Tehran', ...(day?{month:'short',day:'numeric'}:{}), hour:'2-digit',minute:'2-digit',
}));
const ltr = (x) => '<bdi dir="ltr">' + esc(x ?? '—') + '</bdi>',
  num = (x) => numberFormat.format(Number(x));
const date=(ts,day=true)=>ts && Number.isFinite(Number(ts))?timeFormat[day?1:0].format(ts*1000):'—';
const pages = {
  servers: 'پایش سرورها',
  hosts: 'سرورها',
  switches: 'سوئیچ سرورها',
  cdn: 'مانیتورینگ CDN',
  stock: 'مخزن شناور',
  reports: 'گزارش‌ها',
  settings: 'تنظیمات',
};
const paths = {
  servers: 'M3 5h18v6H3z M3 15h18v6H3z M6 8h2 M6 18h2',
  hosts: 'M4 4h16v12H4z M8 20h8 M12 16v4 M8 8h2 M12 8h4',
  switches: 'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4',
  cdn: 'M5 17a4 4 0 0 1 1-8 6 6 0 0 1 12 1 4 4 0 0 1 0 8H6z',
  stock: 'M3 7l9-5 9 5v10l-9 5-9-5z M3 7l9 5 9-5 M12 12v10',
  reports: 'M4 20V10M11 20V4M18 20v-7',
  settings: 'M3 7h5m4 0h9M3 17h10m4 0h4M8 5h4v4H8z M13 15h4v4h-4z',
  signal: 'M2 12h5l3-8 5 16 3-8h4',
};
const icon = (k) => '<svg aria-hidden="true" viewBox="0 0 24 24"><path d="' + paths[k] + '"/></svg>';
const btn = (name, op, id = '', cls = '') =>
  `<button type="button" class="${cls}" data-do="${op}" data-id="${esc(id)}">${esc(name)}</button>`;
const tag = (s, t = '') => `<span class="tag ${t}">${esc(s)}</span>`;
const card = (name, body, actions = '') =>
  `<section class="panel" tabindex="-1"><div class="bar"><h2>${name}</h2><div class="row">${actions}</div></div>${body}</section>`;
const stat = (label, value, hint, ico) =>
  `<div class="stat">${icon(ico)}<span>${label}</span><strong>${value}</strong><small>${hint}</small></div>`;
const table = (heads, rows) =>
  '<div class="scroll"><table class="' +
  (heads.length >= 5 ? 'compact' : '') +
  '"><thead><tr>' +
  heads.map((x) => '<th>' + x + '</th>').join('') +
  '</tr></thead><tbody>' +
  rows
    .map(
      (row) =>
        '<tr>' +
        row.map((x, i) => '<td data-label="' + heads[i] + '"><div>' + x + '</div></td>').join('') +
        '</tr>',
    )
    .join('') +
  '</tbody></table></div>';
const workers = ['MCI-THR', 'MKH-THR', 'RIGHTEL', 'MTN-Mashhad', 'MTN-ASIATECH'];
const dots = (vals) =>
  '<div class="dots">' +
  workers
    .map(
      (w, i) =>
        `<span class="dot ${esc(vals[i])}" title="${w} • ${esc(vals[i] || '—')}" aria-label="${w} ${esc(vals[i] || '—')}"></span>`,
    )
    .join('') +
  '</div>';
const signals = {
  healthy: ['سالم', 'good'],
  pattern: ['الگوی قطعی', 'bad'],
  outage: ['قطعی کامل', 'warn'],
  outage_suspect: ['بررسی قطعی مشترک', 'warn'],
  degraded: ['اختلال گسترده', 'warn'],
  partial: ['شواهد ناقص فیلترینگ', 'warn'],
  mixed: ['ترکیبی', 'warn'],
  missing: ['داده ناقص', ''],
  skew: ['اختلاف زمان', ''],
};
const modes = { observe: 'فقط گزارش', live: 'خودکار', paused: 'متوقف' };
const phases = {
  edge_unavailable: 'پنل HAProxy پاسخگو نیست',
  watch: 'پایش ترافیک',
  wait: 'انتظار بازیابی',
  recovered: 'بازیابی ترافیک',
  persistent: 'افت ماندگار',
  failed: 'ریلود تأیید نشد',
  stale: 'ترافیک قدیمی',
  direct: 'پایش مستقیم',
  reload: 'افت ترافیک',
};
let csrf = '',
  data,
  cfg,
  page = 'servers',
  days = 14,
  filter = '',
  busy = false,
  noticeTimer,
  seq = 0,
  detail = '',
  editRevision,
  domainDraft = null,
  stockRequest = 0;
const modal = $('#dialog');
function toast(text, error = false) {
  const el = $('#toast');
  el.textContent = text;
  el.hidden = false;
  el.className = error ? 'error' : '';
  if (modal.open) $('#modal').append(el);
  else document.body.append(el);
  clearTimeout(noticeTimer);
  noticeTimer = setTimeout(() => (el.hidden = true), 5200);
}
function gate() {
  stopHostReads();
  stopFleetTraffic();
  csrf = '';
  modal.close();
  $('#gate').hidden = false;
  $('#shell').hidden = true;
  $('#login').reset();
  $('#login input').focus();
}
async function api(action, params = {}, signal) {
  const r = await fetch('/api', {
    method: 'POST',
    signal,
    headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf },
    body: JSON.stringify({ ...params, action }),
  });
  const d = await r.json();
  if (r.status === 401) {
    gate();
    if (action === 'session') return null;
  }
  if (!r.ok) throw Error(d.error || 'اتصال برقرار نشد');
  return d;
}
function plot(id) {
  const values = data.metrics.filter((r) => r.node === id);
  if (values.length < 2) return '<div class="empty">نمودار پس از دو نمونهٔ دقیقه‌ای نمایش داده می‌شود.</div>';
  const max = Math.max(1, ...values.flatMap((v) => [v.v, v.b])) * 1.08;
  const x = (p) => 100 * (p.t - values[0].t) / (values.at(-1).t - values[0].t);
  const chunks = [];
  for (const point of values) {
    if (!chunks.length || point.t - chunks.at(-1).at(-1).t > 120) chunks.push([]);
    chunks.at(-1).push(point);
  }
  const line = (chunk, key) => chunk.map((p, i) => (i ? 'L' : 'M') + x(p) + ',' + (98 - 94 * p[key] / max)).join(' ');
  const path = (key) => chunks.map((chunk) => line(chunk, key)).join(' ');
  const area = chunks.map((chunk) => line(chunk, 'v') + ' L' + x(chunk.at(-1)) + ',100 L' + x(chunk[0]) + ',100 Z').join(' ');
  return `<div class="chart"><svg class="plot" preserveAspectRatio="none" viewBox="0 0 100 100" role="img" aria-label="ترافیک و خط مبنا"><defs><linearGradient id="g${id}" x1="0" x2="0" y1="0" y2="1"><stop stop-color="#02ae90" stop-opacity=".24"/><stop offset="1" stop-color="#02ae90" stop-opacity="0"/></linearGradient></defs>
 ${[10, 35, 60, 85].map((y) => '<path d="M0 ' + y + 'h100" stroke="#e5edf0" vector-effect="non-scaling-stroke"/>').join('')}
 <path d="${area}" fill="url(#g${id})"/>
 <path d="${path('b')}" fill="none" stroke="#517bca" stroke-width="1.5" stroke-dasharray="5 4" vector-effect="non-scaling-stroke"/>
 <path d="${path('v')}" fill="none" stroke="#00997d" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/></svg><div class="axis"><span>${date(values[0].t, false)}</span><span>${date(values.at(-1).t, false)}</span></div></div>`;
}
function trafficReadings(edge, fresh) {
  const rate = (value) => fresh && typeof value === 'number' && Number.isFinite(value) ? num(value) : '—';
  const total = edge.total_mbs ?? (typeof edge.mbps === 'number' ? edge.mbps / 8 : null);
  const readings = [
    ['download', '↓', 'دانلود', edge.download_mbs],
    ['upload', '↑', 'آپلود', edge.upload_mbs],
    ['total', '∑', 'جمع', total],
  ];
  return '<div class="traffic-readings" aria-label="نرخ ترافیک از دید سرور">' +
    readings.map(([kind, symbol, label, value]) =>
      '<div class="traffic-reading ' + kind + '"><span class="reading-label"><i aria-hidden="true">' + symbol +
      '</i>' + label + '</span><strong>' + ltr(rate(value)) + '</strong></div>',
    ).join('') + '<small dir="ltr" class="traffic-unit">MB/s</small></div>';
}

function serverActions(id) {
  const job = data.jobs[id] || {};
  if (job.reboot) return tag('در انتظار بازگشت', 'warn');
  if (job.new) return tag('تعویض IP در جریان', 'warn');
  return '<button type="button" class="server-actions-icon" data-do="server-actions" data-id="' +
    esc(id) + '" aria-label="عملیات سرور" title="عملیات سرور">↻</button>';
}
function rotateFloatButton(id) {
  const node=cfg.nodes[id];
  const job=data.jobs[id]||{};
  return node?.mode==='live' && node.user==='root' && !job.new && !job.reboot
    ?btn('تعویض دستی IP','float-rotate-preview',id):'';
}
function rotationWatchLabel(watch) {
  return ({waiting:'پیگیری سلامت پس از تعویض',stabilizing:'در حال تأیید پایداری IP جدید',
    'after-restart':'بررسی سلامت بعد از ری‌استارت HAProxy',
    reboot:'بازیابی پس از ری‌بوت',expired:'سلامت بعد از تعویض تأیید نشد'})[watch?.stage]||'';
}
const events = (list) =>
  list.length
    ? list
        .map(
          (e) =>
            `<div class="entry"><small>${date(e.at)}</small><b>${ltr(e.node)}</b><div>${esc(e.msg)}</div></div>`,
        )
        .join('')
    : '<div class="empty">هنوز رخدادی در این بازه ثبت نشده است.</div>';
const entries = () => Object.entries(cfg.nodes);
const sig = (s) =>
  data.time - (s.at || 0) > 90 ? tag('بدون داده') : tag(...(signals[s.signal] || ['در انتظار']));
function freshAt(ts,age) {
  return Number.isFinite(ts) && ts>0 && ts<=data.time+30 && data.time-ts<=age;
}
function cdnSamples(target) {
  return workers.map(worker=>{
    const sample=target.samples?.[worker.toLowerCase()];
    const state=freshAt(sample?.ts,data.cdn.maxAge||300)?sample.status:'stale';
    return {worker,state,ts:sample?.ts,count:sample?.count||0};
  });
}
function nodeIssue(id,n) {
  const s=data.states[id]||{};
  if (!freshAt(s.at,90)) return 'پایش قدیمی';
  if (data.jobs[id]?.reboot || s.await_monitor_after_reboot) return 'بازیابی سرور';
  if (s.domain_waiting || data.jobs[id]?.new) return 'تغییر IP';
  if (s.error || s.edge_error || s.floating_sync?.error || s.pasarguard?.phase) return 'نیاز به بررسی';
  if (s.signal!=='healthy') return signals[s.signal]?.[0]||'بدون نتیجه';
  if (n.edge && (s.low>0 || s.incident || !freshAt(s.edge?.at,45) || !Number.isFinite(s.edge?.mbps) || s.traffic_drop_active ||
      (s.phase && !['watch','recovered'].includes(s.phase)))) return phases[s.phase] && s.phase!=='watch'?phases[s.phase]:'بررسی ترافیک';
  if (!s.rows?.length || s.rows.some(r=>!r.ip || r.values?.length!==5 ||
      r.values.some(v=>v!=='ok') || workers.some(w=>!freshAt(r.sample_times?.[w.toLowerCase()],300)))) return 'پاسخ ناقص یا کند';
  return '';
}
function dashboardPulse(issues) {
  const cdn=data.cdn, domains=Object.entries(cdn.targets);
  const uncertain=domains.filter(([,t])=>!t.current_ip || cdnSamples(t).some(x=>x.state!=='ok'));
  const paused=entries().filter(([,n])=>n.mode==='paused').length;
  const sources=new Set(entries().flatMap(([,n])=>(n.hosts||[]).map(h=>h.split(':')[0])));
  if (cfg.hetzner) sources.add('hetzner');
  const sourceNames={hetzner:'هتزنر',p1:'پایش اول',p2:'پایش دوم'};
  const warnings=[
    automationStopped()?automationLabels[data.automation]:'',
    ...Array.from(sources).filter(k=>data.health?.[k]!=='متصل').map(k=>(sourceNames[k]||'اتصال')+' · دریافت ناموفق'),
    !freshAt(data.beat,90)?'پایش سرورها به‌روز نیست':'',
    ...issues.map(([name,reason])=>ltr(name)+' · '+esc(reason)),
    paused?num(paused)+' سرور متوقف':'',
    ...uncertain.map(([name,target])=>ltr(name)+(target.emergency?.active?' · CNAME اضطراری':' · بررسی شبکه')),
    !domains.length?'هنوز دامنه‌ای ثبت نشده':!freshAt(cdn.last_run,cdn.maxAge||300)?'دادهٔ CDN قدیمی است':'',
    cdn.paused?'تعویض CDN متوقف است':'',
  ].filter(Boolean);
  const title=warnings.length?'نیاز به بررسی':'دادا همه‌چی رواله، خیالت راحت، همه وصلن!';
  return '<section class="pulse-banner '+(warnings.length?'attention':'clear')+'"><span>'+icon('signal')+'</span><div><h2>'+title+'</h2>'+
    (warnings.length?'<div class="pulse-reasons">'+warnings.map(w=>'<span>'+w+'</span>').join('')+'</div>':
      '<small>واقعاً سگ تانل می‌زنه؟ 😄</small>')+'</div>'+
    '<div class="pulse-domain">'+btn('مشاهدهٔ CDN','cdn')+'<small>'+num(domains.length-uncertain.length)+' از '+num(domains.length)+' دامنه سالم</small></div></section>';
}
function servers() {
  const all = entries(),
    edges = all.filter(([id, n]) => n.edge);
  const newNode = btn('＋ افزودن سرور', 'node', '', 'primary');
  if (!all.length)
    return card(
      'راه‌اندازی پایش',
      '<p>پروفایل سرورها را وارد کنید یا اولین سرور را بسازید. تا فعال کردن حالت خودکار، فقط داده می‌خوانیم.</p><div class="actions">' +
        btn('ورود فایل تنظیمات', 'import', '', 'primary') +
        newNode +
        btn('تنظیم اتصال‌ها', 'settings') +
        '</div>',
    );
  const issues=all.map(([id,n])=>[n.name,nodeIssue(id,n)]).filter(([,reason])=>reason);
  const rotations=data.report.rotations||{};
  const rates=edges.map(([id])=>data.states[id]).filter(s=>!s.edge_error && s.phase!=='stale' &&
    freshAt(s.edge?.at,45) && Number.isFinite(s.edge.mbps)).map(s=>s.edge);
  const stats =
    stat(
      'سرورهای سالم',
      num(all.length-issues.length)+' از '+num(all.length),
      'آخرین بررسی پنج شبکه',
      'servers',
    ) +
    stat(
      'ترافیک کل',
      rates.length?num(rates.reduce((sum,e)=>sum+e.mbps/8,0)):'—',
      'مگابایت بر ثانیه'+(rates.length<edges.length?' · ناقص':' • HAProxy'),
      'signal',
    ) +
    stat(
      'شناور آزاد',
      data.inventory.at ? num(data.pool.length) : '—',
      data.inventory.at ? 'به‌روز شده در ' + date(data.inventory.at, false) : 'اتصال هتزنر لازم است',
      'stock',
    ) +
    '<div class="stat rotations"><span>تعویض امروز · تهران</span><div>'+
    '<div><strong>'+num(rotations.cdn||0)+'</strong><small>CDN</small></div>'+
    '<div><strong>'+num(rotations.floating||0)+'</strong><small>شناور</small></div></div></div>';
  const rows = all.map(([id, n]) => {
    const s = data.states[id];
    return [
      '<b>' + ltr(n.name) + '</b><small>' + ltr(n.dns) + '</small>',
      ltr(s.ip || '—'),
      sig(s) + '<small>' + esc(rotationWatchLabel(s.rotationWatch) || (s.error ? 'نیاز به بررسی' : phases[s.phase] || '')) + '</small>',
      ltr((s.streak || 0) + ' / ' + n.threshold),
      s.domain_waiting ? tag('در انتظار DNS','warn') : tag(modes[n.mode], n.mode === 'live' ? 'good' : ''),
      btn('جزئیات', 'detail', id) + ' ' + btn('تنظیمات', 'node', id) + rotateFloatButton(id) +
      (n.edge ? '' : ' ' + serverActions(id)),
    ];
  });
  const graphs = edges
    .map(([id, n]) => {
      const s = data.states[id],
        e = s.edge || {};
      const fresh = freshAt(e.at,45) && !s.edge_error && s.phase!=='stale';
      return card(
        ltr(n.name),
        trafficReadings(e, fresh) + plot(id) +
          '<div class="legend traffic-legend"><i class="pip alt"></i> خط مبنا ' +
          ltr(fresh ? num(e.base / 8) + ' MB/s' : '—') + ' • ' + (fresh ? num(e.connections) : '—') + ' اتصال</div>' +
          (s.error ? '<div class="alert">' + esc(s.error) + '</div>' : ''),
        tag(fresh ? 'زنده' : (e.at ? 'نمونه قدیمی' : 'بدون داده'), fresh ? 'good' : '') + rotateFloatButton(id) + serverActions(id),
      );
    })
    .join('');
  return (
    dashboardPulse(issues)+'<div class="stats">' +
    stats +
    '</div><div class="split">' +
    graphs +
    '</div>' +
    card(
      'وضعیت سرورها',
      table(['سرور و رکورد مرجع', 'آی‌پی ورودی', 'وضعیت شبکه', 'دور قرمز', 'عملیات', 'مدیریت'], rows),
      newNode,
    ) +
    card('آخرین رویدادها', events(data.report.events.slice(0, 4)), btn('همهٔ گزارش‌ها', 'reports'))
  );
}
function reviewBadge(ip) {
  const review=data.reviews?.[ip.id];
  if (!review) return '';
  const label={wait:'نوبت تست',recorded:'در صف بازآزمایی',retry:'تلاش بعدی',red:'در انتظار تست دوم',green:'سالم',blocked:'فیلتری تأیید شد',checking:'در حال تست لایو',hold:'نیازمند بررسی',cleanup:'پاکسازی',
    'direct-only':'تست خودکار به سرور مستقیم نیاز دارد',
    pending:review.operation==='delete'?'در انتظار تأیید حذف':'در انتظار لغو تخصیص'};
  const tone=review.stage==='green'?'good':review.stage==='hold'||review.stage==='blocked'?'bad':'warn';
  return tag(label[review.stage]||'بازآزمایی',tone)+(review.next?'<small>'+date(review.next)+'</small>':'');
}
let floatScanOffset=0;
const floatNetworks=[
  ['mtn-mashhad','MTN-Mashhad'],['mci-thr','MCI-THR'],['mkh-thr','MKH-THR'],
  ['mtn-asiatech','MTN-ASIATECH'],['rightel','RIGHTEL']
];
const floatNetworkStates={green:'سالم',yellow:'ضعیف',red:'قطع',unknown:'بدون نتیجهٔ معتبر'};
const floatChecks={upload:['↑','آپلود'],download:['↓','دانلود'],jitter:['≈','جیتر']};

function floatScanDots(networks,metric='') {
  return '<div class="scan-network-dots" dir="ltr" role="group" aria-label="'+esc(metric?'نتیجهٔ '+metric:'نتیجهٔ شبکه‌ها')+'">'+
    floatNetworks.map(([key,label])=>{
      const state=Object.hasOwn(floatNetworkStates,networks?.[key])?networks[key]:'unknown';
      const hint=label+' · '+(metric?metric+' · ':'')+(metric && state==='red'?'ناموفق':floatNetworkStates[state]);
      return '<span class="scan-network-dot '+state+'" role="img" aria-label="'+esc(hint)+'" title="'+esc(hint)+'"></span>';
    }).join('')+'</div>';
}

function floatCheckFields(selected) {
  return '<fieldset class="float-check-fields"><legend>آزمون‌های Live</legend>'+Object.entries(floatChecks).map(([key,[icon,label]])=>
    '<label><input type="checkbox" name="checks" value="'+key+'"'+(selected.includes(key)?' checked':'')+
    '><span aria-hidden="true">'+icon+'</span>'+label+'</label>').join('')+'</fieldset>';
}

function copyValue(value,kind='name') {
  if (!value) return '—';
  const text=esc(value);
  return '<button type="button" class="copy-value copy-'+kind+'" data-do="copy" data-id="'+text+'" title="کپی '+text+
    '" aria-label="کپی '+text+'"><bdi dir="ltr">'+text+'</bdi></button>';
}
function liveRate(proof,key) {
  const values=Object.values(proof?.metrics||{}).map(m=>m[key]).filter(v=>Number.isFinite(v) && v>0);
  const rate=proof?.meanKBps?.[key]??(values.length?values.reduce((a,b)=>a+b,0)/values.length:null);
  return rate>0?ltr(num(rate)+' KB/s'):'—';
}
function floatCheckRows(proof) {
  if (!proof?.probes) return '';
  return '<div class="float-check-results">'+Object.entries(floatChecks).filter(([key])=>proof.probes[key]).map(([key,[icon,label]])=>
    '<div><small>'+icon+' '+label+'</small>'+floatScanDots(proof.probes[key],label)+
    (key==='jitter'?'':'<small>'+liveRate(proof,key)+'</small>')+'</div>').join('')+'</div>';
}
function floatProofLabels(history=[],fallback,canCopy=true) {
  const keys=['upload','download'];
  const tests=keys.map(key=>history.find(test=>test.checks?.includes(key))||fallback);
  const separate=tests[0] && tests[1] && tests[0]!==tests[1];
  return '<span class="float-proof-labels">'+keys.map((key,index)=>{
    const [icon,label]=floatChecks[key], proof=tests[index];
    const states=Object.values(proof?.probes?.[key]||{});
    const green=states.filter(v=>v==='green').length;
    const tone=green===5?'pass':states.includes('red')?'fail':states.length?'partial':'';
    const hint=[label,proof?.nodeName,date(proof?.testedAt)].filter(Boolean).join(' · ');
    return '<span class="probe '+tone+'" title="'+esc(hint)+'"><span>'+icon+' '+label+
      (states.length?' <bdi dir="ltr">'+num(green)+' / ۵</bdi>':'')+'</span><b>'+liveRate(proof,key)+'</b>'+
      (separate?'<small>'+(canCopy?copyValue(proof.nodeName):ltr(proof.nodeName))+'</small>':'')+'</span>';
  }).join('')+'</span>';
}

function floatTestDialog(item) {
  const selected=['upload','download'];
  const nodes=item.nodes||[];
  const last=item.last;
  const direct=nodes.filter(n=>n.automatic!==false);
  const alternatives=last?.sid && direct.some(n=>n.sid!==last.sid);
  const modeChoices=item.assigned?[]:[['',direct.length?'انتخاب خودکار · سرورهای مستقیم':'انتخاب خودکار · در انتظار سرور مستقیم']];
  if (!item.assigned && alternatives) modeChoices.push(['alternate','یک سرور مستقیم دیگر']);
  const choices=Object.fromEntries(modeChoices.concat(nodes.map(n=>
    [n.id,n.name+(n.automatic===false && !item.assigned?' · فقط انتخاب دستی':'')+(n.sid===last?.sid?' · آخرین تست':'')])));
  const records=(item.history||[]).slice(0,4).map(test=>
    '<li><div><b>'+copyValue(test.nodeName)+'</b><small>'+
    (test.retiredAttempt?'نوبت '+num(test.retiredAttempt)+' · ':'')+date(test.testedAt)+'</small></div>'+
    (test.monitorNetworks?floatScanDots(test.monitorNetworks):'')+
    (floatCheckRows(test)||'<small>'+esc(test.detail||'جزئیات این تست موجود نیست.')+'</small>')+'</li>').join('');
  dialog('تست شناور '+ltr(item.ip),'<form class="host-form" id="float-test-form" data-fid="'+esc(item.fid)+'" data-ip="'+
    esc(item.ip)+'" data-assigned="'+(item.assigned?'yes':'no')+'">'+
    (item.assigned?'<p class="tip">تست روی همین سرور انجام می‌شود. در حالت بازگشت خودکار، IP اضافی با نتیجهٔ کاملاً سبز و پس از بررسی DNS به مخزن برمی‌گردد.</p>':'')+
    (!item.assigned && last?.nodeName?'<small>آخرین تست روی '+copyValue(last.nodeName)+' · '+date(last.testedAt)+'</small>':'')+
    '<label>سرور تست'+select('target',choices,item.assigned?nodes[0]?.id:'')+'</label>'+
    floatCheckFields(selected)+'<small>اتصال در هر تست بررسی می‌شود. هر درخواست یک دور اجرا می‌شود.</small>'+
    (!item.assigned && !direct.length?'<small>در حالت خودکار، درخواست تا آماده شدن سرور مستقیم سازگار در صف می‌ماند.</small>':'')+
    '<div class="actions"><button class="primary" '+(!item.assigned||nodes.length?'':'disabled')+'>ثبت تست</button>'+
    btn('بستن','close')+'</div></form>'+
    (records?'<h3>تست‌های اخیر</h3><ul class="float-test-log">'+records+'</ul>':''));
}

function floatRotateDialog(id,preview) {
  const choices=preview.choices||[];
  dialog('تعویض شناور '+ltr(cfg.nodes[id].name),'<form class="host-form" id="float-rotate-form" data-node="'+esc(id)+
    '" data-current="'+esc(preview.ip)+'"><p>شناور فعلی <strong>'+ltr(preview.ip)+'</strong></p>'+
    (choices.length?'<fieldset class="float-rotate-choices"><legend>شناور آزاد جایگزین</legend>'+choices.map((choice,index)=>
      '<label><input type="radio" name="fid" value="'+esc(choice.id)+'"'+(index===0?' checked':'')+' required>'+
      '<span><strong>'+ltr(choice.ip)+'</strong><small>'+esc(choice.name)+' · '+esc(choice.zone)+
      (index===0?' · اولویت مخزن':'')+'</small>'+floatProofLabels(choice.tests,choice.quality,false)+'</span></label>').join('')+'</fieldset>':
      '<p class="telemetry-warning">شناور آماده‌ای در منطقهٔ این سرور پیدا نشد.</p>')+
    (choices.length?'<small>DNS پس از تخصیص شناور انتخابی تغییر می‌کند. شناور قبلی برای بازآزمایی رزرو می‌شود.</small>':'')+
    '<div class="actions"><button class="primary" '+(choices.length?'':'disabled')+'>تأیید و تعویض</button>'+
    btn('انصراف','close')+'</div></form>');
}

function retiredCheckTimes(item) {
  if (!item?.retiredAt) return '';
  const second=item.retiredAttempt===2 && item.stage==='queued'?Math.max(item.retiredAt+7200,item.next||0):item.retiredAt+7200;
  return '<small>نوبت اول '+date(item.retiredAt+3600)+' · '+
    (item.retiredAttempt===2?'نوبت دوم ':'نوبت دوم در صورت نیاز ')+date(second)+'</small>';
}

function floatingVerificationCard(items) {
  const phases={queued:'در صف تست','origin-release':'در انتظار آزادسازی از سرور قبلی',
    'origin-cleanup':'پاک‌سازی روی سرور قبلی','unassigned-new':'منتظر تخصیص',assigning:'در حال تخصیص یا آماده‌سازی تست دوم',
    live:'در حال بررسی Live','attached-check':'آماده‌سازی تست روی سرور فعلی',detaching:'در حال آزادسازی',publishing:'بازگشت به مخزن',hold:'نیازمند بررسی',
    'verify-delete':'بررسی شرایط حذف','verify-delete-confirm':'در انتظار تأیید حذف'};
  if (!items.length) return '';
  return card('صف بررسی شناورها','<ul class="scan-ip-list">'+items.map(item=>
    '<li class="scan-ip current '+(item.stage==='live'?'testing':'')+'"><span class="scan-status-dot"></span><div><strong>'+
    ltr(item.ip)+'</strong><small>'+[item.originName?'مبدأ '+item.originName:'',item.nodeName?'تست روی '+item.nodeName:'',
      item.retiredAttempt?'بازآزمایی '+num(item.retiredAttempt):'',
      (item.checks||[]).map(key=>floatChecks[key]?.[1]).join('، ')]
      .filter(Boolean).map(esc).join(' · ')+'</small></div>'+tag(phases[item.stage]||item.stage,'warn')+
    (item.retiredAt?'<div class="scan-ip-time">'+retiredCheckTimes(item)+'</div>':'')+
    (item.stage==='queued' && item.next>data.time?'<small class="scan-ip-time">نزدیک‌ترین زمان بررسی '+date(item.next)+'</small>':'')+
    (item.monitorNetworks?'<div class="scan-network-row">'+floatScanDots(item.monitorNetworks)+'</div>':'')+
    (item.error?'<small class="scan-ip-time">'+esc(item.error)+'</small>':'')+
    (item.canCancel?'<div class="scan-network-row">'+btn('لغو از صف','float-pool-test-cancel',item.fid)+'</div>':'')+
    (item.stage==='hold'?'<div class="scan-network-row">'+btn('ادامهٔ بررسی','float-verification-resume',item.fid)+'</div>':'')+
    '</li>').join('')+'</ul>');
}

function floatScanCard() {
  const scan=data.floatScan||{};
  const run=scan.run||{};
  const active=Boolean(run.stage && run.stage!=='done');
  const showRun=active || run.awaitingReview || run.canContinue;
  const stage={ready:'آمادهٔ شروع',scanning:'اسکن فعال',creating:'در انتظار ساخت', 'unassigned-new':'آمادهٔ تخصیص',
    assigning:'تخصیص به سرور',live:'تست لایو در مانیتورینگ',detaching:'لغو تخصیص و پاک‌سازی',
    publishing:'انتقال به مخزن','batch-publish':'انتقال سالم‌ها به مخزن','batch-publishing':'تأیید نام در هتزنر',
    'batch-delete':'پاک‌سازی این دور','batch-deleting':'تأیید حذف در هتزنر',hold:'نیازمند بررسی',done:'پایان'};
  const reasons={goal:'هدف IP سالم تأمین شد.',capacity:'ظرفیت حساب پر شد. IPهای قرمز در قرنطینه باقی ماندند.',
    budget:'سقف ساخت رسید. IPهای تأییدنشده در قرنطینه ماندند.',stopped:'دور متوقف شد و نتیجه‌های آن ذخیره شد.',
    inconclusive:'نتیجهٔ تست مبهم شد. IPهای قرمز در قرنطینه باقی ماندند.',
    time:'ساخت جدید متوقف شد تا IPهای بررسی‌شده در مهلت دور جمع‌بندی شوند.',approved:'تأیید دستی انجام شد.',
    finalized:'تکمیل دستی دور و پاک‌سازی انجام شد.'};
  const counts=run.goal?num(run.green)+' از '+num(run.goal)+' سالم · '+num(run.red)+' قرمز · '+num(run.built)+' از '+num(run.budget)+' درخواست ساخت'+
    (run.review?' · '+num(run.review)+' منتظر تأیید':'')+
    (run.unknown?' · '+num(run.unknown)+' نامشخص':'')+(run.skipped?' · '+num(run.skipped)+' رد از سابقه':'')
    :num(run.done)+' از '+num(run.total)+' بررسی شد';
  const remaining=Math.max(0,(run.windowEnds||0)-data.time);
  const clock=run.windowEnds && active?'<span class="scan-clock '+(remaining<300?'soon':'')+'">'+
    (remaining?num(Math.floor(remaining/60))+' دقیقه و '+num(remaining%60)+' ثانیه تا پایان ساعت اول':'از ساعت اول گذشت')+'</span>':'';
  const statusName=run.stage==='done' && run.awaitingReview?'منتظر بررسی و پایان':
    run.stage==='done' && run.endReason==='stopped'?'متوقف':
    active && run.finishRequested && run.stage!=='hold'?'در حال تکمیل':
    active && run.stopRequested && run.stage!=='hold'?'در حال توقف':stage[run.stage]||run.stage;
  const status=run.stage && showRun?'<div class="scan-float-status"><div><strong>'+esc(run.nodeName)+' · '+ltr(run.loc)+'</strong>'+
    '<small>'+counts+'</small>'+(run.retestFiltered?'<small>بازآزمایی سابقهٔ فیلتر فعال است</small>':'')+'</div>'+
    '<div class="scan-state">'+tag(statusName,run.stage==='hold'?'bad':active||run.endReason==='stopped'?'warn':'good')+clock+'</div>'+
    '<progress max="'+(run.goal||run.total)+'" value="'+(run.goal?run.green:run.done)+'" aria-label="پیشرفت اسکن شناور"></progress>'+
    (run.endReason?'<small class="scan-float-finish">'+(run.endReason==='finalized' && active?'در حال انتقال سالم‌ها و پاک‌سازی':esc(reasons[run.endReason]))+
      ' · '+num(run.published)+' منتقل‌شده به مخزن · '+num(run.deleted)+' حذف‌شده</small>':'')+
    (run.error?'<small class="telemetry-warning">'+esc(run.error)+'</small>':'')+'</div>':
    '<p>'+(run.canContinue?'اسکن متوقف است و می‌توانی آن را ادامه بدهی.':'آمادهٔ شروع اسکن جدید')+'</p>';
  const results=showRun?(scan.results||[]):[];
  const routeLabels={primary:'مانیتورینگ اصلی',backup:'مانیتورینگ پشتیبان'};
  const current=(scan.current||[]).map(item=>{
    const badge=item.stage==='hold'?['نیازمند بررسی','bad']:item.answer?
      {green:['سالم · در حال آزادسازی','good'],red:['فیلتر · در حال آزادسازی','bad'],
        review:['نیازمند تأیید · در حال آزادسازی','warn'],retry:['نامشخص · در حال آزادسازی','warn']}[item.answer]:
      item.testPhase==='running'?['در حال تست','good']:item.testPhase==='submitting'?['در حال ارسال تست','warn']:
      [item.stage==='live'?'در صف Live':stage[item.stage]||'تست نشده','warn'];
    const routeName=routeLabels[item.testRoute];
    const metadata=[item.nodeName,item.createdAt?'ساخت '+date(item.createdAt,false):'',routeName].filter(Boolean).join(' · ');
    return '<li class="scan-ip current '+(item.testPhase==='running'?'testing':'')+'">'+
      '<span class="scan-status-dot"></span><div><strong>'+ltr(item.ip||'در حال دریافت IP')+'</strong>'+
      (metadata?'<small>'+esc(metadata)+'</small>':'')+'</div>'+tag(...badge)+
      (item.monitorNetworks?'<div class="scan-network-row">'+floatScanDots(item.monitorNetworks)+'</div>':'')+
      (item.error?'<small class="scan-ip-time telemetry-warning">'+esc(item.error)+'</small>':'')+'</li>';
  }).join('');
  const rows=(current||results.length)?'<ul class="scan-ip-list">'+current+results.map(r=>{
    const kind={green:r.manualApprovedAt?[r.pendingPublish?'تأیید دستی · در انتظار انتقال':'تأیید دستی · در مخزن',r.pendingPublish?'warn':'good']:
      r.pendingPublish?['سالم · در انتظار انتقال','warn']:['سالم · در مخزن','good'],
      red:r.skippedAt?[r.deletedAt?'رد از سابقه · حذف شد':'رد از سابقه · قرنطینه','bad']:
        r.deletedAt?['فیلتر · حذف شد','bad']:['فیلتر · قرنطینه','bad'],
      review:r.deletedAt?['نتیجهٔ ترکیبی · حذف شد','warn']:
        r.verification?['نتیجهٔ ترکیبی · قرنطینه','warn']:['آمادهٔ تأیید','warn'],
      retry:r.deletedAt?['تست نامشخص · حذف شد','warn']:['تست نامشخص','warn']}[r.answer];
    const actions=r.busy||r.request?'<small class="scan-request-label">'+(r.busy?'در حال بازآزمایی':
      {approve:'تأیید در صف',retest:'بازآزمایی در صف',delete:'در انتظار تأیید حذف'}[r.request])+'</small>':
      (r.canApprove?btn('تأیید و افزودن','float-scan-approve',r.fid,'primary'):'')+
      (r.canRetest && !(active && r.answer==='red')?btn('بررسی مجدد','float-scan-retest',r.fid):'');
    return '<li class="scan-ip '+esc(r.answer)+'"><span class="scan-status-dot"></span><div><strong>'+ltr(r.ip)+
      '</strong><small>'+copyValue(r.nodeName)+' · '+ltr(r.loc)+(routeLabels[r.testRoute]?' · '+routeLabels[r.testRoute]:'')+
      '</small></div><div class="scan-ip-result">'+tag(...kind)+
      '</div><div class="scan-network-row">'+(r.monitorNetworks?floatScanDots(r.monitorNetworks):'<small>رنگ مانیتورینگ برای این تست ثبت نشده</small>')+floatCheckRows(r)+(actions?'<div class="scan-ip-actions">'+actions+'</div>':'')+'</div>'+
      '<small class="scan-ip-time">'+(r.createdAt?'ساخت '+date(r.createdAt,false)+' · ':'')+
      (r.skippedAt?'تست تازه انجام نشد · نتیجهٔ قبلی '+date(r.priorTestedAt):'تست '+date(r.testedAt))+
      (r.deletedAt?' · حذف '+date(r.deletedAt,false):'')+(r.detail && r.answer!=='review'?'<br>'+esc(r.detail):'')+
      (r.requestError?'<br>'+esc(r.requestError):'')+'</small></li>';
  }).join('')+'</ul>':'';
  const quotas=Object.entries(scan.routes||{}).map(([key,q])=>{
    const label=key==='backup'?'مانیتورینگ پشتیبان':'مانیتورینگ اصلی';
    const room=Number.isInteger(q.scan_ceiling)?Math.max(0,q.scan_ceiling-q.observed_used):null;
    return '<span>'+label+' <b>'+num(q.observed_used)+' از '+num(q.capacity)+' مصرف</b>'+
      (room===null?'':'<small>'+num(room)+' نوبت آزاد برای اسکن</small>')+'</span>';
  }).join('');
  const navigation=showRun && scan.total>20?'<div class="row scan-float-nav">'+
    (scan.offset>0?btn('صفحهٔ قبل','float-scan-page',scan.offset-20):'')+
    '<small>'+num(scan.offset+1)+' تا '+num(scan.offset+results.length)+' از '+num(scan.total)+'</small>'+
    (scan.offset+results.length<scan.total?btn('صفحهٔ بعد','float-scan-page',scan.offset+20):'')+'</div>':'';
  const legend=results.length?'<div class="scan-network-legend"><span>ترتیب شبکه‌ها از چپ</span>'+
    '<ol dir="ltr">'+floatNetworks.map(([,label])=>'<li>'+label+'</li>').join('')+'</ol>'+
    '<div class="scan-network-key">'+Object.entries(floatNetworkStates).map(([state,label])=>
      '<span><i class="scan-network-dot '+state+'" aria-hidden="true"></i>'+esc(label)+'</span>').join('')+'</div></div>':'';
  const actions=(active && !run.endReason && !run.stopRequested && !run.finishRequested?btn('توقف','float-scan-stop'):'')+
    (run.canContinue?btn('ادامهٔ اسکن','float-scan-continue',run.batch,'primary'):'')+
    (run.canFinish?btn('پایان و پاک‌سازی','float-scan-finalize',run.batch,'danger'):'')+
    (run.canArchive && showRun?btn('بایگانی و اسکن جدید','float-scan-archive',run.batch,run.canContinue?'':'primary'):
      !active?btn('اسکن جدید','float-scan-open','','primary'):'')+
    (run.stage==='hold'?btn('بررسی دوبارهٔ عملیات','float-scan-resume'):'');
  return card('اسکن شناور',status+(active && quotas?'<div class="scan-quota" aria-label="سهمیهٔ مانیتورینگ">'+quotas+'</div>':'')+legend+
    rows+navigation,actions);
}

function floatScanForm(options) {
  const configs=options.entries||[];
  const servers=new Map((options.servers||[]).map(s=>[s.id,s]));
  const automatic=entries().filter(([,node])=>{
    const server=servers.get(node.serverId);
    return node.user==='root' && server?.status==='running' && server.ip &&
      configs.some(x=>x.monitor?.length && node.hosts.includes(x.panel+':'+x.host));
  });
  const directZones=new Set(automatic.filter(([,node])=>node.mode==='live' && !node.edge)
    .map(([,node])=>servers.get(node.serverId)?.zone).filter(Boolean));
  const slots=options.slots||0;
  if (slots===0) {
    dialog('اسکن شناور','<p>از سقف ۱۰۰ شناور، ظرفیت آزادی برای ساخت IP جدید وجود ندارد.</p>');
    return;
  }
  if (!servers.size) {
    dialog('اسکن شناور','<p>سروری در پروژهٔ متصل هتزنر پیدا نشد.</p>');
    return;
  }
  const selection=directZones.size?{auto:'انتخاب خودکار · سرورهای مستقیم',manual:'انتخاب دستی'}:{manual:'انتخاب دستی'};
  const defaultMode=automationStopped() || !directZones.size?'manual':'auto';
  dialog('اسکن IPv4 شناور','<form id="float-scan-form" class="host-form"><label>روش انتخاب سرور'+
    select('selection',selection,defaultMode)+'</label><div id="float-scan-node"></div>'+
    '<div id="float-scan-target"></div><div id="float-scan-ssh"></div><div class="fields">'+
    '<label>هدف IP سالم<input name="count" type="number" min="1" max="'+slots+'" value="1" required></label>'+
    '<label>سقف ساخت<input name="budget" type="number" min="1" max="'+slots+'" value="'+Math.min(20,slots)+'" required></label></div>'+
    floatCheckFields(['upload'])+'<label class="host-checkbox"><input type="checkbox" name="retestFiltered">'+
    'بازآزمایی IPهای دارای سابقهٔ فیلتر</label>'+
    '<p class="tip">'+num(slots)+' جای خالی از سقف ۱۰۰. اتصال و گزینه‌های انتخابی در یک دور بررسی می‌شوند. با ظرفیت آزاد هر دو مانیتورینگ، دو IP هم‌زمان بررسی می‌شوند.</p>'+
    '<p id="float-scan-probe-status" role="status" aria-live="polite"></p>'+
    '<div class="actions">'+btn('بررسی اتصال','float-scan-probe')+
    '<button type="submit" class="primary">شروع اسکن</button>'+btn('انصراف','close')+'</div></form>');
  const form=$('#float-scan-form');
  const probeButton=form.querySelector('[data-do="float-scan-probe"]');
  const start=form.querySelector('[type="submit"]');
  const status=$('#float-scan-probe-status');
  form.elements.count.oninput=()=>{ form.elements.budget.min=form.elements.count.value||1; };
  const resetProbe=()=>{
    delete form.dataset.probe;
    const manual=form.elements.selection.value==='manual';
    const server=servers.get(Number(form.elements.id?.value.slice(3)));
    const ssh=floatScanSsh(form);
    const ready=server?.status==='running' && server.ip && (!ssh.override || (ssh.hostKey && ssh.iface && ssh.port &&
      (ssh.auth!=='password' || ssh.password)));
    const valid=Boolean(form.elements.loc?.value && (!manual || (ready && form.elements.entry?.value)));
    status.textContent=manual && valid?'برای شروع، اتصال همین سرور و کانفیگ را بررسی کن.':'';
    probeButton.hidden=!manual;
    probeButton.disabled=!valid;
    start.disabled=!valid || manual;
  };
  const update=()=>{
    const id=form.elements.id?.value;
    const server=servers.get(Number(id?.slice(3)));
    if (form.elements.selection.value==='manual' && !server) {
      $('#float-scan-target').innerHTML='';
      $('#float-scan-ssh').innerHTML='';
      resetProbe();
      return;
    }
    const locations=(options.locations||[]).filter(l=>server?l.network_zone===server.zone:directZones.has(l.network_zone));
    const preferred=locations.find(l=>l.name===server?.location)?.name||locations[0]?.name;
    $('#float-scan-target').innerHTML=(server?(configs.length?'<label>کانفیگ تست'+select('entry',Object.fromEntries([
      ['','یک کانفیگ از اشتراک‌ها انتخاب کن'],...configs.map(x=>[x.id,(x.name||x.host)+' · '+x.host+':'+x.port+' · '+x.panel.toUpperCase()])
    ]),'')+'</label>':btn('تنظیم اشتراک‌های گوداپنل','inventory-subs')):
      '<small>ربات برای لوکیشن انتخابی، یک سرور مستقیم سالم و کانفیگ منطبق رو انتخاب می‌کنه.</small>')+
      '<label>لوکیشن IPv4'+select('loc',Object.fromEntries(locations.map(l=>
      [l.name,[l.name,l.city,l.country,l.network_zone].filter(Boolean).join(' · ')])),preferred)+'</label>'+
      (locations.length?'':'<small>لوکیشن سازگار پیدا نشد. فهرست هتزنر یا سرور انتخابی رو بررسی کن.</small>');
    $('#float-scan-ssh').innerHTML=server?
      (server.status!=='running'?'<p class="tip">سرور در هتزنر روشن نیست.</p>':!server.ip?'<p class="tip">سرور IPv4 اصلی ندارد.</p>':
        (server.savedSsh?'<label class="host-checkbox"><input type="checkbox" name="sshOverride"> اتصال SSH جداگانه برای این اسکن</label>':'')+
        '<fieldset id="float-scan-ssh-fields" '+(server.savedSsh?'hidden':'')+'><legend>دسترسی SSH کاربر root</legend>'+
        '<p>کلید عمومی میزبان را از کنسول هتزنر بگیر. برای ورود با کلید، کلید عمومی پنل را روی سرور ثبت کن.</p>'+
        (data.key?btn('کپی کلید عمومی پنل','copy',data.key):'')+
        input('sshHostKey','کلید عمومی میزبان SSH','','text','ssh-ed25519 …')+
        '<div class="fields">'+input('sshPort','پورت SSH','22','number')+input('sshIface','رابط شبکه','eth0')+'</div>'+
        '<label>روش ورود'+select('sshAuth',{key:'کلید پنل',password:'رمز root'},'key')+'</label>'+
        '<div id="float-scan-ssh-password" hidden>'+input('sshPassword','رمز SSH','','password')+'</div></fieldset>'):'';
    resetProbe();
  };
  const chooseMode=()=>{
    const manual=form.elements.selection.value==='manual';
    $('#float-scan-node').innerHTML=manual?'<label>سرور تست'+
      select('id',Object.fromEntries([['','یک سرور را انتخاب کن'],
        ...[...servers.values()].map(server=>['hc:'+server.id,
          [server.name,server.location||server.zone,server.status==='running'?modes[server.mode]:'خاموش در هتزنر'].filter(Boolean).join(' · ')])]),'')+
      '</label><small>با شروع دستی، فقط همین دور در حالت توقف عملیات خودکار اجرا می‌شود.</small>':'';
    update();
  };
  form.addEventListener('change',event=>{
    if (event.target.name==='selection') chooseMode();
    else if (event.target.name==='id') update();
    else if (event.target.name==='sshOverride' || event.target.name==='sshAuth') {
      const fields=$('#float-scan-ssh-fields');
      fields.hidden=Boolean(form.elements.sshOverride && !form.elements.sshOverride.checked);
      $('#float-scan-ssh-password').hidden=form.elements.sshAuth.value!=='password';
      resetProbe();
    } else if (['entry','loc'].includes(event.target.name)) resetProbe();
  });
  form.addEventListener('input',event=>{if (['sshHostKey','sshPort','sshIface','sshPassword'].includes(event.target.name)) resetProbe();});
  chooseMode();
}

function floatScanChoice(form) {
  return JSON.stringify([...['selection','id','entry','loc'].map(name=>form.elements[name]?.value||''),floatScanSsh(form)]);
}

function floatScanSsh(form) {
  const f=form.elements;
  if (!f.sshHostKey || (f.sshOverride && !f.sshOverride.checked)) return {};
  return {override:true,hostKey:f.sshHostKey.value.trim(),port:f.sshPort.value,iface:f.sshIface.value.trim(),
    auth:f.sshAuth.value,password:f.sshAuth.value==='password'?f.sshPassword.value:''};
}

function stock(ownersOnly=false) {
  const floats=data.inventory.floats || [];
  const eligible=new Set(data.pool.map((f)=>f.id));
  const deletable=new Set(data.floatScan?.freeDeletable||[]);
  const deleting=new Set(data.floatScan?.freeDeleting||[]);
  const verification=data.floatScan?.verification||{};
  const quality=data.floatScan?.quality||{};
  const history=data.floatScan?.testHistory||{};
  const free=floats.filter((f)=>f.server===null && !f.blocked);
  const restricted=floats.filter((f)=>f.server!==null ? !(f.server>0) : f.blocked);
  const assigned=new Map();
  for (const ip of floats.filter((f)=>f.server>0)) {
    if (!assigned.has(ip.server)) assigned.set(ip.server,[]);
    assigned.get(ip.server).push(ip);
  }
  const names=new Map((data.inventory.servers || []).map((s)=>[s.id,s]));
  const nodes=new Map(entries().map(([id,n])=>[n.serverId,{id,node:n}]));
  const line=(ip,status)=>'<li><span class="float-identity">'+copyValue(ip.ip,'ip')+'<small>'+copyValue(ip.name)+' · '+ltr(ip.zone)+'</small></span>'+
    '<span class="owner-actions">'+status+'</span></li>';
  const lines=(items,view)=>items.length?'<ul class="float-list">'+items.map(view).join('')+'</ul>'
    :'<p class="float-empty">موردی در این بخش نیست.</p>';
  const dnsList=data.dnsRecords || {};
  const serverCards=[...assigned.entries()].sort(([a],[b])=>
    (names.get(a)?.name || '').localeCompare(names.get(b)?.name || '')).map(([id,ips])=>{
    const server=names.get(id);
    const item=nodes.get(id);
    const name=server?.name || item?.node.name || 'سرور '+id;
    const dns=item ? dnsList[item.id] : null;
    const profile=item?data.floatProfiles?.[item.id]:null;
    const fresh=dns?.ip && data.time-dns.at<=300;
    let mapping='رکورد مرجع در تنظیمات این سرور ثبت نشده است.';
    if (item) {
      const location=ips.some((f)=>f.ip===dns?.ip) ? '' : dns?.ip===server?.ip ? ' · IP اصلی' : ' · خارج از شناورهای این سرور';
      mapping=ltr(item.node.dns)+(fresh ? ' <span>←</span> '+ltr(dns.ip)+esc(location) :
        ' · '+esc(dns?.error || (dns?.ip?'منتظر بازخوانی DNS':'در انتظار استعلام DNS')));
    }
    const sorted=[...ips].sort((a,b)=>Number(b.ip===dns?.ip)-Number(a.ip===dns?.ip) || a.ip.localeCompare(b.ip));
    return '<section class="float-owner"><header><h3>'+copyValue(name,'server')+'</h3>'+tag(num(ips.length)+' شناور')+
      '<div class="float-mapping">'+mapping+'</div></header>'+
      (item?'<div class="float-profile-strip"><span>'+(profile?.label?esc(profile.label):'کانفیگ تست انتخاب نشده')+
        (profile?.label?' · '+esc({off:'خاموش',audit:'فقط گزارش',release:'بازگشت سالم‌ها',delete:'بازگشت و حذف خودکار'}[profile.policy]||''):'')+
        '</span><div class="row">'+rotateFloatButton(item.id)+btn('کانفیگ تست','float-profile',item.id)+'</div></div>':'')+
      lines(sorted,(ip)=>{
        if (fresh && ip.ip===dns.ip) return line(ip,tag('روی دامنه','good'));
        const check=verification[ip.id];
        const colors=check?.monitorNetworks||history[ip.id]?.[0]?.monitorNetworks||quality[ip.id]?.monitorNetworks;
        return line(ip,
        tag(ip.blocked?'مسدود':'اختصاص‌یافته',ip.blocked?'bad':'')+reviewBadge(ip)+
        (item && fresh && profile?.label && profile.policy!=='off' && !ip.blocked && !check &&
          ip.name.startsWith(cfg.prefix) && !data.reviews?.[ip.id] ?
          btn('ثبت IP قبلی','float-mark-retired',item.id+'/'+ip.id):'')+
        (item && fresh && item.node.mode==='live' && !ip.blocked && !check &&
          !['checking','pending','hold','green'].includes(data.reviews?.[ip.id]?.stage) ?
          btn('حذف IP فیلترشده','float-delete',item.id+'/'+ip.id,'danger') : '')+
        (colors?floatScanDots(colors):'')+
        (check?tag(check.retiredAttempt?'بازآزمایی '+num(check.retiredAttempt):'در صف تست','warn')+retiredCheckTimes(check):
          item && fresh && !ip.blocked?btn('تست روی همین سرور','float-test-options',ip.id):''));
      })+'</section>';
  }).join('');
  if (ownersOnly) return serverCards || '<p class="float-empty">شناور اختصاص‌یافته‌ای پیدا نشد.</p>';
  const orderedFree=[...data.pool,...free.filter(ip=>!eligible.has(ip.id))];
  const freeRows=orderedFree.map(ip=>{
    const verified=quality[ip.id]?.ip===ip.ip?quality[ip.id]:null;
    const pending=verification[ip.id];
    const ready=eligible.has(ip.id);
    const quarantined=verified?.verification && verified.answer!=='green';
    const status=pending?tag(pending.stage==='queued'?'در صف تست':'رزرو برای تست','warn'):ready?tag('آمادهٔ تحویل','good'):
      quarantined?tag('قرنطینهٔ تست','warn'):tag(ip.name.startsWith(cfg.prefix)?'خارج از گردش':'خارج از مخزن');
    const recheck=pending||deleting.has(ip.id)?'<button type="button" class="recheck" disabled>بررسی مجدد</button>':
      btn('بررسی مجدد','float-test-options',ip.id,'recheck');
    const controls=recheck+(deleting.has(ip.id)?tag('در انتظار تأیید حذف','warn'):
      deletable.has(ip.id)?btn('تأیید دستی','float-free-approve',ip.id,'recheck')+
        btn('حذف IP','float-free-delete',ip.id,'danger'):'');
    const samples=Object.values(verified?.metrics||{}).map(item=>item.latency).filter(Number.isFinite);
    const latency=samples.length?Math.round(samples.reduce((sum,value)=>sum+value,0)/samples.length):null;
    const last=history[ip.id]?.[0]||verified;
    return '<li class="free-ip"><div class="ip-row"><div class="float-identity">'+copyValue(ip.ip,'ip')+
      '<small>'+copyValue(ip.name)+' · '+ltr(ip.zone)+'</small></div><div class="scan-ip-result">'+status+
      (pending?'':reviewBadge(ip))+'</div></div>'+
      floatProofLabels(history[ip.id],verified)+
      '<div class="ip-row ip-note"><span>'+(last?.testedAt?date(last.testedAt):'بدون تست')+'</span>'+
      (last?.nodeName?copyValue(last.nodeName):'')+(latency===null?'':ltr(num(latency)+' ms'))+'</div>'+
      (verified?.detail?'<small class="ip-detail">'+esc(verified.detail)+'</small>':'')+
      '<div class="ip-row ip-footer">'+(last?.monitorNetworks?floatScanDots(last.monitorNetworks):'<small>رنگ مانیتورینگ ثبت نشده</small>')+'<div class="scan-ip-actions">'+controls+'</div></div></li>';
  }).join('');
  return card('شناورهای هتزنر',
    '<div class="float-overview"><button data-do="jump-free">آزاد ↙ <strong>'+num(free.length)+'</strong></button>'+
    '<span>آمادهٔ تحویل <strong>'+num(eligible.size)+'</strong></span>'+
    '<button data-do="jump-assigned">متصل ↙ <strong>'+num(floats.length-free.length-restricted.length)+
    '</strong></button><span>آخرین دریافت <strong>'+date(data.inventory.at)+'</strong></span></div>',
    btn('بازخوانی هتزنر و DNS','inventory','','primary')+btn('اشتراک‌های گوداپنل','inventory-subs'))+
    floatingVerificationCard(Object.values(verification))+floatScanCard()+
    card('آی‌پی‌های آزاد',freeRows?'<div class="scan-network-legend"><span>ترتیب شبکه‌ها از چپ</span><ol dir="ltr">'+
      floatNetworks.map(([,label])=>'<li>'+label+'</li>').join('')+'</ol></div><small>میانگین سرعت‌های معتبر در آخرین تست هر جهت · تعداد شبکه‌های سبز از ۵</small><ul class="free-list">'+freeRows+'</ul>':
      '<p class="float-empty">شناور آزادی پیدا نشد.</p>')+
    '<section class="float-section" tabindex="-1"><h2>اختصاص‌یافته به سرورها</h2><div class="float-grid">'+
    (serverCards || '<p class="float-empty">شناور اختصاص‌یافته‌ای پیدا نشد.</p>')+'</div></section>'+
    (data.reviewHistory?.length?card('نتیجهٔ بازآزمایی‌های اخیر','<ul class="float-list">'+data.reviewHistory.map(r=>
      '<li><span>'+esc(r.node)+'<small>'+date(r.at)+'</small></span><strong>'+ltr(r.ip)+'</strong><span>'+
      tag(r.action==='deleted'?'حذف از هتزنر':'بازگشت به مخزن',r.action==='deleted'?'warn':'good')+'</span></li>').join('')+'</ul>'):'')+
    (restricted.length?card('خارج از دسترس',lines(restricted,(ip)=>line(ip,tag(ip.blocked?'مسدود':'مالک نامشخص','warn')+reviewBadge(ip)))):'');
}
async function refreshStockDns(force=false) {
  const ticket=++stockRequest;
  const ids=entries().map(([id])=>id);
  for (let i=0;page==='stock' && ticket===stockRequest && i<ids.length;i+=2) {
    const results=await Promise.allSettled(ids.slice(i,i+2).map(async id=>[id,(await api('stock-dns',{id,force})).dns]));
    if (page!=='stock' || ticket!==stockRequest) return;
    data.dnsRecords ||= {};
    for (const result of results) {
      if (result.status==='fulfilled') data.dnsRecords[result.value[0]]=result.value[1];
    }
  }
  if (!modal.open && page==='stock' && ticket===stockRequest) {
    const grid=$('.float-grid');
    if (grid) { grid.innerHTML=stock(true); lastMarkup=''; }
  }
}
function bars(series, labels) {
  const max = Math.max(1, ...series.flat());
  return (
    '<div class="bars">' +
    series
      .map(
        (a, i) =>
          `<div class="col" tabindex="0" title="${esc(labels[i])} • ${a.map(num).join(' / ')}">${a.map((x) => '<i style="height:' + Math.round((x * 95) / max) + '%"></i>').join('')}${a[0] && series.length <= 24 ? '<span>' + num(a[0]) + '</span>' : ''}</div>`,
      )
      .join('') +
    '</div><div class="axis"><span>' +
    esc(labels[0]) +
    '</span><span>' +
    esc(labels.at(-1)) +
    '</span></div>'
  );
}
let logHours=24;
function reports() {
  const r = data.report,
    labels = Object.keys(r.daily).map((d) =>
      new Date(d + 'T12:00Z').toLocaleDateString('fa-IR', { month: 'short', day: 'numeric' }),
    );
  return (
    card('لاگ عیب‌یابی',
      '<p>گزارش تصمیم‌ها، تست‌ها و عملیات ربات شامل نام و IP سرورهاست.</p><div class="log-range"><label>ساعت‌های اخیر<input id="log-hours" type="number" min="1" max="144" step="1" value="'+logHours+'"></label>'+
      btn('دانلود لاگ', 'diagnostics-download', '', 'primary')+'</div>') +
    card(
      'تحلیل رخدادها',
      '<p>ساعت تهران • ' +
        num(r.hourly.reduce((a, b) => a + b, 0)) +
        ' قطعی محتمل و ' +
        num(Object.values(r.daily).reduce((a, b) => a + b[1], 0)) +
        ' تعویض تأییدشده</p><div class="tip">' +
        (r.peak == null
          ? 'برای برآورد ساعت پرتکرار حداقل ۵ رخداد در ۳ روز و یک ساعت تکراری لازم است.'
          : 'بازهٔ پرتکرار از ساعت ' +
            num(r.peak) +
            ' تا ' +
            num(r.peak + 1) +
            ' • وزن هر رخداد بعد از هفت روز نصف می‌شود. این برآورد در تعویض نقشی ندارد.') +
        '</div>',
      select(
        'filter',
        {
          '': 'همهٔ مقصدها',
          ...Object.fromEntries(
            [...Object.keys(data.cdn.targets), ...entries().map(([, n]) => n.name)].map((k) => [k, k]),
          ),
        },
        filter,
      ) + select('days', { 7: '۷ روز', 14: '۱۴ روز', 30: '۳۰ روز', 90: '۹۰ روز' }, days),
    ) +
    '<div class="split">' +
    card(
      'قطعی بر حسب ساعت',
      bars(
        r.hourly.map((x) => [x]),
        r.hourly.map((_, i) => num(i) + ':۰۰'),
      ),
    ) +
    card(
      'گزارش روزانه',
      '<small><i class="pip"></i> قطعی محتمل <i class="pip alt"></i> تعویض</small>' +
        bars(Object.values(r.daily), labels),
    ) +
    '</div>' +
    card('تاریخچه • ۱۵۰ مورد اخیر', events(r.events))
  );
}
function rangeRow(r, paused) {
  const current=data.cdn.purpose==='scan' && data.cdn.active?data.cdn.active.split('.').reduce((v,x)=>v*256+Number(x),0):null;
  const running=current!==null && current>=r.start && current<=r.end;
  const count = r.next - r.start,
    total = r.end - r.start + 1,
    s = r.stats || {};
  const labels = { green: 'تأیید', fallback: 'ذخیره', failed: 'رد', unknown: 'نامشخص', skipped: 'بدون تست' };
  return (
    '<div class="stack range"><div class="pair">' +
    ltr(r.label) +
    (running?tag('در حال تست','good'):r.next>r.end?tag('تکمیل شد','good'):r.paused||paused?tag(r.paused?'توقف رنج':'توقف کل صف','warn'):tag('در صف')) +
    '</div><div class="pair">' +
    num(count) +
    ' از ' +
    num(total) +
    '<strong>' +
    num((100 * count) / total) +
    '٪</strong></div><progress aria-label="پیشرفت رنج" value="' +
    count +
    '" max="' +
    total +
    '"></progress><small>' +
    Object.entries(labels)
      .map(([k, label]) => label + ' ' + num(s[k] || 0))
      .join(' • ') +
    '</small><div class="row">' +
    btn(r.paused ? 'ادامهٔ رنج' : 'توقف رنج', r.paused ? 'range-resume' : 'range-pause', r.id) +
    btn('از ابتدا', 'range-restart', r.id) +
    btn('حذف از صف', 'range-remove', r.id, 'danger') +
    '</div></div>'
  );
}
let manualPage=0;
function manualQueueCard(c) {
  const queue=c.manualQueue||[];
  const active=c.manualActive;
  const finished=Object.entries(c.manual?.results||{}).reverse();
  if (!queue.length && !active && !finished.length) {
    return '<section class="panel manual-queue" id="manual-queue-card"><div class="bar"><h2>صف تست IPهای افزوده‌شده</h2>'+
      btn('افزودن فهرست','manual','', 'primary')+'</div><p>آمادهٔ دریافت فهرست جدید</p></section>';
  }
  const done=Object.values(c.manual?.stats||{}).reduce((sum,count)=>sum+count,0);
  const live=active?[ [active,'testing'] ]:[];
  const waiting=queue.map(ip=>[ip,'queued']);
  const rows=[...waiting,...finished];
  const pageSize=24;
  manualPage=Math.max(0,Math.min(manualPage,Math.ceil(rows.length/pageSize)-1));
  const labels={queued:'در صف',testing:c.manualPhase==='submitting'?'در حال ارسال به Live':'در حال تست',green:'آماده',fallback:'آمادهٔ ذخیره',failed:'رد شد',unknown:'نتیجه نامشخص',skipped:'در حال استفاده'};
  const renderRow=([ip,status])=>'<li class="scan-ip manual-ip '+esc(status)+' '+(status==='testing'?'testing':status==='green'?'green':status==='failed'?'red':'')+
    '"><span class="scan-status-dot"></span><div>'+copyValue(ip,'ip')+'</div>'+tag(labels[status],status==='green'?'good':status==='failed'?'bad':'warn')+
    (c.manual?.proofs?.[ip]?.monitorNetworks?'<div class="scan-network-row">'+floatScanDots(c.manual.proofs[ip].monitorNetworks)+'</div>':'')+'</li>';
  const controls=btn('افزودن فهرست','manual')+
    (queue.length||active?btn(c.manual?.paused?'شروع تست':'توقف پس از تست جاری','manual-run',c.manual?.paused?'start':'stop','primary'):'')+
    (c.manual?.paused && !active?btn('پاک‌سازی و اسکن جدید','manual-replace'):'');
  const total=done+queue.length+Number(Boolean(active));
  const state=active?'تست فعال':queue.length?(c.manual?.paused?'آمادهٔ شروع':'در انتظار نوبت'):(done?'تکمیل‌شده':'صف خالی');
  const pageButtons=rows.length>pageSize?'<div class="manual-pagination">'+
    (manualPage?btn('صفحهٔ قبل','manual-page',manualPage-1):'')+'<b>'+num(manualPage+1)+' از '+num(Math.ceil(rows.length/pageSize))+'</b>'+
    ((manualPage+1)*pageSize<rows.length?btn('صفحهٔ بعد','manual-page',manualPage+1):'')+'</div>':'';
  return '<section class="panel manual-queue" id="manual-queue-card"><div class="bar"><div><h2>صف تست IPهای افزوده‌شده</h2>'+
    '<small>'+num(queue.length)+' در صف · '+num(done)+' بررسی‌شده</small></div><div class="row">'+controls+'</div></div>'+
    '<div class="manual-progress"><progress value="'+done+'" max="'+Math.max(1,total)+'" aria-label="پیشرفت صف دستی"></progress>'+
    tag(state,active?'good':queue.length?'warn':'')+'</div>'+
    (c.manual?.paused && active?'<p class="tip">پس از پایان تست جاری، «پاک‌سازی و اسکن جدید» در دسترس است.</p>':'')+
    (c.manualWait && !active?'<p class="telemetry-warning">'+esc(c.manualWait)+'</p>':'')+
    (active?'<ul class="scan-ip-list">'+live.map(renderRow).join('')+'</ul>':'')+
    (rows.length?'<div class="scan-network-legend"><span>ترتیب شبکه‌ها از چپ</span><ol dir="ltr">'+
      floatNetworks.map(([,label])=>'<li>'+label+'</li>').join('')+'</ol></div><ul class="scan-ip-list">'+
      rows.slice(manualPage*pageSize,(manualPage+1)*pageSize).map(renderRow).join('')+'</ul>'
      :(!active?'<p class="telemetry-empty">برای شروع، فهرست IPها را اضافه کنید.</p>':''))+pageButtons+'</section>';
}

function domainCard([domain,target]) {
  const samples=cdnSamples(target), up=samples.filter(s=>s.state==='ok').length;
  const emergency=target.emergency||{};
  const row=({worker,state,ts,count})=>{
    const red=['down','blocked'].includes(state);
    const [title,tone]=red?['قطع','bad']:state==='ok'?['وصل','good']:state==='weak'?['کند','warn']:['بدون تست تازه',''];
    return '<li>'+ltr(worker)+tag(title+(red && count?' · '+num(count):''),tone)+'<small>'+date(ts,false)+'</small></li>';
  };
  return '<section class="panel domain-card"><div class="ip-row"><div><h2>'+ltr(domain)+'</h2>'+
    (emergency.active?ltr(emergency.host):copyValue(target.current_ip,'ip'))+'</div>'+
    (emergency.active?tag('CNAME اضطراری فعال','warn'):tag(num(up)+' از ۵ وصل',up===5?'good':'warn'))+'</div>'+
    (emergency.active?'':'<ul>'+samples.map(row).join('')+'</ul>')+
    '<div class="ip-row"><small>'+esc(target.rotation_note||'')+'</small></div><div class="row">'+
    (emergency.active?btn('خروج اضطراری و ثبت IP','cdn-emergency-restore',domain,'primary'):btn('بررسی و تعویض','check',domain))+
    btn(emergency.host?'پشتیبان اضطراری':'تنظیم حالت اضطراری','cdn-emergency',domain)+
    (emergency.pending||emergency.restoring?btn('تلاش دوبارهٔ DNS','cdn-retry',domain):'')+'</div></section>';
}
function cdn() {
  const c=data.cdn, ranges=c.scan?.ranges||[];
  const backup=c.ready.filter(ip=>c.readyProofs?.[ip]?.group==='fallback').length;
  const controls=btn(c.paused?'ادامهٔ تعویض':'توقف تعویض','cmd',c.paused?'resume':'pause')+
    btn(c.dry_run?'حالت واقعی':'شبیه‌سازی','cmd',c.dry_run?'live':'dryrun')+btn('اتصال‌ها','settings');
  const rangeActive=c.purpose==='scan' && c.active;
  const overview='<div class="cdn-summary"><div>'+tag(c.paused?'متوقف':c.dry_run?'شبیه‌سازی':'تعویض خودکار',c.paused||c.dry_run?'warn':'good')+
    '<small>آخرین دریافت '+date(c.last_run)+'</small></div>'+
    '<div><small>آستانهٔ قرمز متوالی</small><div class="segmented">'+[1,2,3].map(n=>
      '<button data-do="threshold" data-id="'+n+'" aria-pressed="'+(n===c.threshold)+'">'+num(n)+'</button>').join('')+'</div>'+
    '<small>'+(c.threshold===1?'یک قرمز تازه در هر سه شبکهٔ اصلی':'حالت ۱ به قرمز تازه در هر سه شبکه نیاز دارد')+'</small></div>'+
    '<div><b>'+num(c.ready.length)+' آماده</b><small>'+num(backup)+' مورد در گروه ذخیره</small></div>'+
    '<div><b>'+num(c.manualQueue?.length||0)+' در صف دستی</b><small>سهمیهٔ مصرفی '+num(c.quota)+'</small></div></div>';
  const group=ip=>c.readyProofs?.[ip]?.group==='fallback';
  const inventory=c.ready.map(ip=>{
    const proof=c.readyProofs?.[ip];
    return '<li class="cdn-ip"><div class="ip-row">'+copyValue(ip,'ip')+
      (group(ip)?tag('ذخیره · خطای دانلود','warn'):tag('آماده','good'))+'</div>'+
      '<div class="ip-row"><div>'+(proof?.monitorNetworks?floatScanDots(proof.monitorNetworks)+'<small>'+date(proof.at)+'</small>':
        '<small>رنگ مانیتورینگ ثبت نشده</small>')+'</div>'+btn('بررسی مجدد','cdn-pool-retest',ip)+'</div></li>';
  }).join('');
  return card('مدیریت CDN',overview,controls)+
    '<div class="split">'+Object.entries(c.targets).map(domainCard).join('')+'</div>'+
    card('اسکن رنج‌ها',
      (rangeActive?'<div class="ip-row current-scan">'+tag('در حال تست','good')+ltr(c.active)+'</div>':
       '<small>'+(c.scan?.paused?'اسکن متوقف است':ranges.some(r=>!r.paused && r.next<=r.end)?'در انتظار نوبت تست':'رنج فعالی وجود ندارد')+'</small>')+
      '<div class="ranges">'+ranges.map(r=>rangeRow(r,c.scan.paused)).join('')+'</div>',
      btn(c.scan?.paused?'ادامهٔ اسکن':'توقف اسکن','cmd',c.scan?.paused?'scanresume':'scanstop')+btn('افزودن رنج','range','','primary'))+
    manualQueueCard(c)+card('مخزن CDN',inventory?
      '<div class="scan-network-legend">از چپ '+ltr(floatNetworks.map(w=>w[1]).join(' · '))+'</div>'+
      '<ul class="cdn-list">'+inventory+'</ul>':'<p>هنوز آی‌پی آماده‌ای ثبت نشده.</p>',tag(num(c.ready.length)+' آماده'));
}

function select(name, opts, v) {
  return (
    '<select aria-label="' +
    esc(name) +
    '" name="' +
    name +
    '">' +
    Object.entries(opts)
      .map(([k, o]) => `<option value="${esc(k)}" ${String(v) === k ? 'selected' : ''}>${esc(o)}</option>`)
      .join('') +
    '</select>'
  );
}

function serverSwitches() {
  const entries=Object.entries(cfg.nodes);
  const rows=entries.map(([id,node])=>[
    ltr(node.name),ltr(node.dns),esc(modes[node.mode]),
    btn('انتخاب جایگزین','server-switch-options',id),
  ]);
  return card('پروفایل‌های پایش',
    '<p>برای هر پروفایل می‌توانید یک سرور فعال از هتزنر انتخاب کنید. دامنه‌ها و منابع مانیتورینگ همان پروفایل حفظ می‌شوند.</p>'+
    (rows.length?table(['سرور فعلی','دامنهٔ DNS','حالت پایش','سوئیچ'],rows):'<p>ابتدا یک پروفایل در «پایش سرورها» ثبت کنید.</p>'));
}

let switchDraft=null;
function serverSwitchForm(id,options) {
  if (!options.servers.length) {
    dialog('انتخاب جایگزین','<p>در پروژهٔ متصل هتزنر سرور فعال و ثبت‌نشده‌ای با IPv4 عمومی پیدا نشد.</p>');
    return;
  }
  switchDraft={id,...options};
  const targetOptions=Object.fromEntries(options.servers.map(s=>[s.id,s.name+' · '+s.ip+' · '+s.zone]));
  dialog('سوئیچ '+ltr(cfg.nodes[id].name),
    '<p>رکورد '+ltr(options.dns)+' اکنون به '+ltr(options.ip)+' اشاره می‌کند.</p>'+
    '<div class="fields"><label>سرور جایگزین'+select('serverId',targetOptions,options.servers[0].id)+'</label>'+
    '<label>IP مقصد<select name="ip" dir="ltr"></select></label>'+
    '<label>رابط شبکه<input name="iface" required dir="ltr" value="'+esc(options.iface)+'"></label>'+
    '<label>کاربر SSH<input name="user" required dir="ltr" value="root"></label>'+
    '<label>پورت SSH<input name="port" type="number" min="1" max="65535" required value="22"></label>'+
    '<label>روش SSH'+select('auth',{key:'کلید پنل',password:'رمز SSH'},'key')+'</label>'+
    '<label>کلید عمومی میزبان جدید<input name="hostKey" required dir="ltr" placeholder="ssh-ed25519 …"></label>'+
    '<label data-ssh-password hidden>رمز SSH<input name="password" type="password" autocomplete="new-password"></label>'+
    (options.edge?'<label>نشانی پنل HAProxy مقصد<input name="edgeUrl" type="url" dir="ltr" placeholder="https://"></label>'+
      '<label>توکن HAProxy مقصد<input name="edgeToken" type="password" autocomplete="new-password"></label>':'')+'</div>'+
    '<p class="tip">کلید میزبان را از کنسول سرور جایگزین بگیرید (<bdi dir="ltr">cat /etc/ssh/ssh_host_ed25519_key.pub</bdi>). '+
    'بعد از سوئیچ، پایش در حالت «فقط گزارش» شروع می‌شود.</p>','server-switch-form');
  fillServerSwitchIPs($('#server-switch-form'));
}

function fillServerSwitchIPs(form) {
  const target=switchDraft.servers.find(s=>String(s.id)===form.elements.serverId.value);
  form.elements.ip.replaceChildren(...target.ips.map(ip=>new Option(ip+(ip===target.ip?' · اصلی':' · شناور'),ip)));
  form.elements.ip.value=target.ips.includes(switchDraft.ip)?switchDraft.ip:target.ip;
}
function input(name, title, value = '', type = 'text', placeholder = '') {
  return `<label>${esc(title)}<input name="${name}" type="${type}" autocomplete="off" placeholder="${esc(placeholder)}" value="${esc(value)}"></label>`;
}
const secret = (k, title, c = cfg) =>
  input(k, title, '', 'password', c[k] ? 'ثبت شده • خالی بگذارید تا حفظ شود' : '');
const automationLabels={running:'عملیات خودکار فعال',stopping:'در حال توقف عملیات خودکار',paused:'عملیات خودکار متوقف'};
function automationStopped() {
  return ['stopping','paused'].includes(data?.automation);
}
function automationControl() {
  const status=data.automation || 'running';
  return automationStopped()
    ? tag(automationLabels[status],'warn')+(status==='paused'?btn('فعال‌سازی دوباره','automation-set','resume','primary'):'')
    : tag(automationLabels.running,'good')+btn('توقف همهٔ عملیات خودکار','automation-set','pause','danger');
}
function settings() {
  const zones = [...new Set([...entries().map(([, n]) => n.zone), ...Object.keys(cfg.zones), ''])];
  return (
    card('عملیات خودکار پنل',
      '<p>پایش، نمودارها و آمار زنده ادامه دارند. با توقف، اسکن‌ها، ساخت و حذف IP، تغییر DNS و IP و بازیابی خودکار سرورها متوقف می‌شوند. فرمان‌های دستی در دسترس‌اند.</p>',
      '<div class="row" id="automation-control" aria-live="polite">'+automationControl()+'</div>')+
    card('دسترسی موقت برای بررسی',
      '<p>نمای فقط‌خواندنی شبکه‌ها، ترافیک و آخرین بازیابی‌ها را برای بررسی قبل از آپدیت به اشتراک بگذارید.</p>',
      btn('مدیریت لینک بررسی','review-access'))+
    card('دسترسی MCP',
      '<p>دسترسی فقط‌خواندنی به لاگ‌ها، صف تست و نمودارهای سرور برای Codex.</p>',
      btn('مدیریت دسترسی MCP','mcp-access'))+
    subscriptionSettings(data.subscriptionsView) +
    card('آمار نودهای پاسارگارد','<p>اتصال مستقل پنل ۱ و پنل ۲ برای فهرست نودها و تاریخچهٔ سه‌روزه.</p>',btn('تنظیم اتصال‌ها','telemetry-open','','primary')) +
    '<form id="connections" class="stack">' +
    card(
      'اتصال هتزنر',
      '<div class="fields">' +
        secret('hetzner', 'توکن پروژه') +
        input('prefix', 'پیشوند مخزن', cfg.prefix) +
        '</div><div id="discovered" class="row"></div>',
      btn('خواندن سرورها', 'discover'),
    ) +
    card(
      'مانیتورینگ سرورها',
      '<div class="fields">' +
        secret('p1', 'پنل اول • Status URL') +
        secret('p2', 'پنل دوم • Status URL') +
        '</div><p>در صورت خالی بودن، نشانی پشتیبان CDN برای پنل اول و نشانی اصلی برای پنل دوم خوانده می‌شود. برای انتقال امن از HTTPS استفاده کنید.</p><div class="row">' +
        ['p1', 'p2', 'hetzner']
          .map((k) =>
            tag(
              { p1: 'پنل اول', p2: 'پنل دوم', hetzner: 'هتزنر' }[k] + ' • ' + (data.health[k] || 'نامشخص'),
              data.health[k] === 'متصل' ? 'good' : '',
            ),
          )
          .join('') +
        '</div>',
    ) +
    card(
      'Cloudflare سرورها',
      zones
        .map(
          (domain, i) =>
            '<div class="fields zone">' +
            input('domain' + i, 'دامنهٔ اصلی', domain) +
            input('zone' + i, 'Zone ID', cfg.zones[domain]?.id) +
            secret('token' + i, 'توکن DNS', { ['token' + i]: cfg.zones[domain]?.token }) +
            '</div>',
        )
        .join(''),
    ) +
    card(
      'اتصال‌های CDN',
      '<p>برای حفظ تنظیمات نصب قبلی، فیلدها را خالی بگذارید.</p><div class="fields">' +
        secret('cdnMain', 'Status URL اصلی') +
        secret('cdnBackup', 'Status URL پشتیبان') +
        input('cdnZone', 'Zone ID', cfg.cdnZone) +
        secret('cdnToken', 'توکن DNS') +
        secret('cdnTemplate', 'قالب VLESS') +
        '</div>',
    ) +
    card(
      'کلید عمومی ربات',
      '<p>برای ورود با کلید، این خط را در فایل authorized_keys کاربر SSH روی مقصد اضافه کنید.</p><code>' +
        esc(data.key) +
        '</code>',
      btn('کپی کلید', 'copy', data.key),
    ) +
    '<div class="tip">ذخیرهٔ اتصال‌ها، تعویض خودکار سرورها را به حالت فقط گزارش می‌برد. فعال‌سازی دوباره از تنظیمات هر سرور انجام می‌شود.</div><button class="primary">ذخیرهٔ اتصال‌ها</button></form>'
  );
}
function dialog(title, body, form = '') {
  editRevision = cfg.revision;
  if ($('#toast')) document.body.append($('#toast'));
  $('#modal').innerHTML =
    '<div class="bar"><h2>' +
    title +
    '</h2>' +
    btn('بستن', 'close') +
    '</div>' +
    (form
      ? '<form id="' +
        form +
        '">' +
        body +
        '<div class="actions"><button class="primary">ذخیره و ادامه</button>' +
        btn('انصراف', 'close') +
        '</div></form>'
      : body);
  if (!modal.open) modal.showModal();
  modal.scrollTop = 0;
}
function reviewAccessDialog(grant) {
  const status=grant.expires?(grant.diagnostics?'وضعیت و لاگ':'فقط وضعیت')+' · اعتبار تا '+date(grant.expires):
    'لینک فعالی وجود ندارد.';
  dialog('لینک موقت بررسی',
    '<p>برای بررسی تست Live و خطاهای اتصال، لینک «وضعیت و لاگ» را بسازید. لینک‌ها فقط خواندنی‌اند و دو ساعت اعتبار دارند.</p><p>'+status+'</p>'+
    (grant.url?'<label>لینک خصوصی<input type="text" value="'+esc(grant.url)+'" readonly></label>':'')+
    '<div class="actions">'+(grant.url?btn('کپی لینک','copy',grant.url,'primary'):
      btn('ساخت لینک وضعیت و لاگ','review-access-issue','diagnostics','primary')+
      btn('ساخت لینک فقط وضعیت','review-access-issue','status'))+
    (grant.expires?btn('لغو دسترسی','review-access-revoke','','danger'):'')+'</div>');
}
function mcpAccessDialog(grant) {
  const status=grant.active?(grant.permanent?'فعال · بدون انقضا':'فعال تا '+date(grant.expires)):
    'دسترسی فعالی وجود ندارد.';
  dialog('دسترسی MCP',
    '<p>'+status+'</p>'+
    '<label>نشانی MCP<input type="text" dir="ltr" value="'+esc(grant.url)+'" readonly></label>'+
    (grant.token?'<label>کلید MCP<input type="password" dir="ltr" value="'+esc(grant.token)+'" readonly></label>':
      '<p>'+(grant.active?'ساخت کلید تازه، کلید فعلی را جایگزین می‌کند.':'مدت اعتبار کلید را انتخاب کنید.')+'</p>')+
    '<div class="actions">'+btn('کپی نشانی','copy',grant.url)+
    (grant.token?btn('کپی کلید MCP','copy',grant.token,'primary'):
      btn('ساخت کلید ۲۴ ساعته','mcp-access-issue','24h','primary')+
      btn('ساخت کلید بدون انقضا','mcp-access-issue','permanent'))+
    (grant.active?btn('لغو دسترسی','mcp-access-revoke','','danger'):'')+'</div>');
}
async function saveNode(id,node,confirmation=null) {
  const payload={id,node,revision:editRevision};
  if (confirmation) Object.assign(payload,{domainMove:confirmation,confirmed:true});
  const result=await api('node',payload);
  if (result.domainMove) {
    const move=result.domainMove;
    domainDraft={id,node,move};
    dialog('تأیید تغییر ساب‌دامین',`
      <p>رکورد جدید اکنون به IP دیگری اشاره می‌کند. پس از تأیید، مقصد DNS آن به IP فعال سرور زیر تغییر می‌کند.</p>
      <dl class="domain-preview">
        <div><dt>سرور</dt><dd>${ltr(move.server)}</dd></div>
        <div><dt>ساب‌دامین قبلی</dt><dd>${ltr(move.from)}</dd></div>
        <div><dt>ساب‌دامین جدید</dt><dd>${ltr(move.to)}</dd></div>
        <div><dt>تغییر IP رکورد جدید</dt><dd>${ltr(move.recordIp+' → '+move.targetIp)}</dd></div>
      </dl>
      <p class="tip">پایش خودکار زمانی فعال می‌شود که نمونهٔ تازهٔ مانیتورینگ IP جدید را نشان دهد.</p>
      <div class="actions">${btn('تأیید و تغییر DNS','confirm-domain','','primary')}
        ${btn('ثبت فقط گزارش','observe-domain')}${btn('انصراف','close')}</div>`);
    return;
  }
  domainDraft=null;
  modal.close();
  toast(result.message||'تنظیمات ذخیره شد.');
  await load();
}
modal.addEventListener('close',()=>{ domainDraft=null; });
function editor(id) {
  const n = cfg.nodes[id] || {
    mode: 'observe',
    auth: 'key',
    threshold: 3,
    iface: 'eth0',
    port: 22,
    user: 'root',
    drop: 50,
    reloads: 1,
    hosts: [],
  };
  const choices = data.inventory.servers || [];
  const servers = Object.fromEntries(choices.map((s) => [s.id, s.name + ' • ' + s.ip]));
  const selectedId = n.serverId || choices.find((s) => s.name === n.name)?.id || 0;
  if (n.serverId && !servers[n.serverId]) servers[n.serverId] = n.name;
  const pgHosts = Object.fromEntries(entries().map(([key, server]) => [key, server.name]));
  dialog(
    id ? 'تنظیمات ' + ltr(n.name) : 'سرور جدید',
    `<input name="id" type="hidden" value="${esc(id)}"><div class="fields">
 <label>سرور هتزنر${select('serverId', { 0: 'انتخاب کنید', ...servers }, selectedId)}</label>${input('name', 'نام دقیق سرور', n.name)}
 ${input('dns', 'رکورد مرجع A', n.dns)}${input('zone', 'دامنهٔ اصلی Cloudflare', n.zone)}
 <label class="wide">دامنه‌های پایش • هر خط با شناسهٔ پنل<textarea name="hosts" placeholder="p1:edge.example.org&#10;p2:relay.example.org">${esc(n.hosts.join('\n'))}</textarea></label>
 <label>حالت عملیات${select('mode', modes, n.mode)}</label><label>آستانهٔ قرمز هم‌زمان${select('threshold', { 2: '۲ دور', 3: '۳ دور', 4: '۴ دور' }, n.threshold)}</label>
 <label>نوع سرور${select('edge', { 0: 'مستقیم', 1: 'HAProxy' }, +n.edge)}</label>
 <div class="wide" id="edgeFields"><div class="fields">${input('edgeUrl', 'نشانی پنل HTTPS', n.edgeUrl)}${secret('edgeToken', 'توکن اختصاصی پنل', n)}${input('drop', 'درصد افت • ۲۰ تا ۹۰', n.drop, 'number')}
 <label>حداکثر ریلود در هر افت${select('reloads', { 1: 'یک بار', 2: 'دو بار' }, n.reloads)}</label>
 <label>ری‌بوت خودکار در قطعی کامل${select('rebootOnOutage', { 0: 'خاموش', 1: 'روشن' }, n.rebootOnOutage ? 1 : 0)}</label>
 </div><p>ری‌بوت کامل فقط بعد از بررسی شناورها، تلاش برای بازیابی HAProxy و ثبت دور تازهٔ قطعی هر پنج شبکه انجام می‌شود.</p></div>
 <details class="wide" id="pgFields" ${n.pgUrl ? 'open' : ''}><summary>بازیابی نود پاسارگارد</summary>
 <div class="fields">
 ${input('pgUrl', 'آدرس HTTPS پنل پاسارگارد', n.pgUrl)}${secret('pgToken', 'توکن API پاسارگارد', n)}
 ${input('pgNodeId', 'شناسهٔ نود', n.pgNodeId, 'number')}${input('pgNodeName', 'نام دقیق نود', n.pgNodeName)}
 <label>سرور میزبان نود ${select('pgHost', { '': 'انتخاب کنید', ...pgHosts }, n.pgHost || '')}</label>
 ${input('pgTarget', 'سرویس یا کانتینر نود', n.pgTarget, 'text', 'systemd:pg-node.service')}
 <label>Swap چهار گیگابایتی ${select('pgSwap', {0:'خاموش',1:'فعال'}, +!!n.pgSwap)}</label>
 ${input('pgNight', 'دقیقهٔ Reconnect شبانه از ۳:۰۰ تا ۳:۵۰ تهران', n.pgNight ?? '', 'number', 'خالی برای غیرفعال')}
 <label>Reconnect اضافی ساعت ۱۵ تهران ${select('pgAfternoon', {0:'خاموش',1:'فعال'}, +!!n.pgAfternoon)}</label>
 </div><p>برای Reconnect، آدرس پنل، توکن، شناسه و نام نود کافی است. برای ری‌استارت سرویس، نام دقیق را به شکل <code>docker:container</code> یا <code>systemd:pg-node.service</code> وارد کنید. Swap به دسترسی SSH روی میزبان نود نیاز دارد.</p></details>
 <h3>دسترسی به سرور از IP اصلی</h3>
 ${input('iface', 'کارت شبکه', n.iface)}${input('port', 'پورت SSH', n.port, 'number')}${input('user', 'کاربر SSH', n.user)}
 <label>روش ورود${select('auth', { key: 'کلید ربات', password: 'رمز اختصاصی' }, n.auth)}</label>
 <div id="pwd">${secret('password', 'رمز سرور', n)}</div>
 <div class="wide">${input('hostKey', 'کلید عمومی خود سرور • از ترمینال مقصد', n.hostKey)}<code>cat /etc/ssh/ssh_host_ed25519_key.pub</code></div>
 <div class="wide tip">فقط گزارش هیچ تغییری ایجاد نمی‌کند. در حالت خودکار، پس از تأیید شرایط، ریلود، تخصیص شناور، تغییر شبکه و ثبت DNS مجاز خواهند بود.</div></div>`,
    'nodeForm',
  );
  const f = $('#nodeForm');
  function fields() {
    $('#edgeFields').hidden = f.elements.edge.value !== '1';
    $('#pgFields').hidden = f.elements.edge.value !== '1';
    $('#pwd').hidden = f.elements.auth.value !== 'password';
  }
  f.onchange = (e) => {
    fields();
    if (e.target.name === 'serverId')
      f.elements.name.value =
        data.inventory.servers?.find((s) => String(s.id) === e.target.value)?.name || n.name || '';
  };
  fields();
}
function info(id) {
  const n = cfg.nodes[id],
    s = data.states[id],
    j = data.jobs[id];
  const rows = (s.rows || []).map((r) => [ltr(r.host), ltr(r.ip), dots(r.values)]);
  dialog(
    ltr(n.name),
    `<p>${ltr(n.dns)} • ${esc(modes[n.mode])} • ${date(s.at)}</p><div class="row">${sig(s)}${tag(phases[s.phase] || 'انتظار')} ${num(s.streak || 0)} از ${num(n.threshold)} دور</div>
 ${s.error ? '<p class="alert">' + esc(s.error) + '</p>' : ''}
 ${s.domain_waiting ? '<p class="tip">تغییر دامنه ثبت شد. در انتظار نمونهٔ تازه با IP ثبت‌شده هستیم.</p>' : ''}
 ${s.edge_error ? '<p class="alert">پنل HAProxy • ' + esc(s.edge_error) + '</p>' : ''}
 ${s.pasarguard?.phase ? '<p class="tip">بازیابی نود پاسارگارد در جریان است.</p>' : ''}
 ${s.pasarguard?.last ? '<p>آخرین بازیابی نود • ' + date(s.pasarguard.last.at) + ' • ' +
    esc(({reconnected:'Reconnect تأیید شد', restarted:'ری‌استارت تأیید شد', failed:'ناموفق', cancelled:'لغو شد'})[s.pasarguard.last.result] || '—') + '</p>' : ''}
 ${s.pasarguard?.swap ? '<p>Swap • ' +
    esc(({managed_swap:'فعال', existing_swap:'از قبل فعال', failed:'ناموفق'})[s.pasarguard.swap.result] || '—') +
    (s.pasarguard.swap.error ? ' • ' + esc(s.pasarguard.swap.error) : '') + '</p>' : ''}
 ${j.reboot ? '<p class="tip">در انتظار بازگشت سرور و ثبت دوبارهٔ شناورها</p>'+btn('بررسی و بازیابی پس از ری‌بوت','reboot-follow-up',id) : ''}
 ${s.repairError ? '<p class="alert">بازیابی • ' + esc(s.repairError) + '</p>' : ''}
 ${s.floating_sync?.at ? '<p>شناورهای ثبت‌شده برای بوت • ' + num(s.floating_sync.assigned?.length || 0) +
    ' · ' + date(s.floating_sync.at) + '</p>' : ''}
 ${s.floating_sync?.error ? '<p class="alert">ثبت شناورها در بوت • ' + esc(s.floating_sync.error) + '</p>' : ''}
 ${s.floating_sync?.unmanaged?.length ? '<details><summary>آدرس‌های بدون سابقه در مدیریت ربات</summary><p>' +
    s.floating_sync.unmanaged.map(ltr).join(' · ') + '</p></details>' : ''}
 ${s.ipCheck ? '<p class="tip">' + date(s.ipCheck.at) + ' • ' + ltr(s.ipCheck.ip) + (s.ipCheck.added ? ' روی کارت شبکه بازیابی شد.' : ' روی کارت شبکه حاضر بود.') + '</p>' : ''}
 ${j.new ? '<div class="alert">' + ltr(j.old + ' → ' + j.new) + ' • ' + esc(j.stage) + '<div class="row">' + btn('تطبیق و ادامه', 'retry', id) + btn('بستن و توقف', 'abandon', id) + '</div></div>' : ''}
 ${s.edge ? '<p>بار پردازنده ' + num(s.edge.load) + ' • حافظه ' + num(s.edge.memory) + '٪ • ریلود ' + num(s.early_haproxy?.attempts || 0) + ' • ترافیک ' + num(s.edge.mbps) + ' مگابیت</p>' : ''}
 ${s.grace > data.time ? '<p>مهلت بازیابی تا ' + date(s.grace) + '</p>' : ''}
 ${table(['مقصد', 'آی‌پی', 'شبکه‌ها'], rows)}
 <p>از چپ به راست • همراه اول، مخابرات، رایتل، ایرانسل مشهد و آسیاتک</p>
 <div class="actions">${btn('آزمون اتصال', 'probe', id, 'primary') + btn('تنظیمات', 'node', id) + btn('توقف عملیات', 'pause', id) + (n.mode === 'live' && s.ip && !j.new && !j.reboot ? btn('ترمیم IP پس از ریبوت', 'repair', id) : '') + (n.edge && !j.new && !j.reboot ? btn('ری‌استارت HAProxy', 'restart-haproxy', id, 'danger') : '') + (!j.new && !j.reboot ? btn('Reboot Server', 'reboot-server', id, 'danger') : '') + btn('حذف از پایش', 'remove', id, 'danger')}</div>`,
  );
}
let lastView='', lastMarkup='';
function render() {
  if (lastView!==page) $('#nav').innerHTML = Object.entries(pages)
    .map(
      ([k, s]) =>
        `<button class="${page === k ? 'on' : ''}" aria-label="${s}" data-do="${k}">${icon(k)}<span>${s}</span><b>${{ servers: 'پایش', hosts: 'سرورها', switches:'سوئیچ', cdn: 'CDN', stock: 'مخزن', reports: 'گزارش', settings: 'تنظیمات' }[k]}</b></button>`,
    )
    .join('');
  $('#title').textContent = pages[page];
  renderAutomationBadge();
  const content=$('#content');
  const html={ servers, hosts: inventoryPage, switches:serverSwitches, cdn, stock, reports, settings }[page]();
  const polling=['stock','cdn','servers'].includes(page);
  if (polling && page===lastView && html===lastMarkup) return;
  if (polling && page===lastView) {
    // Preserve unchanged sections (browser find, focus, text selection) on polling.
    const template=document.createElement('template');
    template.innerHTML=html;
    const next=Array.from(template.content.children);
    for (const [i,el] of next.entries()) {
      const old=content.children[i];
      if (!old) content.append(el);
      else if (!old.isEqualNode(el)) old.replaceWith(el);
    }
    while (content.children.length>next.length) content.lastElementChild.remove();
  } else content.innerHTML=html;
  lastView=page;
  lastMarkup=polling?html:'';
}
function renderAutomationBadge() {
  $('#beat').innerHTML = automationStopped() ? tag(automationLabels[data.automation],'warn') : page === 'hosts' ? '' :
    data.time - data.beat < 90
      ? tag('فعال • ' + date(data.beat, false), 'good')
      : tag('پایش سرور به‌روز نیست', 'warn');
}
async function load(enter = false) {
  const ticket = ++seq;
  let result;
  try {
    result=await api('snapshot',{filter,days,view:page,scanOffset:floatScanOffset});
  } catch (error) {
    if (ticket===seq && $('.pulse-banner')) {
      lastMarkup='';
      $('.pulse-banner').className='pulse-banner attention';
      $('.pulse-banner').textContent='ارتباط با پنل قطع شد. داده‌های پایین مربوط به آخرین دریافت است.';
    }
    throw error;
  }
  if (ticket !== seq) return;
  lastDisplayPoll=Date.now();
  data = result;
  cfg = data.config;
  $('#gate').hidden = true;
  $('#shell').hidden = false;
  $('#content').className = enter ? 'reveal' : '';
  render();
}
async function act(action, params = {}) {
  const r = await api(action, { revision: modal.open ? editRevision : cfg.revision, ...params });
  modal.close();
  toast(r.message || 'انجام شد.');
  await load();
}
async function safe(fn, button) {
  if (busy) return;
  busy = true;
  if (button) button.disabled = true;
  try {
    await fn();
  } catch (e) {
    toast(e.message, true);
  } finally {
    busy = false;
    if (button) button.disabled = false;
  }
}
document.addEventListener('click', (e) => {
  const b = e.target.closest('[data-do]');
  if (!b) return;
  const { do: op, id } = b.dataset;
  safe(async () => {
    if (pages[op]) {
      if (page !== op) {
        if (page === 'hosts') { stopHostReads(); stopFleetTraffic(); }
        page = op;
        filter = '';
        days = 14;
      }
      if (page==='hosts') { ++seq; await openInventory(); }
      else await load(true);
      if (page==='stock') refreshStockDns();
      window.scrollTo(0, 0);
      return;
    }
    if (op.startsWith('inventory-')) { await hostAction(op,id); return; }
    if (op.startsWith('telemetry-')) { await telemetryAction(op,id); return; }
    switch (op) {
      case 'automation-set': {
        const paused=id==='pause';
        if (confirm(paused?'همهٔ عملیات خودکار پنل متوقف شوند؟':'عملیات خودکار و پردازش صف‌ها دوباره فعال شوند؟')) {
          const result=await api(op,{paused});
          data.automation=result.automation;
          renderAutomationBadge();
          if ($('#automation-control')) $('#automation-control').innerHTML=automationControl();
          toast(result.message);
        }
        break;
      }
      case 'server-switch-options':
        serverSwitchForm(id,await api(op,{id}));
        break;
      case 'review-access':
        reviewAccessDialog(await api('review-access-status'));
        break;
      case 'review-access-issue':
        reviewAccessDialog(await api(op,{diagnostics:id==='diagnostics'}));
        break;
      case 'review-access-revoke':
        reviewAccessDialog(await api(op));
        break;
      case 'mcp-access':
        mcpAccessDialog(await api('mcp-access-status'));
        break;
      case 'mcp-access-issue':
        mcpAccessDialog(await api(op,{duration:id}));
        break;
      case 'mcp-access-revoke':
        mcpAccessDialog(await api(op));
        break;
      case 'jump-free':
      case 'jump-assigned': {
        const section=op==='jump-free'?$('.free-list')?.closest('.panel'):$('.float-section');
        if (section) { section.focus({preventScroll:true}); section.scrollIntoView({block:'start'}); }
        else toast('شناور آزادی وجود ندارد.');
        break;
      }
      case 'float-scan-open':
        floatScanForm(await api('float-scan-options'));
        break;
      case 'float-scan-probe': {
        const form=$('#float-scan-form');
        const choice=floatScanChoice(form);
        const {id,entry,loc}=Object.fromEntries(new FormData(form));
        const status=$('#float-scan-probe-status');
        form.querySelector('[type="submit"]').disabled=true;
        delete form.dataset.probe;
        status.textContent='در حال بررسی SSH و کانفیگ مانیتورینگ…';
        try {
          const result=await api(op,{id,entry,loc,ssh:floatScanSsh(form),revision:editRevision});
          if (!form.isConnected || choice!==floatScanChoice(form)) break;
          form.dataset.probe=result.probe;
          form.querySelector('[type="submit"]').disabled=false;
          status.textContent=result.message;
        } catch (error) {
          if (form.isConnected && choice===floatScanChoice(form)) status.textContent=error.message;
        }
        break;
      }
      case 'float-scan-archive':
        if (confirm('دور فعلی بایگانی شود؟ نتایج در دیتابیس می‌مانند. درخواست‌های شروع‌نشدهٔ همین دور بسته می‌شوند و IPهای موجود در حساب هتزنر باقی می‌مانند.')) {
          floatScanOffset=0;
          await act(op,{batch:id,confirm:true});
          floatScanForm(await api('float-scan-options'));
        }
        break;
      case 'float-rotate-preview': {
        floatRotateDialog(id,await api(op,{id}));
        break;
      }
      case 'float-test-options': {
        floatTestDialog(await api(op,{fid:Number(id)}));
        break;
      }
      case 'float-pool-test-cancel': {
        const item=data.floatScan?.verification?.[id];
        if (item?.canCancel) await act(op,{fid:item.fid,ip:item.ip});
        break;
      }
      case 'float-verification-resume':
        await act(op,{fid:Number(id),confirm:true});
        break;
      case 'float-scan-page':
        floatScanOffset=Number(id);
        await load();
        break;
      case 'float-scan-stop':
        await act(op,{batch:data.floatScan?.run?.batch});
        break;
      case 'float-scan-resume':
        await act(op);
        break;
      case 'float-scan-continue':
        if (!data.floatScan?.run?.continueFreshWindow ||
            confirm('مهلت دور قبلی رو به پایان است. ادامه با سقف باقی‌مانده و یک مهلت تازه برای ساخت انجام شود؟')) {
          await act(op,{batch:id,confirm:true});
        }
        break;
      case 'float-scan-finalize':
        if (confirm('دور فعلی پایان یابد؟ پس از انتقال IPهای سالم و تأییدشده به مخزن، IPهای بلااستفادهٔ همین دور برای همیشه از هتزنر حذف می‌شوند.')) {
          await act(op,{batch:id,confirm:true});
        }
        break;
      case 'float-free-delete': {
        const item=data.inventory.floats.find(f=>String(f.id)===id);
        if (item && confirm('IP آزاد '+item.ip+' برای همیشه از هتزنر حذف شود؟')) {
          await act(op,{fid:item.id,ip:item.ip,confirm:true});
        }
        break;
      }
      case 'float-free-approve': {
        const item=data.inventory.floats.find(f=>String(f.id)===id);
        if (item && confirm('IP آزاد '+item.ip+' با تأیید شما به فهرست آمادهٔ تحویل و تعویض خودکار اضافه شود؟ این تأیید، نتیجهٔ آخرین تست را تغییر نمی‌دهد.')) {
          await act(op,{fid:item.id,ip:item.ip,confirm:true});
        }
        break;
      }
      case 'float-scan-retest':
        await act(op,{fid:Number(id),confirm:true});
        break;
      case 'float-scan-approve': {
        const item=data.floatScan?.results?.find(r=>String(r.fid)===id);
        if (item && confirm('IP '+item.ip+' با نتیجهٔ ترکیبی به مخزن آمادهٔ استفاده منتقل شود؟')) {
          await act(op,{fid:Number(id),testedAt:item.testedAt,confirm:true});
        }
        break;
      }
      case 'subscription-refresh':
        await updateSubscription(id,'');
        break;
      case 'float-delete': {
        const [node,fid]=id.split('/');
        const ip=data.inventory.floats.find(f=>String(f.id)===fid)?.ip;
        if (ip && confirm('تأیید می‌کنید '+ip+' فیلتر شده است؟ ابتدا از سرور جدا و سپس برای همیشه از هتزنر حذف می‌شود.')) {
          await act(op,{id:node,fid:Number(fid),ip,confirm:true});
          refreshStockDns();
        }
        break;
      }
      case 'float-profile':
        floatProfile(id,await api('inventory-catalog'));
        break;
      case 'float-mark-retired': {
        const [node,fid]=id.split('/');
        const ip=data.inventory.floats.find(f=>String(f.id)===fid)?.ip;
        if (ip && confirm('تأیید می‌کنید '+ip+' دست‌کم یک ساعت است که از سرویس خارج شده و باید وارد صف تست مجدد همین سرور شود؟')) {
          await act(op,{id:node,fid:Number(fid),confirm:true});
        }
        break;
      }
      case 'confirm-domain':
        if (domainDraft) await saveNode(domainDraft.id,domainDraft.node,domainDraft.move);
        break;
      case 'observe-domain':
        if (domainDraft) await saveNode(domainDraft.id,{...domainDraft.node,mode:'observe'});
        break;
      case 'server-actions':
        dialog('عملیات ' + ltr(cfg.nodes[id].name),
          '<p>'+ (automationStopped()?'بعد از بوت، بازیابی شناورها را از جزئیات همین سرور اجرا کنید.'
            :'با ری‌بوت، کل سرور راه‌اندازی می‌شود و ربات شناورها را دوباره بررسی می‌کند.')+'</p><div class="actions">' +
          (cfg.nodes[id].edge ? btn('ری‌استارت HAProxy', 'restart-haproxy', id) : '') +
          btn('Reboot Server', 'reboot-server', id, 'danger') + '</div>');
        break;
      case 'reboot-server':
        if (confirm('کل سرور ' + cfg.nodes[id].name + ' ری‌بوت شود؟ اتصال‌های جاری قطع می‌شوند.')) {
          await act(op, { id, confirm: cfg.nodes[id].name });
        }
        break;
      case 'reboot-follow-up':
        if (confirm('وضعیت بوت بررسی و شناورهای همین سرور در صورت نیاز بازیابی شوند؟')) {
          await act(op,{id,confirm:true});
        }
        break;
      case 'diagnostics-download': {
        const hours=Number($('#log-hours').value);
        if (!Number.isInteger(hours)||hours<1||hours>144) throw Error('بین ۱ تا ۱۴۴ ساعت انتخاب کنید.');
        const response = await fetch('/api', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf },
          body: JSON.stringify({ action: op,hours }),
        });
        if (response.status === 401) gate();
        if (!response.ok) throw Error((await response.json()).error || 'دانلود گزارش ناموفق بود.');
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = response.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'monitor-diagnostics.jsonl';
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 30000);
        break;
      }
      case 'restart-haproxy':
        if (confirm('HAProxy روی ' + cfg.nodes[id].name + ' راه‌اندازی مجدد شود؟ اتصال‌های جاری ممکن است لحظه‌ای قطع شوند.')) {
          await act(op, { id, confirm: true });
        }
        break;
      case 'logout':
        await api('logout');
        gate();
        break;
      case 'refresh':
        if (page==='hosts') refreshHosts();
        else await load();
        if (page==='stock') refreshStockDns();
        break;
      case 'copy':
        await navigator.clipboard.writeText(id);
        toast('کپی شد.');
        break;
      case 'close':
        modal.close();
        break;
      case 'node':
        if (cfg.hetzner && !data.inventory.servers?.length) {
          try {
            data.inventory.servers = (await api('discover')).servers;
          } catch (e) {
            toast(e.message, true);
          }
        }
        editor(id);
        break;
      case 'detail':
        info(id);
        break;
      case 'probe':
        toast((await api('probe', { id })).message);
        break;
      case 'pause':
        await act('pause', { id });
        break;
      case 'repair':
        if (confirm('آدرس فعلی دوباره روی کارت شبکه بررسی و در صورت نیاز ثبت شود؟'))
          await act('repair', { id, ip: data.states[id].ip });
        break;
      case 'range-pause':
      case 'range-resume':
      case 'range-remove':
      case 'range-restart':
        if (op === 'range-remove' && !confirm('رنج از صف حذف شود؟')) return;
        if (op === 'range-restart' && !confirm('اسکن از ابتدا شروع شود؟ موجودی مخزن حفظ می‌شود.')) return;
        await act('cdn', { cmd: op, value: id });
        break;
      case 'remove':
        if (confirm('فقط از فهرست پایش حذف شود؟')) await act('remove', { id });
        break;
      case 'retry':
      case 'abandon':
        if (
          confirm(
            op === 'retry'
              ? 'همان شناور را تطبیق دهم و در صورت اعتبار شرایط DNS را ثبت کنم؟'
              : 'عملیات را بدون آزادسازی IP ببندم و تعویض را متوقف کنم؟',
          )
        )
          await act(op === 'retry' ? 'retry' : 'close', { id, ip: data.jobs[id].new });
        break;
      case 'inventory':
        await act('refresh');
        refreshStockDns(true);
        break;
      case 'discover': {
        const r = await api('discover', { hetzner: $('#connections').elements.hetzner.value });
        $('#discovered').innerHTML = r.servers.map((s) => tag(s.name + ' • ' + s.ip, 'good')).join('');
        toast(r.message + ' برای فعال‌سازی، اتصال‌ها را ذخیره کنید.');
        break;
      }
      case 'check':
        if (confirm('پس از تأیید خرابی و تست جایگزین، تعویض انجام شود؟'))
          await act('cdn', { cmd: 'check', value: id });
        break;
      case 'cdn-emergency': {
        const state=data.cdn.targets[id].emergency||{};
        const current=state.host?'<p>پشتیبان '+ltr(state.host)+'</p>':'';
        const form=state.active?current+
          '<p>رکورد در حال استفاده یا در انتظار تأیید است. پس از بازگشت به رکورد A می‌تونی مقصد رو تغییر بدی.</p>':
          '<form id="cdn-emergency-form" class="host-form" data-domain="'+esc(id)+'"><label>دامنهٔ پشتیبان'+
          '<input name="host" maxlength="254" value="'+esc(state.host||'')+'" placeholder="backup.example.org"></label>'+
          '<small>هنگام قطعی تأییدشده و خالی بودن مخزن، رکورد به CNAME تغییر می‌کند. پس از تأیید IP تازه به رکورد A برمی‌گردد. برای غیرفعال‌کردن، کادر را خالی ذخیره کنید.</small>'+
          '<div class="actions"><button class="primary">ذخیرهٔ پشتیبان</button></div></form>';
        dialog('حالت اضطراری '+ltr(id),form);
        break;
      }
      case 'cdn-emergency-restore': {
        const {host}=data.cdn.targets[id].emergency;
        const ips=Array.from(new Set([...data.cdn.ready,...data.cdn.manualQueue]));
        const options=ips.map(ip=>'<option value="'+esc(ip)+'"></option>').join('');
        dialog('بازگشت به رکورد A برای '+ltr(id),
          '<p>CNAME فعلی به '+ltr(host)+' اشاره می‌کند. IP جایگزین را از مخزن انتخاب یا وارد کن.</p>'+
          '<form id="cdn-emergency-restore-form" data-domain="'+esc(id)+'" data-host="'+esc(host)+'">'+
          '<label>IPv4 جایگزین<input name="ip" dir="ltr" inputmode="decimal" list="cdn-emergency-ips" maxlength="15" required></label>'+
          '<datalist id="cdn-emergency-ips">'+options+'</datalist>'+
          '<p class="tip">ثبت دستی با تأیید شما بلافاصله به Cloudflare ارسال می‌شود. برای IP در صف، تست Live شرط این تغییر نیست.</p>'+
          '<div class="actions"><button class="primary">بازبینی و ثبت رکورد A</button>'+btn('انصراف','close')+'</div></form>');
        break;
      }
      case 'cdn-retry':
        await act('cdn',{cmd:'retry',value:id});
        break;
      case 'cmd':
        if (
          !['live', 'resume'].includes(id) ||
          confirm('در حالت واقعی، رکورد DNS می‌تواند تغییر کند. ادامه می‌دهید؟')
        )
          await act('cdn', { cmd: id });
        break;
      case 'threshold':
        if (Number(id)===data.cdn.threshold) break;
        await act('cdn', { cmd: 'threshold', value: id });
        break;
      case 'manual-run':
        await act('cdn', { cmd: 'manual', value: id });
        break;
      case 'cdn-pool-retest':
        if (confirm('IP '+id+' برای بازآزمایی موقتاً از فهرست آماده خارج شود؟')) {
          await act('cdn',{cmd:'manual-retest',value:id});
        }
        break;
      case 'manual-page':
        manualPage=Number(id);
        lastMarkup='';
        $('#manual-queue-card').outerHTML=manualQueueCard(data.cdn);
        break;
      case 'manual':
        dialog(
          'ورود فهرست دستی',
          '<label>تا هزار IP عمومی، هر نشانی در یک خط<textarea name="value" required></textarea></label>',
          'add',
        );
        break;
      case 'manual-replace':
        dialog('پاک‌سازی و اسکن جدید',
          '<p>با ثبت فهرست تازه، آی‌پی‌های منتظر و نتایج نمایش‌داده‌شدهٔ این صف پاک می‌شوند. آی‌پی‌های آماده در مخزن می‌مانند.</p>'+
          '<form id="manual-replace-form"><label>فهرست جدید؛ هر IP عمومی در یک خط'+
          '<textarea name="value" dir="ltr" required></textarea></label>'+
          '<div class="actions"><button class="primary">پاک‌سازی و شروع اسکن</button>'+btn('انصراف','close')+'</div></form>');
        break;
      case 'range':
        dialog(
          'افزودن رنج',
          input('value', 'رنج مجاز برای تست • CIDR') + '<p>با ثبت رنج، صف اسکن شروع می‌شود.</p>',
          'scan',
        );
        break;
      case 'import':
        dialog(
          'ورود تنظیمات خصوصی',
          '<p>فایل رمزگذاری‌شده و کلید بازکردن آن را وارد کنید. همهٔ سرورها در حالت فقط گزارش بارگذاری می‌شوند.</p><label>فایل پروفایل<input type="file" name="file" required></label>' +
            input('key', 'کلید ورود', '', 'password'),
          'profile',
        );
        break;
    }
  }, b);
});
document.addEventListener('change', (e) => {
  if (e.target.form?.id==='server-switch-form') {
    const form=e.target.form;
    if (e.target.name==='serverId') fillServerSwitchIPs(form);
    if (e.target.name==='auth') {
      const needsPassword=e.target.value==='password';
      form.querySelector('[data-ssh-password]').hidden=!needsPassword;
      form.elements.password.required=needsPassword;
    }
    return;
  }
  if (e.target.id==='log-hours' && e.target.validity.valid) logHours=Number(e.target.value)||24;
  if (page === 'reports' && ['filter', 'days'].includes(e.target.name)) {
    if (e.target.name === 'days') days = Number(e.target.value);
    else filter = e.target.value;
    safe(() => load());
  }
});
document.addEventListener('submit', (e) => {
  e.preventDefault();
  const form = e.target,
    formData=new FormData(form),
    d = Object.fromEntries(formData);
  safe(async () => {
    if (form.dataset.telemetryPanel) {
      const status=form.querySelector('[role=status]');
      try {
        const result=await api('telemetry-settings',{panel:form.dataset.telemetryPanel,url:d.url,key:d.key,enabled:d.enabled==='on'});
        form.elements.url.value='';
        form.elements.key.value='';
        status.textContent=result.message;
      } catch (error) { status.textContent=error.message; }
      return;
    }
    const formName=form.getAttribute('id')||'';
    if (formName==='manual-replace-form') {
      manualPage=0;
      await act('cdn',{cmd:'manual-replace',value:d.value,confirm:true});
      return;
    }
    if (formName==='server-switch-form' && switchDraft) {
      const {id,source,revision,ip:recordIp,record,dns,servers}=switchDraft;
      const serverId=Number(d.serverId), target=servers.find(s=>s.id===serverId);
      if (confirm('پروفایل '+cfg.nodes[id].name+' به '+target.name+' منتقل شود؟\n'+dns+' → '+d.ip)) {
        await act('server-switch',{...d,id,source,revision,recordIp,record,serverId,confirm:true});
        switchDraft=null;
      }
      return;
    }
    if (formName==='cdn-emergency-form') {
      await act('cdn',{cmd:'emergency',domain:form.dataset.domain,value:d.host});
      return;
    }
    if (formName==='cdn-emergency-restore-form') {
      const {domain,host}=form.dataset;
      const ip=d.ip.trim();
      if (confirm('رکورد '+domain+' به A با IP '+ip+' تغییر کند؟')) {
        await act('cdn',{cmd:'emergency-restore',domain,host,value:ip,confirm:true});
      }
      return;
    }
    if (formName==='float-scan-form') {
      const checks=formData.getAll('checks');
      if (!checks.length) throw Error('حداقل یکی از تست‌های آپلود، دانلود یا جیتر را انتخاب کنید.');
      const probe=form.dataset.probe;
      if (d.selection==='manual' && !probe) throw Error('ابتدا اتصال سرور را بررسی کنید.');
      if (confirm('برای رسیدن به '+d.count+' IP سالم، حداکثر '+d.budget+' شناور هزینه‌دار در '+d.loc+
        ' ساخته شود؟ بعد از رسیدن به هدف یا نزدیک شدن به پایان ساعت اول، فقط IPهای قرمزِ تأییدشدهٔ همین دور حذف می‌شوند.')) {
        floatScanOffset=0;
        const {id,entry,loc,count,budget,selection}=d;
        await act('float-scan-start',{id,entry,loc,count,budget,selection,ssh:floatScanSsh(form),probe,checks,
          retestFiltered:formData.has('retestFiltered'),confirm:true});
      }
      return;
    }
    if (formName==='float-test-form') {
      const checks=formData.getAll('checks');
      if (!checks.length) throw Error('حداقل یک آزمون Live را انتخاب کنید.');
      await act('float-pool-test',{fid:Number(form.dataset.fid),ip:form.dataset.ip,checks,target:d.target,
        assigned:form.dataset.assigned==='yes',confirm:true});
      return;
    }
    if (formName==='float-rotate-form') {
      await act('float-rotate-manual',{id:form.dataset.node,ip:form.dataset.current,fid:Number(d.fid),confirm:true});
      return;
    }
    if (formName==='float-profile-form') {
      if (d.policy==='delete' && !confirm('پس از دو تست مستقل با الگوی فیلتری، شناور قدیمی از سرور جدا و در هتزنر حذف شود؟')) return;
      await act('float-profile',{...d,confirm:true});
      refreshStockDns();
      return;
    }
    if (formName.startsWith('inventory-') || formName==='terminal-open') { await hostSubmit(form,formName,d); return; }
    switch (formName) {
      case 'login':
        csrf = (await api('login', d)).csrf;
        form.reset();
        await load(true);
        break;
      case 'profile': {
        let profile;
        try {
          const bytes = new Uint8Array(await d.file.arrayBuffer());
          const key = await crypto.subtle.importKey(
            'raw',
            Uint8Array.from(atob(d.key.trim()), (c) => c.charCodeAt(0)),
            'AES-GCM',
            false,
            ['decrypt'],
          );
          profile = JSON.parse(
            new TextDecoder().decode(
              await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes.slice(0, 12) }, key, bytes.slice(12)),
            ),
          );
        } catch {
          throw Error('فایل یا کلید تنظیمات صحیح نیست.');
        }
        await act('profile', { profile });
        break;
      }
      case 'nodeForm':
        if (d.edge === '1' && d.rebootOnOutage === '1' && !cfg.nodes[d.id]?.rebootOnOutage &&
          !confirm('ری‌بوت خودکار این سرور در قطعی کامل فعال شود؟ راه‌اندازی مجدد کل سرور باعث قطع اتصال‌های فعال می‌شود.')) return;
        if (
          d.mode === 'live' &&
          !confirm('آزمون اتصال انجام می‌شود. در صورت موفقیت عملیات خودکار برای این سرور فعال شود؟')
        )
          return;
        await saveNode(d.id,{...d,hosts:d.hosts.trim().split(/\r?\n/)});
        break;
      case 'connections':
        if (!confirm('اتصال‌ها ذخیره و سرورهای خودکار به حالت فقط گزارش برگردند؟')) return;
        d.zones = Array.from(form.querySelectorAll('.zone'), (_, i) => ({
          domain: d['domain' + i],
          id: d['zone' + i],
          token: d['token' + i],
        }));
        await act('connections', d);
        break;
      case 'add':
      case 'scan':
        if (form.id==='add') manualPage=0;
        await act('cdn', { cmd: form.id, value: d.value });
        break;
    }
  }, e.submitter);
});
safe(async () => {
  const session = await api('session');
  if (!session) return;
  csrf = session.csrf;
  await load(true);
});
let lastDisplayPoll = 0;
setInterval(() => {
  if (csrf && !document.hidden && !busy && page==='settings' && $('#automation-control')) {
    api('automation-status').then(result=>{
      if (busy || page!=='settings' || !$('#automation-control') || result.automation===data.automation) return;
      data.automation=result.automation;
      renderAutomationBadge();
      $('#automation-control').innerHTML=automationControl();
    }).catch(()=>{});
    return;
  }
  if (
    csrf &&
    !document.hidden &&
    !busy &&
    !modal.open &&
    page !== 'hosts' &&
    page !== 'switches' &&
    page !== 'settings' &&
    !document.activeElement.matches('select,input,textarea') &&
    Date.now() - lastDisplayPoll >= ((page === 'servers' && Object.values(data?.jobs || {}).some((job) => job.reboot)) ||
      (page==='stock' && (data?.floatScan?.queued || data?.floatScan?.freeDeleting?.length ||
        Object.keys(data?.floatScan?.verification||{}).length ||
        (data?.floatScan?.run?.stage && !['done','hold'].includes(data.floatScan.run.stage)))) ||
      (page==='cdn' && (data?.cdn.active || (!data?.cdn.manual?.paused && data?.cdn.manualQueue?.length))) ? 4800 : 14800)
  ) {
    lastDisplayPoll = Date.now();
    load().catch((e) => toast(e.message, true));
  }
}, 5000);
