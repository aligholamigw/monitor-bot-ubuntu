'use strict';

const reviewToken=window.location.hash.slice(1);
const reviewStatus=document.querySelector('#review-status');
const reviewData=document.querySelector('#review-data');
const refreshButton=document.querySelector('#review-refresh');
history.replaceState(null,'',location.pathname);

async function readReview() {
  refreshButton.disabled=true;
  reviewStatus.textContent='در حال دریافت وضعیت…';
  try {
    if (!/^[0-9a-f]{64}$/.test(reviewToken)) {
      throw Error('برای مشاهده، لینک کامل بررسی را دوباره باز کنید.');
    }
    const response=await fetch('/review/status',{
      headers:{Authorization:'Bearer '+reviewToken},credentials:'omit',cache:'no-store',
    });
    const data=await response.json();
    if (!response.ok) throw Error(data.error || 'وضعیت دریافت نشد.');
    reviewData.textContent=JSON.stringify(data,null,2);
    reviewData.hidden=false;
    const workerTime=data.workerAt?new Date(data.workerAt*1000).toLocaleString('fa-IR'):'—';
    reviewStatus.textContent=(data.time-data.workerAt>90?'پایش به‌روز نیست. ':'')+'آخرین اجرای کارگر '+workerTime;
  } catch (error) {
    reviewData.hidden=true;
    reviewData.textContent='';
    reviewStatus.textContent=error.message;
  } finally {
    refreshButton.disabled=false;
  }
}

refreshButton.addEventListener('click',readReview);
readReview();
