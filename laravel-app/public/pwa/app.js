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
    menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
    back: '<path d="M19 12H5M12 5l-7 7 7 7"/>',
    arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
    download: '<path d="M12 3v12M7 10l5 5 5-5M5 21h14"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
    mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
    lock: '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 018 0v3"/>',
    help: '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 115 0c0 1.5-2.5 2-2.5 3.5M12 17h.01"/>',
    refresh: '<path d="M20 11a8 8 0 00-14-4L4 9"/><path d="M4 4v5h5M4 13a8 8 0 0014 4l2-2"/><path d="M20 20v-5h-5"/>',
    dots: '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M9 9h.01M15 9h.01M9 15h.01M15 15h.01"/>',
    out: '<path d="M9 21H5V3h4M16 17l5-5-5-5M21 12H9"/>',
    copy: '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 012-2h9"/>',
  };
  const HEAD = { '/invoices': 'Invoices', '/maintenance': 'Maintenance', '/support': 'Support', '/more': 'More', '/payments': 'Payment History', '/rental': 'Rental Info', '/notifications': 'Updates', '/account': 'Account' };
  const BACK = { '/payments': '/more', '/rental': '/more', '/notifications': '/more', '/account': '/more' };
  const ic = (n, cls) => `<svg class="ic ${cls || ''}" viewBox="0 0 24 24" aria-hidden="true">${ICONS[n]}</svg>`;
  const TABS = [['/', 'home', 'Home'], ['/invoices', 'bill', 'Bills'], ['/maintenance', 'wrench', 'Repairs'], ['/support', 'chat', 'Chat'], ['/more', 'grid', 'More']];

  function shell(active, html, o) {
    o = o || {};
    const p = path();
    const tabs = TABS.map((t) => `<a data-go="${t[0]}" class="${active === t[0] ? 'on' : ''}">${ic(t[1])}<span>${t[2]}</span></a>`).join('');
    const back = o.back || BACK[p];
    const left = back ? `<a data-go="${back}" class="hb" aria-label="Back">${ic('back')}</a>` : '';
    const bar = `<div class="bar">${left}<span>${esc(o.title || HEAD[p] || 'Starmax')}</span></div>`;
    $app.innerHTML = `<div class="stick appbar">${bar}</div>${o.hero ? `<header class="appbar tall herob">${o.hero}</header>` : ''}<div class="page${o.hero ? ' lift' : ''}">${html}</div><nav class="tabs">${tabs}</nav>`;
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
      <a class="btn sec" href="${esc(window.PWA.apkUrl)}">Download Android app (APK)</a>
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
  const st = (i) => String(i.status || '').toUpperCase();
  const stats = (inv) => ({
    paid: inv.filter((i) => st(i) === 'PAID').length,
    overdue: inv.filter((i) => st(i) === 'OVERDUE' && balance(i) > 0).length,
    pending: inv.filter((i) => st(i) !== 'PAID' && st(i) !== 'OVERDUE' && balance(i) > 0).length,
  });
  const profilesOf = (u) => (u.tenantProfiles && u.tenantProfiles.length ? u.tenantProfiles : (u.tenantProfile ? [u.tenantProfile] : []));

  function trendCard(t) {
    const W = 320, H = 150, L = 34, R = 10, T = 10, B = 24, max = Math.max(1, ...t.map((x) => Math.max(x.b, x.p)));
    const x = (i) => L + (i * (W - L - R)) / (t.length - 1), y = (v) => T + (H - T - B) * (1 - v / max);
    const fmt = (v) => (v >= 1000 ? Math.round(v / 1000) + 'K' : Math.round(v));
    const path = (k) => t.map((p, i) => (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(p[k]).toFixed(1)).join(' ');
    const area = (k) => path(k) + ` L${x(t.length - 1)} ${H - B} L${x(0)} ${H - B}Z`;
    const grid = [0, .5, 1].map((f) => `<line x1="${L}" x2="${W - R}" y1="${y(max * f)}" y2="${y(max * f)}" stroke="#dde3ee"/><text x="${L - 4}" y="${y(max * f) + 3}" text-anchor="end">${fmt(max * f)}</text>`).join('');
    return `<div class="card trend"><div class="row"><div><b>6-Month Trend</b><div class="muted">Billed vs Paid</div></div></div>
      <svg viewBox="0 0 ${W} ${H}" class="chart">${grid}
        <path d="${area('b')}" fill="#1f2edb" opacity=".1"/><path d="${area('p')}" fill="#16a34a" opacity=".1"/>
        <path d="${path('b')}" fill="none" stroke="#1f2edb" stroke-width="2.5"/><path d="${path('p')}" fill="none" stroke="#16a34a" stroke-width="2.5"/>
        ${t.map((p, i) => `<circle cx="${x(i)}" cy="${y(p.b)}" r="3.5" fill="#1f2edb"/><circle cx="${x(i)}" cy="${y(p.p)}" r="3.5" fill="#16a34a"/><text x="${x(i)}" y="${H - 8}" text-anchor="middle">${p.l}</text>`).join('')}</svg>
      <div class="legend"><span><i style="background:#1f2edb"></i>Billed</span><span><i style="background:#16a34a"></i>Paid</span></div></div>`;
  }

  async function home() {
    const [inv, notes] = await Promise.all([loadInvoices(true), api('GET', '/notifications').then(list).catch(() => [])]);
    const now = new Date(), ty = now.getFullYear(), tm = now.getMonth() + 1;
    const ym = (i) => {
      const py = Number(pick(i, 'periodYear', 'period_year')), pm = Number(pick(i, 'periodMonth', 'period_month'));
      if (py && pm) return [py, pm];
      const d = new Date(pick(i, 'dueDate', 'due_date')); return isNaN(d) ? [0, 0] : [d.getFullYear(), d.getMonth() + 1];
    };
    const live = inv.filter((i) => st(i) !== 'CANCELLED');
    const month = live.filter((i) => { const [y, m] = ym(i); return y === ty && m === tm; });
    const due = month.filter((i) => balance(i) > 0);
    const total = due.reduce((s, i) => s + balance(i), 0);
    const payNow = live.filter((i) => balance(i) > 0 && (ym(i)[0] * 12 + ym(i)[1]) <= ty * 12 + tm);
    const tot = (i) => Number(pick(i, 'totalAmount', 'total_amount', 'amount') || 0), paidOf = (i) => Number(pick(i, 'paidAmount', 'paid_amount') || 0);
    const trend = [5, 4, 3, 2, 1, 0].map((o) => { const d = new Date(ty, tm - 1 - o, 1), y = d.getFullYear(), m = d.getMonth() + 1; const sl = live.filter((i) => ym(i)[0] === y && ym(i)[1] === m); return { l: d.toLocaleDateString('en-US', { month: 'short' }), b: sl.reduce((a, i) => a + tot(i), 0), p: sl.reduce((a, i) => a + paidOf(i), 0) }; });
    const recent = live.slice().sort((a, b) => (ym(b)[0] * 12 + ym(b)[1]) - (ym(a)[0] * 12 + ym(a)[1])).slice(0, 3);
    const unread = notes.filter((n) => !pick(n, 'isRead', 'is_read')).length;
    const name = S.user.firstName || S.user.fullName || 'there';
    const profiles = profilesOf(S.user).filter((t) => t.isActive !== false);
    const first = profiles[0] && profiles[0].unit || {};
    const sub = [first.property && first.property.name, pick(first, 'unitName', 'unitNumber', 'unit_number')].filter(Boolean).join(' · ');
    const s = stats(month);
    const paidTotal = live.reduce((a, i) => a + paidOf(i), 0);
    const hero = `<div class="hello"><div><div class="hi">Hi, ${esc(name)}</div><div class="hs">${esc(sub)}</div></div>
      <a data-go="/notifications" class="mchip">${new Date().toLocaleDateString('en-KE', { month: 'long', year: 'numeric' })}${unread ? `<sup>${unread}</sup>` : ''}</a></div>`;
    shell('/', `<div class="card due"><div class="row"><div><div class="eyebrow">TOTAL DUE THIS MONTH</div><div class="big">${money(total)}</div>
        <div class="muted">${!month.length ? 'No bill issued yet' : due.length ? due.length + (due.length === 1 ? ' bill due' : ' bills due') : 'All bills paid'}</div></div>
        <a data-go="/invoices" class="btn pay ${payNow.length ? '' : 'off'}">${payNow.length > 1 ? 'Pay All' : 'Pay Now'}</a></div>
      <div class="stats"><div><b class="red">${Math.round(total).toLocaleString('en-US')}</b><span>Outstanding</span></div><div><b class="amber">${s.pending}</b><span>Pending</span></div><div><b class="red">${s.overdue}</b><span>Overdue</span></div><div><b class="green">${Math.round(paidTotal).toLocaleString('en-US')}</b><span>Paid</span></div></div></div>
      <div class="card"><div class="row"><b>My units</b><span class="pill ok">${profiles.length} active rental${profiles.length === 1 ? '' : 's'}</span></div>
        ${profiles.map((t) => { const u = t.unit || {}; const pr = u.property || {}; return `<a data-go="/rental" class="unit"><span class="ib">${ic('home')}</span><div><b>${esc(pick(u, 'unitName', 'unitNumber', 'unit_number') || '')}</b><div class="muted">${esc(pr.name || '')}</div>
          <div class="muted" style="margin-top:6px">${esc([pr.city, pick(pr, 'addressLine', 'address_line')].filter(Boolean).join(', '))}</div><b>${money(pick(u, 'rentAmount', 'rent_amount'))} / month</b></div></a>`; }).join('') || '<div class="muted" style="margin-top:8px">No active rental yet.</div>'}</div>
      <div class="row sec"><h2>This Month's Bill Summary</h2><a data-go="/invoices" class="link">View all</a></div>
      ${due.length ? due.slice(0, 4).map((i) => `<div class="card row"><div><b>${esc(invTitle(i))}</b><div class="muted">${esc(unitLine(i))} · due ${date(pick(i, 'dueDate', 'due_date'))}</div></div><b>${money(balance(i))}</b></div>`).join('')
        : `<div class="clear">${ic('dots', 'big')}<b>All clear this month!</b><span>No outstanding bills for this month.</span></div>`}
      ${profiles[0] ? `<div class="card prop"><span class="ib dk">${ic('home')}</span><div class="grow"><b>${esc((first.property && first.property.name) || 'Property')}</b><div class="muted">${esc(pick(first, 'unitName', 'unitNumber', 'unit_number') || '')}</div></div><div class="rt"><b>${money(pick(first, 'rentAmount', 'rent_amount'))}</b><span class="muted">/ month</span></div></div>` : ''}
      ${trendCard(trend)}
      <div class="row sec"><h2>Recent Invoices</h2><a data-go="/invoices" class="link">View all</a></div>
      ${recent.map((i) => `<a data-go="/invoices" class="card row"><div><b>${esc(invTitle(i))}</b><div class="muted">${esc(unitLine(i))}</div></div><div class="ra"><b>${money(tot(i))}</b><span class="kind ${balance(i) > 0 ? (st(i) === 'OVERDUE' ? 'Overdue' : 'Pending') : 'Paid'}">${balance(i) > 0 ? (st(i) === 'OVERDUE' ? 'Overdue' : 'Pending') : 'Paid'}</span></div></a>`).join('') || '<div class="card muted">No recent invoices. Your latest bills will show up here.</div>'}
      ${installHint()}`, { hero });
  }

  const filters = ['All', 'Pending', 'Upcoming', 'Paid', 'Overdue'];
  async function invoices() {
    const inv = await loadInvoices(true);
    let flt = 'All', q = '';
    const s = stats(inv);
    const sum = (f) => inv.filter(f).reduce((a, i) => a + balance(i), 0);
    const kind = (i) => (st(i) === 'PAID' || balance(i) <= 0) ? 'Paid' : st(i) === 'OVERDUE' ? 'Overdue' : (new Date(pick(i, 'dueDate', 'due_date')) > new Date() && st(i) === 'UNPAID' ? 'Upcoming' : 'Pending');
    const row = (i) => {
      const k = kind(i), open = balance(i) > 0 && st(i) !== 'PAID';
      return `<div class="card inv"><div class="row top"><span class="avc">${ic('dots')}</span><div class="grow"><b>${esc(invTitle(i))}</b><div class="muted">${esc(unitLine(i))}</div>
        <div class="kind ${k}">${k} · Due ${date(pick(i, 'dueDate', 'due_date'))}</div></div><b class="amt">${money(pick(i, 'totalAmount', 'total_amount', 'amount'))}</b></div>
        <div class="row foot">${open ? `<label class="sel2"><input type="checkbox" class="pick" value="${esc(i.id)}" data-bal="${balance(i)}" checked> Pay ${money(balance(i))}</label>` : '<span class="green">All bills paid</span>'}
        <a href="#" class="outbtn pdf" data-id="${esc(i.id)}">${ic('download')}Download</a></div></div>`;
    };
    const draw = () => {
      const items = inv.filter((i) => (flt === 'All' || kind(i) === flt) && (!q || (invTitle(i) + unitLine(i)).toLowerCase().includes(q)));
      $('#il').innerHTML = items.map(row).join('') || '<div class="card muted">No invoices found.</div>';
      document.querySelectorAll('.pdf').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/invoices/' + a.dataset.id + '/pdf'); }; });
      $('#pay').hidden = !document.querySelector('.pick');
    };
    shell('/invoices', `<h2 class="pt">Invoices</h2><div class="muted ps">Track due balances, overdue bills, and paid history</div>
      <div class="kpis"><div class="k pend"><span>Pending</span><b>${money(sum((i) => balance(i) > 0 && st(i) !== 'OVERDUE'))}</b></div>
        <div class="k paid"><span>Paid</span><b>${money(inv.filter((i) => st(i) === 'PAID').reduce((a, i) => a + Number(pick(i, 'totalAmount', 'total_amount', 'amount') || 0), 0))}</b></div>
        <div class="k over"><span>Overdue</span><b>${s.overdue}</b></div></div>
      <div class="search">${ic('search')}<input id="q" placeholder="Search invoices..."></div>
      <div class="seg">${filters.map((f) => `<button class="${f === 'All' ? 'on' : ''}" data-f="${f}">${f}</button>`).join('')}</div>
      <div id="il"></div><button class="btn dark" id="pay">Pay selected bills</button>`);
    $('#q').oninput = (e) => { q = e.target.value.toLowerCase(); draw(); };
    document.querySelectorAll('.seg button').forEach((b) => { b.onclick = () => { flt = b.dataset.f; document.querySelectorAll('.seg button').forEach((x) => x.classList.toggle('on', x === b)); draw(); }; });
    draw();
    $('#pay').onclick = () => {
      const ids = [...document.querySelectorAll('.pick:checked')].map((c) => c.value);
      const amt = [...document.querySelectorAll('.pick:checked')].reduce((a, c) => a + Number(c.dataset.bal), 0);
      if (!ids.length) return toast('Select at least one bill');
      payDialog(ids, amt);
    };
  }

  async function payDialog(ids, amount) {
    let manual = null;
    try { manual = await api('POST', '/payments/manual-instructions', { invoiceIds: ids }); } catch (_) {}
    const phone = (S.user.phoneNumber || '').replace(/^\+?254/, '0');
    const stk = !manual || manual.stkAvailable !== false;
    const hasManual = manual && manual.available;
    const steps = hasManual ? (manual.paymentType === 'TILL'
      ? ['Open M-PESA and choose Lipa na M-PESA.', 'Choose Buy Goods and Services.', 'Enter Till number ' + manual.businessNumber + '.', 'Enter the amount shown above and your M-PESA PIN.', 'Confirm the details before sending.']
      : ['Open M-PESA and choose Lipa na M-PESA.', 'Choose Pay Bill.', 'Enter Business number ' + manual.businessNumber + '.', 'Enter Account number ' + (manual.accountReference || '') + '.', 'Enter the amount shown above and your M-PESA PIN.', 'Confirm the details before sending.']) : [];
    shell('/invoices', `<div class="eyebrow sec">M-PESA DETAILS</div>
      ${stk ? `<div class="card"><div class="of"><label>M-Pesa phone number</label>${ic('phone')}<input id="ph" type="tel" value="${esc(phone)}"></div><div class="muted hint">Use 07XXXXXXXX or 2547XXXXXXXX</div>
        <div class="of"><label>Amount to pay</label><span class="kes">KES</span><input id="am" type="number" min="1" max="${amount}" placeholder="${amount}"></div><div class="muted hint">Leave empty to pay full balance: ${money(amount)}</div></div>
        <button class="btn dark" id="go">${ic('phone')}Send M-Pesa Prompt</button><p class="pnote" id="st">You will receive an M-Pesa prompt on your phone. Starmax Tenant Services never asks for or stores your PIN.</p>` : ''}
      ${hasManual ? `<div class="card manual"><b class="mt">STK prompt not working?</b><div class="muted">You can pay manually using the verified details below.</div>
        ${manual.businessName ? `<div class="mn">${esc(manual.businessName)}</div>` : ''}<div class="mb">${manual.paymentType === 'TILL' ? 'Till number' : 'Paybill number'}: ${esc(manual.businessNumber)}</div>
        ${manual.accountReference ? `<div>Account number: ${esc(manual.accountReference)}</div>` : ''}
        <ol class="steps">${steps.map((x) => `<li>${esc(x)}</li>`).join('')}</ol>
        <button class="outbtn wide" id="cp">${ic('copy')}Copy payment instructions</button>
        <p class="imp">Important: Keep the M-Pesa confirmation SMS. Send the transaction code in Chat for verification. Your balance changes only after the payment is verified.</p></div>` : ''}
      ${!stk && !hasManual ? `<div class="card muted">${esc((manual && (manual.stkMessage || manual.message)) || 'Payment is not available right now.')}</div>` : ''}`, { title: 'Make Payment', back: '/invoices' });
    const cp = $('#cp');
    if (cp) cp.onclick = () => { const t = steps.join('\n'); (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(() => toast('Instructions copied')).catch(() => toast('Copy not supported')); };
    const g = $('#go');
    if (g) g.onclick = async () => {
      const amt = Number($('#am').value) || amount;
      if (amt > amount) return toast('Amount cannot exceed ' + money(amount));
      g.disabled = true; $('#st').textContent = 'Sending…';
      try {
        const r = await api('POST', '/payments/pay', { invoiceIds: ids, phoneNumber: $('#ph').value.trim(), amount: amt });
        $('#st').textContent = (r.message || 'Prompt sent. Enter your M-Pesa PIN on your phone.') + ' We will update your bill once paid.';
        S.cache.invoices = null;
        setTimeout(() => { g.disabled = false; }, 15000);
      } catch (e) { $('#st').textContent = e.message; g.disabled = false; }
    };
  }

  async function payments() {
    const ps = list(await api('GET', '/payments?per_page=100'));
    const label = (s) => { s = String(s || '').toUpperCase(); return ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'].includes(s) ? 'Successful' : s.charAt(0) + s.slice(1).toLowerCase(); };
    shell('/more', `<h2 class="pt">Payment History</h2><div class="muted ps">All recent and past M-Pesa transactions</div>${ps.length ? ps.map((p) => {
      const ok = ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'].includes(String(p.status).toUpperCase());
      const n = (p.invoices && p.invoices.length) || (p.invoiceIds && p.invoiceIds.length) || (p.invoice ? 1 : 0);
      const when = pick(p, 'paidAt', 'paid_at', 'createdAt', 'created_at');
      const code = pick(p, 'mpesaReceipt', 'mpesa_receipt', 'receiptNumber', 'transactionCode');
      return `<div class="card pay"><div class="row top"><span class="avc">${ic('dots')}</span><b class="amt grow">${money(p.amount)}</b><span class="pill ${ok ? 'ok' : (String(p.status).toUpperCase() === 'PENDING' ? 'warn' : 'bad')}">${esc(label(p.status))}</span></div>
        <hr><b>${n ? n + ' bill' + (n === 1 ? '' : 's') + ' · ' : ''}${esc(new Date(when).toLocaleDateString('en-KE', { month: 'short', year: 'numeric' }))}</b>
        <div class="kv"><span>Transaction code</span><b>${esc(code || 'Not available')}</b></div>
        <div class="kv"><span>Phone</span><b>${esc(pick(p, 'phoneNumber', 'phone_number') || '')}</b></div>
        <div class="kv"><span>Date &amp; time</span><b>${esc(isNaN(new Date(when)) ? '' : new Date(when).toLocaleString('en-KE', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }))}</b></div>
        ${ok ? `<a href="#" class="outbtn wide rc" data-id="${esc(p.id)}">${ic('download')}Download Official Receipt (PDF)</a>` : ''}</div>`;
    }).join('') : '<div class="card muted">No payments yet.</div>'}`);
    document.querySelectorAll('.rc').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/payments/' + a.dataset.id + '/receipt-pdf'); }; });
  }

  async function rental() {
    S.user = await api('GET', '/users/me/profile');
    const profiles = profilesOf(S.user);
    let trust = null; try { trust = await api('GET', '/users/me/trust-score'); } catch (_) {}
    shell('/more', `<a data-go="/support" class="card help"><span class="ib">${ic('chat')}</span><div><b>Need help with your rental?</b><div class="muted">Message your property manager</div></div>${ic('arrow', 'chev')}</a>
      <h2 class="pt">Your homes</h2><div class="muted ps">Unit and property details update automatically</div>
      ${profiles.length ? profiles.map((t) => {
      const u = t.unit || {}; const pr = u.property || {}; const ll = pr.landlord || {};
      const photos = (pick(u, 'interiorGallery', 'interior_gallery') || []);
      const pid = pr.id || '';
      return `<div class="card home"><div class="cover" ${photos[0] ? `style="background-image:linear-gradient(transparent 35%,rgba(7,18,38,.7)),url('${esc(photos[0].url)}')"` : ''}>
          <a href="#" class="lease dl" data-p="${esc(pid)}" aria-label="Lease agreement">${ic('download')}</a><span class="pill ok">1 unit</span>
          <div class="cn"><b>${esc(pr.name || 'Property')}</b><div>${esc([pr.city, pick(pr, 'addressLine', 'address_line')].filter(Boolean).join(', '))}</div></div></div>
        <div class="inner"><div class="row"><b>Your units</b><span class="muted">${t.isActive === false ? 'Ended' : 'Active'}</span></div>
          <div class="ucard"><b>Unit ${esc(pick(u, 'unitName', 'unitNumber', 'unit_number') || '')}</b>${u.bedrooms != null ? `<div><span class="pill info">${u.bedrooms} bedroom${u.bedrooms == 1 ? '' : 's'}</span></div>` : ''}
            <div class="kv"><span>Monthly rent</span><b>${money(pick(u, 'rentAmount', 'rent_amount'))}</b></div>
            ${u.floor != null ? `<div class="kv"><span>Floor</span><b>${esc(u.floor)}</b></div>` : ''}
            <div class="kv"><span>Moved in</span><b>${date(t.moveInDate)}</b></div>
            ${ll.id ? `<div class="kv"><span>Landlord</span><b>${esc(pick(ll, 'fullName', 'full_name') || [ll.firstName, ll.lastName].filter(Boolean).join(' '))}</b></div>` : ''}
            ${photos.length > 1 ? '<div class="photos">' + photos.map((p) => `<img src="${esc(p.url)}" alt="${esc(p.label)}" loading="lazy">`).join('') + '</div>' : (photos.length ? '' : '<div class="nophoto">Room photos have not been added for this unit yet.</div>')}</div></div></div>`;
    }).join('') : '<div class="card muted">No active rental yet. Ask your landlord for an invite code.</div>'}
      <div class="card"><b>Join a property</b><div class="of"><label>Invitation code</label><input id="code"></div><button class="btn dark" id="join">Join</button></div>
      ${trust ? `<div class="card"><b>Trust score</b><div class="big">${esc(pick(trust, 'score', 'totalScore') ?? '-')}</div><a href="#" id="cert" class="outbtn wide">${ic('download')}Download certificate</a></div>` : ''}`);
    document.querySelectorAll('.lease').forEach((a) => { a.onclick = (e) => { e.preventDefault(); openPdf('/users/me/lease-pdf' + (a.dataset.p ? '?property_id=' + a.dataset.p : '')); }; });
    const c = $('#cert'); if (c) c.onclick = (e) => { e.preventDefault(); openPdf('/users/me/trust-certificate'); };
    $('#join').onclick = async () => {
      const code = $('#code').value.trim(); if (!code) return;
      try { const r = await api('POST', '/invitations/accept', { code }); toast(r.message || 'Joined'); S.user = null; render(); } catch (e) { toast(e.message); }
    };
  }

  async function maintenance() {
    const items = list(await api('GET', '/maintenance'));
    shell('/maintenance', `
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
    shell('/more', `<div class="card inbox"><div class="muted">Inbox</div><h2>Updates</h2><div class="muted">Payment, maintenance, and account updates in one timeline.</div>${items.length ? '<button class="btn dark" id="all">Mark all read</button>' : ''}</div>
      <div class="row hl"><b>Unread items are highlighted</b><span class="muted">Tap any card</span></div>
      ${items.map((n) => `<div class="card note ${pick(n, 'isRead', 'is_read') ? '' : 'unread'}" data-id="${esc(n.id)}"><span class="avc">${ic('bell')}</span><div class="grow"><b>${esc(n.title)}</b><div class="sub">${esc(n.type ? String(n.type).replace(/_/g, ' ').toLowerCase().replace(/^./, (c) => c.toUpperCase()) + ' · ' : '')}${esc(time(pick(n, 'createdAt', 'created_at')))}</div><div class="msgtxt">${esc(n.message)}</div></div>${pick(n, 'isRead', 'is_read') ? '' : '<i class="dot"></i>'}</div>`).join('') || '<div class="card muted">Nothing here yet.</div>'}
      <div class="card"><b>Push notifications</b><div class="muted">Get alerts on this device.</div><button class="btn dark" id="push">Enable</button></div>`);
    document.querySelectorAll('[data-id]').forEach((el) => { el.onclick = () => { api('PATCH', '/notifications/' + el.dataset.id + '/read').catch(() => {}); el.classList.remove('unread'); const d = el.querySelector('.dot'); if (d) d.remove(); }; });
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
    shell('/support', `<div id="tp"></div><div class="msgs" id="ms"></div><div style="height:70px"></div>`);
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
    shell('/more', `${item('/rental', 'home', 'My rental')}${item('/payments', 'card', 'Payment history')}${item('/notifications', 'bell', 'Notifications')}${item('/account', 'user', 'Account & settings')}
      <div class="card menu"><a href="${window.PWA.apkUrl}"><span class="ib">${ic('phone')}</span>Android app (APK)${ic('chev', 'chev')}</a></div>
      <button class="btn sec" id="lo">Sign out</button>`);
    $('#lo').onclick = () => logout();
  }

  async function account() {
    S.user = await api('GET', '/users/me/profile');
    const u = S.user; const s = u.appSettings || {};
    const row = (icon, title, sub, right, id) => `<div class="li" ${id ? `id="${id}"` : ''}><span class="lic">${ic(icon)}</span><div class="grow"><b>${title}</b><div class="muted">${sub}</div></div>${right}</div>`;
    const go2 = ic('arrow', 'chev');
    const tog = (id, on) => `<label class="tg"><input type="checkbox" id="${id}" ${on ? 'checked' : ''}><i></i></label>`;
    const name = [u.firstName, u.lastName].filter(Boolean).join(' ') || u.fullName || 'Tenant';
    shell('/more', `<div class="card prof">${u.profileImageUrl ? `<img class="pic" src="${esc(u.profileImageUrl)}" alt="">` : `<div class="pic">${esc(initials())}</div>`}
      <div class="grow"><b>${esc(name)}</b><div class="muted">${esc(u.email || '')}</div><div class="muted">${esc(u.phoneNumber || '')}</div></div>
      <label class="link" style="cursor:pointer">Edit<input id="img" type="file" accept="image/*" hidden></label></div>
      <div class="eyebrow sec">ACCOUNT</div><div class="card list">
        ${row('user', 'Account details', 'Update your personal information', go2, 'r-det')}
        <div class="panel" id="p-det" hidden><label>First name</label><input id="fn" value="${esc(u.firstName || '')}"><label>Last name</label><input id="ln" value="${esc(u.lastName || '')}">
          <label>Email</label><input id="em" value="${esc(u.email || '')}"><label>Emergency contact name</label><input id="en" value="${esc(u.emergencyContactName || '')}">
          <label>Emergency contact phone</label><input id="ep" value="${esc(u.emergencyContactPhone || '')}"><label>Phone</label><input id="ph" value="${esc(u.phoneNumber || '')}"><button class="btn dark" id="sv">Save profile</button></div>
        ${row('phone', 'Payment phone', esc(u.phoneNumber || 'Not set'), go2, 'r-ph')}</div>
      <div class="eyebrow sec">PREFERENCES</div><div class="card list">
        ${row('bell', 'Notifications', 'Bill reminders, updates and alerts', tog('s1', s.notificationsEnabled !== false))}
        ${row('mail', 'Email notifications', 'Receive updates via email', tog('s2', s.emailNotificationsEnabled !== false))}</div>
      <div class="eyebrow sec">SECURITY</div><div class="card list">
        ${row('lock', 'Security', 'Change password', go2, 'r-pw')}
        <div class="panel" id="p-pw" hidden><label>Current password</label><input id="cp" type="password"><label>New password</label><input id="np" type="password" minlength="8"><button class="btn dark" id="pw">Update password</button></div></div>
      <div class="eyebrow sec">SUPPORT</div><div class="card list">
        ${row('refresh', 'Check for Updates', 'The app updates automatically · Tap to check', go2, 'r-up')}
        ${row('help', 'Help &amp; support', 'FAQs and contact support', go2, 'r-help')}</div>
      <button class="btn outbtn wide" id="lo">${ic('out')}Sign out</button>`);
    $('#r-det').onclick = () => { $('#p-det').hidden = !$('#p-det').hidden; };
    $('#r-ph').onclick = () => { $('#p-det').hidden = false; $('#ph').focus(); };
    $('#r-pw').onclick = () => { $('#p-pw').hidden = !$('#p-pw').hidden; };
    $('#r-help').onclick = () => go('/support');
    $('#r-up').onclick = async () => { try { const r = await navigator.serviceWorker.getRegistration('/app/'); if (r) await r.update(); toast('You are on the latest version'); } catch (_) { toast('Could not check for updates'); } };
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
