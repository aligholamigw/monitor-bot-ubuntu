'use strict';

const hostView = {
  hosts: [], stats: new Map(), errors: new Map(), history: new Map(), pending: new Set(),
  query: '', offset: {1:0,2:0}, checked: 0, loading: false, controller: null, ticket: 0,
  available: false, drag: null, batchSize: 0
};
const hostPageSize = 8;
const hostPanels = [1,2];
const hostFolded = new Set((()=>{
  try {
    const stored=JSON.parse(localStorage.getItem('monitor-host-folded')||'[]');
    return Array.isArray(stored)?stored.filter((key)=>typeof key==='string'):[];
  } catch { return []; }
})());
let hostProof = null;
let activeTerminal = null;
let terminalAssets = null;

const hostResult = (id) => hostView.hosts.find((host) => host.id === id);
const hostPanel = (host) => Number(host.panel)===2?2:1;
const hostMatches = (panel) => hostView.hosts.filter((h) => hostPanel(h)===panel && [h.name,h.ip,h.user].some((s) =>
  s.toLocaleLowerCase().includes(hostView.query.toLocaleLowerCase())));
const visibleHosts = (panel) => hostMatches(panel).slice(hostView.offset[panel],hostView.offset[panel]+hostPageSize);
const sampledHosts = () => hostPanels.filter((panel)=>!hostFolded.has('panel-'+panel))
  .flatMap(visibleHosts).filter((host)=>!hostFolded.has(host.id));
const hostIsVisible = () => page === 'hosts' && !!csrf && !document.hidden && !$('#shell').hidden;

function hostRate(bytes) {
  if (bytes === null || bytes === undefined) return '—';
  if (bytes >= 1000000) return num(bytes/1000000) + ' MB/s';
  if (bytes >= 1000) return num(bytes/1000) + ' KB/s';
  return num(bytes) + ' B/s';
}

function hostUptime(seconds) {
  if (!Number.isFinite(seconds)) return '—';
  if (seconds >= 86400) return num(Math.floor(seconds/86400))+' روز';
  if (seconds >= 3600) return num(Math.floor(seconds/3600))+' ساعت';
  return num(Math.floor(seconds/60))+' دقیقه';
}

function hostRing(label,value,tone) {
  const fill = Number.isFinite(value) ? Math.max(0,Math.min(100,value)) : 0;
  const display = Number.isFinite(value) ? num(value)+'٪' : '—';
  const level=fill>=90?' critical':fill>=75?' elevated':'';
  return '<div class="host-meter"><div class="host-gauge '+tone+level+'" style="--meter:'+fill+'%" role="img" aria-label="'+
    esc(label+' '+display)+'"><strong>'+ltr(display)+'</strong></div><span>'+label+'</span></div>';
}

function hostTrend(id) {
  const all=hostView.history.get(id)||[];
  const rows=all.filter(p=>Number.isFinite(p.rx)&&Number.isFinite(p.tx));
  const latest=rows.at(-1);
  const head='<div class="net-key"><strong>ترافیک شبکه</strong><span class="rx">دریافت</span><span class="tx">ارسال</span></div>';
  if (rows.length<2) return head+'<div class="net-wait">'+(latest?'در انتظار نمونهٔ دوم برای رسم نمودار':'در انتظار نمونهٔ شبکه')+'</div>';
  const start=rows[0].at, elapsed=latest.at-start;
  const values=rows.flatMap(p=>[p.rx,p.tx]);
  const min=Math.min(...values),max=Math.max(...values),pad=Math.max((max-min)*.15,max*.01,1);
  const low=Math.max(0,min-pad),high=max+pad;
  const paths=['rx','tx'].map(k=>{
    const points=rows.map(p=>[((p.at-start)*310/elapsed+5).toFixed(1),(76-68*(p[k]-low)/(high-low)).toFixed(1)]);
    return '<polyline class="'+k+'" points="'+points.join(' ')+'"/>'+points.map(([x,y],i)=>
      '<circle class="'+k+'" cx="'+x+'" cy="'+y+'" r="'+(i===rows.length-1?3:1.7)+'"><title>'+date(rows[i].at,false)+' · '+hostRate(rows[i][k])+'</title></circle>').join('');
  }).join('');
  return head+'<div class="net-chart" dir="ltr"><div class="net-scale">'+ltr(hostRate(high))+ltr(hostRate(low))+'</div>'+
    '<svg viewBox="0 0 320 84" preserveAspectRatio="none" role="img" aria-label="نرخ دریافت و ارسال شبکه">'+
    '<path d="M5 8H315 M5 42H315 M5 76H315"/>'+paths+'</svg></div><div class="net-times">'+
    '<span>اکنون</span><span>'+num(elapsed)+' ثانیه پیش</span></div>';
}

function hostMetric(key,title,bytes) {
  const glyph={rx:'M12 4v16m-7-7 7 7 7-7',tx:'M12 20V4m-7 7 7-7 7 7',read:'M4 16h16v5H4zM12 3v9m-4-4 4 4 4-4',write:'M4 16h16v5H4zM12 12V3m-4 4 4-4 4 4'}[key];
  return '<div class="'+key+'"><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="'+glyph+'"/></svg>'+title+'</dt><dd>'+ltr(hostRate(bytes))+'</dd></div>';
}

function hostFoldButton(key,closed,label) {
  return '<button type="button" class="host-expand" data-do="inventory-fold" data-id="'+esc(key)+
    '" aria-label="'+esc((closed?'باز کردن ':'جمع کردن ')+label)+'" aria-expanded="'+(!closed)+'">'+
    (closed?'‹':'⌄')+'</button>';
}

function hostCard(host) {
  const sample = hostView.stats.get(host.id) || {};
  const pending=hostView.pending.has(host.id);
  const error=hostView.errors.get(host.id);
  const closed=hostFolded.has(host.id);
  const age=sample.at?Math.max(0,Math.floor(Date.now()/1000)-sample.at):null;
  const status = !sample.at && pending ? tag('در حال دریافت','warn')
    : error ? tag('خطای اتصال','bad') : age===null ? tag('در انتظار') : age>70 ? tag('نمونهٔ قدیمی','warn') : tag('متصل','good');
  return `<article class="host-card ${pending?'is-updating':''} ${closed?'is-folded':''}" data-host-id="${esc(host.id)}" aria-busy="${pending}">
    <div class="host-card-top">
      <button type="button" class="host-grip" draggable="true" data-drag-host="${esc(host.id)}" data-do="inventory-edit" data-id="${esc(host.id)}" aria-label="جابه‌جایی یا مدیریت ${esc(host.name)}">⠿</button>
      <div class="host-identity"><h3>${esc(host.name)}</h3><small>${ltr(host.ip+' · '+host.port)}</small></div>
      ${status}${hostFoldButton(host.id,closed,host.name)}
    </div>
    ${closed?'':`<div class="host-card-usage ${pending && !sample.at?'host-skeleton':''}">
      <div class="host-meters">${hostRing('پردازنده',sample.cpu,'cpu')}${hostRing('رم',sample.ram,'ram')}</div>
      <dl class="host-rates">
        ${hostMetric('rx','دریافت',sample.rx)}${hostMetric('tx','ارسال',sample.tx)}
        ${hostMetric('read','خواندن دیسک',sample.read)}${hostMetric('write','نوشتن دیسک',sample.write)}
      </dl>
    </div>
    ${hostTrend(host.id)}
    <div class="host-card-note ${error?'bad':''}">${error ? esc(error)+(sample.at?' · آخرین نمونه '+date(sample.at,false):'')
      : 'زمان روشن‌بودن ' + hostUptime(sample.uptime) + (sample.at ? ' · '+date(sample.at,false) : '')}</div>
    <div class="host-bind">${host.node?esc(cfg.nodes[host.node]?.name||'پیوند نیازمند بررسی')+' · '+ltr(cfg.nodes[host.node]?.dns):host.entry?'کانفیگ ثبت شد · بدون پیوند پایش':'بدون پیوند پایش'} ${btn('پیوند و کانفیگ','inventory-link',host.id)}</div>
    <div class="host-card-actions">
      ${btn(host.shell?'SSH سریع':'ورود SSH','inventory-terminal',host.id,'primary')}
      ${btn('تاریخچه','inventory-history',host.id)}${btn('تازه‌سازی','inventory-one',host.id)}${btn('مدیریت','inventory-edit',host.id)}${btn('ری‌بوت','inventory-reboot',host.id,'danger')}
    </div>`}
  </article>`;
}

function hostGroup(panel) {
  const matches=hostMatches(panel);
  const hosts=visibleHosts(panel);
  const closed=hostFolded.has('panel-'+panel);
  const offset=hostView.offset[panel];
  const name='پنل '+num(panel);
  const connected=matches.filter((h)=>!hostView.errors.has(h.id) && Date.now()/1000-(hostView.stats.get(h.id)?.at||0)<=70).length;
  const paging=matches.length>hostPageSize?'<div class="host-pages">'+
    (offset?btn('قبلی','inventory-prev',panel):'')+
    '<span>'+num(offset+1)+' تا '+num(offset+hosts.length)+' از '+num(matches.length)+'</span>'+
    (offset+hosts.length<matches.length?btn('بعدی','inventory-next',panel):'')+'</div>':'';
  const content=hosts.length?'<div class="host-grid">'+hosts.map(hostCard).join('')+'</div>'+paging:
    '<div class="host-drop-empty">'+(hostView.query?'نتیجه‌ای در این پنل نیست':'سرور را به این بخش بکشید')+'</div>';
  return `<section class="host-group" data-host-group="${panel}">
    <header class="host-group-head"><div><h2>${name}</h2><span>${num(matches.length)} سرور · ${num(connected)} متصل</span></div>
    ${hostFoldButton('panel-'+panel,closed,name)}</header>${closed?'':content}</section>`;
}

function hostCards() {
  if (hostView.loading && !hostView.hosts.length) {
    return '<div class="host-layout" role="status" aria-label="در حال دریافت فهرست">'+hostPanels.map(()=>
      '<div class="host-group host-list-skeleton"><i></i><i></i><i></i></div>').join('')+'</div>';
  }
  const empty=!hostView.hosts.length?'<div class="host-empty"><h2>هنوز سروری ثبت نشده است</h2></div>':'';
  return empty+'<div class="host-layout">'+hostPanels.map(hostGroup).join('')+'</div>';
}

function inventoryPage() {
  return `<section class="host-overview">
    <div class="host-intro"><div><h2>آمار سرورها</h2><p>تاریخچهٔ سه‌روزهٔ پاسارگارد و دوکو · اتصال SSH برای مدیریت سرورها</p></div>
      <div class="row">${btn('اتصال اشتراک‌ها','inventory-subs')}${btn('＋ افزودن سرور','inventory-add','','primary')}</div></div>
    <div id="telemetry-sources"></div>
    <h2>سرورهای ثبت‌شده با SSH</h2>
    <div class="host-toolbar"><label><span>جست‌وجوی سرور</span><input id="host-search" type="search" autocomplete="off" placeholder="نام یا آدرس IP" value="${esc(hostView.query)}"></label>
      <span id="host-count">${num(hostView.hosts.length)} سرور</span>
      <span id="host-activity" role="status"></span></div>
    <div id="host-loadmeter" hidden></div>
    <div id="host-results">${hostCards()}</div>
  </section>`;
}

function drawHosts() {
  if (page!=='hosts' || !$('#host-results') || hostView.drag) return;
  const focused=$('#host-results').contains(document.activeElement)?document.activeElement.dataset:null;
  $('#host-results').innerHTML=hostCards();
  if (focused?.do) {
    const target=Array.from($('#host-results').querySelectorAll('[data-do]')).find(
      (button)=>button.dataset.do===focused.do && button.dataset.id===focused.id);
    target?.focus({preventScroll:true});
  }
  $('#host-count').textContent=num(hostView.hosts.length)+' سرور';
  $('#host-activity').textContent=hostView.pending.size ? 'دریافت آمار · '+num(hostView.batchSize-hostView.pending.size)+' از '+num(hostView.batchSize)
    : hostView.checked ? 'آخرین بررسی '+date(hostView.checked,false) : '';
  const meter=$('#host-loadmeter');
  meter.hidden=!hostView.pending.size;
  meter.innerHTML=hostView.pending.size?'<progress aria-label="پیشرفت دریافت آمار" value="'+
    (hostView.batchSize-hostView.pending.size)+'" max="'+hostView.batchSize+'"></progress>':'';
}

function stopHostReads() {
  hostView.ticket++;
  hostView.controller?.abort();
  hostView.controller=null;
  hostView.pending.clear();
}

async function refreshHosts(ids = sampledHosts().map((host)=>host.id),manual=false) {
  if (!hostIsVisible() || !ids.length || hostView.drag) return;
  stopHostReads();
  const ticket=hostView.ticket;
  const controller=new AbortController();
  hostView.controller=controller;
  hostView.batchSize=ids.length;
  hostView.pending=new Set(ids);
  drawHosts();
  try {
    for (let i=0;i<ids.length && hostIsVisible() && ticket===hostView.ticket;i+=4) {
      const batch=ids.slice(i,i+4);
      try {
        const response=await api('inventory-sample',{ids:batch,manual},controller.signal);
        if (ticket!==hostView.ticket || !hostIsVisible()) return;
        if (response.automationPaused) return;
        for (const id of batch) {
          const sample=response.samples[id];
          if (sample && !sample.error) {
            hostView.stats.set(id,sample);
            hostView.errors.delete(id);
            const history=hostView.history.get(id) || [];
            if (history.at(-1)?.at!==sample.at && Number.isFinite(sample.rx) && Number.isFinite(sample.tx)) {
              hostView.history.set(id,[...history.filter(p=>sample.at-p.at<=600 && p.iface===sample.iface && (!Number.isFinite(p.uptime)||p.uptime<=sample.uptime) && sample.at-history.at(-1).at<=75).slice(-23),sample]);
            }
          } else hostView.errors.set(id,sample?.error || 'نمونه‌ای دریافت نشد.');
          hostView.pending.delete(id);
        }
      } catch (error) {
        if (controller.signal.aborted || ticket!==hostView.ticket) return;
        for (const id of batch) {
          hostView.errors.set(id,error.message);
          hostView.pending.delete(id);
        }
      }
      drawHosts();
    }
    if (ticket===hostView.ticket) hostView.checked=Math.floor(Date.now()/1000);
  } finally {
    if (ticket===hostView.ticket) {
      hostView.pending.clear();
      hostView.controller=null;
      drawHosts();
    }
  }
}

async function openInventory() {
  stopHostReads();
  hostView.loading=true;
  hostView.available=false;
  const ticket=hostView.ticket;
  render();
  refreshTelemetry();
  try {
    const result=await api('inventory-list');
    if (page!=='hosts' || ticket!==hostView.ticket) return;
    hostView.hosts=result.hosts;
    hostView.available=true;
    if (telemetryCache) telemetryNodes();
    hostView.offset={1:0,2:0};
    hostView.loading=false;
    drawHosts();
    refreshHosts();
  } finally {
    if (ticket===hostView.ticket) {
      hostView.loading=false;
      drawHosts();
    }
  }
}

let hostSearchTimer;
document.addEventListener('input',(e)=>{
  if (e.target.id!=='host-search') return;
  hostView.query=e.target.value.trim();
  hostView.offset={1:0,2:0};
  stopHostReads();
  drawHosts();
  clearTimeout(hostSearchTimer);
  hostSearchTimer=setTimeout(()=>refreshHosts(),350);
});
document.addEventListener('visibilitychange',()=>{
  if (page!=='hosts') return;
  if (document.hidden) {
    if (hostView.controller) stopHostReads();
  } else if (!modal.open && hostView.available) refreshHosts();
});
setInterval(()=>{
  if (hostIsVisible() && hostView.available && !modal.open && !hostView.controller) refreshHosts();
},25000);

async function moveHost(id,panel,before=null) {
  stopHostReads();
  const result=await api('inventory-move',{id,panel,before});
  hostView.hosts=result.hosts;
  for (const group of hostPanels) {
    if (hostView.offset[group]>=hostMatches(group).length) hostView.offset[group]=0;
  }
  modal.close();
  drawHosts();
  refreshHosts(sampledHosts().filter((h)=>!hostView.stats.has(h.id)).map((h)=>h.id));
}

function clearHostDrop() {
  for (const el of document.querySelectorAll('.host-drop-target,.host-drop-before,.host-dragging')) {
    el.classList.remove('host-drop-target','host-drop-before','host-dragging');
  }
}
document.addEventListener('dragstart',(event)=>{
  const handle=event.target.closest('[data-drag-host]');
  if (!handle || page!=='hosts') return;
  hostView.drag=handle.dataset.dragHost;
  stopHostReads();
  event.dataTransfer.effectAllowed='move';
  event.dataTransfer.setData('text/plain',hostView.drag);
  handle.closest('.host-card').classList.add('host-dragging');
});
document.addEventListener('dragover',(event)=>{
  const group=event.target.closest('[data-host-group]');
  if (!hostView.drag || !group) return;
  event.preventDefault();
  event.dataTransfer.dropEffect='move';
  for (const el of document.querySelectorAll('.host-drop-target,.host-drop-before')) {
    el.classList.remove('host-drop-target','host-drop-before');
  }
  group.classList.add('host-drop-target');
  const card=event.target.closest('[data-host-id]');
  if (card?.dataset.hostId!==hostView.drag) card?.classList.add('host-drop-before');
});
document.addEventListener('drop',(event)=>{
  const group=event.target.closest('[data-host-group]');
  if (!hostView.drag || !group) return;
  event.preventDefault();
  const id=hostView.drag;
  const before=event.target.closest('[data-host-id]')?.dataset.hostId||null;
  hostView.drag=null;
  clearHostDrop();
  if (before===id) { refreshHosts(); return; }
  safe(()=>moveHost(id,Number(group.dataset.hostGroup),before));
});
document.addEventListener('dragend',()=>{
  if (!hostView.drag) return;
  hostView.drag=null;
  clearHostDrop();
  refreshHosts();
});

function hostWizard(host={}) {
  hostProof=null;
  dialog('افزودن سرور',
    `<div class="host-steps"><b aria-current="step">۱. مقصد SSH</b><span>۲. تأیید اتصال</span></div>
    <form id="inventory-inspect" class="host-form">
      <div class="fields"><label>نام نمایشی<input name="name" value="${esc(host.name)}" maxlength="80" required></label>
      <label>آدرس IP<input name="ip" value="${esc(host.ip)}" placeholder="IPv4 یا IPv6" spellcheck="false" required></label>
      <label>کاربر SSH<input name="user" value="${esc(host.user||'root')}" autocomplete="off" required></label>
      <label>پورت SSH<input name="port" type="number" min="1" max="65535" value="${esc(host.port||22)}" required></label></div>
      <div class="actions"><button class="primary">دریافت اثرانگشت</button>${btn('انصراف','close')}</div>
    </form>`);
}

function hostConfirm(proof) {
  hostProof=proof;
  dialog('تأیید اتصال '+esc(proof.host.name),
    `<div class="host-steps"><span>✓ مقصد SSH</span><b aria-current="step">۲. تأیید اتصال</b></div>
    <div class="host-fingerprint"><small>${ltr(proof.host.ip+' · '+proof.host.port)}</small><strong>${ltr(proof.fingerprint)}</strong></div>
    <p>از کنسول مطمئن سرور، دستور زیر را بزنید و اثرانگشت را مقایسه کنید.</p>
    <div class="host-command"><code>${ltr('ssh-keygen -lf '+proof.file)}</code>${btn('کپی','copy','ssh-keygen -lf '+proof.file)}</div>
    <form id="inventory-enroll" class="host-form">
      <label class="host-checkbox"><input type="checkbox" name="confirmed" required> اثرانگشت را بررسی کردم و یکسان است.</label>
      <label>رمز SSH<input name="password" type="password" autocomplete="new-password" required></label>
      ${shellConsent()}
      <div class="actions"><button class="primary">ثبت و آزمون اتصال</button>${btn('بازگشت','inventory-back')}</div>
    </form>`);
}

async function hostAction(op,id) {
  const host=hostResult(id);
  switch (op) {
    case 'inventory-fold':
      const opening=hostFolded.has(id);
      if (opening) hostFolded.delete(id); else hostFolded.add(id);
      try { localStorage.setItem('monitor-host-folded',JSON.stringify([...hostFolded])); } catch {}
      stopHostReads();
      drawHosts();
      if (opening) {
        const ids=id.startsWith('panel-')?visibleHosts(Number(id.slice(6))).filter((h)=>!hostFolded.has(h.id)).map((h)=>h.id):[id];
        refreshHosts(ids);
      }
      return;
    case 'inventory-move-panel':
      if (host) await moveHost(id,hostPanel(host)===1?2:1);
      return;
    case 'inventory-subs':
      stopHostReads();
      modal.close();
      page='settings';
      await load(true);
      $('#subscription-settings')?.scrollIntoView({block:'start'});
      return;
    case 'inventory-link': return linkHost(host,await api('inventory-catalog'));
    case 'inventory-add': return hostWizard();
    case 'inventory-back': return hostWizard(hostProof?.host);
    case 'inventory-one': refreshHosts([id],true); return;
    case 'inventory-history': return showTelemetry('ssh:'+id,host?.name||'سرور');
    case 'inventory-prev':
    case 'inventory-next':
      hostView.offset[id]+=op==='inventory-prev'?-hostPageSize:hostPageSize;
      drawHosts();
      refreshHosts(); return;
    case 'inventory-edit':
      if (!host) return;
      dialog('مدیریت '+esc(host.name),`<form id="inventory-rename" class="host-form">
        <input type="hidden" name="id" value="${esc(id)}">
        <label>نام نمایشی<input name="name" value="${esc(host.name)}" maxlength="80" required></label>
        <div class="actions"><button class="primary">ذخیرهٔ نام</button>
        ${btn('انتقال به پنل '+num(hostPanel(host)===1?2:1),'inventory-move-panel',id)}
        ${host.shell?btn('لغو ورود سریع','inventory-revoke',id):''}
        ${btn('حذف سرور','inventory-remove',id,'danger')}</div></form>`);
      return;
    case 'inventory-revoke':
      if (!confirm('کلید ترمینال از سرور و پنل حذف شود؟')) return;
      await api(op,{id,confirm:true}); modal.close(); return openInventory();
    case 'inventory-reboot': {
      const preview=await api('inventory-reboot-preview',{id});
      if (confirm(preview.message)) {
        const result=await api(op,{id,confirm:preview.token});
        toast(result.message);
      }
      return;
    }
    case 'inventory-remove':
      if (!host || !confirm('«'+host.name+'» و کلید محلی مانیتورینگ آن حذف شود؟')) return;
      await api(op,{id});
      hostView.stats.delete(id);
      hostView.errors.delete(id);
      hostView.history.delete(id);
      modal.close();
      await openInventory();
      return;
    case 'inventory-terminal':
      if (!host) return;
      if (!host.shell) return promptTerminal(host);
      stopHostReads();
      dialog('ورود سریع', '<div id="terminal-open">اتصال به '+esc(host.name)+'…</div>');
      return openTerminal(host,null);
  }
}

async function hostSubmit(form,formName,values) {
  if (formName.startsWith('inventory-sub-')) {
    return updateSubscription(values.panel,values.url);
  }
  if (formName==='inventory-bind') {
    const target=hostResult(values.id);
    if (values.policy!=='off') {
      const warning={audit:'فقط آزمایش و گزارش',release:'آزادسازی خودکار شناور سالم',delete:'آزادسازی سالم و حذف دائمی شناور با دو تست فیلتری از هتزنر'}[values.policy];
      if (!confirm(target.name+' • '+warning+'\nکانفیگ خصوصی برای تست به سرویس Live ربات ارسال می‌شود. در صورت استفاده از HTTP، مسیر ارسال رمزگذاری نمی‌شود. این آدرس‌ها باید فقط متعلق به همین سرویس باشند. ادامه می‌دهید؟')) return;
    }
    await api('inventory-link',{...values,confirm:true});
    modal.close(); toast('پیوند ذخیره شد.'); return openInventory();
  }
  if (formName==='inventory-inspect') {
    hostConfirm(await api(formName,values));
    return;
  }
  if (formName==='inventory-enroll') {
    const proof=hostProof;
    if (!proof) throw Error('مرحلهٔ بررسی کلید میزبان را دوباره انجام دهید.');
    const password=values.password;
    form.elements.password.value='';
    const result=await api(formName,{...proof.host,hostKey:proof.key,fingerprint:proof.fingerprint,
      confirmed:values.confirmed==='on',shell:values.shell==='on',password});
    hostView.stats.set(result.host.id,result.sample);
    modal.close();
    toast('سرور ثبت شد و خواندن آمار تأیید شد.');
    await openInventory();
    return;
  }
  if (formName==='terminal-open') {
    const password=values.password;
    form.elements.password.value='';
    const host=hostResult(values.id);
    if (values.shell==='on') {
      await api('inventory-shell',{id:host.id,password,confirm:true});
      host.shell=true;
      drawHosts();
    }
    await openTerminal(host,host.shell?null:password);
    return;
  }
  await api(formName,values);
  modal.close();
  await openInventory();
}

function loadTerminalAssets() {
  if (terminalAssets) return terminalAssets;
  terminalAssets=Promise.all([['link','/vendor/xterm.css'],['script','/vendor/xterm.js']].map(([type,url])=>
    new Promise((resolve,reject)=>{
      const el=document.createElement(type);
      if (type==='link') { el.rel='stylesheet'; el.href=url; } else { el.src=url; }
      el.onload=resolve;
      el.onerror=()=>{ el.remove(); reject(Error('بارگذاری ترمینال ناموفق بود.')); };
      document.head.append(el);
    }))).catch((error)=>{ terminalAssets=null; throw error; });
  return terminalAssets;
}

function shellConsent() {
  return '<label class="host-checkbox"><input type="checkbox" name="shell"> فعال‌سازی ورود سریع با کلید جداگانه</label><small>رمز ذخیره نمی‌شود. با فعال‌سازی، هر کس به حساب مدیریت پنل دسترسی داشته باشد می‌تواند با همین کاربر ترمینال باز کند. از بخش مدیریت قابل لغو است.</small>';
}

function promptTerminal(host) {
  stopHostReads();
  dialog('ورود SSH به '+esc(host.name),
    `<p>${ltr(host.user+'@'+host.ip+' · '+host.port)}</p>
     <form id="terminal-open" class="host-form"><input name="id" type="hidden" value="${esc(host.id)}">
       <label>رمز SSH این نشست<input name="password" type="password" autocomplete="new-password" required></label>
       ${shellConsent()}<div class="actions"><button class="primary">باز کردن ترمینال</button>${btn('انصراف','close')}</div>
     </form>`);
}

function terminalB64(bytes) {
  return btoa(Array.from(bytes,(byte)=>String.fromCharCode(byte)).join(''));
}

function terminalSend(current,bytes) {
  if (activeTerminal!==current || current.closed) return;
  if (current.input.length+bytes.length>32768) {
    $('#terminal-state').textContent='حجم ورودی زیاد است. آن را در چند بخش ارسال کنید.';
    return;
  }
  for (const byte of bytes) current.input.push(byte);
  if (!current.inFlight) {
    clearTimeout(current.timer);
    current.timer=setTimeout(()=>terminalPoll(current),40);
  }
}

async function terminalPoll(current) {
  if (activeTerminal!==current || current.closed || current.inFlight) return;
  if (document.hidden) { current.timer=setTimeout(()=>terminalPoll(current),1000); return; }
  current.inFlight=true;
  try {
    const response=await api('terminal-exchange',{session:current.session,input:terminalB64(current.input.splice(0)),
      cols:current.term.cols,rows:current.term.rows});
    if (activeTerminal!==current) return;
    if (response.output) {
      current.term.write(Uint8Array.from(atob(response.output),(x)=>x.charCodeAt(0)));
      $('#terminal-state').textContent='نشست SSH';
    }
    if (response.closed) endTerminal(current,'نشست SSH بسته شد.');
  } catch (error) {
    if (activeTerminal===current) endTerminal(current,error.message);
  } finally {
    current.inFlight=false;
    if (activeTerminal===current && !current.closed) current.timer=setTimeout(()=>terminalPoll(current),current.input.length?30:650);
  }
}

function endTerminal(current,message='') {
  if (!current.closed) {
    current.closed=true;
    clearTimeout(current.timer);
    current.resize.disconnect();
    api('terminal-close',{session:current.session}).catch(()=>{});
  }
  if (message && $('#terminal-state')) $('#terminal-state').textContent=message;
}

async function openTerminal(host,password) {
  if (!host) throw Error('سرور پیدا نشد.');
  await loadTerminalAssets();
  const form=$('#terminal-open');
  if (!modal.open || !form) return;
  const result=await api('terminal-open',{id:host.id,password});
  if (!modal.open || $('#terminal-open')!==form) {
    api('terminal-close',result).catch(()=>{});
    return;
  }
  modal.classList.add('terminal-dialog');
  dialog('SSH · '+esc(host.name),
    `<div class="terminal-toolbar"><span id="terminal-state" role="status">در حال اتصال</span>
     <div id="terminal-keys" class="row" dir="ltr">
     ${['Esc','Tab','Ctrl+C','↑','↓','چسباندن'].map((key,i)=>'<button type="button" data-term-key="'+i+'">'+key+'</button>').join('')}
     </div></div><div id="host-terminal" dir="ltr" aria-label="ترمینال SSH"></div>`);
  const term=new Terminal({cursorBlink:true,fontSize:13,fontFamily:'monospace',scrollback:1500,
    theme:{background:'#111c25',foreground:'#ecf7fa',cursor:'#70dec8'}});
  const screen=$('#host-terminal');
  term.open(screen);
  const encoder=new TextEncoder();
  const current={session:result.session,term,input:[],timer:null,inFlight:false,closed:false,resize:null};
  activeTerminal=current;
  current.resize=new ResizeObserver(()=>{
    const canvas=document.createElement('canvas').getContext('2d');
    canvas.font='13px monospace';
    const cols=Math.max(20,Math.floor((screen.clientWidth-18)/canvas.measureText('M').width));
    const rows=Math.max(8,Math.floor((screen.clientHeight-10)/17));
    term.resize(cols,rows);
  });
  current.resize.observe(screen);
  term.onData((value)=>terminalSend(current,encoder.encode(value)));
  term.onBinary((value)=>terminalSend(current,Uint8Array.from(value,(x)=>x.charCodeAt(0))));
  $('#terminal-keys').addEventListener('click',async (e)=>{
    const command=e.target.closest('[data-term-key]')?.dataset.termKey;
    if (command===undefined || current.closed) return;
    if (command==='5') {
      try { term.paste(await navigator.clipboard.readText()); }
      catch { $('#terminal-state').textContent='با منوی کیبورد متن را داخل ترمینال بچسبانید.'; }
    } else terminalSend(current,encoder.encode(['\x1b','\t','\x03','\x1b[A','\x1b[B'][+command]));
    term.focus();
  });
  term.focus();
  terminalPoll(current);
}

modal.addEventListener('close',()=>{
  hostProof=null;
  if (!activeTerminal) return;
  const current=activeTerminal;
  activeTerminal=null;
  endTerminal(current);
  current.term.dispose();
  modal.classList.remove('terminal-dialog');
});

function subscriptionPanel(catalog,p) {
  const sub=catalog?.subscriptions?.[p]||{};
  const matches=(catalog?.entries||[]).filter(x=>x.panel===p);
  const status=sub.at ? tag(num(matches.length)+' منطبق',matches.length?'good':'warn') : tag('منتظر اتصال','warn');
  const empty=sub.at?(sub.feedAt?'کانفیگ فعالی با نام، آدرس و پورت یکسان پیدا نشد.':'در انتظار فهرست سرورهای مانیتورینگ همین پنل.'):'';
  return '<section class="sub-connection" id="subscription-'+p+'"><div class="sub-head"><div><h3>پنل '+num(p[1])+'</h3>'+
    '<small>'+(sub.at?'آخرین دریافت '+date(sub.at):'لینک اشتراک خصوصی VLESS')+'</small></div>'+status+'</div>'+
    '<form class="host-form" id="inventory-sub-'+p+'"><input type="hidden" name="panel" value="'+p+'">'+
    secret('url','لینک اشتراک',{url:sub.at})+'<div class="actions"><button class="primary">'+
    (sub.at?'ثبت لینک جدید':'دریافت کانفیگ‌ها')+'</button>'+
    (sub.at?btn('به‌روزرسانی دستی','subscription-refresh',p):'')+'</div></form>'+
    '<div class="sub-status" role="status">'+(sub.error?'<p class="telemetry-warning">'+esc(sub.error)+'</p>':'')+'</div>'+
    (matches.length?'<details><summary>نمایش '+num(matches.length)+' کانفیگ فعال</summary>'+
      '<label class="sub-search">جست‌وجوی کانفیگ<input type="search" data-sub-search placeholder="نام یا دامنه"></label>'+
      '<div class="sub-list">'+matches.map(configDetails).join('')+'</div></details>':
      (empty?'<p class="telemetry-empty">'+empty+'</p>':''))+'</section>';
}

function subscriptionSettings(catalog) {
  return '<section class="panel" id="subscription-settings"><div class="bar"><div><h2>اشتراک‌های گوداپنل</h2>'+
    '<p>کانفیگ‌های فعالِ منطبق با مانیتورینگ هر پنل برای تست شناورها در دسترس‌اند.</p></div>'+tag('به‌روزرسانی روزانه','good')+
    '</div><div class="sub-connections">'+['p1','p2'].map(p=>subscriptionPanel(catalog,p)).join('')+'</div></section>';
}

async function updateSubscription(panel,url) {
  const region=$('#subscription-'+panel);
  const status=region?.querySelector('.sub-status');
  if (!status) return;
  status.textContent='در حال دریافت کانفیگ‌ها و تطبیق با مانیتورینگ…';
  try {
    const result=await api('inventory-refresh-sub',{panel,url});
    data.subscriptionsView=result;
    region.outerHTML=subscriptionPanel(result,panel);
    toast('اشتراک پنل '+num(panel.slice(1))+' به‌روز شد.');
  } catch (error) {
    status.textContent=error.message;
    status.classList.add('sub-error');
  }
}
document.addEventListener('input',event=>{
  if (!event.target.matches('[data-sub-search]')) return;
  const query=event.target.value.trim().toLowerCase();
  for (const row of event.target.closest('details').querySelectorAll('.sub-list .sub-detail')) {
    row.hidden=!row.textContent.toLowerCase().includes(query);
  }
});

function floatProfile(id,catalog) {
  const node=cfg.nodes[id];
  if (!node) return;
  const profile=catalog.profiles?.[id]||{};
  const choices=catalog.entries.filter(x=>node.hosts.includes(x.panel+':'+x.host));
  const options=Object.fromEntries(choices.map(x=>[x.id,'پنل '+num(x.panel[1])+' · '+x.host+':'+x.port+' · '+(x.name||'VLESS')]));
  dialog('کانفیگ تست '+esc(node.name),'<form class="host-form" id="float-profile-form">'+
    '<input type="hidden" name="id" value="'+esc(id)+'">'+
    '<label>کانفیگ اشتراک'+select('entry',{'':'انتخاب کنید',...options},profile.entry||'')+'</label>'+
    (choices.length?'':'<p class="telemetry-warning">اشتراک گوداپنل را دریافت کنید. دامنهٔ کانفیگ باید در پایش همین سرور ثبت شده باشد.</p>')+
    '<label>بعد از تست شناور قدیمی'+select('policy',{off:'خاموش',audit:'فقط تست و گزارش',release:'آزادسازی سالم‌ها',
      delete:'آزادسازی سالم‌ها و حذف فیلترشده‌ها'},profile.policy||'off')+'</label>'+
    '<p class="tip">آدرس قدیمی فقط در کانفیگ تست جایگزین می‌شود. آدرس سالم با همان نام به مخزن برمی‌گردد. پس از دو تست مستقلِ فیلتری، شناور لغو تخصیص و سپس حذف می‌شود.</p>'+
    '<div class="actions"><button class="primary">ذخیره</button>'+btn('اشتراک‌های گوداپنل','inventory-subs')+'</div></form>');
}
function configDetails(x) {
  return '<div class="sub-detail"><strong>'+esc(x.name||'VLESS')+'</strong>'+ltr(x.host+':'+x.port)+
    '<small>پایش '+num(x.panel[1])+' · '+(x.monitor.length?x.monitor.map(m=>esc(m.name)+' '+ltr(m.ip)).join('، '):'تطبیق فعالی یافت نشد')+'</small></div>';
}
function linkHost(host,catalog) {
  const server=data.inventory.servers?.find(s=>s.ip===host.ip);
  const suggested=server && entries().find(([,n])=>n.serverId===server.id)?.[0];
  const options=Object.fromEntries(entries().map(([id,n])=>[id,n.name+' · '+n.dns+(id===suggested?' ✓':'')]));
  dialog('پیوند '+esc(host.name),'<form class="host-form" id="inventory-bind">'+
    '<input type="hidden" name="id" value="'+esc(host.id)+'">'+
    '<label>سرور پایش‌شده'+select('node',{'':'بدون پیوند',...options},host.node??suggested??'')+'</label>'+
    '<small>'+(suggested?'پیشنهاد بر اساس IP اصلی هتزنر است. اثر انگشت هنگام ثبت بررسی می‌شود.':'اگر مقصد در فهرست نیست ابتدا آن را در پایش سرورها ثبت کنید.')+'</small>'+
    '<div id="sub-pick"></div><div id="sub-info"></div>'+
    '<label>شناورهای قبلی این سرور'+select('policy',{off:'خاموش',audit:'فقط تست و گزارش',release:'آزادسازی سالم‌ها',delete:'آزادسازی سالم‌ها و حذف دائمی فیلترشده‌ها'},host.policy||'off')+'</label>'+
    '<small>یک ساعت پس از کنار رفتن از DNS، آدرس قبلی با کانفیگ انتخابی روی پنج شبکه تست می‌شود. حذف دائمی به دو تست مستقل نیاز دارد. اگر نتیجه قطعی نباشد آدرس حفظ می‌شود.</small>'+
    '<div class="actions"><button class="primary">ذخیرهٔ پیوند</button>'+btn('مدیریت اشتراک‌ها','inventory-subs')+'</div></form>');
  const form=$('#inventory-bind');
  const update=()=>{
    const n=cfg.nodes[form.elements.node.value];
    const choices=catalog.entries.filter(x=>!n||n.hosts.includes(x.panel+':'+x.host));
    choices.sort((a,b)=>Number(b.monitor.some(m=>m.ip===host.ip))-Number(a.monitor.some(m=>m.ip===host.ip))||
      Number(b.monitor.length>0)-Number(a.monitor.length>0)||Number(a.panel[1]!==String(hostPanel(host)))-Number(b.panel[1]!==String(hostPanel(host))));
    const list=Object.fromEntries(choices.map(x=>[x.id,'پنل '+num(x.panel[1])+' · '+x.host+':'+x.port+' · '+x.name]));
    const preferred=choices.find(x=>x.id===host.entry)||choices.find(x=>x.monitor.some(m=>m.ip===host.ip))||(choices.length===1?choices[0]:null);
    $('#sub-pick').innerHTML='<label>کانفیگ تست'+select('entry',{'':'بدون کانفیگ',...list},preferred?.id||'')+'</label>';
    const show=()=>{
      const choice=choices.find(x=>x.id===form.elements.entry.value);
      $('#sub-info').innerHTML=choice?configDetails(choice):'<small>'+(choices.length?'برای دیدن نام مانیتورینگ، کانفیگ را انتخاب کنید.':'اشتراک را به‌روز کنید و آدرس‌های پایش را بررسی کنید.')+'</small>';
    };
    form.elements.entry.onchange=show;
    show();
  };
  form.elements.node.onchange=update;
  update();
}
