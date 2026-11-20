/* Global salon UI enhancements: sign-out stays on current page until confirmed. */
(()=>{
 let dialog;
 function createDialog(){
  if(dialog)return dialog;
  dialog=document.createElement('dialog');dialog.className='salon-signout-dialog';
  dialog.innerHTML='<div class="signout-content"><div class="signout-icon">↗</div><h2>Sign out of Oh My Gracious?</h2><p>Your account stays signed in unless you confirm. You can return to your dashboard now.</p><p class="signout-error" role="alert" hidden></p><div class="button-row"><button type="button" class="btn ghost" data-cancel-signout>Cancel</button><form method="post" action="logout.php"><input type="hidden" name="csrf_token" value=""><button type="submit" class="btn primary">Yes, sign out</button></form></div></div>';
  document.body.append(dialog);
  dialog.querySelector('[data-cancel-signout]').addEventListener('click',()=>dialog.close());
  dialog.addEventListener('click',(event)=>{if(event.target===dialog)dialog.close()});
  return dialog;
 }
 document.addEventListener('click',async event=>{
  const link=event.target.closest('a[href]');if(!link)return;
  const path=new URL(link.href,location.href).pathname;
  if(!path.endsWith('/logout.php'))return;
  event.preventDefault();const d=createDialog(),error=d.querySelector('.signout-error'),submit=d.querySelector('[type="submit"]');
  error.hidden=true;submit.disabled=true;
  if(typeof d.showModal==='function')d.showModal();else{location.href=link.href;return;}
  try{
   const resp=await fetch('backend/public-config.php',{credentials:'same-origin',headers:{Accept:'application/json'}});
   if(!resp.ok)throw Error('Could not confirm session.');
   const result=await resp.json();if(!result.csrf_token)throw Error('Missing session token.');
   d.querySelector('[name="csrf_token"]').value=result.csrf_token;submit.disabled=false;
  }catch(e){error.textContent='Sign-out confirmation could not load. Try again or refresh the page.';error.hidden=false;}
 });
})();
