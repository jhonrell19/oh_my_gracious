/* Standalone booking notification UI. Does not modify existing salon CSS or menu code. */
(() => {
  'use strict';
  function start() {
    const header = document.querySelector('header.navbar');
    const nav = header?.querySelector('nav');
    if (!header || !nav || header.querySelector('[data-omg-notifications]')) return;

    const style = document.createElement('style');
    style.textContent = `
      .omg-notif { position:relative;flex:0 0 auto;z-index:110;margin-left:2px; }
      .omg-notif-button { position:relative;cursor:pointer;width:46px;height:46px;display:flex;align-items:center;justify-content:center;font-size:22px;background:#fff7f8;color:#613941;border:1px solid #e4cbd0;border-radius:12px; }
      .omg-notif-button:focus-visible { outline:3px solid #8d5962;outline-offset:2px; }
      .omg-notif-badge { position:absolute;top:-5px;right:-5px;display:flex;min-width:20px;height:20px;align-items:center;justify-content:center;border-radius:99px;padding:0 5px;background:#b73d5a;color:white;font-size:11px;font-weight:800; }
      .omg-notif-badge[hidden],.omg-notif-panel[hidden] {display:none!important}
      .omg-notif-panel { position:absolute;right:0;top:calc(100% + 9px);width:min(350px,calc(100vw - 24px));max-height:430px;overflow:auto;background:#fff;color:#382e33;border:1px solid #e6d7da;border-radius:15px;box-shadow:0 15px 38px #3519222c;padding:12px;z-index:110; }
      .omg-notif-heading {display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:5px}
      .omg-notif-panel button { cursor:pointer;border:0;background:transparent;color:#8d4b63;font-size:12px;font-weight:700;padding:5px; }
      .omg-notif-item {padding:11px 5px;border-top:1px solid #eee4e7;font-size:13px}
      .omg-notif-item.unread {background:#fff5f7;border-radius:6px}
      .omg-notif-item strong {display:block;font-size:13px}
      .omg-notif-item p {margin:5px 0;font-size:12px;line-height:1.45;color:#66565d}
      .omg-notif-item a {font-size:12px;font-weight:700;margin-right:8px}
      .omg-notif-help {padding:12px 5px;color:#71636a;font-size:13px}
      .navbar.salon-nav-enhanced > .logo { min-width:0; }
      @media(max-width:480px) {.navbar.salon-nav-enhanced > .logo {max-width:calc(100% - 125px)}}
    `;
    document.head.appendChild(style);

    const box = document.createElement('div');
    box.className = 'omg-notif';
    box.dataset.omgNotifications = '1';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'omg-notif-button';
    button.setAttribute('aria-label','Notifications');
    button.setAttribute('aria-expanded','false');
    
button.innerHTML = `
  <svg width="24" height="24"
       viewBox="0 0 24 24"
       fill="none"
       stroke="#B4697A"
       stroke-width="2"
       stroke-linecap="round"
       stroke-linejoin="round"
       aria-hidden="true">
    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
    <path d="M10 21h4"/>
  </svg>
`;

    const badge = document.createElement('span');
    badge.className = 'omg-notif-badge';
    badge.hidden = true;
    button.appendChild(badge);
    const panel = document.createElement('section');
    panel.className = 'omg-notif-panel';
    panel.setAttribute('aria-label', 'Recent booking notifications');
    panel.hidden = true;
    const heading = document.createElement('div');
    heading.className = 'omg-notif-heading';
    const label = document.createElement('strong');
    label.textContent = 'Notifications';
    const markAll = document.createElement('button');
    markAll.type = 'button';
    markAll.textContent = 'Mark all read';
    heading.append(label,markAll);
    const list = document.createElement('div');
    panel.append(heading,list);
    box.append(button,panel);
    header.insertBefore(box,nav);
    let csrf = '';

    function note(message) {
      const p = document.createElement('p');
      p.className = 'omg-notif-help';
      p.textContent = message;
      list.replaceChildren(p);
    }
    async function load() {
      try {
        const response = await fetch('backend/notifications.php', {
          credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}
        });
        if (!response.ok) throw new Error('Could not retrieve notifications');
        const data = await response.json();
        if (data.status !== 'success' || !Array.isArray(data.notifications)) throw new Error('Invalid response');
        csrf = String(data.csrf_token || '');
        const unread = Math.max(0,Number(data.unread)||0);
        badge.textContent = unread > 99 ? '99+' : String(unread);
        badge.hidden = !unread;
        list.replaceChildren();
        if (!data.notifications.length) { note('No notifications yet.');return; }
        data.notifications.forEach(n => {
          const article = document.createElement('article');
          article.className = 'omg-notif-item' + (Number(n.is_read) ? '' : ' unread');
          const title = document.createElement('strong');
          title.textContent = String(n.title || 'Booking update');
          const message = document.createElement('p');
          message.textContent = String(n.message || '');
          article.append(title,message);
          const target = String(n.link || '');
          if (target === 'booking-history.php' || target === 'admin-bookings.php') {
            const link = document.createElement('a');
            link.href = target;
            link.textContent = 'Open booking';
            article.append(link);
          }
          if (!Number(n.is_read)) {
            const read = document.createElement('button');
            read.type = 'button';
            read.textContent = 'Mark read';
            read.addEventListener('click', () => mark(n.id));
            article.append(read);
          }
          list.append(article);
        });
      } catch (e) { note('Notifications unavailable. Check Steps 3â€“5.'); }
    }
    async function mark(id, all=false) {
      if (!csrf) return;
      const form = new URLSearchParams({csrf_token:csrf});
      if (all) form.set('mark_all','1');
      else form.set('notification_id',String(id));
      try {
        const r = await fetch('backend/notifications.php', {
          method:'POST',credentials:'same-origin',
          headers:{'Content-Type':'application/x-www-form-urlencoded',Accept:'application/json'},
          body:form
        });
        if (!r.ok) throw new Error('Update failed');
        await load();
      } catch(e) { note('Could not mark notifications as read. Refresh and try again.'); }
    }
    button.addEventListener('click', () => {
      panel.hidden = !panel.hidden;
      button.setAttribute('aria-expanded',String(!panel.hidden));
      if (!panel.hidden) load();
    });
    markAll.addEventListener('click', () => mark(0,true));
    document.addEventListener('click', event => {
      if (!box.contains(event.target)) {
        panel.hidden = true;
        button.setAttribute('aria-expanded','false');
      }
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') {panel.hidden = true;button.setAttribute('aria-expanded','false');}
    });
    window.addEventListener('focus', load);
    window.setInterval(() => {if (!document.hidden) load();}, 60000);
    load();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true});
  else start();
})();