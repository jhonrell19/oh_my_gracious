(() => {
 const form=document.getElementById('bookingForm');if(!form)return;
 const sections=[...form.querySelectorAll(':scope > section')];
 const back=document.getElementById('wizardBack'),next=document.getElementById('wizardNext');
 const review=form.querySelector('button[type=submit]'),progress=document.getElementById('wizardProgress');let step=0;
 form.noValidate=true; // Explicit validation below also reveals hidden invalid fields.
 function show(n){step=n;sections.forEach((s,i)=>s.hidden=i!==step);back.hidden=step===0;next.hidden=step===sections.length-1;review.hidden=step!==sections.length-1;progress.textContent=`Step ${step+1} of ${sections.length}`;const title=sections[step].querySelector('h2');if(title){title.tabIndex=-1;title.focus();}}
 function valid(section){for(const input of section.querySelectorAll('input,select,textarea')){if(!input.checkValidity()){input.reportValidity();return false;}}if(section.querySelector('.service-check')&&!section.querySelector('.service-check:checked:not(:disabled)')){alert('Select at least one service.');return false;}return true;}
 next.addEventListener('click',()=>{if(valid(sections[step]))show(step+1);});back.addEventListener('click',()=>show(step-1));
 form.addEventListener('submit',e=>{for(let i=0;i<sections.length;i++){const invalid=[...sections[i].querySelectorAll('input,select,textarea')].find(x=>!x.checkValidity());if(invalid){e.preventDefault();e.stopImmediatePropagation();show(i);invalid.reportValidity();return;}}},true);
 document.getElementById('editBooking')?.addEventListener('click',()=>show(0));
 window.addEventListener('pageshow',()=>show(0));show(0);
})();
