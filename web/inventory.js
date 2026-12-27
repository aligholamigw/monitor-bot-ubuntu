'use strict';

const hostView = {
  hosts: [], stats: new Map(), pending: new Set(), query: '', offset: 0, checked: 0, loading: false,
  controller: null, ticket: 0, available: false
};
const hostPageSize = 16;
let hostProof = null;
let activeTerminal = null;
let terminalAssets = null;

const hostResult = (id) => hostView.hosts.find((host) => host.id === id);
const hostMatches = () => hostView.hosts.filter((h) => [h.name,h.ip,h.user].some((s) =>
  s.toLocaleLowerCase().includes(hostView.query.toLocaleLowerCase())));
const visibleHosts = () => hostMatches().slice(hostView.offset,hostView.offset+hostPageSize);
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
  return '<div class="host-meter"><div class="host-gauge '+tone+'" style="--meter:'+fill+'%" role="img" aria-label="'+
    esc(label+' '+display)+'"><strong>'+ltr(display)+'</strong></div><span>'+label+'</span></div>';
}

function hostCard(host) {
  const sample = hostView.stats.get(host.id) || {};
  const status = hostView.pending.has(host.id) ? tag('در حال دریافت','warn')
    : sample.error ? tag('خطای اتصال','bad') : sample.at ? tag('متصل','good') : tag('در انتظار');
  return `<article class="host-card">
    <div class="host-card-top"><div><h3>${esc(host.name)}</h3><small>${ltr(host.user+'@'+host.ip+' · '+host.port)}</small></div>${status}</div>
    <div class="host-card-usage">
      <div class="host-meters">${hostRing('پردازنده',sample.cpu,'cpu')}${hostRing('رم',sample.ram,'ram')}</div>
      <dl class="host-rates">
        <div><dt>↓ دریافت</dt><dd>${ltr(hostRate(sample.rx))}</dd></div>
        <div><dt>↑ ارسال</dt><dd>${ltr(hostRate(sample.tx))}</dd></div>
        <div><dt>خواندن دیسک</dt><dd>${ltr(hostRate(sample.read))}</dd></div>
        <div><dt>نوشتن دیسک</dt><dd>${ltr(hostRate(sample.write))}</dd></div>
      </dl>
    </div>
    <div class="host-card-note">${sample.error ? esc(sample.error) : 'زمان روشن‌بودن ' + hostUptime(sample.uptime) +
      (sample.at ? ' · '+date(sample.at,false) : '')}</div>
    <div class="host-card-actions">
      ${btn('ورود SSH','inventory-terminal',host.id,'primary')}
      ${btn('تازه‌سازی','inventory-one',host.id)}${btn('مدیریت','inventory-edit',host.id)}
    </div>
  </article>`;
}

function hostCards() {
  const matches=hostMatches();
  const hosts=visibleHosts();
  if (!hosts.length) {
    return '<div class="host-empty"><h2>'+(hostView.loading?'در حال خواندن فهرست سرورها':
      matches.length?'صفحه خالی است':hostView.hosts.length?'سروری با این جست‌وجو پیدا نشد':'هنوز سروری ثبت نشده است')+'</h2>'+
      (!hostView.loading && !hostView.hosts.length?'<p>اتصال SSH یک سرور لینوکسی را ثبت کنید تا کارت آمار آن اینجا نمایش داده شود.</p>':'')+'</div>';
  }
  const paging=matches.length>hostPageSize?'<div class="host-pages">'+
    (hostView.offset?btn('قبلی','inventory-prev'):'')+
    '<span>'+num(hostView.offset+1)+' تا '+num(hostView.offset+hosts.length)+' از '+num(matches.length)+'</span>'+
    (hostView.offset+hosts.length<matches.length?btn('بعدی','inventory-next'):'')+'</div>':'';
  return '<div class="host-grid">'+hosts.map(hostCard).join('')+'</div>'+paging;
}

function inventoryPage() {
  return `<section class="host-overview">
    <div class="host-intro"><div><h2>آمار لحظه‌ای سرورها</h2><p>آمار کارت‌های همین صفحه تا وقتی باز و قابل مشاهده باشد به‌روز می‌شود.</p></div>
      ${btn('＋ افزودن سرور','inventory-add','','primary')}</div>
    <div class="host-toolbar"><label><span>جست‌وجوی سرور</span><input id="host-search" type="search" autocomplete="off" placeholder="نام یا آدرس IP" value="${esc(hostView.query)}"></label>
      <span id="host-count">${num(hostView.hosts.length)} سرور</span>
      <span id="host-activity" role="status"></span></div>
    <div id="host-results">${hostCards()}</div>
  </section>`;
}

function drawHosts() {
  if (page!=='hosts' || !$('#host-results')) return;
  const focused=$('#host-results').contains(document.activeElement)?document.activeElement.dataset:null;
  $('#host-results').innerHTML=hostCards();
  if (focused?.do) {
    const target=Array.from($('#host-results').querySelectorAll('[data-do]')).find(
      (button)=>button.dataset.do===focused.do && button.dataset.id===focused.id);
    target?.focus({preventScroll:true});
  }
  $('#host-count').textContent=num(hostView.hosts.length)+' سرور';
  $('#host-activity').textContent=hostView.pending.size ? 'در حال نمونه‌گیری'
    : hostView.checked ? 'آخرین بررسی '+date(hostView.checked,false) : '';
}

function stopHostReads() {
  hostView.ticket++;
  hostView.controller?.abort();
  hostView.controller=null;
  hostView.pending.clear();
}

async function refreshHosts(ids = visibleHosts().map((host)=>host.id)) {
  if (!hostIsVisible() || !ids.length) return;
  stopHostReads();
  const ticket=hostView.ticket;
  const controller=new AbortController();
  hostView.controller=controller;
  hostView.pending=new Set(ids);
  drawHosts();
  try {
    for (let i=0;i<ids.length && hostIsVisible() && ticket===hostView.ticket;i+=4) {
      const batch=ids.slice(i,i+4);
      try {
        const response=await api('inventory-sample',{ids:batch},controller.signal);
        if (ticket!==hostView.ticket || !hostIsVisible()) return;
        for (const id of batch) {
          hostView.stats.set(id,response.samples[id] || {error:'نمونه‌ای دریافت نشد.'});
          hostView.pending.delete(id);
        }
      } catch (error) {
        if (controller.signal.aborted || ticket!==hostView.ticket) return;
        for (const id of batch) {
          hostView.stats.set(id,{error:error.message});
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
  try {
    const result=await api('inventory-list');
    if (page!=='hosts' || ticket!==hostView.ticket) return;
    hostView.hosts=result.hosts;
    hostView.available=true;
    hostView.offset=0;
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
  hostView.offset=0;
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
      <p>رمز برای ثبت کلید محدود به خواندن آمار استفاده می‌شود.</p>
      <div class="actions"><button class="primary">ثبت و آزمون اتصال</button>${btn('بازگشت','inventory-back')}</div>
    </form>`);
}

async function hostAction(op,id) {
  const host=hostResult(id);
  switch (op) {
    case 'inventory-add': return hostWizard();
    case 'inventory-back': return hostWizard(hostProof?.host);
    case 'inventory-one': refreshHosts([id]); return;
    case 'inventory-prev':
    case 'inventory-next':
      hostView.offset+=op==='inventory-prev'?-hostPageSize:hostPageSize;
      refreshHosts(); return;
    case 'inventory-edit':
      if (!host) return;
      dialog('مدیریت '+esc(host.name),`<form id="inventory-rename" class="host-form">
        <input type="hidden" name="id" value="${esc(id)}">
        <label>نام نمایشی<input name="name" value="${esc(host.name)}" maxlength="80" required></label>
        <div class="actions"><button class="primary">ذخیرهٔ نام</button>${btn('حذف سرور','inventory-remove',id,'danger')}</div></form>`);
      return;
    case 'inventory-remove':
      if (!host || !confirm('«'+host.name+'» و کلید محلی مانیتورینگ آن حذف شود؟')) return;
      await api(op,{id});
      hostView.stats.delete(id);
      modal.close();
      await openInventory();
      return;
    case 'inventory-terminal':
      if (host) promptTerminal(host);
  }
}

async function hostSubmit(form,formName,values) {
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
      confirmed:values.confirmed==='on',password});
    hostView.stats.set(result.host.id,result.sample);
    modal.close();
    toast('سرور ثبت شد و خواندن آمار تأیید شد.');
    await openInventory();
    return;
  }
  if (formName==='terminal-open') {
    const password=values.password;
    form.elements.password.value='';
    await openTerminal(hostResult(values.id),password);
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

function promptTerminal(host) {
  stopHostReads();
  dialog('ورود SSH به '+esc(host.name),
    `<p>${ltr(host.user+'@'+host.ip+' · '+host.port)}</p>
     <form id="terminal-open" class="host-form"><input name="id" type="hidden" value="${esc(host.id)}">
       <label>رمز SSH این نشست<input name="password" type="password" autocomplete="new-password" required></label>
       <div class="actions"><button class="primary">باز کردن ترمینال</button>${btn('انصراف','close')}</div>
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
