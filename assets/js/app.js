/* CourtBook shared helpers: API client, theme, session, auth dialog, formatting. */
const CB = { csrf: null, user: null, venue: {} };
const $ = (s, r = document) => r.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const peso = n => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: Number(n) % 1 ? 2 : 0, maximumFractionDigits: 2 });
const fmtTime = t => { const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`; };
const shortTime = t => { const h = +t.split(':')[0]; return `${h % 12 || 12} ${h < 12 ? 'AM' : 'PM'}`; };
const fmtDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
const ymd = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const hrs = n => `${n} hour${n === 1 ? '' : 's'}`;
const BADGES = { Confirmed: 'b-ok', Paid: 'b-ok', Completed: 'b-ok', Pending: 'b-warn', 'Partially Paid': 'b-warn', Unpaid: 'b-warn', 'Pay at Venue': 'b-warn', Cancelled: 'b-bad', Expired: 'b-bad', 'No-show': 'b-bad', Rejected: 'b-bad', Failed: 'b-bad', sent: 'b-ok', failed: 'b-bad', logged: 'b-warn' };
const badge = s => `<span class="badge ${BADGES[s] || ''}">${esc(s)}</span>`;

/* ---------- theme (light / dark), remembered in this browser ---------- */
const THEME_KEY = 'cb-theme';
const ICON_SUN = '<svg class="sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';
const ICON_MOON = '<svg class="moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>';
function currentTheme() { return document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light'; }
function setTheme(t) { document.documentElement.dataset.theme = t; try { localStorage.setItem(THEME_KEY, t); } catch (e) {} const b = $('#theme-btn'); if (b) { b.setAttribute('aria-label', t === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'); b.title = b.getAttribute('aria-label'); } }
function mountThemeButton() {
  if ($('#theme-btn')) return; const anchor = $('#nav-auth'); if (!anchor) return;
  const b = document.createElement('button'); b.id = 'theme-btn'; b.type = 'button'; b.className = 'theme-btn'; b.innerHTML = ICON_SUN + ICON_MOON;
  b.onclick = () => { setTheme(currentTheme() === 'dark' ? 'light' : 'dark'); b.classList.add('spin-once'); setTimeout(() => b.classList.remove('spin-once'), 550); }; anchor.parentNode.insertBefore(b, anchor); setTheme(currentTheme());
}

/* ---------- API ---------- */
async function api(path, data) {
  const opt = { credentials: 'same-origin', headers: {} };
  if (data !== undefined) { opt.method = 'POST'; opt.headers['X-CSRF-Token'] = CB.csrf; if (data instanceof FormData) opt.body = data; else { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(data); } }
  let res, json;
  try { res = await fetch(path, opt); }
  catch (e) {
    throw Object.assign(new Error(location.protocol === 'file:' ? 'This page was opened as a file. Open it through XAMPP at http://localhost/courtbook/ instead.' : 'Cannot reach the server. Is Apache running? (Open http://localhost/courtbook/check.php to find the problem.)'), { status: 0 });
  }
  try { json = await res.json(); }
  catch (e) { throw Object.assign(new Error(`The server answered with an error (HTTP ${res.status}) instead of data. Open check.php in this folder (for example http://localhost/courtbook/check.php) to see what is wrong.`), { status: res.status || 0 }); }
  if (!json.ok) throw Object.assign(new Error(json.error || 'Request failed.'), { status: res.status, fields: json.fields });
  return json;
}
function toast(msg, bad) {
  let box = $('#toasts'); if (!box) { box = document.createElement('div'); box.id = 'toasts'; box.setAttribute('role', 'status'); document.body.append(box); }
  const t = document.createElement('div'); t.className = 'toast' + (bad ? ' bad' : ''); t.textContent = msg; box.append(t); setTimeout(() => t.remove(), bad ? 6000 : 4000);
}
const fail = e => toast(e.message, true);
async function guarded(btn, fn) { if (btn) btn.disabled = true; try { return await fn(); } catch (e) { fail(e); if (e.status === 419) setTimeout(() => location.reload(), 1500); } finally { if (btn) btn.disabled = false; } }

/* ---------- session + navigation ---------- */
async function initSession() {
  mountThemeButton();
  const r = await api('api/me.php'); CB.csrf = r.csrf; CB.user = r.user; CB.venue = r.venue; renderNav(); return r;
}
const avatarImg = (u, cls = '') => `<img class="avatar ${cls}" src="${esc(u.avatar_url)}" alt="" width="30" height="30">`;
const BELL_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>';
const isAdminPage = () => document.body.dataset.page === 'admin';
function renderNav() {
  mountThemeButton();
  const el = $('#nav-auth'); if (!el) return;
  const u = CB.user, staff = u && u.role !== 'player';
  if (isAdminPage()) {   // sidebar footer: profile card + log out (the theme button sits just above)
    el.className = 'side-user';
    el.innerHTML = u ? `<a class="who" href="booking.html#profile" title="Your profile">${avatarImg(u)}<span>${esc(u.full_name)}<small>${u.role === 'admin' ? 'Administrator' : 'Front desk staff'}</small></span></a><button class="btn ghost sm" id="logout">Log out</button>` : '';
  } else {
    el.innerHTML = u
      ? `${staff ? '<a href="admin.html">Dashboard</a>' : `<div class="bell-wrap"><button type="button" class="theme-btn bell" id="bell" aria-label="Notifications" aria-haspopup="true" aria-expanded="false">${BELL_SVG}<span class="dot" id="bell-n" hidden>0</span></button><div class="pop" id="bell-pop" hidden></div></div>`}<a class="who" href="booking.html#profile" title="Your profile">${avatarImg(u)}<span>${esc(u.full_name.split(' ')[0])}</span></a><button class="btn ghost sm" id="logout">Log out</button>`
      : '<a href="#" id="login-link">Log in</a><button class="btn sm" id="signup-btn">Sign up</button>';
  }
  $('#logout')?.addEventListener('click', async e => { await guarded(e.target, async () => { await api('api/logout.php', {}); location.href = 'index.html'; }); });
  $('#login-link')?.addEventListener('click', e => { e.preventDefault(); openAuth('login'); });
  $('#signup-btn')?.addEventListener('click', () => openAuth('register'));
  if (u && !staff) setupBell(); else clearInterval(S_BELL.timer);
}

/* ---------- notifications bell (reminders appear here; polling also triggers due reminders on the server) ---------- */
const S_BELL = { timer: null, list: [], unread: 0 };
const ago = s => s < 60 ? 'just now' : s < 3600 ? Math.floor(s / 60) + ' min ago' : s < 86400 ? Math.floor(s / 3600) + ' hr ago' : Math.floor(s / 86400) + ' d ago';
function renderBellPop() {
  const p = $('#bell-pop'); if (!p) return;
  p.innerHTML = `<header><span>Notifications</span><button type="button" class="linkbtn" id="bell-read" ${S_BELL.unread ? '' : 'disabled'}>Mark all read</button></header>
    <div class="list">${S_BELL.list.length ? S_BELL.list.slice(0, 8).map(n => `<div class="it ${+n.is_read ? '' : 'unread'}"><b>${esc(n.title)}</b><span>${esc(n.message)}</span><small>${ago(n.ago_seconds)}</small></div>`).join('') : '<div class="empty">No notifications yet.</div>'}</div>
    <footer><a href="booking.html#profile">See all in your profile</a></footer>`;
  $('#bell-read').onclick = async e => { e.stopPropagation(); await api('api/notifications.php', {}).catch(() => {}); pollBell(); };
}
function drawBell() {
  const d = $('#bell-n'); if (d) { d.textContent = S_BELL.unread > 9 ? '9+' : S_BELL.unread; d.hidden = !S_BELL.unread; }
  $('#bell')?.setAttribute('aria-label', S_BELL.unread ? `Notifications, ${S_BELL.unread} unread` : 'Notifications'); renderBellPop();
}
async function pollBell() {
  if (!CB.user || CB.user.role !== 'player') return;
  try {
    const r = await api('api/notifications.php'); S_BELL.list = r.notifications; S_BELL.unread = r.unread; drawBell();
    let seen = 0; try { seen = +(sessionStorage.getItem('cb-seen') || 0); } catch (e) {}
    const fresh = r.notifications.filter(n => !+n.is_read && n.title === 'Court starting soon' && n.id > seen);
    if (fresh.length) { toast('⏰ ' + fresh[0].message); try { sessionStorage.setItem('cb-seen', String(Math.max(...fresh.map(n => n.id)))); } catch (e) {} const b = $('#bell'); if (b) { b.classList.add('ring'); setTimeout(() => b.classList.remove('ring'), 1200); } if (typeof onReminder === 'function') onReminder(); }
  } catch (e) { /* offline or logged out: ignore */ }
}
function setupBell() {
  const b = $('#bell'); if (!b) return;
  b.onclick = e => { e.stopPropagation(); const p = $('#bell-pop'); p.hidden = !p.hidden; b.setAttribute('aria-expanded', String(!p.hidden)); if (!p.hidden) renderBellPop(); };
  clearInterval(S_BELL.timer); S_BELL.timer = setInterval(pollBell, 60000); pollBell();
}
document.addEventListener('click', e => { const p = $('#bell-pop'); if (p && !p.hidden && !e.target.closest('.bell-wrap')) { p.hidden = true; $('#bell')?.setAttribute('aria-expanded', 'false'); } });
document.addEventListener('keydown', e => { if (e.key === 'Escape') { const p = $('#bell-pop'); if (p && !p.hidden) { p.hidden = true; $('#bell')?.focus(); } } });

/* ---------- click ripple (skipped for people who prefer reduced motion) ---------- */
document.addEventListener('pointerdown', e => {
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const t = e.target.closest('.btn,.tab,.day,.slot,.side button.nav'); if (!t || t.disabled) return;
  const r = t.getBoundingClientRect(), s = document.createElement('span'); s.className = 'ripple'; s.style.left = (e.clientX - r.left) + 'px'; s.style.top = (e.clientY - r.top) + 'px'; t.append(s); setTimeout(() => s.remove(), 600);
});

/* ---------- forms: password field with show/hide eye, validation ---------- */
const EYE_ON = '<svg class="on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
const EYE_OFF = '<svg class="off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.9 17.9A10.9 10.9 0 0 1 12 19c-7 0-11-7-11-7a19.8 19.8 0 0 1 5.1-5.9M9.9 4.2A10.6 10.6 0 0 1 12 4c7 0 11 7 11 7a19.7 19.7 0 0 1-3.2 4.2M1 1l22 22"/><path d="M14.1 14.1a3 3 0 1 1-4.2-4.2"/></svg>';
function pwField(id, name, label, placeholder, autocomplete) {
  return `<label class="f" for="${id}">${label}</label><div class="pw"><input class="i" id="${id}" name="${name}" type="password" placeholder="${esc(placeholder)}" autocomplete="${autocomplete}">
    <button class="eye" type="button" aria-label="Show password" aria-pressed="false" data-eye="${id}">${EYE_ON}${EYE_OFF}</button></div><div class="err" id="e-${name}"></div>`;
}
document.addEventListener('click', e => {   // one handler serves every password eye on every page
  const b = e.target.closest('[data-eye]'); if (!b) return; const inp = document.getElementById(b.dataset.eye); if (!inp) return;
  const show = inp.type === 'password'; inp.type = show ? 'text' : 'password';
  b.setAttribute('aria-pressed', show); b.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); inp.focus();
});
const RX_EMAIL = /^[^\s@]+@[^\s@]+\.[A-Za-z]{2,}$/;
const normPhone = p => { const d = p.replace(/[\s\-().]/g, ''); const m = d.match(/^(?:\+?63|0)(9\d{9})$/); return m ? '0' + m[1] : null; };
const pwProblem = p => (p.length < 8 || !/[A-Za-z]/.test(p) || !/\d/.test(p)) ? 'Use at least 8 characters with a letter and a number.' : '';
function showErrors(root, errs) {
  root.querySelectorAll('.err').forEach(x => x.textContent = ''); root.querySelectorAll('input.bad').forEach(x => x.classList.remove('bad'));
  for (const [k, v] of Object.entries(errs)) { const x = $('#e-' + k, root); if (x) x.textContent = v; const i = root.querySelector(`[name="${k}"]`); if (i) i.classList.add('bad'); }
}

// Login / sign-up dialog. opts.stay = keep the user on this page afterwards; opts.onDone runs after success.
function openAuth(mode = 'login', opts = {}) {
  let d = $('#auth'); if (d) d.remove();
  d = document.createElement('dialog'); d.id = 'auth'; d.setAttribute('aria-labelledby', 'auth-h');
  const field = (n, label, type, ph, ac) => `<label class="f" for="a-${n}">${label}</label><input class="i" id="a-${n}" name="${n}" type="${type}" placeholder="${esc(ph)}" autocomplete="${ac}"><div class="err" id="e-${n}"></div>`;
  const draw = m => {
    if (m === 'forgot') return drawForgot();
    const reg = m === 'register';
    d.innerHTML = `<h2 id="auth-h" style="display:flex;align-items:center;gap:10px"><img src="assets/images/pickleball-icon.svg" alt="" width="32" height="32">${reg ? 'Create your account' : 'Welcome back'}</h2>
    <form novalidate>${reg ? field('full_name', 'Full name', 'text', 'Juan Dela Cruz', 'name') : ''}
    ${field('email', 'Email address', 'email', 'juandelacruz@gmail.com', 'email')}${reg ? field('phone_number', 'Mobile number <span style="font-weight:400;color:var(--mute)">(optional)</span>', 'tel', '09XX XXX XXXX', 'tel') : ''}
    ${pwField('a-password', 'password', 'Password', 'Enter your password', reg ? 'new-password' : 'current-password')}${reg ? '' : '<div style="text-align:right;margin-top:-2px"><button type="button" class="linkbtn" id="forgot">Forgot password?</button></div>'}${reg ? '<div class="hint">At least 8 characters, with a letter and a number.</div>' + pwField('a-confirm', 'confirm_password', 'Confirm password', 'Re-enter your password', 'new-password') : ''}
    <div class="err" id="e-form"></div><div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap"><button class="btn" type="submit">${reg ? 'Sign up' : 'Log in'}</button><button class="btn ghost" type="button" id="auth-x">Cancel</button></div></form>
    <p style="font-size:14px;margin:16px 0 0">${reg ? 'Already have an account? <a href="#" id="sw" style="color:var(--pri);font-weight:600">Log in</a>' : 'New here? <a href="#" id="sw" style="color:var(--pri);font-weight:600">Create an account</a>'}</p>`;
    $('#sw', d).onclick = e => { e.preventDefault(); draw(reg ? 'login' : 'register'); $('input', d).focus(); };
    $('#forgot', d)?.addEventListener('click', () => { const em = $('#a-email', d).value; drawForgot(em); });
    $('#auth-x', d).onclick = () => d.close();
    $('form', d).onsubmit = async e => {
      e.preventDefault(); const data = Object.fromEntries(new FormData(e.target)); const errs = {};
      data.email = (data.email || '').trim();
      if (reg) {   // client-side guidance; the server re-checks everything
        if ((data.full_name || '').trim().length < 2) errs.full_name = 'Please enter your full name.';
        if (data.phone_number && data.phone_number.trim()) { const n = normPhone(data.phone_number); if (!n) errs.phone_number = 'Enter a Philippine mobile number, like 09XX XXX XXXX.'; }
        const pp = pwProblem(data.password || ''); if (pp) errs.password = pp;
        if (data.confirm_password !== data.password) errs.confirm_password = 'Passwords do not match.';
      } else if (!data.password) errs.password = 'Please enter your password.';
      if (!RX_EMAIL.test(data.email)) errs.email = 'Please enter a valid email address, like juandelacruz@gmail.com.';
      showErrors(d, errs); if (Object.keys(errs).length) { d.querySelector('.bad')?.focus(); return; }
      const btn = $('button[type=submit]', d); btn.disabled = true;
      try {
        const r = await api(reg ? 'api/register.php' : 'api/login.php', data);
        CB.user = r.user; const me = await api('api/me.php'); CB.csrf = me.csrf; d.close(); renderNav(); if (typeof showSoonBanner === 'function') showSoonBanner(); toast(reg ? 'Account created. You are logged in.' : 'Welcome back!');
        if (opts.onDone) opts.onDone(r); else if (!opts.stay) location.href = r.redirect || 'booking.html';
      } catch (err) { showErrors(d, err.fields || {}); $('#e-form', d).textContent = err.fields ? '' : err.message; }
      finally { btn.disabled = false; }
    };
  };
  const drawForgot = (prefill = '') => {
    d.innerHTML = `<h2 id="auth-h" style="display:flex;align-items:center;gap:10px"><img src="assets/images/pickleball-icon.svg" alt="" width="32" height="32">Reset your password</h2>
      <p style="color:var(--mute);margin:4px 0 0;font-size:15px">Enter the email you signed up with. We will send you a link to choose a new password.</p>
      <form novalidate><label class="f" for="a-fe">Email address</label><input class="i" id="a-fe" name="email" type="email" placeholder="juandelacruz@gmail.com" autocomplete="email" value="${esc(prefill)}"><div class="err" id="e-email"></div><div class="err" id="e-form"></div>
      <div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap"><button class="btn" type="submit">Send reset link</button><button class="btn ghost" type="button" id="back">Back to log in</button></div></form>`;
    $('#back', d).onclick = () => draw('login'); $('#a-fe', d).focus();
    $('form', d).onsubmit = async e => {
      e.preventDefault(); const email = $('#a-fe', d).value.trim(); const errs = {}; if (!RX_EMAIL.test(email)) errs.email = 'Please enter a valid email address, like juandelacruz@gmail.com.';
      showErrors(d, errs); if (errs.email) return; const btn = $('button[type=submit]', d); btn.disabled = true;
      try {
        const r = await api('api/forgot_password.php', { email });
        d.innerHTML = `<div class="done"><svg class="check" viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="26"/><path d="M20 33l9 9 16-18"/></svg><h2>Check your email</h2><p style="color:var(--mute)">${esc(r.message)}</p>
          ${r.delivery === 'dev-log' ? '<div class="note warn" style="text-align:left"><b>Development mode:</b> email sending is not set up on this server yet, so the link was saved in the <code>mail_log</code> table (phpMyAdmin) instead of being emailed. See the README to turn on real email.</div>' : '<p style="font-size:14px;color:var(--mute)">Not there? Check your spam folder.</p>'}
          <div style="display:flex;gap:10px;justify-content:center;margin-top:14px"><button class="btn" id="fx" type="button">Done</button></div></div>`;
        $('#fx', d).onclick = () => d.close();
      } catch (err) { $('#e-form', d).textContent = err.message; btn.disabled = false; }
    };
  };
  document.body.append(d); draw(mode); d.showModal(); $('input', d).focus();
}
mountThemeButton();
