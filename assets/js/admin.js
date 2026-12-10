/* Staff / admin dashboard. Every number comes from the PHP/MySQL endpoints. */
const SECTIONS = [['dash', 'Dashboard'], ['bookings', 'Bookings'], ['courts', 'Courts & schedule'], ['pricing', 'Pricing'], ['payments', 'Payments'], ['notices', 'Notifications'], ['reports', 'Reports']];
let COURTS = [], cur = 'dash';
const isAdmin = () => CB.user.role === 'admin';
const hourOpts = (sel, end = true) => { const [o, c] = [+CB.venue.open_time.slice(0, 2), +CB.venue.close_time.slice(0, 2)]; let h = ''; for (let i = o; i <= (end ? c : c - 1); i++) { const v = String(i).padStart(2, '0') + ':00'; h += `<option value="${v}" ${v === sel ? 'selected' : ''}>${fmtTime(v)}</option>`; } return h; };
const courtOpts = (all) => (all ? '<option value="">All courts</option>' : '') + COURTS.map(c => `<option value="${c.id}">${esc(c.court_name)}${c.status !== 'available' ? ' (' + c.status + ')' : ''}</option>`).join('');
const table = (head, rows, empty) => rows.length ? `<div class="scroll"><table class="t"><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr>${rows.join('')}</table></div>` : `<div class="empty">${empty}</div>`;
const $main = () => $('#main');

function dialog(title, html, submit, wide) {
  const d = document.createElement('dialog'); if (wide) d.style.maxWidth = '560px';
  d.innerHTML = `<h2>${esc(title)}</h2><form novalidate>${html}<div class="err" id="df-err"></div><div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap"><button class="btn" type="submit">Save</button><button class="btn ghost" type="button" id="df-x">Cancel</button></div></form>`;
  document.body.append(d); d.showModal(); const close = () => { d.close(); d.remove(); }; $('#df-x', d).onclick = close;
  $('form', d).onsubmit = async e => { e.preventDefault(); const f = e.target, data = Object.fromEntries(new FormData(f)); f.querySelectorAll('input[type=checkbox]').forEach(c => data[c.name] = c.checked);
    const b = $('button[type=submit]', d); b.disabled = true; try { await submit(data); close(); } catch (er) { $('#df-err', d).textContent = er.message; } finally { b.disabled = false; } };
  return d;
}
const fld = (n, label, type = 'text', v = '', extra = '') => `<label class="f" for="d-${n}">${label}</label><input class="i" id="d-${n}" name="${n}" type="${type}" value="${esc(v)}" ${extra}>`;
const sel = (n, label, opts) => `<label class="f" for="d-${n}">${label}</label><select class="i" id="d-${n}" name="${n}">${opts}</select>`;
const today = () => ymd(new Date());

async function show(k) {
  cur = k; $('#menu').innerHTML = SECTIONS.map(([id, t]) => `<button class="nav ${id === k ? 'on' : ''}" data-k="${id}">${t}</button>`).join('');
  $main().innerHTML = '<div class="spin">Loading…</div>';
  try { await ({ dash, bookings, courts, pricing, payments, notices, reports })[k](); } catch (e) { $main().innerHTML = `<div class="card empty">${esc(e.message)}</div>`; }
}
const head = (t, btn = '') => `<div class="top2"><h1>${t}</h1><div>${btn}</div></div>`;

/* ---------- dashboard ---------- */
async function dash() {
  const r = await api('api/dashboard_stats.php'); const max = Math.max(1, ...r.by_hour.map(h => h.bookings));
  $main().innerHTML = head('Dashboard', '<button class="btn" id="walkin">+ Walk-in booking</button>') + `<div class="stats">${[['Bookings today', r.bookings_today], ['Court utilization', r.utilization_pct + '%'], ['Pending payments', r.pending_payments], ['Pay at venue (unpaid)', r.pay_at_venue], ['Awaiting verification', r.awaiting_verification], ['No-shows (30 days)', r.no_shows_30d], ['Total revenue', peso(r.total_revenue)], ['Income today', peso(r.income_today)], ['Outstanding balance', peso(r.amount_outstanding)]].map(([a, b]) => `<div class="stat"><small>${a}</small><b>${b}</b></div>`).join('')}</div>
    <div class="two"><section class="card"><h2>Bookings by hour (last 30 days)</h2><div class="bars">${r.by_hour.map(h => `<div title="${h.bookings} bookings">${h.bookings}<i class="${h.hour >= 17 ? 'pk' : ''}" style="height:${Math.round(h.bookings / max * 150)}px"></i>${shortTime(String(h.hour) + ':00')}</div>`).join('')}</div><small style="color:var(--mute)">Dark bars are peak hours.</small></section>
    <section class="card"><h2>Upcoming reservations</h2>${table(['Ref', 'Customer', 'Court', 'When', 'Payment'], r.upcoming.map(b => `<tr><td><b>${esc(b.booking_reference)}</b></td><td>${esc(b.customer)}</td><td>${esc(b.court_name)}</td><td>${fmtDate(b.booking_date).replace(/, \d{4}$/, '')} ${shortTime(b.start_time)}</td><td>${badge(b.payment_status)}</td></tr>`), 'No upcoming reservations.')}</section></div>`;
  $('#walkin').onclick = walkin;
}
function walkin() {
  dialog('Walk-in booking', fld('guest_name', 'Customer name', 'text', '', 'placeholder="Walk-in"') + sel('court_id', 'Court', courtOpts()) + fld('date', 'Date', 'date', today(), `min="${today()}"`) + sel('start_time', 'Start time', hourOpts('', false)) + sel('end_time', 'End time', hourOpts(String(+CB.venue.open_time.slice(0, 2) + 1).padStart(2, '0') + ':00')) +
    '<div class="hint" id="wk-dur"></div><label class="opt"><input type="checkbox" name="paid_cash"><span>Customer paid in cash now</span></label>',
    async d => { const r = await api('admin/manage_bookings.php', { action: 'walkin', ...d }); toast(r.message); show(cur); });
  const st = $('#d-start_time'), en = $('#d-end_time'), note = () => { const n = +en.value.slice(0, 2) - +st.value.slice(0, 2); $('#wk-dur').textContent = n > 0 ? `${n} hour${n > 1 ? 's' : ''}` : 'End time must be after the start time.'; };
  st.onchange = () => { if (+en.value.slice(0, 2) <= +st.value.slice(0, 2)) en.value = String(+st.value.slice(0, 2) + 1).padStart(2, '0') + ':00'; note(); }; en.onchange = note; note();
}

/* ---------- bookings ---------- */
async function bookings() {
  await loadCourts();
  $main().innerHTML = head('Bookings', '<button class="btn" id="walkin">+ Walk-in booking</button>') + `<form class="filters" id="flt"><input class="i" name="q" placeholder="Search name or reference" aria-label="Search"><input class="i" type="date" name="date" aria-label="Date"><select class="i" name="court_id" aria-label="Court">${courtOpts(true)}</select>
    <select class="i" name="payment_status" aria-label="Payment status"><option value="">Any payment</option>${['Unpaid', 'Pay at Venue', 'Pending', 'Partially Paid', 'Paid', 'Refunded'].map(s => `<option>${s}</option>`).join('')}</select>
    <select class="i" name="booking_status" aria-label="Booking status"><option value="">Any status</option>${['Pending', 'Confirmed', 'Completed', 'No-show', 'Cancelled', 'Expired'].map(s => `<option>${s}</option>`).join('')}</select><button class="btn">Filter</button></form><div class="card" id="bk-list"></div>`;
  $('#walkin').onclick = walkin; $('#flt').onsubmit = e => { e.preventDefault(); loadBookings(); }; loadBookings();
}
async function loadBookings() {
  const p = new URLSearchParams(new FormData($('#flt'))); [...p.keys()].forEach(k => !p.get(k) && p.delete(k));
  const r = await api('admin/manage_bookings.php?' + p);
  $('#bk-list').innerHTML = table(['Reference', 'Customer', 'Court', 'When', 'Paid / Total', 'Payment', 'Status', 'Actions'], r.bookings.map(b => `<tr><td><b>${esc(b.booking_reference)}</b></td><td>${esc(b.customer)}</td><td>${esc(b.court_name)}</td><td>${fmtDate(b.booking_date).replace(/, \d{4}$/, '')}<br>${shortTime(b.start_time)}–${shortTime(b.end_time)}<br><small>${hrs(b.duration_hours)}</small></td><td>${peso(b.paid_amount)} / ${peso(b.total_amount)}</td><td>${badge(b.payment_status)}</td><td>${badge(b.booking_status)}</td>
    <td><div class="acts">${['Pending', 'Confirmed', 'Completed'].includes(b.booking_status) && b.balance > 0 && !b.pending_gateway ? `<button class="btn sm" data-a="record_cash" data-id="${b.id}" title="Customer paid at the venue">Mark paid</button>` : ''}${b.booking_status === 'Pending' && !b.pending_payments ? `<button class="btn sm" data-a="confirm" data-id="${b.id}">Confirm</button>` : ''}${b.booking_status === 'Confirmed' ? `<button class="btn sm" data-a="complete" data-id="${b.id}">Complete</button><button class="btn ghost sm" data-a="no_show" data-id="${b.id}">No-show</button>` : ''}
    ${['Pending', 'Confirmed'].includes(b.booking_status) ? `<button class="btn ghost sm" data-a="edit" data-id="${b.id}">Edit</button><button class="btn danger sm" data-a="cancel" data-id="${b.id}" data-paid="${b.paid_amount}">Cancel</button>` : ''}</div></td></tr>`), 'No bookings match those filters.');
  const byId = Object.fromEntries(r.bookings.map(b => [b.id, b]));
  $('#bk-list').onclick = e => { const b = e.target.closest('[data-a]'); if (!b) return; const id = +b.dataset.id, a = b.dataset.a;
    if (['confirm', 'complete', 'no_show', 'record_cash'].includes(a)) guarded(b, async () => { toast((await api('admin/manage_bookings.php', { action: a, id })).message); loadBookings(); });
    if (a === 'cancel' && confirm('Cancel this booking?')) guarded(b, async () => { const refund = +b.dataset.paid > 0 && confirm('Mark the payment as refunded? (OK = refund recorded, Cancel = keep payment)'); toast((await api('api/cancel_booking.php', { id, refund })).message); loadBookings(); });
    if (a === 'edit') { const x = byId[id]; dialog('Edit ' + x.booking_reference, sel('court_id', 'Court', courtOpts()) + fld('date', 'Date', 'date', x.booking_date, `min="${today()}"`) + sel('start_time', 'Start time', hourOpts(x.start_time, false)) + sel('end_time', 'End time', hourOpts(x.end_time)), async d => { toast((await api('api/update_booking.php', { id, ...d })).message); loadBookings(); }); $('#d-court_id').value = x.court_id; } };
}
async function loadCourts() { COURTS = (await api('admin/manage_courts.php')).courts; }

/* ---------- courts & schedule ---------- */
async function courts() {
  const r = await api('admin/manage_courts.php'); COURTS = r.courts;
  $main().innerHTML = head('Courts & schedule', r.can_edit ? '<button class="btn" id="addc">+ Add court</button>' : '') + `<div class="card" style="margin-bottom:24px"><h2>Courts</h2>${table(['Court', 'Description', 'Rate / hr', 'Status', ''], r.courts.map(c => `<tr><td><b>${esc(c.court_name)}</b></td><td>${esc(c.description || '')}</td><td>${peso(c.hourly_rate)}</td><td><span class="badge ${c.status === 'available' ? 'b-ok' : 'b-warn'}">${c.status}</span></td><td>${r.can_edit ? `<button class="btn ghost sm" data-ed="${c.id}">Edit</button>` : ''}</td></tr>`), 'No courts yet.')}</div>
    <div class="two"><section class="card"><h2>Block a time slot</h2><form id="blk">${sel('court_id', 'Court', courtOpts())}${fld('date', 'Date', 'date', today(), `min="${today()}"`)}${sel('start_time', 'From', hourOpts('', false))}${sel('end_time', 'To', hourOpts('07:00'))}${fld('reason', 'Reason', 'text', 'Maintenance')}<button class="btn" style="margin-top:16px">Block schedule</button></form></section>
    <section class="card"><h2>Blocked schedules</h2>${table(['Court', 'Date', 'Time', 'Reason', ''], r.blocks.map(k => `<tr><td>${esc(k.court_name)}</td><td>${fmtDate(k.block_date).replace(/, \d{4}$/, '')}</td><td>${shortTime(k.start_time)}–${shortTime(k.end_time)}</td><td>${esc(k.reason || '')}</td><td><button class="btn ghost sm" data-rm="${k.id}">Restore</button></td></tr>`), 'Nothing blocked.')}</section></div>`;
  const form = (c) => dialog(c ? 'Edit court' : 'Add court', fld('court_name', 'Court name', 'text', c?.court_name || '') + fld('description', 'Description', 'text', c?.description || '') + fld('hourly_rate', 'Base hourly rate (₱)', 'number', c?.hourly_rate || '250', 'min="0" step="1"') +
    sel('status', 'Status', ['available', 'maintenance', 'inactive'].map(s => `<option ${c?.status === s ? 'selected' : ''}>${s}</option>`).join('')), async d => { toast((await api('admin/manage_courts.php', { action: c ? 'update' : 'add', id: c?.id, ...d })).message); courts(); });
  $('#addc')?.addEventListener('click', () => form());
  $main().onclick = e => { const ed = e.target.closest('[data-ed]'), rm = e.target.closest('[data-rm]');
    if (ed) form(r.courts.find(c => c.id == ed.dataset.ed)); if (rm) guarded(rm, async () => { toast((await api('admin/manage_courts.php', { action: 'block_remove', id: rm.dataset.rm })).message); courts(); }); };
  $('#blk').onsubmit = e => { e.preventDefault(); guarded($('button', e.target), async () => { toast((await api('admin/manage_courts.php', { action: 'block_add', ...Object.fromEntries(new FormData(e.target)) })).message); courts(); }); };
}

/* ---------- pricing ---------- */
async function pricing() {
  const r = await api('admin/manage_pricing.php'); await loadCourts(); const s = r.settings, ro = r.can_edit ? '' : 'disabled';
  $main().innerHTML = head('Pricing') + `<div class="two"><section class="card"><h2>Current rates</h2>${table(['Court', 'Type', 'Hours', 'Rate / hr'], r.pricing.map(p => `<tr><td>${esc(p.court_name)}</td><td><span class="badge ${p.pricing_type === 'peak' ? 'b-warn' : 'b-ok'}">${p.pricing_type}</span></td><td>${shortTime(p.start_time)}–${shortTime(p.end_time)}</td><td><b>${peso(p.hourly_rate)}</b></td></tr>`), 'No pricing rules.')}</section>
    <section class="card"><h2>Set a rate</h2><form id="pf">${sel('court_id', 'Court', '<option value="all">All courts</option>' + courtOpts())}${sel('pricing_type', 'Type', '<option value="peak">Peak</option><option value="off-peak">Off-peak</option>')}${sel('start_time', 'From', hourOpts('17:00', false))}${sel('end_time', 'To', hourOpts('22:00'))}${fld('hourly_rate', 'Hourly rate (₱)', 'number', '350', 'min="0" step="1"')}<button class="btn" style="margin-top:16px" ${ro}>Save rate</button></form></section>
    <section class="card"><h2>Booking rules & payments</h2><form id="sf">${[['deposit_percent', 'Deposit (% of total)'], ['hold_minutes', 'Payment hold (minutes)'], ['verify_window_hours', 'Staff verification window (hours)'], ['free_cancel_hours', 'Free cancellation (hours before)'], ['advance_days', 'Book up to (days ahead)'], ['max_hours', 'Longest single booking (hours)'], ['gcash_window_minutes', 'GCash payment window (minutes)'], ['max_pay_later', 'Max unpaid pay-later bookings per player'], ['reminder_minutes', 'Remind players before start (minutes)']].map(([k, l]) => fld(k, l, 'number', s[k], ro)).join('')}${sel('open_time', 'Opening time', hourOpts(s.open_time))}${sel('close_time', 'Closing time', hourOpts(s.close_time))}<button class="btn" style="margin-top:16px" ${ro}>Save rules</button></form></section></div>${r.can_edit ? '' : '<div class="note" style="margin-top:16px">Only administrators can change pricing and rules.</div>'}`;
  $('#pf').onsubmit = e => { e.preventDefault(); guarded($('button', e.target), async () => { toast((await api('admin/manage_pricing.php', { action: 'save_price', ...Object.fromEntries(new FormData(e.target)) })).message); pricing(); }); };
  $('#sf').onsubmit = e => { e.preventDefault(); guarded($('button', e.target), async () => { toast((await api('admin/manage_pricing.php', { action: 'save_settings', ...Object.fromEntries(new FormData(e.target)) })).message); await initSession(); pricing(); }); };
}

/* ---------- payments ---------- */
function gcashCard(g) {
  const ro = g.can_edit ? '' : 'disabled';
  return `<div class="card" style="margin-bottom:24px"><div style="display:flex;gap:24px;flex-wrap:wrap;align-items:flex-start"><div class="qr-box" style="max-width:170px;margin:0"><img src="${esc(g.qr_url)}?v=${Date.now() % 1e6}" alt="Your GCash QR code"></div>
    <div style="flex:1;min-width:260px"><h2 style="margin-bottom:6px">GCash payments</h2><p style="color:var(--mute);margin:0 0 10px;font-size:14px">Players scan this QR with GCash (or any InstaPay app), pay the exact amount, then send you the reference number. Check it in your GCash app, then press <b>Verify</b> below.</p>
      <label class="opt"><input type="radio" name="gm" value="qr" ${g.mode === 'qr' ? 'checked' : ''} ${ro}><span><b>My GCash QR (manual)</b><br><small>You verify every payment yourself</small></span></label>
      <label class="opt ${g.paymongo_ready ? '' : 'off'}"><input type="radio" name="gm" value="paymongo" ${g.mode === 'paymongo' ? 'checked' : ''} ${g.paymongo_ready && g.can_edit ? '' : 'disabled'}><span><b>PayMongo checkout (automatic)</b><br><small>${g.paymongo_ready ? 'Confirmed automatically by PayMongo' : 'Not set up (needs a key in config/payments.php)'}</small></span></label>
      ${g.can_edit ? `<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><button class="btn sm" type="button" id="qr-up">Upload a new QR</button>${g.custom_qr ? '<button class="btn ghost sm" type="button" id="qr-reset">Use default QR</button>' : ''}<input type="file" id="qr-file" accept="image/jpeg,image/png,image/webp" hidden></div><div class="hint">JPG, PNG or WEBP, up to 3 MB. Use a clear screenshot of your GCash "Receive money" QR.</div>` : '<div class="hint">Only administrators can change the QR or mode.</div>'}</div></div></div>`;
}
async function payments(status = 'Pending') {
  const [r, g] = await Promise.all([api('admin/manage_payments.php?status=' + encodeURIComponent(status)), api('admin/manage_gcash.php')]);
  $main().innerHTML = head('Payments', `<select class="i" id="ps" aria-label="Filter">${['Pending', 'Paid', 'Failed', 'Expired', 'Rejected', 'Refunded', 'all'].map(s => `<option value="${s}" ${s === status ? 'selected' : ''}>${s === 'all' ? 'All payments' : s}</option>`).join('')}</select>`) + gcashCard(g) +
    `<div class="card">${status === 'Pending' ? '<div class="note">For <b>GCash (QR)</b> payments: open your GCash app → Transactions, find the reference number and the amount, then press <b>Verify</b>. If it does not match, press <b>Reject</b>. (If you use PayMongo, those confirm themselves: use Check status.)</div>' : ''}${table(['Submitted', 'Reference', 'Booking', 'Customer', 'Method', 'Amount', 'Status', ''], r.payments.map(p => `<tr><td>${esc(p.created_at.slice(0, 16))}</td><td>${esc(p.transaction_reference)}${p.is_test == 1 ? ' <span class="badge">test</span>' : ''}</td><td>${esc(p.booking_reference)}<br><small>${esc(p.court_name)} · ${fmtDate(p.booking_date).replace(/, \d{4}$/, '')} ${shortTime(p.start_time)}</small></td><td>${esc(p.customer)}</td><td>${p.gateway ? '<span class="pm-badge"><span class="g">GCash</span></span>' : esc(p.payment_method)}${p.reference_no ? `<br><small>Ref <b>${esc(p.reference_no)}</b></small>` : ''}</td><td><b>${peso(p.amount)}</b></td><td>${badge(p.payment_status)}${p.failure_reason ? `<br><small>${esc(p.failure_reason.replace(/_/g, ' '))}</small>` : ''}${+p.needs_refund ? '<br><span class="badge b-bad">Refund needed</span>' : ''}</td>
    <td><div class="acts">${+p.has_proof ? `<button class="btn ghost sm" data-proof="${p.id}">Receipt</button>` : ''}${p.payment_status === 'Pending' && p.gateway ? `<button class="btn ghost sm" data-d="refresh" data-id="${p.id}">Check status</button>` : p.payment_status === 'Pending' ? `<button class="btn sm" data-d="verify" data-id="${p.id}">Verify</button><button class="btn danger sm" data-d="reject" data-id="${p.id}">Reject</button>` : ''}</div></td></tr>`), 'No payments in this view.')}</div>`;
  $('#ps').onchange = e => payments(e.target.value);
  document.querySelectorAll('[name=gm]').forEach(x => x.onchange = e => guarded(e.target, async () => { toast((await api('admin/manage_gcash.php', { action: 'set_mode', mode: e.target.value })).message); payments(status); }));
  $('#qr-up')?.addEventListener('click', () => $('#qr-file').click());
  $('#qr-file')?.addEventListener('change', e => { const f = e.target.files[0]; if (!f) return; if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 3 * 1024 * 1024) return toast('Please choose a JPG, PNG or WEBP image under 3 MB.', true);
    const fd = new FormData(); fd.append('action', 'upload_qr'); fd.append('photo', f); guarded($('#qr-up'), async () => { toast((await api('admin/manage_gcash.php', fd)).message); payments(status); }); });
  $('#qr-reset')?.addEventListener('click', e => guarded(e.target, async () => { toast((await api('admin/manage_gcash.php', { action: 'reset_qr' })).message); payments(status); }));
  $main().onclick = e => {
    const b = e.target.closest('[data-d]'); if (b) return guarded(b, async () => { toast((await api('api/verify_payment.php', { payment_id: +b.dataset.id, decision: b.dataset.d })).message); payments(status); });
    const pr = e.target.closest('[data-proof]'); if (pr) { const d = document.createElement('dialog'); d.style.maxWidth = '520px'; d.innerHTML = `<h2>Payment receipt</h2><div style="text-align:center"><img src="api/payment_proof.php?id=${+pr.dataset.proof}" alt="GCash receipt screenshot" style="max-width:100%;max-height:60vh;border-radius:12px"></div><div style="margin-top:14px"><button class="btn" autofocus>Close</button></div>`; document.body.append(d); d.showModal(); d.querySelector('button').onclick = () => { d.close(); d.remove(); }; }
  };
}

/* ---------- notifications / reminders log ---------- */
async function notices() {
  const r = await api('admin/manage_notifications.php');
  $main().innerHTML = head('Notifications') + `<div class="card" style="margin-bottom:24px"><h2>Court reminders</h2><p style="margin:0 0 8px;color:var(--mute)">Confirmed players are reminded <b style="color:var(--ink)">${r.reminder_minutes} minutes</b> before their booking starts: a notification in their account (bell icon) and, if they added a mobile number and agreed, an SMS. Change the timing under Pricing → rules.</p>
    <div class="note ${r.sms_live ? '' : 'warn'}">${r.sms_live ? '<b>SMS is live.</b> Real text messages are sent through Semaphore.' : '<b>SMS test mode.</b> Messages are only recorded below, nothing is sent. To send real SMS, put your Semaphore API key in <code>config/sms.php</code> (see the README).'}</div></div>
    <div class="card" style="margin-bottom:24px"><h2>SMS log</h2>${table(['When', 'Booking', 'Number', 'Message', 'Status'], r.sms.map(x => `<tr><td>${esc(x.created_at.slice(0, 16))}</td><td>${esc(x.booking_reference || '')}</td><td>${esc(x.phone)}</td><td>${esc(x.message)}</td><td>${badge(x.status)}${x.status === 'failed' ? `<br><small>${esc(x.detail || '')}</small>` : ''}</td></tr>`), 'No SMS reminders yet.')}</div>
    ${r.mail === null ? '' : `<div class="card"><h2>Email log <small style="font-weight:500;color:var(--mute)">(admin only · mode: ${esc(r.mail_mode)})</small></h2>${r.mail_mode === 'log' ? '<div class="note warn">Development mode: emails are not sent, they are stored here so you can test "forgot password". Set up SMTP in <code>config/mail.php</code> for real emails.</div>' : ''}${table(['When', 'To', 'Subject', 'Status', ''], r.mail.map(m => `<tr><td>${esc(m.created_at.slice(0, 16))}</td><td>${esc(m.to_email)}</td><td>${esc(m.subject)}</td><td>${badge(m.status)}${m.status === 'failed' ? `<br><small>${esc(m.detail || '')}</small>` : ''}</td><td>${m.body ? `<button class="btn ghost sm" data-mail="${m.id}">Read</button>` : ''}</td></tr>`), 'No emails yet.')}</div>`}`;
  $main().onclick = e => { const b = e.target.closest('[data-mail]'); if (!b) return; const m = r.mail.find(x => x.id == b.dataset.mail); const d = document.createElement('dialog'); d.style.maxWidth = '560px'; d.innerHTML = `<h2>${esc(m.subject)}</h2><pre style="white-space:pre-wrap;font:inherit;font-size:14px;color:var(--mute)">${esc(m.body)}</pre><button class="btn" autofocus>Close</button>`; document.body.append(d); d.showModal(); d.querySelector('button').onclick = () => { d.close(); d.remove(); }; };
}

/* ---------- reports ---------- */
async function reports() {
  await loadCourts(); const to = today(), from = ymd(new Date(Date.now() - 29 * 864e5));
  $main().innerHTML = head('Reports') + `<form class="filters" id="rf"><select class="i" name="type" aria-label="Report type"><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option></select><input class="i" type="date" name="from" value="${from}" aria-label="From"><input class="i" type="date" name="to" value="${to}" aria-label="To"><select class="i" name="court_id" aria-label="Court">${courtOpts(true)}</select><button class="btn">Run report</button></form><div id="rep"></div>`;
  const run = async () => {
    const p = new URLSearchParams(new FormData($('#rf'))); if (!p.get('court_id')) p.delete('court_id'); $('#rep').innerHTML = '<div class="spin">Running report…</div>';
    let r; try { r = await api('admin/reports.php?' + p); } catch (e) { $('#rep').innerHTML = `<div class="card empty">${esc(e.message)}</div>`; return; }
    const csv = s => `<a class="btn ghost sm" href="admin/reports.php?${p}&format=csv&section=${s}">Export CSV</a>`, t = r.totals;
    $('#rep').innerHTML = `<div class="stats">${[['Bookings', t.bookings], ['Revenue', peso(t.revenue)], ['Pending amount', peso(t.pending_amount)], ['Cancelled', t.cancelled], ['No-shows', t.no_shows]].map(([a, b]) => `<div class="stat"><small>${a}</small><b>${b}</b></div>`).join('')}</div>
    <div class="card" style="margin-bottom:24px"><div class="top2"><h2 style="margin:0">${r.type[0].toUpperCase() + r.type.slice(1)} summary</h2>${csv('summary')}</div>${table(['Period', 'Bookings', 'Revenue', 'Pending', 'Cancelled', 'No-shows'], r.rows.map(x => `<tr><td>${x.period}</td><td>${x.bookings}</td><td>${peso(x.revenue)}</td><td>${peso(x.pending_amount)}</td><td>${x.cancelled}</td><td>${x.no_shows}</td></tr>`), 'No bookings in this range.')}</div>
    <div class="two"><section class="card"><div class="top2"><h2 style="margin:0">Court utilization</h2>${csv('utilization')}</div>${table(['Court', 'Booked hrs', 'Available hrs', 'Utilization'], r.utilization.map(u => `<tr><td>${esc(u.court)}</td><td>${u.booked_hours}</td><td>${u.available_hours}</td><td><b>${u.utilization_pct}%</b></td></tr>`), 'No courts.')}</section>
    <section class="card"><div class="top2"><h2 style="margin:0">Cancelled reservations</h2>${csv('cancelled')}</div>${table(['Ref', 'Customer', 'When'], r.cancelled.map(x => `<tr><td>${esc(x.booking_reference)}</td><td>${esc(x.customer)}</td><td>${x.booking_date} ${x.start_time}</td></tr>`), 'None.')}</section>
    <section class="card"><div class="top2"><h2 style="margin:0">No-show records</h2>${csv('noshows')}</div>${table(['Ref', 'Customer', 'When'], r.no_shows.map(x => `<tr><td>${esc(x.booking_reference)}</td><td>${esc(x.customer)}</td><td>${x.booking_date} ${x.start_time}</td></tr>`), 'None.')}</section></div>`;
  };
  $('#rf').onsubmit = e => { e.preventDefault(); run(); }; run();
}

/* ---------- start ---------- */
function start() {
  $('#gate').hidden = true; $('#shell').hidden = false; $('#role').textContent = CB.user.role.toUpperCase();
  $('#menu').onclick = e => { const b = e.target.closest('[data-k]'); if (b) show(b.dataset.k); }; show('dash');
}
(async () => {
  await initSession().catch(e => toast(e.message, true));
  const ok = () => CB.user && CB.user.role !== 'player';
  if (ok()) return start();
  if (CB.user) $('#gate p').textContent = 'Your account does not have staff access.';
  $('#g-login').onclick = () => openAuth('login', { onDone: r => { ok() ? location.reload() : toast('That account does not have staff access.', true); }, stay: true });
})();
