(() => {
 const form=document.getElementById('bookingForm');if(!form)return;
 const sections=[...form.querySelectorAll(':scope > section')];
 const back=document.getElementById('wizardBack'),next=document.getElementById('wizardNext');
 const review=form.querySelector('button[type=submit]'),progress=document.getElementById('wizardProgress'),error=document.getElementById('wizardError');let step=0;
 form.noValidate=true; // Explicit validation below also reveals hidden invalid fields.
 const titleOf=s=>(s.querySelector('h2')?.textContent||'').replace(/^\s*\d+\.\s*/,'').trim();
 function say(message){if(!error){if(message)alert(message);return;}error.textContent=message||'';error.hidden=!message;}
 function show(n,focus=true){step=n;say('');sections.forEach((s,i)=>s.hidden=i!==step);back.hidden=step===0;next.hidden=step===sections.length-1;review.hidden=step!==sections.length-1;
  progress.textContent=`Step ${step+1} of ${sections.length}`+(sections[step+1]?`. Next: ${titleOf(sections[step+1])}`:'');
  const title=sections[step].querySelector('h2');if(title&&focus){title.tabIndex=-1;title.focus({preventScroll:false});}}
 function valid(section){for(const input of section.querySelectorAll('input,select,textarea')){if(!input.checkValidity()){input.reportValidity();return false;}}if(section.querySelector('.service-check')&&!section.querySelector('.service-check:checked:not(:disabled)')){say('Choose at least one service to continue.');return false;}return true;}
 next.addEventListener('click',()=>{if(valid(sections[step]))show(step+1);});back.addEventListener('click',()=>show(step-1));
 form.addEventListener('change',()=>{if(error&&!error.hidden&&form.querySelector('.service-check:checked'))say('');});
 form.addEventListener('submit',e=>{for(let i=0;i<sections.length;i++){const invalid=[...sections[i].querySelectorAll('input,select,textarea')].find(x=>!x.checkValidity());if(invalid){e.preventDefault();e.stopImmediatePropagation();show(i);invalid.reportValidity();return;}}},true);
 document.getElementById('editBooking')?.addEventListener('click',()=>show(0));
 window.addEventListener('pageshow',()=>show(0,false));show(0,false);
})();
