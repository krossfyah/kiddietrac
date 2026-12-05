#!/usr/bin/env python3
"""
LOCAL MOCK of the ADP API Central endpoints KiddieTrac uses (ADP phase B, 2026-12-04). TEST ONLY.

KiddieTrac has no ADP credentials or sandbox yet, so the connection is tested against this server, built from ADP's
PUBLISHED request/response shapes (github.com/adpllc/marketplace-sample-payloads: wfn/payroll/pay-data-input/
pay-data-input.modify, wfn/hr/Worker-read; ADP developer guides). It listens on 127.0.0.1 only and needs mutual TLS
like ADP: a client certificate signed by this mock's own test CA (sign.sh signs the CSR KiddieTrac makes). Only an
agency flagged as a TEST agency can point at it (agency_adp_api.test_base, App\\Support\\HrAdpApi::hosts).

  [DOC]    POST /auth/oauth/v2/token        grant_type=client_credentials, client ID + secret (Basic), JSON access_token / expires_in
  [DOC]    GET  /hr/v2/workers              {"workers":[...]} ; [ASSUME] $top / $skip paging, 204 past the end
  [DOC]    POST /events/payroll/v1/pay-data-input.modify   events[].data.eventContext + transform.payDataInput ; 200 echoes
           data.output ; 400 {"wfnRestfulResponseType":"HTTP_BAD_REQUEST","resourceMessageInfoList":[{"processMessageInfoList":
           [{"messageTypeCode":"error","messageText":"payrollFileNumber:8118799 is invalid."}]}]} (whole request refused)
  [DOC]    "Append" to a payrollProcessingJobID ADP does not have is refused (published error sample)
  [ASSUME] "Add" creates the batch or adds to it; 429 carries Retry-After; 5xx = nothing saved

Behaviour switches (config.json, by File #): reject_files (400 invalid file), rate_files (first try 429),
flaky_files (first try 503), slow_files (answers after 60 s but DOES save: the "did it arrive?" case).
Every request is appended to state.json (counts per worker+batch, so a duplicate post is visible).

  python3 mock_adp.py <dir-with-config.json-and-certs> <port>
"""
import base64, json, os, ssl, sys, threading, time, uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

DIR = sys.argv[1]
PORT = int(sys.argv[2])
LOCK = threading.Lock()
CFG = {}


def load():
    global CFG
    CFG = json.load(open(os.path.join(DIR, 'config.json')))   # re-read on every request: a test can change behaviour mid-run
STATE = {'tokens': {}, 'batches': {}, 'accepted': [], 'requests': [], 'tries': {}}


def save():
    with open(os.path.join(DIR, 'state.json'), 'w') as f:
        json.dump({k: v for k, v in STATE.items() if k != 'tokens'}, f, indent=1)


def adp_error(text, status='HTTP_BAD_REQUEST'):
    return {'wfnRestfulResponseType': status, 'resourceMessageInfoList': [{'resourceStatusCode': {'code': 'error'},
            'processMessageInfoList': [{'messageTypeCode': 'error', 'messageText': text}]}]}


class H(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, fmt, *a):
        sys.stderr.write('[mock] ' + (fmt % a) + '\n')

    def send(self, code, body=None, headers=None):
        raw = b'' if body is None else json.dumps(body).encode()
        self.send_response(code)
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        if body is not None:
            self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def body(self):
        n = int(self.headers.get('Content-Length') or 0)
        return self.rfile.read(n) if n else b''

    def note(self, what, **kw):
        with LOCK:
            STATE['requests'].append(dict(at=time.time(), what=what, rid=self.headers.get('X-Request-ID'), **kw))
            save()

    def authed(self):
        a = self.headers.get('Authorization', '')
        if not a.startswith('Bearer '):
            return False
        t = STATE['tokens'].get(a[7:])
        return bool(t and t > time.time())

    def do_POST(self):
        load()
        u = urlparse(self.path)
        if u.path == '/auth/oauth/v2/token':
            raw = self.body().decode()
            form = parse_qs(raw)
            a = self.headers.get('Authorization', '')
            cid = sec = None
            if a.startswith('Basic '):
                cid, _, sec = base64.b64decode(a[6:]).decode().partition(':')
            if form.get('grant_type', [''])[0] != 'client_credentials':
                self.note('token', ok=False, why='grant')
                return self.send(400, {'error': 'unsupported_grant_type'})
            if cid != CFG['client_id'] or sec != CFG['client_secret']:
                self.note('token', ok=False, why='client')
                return self.send(401, {'error': 'invalid_client', 'error_description': 'The given client credentials were not valid'})
            tok = uuid.uuid4().hex
            STATE['tokens'][tok] = time.time() + 3600
            self.note('token', ok=True)
            return self.send(200, {'access_token': tok, 'token_type': 'Bearer', 'expires_in': 3600, 'scope': 'api'})
        if u.path == '/events/payroll/v1/pay-data-input.modify':
            raw = self.body()
            if not self.authed():
                return self.send(401, {'error': 'invalid_token'})
            try:
                ev = json.loads(raw)['events'][0]['data']
                ctx = ev['eventContext']
                co = ctx['payrollGroupCode']['codeValue']
                batch = ctx['payrollProcessingJobID']
                payee = ev['transform']['payDataInput']['payeePayInputs'][0]
                aoid = payee['associateOID']
                prof = payee['payrollProfilePayInputs'][0]
                fn = prof['payrollFileNumber']
                pin = prof['payInputs'][0]
                mod = pin['_modificationTypeCode']
            except Exception as e:
                self.note('paydata', status=400, why='shape')
                return self.send(400, adp_error('Request is not valid: ' + type(e).__name__))
            key = aoid + '|' + co + '|' + batch
            with LOCK:
                STATE['tries'][fn] = STATE['tries'].get(fn, 0) + 1
                tries = STATE['tries'][fn]
            if fn in CFG.get('rate_files', []) and tries == 1:
                self.note('paydata', status=429, file=fn)
                return self.send(429, {'error': 'Too Many Requests'}, {'Retry-After': '2'})
            if fn in CFG.get('flaky_files', []) and tries == 1:
                self.note('paydata', status=503, file=fn)
                return self.send(503, adp_error('Service temporarily unavailable', 'HTTP_SERVICE_UNAVAILABLE'))
            worker = next((w for w in CFG['workers'] if w['associateOID'] == aoid), None)
            files = [wa.get('payrollFileNumber') for wa in (worker or {}).get('workAssignments', []) if wa.get('payrollGroupCode') == co]
            errs = []
            if co not in CFG['company_codes']:
                errs.append('payrollGroupCode: %s is invalid.' % co)
            if worker is None:
                errs.append('associateOID: %s is invalid.' % aoid)
            if fn not in files or fn in CFG.get('reject_files', []):
                errs.append('payrollFileNumber:%s is invalid.' % fn)
            for e in pin.get('earningInputs', []):
                if e['earningCode']['codeValue'] not in CFG['earning_codes']:
                    errs.append('earningCode: %s is invalid.' % e['earningCode']['codeValue'])
            for c in pin.get('codedHoursEarningInputs', []):
                if c['hoursEarningCode']['codeValue'] not in CFG['coded_codes']:
                    errs.append('codedHoursEarning: %s is invalid.' % c['hoursEarningCode']['codeValue'])
            if mod not in ('Add', 'Append'):
                errs.append('_modificationTypeCode is invalid.')
            if mod == 'Append' and (co + '|' + batch) not in STATE['batches']:
                errs.append('APPEND operation failed: payrollProcessingJobID %s is invalid.' % batch)
            if errs:
                self.note('paydata', status=400, file=fn, errors=errs)
                return self.send(400, {'wfnRestfulResponseType': 'HTTP_BAD_REQUEST', 'resourceMessageInfoList': [{'processMessageInfoList': [{'messageTypeCode': 'error', 'messageText': t} for t in errs]}]})
            with LOCK:
                STATE['batches'].setdefault(co + '|' + batch, 0)
                STATE['batches'][co + '|' + batch] += 1
                STATE['accepted'].append({'key': key, 'file': fn, 'mod': mod, 'rid': self.headers.get('X-Request-ID'), 'inputs': pin})
                dup = sum(1 for x in STATE['accepted'] if x['key'] == key)
            self.note('paydata', status=200, file=fn, mod=mod, copies=dup)
            if fn in CFG.get('slow_files', []) and tries == 1:
                time.sleep(60)   # saved, but the answer comes too late
            return self.send(200, {'events': [{'data': {'eventContext': ctx, 'output': {'payDataInput': ev['transform']['payDataInput']}}}]})
        self.send(404, {'error': 'not found'})

    def do_GET(self):
        load()
        u = urlparse(self.path)
        if u.path == '/hr/v2/workers':
            if not self.authed():
                return self.send(401, {'error': 'invalid_token'})
            q = parse_qs(u.query)
            top = int(q.get('$top', ['100'])[0])
            skip = int(q.get('$skip', ['0'])[0])
            page = CFG['workers'][skip:skip + top]
            self.note('workers', top=top, skip=skip, n=len(page))
            if not page:
                return self.send(204)
            return self.send(200, {'workers': page, 'meta': {'totalNumber': len(CFG['workers'])}})
        self.send(404, {'error': 'not found'})


ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
ctx.load_cert_chain(os.path.join(DIR, 'server.pem'), os.path.join(DIR, 'server.key'))
ctx.verify_mode = ssl.CERT_REQUIRED          # mutual TLS, like ADP
ctx.load_verify_locations(os.path.join(DIR, 'ca.pem'))
srv = ThreadingHTTPServer(('127.0.0.1', PORT), H)
srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
save()
print('mock ADP on https://127.0.0.1:%d' % PORT, flush=True)
srv.serve_forever()
