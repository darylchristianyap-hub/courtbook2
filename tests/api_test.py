#!/usr/bin/env python3
"""End-to-end API tests (existing behaviour + v2 features).
Needs: the app served over HTTP, a scratch DB imported from database/courtbook_db.sql, and tests/mock_paymongo.py running.
Usage: python3 tests/api_test.py http://127.0.0.1:8099 "mysql -uroot" [mock=http://127.0.0.1:8098] [secret=whsk_...] [uploads=/path/to/courtbook/uploads/avatars]"""
import sys, json, hmac, hashlib, time, threading, uuid, struct, zlib, os, urllib.request, urllib.error, http.cookiejar, subprocess, datetime as dt
BASE = sys.argv[1].rstrip('/'); SQLCMD = sys.argv[2].split()
OPT = dict(a.split('=', 1) for a in sys.argv[3:])
MOCK = OPT.get('mock', 'http://127.0.0.1:8098'); WHSEC = OPT.get('secret', 'whsk_testsecret123'); UPL = OPT.get('uploads', '')
def sql(q): return subprocess.run(SQLCMD + ['-N', '-B', '-e', q], capture_output=True, text=True).stdout.strip()
# the PayMongo scenarios below need automatic checkout mode (v3 added a manual QR mode, tested in api_test_v3.py)
sql("update courtbook_db.settings set setting_value='paymongo' where setting_key='gcash_mode'")
class C:
    def __init__(s):
        s.jar = http.cookiejar.CookieJar(); s.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(s.jar)); s.csrf = None; s.refresh()
    def _do(s, rq, text=False):
        try: r = s.op.open(rq); code, b = r.status, r.read()
        except urllib.error.HTTPError as e: code, b = e.code, e.read()
        if text: return code, b
        try: return code, json.loads(b)
        except Exception: return code, {'_raw': b[:200]}
    def raw(s, path, data=None, csrf=True, text=False):
        h = {'Content-Type': 'application/json'}
        if data is not None and csrf and s.csrf: h['X-CSRF-Token'] = s.csrf
        return s._do(urllib.request.Request(BASE + '/' + path, data=json.dumps(data).encode() if data is not None else None, headers=h), text)
    def upload(s, fields, fname, content, ctype, csrf=True):
        bd = uuid.uuid4().hex; parts = b''
        for k, v in fields.items(): parts += f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
        parts += f'--{bd}\r\nContent-Disposition: form-data; name="photo"; filename="{fname}"\r\nContent-Type: {ctype}\r\n\r\n'.encode() + content + f'\r\n--{bd}--\r\n'.encode()
        h = {'Content-Type': f'multipart/form-data; boundary={bd}'}
        if csrf: h['X-CSRF-Token'] = s.csrf
        return s._do(urllib.request.Request(BASE + '/api/avatar.php', data=parts, headers=h))
    def refresh(s): s.csrf = s.raw('api/me.php')[1]['csrf']
    def get(s, p): return s.raw(p)
    def post(s, p, d, csrf=True): return s.raw(p, d, csrf)
    def login(s, e, pw): c, r = s.post('api/login.php', {'email': e, 'password': pw}); s.refresh(); return c, r
def mock(path, body=None):
    rq = urllib.request.Request(MOCK + path, data=json.dumps(body or {}).encode(), method='POST'); return json.loads(urllib.request.urlopen(rq).read())
def sid_of(url): return url.rsplit('/', 1)[1]
def png(w=64, h=64, color=(40, 160, 100)):
    raw = b''.join(b'\x00' + bytes(color) * w for _ in range(h)); ch = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + ch(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + ch(b'IDAT', zlib.compress(raw)) + ch(b'IEND', b'')
fails = 0
def check(name, cond, info=''):
    global fails; print(('PASS ' if cond else 'FAIL ') + name + ('' if cond else '  -> ' + str(info)[:300])); fails += 0 if cond else 1
D = lambda n: (dt.date.today() + dt.timedelta(days=n)).isoformat()
tom, d3, d4, d5, d6, d7, d8 = D(1), D(3), D(4), D(5), D(6), D(7), D(8)
anon, A, B, staff, admin = C(), C(), C(), C(), C()
tag = dt.datetime.now().strftime('%H%M%S')
def slot(cl, date, court, hh):
    return [s for s in [c for c in cl.get('api/get_availability.php?date=' + date)[1]['courts'] if c['id'] == court][0]['slots'] if s['start'] == hh][0]
def webhook(sid, secret=WHSEC, ts=None, livemode=False, sig_override=None):
    body = json.dumps({'data': {'id': 'evt_' + uuid.uuid4().hex[:8], 'type': 'event', 'attributes': {'type': 'checkout_session.payment.paid', 'livemode': livemode, 'data': {'id': sid, 'type': 'checkout_session'}}}})
    t = str(int(ts or time.time())); sig = sig_override or hmac.new(secret.encode(), f'{t}.{body}'.encode(), hashlib.sha256).hexdigest()
    rq = urllib.request.Request(BASE + '/api/paymongo_webhook.php', data=body.encode(), headers={'Content-Type': 'application/json', 'Paymongo-Signature': f't={t},te={sig},li='})
    try: r = urllib.request.urlopen(rq); return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, {}
def gcash(cl, bid, typ='full'): return cl.post('api/process_payment.php', {'booking_id': bid, 'payment_method': 'GCash', 'payment_type': typ})
def pay_status(cl, bid): return cl.get(f'api/payment_status.php?booking_id={bid}')[1]

print('--- registration & validation (existing + PH phone / email / confirm password)')
c, r = A.post('api/register.php', {'full_name': 'Alice Tester', 'email': f'alice{tag}@t.dev', 'phone_number': '+63 917 123 4567', 'password': 'Passw0rdX', 'confirm_password': 'Passw0rdX'}); A.refresh()
check('1 player registers, phone normalised to 09171234567', c == 200 and r['user']['role'] == 'player' and r['user']['phone_number'] == '09171234567', r)
c, r = anon.post('api/register.php', {'full_name': 'X', 'email': 'bad', 'password': 'short'}); check('1b weak/invalid signup rejected', c == 422 and 'fields' in r, r)
c, r = anon.post('api/register.php', {'full_name': 'Dup', 'email': f'alice{tag}@t.dev', 'password': 'Passw0rdX'}); check('1c duplicate email rejected', c == 409, r)
c, r = anon.post('api/register.php', {'full_name': 'Evil', 'email': f'evil{tag}@t.dev', 'password': 'Passw0rdX', 'role': 'admin'}); anon.refresh(); check('1d cannot self-register as admin', c == 200 and r['user']['role'] == 'player', r)
for ph, ok_ in [('12345', False), ('0817 123 4567', False), ('09171234', False), ('0917-123-4567', True), ('09XX XXX XXXX', False)]:
    c, r = C().post('api/register.php', {'full_name': 'Ph Test', 'email': f'ph{abs(hash(ph)) % 10**6}{tag}@t.dev', 'phone_number': ph, 'password': 'Passw0rdX'}); check(f'1e PH mobile "{ph}" {"accepted" if ok_ else "rejected"}', (c == 200) == ok_, r)
c, r = C().post('api/register.php', {'full_name': 'Mismatch', 'email': f'mm{tag}@t.dev', 'password': 'Passw0rdX', 'confirm_password': 'Passw0rdY'}); check('1f confirm-password mismatch rejected', c == 422 and 'confirm_password' in r.get('fields', {}), r)
c, r = C().post('api/register.php', {'full_name': 'Bad Mail', 'email': 'juan@gmail', 'password': 'Passw0rdX'}); check('1g email without a domain rejected', c == 422 and 'email' in r.get('fields', {}), r)
check('2 wrong password rejected', anon.login('maria@courtbook.test', 'nope')[0] == 401)
check('2b POST without CSRF token rejected', anon.post('api/login.php', {'email': 'a', 'password': 'b'}, csrf=False)[0] == 419)
B.login('maria@courtbook.test', 'Player123!'); staff.login('staff@courtbook.test', 'Staff123!'); admin.login('admin@courtbook.test', 'Admin123!')

print('--- single-slot booking (existing behaviour preserved)')
c, r = A.get('api/get_availability.php?date=' + tom); s18 = [s for s in r['courts'][0]['slots'] if s['start'] == '18:00'][0]
check('3 availability shows peak price', c == 200 and s18['status'] == 'available' and s18['price'] == 350, s18)
c, r = A.post('api/create_booking.php', {'court_id': 1, 'date': tom, 'start_time': '18:00'}); bk = r.get('booking', {})
check('4 single-hour booking still works (held, 350, 1h)', c == 200 and bk.get('booking_status') == 'Pending' and bk.get('total_amount') == 350 and bk.get('duration_hours') == 1 and bk.get('end_time') == '19:00', r)
c, r = B.post('api/create_booking.php', {'court_id': 1, 'date': tom, 'start_time': '18:00'}); check('5 second player cannot take the same slot', c == 409, r)
check('5b slot shows held', slot(A, tom, 1, '18:00')['status'] == 'held')
res = []
def go(cl, a, b): res.append(cl.post('api/create_booking.php', {'court_id': 2, 'date': tom, 'start_time': a, 'end_time': b})[0])
ts = [threading.Thread(target=go, args=(x, a, b)) for x, a, b in [(A, '19:00', '20:00'), (B, '19:00', '20:00'), (A, '19:00', '20:00'), (B, '19:00', '20:00')]]; [t.start() for t in ts]; [t.join() for t in ts]
check('6 four simultaneous requests for one slot: exactly one wins', sorted(res).count(200) == 1 and sorted(res).count(409) == 3, res)
for name, d in [('past date', {'court_id': 1, 'date': '2020-01-01', 'start_time': '18:00'}), ('beyond 14 days', {'court_id': 1, 'date': D(20), 'start_time': '18:00'}), ('outside hours', {'court_id': 1, 'date': tom, 'start_time': '23:00'}), ('missing court', {'court_id': 99, 'date': tom, 'start_time': '18:00'}), ('bad time', {'court_id': 1, 'date': tom, 'start_time': '18:30'})]:
    c, r = A.post('api/create_booking.php', d); check('7 validation: ' + name, c in (404, 422), (c, r))
c, r = B.get(f'api/get_booking.php?id={bk["id"]}'); check('8 player cannot view another player\'s booking', c == 404)
check('8b player cannot cancel another player\'s booking', B.post('api/cancel_booking.php', {'id': bk['id']})[0] == 404)
check('8c player blocked from admin endpoints', B.get('admin/manage_bookings.php')[0] == 403 and B.get('api/dashboard_stats.php')[0] == 403)
check('8d anonymous blocked', C().get('api/get_bookings.php')[0] == 401 and C().get('admin/reports.php')[0] == 401)
check('8e staff cannot add courts', staff.post('admin/manage_courts.php', {'action': 'add', 'court_name': 'X', 'hourly_rate': 1})[0] == 403)

print('--- NEW: multi-hour (batch) booking')
c, r = A.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '08:00', 'end_time': '12:00'}); m1 = r.get('booking', {})
check('M1 8:00-12:00 = one 4-hour booking, 4 x 250 = 1000', c == 200 and m1.get('duration_hours') == 4 and m1.get('total_amount') == 1000 and m1.get('start_time') == '08:00' and m1.get('end_time') == '12:00', r)
check('M1b DB stores start, end, duration, total and 4 slot rows', sql(f"select concat(start_time,'|',end_time,'|',duration_hours,'|',total_amount) from courtbook_db.bookings where id={m1['id']}") == '08:00:00|12:00:00|4|1000.00' and sql(f"select count(*) from courtbook_db.booking_slots where booking_id={m1['id']}") == '4')
c, r = B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '16:00', 'end_time': '19:00'}); mixed = r.get('booking', {})
check('M1c mixed off-peak/peak pricing is summed per hour (250+350+350)', c == 200 and mixed.get('total_amount') == 950, r)
check('M2 overlap (10-13) rejected and names the taken hours', (lambda cr: cr[0] == 409 and 'AM' in cr[1].get('error', ''))(B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '10:00', 'end_time': '13:00'})))
check('M2b overlap at the edge (11-13) rejected', B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '11:00', 'end_time': '13:00'})[0] == 409)
check('M2c fully inside (9-10) rejected', B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '09:00', 'end_time': '10:00'})[0] == 409)
check('M2d wrapping around (7-13) rejected', B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '07:00', 'end_time': '13:00'})[0] == 409)
c, r = B.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '12:00', 'end_time': '14:00'}); adj = r.get('booking', {})
check('M2e back-to-back (12-14) allowed', c == 200 and adj.get('duration_hours') == 2, r)
check('M3 every hour of the range shows unavailable', all(slot(B, d3, 1, f'{h:02d}:00')['status'] in ('held', 'booked') for h in range(8, 12)))
check('M3b other courts unaffected', slot(B, d3, 2, '09:00')['status'] == 'available')
for name, d in [('end before start', {'start_time': '12:00', 'end_time': '10:00'}), ('zero length', {'start_time': '12:00', 'end_time': '12:00'}), ('9 hours (max 8)', {'start_time': '06:00', 'end_time': '15:00'}), ('past closing time', {'start_time': '20:00', 'end_time': '23:00'}), ('not on the hour', {'start_time': '10:00', 'end_time': '12:30'})]:
    c, r = B.post('api/create_booking.php', {'court_id': 3, 'date': d4, **d}); check('M4 validation: ' + name, c == 422, (c, r))
res = []
def go2(cl, a, b): res.append(cl.post('api/create_booking.php', {'court_id': 4, 'date': d4, 'start_time': a, 'end_time': b})[0])
ts = [threading.Thread(target=go2, args=(x, a, b)) for x, a, b in [(A, '09:00', '12:00'), (B, '11:00', '13:00'), (A, '10:00', '11:00'), (B, '09:00', '12:00'), (A, '11:00', '13:00')]]; [t.start() for t in ts]; [t.join() for t in ts]
check('M5 simultaneous OVERLAPPING ranges: at most one conflict-free outcome', sorted(res).count(200) <= 2 and sql("select count(*) from (select court_id,slot_date,slot_hour,count(*) n from courtbook_db.booking_slots group by 1,2,3 having n>1) x") == '0', res)
c, r = A.post('api/cancel_booking.php', {'id': m1['id']}); check('M6 cancelling a multi-hour booking succeeds', c == 200, r)
check('M6b all 4 hours are free again', all(slot(B, d3, 1, f'{h:02d}:00')['status'] == 'available' for h in range(8, 12)) and sql(f"select count(*) from courtbook_db.booking_slots where booking_id={m1['id']}") == '0')
c, r = A.post('api/create_booking.php', {'court_id': 1, 'date': d3, 'start_time': '08:00', 'end_time': '11:00'}); m2 = r['booking']
c, r = A.post('api/update_booking.php', {'id': m2['id'], 'date': d3, 'start_time': '09:00'}); check('M7 rescheduling keeps the duration and may overlap its own old time', c == 200 and r['booking']['duration_hours'] == 3 and r['booking']['end_time'] == '12:00', r)
check('M7b old first hour released, new last hour taken', slot(B, d3, 1, '08:00')['status'] == 'available' and slot(B, d3, 1, '11:00')['status'] in ('held', 'booked'))
check('M7c rescheduling into someone else\'s time is refused', A.post('api/update_booking.php', {'id': m2['id'], 'date': d3, 'start_time': '10:00'})[0] == 409)

print('--- NEW: GCash via PayMongo (mock server speaking the documented API)')
c, r = A.post('api/process_payment.php', {'booking_id': bk['id'], 'payment_method': 'Maya (Test)', 'payment_type': 'full'}); check('G0 Maya / other methods are no longer accepted', c == 422, r)
c, r = A.post('api/process_payment.php', {'booking_id': bk['id'], 'payment_method': 'Card (Test)', 'payment_type': 'full'}); check('G0b Card (Test) no longer accepted', c == 422, r)
c, r = gcash(A, bk['id'], 'deposit'); url1 = r.get('checkout_url', '')
check('G1 deposit -> real checkout session, redirect URL returned (30% of 350 = 105)', c == 200 and r.get('outcome') == 'redirect' and url1.startswith(MOCK) and r['payment']['amount'] == 105, r)
check('G1b payment stored Pending with gateway ids; booking NOT confirmed', sql(f"select concat(payment_status,'|',gateway,'|',payment_method,'|',(gateway_session_id like 'cs_%'),'|',(checkout_url is not null)) from courtbook_db.payments where booking_id={bk['id']}") == 'Pending|paymongo|GCash|1|1' and r['booking']['booking_status'] == 'Pending')
check('G1c court hold extended to the GCash window (> 10 min)', r['booking']['hold_seconds_left'] and r['booking']['hold_seconds_left'] > 900, r['booking'])
c, r = gcash(A, bk['id'], 'deposit'); check('G2 second click resumes the same checkout (no duplicate)', c == 200 and r.get('resumed') and r['checkout_url'] == url1 and sql(f"select count(*) from courtbook_db.payments where booking_id={bk['id']}") == '1', r)
pid = sql(f"select id from courtbook_db.payments where booking_id={bk['id']}")
check('G3 player cannot confirm a GCash payment', A.post('api/verify_payment.php', {'payment_id': pid, 'decision': 'verify'})[0] == 403)
c, r = staff.post('api/verify_payment.php', {'payment_id': pid, 'decision': 'verify'}); check('G3b even staff cannot manually mark a GCash payment paid', c == 409, r)
ps = pay_status(A, bk['id']); check('G4 returning from GCash WITHOUT paying does not confirm anything', ps['outcome'] == 'pending' and ps['booking']['booking_status'] == 'Pending' and ps['booking']['payment_status'] == 'Pending', ps)
check('G4b forged "I paid" request has no effect', A.post('api/process_payment.php', {'booking_id': bk['id'], 'payment_method': 'GCash', 'payment_type': 'full', 'paid': True, 'payment_status': 'Paid'})[1].get('resumed') is True)
check('G5 forged webhook with BAD signature rejected', webhook(sid_of(url1), sig_override='deadbeef')[0] == 401)
check('G5b webhook signed with the WRONG secret rejected', webhook(sid_of(url1), secret='whsk_wrong')[0] == 401)
code, w = webhook(sid_of(url1)); check('G5c correctly signed webhook for an UNPAID session is not trusted (stays Pending)', code == 200 and pay_status(A, bk['id'])['outcome'] == 'pending', (code, w))
mock('/_test/pay/' + sid_of(url1))   # customer completes payment in GCash
ps = pay_status(A, bk['id']); check('G6 after real payment, backend verifies with PayMongo -> Paid; booking Confirmed + Partially Paid', ps['outcome'] == 'paid' and ps['booking']['booking_status'] == 'Confirmed' and ps['booking']['payment_status'] == 'Partially Paid' and ps['booking']['balance'] == 245, ps)
check('G6b exactly one Paid payment recorded with transaction ref + gateway payment id', sql(f"select count(*) from courtbook_db.payments where booking_id={bk['id']} and payment_status='Paid' and gateway_payment_id like 'pay_%' and transaction_reference like 'GC-%'") == '1')
code, w = webhook(sid_of(url1)); check('G6c duplicate webhook is harmless (idempotent)', code == 200 and sql(f"select count(*) from courtbook_db.payments where booking_id={bk['id']} and payment_status='Paid'") == '1', w)
c, r = gcash(A, bk['id'], 'full'); url2 = r.get('checkout_url', ''); check('G7 balance payment on a confirmed booking (245)', c == 200 and r['payment']['amount'] == 245, r)
mock('/_test/pay/' + sid_of(url2)); code, w = webhook(sid_of(url2))
c, r = A.get(f'api/get_booking.php?id={bk["id"]}'); check('G7b webhook ALONE (no browser involved) marks it Paid', code == 200 and r['booking']['payment_status'] == 'Paid' and r['booking']['balance'] == 0, r)
# failed / abandoned / expired
c, r = A.post('api/create_booking.php', {'court_id': 3, 'date': d5, 'start_time': '08:00', 'end_time': '10:00'}); g2 = r['booking']
c, r = gcash(A, g2['id']); u3 = r['checkout_url']; mock('/_test/fail/' + sid_of(u3))
check('G8 a failed attempt inside an open session stays Pending (customer can retry in GCash)', pay_status(A, g2['id'])['outcome'] == 'pending')
sql(f"update courtbook_db.payments set expires_at = now() - interval 1 minute where booking_id={g2['id']}")
ps = pay_status(A, g2['id']); check('G8b once the window passes: Failed, booking NOT confirmed', ps['outcome'] == 'failed' and ps['booking']['booking_status'] == 'Pending' and ps['booking']['payment_status'] == 'Unpaid', ps)
check('G8c the dead GCash session was closed on PayMongo too', json.loads(urllib.request.urlopen(urllib.request.Request(MOCK + '/v1/checkout_sessions/' + sid_of(u3), headers={'Authorization': 'Basic ' + __import__('base64').b64encode(b'sk_test_x:').decode()})).read())['data']['attributes']['status'] == 'expired')
c, r = gcash(A, g2['id']); u4 = r.get('checkout_url', ''); check('G8d player can try again with a fresh checkout', c == 200 and u4 and u4 != u3, r)
c, r = A.post('api/payment_status.php', {'booking_id': g2['id'], 'action': 'abandon'}); check('G9 leaving the GCash page (cancel) -> Failed (cancelled_by_customer); booking still held', c == 200 and r['outcome'] == 'failed' and r['booking']['booking_status'] == 'Pending', r)
check('G9b cannot abandon someone else\'s payment', B.post('api/payment_status.php', {'booking_id': g2['id'], 'action': 'abandon'})[0] == 404)
c, r = gcash(A, g2['id'], 'deposit'); u5 = r['checkout_url']; mock('/_test/pay/' + sid_of(u5), {'amount': 100})
ps = pay_status(A, g2['id']); check('G10 underpayment is refused (amount mismatch) and never confirms', ps['outcome'] == 'failed' and ps['booking']['booking_status'] == 'Pending', ps)
# unpaid expiry + last-second payment
c, r = A.post('api/create_booking.php', {'court_id': 4, 'date': d6, 'start_time': '14:00', 'end_time': '16:00'}); g3 = r['booking']
c, r = gcash(A, g3['id']); u6 = r['checkout_url']
sql(f"update courtbook_db.bookings set held_until = now() - interval 1 minute where id={g3['id']}"); sql(f"update courtbook_db.payments set expires_at = now() - interval 1 minute where booking_id={g3['id']}")
mock('/_test/pay/' + sid_of(u6))   # paid at the very last second, webhook never arrived
A.get('api/get_availability.php?date=' + d6); c, r = A.get(f'api/get_booking.php?id={g3["id"]}')
check('G11 payment made right before expiry still confirms the booking (gateway checked before releasing)', r['booking']['booking_status'] == 'Confirmed' and r['booking']['payment_status'] == 'Paid', r)
c, r = A.post('api/create_booking.php', {'court_id': 4, 'date': d6, 'start_time': '09:00', 'end_time': '11:00'}); g4 = r['booking']; gcash(A, g4['id'])
sql(f"update courtbook_db.bookings set held_until = now() - interval 1 minute where id={g4['id']}"); sql(f"update courtbook_db.payments set expires_at = now() - interval 1 minute where booking_id={g4['id']}")
check('G12 unpaid GCash booking expires: court released', slot(B, d6, 4, '09:00')['status'] == 'available' and slot(B, d6, 4, '10:00')['status'] == 'available')
check('G12b expired booking + payment recorded as Expired', sql(f"select concat(b.booking_status,'|',p.payment_status) from courtbook_db.bookings b join courtbook_db.payments p on p.booking_id=b.id where b.id={g4['id']}") == 'Expired|Expired')
check('G13 admin payments list shows gateway flag and statuses', any(p['gateway'] == 'paymongo' for p in staff.get('admin/manage_payments.php?status=all')[1]['payments']) and len(staff.get('admin/manage_payments.php?status=Expired')[1]['payments']) >= 1)
c, r = gcash(B, bk['id']); check('G14 another player cannot pay for / touch my booking', c == 404, r)

print('--- NEW: Pay later at venue')
c, r = B.post('api/create_booking.php', {'court_id': 2, 'date': d7, 'start_time': '10:00', 'end_time': '12:00'}); p1 = r['booking']
c, r = B.post('api/process_payment.php', {'booking_id': p1['id'], 'payment_method': 'Pay at venue'}); pb = r.get('booking', {})
check('P1 Pay at venue confirms without any online payment, status "Pay at Venue"', c == 200 and pb.get('booking_status') == 'Confirmed' and pb.get('payment_status') == 'Pay at Venue' and pb.get('held_until') is None and pb.get('balance') == 500, r)
sql(f"update courtbook_db.bookings set held_until = null where id={p1['id']}"); A_ = B.get('api/get_availability.php?date=' + d7); check('P1b confirmed pay-later booking is not auto-expired by housekeeping', B.get(f'api/get_booking.php?id={p1["id"]}')[1]['booking']['booking_status'] == 'Confirmed')
check('P2 admin can filter and track Pay at Venue reservations', any(b['id'] == p1['id'] for b in staff.get('admin/manage_bookings.php?payment_status=Pay%20at%20Venue')[1]['bookings']) and staff.get('api/dashboard_stats.php')[1]['pay_at_venue'] >= 1)
c, r = staff.post('admin/manage_bookings.php', {'action': 'record_cash', 'id': p1['id']}); check('P3 staff records the cash payment at the desk -> Paid', c == 200 and r['booking']['payment_status'] == 'Paid' and r['booking']['balance'] == 0, r)
check('P3b player cannot record cash', B.post('admin/manage_bookings.php', {'action': 'record_cash', 'id': p1['id']})[0] == 403)
ids = []
for i, hh in enumerate(['06:00', '07:00', '08:00', '09:00']):
    c, r = B.post('api/create_booking.php', {'court_id': 3, 'date': d8, 'start_time': hh}); b_ = r.get('booking')
    if b_: c2, r2 = B.post('api/process_payment.php', {'booking_id': b_['id'], 'payment_method': 'Pay at venue'}); ids.append(c2)
check('P4 fair-use limit on unpaid pay-later reservations (3)', ids.count(200) == 3 and ids.count(409) == 1, ids)
c, r = C().post('api/process_payment.php', {'booking_id': 1, 'payment_method': 'Pay at venue'}); check('P5 anonymous cannot pay', c in (401, 419), r)

print('--- NEW: profile picture / avatars')
c, r = A.get('api/me.php'); check('A1 default avatar when none chosen', r['user']['avatar_url'] == 'assets/avatars/default.svg' and not r['user']['has_avatar'], r['user'])
c, r = A.post('api/avatar.php', {'action': 'preset', 'name': 'paddle'}); check('A2 pick a built-in avatar', c == 200 and r['user']['avatar_url'] == 'assets/avatars/paddle.svg', r)
check('A2b unknown preset / path tricks refused', A.post('api/avatar.php', {'action': 'preset', 'name': '../../config/database'})[0] == 422)
c, r = A.upload({'action': 'upload'}, 'me.png', png(120, 80), 'image/png'); url = r.get('user', {}).get('avatar_url', '')
check('A3 upload PNG -> stored under uploads/avatars with a random name', c == 200 and url.startswith('uploads/avatars/u') and url.endswith('.png'), r)
if url:
    code = urllib.request.urlopen(f'{BASE}/{url}'); check('A3b uploaded picture is served as an image', code.status == 200 and code.headers.get('Content-Type', '').startswith('image/'))
    if UPL: check('A3c file exists on disk and is a valid image', os.path.isfile(os.path.join(UPL, os.path.basename(url))) and open(os.path.join(UPL, os.path.basename(url)), 'rb').read(4) == b'\x89PNG')
c, r = A.upload({'action': 'upload'}, 'p.png', b'<?php system($_GET["c"]); ?>', 'image/png'); check('A4 PHP code disguised as .png rejected', c == 422, r)
c, r = A.upload({'action': 'upload'}, 'x.png', b'GIF89a<?php echo 1;?>' + b'0' * 200, 'image/png'); check('A4b fake GIF header with code rejected', c == 422, r)
c, r = A.upload({'action': 'upload'}, 'a.gif', b'GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;', 'image/gif'); check('A5 GIF (not JPG/PNG/WEBP) rejected', c == 422, r)
c, r = A.upload({'action': 'upload'}, 'big.png', png(64, 64) + b'\x00' * (3 * 1024 * 1024), 'image/png'); check('A6 oversized upload (>2 MB) rejected', c in (413, 400), (c, r))
c, r = A.upload({'action': 'upload'}, 'me.png', png(), 'image/png', csrf=False); check('A7 upload without CSRF token rejected', c == 419, r)
c, r = A.upload({'action': 'upload'}, 'again.png', png(90, 90, (200, 60, 60)), 'image/png'); url2 = r['user']['avatar_url']
check('A8 replacing the picture deletes the old file', url2 != url and (not UPL or not os.path.exists(os.path.join(UPL, os.path.basename(url)))), r)
c, r = A.post('api/avatar.php', {'action': 'remove'}); check('A9 remove picture -> default avatar; file deleted', c == 200 and r['user']['avatar_url'] == 'assets/avatars/default.svg' and (not UPL or not os.path.exists(os.path.join(UPL, os.path.basename(url2)))), r)
check('A10 avatar visible in login response and /me for the same user', B.post('api/avatar.php', {'action': 'preset', 'name': 'trophy'})[0] == 200 and B.get('api/me.php')[1]['user']['avatar_url'] == 'assets/avatars/trophy.svg')
check('A11 uploads folder cannot run PHP (Apache rule present)', os.path.isfile(os.path.join(os.path.dirname(UPL.rstrip('/')), 'avatars', '.htaccess')) if UPL else True)

print('--- existing features: payments by staff, walk-ins, dashboard, reports, courts, pricing, profile')
c, r = staff.post('admin/manage_bookings.php', {'action': 'walkin', 'court_id': 4, 'date': d3, 'start_time': '10:00', 'guest_name': 'Walk-in Ana', 'paid_cash': True}); wk = r.get('booking', {})
check('15 staff creates paid walk-in booking (1 hour)', c == 200 and wk.get('booking_status') == 'Confirmed' and wk.get('payment_status') == 'Paid' and wk.get('customer') == 'Walk-in Ana', r)
c, r = staff.post('admin/manage_bookings.php', {'action': 'walkin', 'court_id': 4, 'date': d3, 'start_time': '10:00', 'guest_name': 'Dup'}); check('15b walk-in cannot double-book', c == 409)
c, r = staff.post('admin/manage_bookings.php', {'action': 'walkin', 'court_id': 4, 'date': d3, 'start_time': '12:00', 'end_time': '15:00', 'guest_name': 'Team Ben'}); check('15c walk-in can be multi-hour (3h)', c == 200 and r['booking']['duration_hours'] == 3, r)
c, r = staff.post('api/update_booking.php', {'id': wk['id'], 'date': d3, 'start_time': '11:00', 'court_id': 4}); check('16 staff edits a booking', c == 200 and r['booking']['start_time'] == '11:00', r)
check('17 search by name / reference', len(staff.get('admin/manage_bookings.php?q=Walk-in')[1]['bookings']) == 1 and len(staff.get('admin/manage_bookings.php?q=' + wk['booking_reference'])[1]['bookings']) == 1)
c, r = staff.get("admin/manage_bookings.php?q=%27%20OR%201%3D1%20--%20"); check('17c SQL injection attempt returns nothing', c == 200 and len(r['bookings']) == 0, r)
c, r = staff.get('api/dashboard_stats.php'); check('18 dashboard live numbers (revenue includes GCash + cash)', c == 200 and r['total_revenue'] >= 1000 and isinstance(r['upcoming'], list) and len(r['by_hour']) == 16, r)
RQ = f'type=daily&from={tom}&to={d8}'; c, r = staff.get('admin/reports.php?' + RQ); csvc, csv = staff.raw('admin/reports.php?' + RQ + '&format=csv', text=True)
check('19 reports JSON + CSV export', c == 200 and r['totals']['revenue'] > 0 and csvc == 200 and csv.decode().lstrip('\ufeff').startswith('period'), (c, csv[:60]))
check('19b utilization counts booked HOURS (multi-hour aware)', any(u['booked_hours'] >= 3 for u in r['utilization']), r['utilization'])
check('20 admin adds a court', admin.post('admin/manage_courts.php', {'action': 'add', 'court_name': 'Court ' + tag, 'hourly_rate': 300})[0] == 200)
check('21 cannot block over existing bookings', staff.post('admin/manage_courts.php', {'action': 'block_add', 'court_id': 4, 'date': d3, 'start_time': '10:00', 'end_time': '13:00', 'reason': 'x'})[0] == 409)
check('21b staff blocks free hours', staff.post('admin/manage_courts.php', {'action': 'block_add', 'court_id': 2, 'date': d3, 'start_time': '08:00', 'end_time': '10:00', 'reason': 'Resurfacing'})[0] == 200)
check('21c a multi-hour range touching a block is refused', B.post('api/create_booking.php', {'court_id': 2, 'date': d3, 'start_time': '07:00', 'end_time': '09:00'})[0] == 409 and slot(B, d3, 2, '09:00')['status'] == 'maintenance')
blk = [x for x in staff.get('admin/manage_courts.php')[1]['blocks'] if x['court_id'] == 2][0]['id']; check('21d restore blocked schedule', staff.post('admin/manage_courts.php', {'action': 'block_remove', 'id': blk})[0] == 200)
check('22 admin changes pricing; new bookings use it', admin.post('admin/manage_pricing.php', {'action': 'save_price', 'court_id': 'all', 'pricing_type': 'peak', 'start_time': '17:00', 'end_time': '22:00', 'hourly_rate': 400})[0] == 200 and slot(A, d4, 1, '18:00')['price'] == 400)
admin.post('admin/manage_pricing.php', {'action': 'save_price', 'court_id': 'all', 'pricing_type': 'peak', 'start_time': '17:00', 'end_time': '22:00', 'hourly_rate': 350})
check('22b new rules (max hours, GCash window) editable by admin only', admin.post('admin/manage_pricing.php', {'action': 'save_settings', 'max_hours': 6, 'gcash_window_minutes': 30})[0] == 200 and staff.post('admin/manage_pricing.php', {'action': 'save_settings', 'max_hours': 3})[0] == 403)
check('22c max hours now enforced at 6', B.post('api/create_booking.php', {'court_id': 3, 'date': d4, 'start_time': '06:00', 'end_time': '13:00'})[0] == 422)
admin.post('admin/manage_pricing.php', {'action': 'save_settings', 'max_hours': 8})
c, r = A.post('api/profile.php', {'full_name': 'Alice T.', 'phone_number': '0917 111 2222'}); check('23 profile update (PH phone normalised)', c == 200 and r['user']['full_name'] == 'Alice T.' and r['user']['phone_number'] == '09171112222', r)
check('23b profile rejects non-PH phone', A.post('api/profile.php', {'full_name': 'Alice T.', 'phone_number': '555-1234'})[0] == 422)
c, r = A.post('api/profile.php', {'full_name': 'Alice T.', 'phone_number': '', 'current_password': 'Passw0rdX', 'new_password': 'NewPassw0rd1'}); check('23c password change still works', c == 200, r)
c, r = A.post('api/logout.php', {}); A.refresh(); check('24 logout ends the session', A.get('api/me.php')[1]['user'] is None and A.get('api/get_bookings.php')[0] == 401)
check('24b can log in with the new password', A.login(f'alice{tag}@t.dev', 'NewPassw0rd1')[0] == 200)
print('\n' + ('ALL PASSED' if not fails else f'{fails} FAILED')); sys.exit(1 if fails else 0)
