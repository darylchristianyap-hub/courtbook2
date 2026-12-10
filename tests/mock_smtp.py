#!/usr/bin/env python3
"""Tiny fake SMTP server for tests (AUTH LOGIN user mailuser / pass mailpass, no TLS). Saves each message to the folder given as argv[2].
Run: python3 tests/mock_smtp.py 2525 /tmp/mails      Any recipient containing 'reject' gets a 550."""
import socketserver, sys, os, base64, itertools
OUT = sys.argv[2] if len(sys.argv) > 2 else '/tmp/mails'; os.makedirs(OUT, exist_ok=True); counter = itertools.count(1)
class H(socketserver.StreamRequestHandler):
    def reply(self, s): self.wfile.write((s + '\r\n').encode()); self.wfile.flush()
    def line(self): return self.rfile.readline().decode(errors='replace').rstrip('\r\n')
    def handle(self):
        self.reply('220 mock.smtp ready'); authed = False; rcpt = []; mail_from = ''
        while True:
            l = self.line()
            if not l and self.rfile.closed: return
            u = l.upper()
            if u.startswith('EHLO'): self.reply('250-mock.smtp'); self.reply('250 AUTH LOGIN')
            elif u == 'AUTH LOGIN':
                self.reply('334 VXNlcm5hbWU6'); user = base64.b64decode(self.line()).decode(); self.reply('334 UGFzc3dvcmQ6'); pw = base64.b64decode(self.line()).decode()
                if (user, pw) == ('mailuser', 'mailpass'): authed = True; self.reply('235 ok')
                else: self.reply('535 bad credentials')
            elif u.startswith('MAIL FROM'): mail_from = l; self.reply('250 ok') if authed else self.reply('530 auth required')
            elif u.startswith('RCPT TO'):
                if 'reject' in l.lower(): self.reply('550 no such user')
                else: rcpt.append(l); self.reply('250 ok')
            elif u == 'DATA':
                self.reply('354 go'); data = []
                while True:
                    d = self.line()
                    if d == '.': break
                    data.append(d[1:] if d.startswith('..') else d)
                open(os.path.join(OUT, f'{next(counter):04d}.eml'), 'w').write(mail_from + '\n' + '\n'.join(rcpt) + '\n\n' + '\n'.join(data)); self.reply('250 queued')
            elif u == 'QUIT': self.reply('221 bye'); return
            elif u == '': return
            else: self.reply('250 ok')
class S(socketserver.ThreadingTCPServer): allow_reuse_address = True
S(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
