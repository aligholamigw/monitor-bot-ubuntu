'use strict';

let reviewToken=window.location.hash.slice(1);
const reviewStatus=document.querySelector('#review-status');
const reviewData=document.querySelector('#review-data');
const refreshButton=document.querySelector('#review-refresh');
const logs=document.querySelector('#review-logs');
const filters=document.querySelector('#review-filters');
const logStatus=document.querySelector('#review-log-status');
const logData=document.querySelector('#review-log-data');
const older=document.querySelector('#review-older');
let nextPage=null;
let logRequest=null;
let statusRequest=null;
history.replaceState(null,'',location.pathname);

async function reviewRequest(path,signal) {
  const response=await fetch(path,{
    headers:{Authorization:'Bearer '+reviewToken},credentials:'omit',cache:'no-store',signal,
  });
  const data=await response.json();
  if (!response.ok) throw Error(data.error || 'گزارش دریافت نشد.');
  return data;
}

async function readReview() {
  statusRequest?.abort();
  const request=new AbortController();
  statusRequest=request;
  refreshButton.disabled=true;
  reviewStatus.textContent='در حال دریافت وضعیت…';
  try {
    if (!/^[0-9a-f]{64}$/.test(reviewToken)) {
      throw Error('برای مشاهده، لینک کامل بررسی را دوباره باز کنید.');
    }
    const data=await reviewRequest('/review/status',request.signal);
    if (request.signal.aborted) return;
    reviewData.textContent=JSON.stringify(data,null,2);
    reviewData.hidden=false;
    logs.hidden=data.diagnostics!==true;
    const workerTime=data.workerAt?new Date(data.workerAt*1000).toLocaleString('fa-IR'):'—';
    reviewStatus.textContent=(data.time-data.workerAt>90?'پایش به‌روز نیست. ':'')+'آخرین اجرای کارگر '+workerTime;
  } catch (error) {
    if (request.signal.aborted) return;
    reviewData.hidden=true;
    reviewData.textContent='';
    logs.hidden=true;
    logRequest?.abort();
    logData.textContent='';
    reviewStatus.textContent=error.message;
  } finally {
    if (statusRequest===request) refreshButton.disabled=false;
  }
}

async function readLogs(query) {
  logRequest?.abort();
  const request=new AbortController();
  logRequest=request;
  nextPage=null;
  older.hidden=true;
  logData.hidden=true;
  logData.textContent='';
  logStatus.textContent='در حال خواندن لاگ…';
  try {
    const data=await reviewRequest('/review/diagnostics?'+query,request.signal);
    if (request.signal.aborted) return;
    logData.textContent=JSON.stringify(data.entries,null,2);
    logData.hidden=data.entries.length===0;
    logStatus.textContent=data.entries.length===0?'در این صفحه رخدادی پیدا نشد.':
      new Intl.NumberFormat('fa-IR').format(data.entries.length)+' رخداد در این صفحه';
    if (data.nextBefore!==null) {
      nextPage=new URLSearchParams(query);
      nextPage.set('until',data.until);
      nextPage.set('before',data.nextBefore);
      older.hidden=false;
    }
  } catch (error) {
    if (!request.signal.aborted) logStatus.textContent=error.message;
  }
}

filters.addEventListener('submit',event=>{
  event.preventDefault();
  const query=new URLSearchParams(new FormData(filters));
  query.set('target',query.get('target').trim());
  readLogs(query);
});
older.addEventListener('click',()=>{ if (nextPage) readLogs(nextPage); });
refreshButton.addEventListener('click',readReview);
window.addEventListener('hashchange',()=>{
  reviewToken=window.location.hash.slice(1);
  history.replaceState(null,'',location.pathname);
  logRequest?.abort();
  nextPage=null;
  logs.hidden=true;
  older.hidden=true;
  logData.hidden=true;
  logData.textContent='';
  logStatus.textContent='';
  reviewData.hidden=true;
  reviewData.textContent='';
  readReview();
});
readReview();
