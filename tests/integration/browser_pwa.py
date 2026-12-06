"""Real loopback Chromium PWA checks; simulated API, never a live gateway."""
from pathlib import Path
from http.server import ThreadingHTTPServer, SimpleHTTPRequestHandler
from threading import Thread
from playwright.sync_api import sync_playwright, expect
import json, os, subprocess

root = Path(__file__).resolve().parents[2] / 'public'
seen = []
class Handler(SimpleHTTPRequestHandler):
    def __init__(self,*args,**kwargs): super().__init__(*args,directory=str(root),**kwargs)
    def log_message(self,*args): pass
    def do_GET(self):
        if self.path.startswith('/beta/api/'): return self.api()
        if not self.path.startswith('/beta/'): return self.send_error(404)
        self.path=self.path[len('/beta'):]
        if self.path == '/': self.path='/app.html'
        if self.path == '/manifest.php':
            # Execute the actual manifest endpoint; the API remains mocked.
            body=subprocess.check_output(['php',str(root/'manifest.php')],env={**os.environ,'CLIMATE_ENVIRONMENT':'beta','CLIMATE_BASE_PATH':'/beta'})
            self.send_response(200);self.send_header('Content-Type','application/manifest+json');self.end_headers();self.wfile.write(body);return
        return super().do_GET()
    def do_POST(self): self.api()
    def do_DELETE(self): self.api()
    def api(self):
        body=json.loads(self.rfile.read(int(self.headers.get('Content-Length',0))) or b'{}')
        path=self.path[len('/beta'):].split('?')[0];signed='__Secure-climate_beta_session=fixture' in self.headers.get('Cookie','');data={};status=200;cookie=None
        seen.append((self.command,path,body))
        if path=='/api/v1/auth/options': data={'passkeys_available':False}
        elif path in ['/api/v1/session','/api/v1/auth/password'] and self.command=='POST':
            cookie='__Secure-climate_beta_session=fixture; Path=/beta/; Secure; HttpOnly; SameSite=Strict'+('; Max-Age=2592000' if body.get('remember',True) else '')
            data={'status':'connected'}
        elif path=='/api/v1/session' and self.command=='DELETE': cookie='__Secure-climate_beta_session=; Path=/beta/; Secure; HttpOnly; SameSite=Strict; Max-Age=0'
        elif not signed: status=401
        elif path=='/api/v1/user/preferences': data={'role':'viewer','interface_mode':'user'}
        elif path=='/api/v1/inventory': data={'homes':[]}
        elif path=='/api/v1/providers/hap/status': data=[]
        self.send_response(status);self.send_header('Content-Type','application/json');self.send_header('Cache-Control','no-store')
        if cookie:self.send_header('Set-Cookie',cookie)
        self.end_headers();self.wfile.write(json.dumps({'data':data} if status==200 else {'title':'Authentication required'}).encode())
server=ThreadingHTTPServer(('127.0.0.1',0),Handler);Thread(target=server.serve_forever,daemon=True).start()
url=f'http://127.0.0.1:{server.server_port}/beta/'
try:
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
        context=browser.new_context(viewport={'width':390,'height':844},is_mobile=True,has_touch=True)
        page=context.new_page();errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        page.goto(url);expect(page.locator('#auth-form')).to_be_visible()
        expect(page.locator('#deployment-label')).to_be_visible();expect(page.locator('#deployment-label')).to_have_text('Beta · physical control disabled')
        page.evaluate('navigator.serviceWorker.ready');page.wait_for_function('navigator.serviceWorker.controller !== null')
        assert page.evaluate('navigator.serviceWorker.ready.then(r=>new URL(r.scope).pathname)')=='/beta/'
        manifest=page.evaluate("fetch(document.querySelector('link[rel=manifest]').href).then(r=>r.json())")
        assert manifest['display']=='standalone' and manifest['start_url']=='./' and manifest['scope']=='./' and manifest['id']=='/beta/'
        assert all(page.evaluate('(u)=>fetch(u).then(r=>r.ok)',i['src']) for i in manifest['icons'])
        # Check actual Chrome manifest/installability diagnostics where supported.
        cdp=context.new_cdp_session(page)
        try: print('Chromium installability:',cdp.send('Page.getInstallabilityErrors'))
        except Exception as e: print('Installability diagnostics unavailable:',str(e))
        page.locator('#mobile-menu').click();expect(page.locator('#install-app')).to_be_visible()
        # Test fallback instructions with a browser without an install prompt, if available.
        page.evaluate("window.dispatchEvent(new Event('appinstalled'))");expect(page.locator('#install-app')).to_be_hidden()
        page.locator('#api-key-login summary').click();page.locator('#key').fill('a'*64);page.locator('#connect').click()
        expect(page.locator('#auth-form')).to_be_hidden();assert any(m=='POST' and path=='/api/v1/session' and b=={'remember':True} for m,path,b in seen)
        assert page.locator('#key').input_value()=='' and not page.evaluate("document.cookie.includes('climate_beta_session')")
        assert context.cookies()[0]['httpOnly'] and context.cookies()[0]['expires']>0 and context.cookies()[0]['path']=='/beta/'
        page.reload();expect(page.locator('#auth-form')).to_be_hidden()
        assert page.evaluate('caches.keys()')==[]
        # Private API requests bypass the worker; offline navigation has no private data.
        context.set_offline(True)
        page.goto(url);expect(page.locator('h1')).to_have_text('Climate Gateway is offline')
        assert page.evaluate('caches.keys()')==[]
        context.set_offline(False);page.goto(url);expect(page.locator('#auth-form')).to_be_hidden()
        page.locator('#mobile-menu').click();page.locator('#disconnect').click();expect(page.locator('#auth-form')).to_be_visible()
        assert not any(c['name']=='__Secure-climate_beta_session' for c in context.cookies())
        page.locator('#remember-login').uncheck();page.locator('#login-email').fill('test@example.test');page.locator('#login-password').fill('example-password-long');page.locator('#password-connect').click();expect(page.locator('#auth-form')).to_be_hidden()
        assert any(path=='/api/v1/auth/password' and b.get('remember') is False for m,path,b in seen)
        assert context.cookies()[0]['expires']==-1
        assert not errors,errors
        print('PWA browser fixture passed: manifest, service worker, API-key persistence, reload, offline, logout, session-only password (mock API).')
        browser.close()
finally: server.shutdown()
