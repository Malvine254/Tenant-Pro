(function () {
  'use strict';
  const API = window.PWA.api;
  const BASE = window.PWA.base;
  const $app = document.getElementById('app');
  const S = { token: localStorage.getItem('sx_token'), user: null, cache: {} };

  // ---------- helpers ----------
  const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const money = (n) => 'KES ' + Number(n || 0).toLocaleString('en-KE', { maximumFractionDigits: 2 });
  const date = (v) => { if (!v) return ''; const d = new Date(typeof v === 'number' && v < 1e12 ? v * 1000 : v); return isNaN(d) ? '' : d.toLocaleDateString('en-KE', { day: 'numeric', month: 'short', year: 'numeric' }); };
  const time = (v) => { const d = new Date(v); return isNaN(d) ? '' : d.toLocaleString('en-KE', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); };
  const list = (x) => Array.isArray(x) ? x : (x && Array.isArray(x.data) ? x.data : []);
  const pick = (o, ...k) => { for (const key of k) if (o && o[key] != null) return o[key]; return undefined; };
  const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }));
  const $ = (s, r) => (r || document).querySelector(s);

  function toast(msg) {
    const t = $('#toast'); t.textContent = msg; t.hidden = false;
    clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 3500);
  }

  async function api(method, path, body, opts) {
    opts = opts || {};
    const headers = { Accept: 'application/json' };
    if (S.token) headers.Authorization = 'Bearer ' + S.token;
    let payload;
    if (body instanceof FormData) payload = body;
    else if (body) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
    let res;
    try { res = await fetch(API + path, { method, headers, body: payload }); }
    catch (e) { throw new Error('No internet connection. Please try again.'); }
    if (opts.blob) { if (!res.ok) throw new Error('Could not download file.'); return res.blob(); }
    let data = null; try { data = await res.json(); } catch (_) {}
    if (res.status === 401 && S.token && !opts.noLogout) { logout(true); throw new Error('Session expired. Please sign in again.'); }
    if (!res.ok) {
      let m = data && (data.message || data.error);
      if (data && data.errors) m = Object.values(data.errors).flat()[0] || m;
      throw new Error(m || 'Request failed (' + res.status + ')');
    }
    return data;
  }

  function setSession(r) {
    S.token = pick(r, 'accessToken', 'access_token', 'token');
    localStorage.setItem('sx_token', S.token);
    S.user = r.user || null;
  }
  function logout(silent) {
    if (!silent && S.token) api('POST', '/auth/logout', null, { noLogout: true }).catch(() => {});
    S.token = null; S.user = null; S.cache = {};
    localStorage.removeItem('sx_token');
    go('/login', true);
  }

  async function openPdf(path) {
    try {
      const blob = await api('GET', path, null, { blob: true });
      const url = URL.createObjectURL(blob);
      const w = window.open(url, '_blank');
      if (!w) location.href = url;
    } catch (e) { toast(e.message); }
  }

  // ---------- router ----------
  const PUBLIC = ['/login', '/register', '/forgot'];
  function path() { return location.pathname.replace(/^\/app/, '').replace(/\/+$/, '') || '/'; }
  function go(p, replace) {
    const url = BASE + (p === '/' ? '/' : p);
    if (replace) history.replaceState({}, '', url); else history.pushState({}, '', url);
    render();
  }
  window.addEventListener('popstate', render);
  document.addEventListener('click', (e) => {
    const a = e.target.closest('a[data-go]');
    if (a) { e.preventDefault(); go(a.getAttribute('data-go')); }
  });

  const ICONS = {
    home: '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
    bill: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
    wrench: '<path d="M14.7 6.3a4 4 0 005.4 5.4l-9.4 9.4a2.1 2.1 0 01-3-3z"/><path d="M14.7 6.3l3-3 3 3-3 3"/>',
    chat: '<path d="M21 12a8 8 0 01-11.5 7.2L4 21l1.8-5.5A8 8 0 1121 12z"/>',
    grid: '<rect x="4" y="4" width="6" height="6" rx="1.5"/><rect x="14" y="4" width="6" height="6" rx="1.5"/><rect x="4" y="14" width="6" height="6" rx="1.5"/><rect x="14" y="14" width="6" height="6" rx="1.5"/>',
    bell: '<path d="M6 8a6 6 0 0112 0c0 7 3 8 3 8H3s3-1 3-8z"/><path d="M10 20a2 2 0 004 0"/>',
    card: '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3 10h18M7 15h4"/>',
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0116 0"/>',
    phone: '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2"/>',
    clip: '<path d="M21 11l-8.5 8.5a5 5 0 01-7-7L14 4a3.5 3.5 0 015 5l-8.5 8.5a2 2 0 01-3-3L14.5 7"/>',
    chev: '<path d="M9 6l6 6-6 6"/>',
    send: '<path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4z"/>',
    check: '<path d="M5 12l5 5 9-10"/>',
    key: '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
  };
  const ic = (n, cls) => `<svg class="ic ${cls || ''}" viewBox="0 0 24 24" aria-hidden="true">${ICONS[n]}</svg>`;
  const TABS = [['/', 'home', 'Home'], ['/invoices', 'bill', 'Bills'], ['/maintenance', 'wrench', 'Repairs'], ['/support', 'chat', 'Chat'], ['/more', 'grid', 'More']];

  function shell(active, html) {
    const tabs = TABS.map((t) => `<a data-go="${t[0]}" class="${active === t[0] ? 'on' : ''}">${ic(t[1])}<span>${t[2]}</span></a>`).join('');
    $app.innerHTML = `<div class="page">${html}</div><nav class="tabs">${tabs}</nav>`;
  }

  let renderToken = 0;
  async function render() {
    const my = ++renderToken;
    stopChat();
    const p = path();
    if (!S.token) { if (!PUBLIC.includes(p)) return go('/login', true); return authPage(p); }
    if (PUBLIC.includes(p)) return go('/', true);
    if (!S.user) {
      $app.innerHTML = '<div class="splash"><p>Loading…</p></div>';
      try { S.user = await api('GET', '/users/me/profile'); } catch (e) { if (S.token) { toast(e.message); } return; }
    }
    if (my !== renderToken) return;
    const pages = { '/': home, '/invoices': invoices, '/payments': payments, '/rental': rental, '/maintenance': maintenance, '/notifications': notifications, '/support': support, '/more': more, '/account': account };
    const fn = pages[p] || home;
    try { await fn(); } catch (e) { shell(p, `<div class="card err">${esc(e.message)}</div>`); }
    window.scrollTo(0, 0);
  }

  // ---------- auth ----------
  function authPage(p) {
    const logo = `<img class="logo" src="${BASE.replace(/\/app$/, '')}/pwa/icon-192.png" alt=""><h1>Starmax Tenant Services</h1>`;
    if (p === '/register') {
      $app.innerHTML = `<div class="auth">${logo}<p class="sub">Create your tenant account</p>
        <form id="f"><label>First name</label><input name="firstName" required>
        <label>Last name</label><input name="lastName">
        <label>Email</label><input name="email" type="email" required>
        <label>Phone (07XXXXXXXX)</label><input name="phoneNumber" type="tel" required>
        <label>Password</label><input name="password" type="password" minlength="8" required>
        <button class="btn">Create account</button><div class="err" id="e"></div></form>
        <p style="text-align:center;margin-top:14px"><a data-go="/login" href="#">Back to sign in</a></p></div>`;
      $('#f').onsubmit = async (ev) => {
        ev.preventDefault(); const b = $('#f .btn'); b.disabled = true;
        try {
          const d = Object.fromEntries(new FormData(ev.target)); d.role = 'TENANT';
          const r = await api('POST', '/auth/register', d);
          toast(r.message || 'Account created. Please verify your email.');
          verifyEmailPage(d.email);
        } catch (e) { $('#e').textContent = e.message; b.disabled = false; }
      };
      return;
    }
    if (p === '/forgot') {
      $app.innerHTML = `<div class="auth">${logo}<p class="sub">Reset your password</p>
        <form id="f"><label>Email</label><input name="email" type="email" required>
        <button class="btn">Send reset code</button><div class="err" id="e"></div></form>
        <p style="text-align:center;margin-top:14px"><a data-go="/login" href="#">Back to sign in</a></p></div>`;
      $('#f').onsubmit = async (ev) => {
        ev.preventDefault(); const email = ev.target.email.value;
        try { await api('POST', '/auth/forgot-password', { email }); toast('Check your email for the code'); resetPage(email); }
        catch (e) { $('#e').textContent = e.message; }
      };
      return;
    }
    $app.innerHTML = `<div class="auth">${logo}<p class="sub">Sign in to pay rent and manage your home</p>
      <div id="mode"><button type="button" class="chip on" data-m="pw">Password</button><button type="button" class="chip" data-m="otp">SMS code</button></div>
      <form id="f"></form><div class="err" id="e"></div>
      <p style="text-align:center;margin-top:12px"><a data-go="/forgot" href="#">Forgot password?</a></p>
      <p style="text-align:center;margin-top:8px">New here? <a data-go="/register" href="#">Create account</a></p>
      ${installHint()}</div>`;
    const form = $('#f');
    const mode = (m) => {
      document.querySelectorAll('#mode .chip').forEach((c) => c.classList.toggle('on', c.dataset.m === m));
      $('#e').textContent = '';
      if (m === 'pw') {
        form.innerHTML = '<label>Email</label><input name="email" type="email" required><label>Password</label><input name="password" type="password" required><button class="btn">Sign in</button>';
        form.onsubmit = async (ev) => {
          ev.preventDefault(); const b = $('.btn', form); b.disabled = true;
          try { const r = await api('POST', '/auth/login', { email: form.email.value, password: form.password.value }); setSession(r); await afterLogin(r); }
          catch (e) { $('#e').textContent = e.message; b.disabled = false; if (/verif/i.test(e.message)) verifyEmailLink(form.email.value); }
        };
      } else {
        form.innerHTML = '<label>Phone number</label><input name="phone" type="tel" placeholder="07XXXXXXXX" required><button class="btn">Send code</button>';
        form.onsubmit = async (ev) => {
          ev.preventDefault(); const phone = form.phone.value; const b = $('.btn', form); b.disabled = true;
          try {
            await api('POST', '/auth/otp/request', { phoneNumber: phone });
            form.innerHTML = '<label>Enter the 6-digit code</label><input name="code" inputmode="numeric" maxlength="6" required><button class="btn">Verify</button>';
            form.onsubmit = async (e2) => {
              e2.preventDefault();
              try { const r = await api('POST', '/auth/otp/verify', { phoneNumber: phone, code: form.code.value }); setSession(r); await afterLogin(r); }
              catch (e) { $('#e').textContent = e.message; }
            };
          } catch (e) { $('#e').textContent = e.message; b.disabled = false; }
        };
      }
    };
    document.querySelectorAll('#mode .chip').forEach((c) => { c.onclick = () => mode(c.dataset.m); });
    mode('pw');
  }

  function verifyEmailLink(email) {
    $('#e').innerHTML += ` <a href="#" id="ve">Verify email</a>`;
    $('#ve').onclick = (ev) => { ev.preventDefault(); verifyEmailPage(email, true); };
  }
  async function verifyEmailPage(email, send) {
    if (send) { try { await api('POST', '/auth/email-otp/request', { email }); } catch (e) { toast(e.message); } }
    $app.innerHTML = `<div class="auth"><h1>Verify your email</h1><p class="sub">Enter the code sent to ${esc(email)}</p>
      <form id="f"><label>Code</label><input name="code" inputmode="numeric" required><button class="btn">Verify</button><div class="err" id="e"></div></form>
      <p style="text-align:center;margin-top:14px"><a data-go="/login" href="#">Back to sign in</a></p></div>`;
    $('#f').onsubmit = async (ev) => {
      ev.preventDefault();
      try { const r = await api('POST', '/auth/email-otp/verify', { email, code: ev.target.code.value }); setSession(r); await afterLogin(r); }
      catch (e) { $('#e').textContent = e.message; }
    };
  }
  function resetPage(email) {
    $app.innerHTML = `<div class="auth"><h1>Set new password</h1>
      <form id="f"><label>Code from email</label><input name="code" required><label>New password</label><input name="pw" type="password" minlength="8" required>
      <button class="btn">Reset password</button><div class="err" id="e"></div></form></div>`;
    $('#f').onsubmit = async (ev) => {
      ev.preventDefault();
      try { await api('POST', '/auth/reset-password', { email, code: ev.target.code.value, newPassword: ev.target.pw.value }); toast('Password updated. Sign in now.'); go('/login', true); }
      catch (e) { $('#e').textContent = e.message; }
    };
  }
  async function afterLogin(r) {
    if (r.requiresPasswordChange) toast('Please change your password in Account.');
    S.user = null; go('/', true);
  }

  // ---------- install / update hints ----------
  function isStandalone() { return window.navigator.standalone || matchMedia('(display-mode: standalone)').matches; }
  let deferredInstall = null;
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); deferredInstall = e; });
  function installHint() {
    if (isStandalone()) return '';
    const ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
    return `<div class="banner" style="margin-top:20px">${ios
      ? 'Install this app: tap <b>Share</b> then <b>Add to Home Screen</b>.'
      : 'Tip: use your browser menu → <b>Install app</b> / <b>Add to Home screen</b>.'}</div>`;
  }

  // ---------- data ----------
  async function loadInvoices(force) {
    if (!S.cache.invoices || force) S.cache.invoices = list(await api('GET', '/invoices?per_page=100'));
    return S.cache.invoices;
  }
  const balance = (i) => Math.max(0, Number(pick(i, 'totalAmount', 'total_amount', 'amount') || 0) - Number(pick(i, 'paidAmount', 'paid_amount') || 0));
  const invTitle = (i) => {
    const t = pick(i, 'billingType', 'billing_type') || 'RENT';
    const per = pick(i, 'billingPeriod', 'billing_period') || ((pick(i, 'periodMonth', 'period_month') || '') + '/' + (pick(i, 'periodYear', 'period_year') || ''));
    return t.charAt(0) + t.slice(1).toLowerCase() + ' · ' + per;
  };
  const unitLine = (i) => { const u = i.unit || {}; return [u.property && u.property.name, pick(u, 'unitName', 'unitNumber', 'unit_number')].filter(Boolean).join(' · '); };
  const initials = () => ((S.user.firstName || S.user.fullName || S.user.email || '?')[0] || '?').toUpperCase();

  // ---------- screens ----------
  async function home() {
    const [inv, notes] = await Promise.all([loadInvoices(true), api('GET', '/notifications').then(list).catch(() => [])]);
    const due = inv.filter((i) => balance(i) > 0 && String(i.status).toUpperCase() !== 'PAID');
    const total = due.reduce((s, i) => s + balance(i), 0);
    const unread = notes.filter((n) => !pick(n, 'isRead', 'is_read')).length;
    const name = S.user.firstName || S.user.fullName || 'there';
    shell('/', `<div class="topbar"><div><div class="muted">Welcome back</div><h2 style="margin:0">${esc(name)}</h2></div>
      <a data-go="/notifications" class="avatar">${ic('bell')}${unread ? '<sup>' + unread + '</sup>' : ''}</a></div>
      <div class="card hero"><div class="muted">Outstanding balance</div><div class="big">${money(total)}</div>
      <div class="muted">${due.length} unpaid bill${due.length === 1 ? '' : 's'}</div>
      <a data-go="/invoices" class="btn">Pay now</a></div>
      ${due.slice(0, 3).map((i) => `<div class="card row"><div><b>${esc(invTitle(i))}</b><div class="muted">${esc(unitLine(i))} · due ${date(pick(i, 'dueDate', 'due_date'))}</div></div><div><b>${money(balance(i))}</b></div></div>`).join('')}
      <div class="tiles">
        <a data-go="/rental" class="tile"><span class="ib">${ic('home')}</span>My rental</a>
        <a data-go="/payments" class="tile"><span class="ib">${ic('card')}</span>Payments</a>
        <a data-go="/support" class="tile"><span class="ib">${ic('chat')}</span>Support</a>
      </div>
      ${installHint()}`);
  }

  async function invoices() {
    const inv = await loadInvoices(true);
    const unpaid = inv.filter((i) => balance(i) > 0 && String(i.status).toUpperCase() !== 'PAID');
    const paid = inv.filter((i) => !unpaid.includes(i));
    const row = (i, sel) => `<div class="card"><div class="sel">${sel ? `<input type="checkbox" class="pick" value="${esc(i.id)}" data-bal="${balance(i)}" checked>` : ''}
      <div style="flex:1"><div class="row"><b>${esc(invTitle(i))}</b><span class="badge ${esc(i.status)}">${esc(i.status)}</span></div>
      <div class="muted">${esc(unitLine(i))}</div><div class="muted">Due ${date(pick(i, 'dueDate', 'due_date'))}</div>
      <div class="row" style="margin-top:6px"><span>${money(pick(i, 'totalAmount', 'total_amount', 'amount'))}</span><span class="muted">Balance ${money(balance(i))}</span></div>
      <a href="#" class="pdf" data-id="${esc(i.id)}">Download PDF</a></div></div></div>`;
    shell('/invoices', `<h2>Bills</h2>${unpaid.length ? unpaid.map((i) => row(i, true)).join('') : '<div class="card muted">No unpaid bills. You are all caught up.</div>'}
      ${unpaid.length ? '<button class="btn" id="pay">Pay selected</button>' : ''}
      ${paid.length ? '<h2 style="margin-top:20px">Paid</h2>' + paid.map((i) => row(i, false)).join('') : ''}`);
    document.querySelectorAll('.pdf').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/invoices/' + a.dataset.id + '/pdf'); }; });
    const b = $('#pay');
    if (b) b.onclick = () => {
      const ids = [...document.querySelectorAll('.pick:checked')].map((c) => c.value);
      const amt = [...document.querySelectorAll('.pick:checked')].reduce((s, c) => s + Number(c.dataset.bal), 0);
      if (!ids.length) return toast('Select at least one bill');
      payDialog(ids, amt);
    };
  }

  async function payDialog(ids, amount) {
    let manual = null;
    try { manual = await api('POST', '/payments/manual-instructions', { invoiceIds: ids }); } catch (_) {}
    const phone = (S.user.phoneNumber || '').replace(/^\+?254/, '0');
    const stk = !manual || manual.stkAvailable !== false;
    shell('/invoices', `<h2>Pay ${money(amount)}</h2>
      ${stk ? `<div class="card"><b>M-Pesa prompt (STK Push)</b><label>M-Pesa phone number</label><input id="ph" type="tel" value="${esc(phone)}">
        <button class="btn" id="go">Send prompt</button><div class="muted" id="st" style="margin-top:8px"></div></div>` : ''}
      ${manual && manual.available ? `<div class="card"><b>Pay manually</b><div class="muted">${esc(manual.paymentType === 'TILL' ? 'Buy Goods Till' : 'Paybill')}</div>
        <div class="big">${esc(manual.businessNumber)}</div>${manual.accountReference ? `<div>Account: <b>${esc(manual.accountReference)}</b></div>` : ''}
        ${manual.businessName ? `<div class="muted">${esc(manual.businessName)}</div>` : ''}${manual.note ? `<div class="muted">${esc(manual.note)}</div>` : ''}</div>` : ''}
      ${!stk && !(manual && manual.available) ? `<div class="card muted">${esc((manual && (manual.stkMessage || manual.message)) || 'Payment is not available right now.')}</div>` : ''}
      <button class="btn sec" id="back">Back</button>`);
    $('#back').onclick = () => go('/invoices');
    const g = $('#go');
    if (g) g.onclick = async () => {
      g.disabled = true; $('#st').textContent = 'Sending…';
      try {
        const r = await api('POST', '/payments/pay', { invoiceIds: ids, phoneNumber: $('#ph').value.trim(), amount });
        $('#st').textContent = (r.message || 'Prompt sent. Enter your M-Pesa PIN on your phone.') + ' We will update your bill once paid.';
        S.cache.invoices = null;
        setTimeout(() => { g.disabled = false; }, 15000);
      } catch (e) { $('#st').textContent = e.message; g.disabled = false; }
    };
  }

  async function payments() {
    const ps = list(await api('GET', '/payments?per_page=100'));
    shell('/more', `<h2>Payment history</h2>${ps.length ? ps.map((p) => `<div class="card"><div class="row"><b>${money(p.amount)}</b><span class="badge ${esc(p.status)}">${esc(p.status)}</span></div>
      <div class="muted">${date(pick(p, 'paidAt', 'paid_at', 'createdAt', 'created_at'))}${p.invoice ? ' · ' + esc(invTitle(p.invoice)) : ''}</div>
      ${['SUCCESS', 'SUCCESSFUL', 'COMPLETED'].includes(String(p.status).toUpperCase()) ? `<a href="#" class="rc" data-id="${esc(p.id)}">Receipt PDF</a>` : ''}</div>`).join('') : '<div class="card muted">No payments yet.</div>'}`);
    document.querySelectorAll('.rc').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/payments/' + a.dataset.id + '/receipt-pdf'); }; });
  }

  async function rental() {
    S.user = await api('GET', '/users/me/profile');
    let profiles = S.user.tenantProfiles && S.user.tenantProfiles.length ? S.user.tenantProfiles : (S.user.tenantProfile ? [S.user.tenantProfile] : []);
    let trust = null; try { trust = await api('GET', '/users/me/trust-score'); } catch (_) {}
    shell('/more', `<h2>My rental</h2>${profiles.length ? profiles.map((t) => {
      const u = t.unit || {}; const pr = u.property || {}; const ll = pr.landlord || {};
      const photos = (pick(u, 'interiorGallery', 'interior_gallery') || []);
      const pid = pr.id || '';
      return `<div class="card"><b>${esc(pr.name || 'Property')}</b><div class="muted">${esc([pick(pr, 'addressLine', 'address_line'), pr.city].filter(Boolean).join(', '))}</div>
        <div style="margin-top:8px">Unit <b>${esc(pick(u, 'unitName', 'unitNumber', 'unit_number') || '')}</b>${u.bedrooms != null ? ' · ' + u.bedrooms + ' bed' : ''}</div>
        <div>Rent <b>${money(pick(u, 'rentAmount', 'rent_amount'))}</b></div>
        <div class="muted">Moved in ${date(t.moveInDate)} · ${t.isActive === false ? 'Ended' : 'Active'}</div>
        ${ll.id ? `<div class="muted">Landlord: ${esc(pick(ll, 'fullName', 'full_name') || [ll.firstName, ll.lastName].filter(Boolean).join(' '))} ${esc(pick(ll, 'phoneNumber', 'phone_number') || '')}</div>` : ''}
        ${photos.length ? '<div class="photos">' + photos.map((p) => `<img src="${esc(p.url)}" alt="${esc(p.label)}" loading="lazy">`).join('') + '</div>' : ''}
        <a href="#" class="lease" data-p="${esc(pid)}">Lease agreement PDF</a></div>`;
    }).join('') : '<div class="card muted">No active rental yet. Ask your landlord for an invite code.</div>'}
      <div class="card"><b>Join a property</b><label>Invitation code</label><input id="code"><button class="btn sm" id="join" style="margin-top:10px">Join</button></div>
      ${trust ? `<div class="card"><b>Trust score</b><div class="big">${esc(pick(trust, 'score', 'totalScore') ?? '-')}</div><a href="#" id="cert">Download certificate</a></div>` : ''}`);
    document.querySelectorAll('.lease').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/users/me/lease-pdf' + (a.dataset.p ? '?property_id=' + a.dataset.p : '')); }; });
    const c = $('#cert'); if (c) c.onclick = (e) => { e.preventDefault(); openPdf('/users/me/trust-certificate'); };
    $('#join').onclick = async () => {
      const code = $('#code').value.trim(); if (!code) return;
      try { const r = await api('POST', '/invitations/accept', { code }); toast(r.message || 'Joined'); S.user = null; render(); } catch (e) { toast(e.message); }
    };
  }

  async function maintenance() {
    const items = list(await api('GET', '/maintenance'));
    shell('/maintenance', `<h2>Maintenance</h2>
      <div class="card"><b>New request</b><label>Title</label><input id="t"><label>Description</label><textarea id="d"></textarea>
      <label>Priority</label><select id="pr"><option>LOW</option><option selected>MEDIUM</option><option>HIGH</option></select>
      <button class="btn" id="sub">Submit request</button></div>
      ${items.map((m) => `<div class="card"><div class="row"><b>${esc(m.title)}</b><span class="badge ${esc(m.status)}">${esc(String(m.status).replace('_', ' '))}</span></div>
        <div class="muted">${esc(m.description)}</div><div class="muted">${esc(m.priority)} · ${date(pick(m, 'createdAt', 'created_at'))}</div></div>`).join('') || '<div class="card muted">No requests yet.</div>'}`);
    $('#sub').onclick = async () => {
      const title = $('#t').value.trim(), description = $('#d').value.trim();
      if (!title || !description) return toast('Enter a title and description');
      try { await api('POST', '/maintenance', { title, description, priority: $('#pr').value, clientRequestId: uuid() }); toast('Request submitted'); render(); } catch (e) { toast(e.message); }
    };
  }

  async function notifications() {
    const items = list(await api('GET', '/notifications'));
    shell('/more', `<div class="row"><h2>Notifications</h2>${items.length ? '<button class="btn sm sec" id="all">Mark all read</button>' : ''}</div>
      ${items.map((n) => `<div class="card ${pick(n, 'isRead', 'is_read') ? '' : 'unread'}" data-id="${esc(n.id)}"><b>${esc(n.title)}</b><div>${esc(n.message)}</div><div class="muted">${time(pick(n, 'createdAt', 'created_at'))}</div></div>`).join('') || '<div class="card muted">Nothing here yet.</div>'}
      <div class="card"><b>Push notifications</b><div class="muted">Get alerts on this device.</div><button class="btn sm" id="push">Enable</button></div>`);
    document.querySelectorAll('[data-id]').forEach((el) => { el.onclick = () => { api('PATCH', '/notifications/' + el.dataset.id + '/read').catch(() => {}); el.classList.remove('unread'); }; });
    const all = $('#all'); if (all) all.onclick = async () => { try { await api('POST', '/notifications/mark-all-read'); render(); } catch (e) { toast(e.message); } };
    $('#push').onclick = enablePush;
    if ('serviceWorker' in navigator) navigator.serviceWorker.ready.then((r) => r.pushManager.getSubscription()).then((s) => { if (s && $('#push')) $('#push').textContent = 'Turn off'; }).catch(() => {});
  }

  async function enablePush() {
    if (!('Notification' in window) || !('serviceWorker' in navigator) || !('PushManager' in window)) {
      return toast('Push needs this app installed to the home screen (iOS 16.4+) or a supported browser.');
    }
    try {
      const reg = await navigator.serviceWorker.ready;
      const existing = await reg.pushManager.getSubscription();
      if (existing) {
        await api('POST', '/push/unsubscribe', { endpoint: existing.endpoint }).catch(() => {});
        await existing.unsubscribe();
        $('#push').textContent = 'Enable';
        return toast('Notifications turned off on this device');
      }
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') return toast('Notifications were not allowed');
      const k = await api('GET', '/push/key');
      const raw = atob((k.publicKey || k.key).replace(/-/g, '+').replace(/_/g, '/'));
      const key = Uint8Array.from(raw, (c) => c.charCodeAt(0));
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
      await api('POST', '/push/subscribe', sub.toJSON());
      $('#push').textContent = 'Turn off';
      toast('Notifications enabled on this device');
    } catch (e) { toast(e.message || 'Could not enable notifications'); }
  }

  // ---------- support chat ----------
  let chatTimer = null;
  function stopChat() { if (chatTimer) { clearInterval(chatTimer); chatTimer = null; } }
  const TOPICS = ['General', 'Billing', 'Maintenance', 'Lease', 'Security', 'Utilities'];
  async function support() {
    let topic = 'General', attach = null;
    shell('/support', `<h2>Support chat</h2><div id="tp"></div><div class="msgs" id="ms"></div><div style="height:70px"></div>`);
    $('.page').insertAdjacentHTML('afterend', `<div class="chatbar"><div class="in"><label class="chip" style="margin:0;cursor:pointer">${ic('clip')}<input id="fl" type="file" hidden></label><input type="text" id="tx" placeholder="Type a message"><button class="btn sm" id="sd">${ic('send')}</button></div></div>`);
    const tp = $('#tp');
    const drawTopics = () => { tp.innerHTML = TOPICS.map((t) => `<button class="chip ${t === topic ? 'on' : ''}" data-t="${t}">${t}</button>`).join(''); tp.querySelectorAll('.chip').forEach((c) => { c.onclick = () => { topic = c.dataset.t; drawTopics(); }; }); };
    drawTopics();
    let lastCount = -1;
    const load = async () => {
      const ms = list(await api('GET', '/support/messages')).sort((a, b) => (a.timestamp || 0) - (b.timestamp || 0));
      const box = $('#ms'); if (!box) return;
      if (ms.length === lastCount) return; lastCount = ms.length;
      box.innerHTML = ms.map((m) => `<div class="msg ${m.isFromTenant ? 'me' : ''}">${m.isAi ? '<small>AI assistant</small>' : ''}${esc(m.message)}${m.attachmentUri ? `<br><a href="${esc(m.attachmentUri)}" target="_blank" rel="noopener">${esc(m.attachmentName || 'Attachment')}</a>` : ''}<small>${time(m.timestamp > 1e12 ? m.timestamp : m.timestamp * 1000)}</small></div>`).join('') || '<div class="muted">No messages yet. Say hello.</div>';
      window.scrollTo(0, document.body.scrollHeight);
    };
    await load();
    chatTimer = setInterval(() => { load().catch(() => {}); api('POST', '/support/heartbeat').catch(() => {}); }, 5000);
    $('#fl').onchange = (e) => { attach = e.target.files[0] || null; if (attach) toast('Attached: ' + attach.name); };
    $('#sd').onclick = async () => {
      const text = $('#tx').value.trim(); if (!text && !attach) return;
      const btn = $('#sd'); btn.disabled = true;
      try {
        const body = { topic, text: text || 'Attachment shared', clientMessageId: uuid() };
        if (attach) { const fd = new FormData(); fd.append('file', attach); const up = await api('POST', '/support/upload', fd); body.attachmentUri = up.attachmentUri; body.attachmentName = up.attachmentName || attach.name; }
        await api('POST', '/support/messages', body);
        $('#tx').value = ''; attach = null; $('#fl').value = ''; lastCount = -1; await load();
      } catch (e) { toast(e.message); }
      btn.disabled = false;
    };
  }
  // The chat bar lives outside .page, so remove it on navigation.
  const _stop = stopChat;
  stopChat = function () { _stop(); document.querySelectorAll('.chatbar').forEach((n) => n.remove()); };

  // ---------- more / account ----------
  async function more() {
    const item = (go, icon, label) => `<div class="card menu"><a data-go="${go}" href="#"><span class="ib">${ic(icon)}</span>${label}${ic('chev', 'chev')}</a></div>`;
    shell('/more', `<h2>More</h2>
      ${item('/rental', 'home', 'My rental')}${item('/payments', 'card', 'Payment history')}${item('/notifications', 'bell', 'Notifications')}${item('/account', 'user', 'Account & settings')}
      <div class="card menu"><a href="${window.PWA.apkUrl}"><span class="ib">${ic('phone')}</span>Android app (APK)${ic('chev', 'chev')}</a></div>
      <button class="btn sec" id="lo">Sign out</button>`);
    $('#lo').onclick = () => logout();
  }

  async function account() {
    S.user = await api('GET', '/users/me/profile');
    const u = S.user; const s = u.appSettings || {};
    shell('/more', `<h2>Account</h2><div class="card" style="text-align:center">
      ${u.profileImageUrl ? `<img class="avatar" style="width:84px;height:84px;margin:0 auto" src="${esc(u.profileImageUrl)}" alt="">` : `<div class="avatar" style="width:84px;height:84px;margin:0 auto;font-size:30px">${esc(initials())}</div>`}
      <label class="chip" style="margin-top:10px;cursor:pointer">Change photo<input id="img" type="file" accept="image/*" hidden></label></div>
      <div class="card"><label>First name</label><input id="fn" value="${esc(u.firstName || '')}"><label>Last name</label><input id="ln" value="${esc(u.lastName || '')}">
      <label>Phone</label><input id="ph" value="${esc(u.phoneNumber || '')}"><label>Email</label><input id="em" value="${esc(u.email || '')}">
      <label>Emergency contact name</label><input id="en" value="${esc(u.emergencyContactName || '')}"><label>Emergency contact phone</label><input id="ep" value="${esc(u.emergencyContactPhone || '')}">
      <button class="btn" id="sv">Save profile</button></div>
      <div class="card"><div class="switch"><span>Push notifications</span><input type="checkbox" id="s1" ${s.notificationsEnabled !== false ? 'checked' : ''}></div>
      <div class="switch"><span>Email notifications</span><input type="checkbox" id="s2" ${s.emailNotificationsEnabled !== false ? 'checked' : ''}></div></div>
      <div class="card"><b>Change password</b><label>Current password</label><input id="cp" type="password"><label>New password</label><input id="np" type="password" minlength="8">
      <button class="btn" id="pw">Update password</button></div>
      <button class="btn sec" id="lo">Sign out</button>`);
    $('#sv').onclick = async () => {
      try {
        S.user = await api('PATCH', '/users/me/profile', { firstName: $('#fn').value, lastName: $('#ln').value, phoneNumber: $('#ph').value, email: $('#em').value, emergencyContactName: $('#en').value, emergencyContactPhone: $('#ep').value });
        toast('Profile saved');
      } catch (e) { toast(e.message); }
    };
    ['s1:notificationsEnabled', 's2:emailNotificationsEnabled'].forEach((p) => {
      const [id, key] = p.split(':');
      $('#' + id).onchange = async (e) => { try { await api('PATCH', '/users/me/profile', { appSettings: { [key]: e.target.checked } }); toast('Saved'); } catch (er) { toast(er.message); } };
    });
    $('#img').onchange = async (e) => {
      const f = e.target.files[0]; if (!f) return;
      const fd = new FormData(); fd.append('file', f);
      try { S.user = await api('POST', '/users/me/profile-image', fd); toast('Photo updated'); render(); } catch (er) { toast(er.message); }
    };
    $('#pw').onclick = async () => {
      try { const r = await api('POST', '/users/me/password', { currentPassword: $('#cp').value, password: $('#np').value, passwordConfirmation: $('#np').value }); toast(r.message || 'Password updated'); $('#cp').value = $('#np').value = ''; } catch (e) { toast(e.message); }
    };
    $('#lo').onclick = () => logout();
  }

  // ---------- service worker with auto-update ----------
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/app-sw.js', { scope: '/app/' }).then((reg) => {
      reg.update();
      document.addEventListener('visibilitychange', () => { if (!document.hidden) reg.update(); });
    }).catch(() => {});
    const hadController = !!navigator.serviceWorker.controller;
    let reloaded = false;
    navigator.serviceWorker.addEventListener('controllerchange', () => { if (reloaded || !hadController) return; reloaded = true; location.reload(); });
  }

  render();
})();
