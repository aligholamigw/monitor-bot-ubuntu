'use strict';

let telemetryCache=null;
let telemetryReading=false;
let telemetryRequest=null;

function telemetryNumber(value,suffix='') {
  return Number.isFinite(value) ? num(value)+suffix : '—';
}

function telemetryStatus(sample,now,failed) {
  if (failed || !sample.at || now-sample.at>100) return tag('دادهٔ تازه در دسترس نیست','warn');
  return sample.ok===false ? tag('بدون پاسخ','bad') : tag('نمونهٔ تازه','good');
}

function telemetryNodeCard(node,now,edge=false,failed=false) {
  const s=node.sample||{};
  const attach=edge?null:hostView.hosts.find(h=>h.ip===node.address);
  const download=edge && Number.isFinite(s.download_mbs)?s.download_mbs*1e6:s.rx;
  const upload=edge && Number.isFinite(s.upload_mbs)?s.upload_mbs*1e6:s.tx;
  const mem=edge?s.memory:s.ram;
  const ramSize=Number.isFinite(s.memUsed)&&s.memTotal>0 ? num(s.memUsed/1073741824)+' / '+num(s.memTotal/1073741824)+' GB':'';
  const resources=edge ?
    '<div class="cpu"><span>بار پردازنده</span><strong>'+ltr(telemetryNumber(s.load))+'</strong></div>'+
    '<div class="ram"><span>رم</span><strong>'+ltr(telemetryNumber(mem,'٪'))+'</strong></div>' :
    '<div class="telemetry-rings">'+hostRing('CPU',s.cpu,'cpu')+
    hostRing('رم',mem,'ram')+
    (Number.isFinite(s.cores)?'<small>'+num(s.cores)+' هسته</small>':'<small></small>')+
    '<small>'+ltr(ramSize||'—')+'</small></div>';
  return '<article class="telemetry-node"><div class="telemetry-title"><div><h3>'+esc(node.name)+
    '</h3><small>'+ltr(node.address||'HAProxy')+(s.at?' · '+date(s.at,false):'')+'</small></div>'+
    telemetryStatus(s,now,failed)+'</div><div class="telemetry-measures '+(edge?'':'has-rings')+'">'+
    [['دریافت',hostRate(download),'rx'],['ارسال',hostRate(upload),'tx']].map(([label,value,key])=>
      '<div class="'+key+'"><span>'+label+'</span><strong>'+ltr(value)+'</strong></div>').join('')+resources+
    '</div><div class="row">'+btn('نمودار و افت ترافیک','telemetry-history',node.key,'primary')+
    (attach?btn(attach.shell?'SSH سریع':'ورود SSH','inventory-terminal',attach.id):
      node.address?btn('راه‌اندازی SSH','telemetry-ssh',node.key):'')+
    (edge?btn('مدیریت HAProxy','detail',node.id):'')+'</div></article>';
}

function telemetryNodes() {
  const region=$('#telemetry-sources');
  if (!region || !telemetryCache) return;
  const {panels,edges}=telemetryCache;
  const now=Math.floor(Date.now()/1000);
  const focused=region.contains(document.activeElement)?document.activeElement.dataset:null;
  const edgeSection=edges.length ? '<section class="telemetry-section"><div class="telemetry-heading"><h2>سرورهای دوکو</h2>'+
    '<span class="tag">'+num(edges.length)+' HAProxy</span></div><div class="telemetry-cards">'+
    edges.map(n=>telemetryNodeCard(n,now,true)).join('')+'</div></section>' : '';
  const panelSection=Object.entries(panels).map(([p,panel])=>{
    const label='پاسارگارد · پنل '+num(p.slice(1));
    const detail=panel.enabled?(panel.checked?'آخرین بررسی '+date(panel.checked,false):'در انتظار نمونهٔ اول'):'نمونه‌گیری خاموش';
    let body='<p class="telemetry-empty">'+(panel.enabled?'نود فعالی در فهرست دریافت‌شده نیست.':'اتصال پاسارگارد را در «اتصال‌ها» تنظیم کنید.')+'</p>';
    if (panel.nodes.length) {
      const limit=telemetryLimits.get(p)||8;
      body='<div class="telemetry-cards">'+panel.nodes.slice(0,limit).map(n=>telemetryNodeCard(n,now,false,Boolean(panel.error))).join('')+'</div>';
      if (limit<panel.nodes.length) body+='<div class="telemetry-more">'+btn('نمایش نودهای بیشتر','telemetry-more',p)+'</div>';
    }
    return '<section class="telemetry-section"><div class="telemetry-heading"><div><h2>'+label+'</h2><small>'+detail+
      '</small></div>'+tag(num(panel.nodes.length)+' نود')+'</div>'+
      (panel.error&&panel.enabled?'<p class="telemetry-warning">'+esc(panel.error)+'</p>':'')+body+'</section>';
  }).join('');
  const markup=edgeSection+panelSection;
  if (region.dataset.renderedTelemetry===markup) return;
  region.innerHTML=markup;
  region.dataset.renderedTelemetry=markup;
  if (focused?.do) {
    Array.from(region.querySelectorAll('button')).find(b=>b.dataset.do===focused.do&&b.dataset.id===focused.id)?.focus({preventScroll:true});
  }
}

const telemetryLimits=new Map();
async function refreshTelemetry() {
  if (!hostIsVisible() || telemetryReading || !$('#telemetry-sources')) return;
  if (telemetryCache && !$('#telemetry-sources').children.length) telemetryNodes();
  telemetryReading=true;
  try {
    const result=await api('telemetry-nodes',{visible:true});
    if (hostIsVisible() && !modal.open) { telemetryCache=result; telemetryNodes(); }
  } catch (error) {
    if (hostIsVisible() && !telemetryCache && $('#telemetry-sources')) {
      $('#telemetry-sources').textContent=error.message;
    }
  } finally { telemetryReading=false; }
}
setInterval(()=>{ if (!modal.open) refreshTelemetry(); },6000);
document.addEventListener('visibilitychange',()=>{ if (!modal.open) refreshTelemetry(); });

async function openTelemetrySettings() {
  const {panels}=await api('telemetry-nodes');
  dialog('اتصال پاسارگارد','<p>کلید API با دسترسی خواندن فهرست نودها و آمار نودها را وارد کنید.</p>'+
    Object.entries(panels).map(([panel,info])=>'<form class="host-form sub-form" data-telemetry-panel="'+panel+'"><h3>پنل '+num(panel[1])+
      '</h3>'+input('url','نشانی پایهٔ HTTPS','','url',info.configured?'خالی بگذارید تا حفظ شود':'https://panel.example.org')+
      secret('key','کلید API',{key:info.configured})+
      '<label class="host-checkbox"><input type="checkbox" name="enabled" '+(info.enabled?'checked':'')+'> نمونه‌گیری فعال</label>'+
      '<div class="row"><button class="primary">ذخیرهٔ پنل '+num(panel[1])+'</button><small role="status">'+
      esc(info.error||(info.checked?'آخرین بررسی '+date(info.checked):''))+'</small></div></form>').join(''));
}

function telemetryAction(op,id) {
  if (op==='telemetry-open') return openTelemetrySettings();
  if (op==='telemetry-more') {
    telemetryLimits.set(id,(telemetryLimits.get(id)||8)+8);
    telemetryNodes();
    return;
  }
  const nodes=telemetryCache ? [...telemetryCache.edges,...Object.values(telemetryCache.panels).flatMap(p=>p.nodes)] : [];
  const target=nodes.find(n=>n.key===id);
  if (op==='telemetry-ssh' && target) return hostWizard({name:target.name,ip:target.address});
  if (target) return showTelemetry(target.key,target.name);
}

function showTelemetry(key,name) {
  dialog('تاریخچهٔ '+esc(name),'<form id="telemetry-history-form" class="host-form">'+
    '<div class="telemetry-controls"><label>بازه'+select('hours',{1:'۱ ساعت',6:'۶ ساعت',24:'۲۴ ساعت',48:'۴۸ ساعت',72:'۷۲ ساعت',custom:'دلخواه'},6)+'</label>'+
    '<label>نما'+select('view',{all:'همهٔ شاخص‌ها',traffic:'فقط شبکه',resources:'فقط منابع',drops:'فقط افت‌ها'},'all')+'</label>'+
    '<label class="telemetry-compare"><input type="checkbox" name="compare"> مقایسه با همین ساعت روز قبل</label>'+
    '<button type="submit">بازخوانی</button></div>'+
    '<div class="telemetry-controls" id="telemetry-custom" hidden><label>از<input name="from" type="datetime-local"></label>'+
    '<label>تا<input name="until" type="datetime-local"></label><small>زمان محلی دستگاه</small></div>'+
    '</form><div id="telemetry-history-body" aria-live="polite"></div>');
  const form=$('#telemetry-history-form');
  let reading=null;
  const update=async()=>{
    const hours=form.elements.hours.value;
    const custom=hours==='custom';
    $('#telemetry-custom').hidden=!custom;
    if (custom && (!form.elements.from.value || !form.elements.until.value)) return;
    const token=new AbortController();
    telemetryRequest?.abort();
    telemetryRequest=token;
    const target=$('#telemetry-history-body');
    target.textContent='در حال خواندن تاریخچهٔ محلی…';
    const now=Math.floor(Date.now()/1000);
    const from=custom?Date.parse(form.elements.from.value)/1000:now-Number(hours)*3600;
    const until=custom?Date.parse(form.elements.until.value)/1000:now;
    try {
      const result=await api('telemetry-history',{key,from,until,compare:form.elements.compare.checked},token.signal);
      if (!token.signal.aborted && target.isConnected && modal.open) {
        reading=result;
        renderTelemetryHistory(target,reading,form.elements.view.value);
      }
    } catch (error) {
      if (!token.signal.aborted && target.isConnected) target.textContent=error.message;
    }
  };
  form.addEventListener('submit',event=>{ event.preventDefault(); event.stopPropagation(); update(); });
  form.addEventListener('change',event=>{
    if (event.target.name==='view') {
      if (reading) renderTelemetryHistory($('#telemetry-history-body'),reading,form.elements.view.value);
    } else update();
  });
  modal.addEventListener('close',()=>telemetryRequest?.abort(),{once:true});
  return update();
}

function renderTelemetryHistory(target,history,view) {
  const {summary,events,series}=history;
  const previous=history.previous;
  const any=summary.samples||summary.missing;
  const result=(title,value)=>'<div><span>'+title+'</span><strong>'+value+'</strong></div>';
  const paired=previous?series.flatMap((row,index)=>{
    const old=previous.series[index];
    return [row[1],row[2],old?.[1],old?.[2]].every(Number.isFinite)?[[row[1]+row[2],old[1]+old[2]]]:[];
  }):[];
  const nowMean=paired.length?paired.reduce((sum,p)=>sum+p[0],0)/paired.length:null;
  const previousMean=paired.length?paired.reduce((sum,p)=>sum+p[1],0)/paired.length:null;
  const change=previousMean>0?Math.round((nowMean/previousMean-1)*100):null;
  const comparison=previous?'<section class="telemetry-comparison"><h3>همین بازه در روز قبل</h3><small>'+
    date(previous.from)+' تا '+date(previous.until)+'</small><div class="telemetry-summary">'+
    result('میانگین ترافیک فعلی',ltr(hostRate(nowMean)))+
    result('میانگین روز قبل',ltr(hostRate(previousMean)))+
    result('تغییر میانگین',change===null?'—':(change===0?'بدون تغییر':num(Math.abs(change))+'٪ '+(change<0?'کاهش':'افزایش')))+'</div>'+
    '<small>'+num(paired.length)+' بخش زمانی مشترک برای محاسبهٔ تغییر · '+
    num(summary.samples)+' نمونهٔ فعلی · '+num(previous.summary.samples)+' نمونهٔ روز قبل'+
    (previous.partial?' · بخشی از بازه خارج از سه روز نگهداری است.':'')+'</small></section>':'';
  target.innerHTML='<div class="telemetry-summary">'+
    result('بیشینهٔ ترافیک',ltr(hostRate(summary.peak)))+
    result('بیشینهٔ CPU',telemetryNumber(summary.cpu,'٪'))+
    result('بیشینهٔ رم',telemetryNumber(summary.ram,'٪'))+
    result('افت ثبت‌شده',num(summary.drops))+'</div>'+comparison+
    (!any?'<p class="telemetry-empty">در این بازه هنوز نمونه‌ای ثبت نشده است.</p>':'')+
    ((any||previous?.summary.samples) && ['all','traffic'].includes(view)?telemetryPlotMarkup('نرخ دریافت و ارسال','دریافت','ارسال','traffic',previous):'')+
    ((any||previous?.summary.samples) && ['all','resources'].includes(view)?telemetryPlotMarkup('مصرف CPU و رم','CPU','رم','resources',previous):'')+
    (any?'<div class="telemetry-availability"><p>دریافت نمونه · '+num(summary.samples)+' موفق · '+num(summary.missing)+' بی‌پاسخ یا خطای API</p><div class="telemetry-strip" aria-hidden="true">'+series.map(p=>
       '<i class="'+(p[7]?'drop':p[6]?'miss':p[5]?'seen':'gap')+'"></i>').join('')+
       '</div><small>سبز دریافت شد · نارنجی افت · قرمز بی‌پاسخ · خاکستری بدون نمونه</small></div>':'')+
    (['all','drops'].includes(view)?'<h3>زمان‌های افت ترافیک</h3><small>افت زمانی ثبت می‌شود که نرخ ترافیک به نصف میانگین ۱۰ دقیقهٔ قبل یا کمتر برسد. بیشینهٔ مصرف منابع در همان بازه نمایش داده می‌شود.</small>'+
      (events.length?'<ol class="telemetry-events">'+events.map(e=>'<li><div><strong>'+date(e.at)+'</strong><span>'+
        num(Math.round(100*(1-e.lowest/e.baseline)))+'٪ کاهش</span></div><div>'+ltr(hostRate(e.baseline))+' ← '+ltr(hostRate(e.lowest))+'</div>'+
        '<small>CPU '+telemetryNumber(e.cpu,'٪')+' · رم '+telemetryNumber(e.ram,'٪')+(e.end>e.at?' · تا '+date(e.end,false):'')+'</small></li>').join('')+
        '</ol>':'<p class="telemetry-empty">در این بازه افتی با این معیار ثبت نشده است.</p>'):'');
  for (const canvas of target.querySelectorAll('canvas')) bindTelemetryPlot(canvas,history);
}

function telemetryPlotMarkup(title,first,second,key,previous) {
  return '<section class="telemetry-plot"><div class="telemetry-heading"><h3>'+title+'</h3>'+
    '<div class="telemetry-legend"><span class="rx">'+first+'</span><span class="tx">'+second+'</span>'+
    (previous?'<span class="telemetry-previous">خط‌چین روز قبل</span>':'')+'</div></div>'+
    '<canvas data-metric="'+key+'" role="img" tabindex="0" aria-label="'+title+'"></canvas>'+
    '<div class="telemetry-axis"><span></span><span></span><span></span></div><output class="telemetry-cursor"></output></section>';
}

function bindTelemetryPlot(canvas,history) {
  const points=history.series;
  const previous=history.previous?.series||[];
  const resource=canvas.dataset.metric==='resources';
  const cols=resource?[3,4]:[1,2];
  const format=value=>resource?telemetryNumber(value,'٪'):hostRate(value);
  const maximum=resource?100:Math.max(1000,...[...points,...previous].flatMap(p=>cols.map(c=>p[c]??0)))*1.08;
  const axis=canvas.nextElementSibling.children;
  [points[0],points[Math.floor(points.length/2)],points.at(-1)].forEach((p,i)=>{
    axis[i].textContent=date(Math.max(p[0],history.from),history.until-history.from>86400);
  });
  let cursor=null;
  function paint() {
    const w=canvas.clientWidth,h=canvas.clientHeight,dpr=Math.min(window.devicePixelRatio||1,2);
    if (!w || !h) return;
    canvas.width=w*dpr;
    canvas.height=h*dpr;
    const ctx=canvas.getContext('2d');
    ctx.scale(dpr,dpr);
    const left=65,right=w-10,top=10,bottom=h-12;
    const x=i=>left+(right-left)*i/Math.max(1,points.length-1);
    const y=v=>bottom-(bottom-top)*v/maximum;
    ctx.font='11px Vazir, system-ui';
    for (const value of [0,maximum/2,maximum]) {
      ctx.strokeStyle='#dbe7eb';
      ctx.beginPath();ctx.moveTo(left,y(value));ctx.lineTo(right,y(value));ctx.stroke();
      ctx.fillStyle='#4c6670';ctx.fillText(format(value),4,y(value)+3);
    }
    points.forEach((p,i)=>{
      if (!p[7]&&!p[6]) return;
      ctx.fillStyle=p[7]?'#f1ab4835':'#e0546830';
      const width=Math.max(2,(right-left)/points.length);
      ctx.fillRect(x(i)-width/2,top,width,bottom-top);
    });
    const draw=(rows,dashed)=>cols.forEach((col,k)=>{
      ctx.strokeStyle=k?'#6849bb':'#007969'; ctx.fillStyle=ctx.strokeStyle; ctx.lineWidth=2;
      ctx.globalAlpha=dashed ? .55 : 1;
      ctx.setLineDash(dashed?[5,4]:[]);
      ctx.beginPath();
      let joined=false;
      rows.forEach((p,i)=>{
        if (!Number.isFinite(p[col])) { joined=false; return; }
        if (joined) ctx.lineTo(x(i),y(p[col]));
        else { ctx.moveTo(x(i),y(p[col])); ctx.fillRect(x(i)-1,y(p[col])-1,3,3); }
        joined=true;
      });
      ctx.stroke();
    });
    draw(previous,true);
    draw(points,false);
    if (cursor!==null) {
      ctx.strokeStyle='#738995'; ctx.lineWidth=1;
      ctx.beginPath();ctx.moveTo(x(cursor),top);ctx.lineTo(x(cursor),bottom);ctx.stroke();
      const row=points[cursor];
      const paired=previous[cursor];
      canvas.parentElement.querySelector('output').textContent=date(Math.max(history.from,row[0]))+' · '+
        format(row[cols[0]])+' / '+format(row[cols[1]])+(paired?'   |   روز قبل '+format(paired[cols[0]])+' / '+format(paired[cols[1]]):'');
    }
  }
  canvas.addEventListener('pointermove',e=>{
    cursor=Math.max(0,Math.min(points.length-1,Math.round((e.offsetX-65)/Math.max(1,canvas.clientWidth-75)*(points.length-1))));
    paint();
  });
  canvas.addEventListener('keydown',e=>{
    if (!['ArrowLeft','ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    cursor=Math.max(0,Math.min(points.length-1,(cursor??0)+(e.key==='ArrowRight'?1:-1)));
    paint();
  });
  const observer=new ResizeObserver(paint);
  observer.observe(canvas);
  const detach=()=>observer.disconnect();
  const replacement=new MutationObserver(()=>{
    if (!canvas.isConnected) { detach(); replacement.disconnect(); }
  });
  replacement.observe($('#modal'),{childList:true,subtree:true});
  modal.addEventListener('close',()=>{detach();replacement.disconnect();},{once:true});
  paint();
}
