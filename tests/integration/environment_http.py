"""Exercise real PHP entry points on loopback with isolated SQLite auth fixtures.

The fixture router emulates trusted HTTPS termination and static URL mapping.
This does not validate Apache, FPM, MySQL migrations, or real provider calls.
"""
from pathlib import Path
from contextlib import ExitStack
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit
import hashlib
import http.client
import json
import os
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time

APP = Path(__file__).resolve().parents[2]
PHP = shutil.which('php')
if not PHP:
    raise SystemExit('PHP CLI is required')


def check(value, message):
    if not value:
        raise AssertionError(message)


class Assets(HTMLParser):
    def __init__(self):
        super().__init__(); self.urls = []
    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag in ('link', 'script'):
            value = values.get('href') if tag == 'link' else values.get('src')
            if value: self.urls.append(value)


class Application:
    def __init__(self, directory, environment, stack):
        self.environment = environment
        self.base = '/beta' if environment == 'beta' else ''
        self.token = hashlib.sha256(('fixture-' + environment).encode()).hexdigest()
        database = directory / (environment + '.sqlite')
        db = sqlite3.connect(database)
        db.executescript('''
            CREATE TABLE users(id INTEGER PRIMARY KEY, tenant_id INTEGER, role TEXT);
            CREATE TABLE api_keys(id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT);
            CREATE TABLE browser_sessions(token_hash TEXT PRIMARY KEY, api_key_id INTEGER, expires_at INTEGER, last_seen INTEGER);
            CREATE TABLE user_account_state(user_id INTEGER PRIMARY KEY, enabled INTEGER);
            CREATE TABLE account_sessions(token_hash TEXT PRIMARY KEY, user_id INTEGER, expires_at INTEGER, last_seen INTEGER);
        ''')
        db.execute("INSERT INTO users VALUES (1,1,'admin')")
        db.execute('INSERT INTO api_keys VALUES (1,1,?)', (hashlib.sha256(self.token.encode()).hexdigest(),))
        db.commit(); db.close()
        config = directory / (environment + '.php')
        config.write_text("<?php return ['dsn'=>'sqlite:" + str(database) + "','user'=>'','password'=>'','physical_control'=>['enabled'=>true]];")
        router = directory / (environment + '-router.php')
        router.write_text("<?php\n$_SERVER['HTTPS']='on';\n$root=" + json.dumps(str(APP / 'public')) + ";\n$base=" + json.dumps(self.base) + ";\n" + r'''
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$relative = $base === '' ? $path : (str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : null);
if ($relative === '/manifest.php') { require $root . '/manifest.php'; return; }
if (is_string($relative) && $relative !== '/' && $relative !== '/app.html' && !str_contains($relative, '..') && !str_contains($relative, '\\')) {
    $file = $root . $relative;
    if (is_file($file) && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
        header('Content-Type: application/octet-stream'); readfile($file); return;
    }
}
require $root . '/index.php';
''')
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0)); self.port = sock.getsockname()[1]
        env = os.environ.copy()
        env.update(CLIMATE_ENVIRONMENT=environment, CLIMATE_BASE_PATH=self.base, CLIMATE_CONFIG=str(config))
        self.process = subprocess.Popen([PHP, '-S', f'127.0.0.1:{self.port}', '-t', str(APP / 'public'), str(router)], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        stack.callback(self.close)
        for _ in range(100):
            try:
                self.request(self.base + '/'); break
            except (ConnectionError, OSError): time.sleep(0.05)
        else: raise RuntimeError('PHP fixture did not start')

    def close(self):
        self.process.terminate()
        try: self.process.wait(timeout=5)
        except subprocess.TimeoutExpired: self.process.kill(); self.process.wait(timeout=5)

    def request(self, path, method='GET', token=None, cookie=None):
        conn = http.client.HTTPConnection('127.0.0.1', self.port, timeout=5)
        headers = {'Host':'climate.example.test', 'Origin':'https://climate.example.test', 'X-Climate-CSRF':'1', 'Content-Type':'application/json'}
        if token: headers['Authorization'] = 'Bearer ' + token
        if cookie: headers['Cookie'] = cookie
        conn.request(method, path, '{"remember":true}' if method == 'POST' else None, headers)
        response = conn.getresponse(); result = response.status, dict(response.getheaders()), response.read()
        conn.close(); return result


with tempfile.TemporaryDirectory(prefix='climate-http-') as name, ExitStack() as stack:
    directory = Path(name)
    apps = {name: Application(directory, name, stack) for name in ('production', 'beta')}
    cookies = {}
    for name, app in apps.items():
        status, headers, body = app.request(app.base + '/')
        check(status == 200 and b'Climate Gateway' in body, name + ' app entry')
        check(headers.get('X-Climate-Environment') == name, name + ' routing header')
        parser = Assets(); parser.feed(body.decode())
        for asset in parser.urls:
            target = urlsplit(urljoin('https://climate.example.test' + app.base + '/', asset)).path
            check(not app.base or target.startswith(app.base + '/'), 'Beta asset escaped its base path')
            check(app.request(target)[0] == 200, 'Asset unavailable: ' + target)
        check(app.request(app.base + '/app.html')[0] == 200, 'Explicit app entry')
        status, headers, body = app.request(app.base + '/manifest.php')
        check(status == 200 and headers.get('Content-Type', '').startswith('application/manifest+json'), name + ' manifest content type')
        check(headers.get('X-Climate-Environment') == name, name + ' manifest environment')
        manifest = json.loads(body)
        check(manifest['id'] == app.base + '/', name + ' manifest identity')
        check(manifest['name'] == ('Climate Gateway Beta' if name == 'beta' else 'Climate Gateway'), name + ' manifest display name')
        check(manifest['start_url'] == manifest['scope'] == './', name + ' manifest URL scope')
        check(app.request(app.base + '/manifest.php', 'POST')[0] == 405, 'Manifest allowed write method')
        status, _, body = app.request(app.base + '/manifest.php', 'HEAD')
        check(status == 200 and body == b'', 'Manifest HEAD response')
        status, headers, _ = app.request(app.base + '/api/v1/session')
        check(status == 401 and headers.get('X-Climate-Environment') == name, 'Unauthenticated session and context')
        status, headers, _ = app.request(app.base + '/api/v1/session', 'POST', token=app.token)
        check(status == 200, name + ' session creation')
        cookie = headers.get('Set-Cookie', '')
        expected = '__Secure-climate_beta_session=' if name == 'beta' else '__Host-climate_production_session='
        check(cookie.startswith(expected), name + ' session cookie name')
        check('path=' + app.base + '/' in cookie.lower(), name + ' session cookie path')
        for flag in ('secure', 'httponly', 'samesite=strict'): check(flag in cookie.lower(), name + ' cookie flag ' + flag)
        cookies[name] = cookie.split(';')[0]
        check(app.request(app.base + '/api/v1/session', cookie=cookies[name])[0] == 200, name + ' session round trip')
        other = apps['beta' if name == 'production' else 'production']
        check(app.request(app.base + '/api/v1/session', token=other.token)[0] == 401, 'Cross-database API key accepted')
    beta = apps['beta']
    for target in ('/', '/api/v1/session', '/betamax/', '/beta2/api/v1/session'):
        check(beta.request(target)[0] == 404, 'Beta accepted out-of-prefix route ' + target)
    status, headers, _ = beta.request('/beta?view=devices')
    check(status == 308 and headers.get('Location') == '/beta/?view=devices', 'Beta canonical redirect')
    for name, app in apps.items():
        other = 'beta' if name == 'production' else 'production'
        check(app.request(app.base + '/api/v1/session', cookie=cookies[other])[0] == 401, 'Cross-environment cookie accepted')
    status, _, body = beta.request('/beta/api/v1/control', 'PUT', token=beta.token)
    check(status == 403 and json.loads(body)['title'] == 'Physical control disabled', 'Beta physical control bypass')
print('Real PHP HTTP fixture passed: headers, assets, production/beta manifests, prefix routing, cookies, independent auth and beta control')
