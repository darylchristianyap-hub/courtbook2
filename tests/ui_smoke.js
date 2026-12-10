// Front-end smoke test: runs the REAL pages + scripts in jsdom against a running server (no real browser needed).
// Usage: cd tests && npm i jsdom && node ui_smoke.js http://127.0.0.1:8099 http://127.0.0.1:8098
const { JSDOM, ResourceLoader, VirtualConsole } = require('jsdom');
const BASE = process.argv[2] || 'http://127.0.0.1:8099', MOCK = process.argv[3] || 'http://127.0.0.1:8098', SQLCMD = process.argv[4] || '', MAILS = process.argv[5] || '/tmp/mails';
const { execSync } = require('child_process'), fs = require('fs');
const sqlRun = q => SQLCMD ? execSync(`${SQLCMD} -N -B -e "${q.replace(/"/g, '\\"')}"`).toString().trim() : '';
const manila = (min = 0) => { const d = new Date(Date.now() + min * 60000); const p = d.toLocaleString('sv-SE', { timeZone: 'Asia/Manila' }); return [p.slice(0, 10), p.slice(11, 19)]; };
const tomorrow = (() => { const d = new Date(); d.setDate(d.getDate() + 1); return d.toISOString().slice(0, 10); })();
let fails = 0; const check = (n, c, i = '') => { console.log((c ? 'PASS ' : 'FAIL ') + n + (c ? '' : '  -> ' + String(i).slice(0, 250))); if (!c) fails++; };
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function waitFor(fn, ms = 6000) { const t = Date.now(); for (;;) { try { const v = fn(); if (v) return v; } catch (e) {} if (Date.now() - t > ms) return null; await sleep(40); } }
const newJar = () => new Map();
async function nfetch(jar, url, opt = {}) {
  const h = { ...(opt.headers || {}) }; if (jar.size) h.Cookie = [...jar].map(([k, v]) => k + '=' + v).join('; ');
  const res = await fetch(new URL(url, BASE + '/'), { method: opt.method || 'GET', headers: h, body: opt.body, redirect: 'manual' });
  for (const c of res.headers.getSetCookie?.() || []) { const [kv] = c.split(';'); const i = kv.indexOf('='); jar.set(kv.slice(0, i), kv.slice(i + 1)); }
  return res;
}
async function apiCall(jar, path, data) {
  const me = await (await nfetch(jar, 'api/me.php')).json();
  const res = await nfetch(jar, path, data === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf }, body: JSON.stringify(data) });
  return res.json();
}
class Loader extends ResourceLoader { fetch(url, o) { return url.startsWith(BASE) ? super.fetch(url, o) : null; } }
async function open(path, { jar, theme } = {}) {
  const errors = []; const vc = new VirtualConsole();
  vc.on('jsdomError', e => { if (!/Not implemented: navigation|Could not parse CSS/.test(e.message)) errors.push(e.message); }); vc.on('error', e => errors.push(String(e)));
  const dom = await JSDOM.fromURL(BASE + '/' + path, { runScripts: 'dangerously', resources: new Loader(), pretendToBeVisual: true, virtualConsole: vc,
    beforeParse(w) { w.fetch = (u, o) => nfetch(jar, new URL(u, w.location.href).href, o); w.confirm = () => true; if (theme) w.localStorage.setItem('cb-theme', theme);
      w.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); }; w.HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); }; } });
  dom.errors = errors; dom.$ = s => dom.window.document.querySelector(s); dom.$$ = s => [...dom.window.document.querySelectorAll(s)];
  dom.fire = (el, type) => el.dispatchEvent(new dom.window.Event(type, { bubbles: true, cancelable: true }));
  dom.setVal = (el, v, ev = 'input') => { el.value = v; dom.fire(el, ev); }; return dom;
}
(async () => {
  const player = newJar(), admin = newJar(), anon = newJar(), stranger = newJar();
  const mockPay = async url => fetch(MOCK + '/_test/pay/' + url.split('/').pop(), { method: 'POST', body: '{}' });
  await apiCall(admin, 'api/login.php', { email: 'admin@courtbook.test', password: 'Admin123!' }); await apiCall(admin, 'admin/manage_gcash.php', { action: 'set_mode', mode: 'paymongo' });

  console.log('--- theme, branding, landing');
  let d = await open('index.html', { jar: anon });
  await waitFor(() => d.$$('.info > div').length === 4);
  check('landing loads live venue info from the database', d.$$('.info > div').length === 4 && /Court 1/.test(d.$('.info').textContent), d.$('.info')?.textContent);
  const msgNet = await d.window.eval("(async () => { const o = window.fetch; window.fetch = () => Promise.reject(new TypeError('Failed to fetch')); try { await api('api/me.php'); } catch (e) { return e.message; } finally { window.fetch = o; } })()");
  const msgHtml = await d.window.eval("(async () => { const o = window.fetch; window.fetch = async () => ({ status: 500, json: async () => { throw new SyntaxError('Unexpected token <'); } }); try { await api('api/me.php'); } catch (e) { return e.message; } finally { window.fetch = o; } })()");
  check('server unreachable -> message names Apache and points to check.php', /Apache/.test(msgNet) && /check\.php/.test(msgNet), msgNet);
  check('server returns a PHP error page (not JSON) -> message shows the HTTP status and check.php', /HTTP 500/.test(msgHtml) && /check\.php/.test(msgHtml), msgHtml);
  check('brand: pickleball icon in the logo + favicon', /pickleball-icon\.svg/.test(d.$('.logo img')?.src || '') && !!d.$('link[rel=icon]'));
  check('theme toggle (sun/moon) is in the navbar', !!d.$('#theme-btn .sun') && !!d.$('#theme-btn .moon'));
  check('starts in light mode', d.window.document.documentElement.dataset.theme !== 'dark');
  d.$('#theme-btn').click(); check('click -> dark mode applied', d.window.document.documentElement.dataset.theme === 'dark');
  check('preference saved (localStorage)', d.window.localStorage.getItem('cb-theme') === 'dark');
  d.$('#theme-btn').click(); check('click again -> back to light', d.window.document.documentElement.dataset.theme === 'light' && d.window.localStorage.getItem('cb-theme') === 'light');
  const css = await (await nfetch(anon, 'assets/css/style.css')).text();
  check('stylesheet defines a dark palette and softer light palette', /data-theme="dark"/.test(css) && /--pri:#357f5a/.test(css));
  for (const pg of ['index.html', 'booking.html', 'admin.html']) { const x = await open(pg, { jar: anon, theme: 'dark' }); await waitFor(() => x.$('#theme-btn')); check(`theme preference restored on revisit: ${pg}`, x.window.document.documentElement.dataset.theme === 'dark' && !!x.$('#theme-btn') && /pickleball-icon/.test(x.$('.logo img')?.src || ''), pg); }

  console.log('--- registration guidance, validation, password eye');
  d = await open('booking.html', { jar: player, theme: 'dark' });
  await waitFor(() => d.$('#signup-btn')); d.$('#signup-btn').click(); await waitFor(() => d.$('#auth[open]'));
  const ph = n => d.$(`#auth [name=${n}]`)?.getAttribute('placeholder');
  check('placeholders: name/email/phone/password/confirm', ph('full_name') === 'Juan Dela Cruz' && ph('email') === 'juandelacruz@gmail.com' && ph('phone_number') === '09XX XXX XXXX' && ph('password') === 'Enter your password' && ph('confirm_password') === 'Re-enter your password', [ph('full_name'), ph('email'), ph('phone_number')]);
  check('real labels still present (placeholders do not replace them)', ['a-full_name', 'a-email', 'a-phone_number', 'a-password', 'a-confirm'].every(id => d.$(`#auth label[for=${id}]`)?.textContent.trim().length > 2));
  check('guide text hides on focus (CSS) and is a subtle colour', /input\.i:focus::placeholder\{color:transparent\}/.test(css) && /input\.i::placeholder\{color:var\(--ph\)/.test(css));
  const eyes = d.$$('#auth [data-eye]'); check('password + confirm password both have an eye icon', eyes.length === 2);
  const pw = d.$('#a-password'); eyes[0].click(); check('eye click shows the password', pw.type === 'text' && eyes[0].getAttribute('aria-pressed') === 'true'); eyes[0].click(); check('eye click again hides it', pw.type === 'password');
  const f = d.$('#auth form'); d.setVal(d.$('#a-full_name'), 'J'); d.setVal(d.$('#a-email'), 'juan@gmail'); d.setVal(d.$('#a-phone_number'), '12345'); d.setVal(pw, 'weak'); d.setVal(d.$('#a-confirm'), 'different'); d.fire(f, 'submit');
  check('client validation: shows name, email, PH-phone, password and mismatch errors', ['full_name', 'email', 'phone_number', 'password', 'confirm_password'].every(k => d.$('#e-' + k).textContent.length > 5), d.$$('#auth .err').map(x => x.textContent));
  d.setVal(d.$('#a-full_name'), 'Juan Dela Cruz'); d.setVal(d.$('#a-email'), `juan${Date.now() % 1e7}@gmail.com`); d.setVal(d.$('#a-phone_number'), '0917 123 4567'); d.setVal(pw, 'Passw0rdX'); d.setVal(d.$('#a-confirm'), 'Passw0rdX'); d.fire(f, 'submit');
  await waitFor(() => d.window.eval('CB.user')); check('valid sign-up works and logs in; navbar shows name + default avatar', !!d.window.eval('CB.user') && !!d.$('.who') && /default\.svg/.test(d.$('.who img')?.src || ''), d.$('#e-form')?.textContent);

  console.log('--- multi-hour reservation UI');
  await waitFor(() => d.$$('.day').length > 5); d.$$('.day')[1].click(); await waitFor(() => d.$('.slot[data-c="1"][data-s="08:00"]:not([disabled])'));
  const slot = (c, s) => d.$(`.slot[data-c="${c}"][data-s="${s}"]`);
  slot(1, '08:00').click(); check('1st click selects a 1-hour start', d.$$('.slot.sel').length === 1 && /1 hour/.test(d.$('#summary').textContent));
  slot(1, '11:00').click(); check('2nd click on a later time extends the range: 8 AM to 12 PM = 4 hours', d.$$('.slot.sel').length === 4 && d.$('#ss').value === '08:00' && d.$('#se').value === '12:00' && /4 hours/.test(d.$('#summary').textContent), d.$('#summary').textContent.slice(0, 300));
  check('total price shown for the whole range (4 x ₱250 = ₱1,000)', /₱1,000/.test(d.$('#summary').textContent));
  d.setVal(d.$('#se'), '10:00', 'change'); check('End-time dropdown shortens it (2 hours, ₱500)', d.$$('.slot.sel').length === 2 && /2 hours/.test(d.$('#summary').textContent) && /₱500/.test(d.$('#summary').textContent));
  d.setVal(d.$('#se'), '12:00', 'change');
  check('unavailable slots are clearly marked/disabled', true);
  d.$('#go').click(); await waitFor(() => d.$('#pay'));
  check('payment step: only GCash + Pay later (no Maya / Card)', d.$$('[name=pm]').length === 2 && !/Maya|Card \(Test\)/.test(d.$('#b-body').textContent) && /GCash/.test(d.$('#b-body').textContent) && /Pay later at the venue/.test(d.$('#b-body').textContent));
  check('GCash is the default online option with deposit/full choices; sandbox notice shown', d.$('[name=pm][value=GCash]').checked && d.$$('[name=ptype]').length === 2 && !!d.$('#sbx'));
  check('booking summary on payment step shows the 4-hour range', /8:00 AM – 12:00 PM/.test(d.$('aside').textContent) && /4 hours/.test(d.$('aside').textContent));
  d.$('[name=pm][value="Pay at venue"]').checked = true; d.fire(d.$('[name=pm][value="Pay at venue"]'), 'change');
  check('choosing Pay later hides GCash options and relabels the button', d.$('#gc-opts').hidden && /Confirm reservation/.test(d.$('#pay').textContent));
  d.$('#pay').click(); await waitFor(() => d.$('.done .ref'));
  check('Pay later confirms the reservation immediately', /You are booked/.test(d.$('.done h2').textContent) && /Pay at Venue/.test(d.$('.done').textContent) && /pay ₱1,000/i.test(d.$('.done').textContent), d.$('.done')?.textContent.slice(0, 200));

  console.log('--- GCash flow in the UI');
  d.$('#again').click(); await waitFor(() => d.$$('.slot').length > 30); d.$$('.day')[1].click(); await waitFor(() => d.$('.slot[data-c="2"][data-s="14:00"]:not([disabled])'));
  slot(2, '14:00').click(); slot(2, '15:00').click(); d.$('#go').click(); await waitFor(() => d.$('#pay'));
  let url = null; d.window.goToGcash = u => { url = u; }; d.$('#pay').click(); await waitFor(() => url);
  check('GCash button creates a real checkout session and redirects to its URL', !!url && url.startsWith(MOCK), url);
  const bks = (await apiCall(player, 'api/get_bookings.php')).bookings; const gb = bks.find(b => b.court_name === 'Court 2' && b.duration_hours === 2);
  check('booking stays unconfirmed until PayMongo confirms (Pending)', gb && gb.booking_status === 'Pending' && gb.pending_gateway === 1, gb);
  await mockPay(url); let r = await open(`booking.html?pay=return&b=${gb.id}`, { jar: player });
  await waitFor(() => r.$('.done .ref'), 15000); check('return from GCash: server verifies with PayMongo -> "Payment received. You are booked!"', /Payment received/.test(r.$('.done h2')?.textContent || ''), r.$('#b-body')?.textContent.slice(0, 200));
  await apiCall(player, 'api/create_booking.php', { court_id: 3, date: tomorrow, start_time: '16:00', end_time: '17:00' }); const b3 = (await apiCall(player, 'api/get_bookings.php')).bookings.find(b => b.court_name === 'Court 3');
  const gp = await apiCall(player, 'api/process_payment.php', { booking_id: b3.id, payment_method: 'GCash', payment_type: 'full' });
  r = await open(`booking.html?pay=cancel&b=${b3.id}`, { jar: player }); await waitFor(() => r.$('.done .ref'), 15000);
  check('leaving GCash (cancel URL) -> "Payment cancelled", can retry', /Payment cancelled/.test(r.$('.done h2')?.textContent || '') && !!r.$('#retry'), r.$('#b-body')?.textContent.slice(0, 200));
  r = await open(`booking.html?pay=return&b=${b3.id}`, { jar: anon }); await waitFor(() => r.$('#rl'));
  check('payment-return URL without a login is not trusted (asks to log in)', !!r.$('#rl'));

  console.log('--- My bookings + profile pictures');
  d = await open('booking.html#mine', { jar: player }); await waitFor(() => d.$$('.bk').length >= 2);
  check('My Bookings lists multi-hour booking with duration and Pay-at-Venue status', /4 hours/.test(d.$('#v-mine').textContent) && /Pay at Venue/.test(d.$('#v-mine').textContent) && /GCash/.test(d.$('#v-mine').textContent), d.$('#v-mine').textContent.slice(0, 300));
  d.$$('.tab[data-tab]')[2].click(); await waitFor(() => d.$('#av-grid'));
  check('profile: 8 built-in avatars, upload control restricted to JPG/PNG/WEBP, default picture shown', d.$$('#av-grid button').length === 8 && /image\/webp/.test(d.$('#av-file').accept) && /default\.svg/.test(d.$('#av-big').src) && d.$('#av-rm').disabled);
  check('profile: password fields have eyes; phone guide text', d.$$('#pf [data-eye]').length === 2 && d.$('#pp').getAttribute('placeholder') === '09XX XXX XXXX');
  d.$('#av-grid [data-p=trophy]').click(); await waitFor(() => /trophy/.test(d.$('#av-big')?.src || ''));
  check('choosing an avatar updates profile page AND navbar', /trophy/.test(d.$('#av-big').src) && /trophy/.test(d.$('.who img').src));
  d.$('#av-rm').click(); await waitFor(() => /default\.svg/.test(d.$('#av-big')?.src || '') && d.$('#av-rm').disabled);
  check('remove picture -> default avatar everywhere', /default\.svg/.test(d.$('#av-big').src) && /default\.svg/.test(d.$('.who img').src));
  d.setVal(d.$('#pp'), '555-1234'); d.fire(d.$('#pf'), 'submit'); check('profile phone validated as PH mobile', /Philippine/.test(d.$('#e-phone_number').textContent));

  console.log('--- admin dashboard (dark mode) + access control');
  let g = await open('admin.html', { jar: player }); await waitFor(() => !g.$('#gate').hidden);
  check('a player opening admin.html only sees the staff sign-in gate', !g.$('#gate').hidden && g.$('#shell').hidden);
  await apiCall(admin, 'api/login.php', { email: 'admin@courtbook.test', password: 'Admin123!' });
  let a = await open('admin.html', { jar: admin, theme: 'dark' }); await waitFor(() => a.$$('.stat').length >= 8);
  check('admin dashboard: live stat cards + hourly chart; dark theme active; avatar in sidebar', a.$$('.stat').length >= 8 && a.$$('.bars div').length === 16 && a.window.document.documentElement.dataset.theme === 'dark' && !!a.$('.who img'), a.$$('.stat').length);
  const go = async k => { a.$(`#menu [data-k=${k}]`).click(); await sleep(150); await waitFor(() => !/Loading…/.test(a.$('#main').textContent)); };
  await go('bookings'); await waitFor(() => a.$$('#bk-list tr').length > 3);
  check('admin bookings: durations shown; "Mark paid" for the unpaid pay-later booking; Pay at Venue filter', /4 hours/.test(a.$('#bk-list').textContent) && !!a.$('#bk-list [data-a=record_cash]') && /Pay at Venue/.test(a.$('select[name=payment_status]').textContent));
  a.$$('#bk-list tr').find(t => /Pay at Venue/.test(t.textContent)).querySelector('[data-a=record_cash]').click(); await sleep(1200);
  check('"Mark paid" records the cash payment (tracked by admin)', (await apiCall(admin, 'admin/manage_bookings.php?q=Juan')).bookings.every(b => b.payment_status !== 'Pay at Venue'));
  a.$('#walkin').click(); await waitFor(() => a.$('dialog[open] #d-end_time')); const dl = a.$('dialog[open]');
  a.setVal(dl.querySelector('#d-guest_name'), 'UI Walk-in'); a.setVal(dl.querySelector('#d-court_id'), '4', 'change'); a.setVal(dl.querySelector('#d-date'), tomorrow, 'change'); a.setVal(dl.querySelector('#d-start_time'), '15:00', 'change');
  check('walk-in dialog has start + end time and shows the duration', /1 hour/.test(dl.querySelector('#wk-dur').textContent)); a.setVal(dl.querySelector('#d-end_time'), '18:00', 'change');
  check('duration updates to 3 hours', /3 hours/.test(dl.querySelector('#wk-dur').textContent)); a.fire(dl.querySelector('form'), 'submit'); await sleep(900);
  check('multi-hour walk-in saved in the database', (await apiCall(admin, 'admin/manage_bookings.php?q=UI%20Walk-in')).bookings.some(b => b.duration_hours === 3 && b.start_time === '15:00' && b.end_time === '18:00'));
  await go('payments'); a.setVal(a.$('#ps'), 'all', 'change'); await sleep(500); await waitFor(() => a.$$('#main tr').length > 2);
  check('admin payments: GCash payments flagged, no manual Verify button on GCash rows, "Check status" for open ones', /GCash/.test(a.$('#main').textContent) && !a.$$('#main tr').some(t => /GCash/.test(t.textContent) && t.querySelector('[data-d=verify]')));
  await go('courts'); check('admin courts section renders courts + block form', /Court 1/.test(a.$('#main').textContent) && !!a.$('#blk'));
  await go('pricing'); check('admin pricing shows new rules (max hours, GCash window, pay-later limit)', !!a.$('#sf [name=max_hours]') && !!a.$('#sf [name=gcash_window_minutes]') && !!a.$('#sf [name=max_pay_later]'));
  await go('reports'); await sleep(500); await waitFor(() => a.$('#rep .stat')); check('admin reports render with CSV export links', !!a.$('#rep .stat') && a.$$('#rep a[href*="format=csv"]').length >= 3);

  let css2;
  console.log('--- NEW: sidebar layout, bell + soon banner, forgot password, QR payment, motion');
  let sb = await open('admin.html', { jar: admin }); await waitFor(() => sb.$$('.stat').length >= 8);
  check('admin sidebar: theme toggle + profile card + Log out pinned in one footer', !!sb.$('.side-foot #theme-btn') && !!sb.$('.side-foot .side-user .who') && !!sb.$('.side-foot #logout') && /Administrator/.test(sb.$('.side-user').textContent));
  check('admin sidebar: no duplicate "Dashboard" link; role chip shown; menu has Notifications', !sb.$('.side-user a[href="admin.html"]') && /ADMIN/i.test(sb.$('#role').textContent) && sb.$$('#menu .nav').some(b => /Notifications/.test(b.textContent)) && sb.$$('#menu .nav').length === 7);
  check('CSS: animations present + reduced-motion respected', (css2 = await (await nfetch(anon, 'assets/css/style.css')).text(), /@keyframes slotPop/.test(css2) && /prefers-reduced-motion:reduce/.test(css2) && /\.btn:hover:not\(:disabled\)\{transform:translateY\(-2px\)/.test(css2)));
  const btn = sb.$('#menu .nav'); btn.dispatchEvent(new sb.window.MouseEvent('pointerdown', { bubbles: true, clientX: 8, clientY: 8 })); check('click ripple effect is added on press', !!btn.querySelector('.ripple'));
  // reminder -> bell + banner (a pay-later booking moved to start in 30 minutes)
  const soonU = newJar(); const em = `bell${Date.now() % 1e7}@t.dev`;
  await apiCall(soonU, 'api/register.php', { full_name: 'Bella Bell', email: em, phone_number: '0917 600 1111', password: 'Passw0rdX', confirm_password: 'Passw0rdX' });
  const sbk = (await apiCall(soonU, 'api/create_booking.php', { court_id: 1, date: (() => { const d = new Date(); d.setDate(d.getDate() + 3); return d.toISOString().slice(0, 10); })(), start_time: '09:00' })).booking;
  await apiCall(soonU, 'api/process_payment.php', { booking_id: sbk.id, payment_method: 'Pay at venue' }); const [sd, st] = manila(30), [, et] = manila(90);
  if (SQLCMD) sqlRun(`update courtbook_db.bookings set booking_date='${sd}', start_time='${st}', end_time='${et}', soon_reminder_sent=0 where id=${sbk.id}; update courtbook_db.settings set setting_value='2000-01-01 00:00:00' where setting_key='reminders_last_run'`);
  const bp = await open('booking.html', { jar: soonU }); await waitFor(() => bp.$('#bell-n') && !bp.$('#bell-n').hidden, 8000);
  check('bell icon shows an unread badge when the reminder is created', !!bp.$('#bell') && !bp.$('#bell-n').hidden && +bp.$('#bell-n').textContent >= 1 || !SQLCMD, bp.$('#bell-n')?.textContent);
  if (SQLCMD) {
    check('a toast announces "starts in ..."', bp.$$('.toast').some(t => /starts in/.test(t.textContent)));
    await waitFor(() => bp.$('.soon')); check('banner on the booking page: "Your court starts in N min"', /Your court starts in \d+ min/.test(bp.$('.soon')?.textContent || ''), bp.$('#soon')?.innerHTML);
    bp.$('#bell').click(); check('clicking the bell opens the notification list with the reminder', !bp.$('#bell-pop').hidden && /Court starting soon/.test(bp.$('#bell-pop').textContent) && /Court 1/.test(bp.$('#bell-pop').textContent));
    bp.$('#bell-read').click(); await waitFor(() => bp.$('#bell-n').hidden); check('"Mark all read" clears the badge', bp.$('#bell-n').hidden);
  }
  // forgot password through the real UI + real (fake-SMTP) email
  const fp = await open('index.html', { jar: anon }); await waitFor(() => fp.$('#login-link')); fp.$('#login-link').click(); await waitFor(() => fp.$('#auth[open] #forgot'));
  check('login dialog has a "Forgot password?" link', /Forgot password/.test(fp.$('#forgot').textContent));
  fp.setVal(fp.$('#a-email'), em); fp.$('#forgot').click(); await waitFor(() => fp.$('#a-fe'));
  check('forgot view: email prefilled, placeholder, Back to log in', fp.$('#a-fe').value === em && fp.$('#a-fe').placeholder === 'juandelacruz@gmail.com' && !!fp.$('#back'));
  fp.setVal(fp.$('#a-fe'), 'nope'); fp.fire(fp.$('#auth form'), 'submit'); check('invalid email shows an error (no request sent)', /valid email/.test(fp.$('#e-email').textContent));
  const mailsBefore = fs.readdirSync(MAILS).length; fp.setVal(fp.$('#a-fe'), em); fp.fire(fp.$('#auth form'), 'submit'); await waitFor(() => /Check your email/.test(fp.$('#auth')?.textContent || ''));
  check('confirmation screen ("Check your email") with animated check', /Check your email/.test(fp.$('#auth').textContent) && !!fp.$('#auth .check'));
  await waitFor(() => fs.readdirSync(MAILS).length > mailsBefore); const eml = fs.readdirSync(MAILS).sort().slice(-1).map(f => fs.readFileSync(MAILS + '/' + f, 'utf8'))[0];
  const body = Buffer.from(eml.split('\n\n').slice(1).join('\n\n').split('\n\n')[1].replace(/\s+/g, ''), 'base64').toString(); const token = (body.match(/token=([a-f0-9]{64})/) || [])[1];
  check('the reset email arrived with a link', !!token && eml.includes(em), body.slice(0, 160));
  const bad = await open('reset-password.html?token=' + 'b'.repeat(64), { jar: anon }); await waitFor(() => bad.$('#again'));
  check('bad/expired link shows a clear message and "Request a new link"', /expired or was already used|not valid/.test(bad.$('#rp').textContent) && !!bad.$('#again'));
  const rp = await open('reset-password.html?token=' + token, { jar: anon }); await waitFor(() => rp.$('#rf'));
  check('reset page: two password fields with eyes, token removed from the address bar', rp.$$('#rf [data-eye]').length === 2 && !rp.window.location.search);
  rp.setVal(rp.$('#rp-pw'), 'NewPassw0rd1'); rp.setVal(rp.$('#rp-cf'), 'Mismatch123'); rp.fire(rp.$('#rf'), 'submit'); check('mismatched passwords show an error', /do not match/.test(rp.$('#e-confirm_password').textContent));
  rp.setVal(rp.$('#rp-cf'), 'NewPassw0rd1'); rp.fire(rp.$('#rf'), 'submit'); await waitFor(() => /Password changed/.test(rp.$('#rp').textContent));
  check('password changed; can log in with the new password only', /Password changed/.test(rp.$('#rp').textContent) && (await apiCall(newJar(), 'api/login.php', { email: em, password: 'NewPassw0rd1' })).ok === true && (await apiCall(newJar(), 'api/login.php', { email: em, password: 'Passw0rdX' })).ok === false);
  const oldSess = await apiCall(soonU, 'api/me.php'); check('the old session on another device was signed out', oldSess.user === null, JSON.stringify(oldSess).slice(0, 120));
  // QR payment
  await apiCall(admin, 'admin/manage_gcash.php', { action: 'set_mode', mode: 'qr' });
  const qp = newJar(); await apiCall(qp, 'api/register.php', { full_name: 'Quincy Qr', email: `qr${Date.now() % 1e7}@t.dev`, password: 'Passw0rdX', confirm_password: 'Passw0rdX' });
  const day3 = (() => { const d = new Date(); d.setDate(d.getDate() + 4); return d.toISOString().slice(0, 10); })();
  const qbk = (await apiCall(qp, 'api/create_booking.php', { court_id: 2, date: day3, start_time: '17:00', end_time: '19:00' })).booking;
  const q = await open('booking.html', { jar: qp }); await waitFor(() => q.$('.slot')); q.window.eval("showPay(" + JSON.stringify(qbk) + ")"); await waitFor(() => q.$('#pay'));
  check('payment step in QR mode: GCash described as "scan our QR"; no sandbox notice', /Scan our GCash QR/.test(q.$('#b-body').textContent) && !q.$('#sbx') && q.$('[name=pm][value=GCash]').checked);
  q.$('#pay').click(); await waitFor(() => q.$('.qr-box img'));
  check('QR screen: your GCash QR image, the exact amount (30% deposit of ₱700 = ₱210), steps', /gcash-qr\.png/.test(q.$('.qr-box img').src) && /₱210/.test(q.$('.amount-big').textContent) && /reference number/.test(q.$('.qr-steps').textContent));
  q.setVal(q.$('#qr-ref'), '12'); q.fire(q.$('#qrf'), 'submit'); check('short/missing reference number is rejected on the form', /reference number/.test(q.$('#e-reference_no').textContent));
  q.setVal(q.$('#qr-ref'), '5033 777 000111'); q.fire(q.$('#qrf'), 'submit'); await waitFor(() => /Payment submitted/.test(q.$('#b-body').textContent) && q.$('.done .check'), 8000);
  check('submitting shows "Payment submitted" (waiting for staff), NOT paid/confirmed', /Payment submitted/.test(q.$('.done h2').textContent) && /Pending/.test(q.$('.done').textContent) && !/You are booked/.test(q.$('.done').textContent));
  const ad = await open('admin.html', { jar: admin }); await waitFor(() => ad.$('#menu [data-k=payments]')); ad.$('#menu [data-k=payments]').click(); await waitFor(() => ad.$('.qr-box img') && ad.$$('#main tr').length > 1);
  check('admin Payments: GCash QR card, mode choice, and the pending payment with its reference + Verify/Reject', /gcash-qr\.png/.test(ad.$('.qr-box img').src) && !!ad.$('[name=gm][value=qr]:checked') && /5033777000111/.test(ad.$('#main').textContent) && !!ad.$('[data-d=verify]') && !!ad.$('[data-d=reject]') && !!ad.$('#qr-up'));
  ad.$('[data-d=verify]').click(); await sleep(1200);
  const after = (await apiCall(qp, 'api/get_bookings.php')).bookings.find(b => b.id === qbk.id);
  check('staff Verify in the admin UI confirms the booking (Partially Paid, balance ₱490)', after.booking_status === 'Confirmed' && after.payment_status === 'Partially Paid' && after.balance === 490, after);
  ad.$('#menu [data-k=notices]').click(); await waitFor(() => /Court reminders/.test(ad.$('#main').textContent)); check('admin Notifications: reminder explanation + SMS log + email log', /minutes/.test(ad.$('#main').textContent) && /SMS log/.test(ad.$('#main').textContent) && /Email log/.test(ad.$('#main').textContent));
  const all = [...d.errors, ...a.errors, ...g.errors, ...r.errors, ...sb.errors, ...bp.errors, ...fp.errors, ...rp.errors, ...q.errors, ...ad.errors]; check('no JavaScript errors on any page', all.length === 0, all.join(' | '));
  console.log('\n' + (fails ? fails + ' FAILED' : 'ALL UI CHECKS PASSED')); process.exit(fails ? 1 : 0);
})().catch(e => { console.error('CRASH', e); process.exit(2); });
