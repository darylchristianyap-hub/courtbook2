/* Player interface: booking flow (single or multi-hour), payment, My Bookings, Profile. */
const S = { date: ymd(new Date()), sel: null, grid: null, booking: null, timer: null, poll: null, tab: 'book', filter: 'upcoming' };
const STEPS = ['Date', 'Court & time', 'Payment', 'Confirmation'];
const setStep = n => { $('#steps').innerHTML = STEPS.map((t, i) => `<div class="step ${i + 1 <= n ? 'on' : ''}"><i>${i + 1}</i>${t}</div>`).join(''); };
const stopTimers = () => { clearInterval(S.timer); clearInterval(S.poll); };
const H = t => +t.split(':')[0], hh = n => String(n).padStart(2, '0') + ':00';

/* ---------- steps 1 & 2: date, court, start and end time ---------- */
function showPick() {
  stopTimers(); S.booking = null; setStep(2);
  const days = Array.from({ length: CB.venue.advance_days + 1 }, (_, i) => { const d = new Date(); d.setDate(d.getDate() + i); return d; });
  $('#b-body').innerHTML = `<div class="cols"><div class="main card"><h2>Pick a court and time</h2>
    <div class="strip" role="group" aria-label="Choose a date">${days.map(d => `<button class="day ${ymd(d) === S.date ? 'on' : ''}" data-date="${ymd(d)}">${d.toLocaleDateString('en-PH', { weekday: 'short' })}<span>${d.getDate()}</span>${d.toLocaleDateString('en-PH', { month: 'short' })}</button>`).join('')}</div>
    <div class="scroll" id="grid"><div class="spin">Loading availability…</div></div>
    <div class="legend"><span><i class="sw-av"></i>Available</span><span><i class="sw-sel"></i>Your selection</span><span><i class="sw-bk"></i>Booked</span><span><i class="sw-hd"></i>Held / awaiting payment</span><span><i class="sw-mt"></i>Maintenance</span></div>
    <div class="hint" style="margin-top:12px">Tip: click a start time, then click a later time on the same court to book several hours in one reservation.</div></div>
    <aside class="card" id="summary"></aside></div>`;
  $('.strip').onclick = e => { const b = e.target.closest('.day'); if (!b) return; S.date = b.dataset.date; S.sel = null; document.querySelectorAll('.day').forEach(x => x.classList.toggle('on', x === b)); loadGrid(); };
  loadGrid(); S.poll = setInterval(() => loadGrid(true), 15000);   // keeps holds/bookings made by others fresh
}
const courtOf = id => S.grid.find(c => c.id === id);
const slotOf = (c, h) => c.slots.find(s => H(s.start) === h);
// last hour (exclusive end) reachable from startH through consecutive available slots, limited by the max booking length
function maxEnd(c, startH) { let h = startH; while (h - startH < CB.venue.max_hours && slotOf(c, h) && slotOf(c, h).status === 'available') h++; return h; }
function rangeValid() { const x = S.sel; if (!x || !x.start) return true; const c = courtOf(x.court); if (!c) return false; return maxEnd(c, H(x.start)) >= H(x.end); }
async function loadGrid(quiet) {
  const day = S.date; let courts;
  try { courts = (await api('api/get_availability.php?date=' + day)).courts; }
  catch (e) { if (!quiet && $('#grid')) $('#grid').innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
  if (!$('#grid') || day !== S.date) return;   // the player moved on (or picked another date) while this was loading: ignore the late answer
  S.grid = courts;
  if (S.sel && !rangeValid()) { if (quiet) toast('Part of your selection was just taken. Please choose again.', true); S.sel = null; }
  drawGrid();
}
function drawGrid() {
  if (!S.grid.length) { $('#grid').innerHTML = '<div class="empty">No courts are open for booking right now.</div>'; return drawSummary(); }
  const n = S.grid[0].slots.length, label = { booked: 'Booked', held: 'Held', maintenance: 'Maint.', past: '–' }, x = S.sel;
  $('#grid').innerHTML = `<div class="grid" style="grid-template-columns:80px repeat(${n},minmax(64px,1fr));min-width:${80 + n * 72}px"><div></div>${S.grid[0].slots.map(s => `<div class="h">${shortTime(s.start)}</div>`).join('')}
    ${S.grid.map(c => `<div class="rn">${esc(c.court_name)}</div>${c.slots.map(s => { const sel = x && x.start && x.court === c.id && H(s.start) >= H(x.start) && H(s.start) < H(x.end);
      return `<button class="slot ${sel ? 'sel' : s.status}" ${s.status === 'available' ? '' : 'disabled'} data-c="${c.id}" data-s="${s.start}" aria-label="${esc(c.court_name)} ${fmtTime(s.start)} ${sel ? 'selected' : s.status}">${sel ? 'Selected' : s.status === 'available' ? peso(s.price) : label[s.status]}</button>`; }).join('')}`).join('')}</div>`;
  $('.grid').onclick = e => {
    const b = e.target.closest('.slot'); if (!b || b.disabled) return; const c = +b.dataset.c, s = b.dataset.s, cur = S.sel;
    if (cur && cur.start && cur.court === c && H(s) >= H(cur.end) && H(s) < maxEnd(courtOf(c), H(cur.start))) cur.end = hh(H(s) + 1);      // extend forward over free hours
    else if (cur && cur.start && cur.court === c && H(s) > H(cur.start) && H(s) < H(cur.end)) cur.end = hh(H(s) + 1);                           // click inside: shorten
    else S.sel = { court: c, start: s, end: hh(H(s) + 1) };                                                                                      // new selection
    drawGrid();
  };
  drawSummary();
}
function drawSummary() {
  const x = S.sel || {}, c = x.court && courtOf(x.court), ready = !!(c && x.start && x.end);
  const starts = c ? c.slots.filter(s => s.status === 'available') : [];
  const ends = ready ? Array.from({ length: maxEnd(c, H(x.start)) - H(x.start) }, (_, i) => hh(H(x.start) + i + 1)) : [];
  let total = 0; if (ready) for (let h = H(x.start); h < H(x.end); h++) total += slotOf(c, h).price;
  const dur = ready ? H(x.end) - H(x.start) : 0;
  $('#summary').innerHTML = `<h3 style="margin-bottom:8px">Your reservation</h3><div class="row"><span>Date</span><b>${fmtDate(S.date)}</b></div>
    <label class="f" for="sc">Court</label><select class="i" id="sc"><option value="">Choose a court</option>${S.grid.filter(k => k.status === 'available').map(k => `<option value="${k.id}" ${x.court === k.id ? 'selected' : ''}>${esc(k.court_name)}</option>`).join('')}</select>
    <label class="f" for="ss">Start time</label><select class="i" id="ss" ${c ? '' : 'disabled'}><option value="">${c ? (starts.length ? 'Choose start' : 'No free times') : 'Choose a court first'}</option>${starts.map(s => `<option value="${s.start}" ${x.start === s.start ? 'selected' : ''}>${fmtTime(s.start)}</option>`).join('')}</select>
    <label class="f" for="se">End time</label><select class="i" id="se" ${ready ? '' : 'disabled'}>${ready ? ends.map(e => `<option value="${e}" ${x.end === e ? 'selected' : ''}>${fmtTime(e)}</option>`).join('') : '<option>Choose start first</option>'}</select>
    <div class="row" style="margin-top:8px"><span>Duration</span><b>${ready ? hrs(dur) : '–'}</b></div>
    <div class="row total"><span>Total</span><b>${ready ? peso(total) : '–'}</b></div>${ready && dur > 1 ? `<div class="hint">${peso(total / dur)} average per hour (peak hours cost more)</div>` : ''}
    <div class="note">Your court is held for ${CB.venue.hold_minutes} minutes once you continue. Free cancellation up to ${CB.venue.free_cancel_hours} hours before.</div>
    <button class="btn" id="go" style="width:100%" ${ready ? '' : 'disabled'}>${CB.user ? 'Continue to payment' : 'Log in to continue'}</button>`;
  $('#sc').onchange = e => { S.sel = e.target.value ? { court: +e.target.value, start: null, end: null } : null; drawGrid(); };
  $('#ss').onchange = e => { S.sel = { court: x.court, start: e.target.value || null, end: e.target.value ? hh(H(e.target.value) + 1) : null }; drawGrid(); };
  $('#se').onchange = e => { S.sel.end = e.target.value; drawGrid(); };
  $('#go').onclick = e => { if (!CB.user) return openAuth('login', { stay: true, onDone: () => { toast('Logged in. Click Continue to hold your court.'); drawSummary(); } }); guarded(e.target, hold); };
}
async function hold() {
  const r = await api('api/create_booking.php', { court_id: S.sel.court, date: S.date, start_time: S.sel.start, end_time: S.sel.end }); S.sel = null;
  showPay(r.booking);
}

/* ---------- step 3: payment (GCash via PayMongo, or pay at the venue) ---------- */
function showPay(b) {
  stopTimers(); S.booking = b; setStep(3); setTab('book', true);
  const owing = b.paid_amount > 0, dep = Math.round(b.total_amount * CB.venue.deposit_percent) / 100, gc = CB.venue.gcash_enabled;
  const open = b.pending_gateway > 0;
  $('#b-body').innerHTML = `<div class="cols"><div class="main card"><h2>${owing ? 'Pay the remaining balance' : 'How would you like to pay?'}</h2>
    ${open ? `<div class="note warn"><b>You have an open GCash payment for this booking.</b><br>Finish it, or cancel it to choose again.<div style="display:flex;gap:10px;margin-top:10px;flex-wrap:wrap"><button class="btn sm" id="resume">Continue to GCash</button><button class="btn ghost sm" id="abandon">Cancel that payment</button></div></div>` : ''}
    <label class="opt ${gc ? '' : 'off'}"><input type="radio" name="pm" value="GCash" ${gc && !open ? 'checked' : ''} ${gc && !open ? '' : 'disabled'}><span><span class="pm-badge"><span class="g">GCash</span> Pay online now</span><br><small>${!gc ? 'GCash is not set up yet. Please pay at the venue.' : CB.venue.gcash_mode === 'qr' ? 'Scan our GCash QR and pay, then enter your reference number. Staff verify it and confirm your booking.' : 'Secure checkout by PayMongo. Your booking is confirmed automatically once GCash confirms the payment.'}</small></span></label>
    <div id="gc-opts" style="margin:0 0 8px 34px">${owing ? '' : `<label class="opt"><input type="radio" name="ptype" value="deposit" checked><span><b>${CB.venue.deposit_percent}% deposit: ${peso(dep)}</b><br><small>Pay the rest at the venue</small></span></label>`}
      <label class="opt"><input type="radio" name="ptype" value="full" ${owing ? 'checked' : ''}><span><b>Pay in full: ${peso(b.balance)}</b></span></label></div>
    <label class="opt"><input type="radio" name="pm" value="Pay at venue" ${gc && !open ? '' : (open ? 'disabled' : 'checked')}><span><b>Pay later at the venue</b><br><small>Your court is confirmed right away. Pay ${peso(b.balance)} when you arrive.</small></span></label>
    ${CB.venue.gcash_sandbox && gc ? '<div class="note warn" id="sbx"><b>GCash sandbox mode.</b> Payments here are tests and move no real money.</div>' : ''}
    <div style="display:flex;gap:10px;margin-top:20px;flex-wrap:wrap"><button class="btn" id="pay" ${open ? 'disabled' : ''}>Continue</button><button class="btn ghost" id="later">${b.booking_status === 'Pending' ? 'Decide later' : 'Back'}</button></div></div>
    <aside class="card"><h3>Booking ${esc(b.booking_reference)}</h3>${summaryRows(b)}${b.hold_seconds_left != null ? '<div class="note warn" id="clock"></div>' : ''}</aside></div>`;
  const sync = () => { const m = document.querySelector('[name=pm]:checked'); const g = m && m.value === 'GCash'; $('#gc-opts').hidden = !g; $('#pay').textContent = g ? 'Pay with GCash' : 'Confirm reservation'; };
  document.querySelectorAll('[name=pm]').forEach(r => r.onchange = sync); sync();
  $('#pay').onclick = e => guarded(e.target, async () => {
    const m = document.querySelector('[name=pm]:checked'); if (!m) return toast('Please choose how you would like to pay.', true);
    const r = await api('api/process_payment.php', { booking_id: b.id, payment_method: m.value, payment_type: (document.querySelector('[name=ptype]:checked') || {}).value || 'full' });
    if (r.outcome === 'qr') return showQr(r.booking, r);
    if (r.outcome === 'redirect') return goToGcash(r.checkout_url);
    toast(r.message); showDone(r.booking, 'pay_at_venue');
  });
  $('#resume')?.addEventListener('click', e => guarded(e.target, async () => { const r = await api('api/process_payment.php', { booking_id: b.id, payment_method: 'GCash', payment_type: 'full' }); goToGcash(r.checkout_url); }));
  $('#abandon')?.addEventListener('click', e => guarded(e.target, async () => { const r = await api('api/payment_status.php', { booking_id: b.id, action: 'abandon' }); toast('GCash payment cancelled.'); showPay(r.booking); }));
  $('#later').onclick = () => { b.booking_status === 'Pending' ? showDone(b, 'hold') : (setTab('mine'), loadMine()); };
  if (b.hold_seconds_left != null) {
    let left = b.hold_seconds_left; const tick = () => { const c = $('#clock'); if (!c) return stopTimers();
      if (left <= 0) { stopTimers(); toast('Your hold expired and the court was released.', true); return showPick(); }
      c.textContent = `Court held for ${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`; left--; };
    tick(); S.timer = setInterval(tick, 1000);
  }
}
function goToGcash(url) {
  if (!/^https?:\/\//i.test(url || '')) return toast('Could not open GCash. Please try again.', true);
  $('#b-body').innerHTML = '<div class="card done" style="max-width:520px;margin:0 auto"><h2>Opening GCash…</h2><p style="color:var(--mute)">You are being taken to the secure payment page. Please do not close this tab.</p></div>';
  location.href = url;
}
const summaryRows = b => `<div class="row"><span>Customer</span><b>${esc(b.customer)}</b></div><div class="row"><span>Court</span><b>${esc(b.court_name)}</b></div><div class="row"><span>Date</span><b>${fmtDate(b.booking_date)}</b></div>
  <div class="row"><span>Time</span><b>${fmtTime(b.start_time)} – ${fmtTime(b.end_time)}</b></div><div class="row"><span>Duration</span><b>${hrs(b.duration_hours)}</b></div><div class="row total"><span>Total</span><b>${peso(b.total_amount)}</b></div>
  <div class="row"><span>Paid</span><b>${peso(b.paid_amount)}</b></div><div class="row"><span>Payment</span>${badge(b.payment_status)}</div><div class="row"><span>Booking</span>${badge(b.booking_status)}</div>`;

/* ---------- GCash by the venue's QR: scan, pay, then report the reference number (staff verify) ---------- */
function startClock(seconds) {
  let left = seconds; const tick = () => { const c = $('#clock'); if (!c) return stopTimers();
    if (left <= 0) { stopTimers(); toast('Your hold expired and the court was released.', true); return showPick(); }
    c.textContent = `Court held for ${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`; left--; };
  tick(); S.timer = setInterval(tick, 1000);
}
function showQr(b, info) {
  stopTimers(); S.booking = b; setStep(3); setTab('book', true);
  $('#b-body').innerHTML = `<div class="cols"><div class="main card"><h2>Pay with GCash</h2><div class="amount-big">${peso(info.amount)}</div><div class="hint" style="text-align:center">Send exactly this amount</div>
    <div class="qr-box"><img src="${esc(info.qr_url)}" alt="The venue's GCash QR code"></div>
    <ol class="qr-steps"><li>Open GCash (or any bank or e-wallet app) and tap <b>Scan QR</b>.</li><li>Scan the code above and enter <b>${peso(info.amount)}</b>.</li><li>Send the payment, then copy the <b>reference number</b> from your receipt.</li><li>Type it below. Staff will verify it and confirm your booking.</li></ol>
    <div class="hint">Transfer fees may apply (charged by your bank or e-wallet, not by us).</div>
    <form id="qrf" novalidate><label class="f" for="qr-ref">GCash reference number</label><input class="i" id="qr-ref" name="reference_no" placeholder="e.g. 5033 123 456789" autocomplete="off"><div class="err" id="e-reference_no"></div>
      <label class="f" for="qr-proof">Receipt screenshot <span style="font-weight:400;color:var(--mute)">(optional, helps us verify faster)</span></label><input class="i" id="qr-proof" type="file" accept="image/jpeg,image/png,image/webp"><div class="err" id="e-proof"></div>
      <div class="err" id="e-form"></div><div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap"><button class="btn" type="submit">I have paid, submit</button><button class="btn ghost" type="button" id="qr-back">Back</button></div></form></div>
    <aside class="card"><h3>Booking ${esc(b.booking_reference)}</h3>${summaryRows(b)}${b.hold_seconds_left != null ? '<div class="note warn" id="clock"></div>' : ''}</aside></div>`;
  $('#qr-back').onclick = () => showPay(b);
  $('#qrf').onsubmit = e => { e.preventDefault(); const ref = $('#qr-ref').value.replace(/[\s-]/g, ''), file = $('#qr-proof').files[0], errs = {};
    if (!/^[A-Za-z0-9]{8,24}$/.test(ref)) errs.reference_no = 'Enter the reference number from your GCash receipt.';
    if (file && (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size > 3 * 1024 * 1024)) errs.proof = 'Use a JPG, PNG or WEBP image under 3 MB.';
    showErrors($('#qrf'), errs); if (Object.keys(errs).length) return;
    const fd = new FormData(); fd.append('booking_id', b.id); fd.append('payment_type', info.payment_type === 'deposit' ? 'deposit' : 'full'); fd.append('reference_no', ref); if (file) fd.append('proof', file);
    guarded($('#qrf button[type=submit]'), async () => { try { const r = await api('api/submit_gcash_payment.php', fd); toast(r.message); showDone(r.booking, 'pending_verification'); } catch (err) { showErrors($('#qrf'), err.fields || {}); throw err; } }); };
  if (b.hold_seconds_left != null) startClock(b.hold_seconds_left);
}

/* ---------- "your court starts soon" banner (also refreshed when the bell receives a reminder) ---------- */
async function showSoonBanner() {
  const box = $('#soon'); if (!box) return;
  if (!CB.user || CB.user.role !== 'player') { box.innerHTML = ''; return; }
  try {
    const r = await api('api/get_bookings.php'), next = r.bookings.filter(b => b.booking_status === 'Confirmed' && b.starts_in_minutes != null && b.starts_in_minutes <= CB.venue.reminder_minutes).sort((a, b) => a.starts_in_minutes - b.starts_in_minutes)[0];
    box.innerHTML = next ? `<div class="soon" role="status">${BELL_SVG}<span>Your court starts in ${next.starts_in_minutes} min: ${esc(next.court_name)}, ${fmtTime(next.start_time)} (${esc(next.booking_reference)})${next.balance > 0 ? ` · remember to pay ${peso(next.balance)}` : ''}</span></div>` : '';
  } catch (e) {}
}
function onReminder() { showSoonBanner(); }

/* ---------- step 4: confirmation / payment result ---------- */
function showDone(b, outcome) {
  stopTimers(); setStep(4);
  const M = {
    paid: ['Payment received. You are booked!', 'GCash confirmed your payment and your court is reserved. See you on the court!'],
    pay_at_venue: ['You are booked!', `Your court is confirmed. Please pay ${peso(b.balance)} at the venue before you play.`],
    pending: ['Still confirming your payment…', 'GCash has not confirmed the payment yet. If you already paid, this can take a minute. Your court stays held meanwhile.'],
    failed: ['The payment did not go through', 'No money was taken for this attempt. Your court is still held for a little while: you can try again or pay at the venue.'],
    expired: ['The payment window closed', 'The GCash payment expired before it was completed. You can try again or pay at the venue if your court is still held.'],
    cancelled: ['Payment cancelled', 'You left the GCash page without paying. Your court is still held for a little while: you can try again or pay at the venue.'],
    pending_verification: ['Payment submitted', 'Thanks! Staff will check your GCash payment and confirm your booking shortly. Your court is held for you meanwhile.'],
    hold: ['Court on hold', 'Your court is held until ' + (b.held_until ? new Date(b.held_until.replace(' ', 'T')).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }) : 'the timer ends') + '. Choose how to pay from My bookings before it expires.']
  }[outcome] || ['Reservation', ''];
  const retry = ['failed', 'expired', 'cancelled', 'pending'].includes(outcome) && ['Pending', 'Confirmed'].includes(b.booking_status);
  const good = ['paid', 'pay_at_venue', 'pending_verification'].includes(outcome), wait = ['pending_verification', 'pending'].includes(outcome);
  $('#b-body').innerHTML = `<div class="card done" style="max-width:560px;margin:0 auto">${good ? `<svg class="check ${wait ? 'wait' : ''}" viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="26"/><path d="M20 33l9 9 16-18"/></svg>` : ''}<h2>${M[0]}</h2><div class="ref">${esc(b.booking_reference)}</div><p style="color:var(--mute);margin:0 0 12px">${M[1]}</p>
    <div style="text-align:left">${summaryRows(b)}</div>
    <div style="display:flex;gap:10px;justify-content:center;margin-top:18px;flex-wrap:wrap">${outcome === 'pending' ? '<button class="btn" id="recheck">Check again</button>' : ''}${retry && outcome !== 'pending' ? '<button class="btn" id="retry">Choose how to pay</button>' : ''}<button class="btn ${retry ? 'ghost' : ''}" id="to-mine">View my bookings</button><button class="btn ghost" id="again">Book another</button></div></div>`;
  $('#to-mine').onclick = () => { setTab('mine'); loadMine(); }; $('#again').onclick = showPick;
  $('#retry')?.addEventListener('click', () => showPay(b));
  $('#recheck')?.addEventListener('click', e => guarded(e.target, async () => { const r = await api('api/payment_status.php?booking_id=' + b.id); showDone(r.booking, r.outcome === 'none' ? 'hold' : r.outcome); }));
}
// Back from GCash: ?pay=return|cancel&b=<booking id>. We never trust the URL: the server asks PayMongo what really happened.
async function handleGcashReturn(kind, id) {
  history.replaceState(null, '', location.pathname); setStep(4);
  if (!CB.user) { $('#b-body').innerHTML = '<div class="card empty">Please log in to see your payment result.<br><br><button class="btn" id="rl">Log in</button></div>'; $('#rl').onclick = () => openAuth('login', { stay: true, onDone: () => handleGcashReturn(kind, id) }); return; }
  $('#b-body').innerHTML = `<div class="card done" style="max-width:520px;margin:0 auto"><h2>${kind === 'return' ? 'Confirming your payment…' : 'Cancelling…'}</h2><p style="color:var(--mute)">Checking with GCash. This only takes a moment.</p></div>`;
  try {
    if (kind === 'cancel') { const r = await api('api/payment_status.php', { booking_id: id, action: 'abandon' }); return showDone(r.booking, r.outcome === 'paid' ? 'paid' : 'cancelled'); }
    let r; for (let i = 0; i < 8; i++) { r = await api('api/payment_status.php?booking_id=' + id); if (r.outcome !== 'pending') break; await new Promise(res => setTimeout(res, 2000)); }
    showDone(r.booking, r.outcome === 'none' ? 'hold' : r.outcome);
  } catch (e) { $('#b-body').innerHTML = `<div class="card empty">${esc(e.message)}<br><br><button class="btn" id="to-mine2">View my bookings</button></div>`; $('#to-mine2').onclick = () => { setTab('mine'); loadMine(); }; }
}

/* ---------- My bookings ---------- */
async function loadMine() {
  const v = $('#v-mine');
  if (!CB.user) { v.innerHTML = '<div class="card empty">Log in to see your bookings.<br><br><button class="btn" id="m-login">Log in</button></div>'; $('#m-login').onclick = () => openAuth('login', { stay: true, onDone: loadMine }); return; }
  v.innerHTML = '<div class="spin">Loading your bookings…</div>';
  let r; try { r = await api('api/get_bookings.php'); } catch (e) { v.innerHTML = `<div class="card empty">${esc(e.message)}</div>`; return; }
  const f = { upcoming: b => ['Pending', 'Confirmed'].includes(b.booking_status), completed: b => b.booking_status === 'Completed', all: () => true }[S.filter];
  const list = r.bookings.filter(f);
  v.innerHTML = `<div class="tabs">${[['upcoming', 'Upcoming'], ['completed', 'Completed'], ['all', 'Booking history']].map(([k, t]) => `<button class="tab ${S.filter === k ? 'on' : ''}" data-f="${k}">${t}</button>`).join('')}</div>
    ${list.length ? list.map(b => `<div class="bk"><div><h3>${esc(b.court_name)} · ${fmtDate(b.booking_date)}</h3><small>${fmtTime(b.start_time)} – ${fmtTime(b.end_time)} (${hrs(b.duration_hours)}) · ${esc(b.booking_reference)}</small><div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">${badge(b.booking_status)}${badge(b.payment_status)}<span class="badge">${peso(b.paid_amount)} of ${peso(b.total_amount)} paid</span>${b.booking_status === 'Confirmed' && b.starts_in_minutes != null && b.starts_in_minutes <= CB.venue.reminder_minutes ? `<span class="badge b-warn">Starts in ${b.starts_in_minutes} min</span>` : ''}</div></div>
      <div class="acts"><button class="btn ghost sm" data-act="view" data-id="${b.id}">Details</button>
      ${['Pending', 'Confirmed'].includes(b.booking_status) && b.balance > 0 ? `<button class="btn sm" data-act="pay" data-id="${b.id}">${b.pending_gateway ? 'Continue payment' : (b.paid_amount > 0 ? 'Pay balance' : (b.pay_at_venue ? 'Pay online' : 'Pay now'))}</button>` : ''}
      ${b.can_cancel ? `<button class="btn danger sm" data-act="cancel" data-id="${b.id}" data-free="${b.free_cancel}">Cancel</button>` : ''}</div></div>`).join('') : `<div class="card empty">${S.filter === 'upcoming' ? 'No upcoming reservations yet.<br><br><button class="btn" id="m-book">Book a court</button>' : 'Nothing here yet.'}</div>`}
    <div class="card" style="margin-top:24px"><h2 style="font-size:18px;margin-bottom:12px">Payment history</h2>${r.payments.length ? `<div class="scroll"><table class="t"><tr><th>Date</th><th>Reference</th><th>Booking</th><th>Method</th><th>Amount</th><th>Status</th></tr>${r.payments.map(p => `<tr><td>${esc(p.created_at.slice(0, 10))}</td><td>${esc(p.transaction_reference)}${p.is_test == 1 ? ' <span class="badge">test</span>' : ''}</td><td>${esc(p.booking_reference)}</td><td>${esc(p.payment_method)}</td><td>${peso(p.amount)}</td><td>${badge(p.payment_status)}</td></tr>`).join('')}</table></div>` : '<div class="empty">No payments yet.</div>'}</div>`;
  $('#m-book')?.addEventListener('click', () => { setTab('book'); showPick(); });
  v.onclick = e => {
    const f2 = e.target.closest('[data-f]'); if (f2) { S.filter = f2.dataset.f; return loadMine(); }
    const b = e.target.closest('[data-act]'); if (!b) return; const id = +b.dataset.id;
    if (b.dataset.act === 'pay') guarded(b, async () => showPay((await api('api/get_booking.php?id=' + id)).booking));
    if (b.dataset.act === 'view') guarded(b, () => viewBooking(id));
    if (b.dataset.act === 'cancel' && confirm(b.dataset.free === 'true' ? 'Cancel this booking? Any payment will be marked for refund.' : 'Cancel this reservation?')) guarded(b, async () => { const x = await api('api/cancel_booking.php', { id }); toast(x.message); loadMine(); });
  };
}
async function viewBooking(id) {
  const r = await api('api/get_booking.php?id=' + id), b = r.booking; const d = document.createElement('dialog');
  d.innerHTML = `<h2>${esc(b.booking_reference)}</h2>${summaryRows(b)}<h3 style="margin:14px 0 4px;font-size:15px">Payments</h3>${r.payments.length ? r.payments.map(p => `<div class="row"><span>${esc(p.transaction_reference)} · ${esc(p.payment_method)}</span><b>${peso(p.amount)} ${badge(p.payment_status)}</b></div>`).join('') : '<div class="row"><span>No payments yet</span></div>'}<div style="margin-top:16px"><button class="btn" autofocus>Close</button></div>`;
  document.body.append(d); d.showModal(); d.querySelector('button').onclick = () => { d.close(); d.remove(); };
}

/* ---------- Profile (details, picture, password, notifications) ---------- */
const PRESETS = ['paddle', 'ball', 'court', 'trophy', 'star', 'bolt', 'leaf', 'smile'];
async function loadProfile() {
  const v = $('#v-profile');
  if (!CB.user) { v.innerHTML = '<div class="card empty">Log in to manage your profile.<br><br><button class="btn" id="p-login">Log in</button></div>'; $('#p-login').onclick = () => openAuth('login', { stay: true, onDone: loadProfile }); return; }
  const u = CB.user; let notes = []; try { notes = (await api('api/notifications.php')).notifications; } catch (e) {}
  v.innerHTML = `<div class="cols"><div class="main"><div class="card" style="margin-bottom:24px"><h2>Profile picture</h2>
      <div class="prof-top"><img class="avatar lg" id="av-big" src="${esc(u.avatar_url)}" alt="Your profile picture"><div><div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn sm" id="av-up" type="button">Upload a photo</button><button class="btn ghost sm" id="av-rm" type="button" ${u.has_avatar ? '' : 'disabled'}>Remove picture</button></div>
      <div class="hint">JPG, PNG or WEBP, up to 2 MB.</div><input type="file" id="av-file" accept="image/jpeg,image/png,image/webp" hidden></div></div>
      <div style="font-weight:600;font-size:14px;margin-top:8px">Or pick an avatar</div><div class="av-grid" id="av-grid">${PRESETS.map(p => `<button type="button" data-p="${p}" class="${u.avatar_url.endsWith('/' + p + '.svg') ? 'on' : ''}" aria-label="${p} avatar"><img src="assets/avatars/${p}.svg" alt=""></button>`).join('')}</div></div>
    <form class="card" id="pf" novalidate><h2>Your details</h2><label class="f" for="pn">Full name</label><input class="i" id="pn" name="full_name" placeholder="Juan Dela Cruz" value="${esc(u.full_name)}"><div class="err" id="e-full_name"></div>
    <label class="f">Email</label><input class="i" value="${esc(u.email)}" disabled><label class="f" for="pp">Mobile number</label><input class="i" id="pp" name="phone_number" placeholder="09XX XXX XXXX" value="${esc(u.phone_number || '')}"><div class="err" id="e-phone_number"></div>
    <label class="opt" style="margin-top:12px"><input type="checkbox" id="sms" ${u.sms_opt_in ? 'checked' : ''}><span><b>Text me a reminder before my booking</b><br><small>We send one SMS about ${CB.venue.reminder_minutes} minutes before your court starts. Needs a Philippine mobile number.</small></span></label><div class="err" id="e-sms_opt_in"></div>
    <h3 style="margin-top:22px;font-size:16px">Change password (optional)</h3>${pwField('cp', 'current_password', 'Current password', 'Enter your current password', 'current-password')}${pwField('np', 'new_password', 'New password', 'Enter your new password', 'new-password')}
    <button class="btn" style="margin-top:18px">Save changes</button></form></div>
    <aside class="card"><h2 style="font-size:18px">Notifications</h2>${notes.length ? notes.map(n => `<div class="row" style="display:block;border-top:1px solid var(--line)"><b>${esc(n.title)}</b><br><span>${esc(n.message)}</span></div>`).join('') : '<div class="empty">Nothing yet.</div>'}</aside></div>`;
  const apply = r => { CB.user = r.user; renderNav(); loadProfile(); };
  $('#av-up').onclick = () => $('#av-file').click();
  $('#av-file').onchange = e => { const f = e.target.files[0]; if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) return toast('Please choose a JPG, PNG or WEBP image.', true);
    if (f.size > 2 * 1024 * 1024) return toast('That picture is too large. The limit is 2 MB.', true);
    const fd = new FormData(); fd.append('action', 'upload'); fd.append('photo', f); guarded($('#av-up'), async () => { const r = await api('api/avatar.php', fd); toast(r.message); apply(r); }); };
  $('#av-rm').onclick = e => guarded(e.target, async () => { const r = await api('api/avatar.php', { action: 'remove' }); toast(r.message); apply(r); });
  $('#av-grid').onclick = e => { const b = e.target.closest('[data-p]'); if (b) guarded(b, async () => { const r = await api('api/avatar.php', { action: 'preset', name: b.dataset.p }); toast(r.message); apply(r); }); };
  $('#pf').onsubmit = e => { e.preventDefault(); const data = Object.fromEntries(new FormData(e.target)), errs = {};
    if ((data.full_name || '').trim().length < 2) errs.full_name = 'Please enter your full name.';
    if (data.phone_number.trim() && !normPhone(data.phone_number)) errs.phone_number = 'Enter a Philippine mobile number, like 09XX XXX XXXX.';
    data.sms_opt_in = $('#sms').checked; if (data.sms_opt_in && !data.phone_number.trim()) errs.sms_opt_in = 'Add your mobile number to get SMS reminders.';
    if (data.new_password) { const p = pwProblem(data.new_password); if (p) errs.new_password = p; if (!data.current_password) errs.current_password = 'Enter your current password to change it.'; }
    showErrors($('#pf'), errs); if (Object.keys(errs).length) return;
    guarded($('button:not([data-eye])', e.target), async () => { const r = await api('api/profile.php', data); CB.user = r.user; renderNav(); toast(r.message); $('#cp').value = $('#np').value = ''; }); };
  if (notes.some(n => !n.is_read)) api('api/notifications.php', {}).catch(() => {});
}

/* ---------- tabs & start ---------- */
function setTab(t, keep) {
  S.tab = t; document.querySelectorAll('.tab[data-tab]').forEach(b => b.classList.toggle('on', b.dataset.tab === t));
  $('#v-book').hidden = t !== 'book'; $('#v-mine').hidden = t !== 'mine'; $('#v-profile').hidden = t !== 'profile';
  if (t !== 'book') stopTimers(); if (keep) return; if (history.replaceState) history.replaceState(null, '', t === 'book' ? location.pathname : '#' + t);
}
document.querySelectorAll('.tab[data-tab]').forEach(b => b.onclick = () => { const t = b.dataset.tab; setTab(t); t === 'book' ? showPick() : t === 'mine' ? loadMine() : loadProfile(); });
(async () => {
  try { await initSession(); } catch (e) { $('#b-body').innerHTML = `<div class="card empty">${esc(e.message)}</div>`; return; }
  showSoonBanner(); setInterval(showSoonBanner, 60000);
  const q = new URLSearchParams(location.search), h = location.hash.slice(1);
  if (q.get('pay') && q.get('b')) return handleGcashReturn(q.get('pay') === 'cancel' ? 'cancel' : 'return', +q.get('b'));
  if (h === 'mine') { setTab('mine'); loadMine(); } else if (h === 'profile') { setTab('profile'); loadProfile(); } else showPick();
})();
