'use strict';
// Fills the home page's "From the menu" list with live starting prices.
// The static category names stay if the request fails.
(() => {
  const list = document.getElementById('menuList');
  if (!list) return;
  const peso = v => '₱' + Number(v).toLocaleString('en-PH', { maximumFractionDigits: 0 });
  fetch('backend/public-menu.php', { headers: { Accept: 'application/json' } })
    .then(r => r.ok ? r.json() : Promise.reject())
    .then(data => {
      if (!data || !Array.isArray(data.menu) || !data.menu.length) return;
      list.replaceChildren(...data.menu.map(item => {
        const li = document.createElement('li');
        const name = document.createElement('span'); name.className = 'menu-name'; name.textContent = item.category;
        const price = document.createElement('span'); price.className = 'menu-price';
        price.textContent = 'from ' + peso(item.from) + (item.per_nail ? ' a nail' : '');
        li.append(name, price);
        return li;
      }));
    })
    .catch(() => {});
})();
