#!/usr/bin/env python3
"""Tiny stand-in for PayMongo's Checkout Sessions API, for local testing only (no real money, no real PayMongo).
Run: python3 tests/mock_paymongo.py 8098     then start PHP with CB_PAYMONGO_BASE=http://127.0.0.1:8098/v1"""
import json, sys, base64, secrets, re
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
S = {}
SMS = {'sent': [], 'fail': False}
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, obj):
        b = json.dumps(obj).encode(); self.send_response(code); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def authed(self):
        a = self.headers.get('Authorization', '')
        return a.startswith('Basic ') and base64.b64decode(a[6:]).decode().startswith('sk_test_')
    def view(self, s):
        return {'data': {'id': s['id'], 'type': 'checkout_session', 'attributes': {'status': s['status'], 'checkout_url': 'http://127.0.0.1:8098/pay/' + s['id'], 'payments': s['payments'],
                'payment_intent': {'id': 'pi_x', 'attributes': {'status': 'succeeded' if any(p['attributes']['status'] == 'paid' for p in s['payments']) else 'awaiting_payment_method'}},
                'line_items': s['line_items'], 'metadata': s['metadata'], 'reference_number': s['ref'], 'payment_method_types': s['pmt']}}}
    def do_GET(self):
        if self.path == '/_test/sms': return self.send(200, {'sent': SMS['sent'], 'fail': SMS['fail']})
        m = re.match(r'^/v1/checkout_sessions/(cs_\w+)$', self.path)
        if not self.authed(): return self.send(401, {'errors': [{'detail': 'bad key'}]})
        if m and m.group(1) in S: return self.send(200, self.view(S[m.group(1)]))
        self.send(404, {'errors': [{'detail': 'not found'}]})
    def do_POST(self):
        n = int(self.headers.get('Content-Length') or 0); body_raw = self.rfile.read(n)
        try: body = json.loads(body_raw or b'{}')
        except Exception: body = {}
        if self.path == '/api/v4/messages':   # Semaphore: form-encoded apikey, number, message[, sendername]
            from urllib.parse import parse_qs
            f = {k: v[0] for k, v in parse_qs(body_raw.decode()).items()}
            if SMS['fail'] or f.get('apikey') != 'testsemaphorekey123': return self.send(500 if SMS['fail'] else 401, {'error': 'nope'})
            SMS['sent'].append(f); return self.send(200, [{'message_id': len(SMS['sent']), 'recipient': f.get('number'), 'message': f.get('message'), 'status': 'Pending', 'network': 'Globe'}])
        if self.path == '/_test/sms_fail': SMS['fail'] = bool(body.get('on')); return self.send(200, {'fail': SMS['fail']})
        if self.path == '/_test/sms_reset': SMS['sent'].clear(); SMS['fail'] = False; return self.send(200, {})
        if self.path.startswith('/_test/'):   # test controls: /_test/pay/<id>[?amount=centavos] | fail | state
            p = self.path.split('?')[0].split('/'); act, sid = p[2], p[3]; s = S[sid]; amt = body.get('amount', s['amount'])
            if act == 'pay' and s['status'] == 'active': s['payments'].append({'id': 'pay_' + secrets.token_hex(6), 'attributes': {'status': 'paid', 'amount': amt}})
            if act == 'fail': s['payments'].append({'id': 'pay_' + secrets.token_hex(6), 'attributes': {'status': 'failed', 'amount': amt}})
            return self.send(200, self.view(s))
        if not self.authed(): return self.send(401, {'errors': [{'detail': 'bad key'}]})
        if self.path == '/v1/checkout_sessions':
            a = body['data']['attributes']
            if a.get('payment_method_types') != ['gcash']: return self.send(422, {'errors': [{'detail': 'only gcash expected'}]})
            amt = sum(i['amount'] * i['quantity'] for i in a['line_items'])
            if amt < 2000: return self.send(422, {'errors': [{'detail': 'amount too small'}]})
            sid = 'cs_' + secrets.token_hex(8)
            S[sid] = {'id': sid, 'status': 'active', 'payments': [], 'amount': amt, 'line_items': a['line_items'], 'metadata': a.get('metadata', {}), 'ref': a.get('reference_number'), 'pmt': a['payment_method_types'], 'success': a['success_url'], 'cancel': a['cancel_url']}
            return self.send(200, self.view(S[sid]))
        m = re.match(r'^/v1/checkout_sessions/(cs_\w+)/expire$', self.path)
        if m and m.group(1) in S:
            s = S[m.group(1)]
            if not any(p['attributes']['status'] == 'paid' for p in s['payments']): s['status'] = 'expired'
            return self.send(200, self.view(s))
        self.send(404, {'errors': [{'detail': 'not found'}]})
ThreadingHTTPServer(('127.0.0.1', int(sys.argv[1]) if len(sys.argv) > 1 else 8098), H).serve_forever()
