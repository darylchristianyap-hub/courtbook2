#!/usr/bin/env python3
"""v3 tests: 'starting soon' reminders (in-app + SMS), forgot password, manual GCash QR payments, admin GCash settings.
Needs: app + scratch DB + tests/mock_paymongo.py (also fakes Semaphore SMS) + tests/mock_smtp.py.
Usage: python3 tests/api_test_v3.py http://127.0.0.1:8099 "mysql -uroot" mock=http://127.0.0.1:8098 mails=/tmp/mails root=/path/to/courtbook"""
import sys, json, re, os, glob, struct, zlib, uuid, subprocess, urllib.request, urllib.error, http.cookiejar, datetime as dt
from zoneinfo import ZoneInfo
BASE = sys.argv[1].rstrip('/'); SQLCMD = sys.argv[2].split(); OPT = dict(a.split('=', 1) for a in sys.argv[3:])
MOCK = OPT.get('mock', 'http://127.0.0.1:8098'); MAILS = OPT.get('mails', '/tmp/mails'); ROOT = OPT.get('root', '')
def sql(q): return subprocess.run(SQLCMD + ['-N', '-B', '-e', q], capture_output=True, text=True).stdout.strip()
class C:
    def __init__(s, host=None):
        s.jar = http.cookiejar.CookieJar(); s.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(s.jar)); s.host = host; s.refresh()
    def _do(s, rq, text=False):
        if s.host: rq.add_header('Host', s.host)
        try: r = s.op.open(rq); code, b, ct = r.status, r.read(), r.headers.get('Content-Type', '')
        except urllib.error.HTTPError as e: code, b, ct = e.code, e.read(), e.headers.get('Content-Type', '')
        if text: return code, b, ct
        try: return code, json.loads(b)
        except Exception: return code, {'_raw': b[:200]}
    def raw(s, path, data=None, text=False):
        h = {'Content-Type': 'application/json'}
        if data is not None and s.csrf: h['X-CSRF-Token'] = s.csrf
        return s._do(urllib.request.Request(BASE + '/' + path, data=json.dumps(data).encode() if data is not None else None, headers=h), text)
    def upload(s, path, fields, fname, content, ctype, field='proof'):
        bd = uuid.uuid4().hex; parts = b''
        for k, v in fields.items(): parts += f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
        if content is not None: parts += f'--{bd}\r\nContent-Disposition: form-data; name="{field}"; filename="{fname}"\r\nContent-Type: {ctype}\r\n\r\n'.encode() + content + b'\r\n'
        parts += f'--{bd}--\r\n'.encode()
        return s._do(urllib.request.Request(BASE + '/' + path, data=parts, headers={'Content-Type': f'multipart/form-data; boundary={bd}', 'X-CSRF-Token': s.csrf}))
    def refresh(s): s.csrf = s.raw('api/me.php')[1]['csrf']
    def get(s, p): return s.raw(p)
    def post(s, p, d): return s.raw(p, d)
    def login(s, e, pw): c, r = s.post('api/login.php', {'email': e, 'password': pw}); s.refresh(); return c, r
def mock(path, body=None, method='POST'):
    return json.loads(urllib.request.urlopen(urllib.request.Request(MOCK + path, data=None if method == 'GET' else json.dumps(body or {}).encode(), method=method)).read())
def png(w=64, h=64, color=(40, 160, 100)):
    raw = b''.join(b'\x00' + bytes(color) * w for _ in range(h)); ch = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + ch(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + ch(b'IDAT', zlib.compress(raw)) + ch(b'IEND', b'')
fails = 0
def check(name, cond, info=''):
    global fails; print(('PASS ' if cond else 'FAIL ') + name + ('' if cond else '  -> ' + str(info)[:300])); fails += 0 if cond else 1
NOW = lambda: dt.datetime.now(ZoneInfo('Asia/Manila')).replace(tzinfo=None)
D = lambda n: (dt.date.today() + dt.timedelta(days=n)).isoformat()
def near(bid, minutes):   # move a booking so it starts `minutes` from now (venue time), to exercise the reminder window
    t = NOW() + dt.timedelta(minutes=minutes); e = t + dt.timedelta(hours=1)
    sql(f"update courtbook_db.bookings set booking_date='{t:%Y-%m-%d}', start_time='{t:%H:%M:%S}', end_time='{e:%H:%M:%S}', soon_reminder_sent=0 where id={bid}")
def mails(): return sorted(glob.glob(MAILS + '/*.eml'))
def mail_text(path):
    raw = open(path).read(); head, data = raw.split('\n\n', 1); hdr, body = data.split('\n\n', 1)
    import base64; return head, base64.b64decode(''.join(body.split())).decode()
def mails_to(addr): return [mail_text(p) for p in mails() if addr in open(p).read().split('\n\n', 1)[0]]
tag = NOW().strftime('%H%M%S'); admin, staff = C(), C(); admin.login('admin@courtbook.test', 'Admin123!'); staff.login('staff@courtbook.test', 'Staff123!')
def new_player(name, phone='0917 555 1234', email=None):
    c = C(); email = email or f'{name.lower()}{tag}@t.dev'; r = c.post('api/register.php', {'full_name': name, 'email': email, 'phone_number': phone, 'password': 'Passw0rdX', 'confirm_password': 'Passw0rdX'}); c.refresh(); c.email = email; c.uid = r[1]['user']['id']; return c
def pay_later_booking(c, court, date, hh, end=None):
    b = c.post('api/create_booking.php', {'court_id': court, 'date': date, 'start_time': hh, **({'end_time': end} if end else {})})[1]['booking']
    return c.post('api/process_payment.php', {'booking_id': b['id'], 'payment_method': 'Pay at venue'})[1]['booking']
mock('/_test/sms_reset')
print('--- reminders: "your court starts soon" (in-app + SMS)')
P = new_player('Remy', '0917 555 1234'); Q = new_player('Quinn', '0917 555 9999')
b1 = pay_later_booking(P, 1, D(2), '09:00'); near(b1['id'], 40)
c, r = P.get('api/notifications.php'); rem = [n for n in r['notifications'] if n['title'] == 'Court starting soon']
check('R1 booking starting in 40 min -> in-app notification created (with court, time and reference)', c == 200 and len(rem) == 1 and 'Court 1' in rem[0]['message'] and b1['booking_reference'] in rem[0]['message'] and 'starts in' in rem[0]['message'], r)
check('R1b unread count badge value', r['unread'] >= 1)
sent = mock('/_test/sms', method='GET')['sent']; sms = [m for m in sent if m['number'] == '09175551234']
check('R2 SMS sent through Semaphore to the player\'s mobile (message names court + ref)', len(sms) == 1 and 'Court 1' in sms[0]['message'] and b1['booking_reference'] in sms[0]['message'] and len(sms[0]['message']) <= 160, sent)
check('R2b SMS logged as sent in the database', sql(f"select concat(status,'|',provider) from courtbook_db.sms_log where booking_id={b1['id']}") == 'sent|semaphore')
P.get('api/notifications.php'); P.get('api/notifications.php'); c, r = P.get('api/notifications.php')
check('R3 never reminded twice (in-app or SMS)', len([n for n in r['notifications'] if n['title'] == 'Court starting soon']) == 1 and len([m for m in mock('/_test/sms', method='GET')['sent'] if m['number'] == '09175551234']) == 1)
c, r = P.get(f'api/get_booking.php?id={b1["id"]}'); check('R4 booking JSON exposes minutes until start', 35 <= (r['booking']['starts_in_minutes'] or 0) <= 41, r['booking'].get('starts_in_minutes'))
c, r = Q.get('api/notifications.php'); check('R5 another player does not see my reminder', not any(n['title'] == 'Court starting soon' for n in r['notifications']))
c, r = P.post('api/notifications.php', {}); c2, r2 = P.get('api/notifications.php'); check('R6 "mark all read" clears the unread badge', c == 200 and r2['unread'] == 0, r2)
# who must NOT be reminded
hold = P.post('api/create_booking.php', {'court_id': 2, 'date': D(2), 'start_time': '10:00'})[1]['booking']; near(hold['id'], 30)
canc = pay_later_booking(P, 2, D(2), '12:00'); P.post('api/cancel_booking.php', {'id': canc['id']}); near(canc['id'], 30)
far = pay_later_booking(P, 3, D(3), '09:00'); near(far['id'], 300)
before = len(mock('/_test/sms', method='GET')['sent']); c, r = P.get('api/notifications.php')
sql("update courtbook_db.settings set setting_value='2000-01-01 00:00:00' where setting_key='reminders_last_run'"); c, r = P.get('api/notifications.php')
check('R7 unpaid HOLD, CANCELLED and far-future (5h) bookings get no reminder', not any(n['title'] == 'Court starting soon' and n['id'] not in [x['id'] for x in rem] for n in r['notifications']) and len(mock('/_test/sms', method='GET')['sent']) == before, r['notifications'][:3])
# opt-out / no phone / provider failure
sql("update courtbook_db.settings set setting_value='2000-01-01 00:00:00' where setting_key='reminders_last_run'")
check('R8 SMS opt-in can be switched off in the profile', Q.post('api/profile.php', {'full_name': 'Quinn', 'phone_number': '0917 555 9999', 'sms_opt_in': False})[1]['user']['sms_opt_in'] is False)
b2 = pay_later_booking(Q, 3, D(2), '14:00'); near(b2['id'], 35); n0 = len(mock('/_test/sms', method='GET')['sent'])
c, r = Q.get('api/notifications.php'); check('R8b opted-out player: in-app reminder yes, SMS no', any(n['title'] == 'Court starting soon' for n in r['notifications']) and len(mock('/_test/sms', method='GET')['sent']) == n0)
NP = new_player('Nophone', phone=''); check('R9 turning on SMS without a mobile number is refused', NP.post('api/profile.php', {'full_name': 'Nophone', 'phone_number': '', 'sms_opt_in': True})[0] == 422)
b3 = pay_later_booking(NP, 4, D(2), '08:00'); near(b3['id'], 20); sql("update courtbook_db.settings set setting_value='2000-01-01 00:00:00' where setting_key='reminders_last_run'"); n0 = len(mock('/_test/sms', method='GET')['sent'])
c, r = NP.get('api/notifications.php'); check('R9b player without a phone still gets the in-app reminder, no SMS attempt', any(n['title'] == 'Court starting soon' for n in r['notifications']) and len(mock('/_test/sms', method='GET')['sent']) == n0)
mock('/_test/sms_fail', {'on': True}); F = new_player('Faye', '0917 555 4321'); b4 = pay_later_booking(F, 1, D(2), '15:00'); near(b4['id'], 25); sql("update courtbook_db.settings set setting_value='2000-01-01 00:00:00' where setting_key='reminders_last_run'")
c, r = F.get('api/notifications.php'); mock('/_test/sms_fail', {'on': False})
check('R10 SMS provider down: page still works, in-app reminder created, failure recorded', c == 200 and any(n['title'] == 'Court starting soon' for n in r['notifications']) and sql(f"select status from courtbook_db.sms_log where booking_id={b4['id']}") == 'failed')
b5 = pay_later_booking(P, 4, D(3), '10:00'); near(b5['id'], 15)
env = dict(os.environ, CB_DB_HOST='127.0.0.1', CB_DB_PORT='3307', CB_SMS_PROVIDER='semaphore', CB_SEMAPHORE_KEY='testsemaphorekey123', CB_SEMAPHORE_BASE=MOCK + '/api/v4')
if ROOT: out = subprocess.run(['php', ROOT + '/cron/expire_bookings.php'], capture_output=True, text=True, env=env).stdout; check('R11 scheduled task also sends due reminders', 'soon_reminders=1' in out and 'sms=1' in out, out)
c, r = staff.get('admin/manage_notifications.php'); check('R12 admin/staff can review SMS delivery (status, number, message); mail log is admin-only', c == 200 and any(x['status'] == 'sent' for x in r['sms']) and r['mail'] is None and admin.get('admin/manage_notifications.php')[1]['mail'] is not None)
check('R13 reminder window is an admin setting (5-720 min)', admin.post('admin/manage_pricing.php', {'action': 'save_settings', 'reminder_minutes': 90})[0] == 200 and admin.post('admin/manage_pricing.php', {'action': 'save_settings', 'reminder_minutes': 2})[0] == 422)
admin.post('admin/manage_pricing.php', {'action': 'save_settings', 'reminder_minutes': 60})

print('--- forgot password')
U = new_player('Forget', '0917 555 7777'); n_before = len(mails())
c, r = C().post('api/forgot_password.php', {'email': U.email}); g1 = r
check('F1 request for a registered email: generic confirmation', c == 200 and "we've sent a link" in r['message'], r)
m = mails_to(U.email); link = re.search(r'(https?://\S+/reset-password\.html\?token=[a-f0-9]{64})', m[-1][1]) if m else None
check('F1b email delivered over SMTP (authenticated) with a 64-hex single-use link on the configured site', len(m) == 1 and link and link.group(1).startswith(BASE + '/reset-password.html?token='), m[-1][1][:200] if m else 'no mail')
tok = link.group(1).split('token=')[1]
check('F1c token is stored only as a hash', sql(f"select count(*) from courtbook_db.password_resets where token_hash='{tok}'") == '0' and sql("select count(*) from courtbook_db.password_resets") != '0')
c, r = C().post('api/forgot_password.php', {'email': f'nobody{tag}@t.dev'}); check('F2 unknown email: identical response, no mail (no account enumeration)', c == 200 and r['message'] == g1['message'] and len(mails()) == n_before + 1, r)
check('F3 malformed email rejected', C().post('api/forgot_password.php', {'email': 'not-an-email'})[0] == 422)
chk = C(); check('F4 link check: valid token accepted, junk token refused', chk.get('api/reset_password.php?token=' + tok)[1].get('valid') is True and chk.get('api/reset_password.php?token=' + 'a' * 64)[0] == 410 and chk.get('api/reset_password.php?token=abc')[0] == 410)
sess = C(); sess.login(U.email, 'Passw0rdX'); check('F5 (setup) user signed in on another device', sess.get('api/me.php')[1]['user'] is not None)
rp = C(); check('F6 weak password and mismatch refused', rp.post('api/reset_password.php', {'token': tok, 'password': 'weak', 'confirm_password': 'weak'})[0] == 422 and rp.post('api/reset_password.php', {'token': tok, 'password': 'NewPassw0rd1', 'confirm_password': 'Different1'})[0] == 422)
import time; time.sleep(1.2)
c, r = rp.post('api/reset_password.php', {'token': tok, 'password': 'NewPassw0rd1', 'confirm_password': 'NewPassw0rd1'}); check('F7 reset with a valid link works', c == 200, r)
check('F7b old password no longer works; new one does', C().login(U.email, 'Passw0rdX')[0] == 401 and C().login(U.email, 'NewPassw0rd1')[0] == 200)
check('F7c the link cannot be used twice', rp.post('api/reset_password.php', {'token': tok, 'password': 'Another1Pass', 'confirm_password': 'Another1Pass'})[0] == 410)
r_me = sess.get('api/me.php')[1]; sess.csrf = r_me.get('csrf')
check('F7d other signed-in sessions are signed out after a reset (and get a fresh security token so they can log in again)', r_me['user'] is None and bool(r_me.get('csrf')) and sess.login(U.email, 'NewPassw0rd1')[0] == 200)
check('F7e "password changed" confirmation emailed', any('was changed' in x[1] or 'was just changed' in x[1] for x in mails_to(U.email)))
SS = new_player('Samesec', '0917 555 6666'); s_old = C(); s_old.login(SS.email, 'Passw0rdX'); C().post('api/forgot_password.php', {'email': SS.email}); tk = re.search(r'token=([a-f0-9]{64})', mails_to(SS.email)[-1][1]).group(1)
C().post('api/reset_password.php', {'token': tk, 'password': 'NewPassw0rd1', 'confirm_password': 'NewPassw0rd1'})   # no delay: login and reset can share a clock second
check('F7f a session started in the SAME SECOND as a reset is still signed out (version counter, not timestamps)', s_old.get('api/me.php')[1]['user'] is None)
s_chg = C(); s_chg.login(SS.email, 'NewPassw0rd1'); s_dev = C(); s_dev.login(SS.email, 'NewPassw0rd1'); s_chg.post('api/profile.php', {'full_name': 'Samesec', 'phone_number': '', 'current_password': 'NewPassw0rd1', 'new_password': 'Third1Passw0rd'})
check('F7g changing the password in the profile keeps THIS device signed in but signs out others', s_chg.get('api/me.php')[1]['user'] is not None and s_dev.get('api/me.php')[1]['user'] is None)
c, r = U.post('api/forgot_password.php', {'email': U.email}); t2 = re.search(r'token=([a-f0-9]{64})', mails_to(U.email)[-1][1]).group(1); c, r = U.post('api/forgot_password.php', {'email': U.email}); t3 = re.search(r'token=([a-f0-9]{64})', mails_to(U.email)[-1][1]).group(1)
check('F8 a newer link invalidates the older one', C().get('api/reset_password.php?token=' + t2)[0] == 410 and C().get('api/reset_password.php?token=' + t3)[0] == 200 and t2 != t3)
sql(f"update courtbook_db.password_resets set expires_at = now() - interval 1 minute where used_at is null"); check('F9 expired link is refused', C().get('api/reset_password.php?token=' + t3)[0] == 410)
n_mail = len(mails_to(U.email)); U.post('api/forgot_password.php', {'email': U.email}); c, r = U.post('api/forgot_password.php', {'email': U.email})
check('F10 at most 3 reset emails per hour per account: the 4th and 5th requests send nothing but get the same answer', c == 200 and len(mails_to(U.email)) == n_mail, (n_mail, len(mails_to(U.email))))
pois = C(host='evil.example.com'); V = new_player('Victim', '0917 555 8888'); pois.post('api/forgot_password.php', {'email': V.email}); mv = mails_to(V.email)
check('F11 forged Host header cannot poison the reset link', mv and 'evil.example.com' not in mv[-1][1] and BASE in mv[-1][1], mv[-1][1][:200] if mv else 'no mail')
R = new_player('Rejected', email=f'reject{tag}@t.dev'); c, r = C().post('api/forgot_password.php', {'email': R.email})
check('F12 mail server failure is hidden from the visitor (same generic answer) but logged', c == 200 and "we've sent a link" in r['message'] and sql(f"select status from courtbook_db.mail_log where to_email='{R.email}' order by id desc limit 1") == 'failed')
check('F13 SMTP mode does not store email bodies (no stored reset links)', sql("select count(*) from courtbook_db.mail_log where mode='smtp' and body is not null") == '0')
codes = [C().post('api/forgot_password.php', {'email': f'x{i}{tag}@t.dev'})[0] for i in range(15)]; check('F14 per-IP flood protection (429 after repeated requests)', 429 in codes, codes)
check('F15 login screen unaffected: wrong password still 401', C().login(f'alice{tag}@t.dev', 'zzz')[0] == 401)

print('--- GCash by venue QR (manual, staff-verified)')
check('Q0 admin can switch GCash to QR mode; staff cannot', staff.post('admin/manage_gcash.php', {'action': 'set_mode', 'mode': 'qr'})[0] == 403 and admin.post('admin/manage_gcash.php', {'action': 'set_mode', 'mode': 'qr'})[0] == 200)
G = new_player('Gina', '0917 555 2222'); H = new_player('Hank', '0917 555 3333')
check('Q0b venue info exposes QR mode + QR image', G.get('api/me.php')[1]['venue']['gcash_mode'] == 'qr' and G.get('api/me.php')[1]['venue']['gcash_qr_url'] == 'assets/images/gcash-qr.png')
qb = G.post('api/create_booking.php', {'court_id': 1, 'date': D(5), 'start_time': '17:00', 'end_time': '19:00'})[1]['booking']
c, r = G.post('api/process_payment.php', {'booking_id': qb['id'], 'payment_method': 'GCash', 'payment_type': 'deposit'})
check('Q1 choosing GCash returns the QR + exact amount (30% of ₱700 = ₱210); no payment recorded yet', c == 200 and r['outcome'] == 'qr' and r['amount'] == 210 and r['qr_url'].endswith('gcash-qr.png') and sql(f"select count(*) from courtbook_db.payments where booking_id={qb['id']}") == '0', r)
check('Q1b court hold extended to the GCash window while they pay', (r['booking']['hold_seconds_left'] or 0) > 900, r['booking'])
c, r = G.upload('api/submit_gcash_payment.php', {'booking_id': qb['id'], 'payment_type': 'deposit', 'reference_no': '12'}, 'r.png', png(), 'image/png'); check('Q2 missing/short reference number refused', c == 422, r)
c, r = G.upload('api/submit_gcash_payment.php', {'booking_id': qb['id'], 'payment_type': 'deposit', 'reference_no': '5033 123 456789'}, 'receipt.png', png(300, 500), 'image/png')
check('Q3 reference + receipt screenshot submitted -> Pending verification (NOT paid, NOT confirmed)', c == 200 and r['outcome'] == 'pending_verification' and r['booking']['booking_status'] == 'Pending' and r['booking']['payment_status'] == 'Pending', r)
row = sql(f"select concat(payment_method,'|',payment_status,'|',reference_no,'|',amount,'|',(proof_image is not null),'|',ifnull(gateway,'manual')) from courtbook_db.payments where booking_id={qb['id']}"); check('Q3b stored: method GCash (QR), Pending, normalised reference, amount, receipt, manual', row == 'GCash (QR)|Pending|5033123456789|210.00|1|manual', row)
pid = sql(f"select id from courtbook_db.payments where booking_id={qb['id']}")
check('Q3c a second submission while one is pending is refused', G.upload('api/submit_gcash_payment.php', {'booking_id': qb['id'], 'payment_type': 'full', 'reference_no': '99999999999'}, 'r.png', png(), 'image/png')[0] == 409)
pl = staff.get('admin/manage_payments.php')[1]['payments']; mine = [p for p in pl if str(p['id']) == pid]
check('Q4 staff see it in Payments with reference + receipt flag', mine and mine[0]['reference_no'] == '5033123456789' and int(mine[0]['has_proof']) == 1 and mine[0]['gateway'] is None, mine)
cs, bs, ct = staff.raw('api/payment_proof.php?id=' + pid, text=True); co, bo, cto = G.raw('api/payment_proof.php?id=' + pid, text=True)
check('Q4b receipt image viewable by staff and by its owner', cs == 200 and bs[:4] == b'\x89PNG' and co == 200 and 'image/png' in cto)
check('Q4c receipt hidden from other players and anonymous visitors', H.raw('api/payment_proof.php?id=' + pid, text=True)[0] == 404 and C().raw('api/payment_proof.php?id=' + pid, text=True)[0] == 401)
qb2 = H.post('api/create_booking.php', {'court_id': 2, 'date': D(5), 'start_time': '17:00'})[1]['booking']
c, r = H.upload('api/submit_gcash_payment.php', {'booking_id': qb2['id'], 'payment_type': 'full', 'reference_no': '5033-123-456789'}, 'x.png', None, '')
check('Q5 the same GCash reference cannot be reused on another booking', c == 409, r)
check('Q5b a player cannot submit a payment for someone else\'s booking', H.upload('api/submit_gcash_payment.php', {'booking_id': qb['id'], 'payment_type': 'full', 'reference_no': 'ABCDEFGH1234'}, 'x.png', None, '')[0] == 404)
check('Q6 player cannot verify own payment', G.post('api/verify_payment.php', {'payment_id': pid, 'decision': 'verify'})[0] == 403)
c, r = staff.post('api/verify_payment.php', {'payment_id': pid, 'decision': 'verify'}); check('Q7 staff Verify -> booking Confirmed, payment Partially Paid (balance ₱490)', c == 200 and r['booking']['booking_status'] == 'Confirmed' and r['booking']['payment_status'] == 'Partially Paid' and r['booking']['balance'] == 490, r)
check('Q7b cannot verify twice', staff.post('api/verify_payment.php', {'payment_id': pid, 'decision': 'verify'})[0] == 409)
c, r = G.post('api/process_payment.php', {'booking_id': qb['id'], 'payment_method': 'GCash', 'payment_type': 'full'}); check('Q8 balance payment: QR shows the remaining ₱490', r.get('outcome') == 'qr' and r['amount'] == 490, r)
G.upload('api/submit_gcash_payment.php', {'booking_id': qb['id'], 'payment_type': 'full', 'reference_no': 'GC20260101BAL01'}, 'x.png', None, ''); pid2 = sql(f"select id from courtbook_db.payments where booking_id={qb['id']} and payment_status='Pending'")
c, r = staff.post('api/verify_payment.php', {'payment_id': pid2, 'decision': 'verify'}); check('Q8b verified -> fully Paid', r['booking']['payment_status'] == 'Paid' and r['booking']['balance'] == 0, r)
c, r = H.post('api/process_payment.php', {'booking_id': qb2['id'], 'payment_method': 'GCash', 'payment_type': 'full'}); H.upload('api/submit_gcash_payment.php', {'booking_id': qb2['id'], 'payment_type': 'full', 'reference_no': 'WRONGREF123456'}, 'x.png', None, ''); pid3 = sql(f"select id from courtbook_db.payments where booking_id={qb2['id']}")
c, r = staff.post('api/verify_payment.php', {'payment_id': pid3, 'decision': 'reject'}); check('Q9 staff Reject: booking stays unconfirmed', c == 200 and r['booking']['booking_status'] == 'Pending' and r['booking']['payment_status'] == 'Unpaid', r)
c, r = H.upload('api/submit_gcash_payment.php', {'booking_id': qb2['id'], 'payment_type': 'full', 'reference_no': 'WRONGREF123456'}, 'x.png', None, ''); check('Q9b after rejection the same reference may be corrected/resubmitted', c == 200, r)
c, r = H.upload('api/submit_gcash_payment.php', {'booking_id': qb2['id'], 'payment_type': 'full', 'reference_no': 'ZZZZ99998888'}, 'x.php', b'<?php echo 1; ?>', 'image/png'); check('Q10 non-image receipt refused (while another payment is pending, 409 or 422)', c in (409, 422), r)
qb3 = G.post('api/create_booking.php', {'court_id': 3, 'date': D(6), 'start_time': '09:00'})[1]['booking']; G.post('api/process_payment.php', {'booking_id': qb3['id'], 'payment_method': 'GCash', 'payment_type': 'full'})
c, r = G.upload('api/submit_gcash_payment.php', {'booking_id': qb3['id'], 'payment_type': 'full', 'reference_no': 'EVIL12345678'}, 'x.png', b'<?php system($_GET[1]); ?>', 'image/png'); check('Q10b PHP disguised as a receipt refused', c == 422, r)
c, r = G.upload('api/submit_gcash_payment.php', {'booking_id': qb3['id'], 'payment_type': 'full', 'reference_no': 'BIG123456789'}, 'x.png', png() + b'\0' * (4 * 1024 * 1024), 'image/png'); check('Q10c receipt over 3 MB refused', c in (413, 400), (c, r))
c, r = G.upload('api/submit_gcash_payment.php', {'booking_id': qb3['id'], 'payment_type': 'full', 'reference_no': 'NOPROOF123456'}, 'x', None, ''); check('Q11 receipt is optional: reference alone is accepted', c == 200 and r['outcome'] == 'pending_verification', r)
check('Q12 once a QR payment is submitted the court stays held for the staff-verification window (24h), not the 10-minute timer', (G.get(f'api/get_booking.php?id={qb3["id"]}')[1]['booking']['hold_seconds_left'] or 0) > 20 * 3600)
print('--- admin: GCash QR settings')
c, r = staff.get('admin/manage_gcash.php'); check('Q13 staff can see GCash settings but not edit', c == 200 and r['mode'] == 'qr' and r['can_edit'] is False and staff.upload('admin/manage_gcash.php', {'action': 'upload_qr'}, 'q.png', png(), 'image/png', field='photo')[0] == 403)
c, r = admin.upload('admin/manage_gcash.php', {'action': 'upload_qr'}, 'new.png', png(200, 260), 'image/png', field='photo'); newqr = r.get('qr_url', '')
check('Q14 admin uploads a replacement QR; players now see it', c == 200 and newqr.startswith('uploads/qr/gq_') and G.get('api/me.php')[1]['venue']['gcash_qr_url'] == newqr, r)
c, r = admin.upload('admin/manage_gcash.php', {'action': 'upload_qr'}, 'evil.png', b'<?php evil(); ?>', 'image/png', field='photo'); check('Q14b non-image QR refused', c == 422, r)
c, r = admin.upload('admin/manage_gcash.php', {'action': 'upload_qr'}, 'new2.png', png(220, 280, (10, 10, 10)), 'image/png', field='photo'); newqr2 = r['qr_url']
check('Q14c replacing again deletes the previous uploaded QR file', not ROOT or (not os.path.exists(os.path.join(ROOT, newqr)) and os.path.exists(os.path.join(ROOT, newqr2))), (newqr, newqr2))
check('Q15 reset to the default QR', admin.post('admin/manage_gcash.php', {'action': 'reset_qr'})[1].get('qr_url') == 'assets/images/gcash-qr.png' and (not ROOT or not os.path.exists(os.path.join(ROOT, newqr2))))
check('Q16 admin can switch to automatic PayMongo checkout and back', admin.post('admin/manage_gcash.php', {'action': 'set_mode', 'mode': 'paymongo'})[0] == 200 and G.get('api/me.php')[1]['venue']['gcash_mode'] == 'paymongo' and admin.post('admin/manage_gcash.php', {'action': 'set_mode', 'mode': 'qr'})[0] == 200)
check('Q17 Pay at venue still works in QR mode', pay_later_booking(G, 4, D(7), '10:00')['payment_status'] == 'Pay at Venue')
print('\n' + ('ALL PASSED' if not fails else f'{fails} FAILED')); sys.exit(1 if fails else 0)
