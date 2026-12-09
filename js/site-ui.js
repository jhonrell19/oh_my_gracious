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

/* OMG-RESPONSIVE-MENU-20261121: shared customer / front desk / owner navigation */
(() => {
  'use strict';
  const breakpoint = '(min-width: 0px)'; // burger menu on every screen size

  function installMenus() {
    document.querySelectorAll('header.navbar').forEach((header, index) => {
      const nav = Array.from(header.children).find(el => el.tagName === 'NAV');
      if (!nav || header.querySelector('.salon-menu-toggle')) return;

      if (!nav.id) nav.id = `salon-account-nav-${index + 1}`;
      if (!nav.hasAttribute('aria-label')) nav.setAttribute('aria-label', 'Account navigation');

      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'salon-menu-toggle';
      toggle.setAttribute('aria-controls', nav.id);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-label', 'Open navigation menu');
      toggle.innerHTML = `<span class="salon-menu-lines" aria-hidden="true"><span></span><span></span><span></span></span>`;

      header.insertBefore(toggle, nav);
      header.classList.add('salon-nav-enhanced');

      const close = (returnFocus = false) => {
        if (!header.classList.contains('salon-nav-open')) return;
        header.classList.remove('salon-nav-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Open navigation menu');
        if (returnFocus) toggle.focus();
      };
      const open = () => {
        header.classList.add('salon-nav-open');
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-label', 'Close navigation menu');
      };

      toggle.addEventListener('click', () => {
        header.classList.contains('salon-nav-open') ? close() : open();
      });
      // Existing links (and their sign-out confirmation) keep their normal behavior.
      nav.addEventListener('click', event => {
        if (event.target.closest('a[href]')) close();
      });
      document.addEventListener('pointerdown', event => {
        if (!header.contains(event.target)) close();
      });
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape') close(true);
      });

      const query = window.matchMedia(breakpoint);
      const onResize = event => { if (!event.matches) close(); };
      if (query.addEventListener) query.addEventListener('change', onResize);
      else if (query.addListener) query.addListener(onResize);
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', installMenus, { once: true });
  } else {
    installMenus();
  }
})();

/* Notifications on every signed-in page (pages with a Sign out link), not just dashboards. */
(() => {
  const start = () => {
    if (window.__omgNotifications || document.querySelector('script[src*="booking-notifications.js"]')) return;
    if (!document.querySelector('header.navbar a[href$="logout.php"]')) return;
    const s = document.createElement('script'); s.src = 'js/booking-notifications.js?v=2'; s.defer = true; document.body.append(s);
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
})();

/* Only one row-action dropdown open at a time. */
document.addEventListener('toggle',event=>{
  const d=event.target;if(!(d instanceof HTMLDetailsElement)||!d.classList.contains('action-menu')||!d.open)return;
  document.querySelectorAll('details.action-menu[open]').forEach(o=>{if(o!==d)o.open=false;});
},true);
