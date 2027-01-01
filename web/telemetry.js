'use strict';

let telemetryCache=null;
let telemetryReading=false;
let telemetryRequest=null;
let fleetTrafficRequest=null, fleetTrafficDispose=null, fleetTrafficUpdated=0;
const fleetTrafficOptions={hours:24,compare:true,metrics:{}};

function fleetTrafficCard() {
  return '<section class="panel fleet-traffic"><div class="telemetry-heading"><h2>مجموع ترافیک سرورها</h2>'+
    '<div class="telemetry-controls"><label>بازه'+select('fleet-hours',{6:'۶ ساعت',24:'۲۴ ساعت',72:'۳ روز',168:'۷ روز'},fleetTrafficOptions.hours)+'</label>'+
    '<label class="telemetry-compare"><input type="checkbox" name="fleet-compare" '+(fleetTrafficOptions.compare?'checked':'')+'> مقایسه با روز قبل</label></div>'+
    '</div><div id="fleet-traffic-body" aria-live="polite">در حال خواندن ترافیک…</div></section>';
}

function stopFleetTraffic() {
  fleetTrafficRequest?.abort();
  fleetTrafficRequest=null;
  fleetTrafficDispose?.();
  fleetTrafficDispose=null;
  fleetTrafficUpdated=0;
}

async function refreshFleetTraffic(force=false) {
  const target=$('#fleet-traffic-body');
  const interval=fleetTrafficOptions.hours>=72?180000:60000;
  if (!target || page!=='hosts' || (!force && (fleetTrafficRequest || Date.now()-fleetTrafficUpdated<interval))) return;
  if (force) { fleetTrafficRequest?.abort(); }
  const request=new AbortController();
  fleetTrafficRequest=request;
  try {
    const history=await api('telemetry-fleet',{hours:fleetTrafficOptions.hours,compare:fleetTrafficOptions.compare},request.signal);
    if (request.signal.aborted || !target.isConnected) return;
    fleetTrafficDispose?.();
    fleetTrafficDispose=null;
    const latest=history.series.filter(p=>p[5]>0).at(-1);
    const caption=latest?'آخرین بازه '+date(latest[0])+' · '+num(latest[5])+' از '+num(history.expected)+' سرور':'';
    const note='<p class="compare-note">'+(caption?caption+' · ':'')+'هر نقطه '+num(history.step/60)+' دقیقه. سایهٔ هشدار یعنی دادهٔ بعضی سرورها نرسیده است.</p>';
    target.innerHTML=(history.summary.samples || history.previous?.summary.samples)?note+
      telemetryPlotMarkup('دریافت و ارسال','fleet'):'<p class="telemetry-empty">در این بازه دادهٔ ترافیک ثبت نشده است.</p>';
    fleetTrafficDispose=target.querySelector('canvas')?
      bindTelemetryPlot(target.querySelector('canvas'),history,{metrics:fleetTrafficOptions.metrics,smooth:false}):null;
    fleetTrafficUpdated=Date.now();
  } catch (error) {
    if (!request.signal.aborted && target.isConnected && !target.querySelector('canvas')) target.textContent=error.message;
  } finally { if (fleetTrafficRequest===request) fleetTrafficRequest=null; }
}

document.addEventListener('change',event=>{
  const field=event.target;
  if (!field.closest('.fleet-traffic')) return;
  if (field.name==='fleet-hours') fleetTrafficOptions.hours=Number(field.value);
  else if (field.name==='fleet-compare') fleetTrafficOptions.compare=field.checked;
  else return;
  refreshFleetTraffic(true);
});
setInterval(()=>{ if (!document.hidden && !modal.open) refreshFleetTraffic(); },12000);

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
    if (hostIsVisible() && !modal.open) {
      if (result.automation && data.automation!==result.automation) {
        data.automation=result.automation;
        renderAutomationBadge();
      }
      telemetryCache=result;
      telemetryNodes();
    }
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
    '<div class="telemetry-controls"><label>بازه'+select('hours',{1:'۱ ساعت',6:'۶ ساعت',24:'۲۴ ساعت',48:'۴۸ ساعت',72:'۷۲ ساعت',168:'۷ روز',custom:'دلخواه'},6)+'</label>'+
    '<label>نما'+select('view',{all:'همهٔ شاخص‌ها',traffic:'فقط شبکه',resources:'فقط منابع',drops:'فقط افت‌ها'},'all')+'</label>'+
    '<label class="telemetry-compare"><input type="checkbox" name="compare"> مقایسه با همین ساعت روز قبل</label>'+
    '<label class="telemetry-compare"><input type="checkbox" name="smooth" checked> نمایش روند</label>'+
    '<button type="submit">بازخوانی</button></div>'+
    '<div class="telemetry-controls" id="telemetry-custom" hidden><label>از<input name="from" type="datetime-local"></label>'+
    '<label>تا<input name="until" type="datetime-local"></label><small>زمان محلی دستگاه</small></div>'+
    '</form><div id="telemetry-history-body" aria-live="polite"></div>');
  const form=$('#telemetry-history-form');
  let reading=null;
  const controls={metrics:{},smooth:true,dispose:[]};
  const clear=()=>controls.dispose.splice(0).forEach(fn=>fn?.());
  const redraw=()=>{
    clear();
    controls.smooth=form.elements.smooth.checked;
    renderTelemetryHistory($('#telemetry-history-body'),reading,form.elements.view.value,controls);
  };
  const update=async()=>{
    const hours=form.elements.hours.value;
    const custom=hours==='custom';
    $('#telemetry-custom').hidden=!custom;
    clear();
    reading=null;
    telemetryRequest?.abort();
    if (custom && (!form.elements.from.value || !form.elements.until.value)) {
      $('#telemetry-history-body').textContent='ابتدا و انتهای بازه را مشخص کنید.';
      return;
    }
    const token=new AbortController();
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
        redraw();
      }
    } catch (error) {
      if (!token.signal.aborted && target.isConnected) target.textContent=error.message;
    }
  };
  form.addEventListener('submit',event=>{ event.preventDefault(); event.stopPropagation(); update(); });
  form.addEventListener('change',event=>{
    if (['view','smooth'].includes(event.target.name)) {
      if (reading) redraw();
    } else update();
  });
  modal.addEventListener('close',()=>{clear();telemetryRequest?.abort();},{once:true});
  return update();
}

function renderTelemetryHistory(target,history,view,controls) {
  const {summary,events,series}=history;
  const previous=history.previous;
  const any=summary.samples||summary.missing;
  const result=(title,value)=>'<div><span>'+title+'</span><strong>'+value+'</strong></div>';
  const comparison=previous && view!=='drops'?'<p class="compare-note">خط‌چین روز قبل · '+date(previous.from)+' تا '+date(previous.until)+
    ' · محاسبه فقط در زمان‌های مشترک'+
    (previous.partial?' بخشی از روز قبل خارج از دورهٔ نگهداری است.':'')+'</p>':'';
  target.innerHTML='<div class="telemetry-summary">'+
    result('بیشینهٔ ترافیک',ltr(hostRate(summary.peak)))+
    result('بیشینهٔ CPU',telemetryNumber(summary.cpu,'٪'))+
    result('بیشینهٔ رم',telemetryNumber(summary.ram,'٪'))+
    result('افت ثبت‌شده',num(summary.drops))+'</div>'+comparison+
    (!any?'<p class="telemetry-empty">در این بازه هنوز نمونه‌ای ثبت نشده است.</p>':'')+
    ((any||previous?.summary.samples) && view!=='drops'?'<p class="compare-note">هر نقطه '+num(history.step/60)+' دقیقه · میانگین ترافیک و بیشینهٔ مصرف منابع'+
      (controls.smooth?' · روند ۵ نقطه‌ای، اعداد و افت‌ها بدون هموارسازی':'')+'</p>':'')+
    ((any||previous?.summary.samples) && ['all','traffic'].includes(view)?telemetryPlotMarkup('ترافیک','traffic'):'')+
    ((any||previous?.summary.samples) && ['all','resources'].includes(view)?telemetryPlotMarkup('مصرف منابع','resources'):'')+
    (any?'<div class="telemetry-availability"><p>دریافت نمونه · '+num(summary.samples)+' موفق · '+num(summary.missing)+' بی‌پاسخ یا خطای API</p><div class="telemetry-strip" aria-hidden="true">'+series.map(p=>
       '<i class="'+(p[7]?'drop':p[6]?'miss':p[5]?'seen':'gap')+'"></i>').join('')+
       '</div><small>سبز دریافت شد · نارنجی افت · قرمز بی‌پاسخ · خاکستری بدون نمونه</small></div>':'')+
    (['all','drops'].includes(view)?'<h3>زمان‌های افت ترافیک</h3><small>افت زمانی ثبت می‌شود که نرخ ترافیک به نصف میانگین ۱۰ دقیقهٔ قبل یا کمتر برسد. بیشینهٔ مصرف منابع در همان بازه نمایش داده می‌شود.</small>'+
      (events.length?'<ol class="telemetry-events">'+events.map(e=>'<li><div><strong>'+date(e.at)+'</strong><span>'+
        num(Math.round(100*(1-e.lowest/e.baseline)))+'٪ کاهش</span></div><div>'+ltr(hostRate(e.baseline))+' ← '+ltr(hostRate(e.lowest))+'</div>'+
        '<small>CPU '+telemetryNumber(e.cpu,'٪')+' · رم '+telemetryNumber(e.ram,'٪')+(e.end>e.at?' · تا '+date(e.end,false):'')+'</small></li>').join('')+
        '</ol>':'<p class="telemetry-empty">در این بازه افتی با این معیار ثبت نشده است.</p>'):'');
  for (const canvas of target.querySelectorAll('canvas')) controls.dispose.push(bindTelemetryPlot(canvas,history,controls));
}

// Compare one dimension at a time, using the same scale and aligned time bins.
const historyMetrics={
  total:{label:'مجموع',read:p=>Number.isFinite(p[1]) && Number.isFinite(p[2])?p[1]+p[2]:null},
  rx:{label:'دریافت',read:p=>p[1]}, tx:{label:'ارسال',read:p=>p[2]},
  cpu:{label:'CPU',read:p=>p[3]}, ram:{label:'رم',read:p=>p[4]},
};
historyMetrics.both={...historyMetrics.total,label:'دریافت و ارسال'};

function telemetryPlotMarkup(title,key) {
  return '<section class="telemetry-plot"><div class="telemetry-heading"><h3>'+title+'</h3>'+
    '<div class="segmented" aria-label="'+title+'"></div></div>'+
    '<div class="plot-summary"></div><div class="plot-area">'+
    '<canvas data-metric="'+key+'" role="img" tabindex="0" aria-label="'+title+'"></canvas>'+
    '<div class="plot-guide" hidden></div></div>'+
    '<div class="telemetry-axis"><span></span><span></span><span></span></div>'+
    '<output class="telemetry-cursor"></output></section>';
}

// A symmetric triangular average, restarted on each side of a missing bucket.
function trendSeries(values,radius) {
  if (!radius) return values;
  return values.map((v,i)=>{
    if (!Number.isFinite(v)) return null;
    let weight=radius+1, total=v*weight;
    for (const dir of [-1,1]) {
      for (let d=1;d<=radius;d++) {
        const sample=values[i+dir*d];
        if (!Number.isFinite(sample)) break;
        const w=radius+1-d;
        total+=sample*w;
        weight+=w;
      }
    }
    return total/weight;
  });
}

function metricDelta(now,old,resource) {
  if (![now,old].every(Number.isFinite)) return '—';
  if (!resource && !old && now) return 'از صفر';
  const value=resource?now-old:old?(now/old-1)*100:0;
  if (Math.abs(value)<0.05) return 'بدون تغییر';
  return num(Math.abs(value))+(resource?' واحد درصد':'٪')+(value<0?' کاهش':' افزایش');
}

function bindTelemetryPlot(canvas,history,controls) {
  const points=history.series, previous=history.previous?.series||[];
  if (!points.length) return;
  const plot=canvas.closest('.telemetry-plot'), axis=plot.querySelector('.telemetry-axis').children;
  const guide=plot.querySelector('.plot-guide'), output=plot.querySelector('output');
  const resource=canvas.dataset.metric==='resources';
  const fleet=canvas.dataset.metric==='fleet';
  const keys=resource?['cpu','ram']:fleet?['both','total','rx','tx']:['total','rx','tx'];
  const format=value=>Number.isFinite(value)?resource?telemetryNumber(value,'٪'):hostRate(value):'—';
  const choices=plot.querySelector('.segmented');
  const slot=canvas.dataset.metric;
  let metric=controls.metrics[slot]||keys.find(k=>points.some(p=>Number.isFinite(historyMetrics[k].read(p))))||keys[0];
  let current,old,lines,maximum,cursor=null,width=0,frame=0;
  const left=69,right=10;
  const timestamp=i=>Math.max(points[i][0],history.from);
  const x=i=>left+(width-left-right)*i/Math.max(1,points.length-1);
  const labelDate=i=>date(timestamp(i),history.until-history.from>=86400);
  [0,Math.floor(points.length/2),points.length-1].forEach((i,k)=>{axis[k].textContent=labelDate(i);});
  choices.innerHTML=keys.map(k=>'<button type="button" data-series="'+k+'">'+historyMetrics[k].label+'</button>').join('');
  choices.onclick=e=>{
    if (!e.target.dataset.series) return;
    controls.metrics[slot]=metric=e.target.dataset.series;
    update();
  };
  function update() {
    for (const b of choices.children) b.setAttribute('aria-pressed',String(b.dataset.series===metric));
    const {read,label}=historyMetrics[metric];
    canvas.setAttribute('aria-label',label+' · با کلیدهای چپ و راست زمان را تغییر دهید');
    current=points.map(read);
    old=previous.map(read);
    const paired=current.flatMap((v,i)=>Number.isFinite(v) && (!previous.length || (Number.isFinite(old[i]) &&
      (!fleet || (!points[i][6] && !previous[i]?.[6]))))?[i]:[]);
    const average=values=>paired.length?paired.reduce((sum,i)=>sum+values[i],0)/paired.length:null;
    const a=average(current), b=previous.length?average(old):null;
    plot.querySelector('.plot-summary').innerHTML='<span>میانگین بازه <b>'+ltr(format(a))+'</b></span>'+
      (previous.length?'<span class="prior">روز قبل <b>'+ltr(format(b))+'</b></span><strong>'+
        (!paired.length?'بدون نمونهٔ کامل مشترک':metricDelta(a,b,resource))+'</strong>':'')+
      (metric==='both'?'<span class="fleet-rx">دریافت بالا</span><span class="fleet-tx">ارسال پایین</span>':'');
    // Raw extrema set the scale even in trend view.
    lines=metric==='both' ? [
      {values:previous.map(historyMetrics.rx.read),color:'#536fa1',prior:true},
      {values:previous.map(historyMetrics.tx.read),color:'#536fa1',prior:true,negative:true},
      {values:points.map(historyMetrics.rx.read),color:'#007969'},
      {values:points.map(historyMetrics.tx.read),color:'#236caf',negative:true},
    ] : [{values:old,color:'#536fa1',prior:true},{values:current,color:'#007969'}];
    const peak=Math.max(1,...lines.flatMap(line=>line.values.filter(Number.isFinite)));
    const unit=10**Math.floor(Math.log10(peak));
    maximum=resource?100:Math.ceil(peak*2/unit)*unit/2;
    const radius=controls.smooth?2:0;
    lines=lines.map(line=>({...line,values:trendSeries(line.values,radius)}));
    paint();
  }
  function inspect(i) {
    cursor=i;
    guide.hidden=i===null;
    if (i===null) {
      output.textContent='برای دیدن عدد هر بازه، روی نمودار لمس کنید یا نشانگر را حرکت دهید.';
      return;
    }
    guide.style.left=x(i)+'px';
    output.innerHTML='<strong>'+date(timestamp(i))+'</strong> '+
      (metric==='both'?'<span>دریافت '+ltr(format(points[i][1]))+'</span><span>ارسال '+ltr(format(points[i][2]))+'</span>':
        '<span>بازه '+ltr(format(current[i]))+'</span>')+
      (previous.length?'<span>روز قبل '+ltr(format(old[i]))+'</span><b>'+metricDelta(current[i],old[i],resource)+'</b>':'')+
      (points[i][7]?tag('افت','warn'):points[i][6]?tag('نمونهٔ ناقص','warn'):'');
  }
  function paint() {
    const w=canvas.clientWidth,h=canvas.clientHeight,dpr=Math.min(window.devicePixelRatio||1,2);
    if (!w || !h) return;
    width=w;
    canvas.width=w*dpr;
    canvas.height=h*dpr;
    const ctx=canvas.getContext('2d');
    ctx.scale(dpr,dpr);
    const top=12,bottom=h-8;
    const duplex=metric==='both';
    const zero=duplex?(top+bottom)/2:bottom;
    const y=v=>zero-(zero-top)*v/maximum;
    ctx.font='11px Vazir, system-ui';
    for (const v of duplex?[-maximum,-maximum/2,0,maximum/2,maximum]:[0,maximum/4,maximum/2,maximum*.75,maximum]) {
      ctx.strokeStyle='#e4edef';
      ctx.beginPath();ctx.moveTo(left,y(v));ctx.lineTo(w-right,y(v));ctx.stroke();
      ctx.fillStyle='#4c6670';ctx.fillText(format(Math.abs(v)),1,y(v)+3,left-6);
    }
    const step=(w-left-right)/Math.max(1,points.length-1);
    points.forEach((p,i)=>{
      if (!p[7]&&!p[6]) return;
      ctx.fillStyle=p[7]?'#f1ab4838':'#e054682a';
      const start=Math.max(left,x(i)-step/2);
      ctx.fillRect(start,top,Math.max(2,Math.min(w-right,x(i)+step/2)-start),bottom-top);
    });
    ctx.lineJoin='round';
    lines.forEach(({values,color,prior,negative})=>{
      ctx.strokeStyle=color; ctx.fillStyle=color; ctx.lineWidth=prior?1.8:2.3;
      ctx.setLineDash(prior?[5,4]:[]);
      let first=null;
      const fill=ctx.createLinearGradient(0,negative?bottom:top,0,zero);
      fill.addColorStop(0,color+'29');fill.addColorStop(1,color+'04');
      values.forEach((v,i)=>{
        if (!Number.isFinite(v)) return;
        const pos=y(negative?-v:v);
        if (first===null) { first=i;ctx.beginPath();ctx.moveTo(x(i),pos); }
        else ctx.lineTo(x(i),pos);
        if (Number.isFinite(values[i+1])) return;
        ctx.stroke();
        if (first===i) ctx.fillRect(x(i)-1.5,pos-1.5,3,3);
        else if (!prior) {
          ctx.lineTo(x(i),zero);ctx.lineTo(x(first),zero);ctx.closePath();
          ctx.fillStyle=fill;ctx.fill();ctx.fillStyle=color;
        }
        first=null;
      });
    });
    inspect(cursor);
  }
  function point(e) {
    const i=Math.round((e.offsetX-left)/Math.max(1,width-left-right)*(points.length-1));
    const next=Math.max(0,Math.min(points.length-1,i));
    cancelAnimationFrame(frame);
    if (next===cursor) return;
    frame=requestAnimationFrame(()=>inspect(next));
  }
  canvas.addEventListener('pointermove',point);
  canvas.addEventListener('pointerdown',point);
  canvas.addEventListener('keydown',e=>{
    if (!['ArrowLeft','ArrowRight','Home','End'].includes(e.key)) return;
    e.preventDefault();
    cancelAnimationFrame(frame);
    const i=e.key==='Home'?0:e.key==='End'?points.length-1:(cursor??0)+(e.key==='ArrowRight'?1:-1);
    inspect(Math.max(0,Math.min(points.length-1,i)));
  });
  const observer=new ResizeObserver(paint);
  observer.observe(canvas);
  update();
  return ()=>{ observer.disconnect(); cancelAnimationFrame(frame); };
}
