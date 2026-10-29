/* Local navigation only: never fabricate server activity or change chat APIs. */
(() => {
  'use strict';
  const dock = document.getElementById('lbDock');
  if (!dock) return;
  const probe = document.createElement('div');
  probe.className = 'lb-dock';
  probe.setAttribute('aria-hidden', 'true');
  probe.style.cssText = 'position:absolute;left:-9999px;top:0;';
  document.body.appendChild(probe);
  const styled = getComputedStyle(probe).display === 'none';
  probe.remove();
  if (!styled) return;

  const tabs = [...dock.querySelectorAll('.lb-tab')];
  const panels = [...dock.querySelectorAll('.lb-panel')];
  const rail = dock.querySelector('.lb-rail');
  const indicator = dock.querySelector('.lb-indicator');
  const search = document.getElementById('lbSearch');
  const storageKey = `bubblegum:nav:${dock.dataset.account}:`;
  const features = [
    { name: 'Home', url: 'home.php' },
    { name: 'Chat', url: 'chat.php' },
    { name: 'Profile', url: 'profile.php' }
  ];
  const read = (key) => {
    try { const value = JSON.parse(localStorage.getItem(storageKey + key) || '[]'); return Array.isArray(value) ? value : []; }
    catch { return []; }
  };
  const save = (key, value) => { try { localStorage.setItem(storageKey + key, JSON.stringify(value)); } catch { /* Private browsing: navigation still works. */ } };
  let pinned = read('favourites').filter(url => features.some(f => f.url === url));
  let recent = read('recent').filter(url => features.some(f => f.url === url));
  const current = location.pathname.split('/').pop();
  if (features.some(f => f.url === current)) {
    recent = [current, ...recent.filter(url => url !== current)].slice(0, 3);
    save('recent', recent);
  }
  const makeLink = feature => {
    const a = document.createElement('a'); a.href = feature.url; a.textContent = feature.name; return a;
  };
  function renderFeatures() {
    const list = document.getElementById('lbFeatures');
    const favourites = document.getElementById('lbFavourites');
    list.replaceChildren(); favourites.replaceChildren();
    const filtered = features.filter(f => f.name.toLowerCase().includes(search.value.trim().toLowerCase()));
    filtered.forEach(feature => {
      const row = document.createElement('li');
      row.appendChild(makeLink(feature));
      const pin = document.createElement('button');
      const isPinned = pinned.includes(feature.url);
      pin.type = 'button'; pin.textContent = isPinned ? 'Unpin' : 'Pin';
      pin.setAttribute('aria-label', `${pin.textContent} ${feature.name}`);
      pin.setAttribute('aria-pressed', String(isPinned));
      pin.addEventListener('click', () => {
        pinned = isPinned ? pinned.filter(url => url !== feature.url) : [...pinned, feature.url];
        save('favourites', pinned); renderFeatures();
        [...list.querySelectorAll('button')][filtered.indexOf(feature)]?.focus();
      });
      row.appendChild(pin); list.appendChild(row);
    });
    document.getElementById('lbNoFeatures').hidden = filtered.length > 0;
    pinned.forEach(url => { const row = document.createElement('li'); row.appendChild(makeLink(features.find(f => f.url === url))); favourites.appendChild(row); });
    if (!pinned.length) { const row = document.createElement('li'); row.textContent = 'Pin a feature to keep it here.'; favourites.appendChild(row); }
  }
  renderFeatures(); search.addEventListener('input', renderFeatures);
  const recentList = document.getElementById('lbRecent');
  recent.forEach(url => { const row = document.createElement('li'); row.appendChild(makeLink(features.find(f => f.url === url))); recentList.appendChild(row); });
  if (!recent.length) recentList.textContent = 'No recent pages yet.';
  // Reuse the existing contact-request badge, rather than inventing notification data.
  const sourceBadge = document.getElementById('requestBadge');
  if (sourceBadge) {
    const syncBadge = () => { const badge = document.getElementById('lbActivityBadge'); const count = Math.max(0, parseInt(sourceBadge.textContent, 10) || 0); badge.hidden = count === 0; badge.textContent = String(count); badge.setAttribute('aria-label', `${count} contact requests`); };
    syncBadge(); new MutationObserver(syncBadge).observe(sourceBadge, { childList: true, characterData: true, subtree: true });
  }
  let active = -1;
  const position = index => {
    const tab = tabs[index];
    indicator.style.width = `${tab.offsetWidth}px`;
    indicator.style.transform = `translate3d(${tab.offsetLeft}px,0,0)`;
  };
  function close(restore = true) {
    panels.forEach(p => { p.hidden = true; });
    tabs.forEach(t => t.setAttribute('aria-expanded', 'false'));
    if (restore && active >= 0) tabs[active].focus();
  }
  function open(index, repeat = true) {
    if (repeat && active === index && !panels[index].hidden) {
      close(false);
      if (current !== 'home.php') location.href = 'home.php';
      else { window.scrollTo({ top: 0, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' }); tabs[index].focus(); }
      return;
    }
    close(false); active = index;
    tabs.forEach((tab, i) => tab.classList.toggle('is-active', i === index));
    position(index); tabs[index].setAttribute('aria-expanded', 'true');
    panels[index].hidden = false; panels[index].focus();
  }
  let dragged = false;
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => { if (!dragged) open(index); });
    tab.addEventListener('keydown', event => {
      let next = index;
      if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
      else if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
      else if (event.key === 'Home') next = 0;
      else if (event.key === 'End') next = tabs.length - 1;
      else return;
      event.preventDefault(); open(next, false); tabs[next].focus();
    });
  });
  let pointer = null;
  const nearest = x => tabs.reduce((best, tab, i) => {
    const r = tab.getBoundingClientRect(); const b = tabs[best].getBoundingClientRect();
    return Math.abs(x - r.left - r.width / 2) < Math.abs(x - b.left - b.width / 2) ? i : best;
  }, 0);
  rail.addEventListener('pointerdown', event => {
    if (event.button !== 0) return;
    pointer = { id: event.pointerId, x: event.clientX }; dragged = false; rail.classList.add('is-pressed');
  });
  rail.addEventListener('pointermove', event => {
    if (!pointer || event.pointerId !== pointer.id) return;
    if (Math.abs(event.clientX - pointer.x) > 7) { dragged = true; rail.setPointerCapture(event.pointerId); }
    if (dragged) {
      indicator.style.transition = 'none';
      const bounds = rail.getBoundingClientRect();
      const x = Math.max(6, Math.min(bounds.width - indicator.offsetWidth - 6, event.clientX - bounds.left - indicator.offsetWidth / 2));
      indicator.style.transform = `translate3d(${x}px,0,0)`;
    }
  });
  const release = event => {
    if (!pointer) return;
    pointer = null; rail.classList.remove('is-pressed'); indicator.style.transition = '';
    if (dragged && event.type === 'pointerup') open(nearest(event.clientX), false);
    else position(Math.max(0, active));
    setTimeout(() => { dragged = false; }, 0);
  };
  window.addEventListener('pointerup', release); window.addEventListener('pointercancel', release);
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && active >= 0 && !panels[active].hidden) { event.preventDefault(); close(); }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') { event.preventDefault(); open(1, false); search.focus(); }
  });
  document.addEventListener('pointerdown', event => { if (!dock.contains(event.target)) close(false); });
  dock.querySelector('[data-lb-action="new-chat"]').addEventListener('click', event => {
    const trigger = document.getElementById('openUserSearch');
    if (trigger) { event.preventDefault(); close(false); trigger.click(); }
  });
  dock.hidden = false;
  document.documentElement.classList.add('lb-nav-ready');
  document.body.classList.add('has-dock');
  position(0);
  new ResizeObserver(() => position(Math.max(0, active))).observe(rail);
})();
