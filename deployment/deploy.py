#!/usr/bin/env python3
"""Versioned Climate Control deployment hook; invoked from verified private staging."""
from __future__ import annotations

import argparse
import contextlib
import datetime as dt
import fcntl
import getpass
import grp
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import signal
import shutil
import socket
import stat
import struct
import subprocess
import sys
import tarfile
import tempfile
import time
from urllib.parse import urlsplit

BASE = Path('/var/www/vhosts/tado-gateway/by-chatgpt/httpdocs')
PRIVATE = Path('/etc/climate-control')
STATE = Path('/var/lib/climate-control')
BACKUPS = Path('/var/backups/climate-control')
APACHE = Path('/etc/apache2/climate-control')
UNIT_DIR = Path('/etc/systemd/system')
LEGACY_UNITS = ['climate-gateway-monitor.timer','climate-gateway-monitor.service','climate-gateway-hap-monitor.timer','climate-gateway-hap-monitor.service','climate-gateway-hap.service']
ENVIRONMENTS = ('production','beta')
VERSION = re.compile(r'0\.\d+\.\d+(?:\.\d+)?(?:-dev)?\Z')
IDENTIFIER = re.compile(r'[A-Za-z][A-Za-z0-9_]{0,47}\Z')


class Failure(RuntimeError):
    pass


def fail(message):
    raise Failure(message)


def read_json(path):
    return json.loads(Path(path).read_text())


def sha256_file(path):
    value=hashlib.sha256()
    with Path(path).open('rb') as stream:
        for chunk in iter(lambda:stream.read(1024*1024),b''): value.update(chunk)
    return value.hexdigest()


def atomic_write(path, data, mode=0o600):
    path=Path(path); path.parent.mkdir(parents=True,exist_ok=True)
    fd,name=tempfile.mkstemp(prefix='.'+path.name+'.',dir=path.parent)
    try:
        os.fchmod(fd,mode)
        with os.fdopen(fd,'wb') as stream:
            stream.write(data.encode() if isinstance(data,str) else data); stream.flush(); os.fsync(stream.fileno())
        os.replace(name,path)
    finally:
        with contextlib.suppress(FileNotFoundError): os.unlink(name)


def atomic_symlink(path,target):
    path=Path(path)
    if path.exists() and not path.is_symlink(): fail(f'Refusing to replace non-symlink {path}')
    temporary=path.parent/('.'+path.name+'.'+secrets.token_hex(6))
    temporary.symlink_to(target); os.replace(temporary,path)


def root_protected(path, directory=False):
    path=Path(path)
    s=path.stat()
    if s.st_uid!=0 or s.st_mode&0o022: fail(f'Expected root-owned protected path: {path}')
    if directory and not stat.S_ISDIR(s.st_mode): fail(f'Expected directory: {path}')
    if not directory and not stat.S_ISREG(s.st_mode): fail(f'Expected regular file: {path}')


def migration_count(app):
    names=sorted(p.name for p in (Path(app)/'migrations').glob('*.sql'))
    if not names or names!=[f'{n:03}.sql' for n in range(1,len(names)+1)]: fail('Migration files must be a complete consecutive sequence')
    return len(names)


def package_info(root,target):
    root=Path(root).resolve()
    manifest=read_json(root/'release.json')
    version=manifest.get('version','')
    if not VERSION.fullmatch(version) or target not in manifest.get('targets',[]): fail('Package version/target mismatch')
    app=root/'application'
    for required in ['public/index.php','src/Core.php','src/Environment.php','bin/migrate.php','config.example.php']:
        if not (app/required).is_file(): fail(f'Application missing {required}')
    count=migration_count(app)
    if target=='production' and version=='0.5.22-dev' and count!=12: fail('Production baseline must have migrations 001–012')
    return {'root':str(root),'application':str(app),'version':version,'schema':count}


def parse_vhosts(text,base):
    """Return ONLY VirtualHost blocks whose literal DocumentRoot is our public link."""
    found=[]
    for match in re.finditer(r'(?ims)^\s*<VirtualHost\b[^>]*>.*?^\s*</VirtualHost\s*>',text):
        body=match.group()
        roots=re.findall(r'(?im)^\s*DocumentRoot\s+["\']?([^\s"\']+)["\']?\s*(?:#.*)?$',body)
        if str(base/'public') not in [r.rstrip('/') for r in roots]: continue
        if len(roots)!=1: fail('Ambiguous DocumentRoot in Climate Gateway virtual host')
        if re.search(r'(?im)^\s*ProxyPass(?:Match)?\s',body): fail('Existing ProxyPass needs an explicit reviewed Apache integration')
        if re.search(r'(?im)^\s*Alias(?:Match)?\s+["\']?/beta(?:[/"\'\s]|$)',body): fail('Existing /beta Alias conflicts with the environment split')
        found.append(match.span())
    return found


def insert_include(text,base,include):
    if f'Include "{include}"' in text or f'IncludeOptional "{include}"' in text: return text
    blocks=parse_vhosts(text,base)
    if not blocks: fail('No matching Climate Gateway virtual host')
    for start,end in reversed(blocks):
        body=text[start:end]
        # A maintenance rule at the end could be bypassed by an earlier [L]
        # server rewrite. Put its include before every existing server rule.
        first_end=body.index('>')+1
        gate='\n    Include "'+str(include.parent/'maintenance.conf')+'"\n'
        body=body[:first_end]+gate+body[first_end:]
        closing=re.search(r'(?im)^\s*</VirtualHost\s*>',body)
        assert closing
        insert='    # Managed Climate Control routing; original TLS and host settings retained.\n    Include "'+str(include)+'"\n'
        body=body[:closing.start()]+insert+body[closing.start():]
        text=text[:start]+body+text[end:]
    return text


def env_values(target,base):
    return {
        'CLIMATE_CONFIG':str(PRIVATE/target/'config.php'),
        'CLIMATE_ENVIRONMENT':target,
        'CLIMATE_BASE_PATH':'/beta' if target=='beta' else '',
        'CLIMATE_HAP_STATE':str(STATE/target/'hap'),
        'CLIMATE_HAP_SOCKET':f'/run/climate-control-{target}-hap/control.sock',
        'CLIMATE_MONITOR_STATE':str(STATE/target/'monitor'),
        'CLIMATE_PASSKEY_AUTOLOAD':str(STATE/target/'passkeys/vendor/autoload.php'),
    }


def render_pool(target,php_version,base):
    # PHP-FPM 8.2 rejects an empty quoted env[] value. The application
    # derives the root path from CLIMATE_ENVIRONMENT when this is omitted.
    environment='\n'.join(f'env[{name}] = "{value}"' for name,value in env_values(target,base).items() if value != '')
    return f'''[climate-control-{target}]
user = www-data
group = www-data
listen = /run/php/climate-control-{target}.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 15s
pm.max_requests = 500
request_terminate_timeout = 300s
clear_env = yes
catch_workers_output = yes
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
{environment}
'''


def render_routes(base):
    value=f'''# Managed by climate-control-upgrade. Do not edit release paths here.
RedirectMatch 308 ^/beta$ /beta/
Alias "/beta/" "{base}/beta/current/public/"
'''
    for target in ENVIRONMENTS:
        prefix='/beta/' if target=='beta' else '/'
        # Both lexical and canonical paths are covered because Apache deployments
        # differ in where they resolve the immutable current/public symlink.
        escaped=re.escape(str(base/target/'releases'))
        paths=[f'<Directory "{base}/{target}/current/public">',f'<DirectoryMatch "^{escaped}/[^/]+/public(?:/.*)?$">']
        if target=='production': paths.insert(0,f'<Directory "{base}/public">')
        for opening in paths:
            closing='</DirectoryMatch>' if opening.startswith('<DirectoryMatch') else '</Directory>'
            value+=f'''{opening}
    Options -Indexes +FollowSymLinks -MultiViews
    AllowOverride None
    Require all granted
    DirectoryIndex index.php
    CGIPassAuth On
    AddType application/manifest+json .webmanifest
    AddType text/javascript .js
    FallbackResource {prefix}index.php
    <FilesMatch "\\.php$">
        SetHandler "proxy:unix:/run/php/climate-control-{target}.sock|fcgi://localhost"
    </FilesMatch>
{closing}
'''
    return value


def render_gate(target=None):
    if target is None: return '# No Climate Control maintenance gate.\n'
    condition=''
    if target=='production': condition='RewriteCond %{REQUEST_URI} !^/beta(?:/|$)\n'
    elif target=='beta': condition='RewriteCond %{REQUEST_URI} ^/beta(?:/|$)\n'
    elif target!='all': fail('Invalid maintenance target')
    return 'RewriteEngine On\n'+condition+'RewriteRule ^ - [R=503,L]\nErrorDocument 503 "Climate Control maintenance"\n'


def render_units(target,base,php,venv):
    values=env_values(target,base)
    environment='\n'.join(f'Environment="{name}={value}"' for name,value in values.items())
    prefix=f'climate-control-{target}'
    app=base/target/'current'
    common=f'''User=www-data
Group=www-data
UMask=0077
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
{environment}
'''
    timer='''[Timer]
OnBootSec=60s
OnUnitInactiveSec=60s
AccuracySec=1s
[Install]
WantedBy=timers.target
'''
    result={
        prefix+'-monitor.service':f'''[Unit]
Description=Climate Control {target} Cloud monitoring
After=network-online.target mysql.service
[Service]
Type=oneshot
{common}StateDirectory=climate-control/{target}/monitor
StateDirectoryMode=0700
ExecStart={php} {app}/bin/monitor.php
TimeoutStartSec=300
''',
        prefix+'-monitor.timer':f'[Unit]\nDescription=Climate Control {target} Cloud monitoring schedule\n'+timer,
    }
    if venv:
        result[prefix+'-p1.service']=f'''[Unit]
Description=Climate Control {target} P1 stream collector
After=network-online.target
Wants=network-online.target
[Service]
Type=simple
{common}RuntimeDirectory={prefix}-p1 climate-control-p1-shared
RuntimeDirectoryMode=0700
RuntimeDirectoryPreserve=yes
ExecStart={venv}/bin/python {app}/services/p1/service.py
Restart=on-failure
RestartSec=5
[Install]
WantedBy=multi-user.target
'''
        result[prefix+'-monitor.service']=result[prefix+'-monitor.service'].replace('After=network-online.target mysql.service',f'After=network-online.target mysql.service {prefix}-p1.service\nWants={prefix}-p1.service')
        result[prefix+'-hap.service']=f'''[Unit]
Description=Climate Control {target} local HAP
After=network-online.target
Wants=network-online.target
[Service]
Type=simple
{common}StateDirectory=climate-control/{target}/hap
StateDirectoryMode=0700
RuntimeDirectory={prefix}-hap
RuntimeDirectoryMode=0750
ExecStart={venv}/bin/python {app}/services/hap/service.py
Restart=on-failure
RestartSec=5
[Install]
WantedBy=multi-user.target
'''
        result[prefix+'-hap-monitor.service']=f'''[Unit]
Description=Climate Control {target} local HAP observation
After={prefix}-hap.service mysql.service
[Service]
Type=oneshot
{common}ExecStart={php} {app}/bin/hap-monitor.php
TimeoutStartSec=300
'''
        result[prefix+'-hap-monitor.timer']=f'[Unit]\nDescription=Climate Control {target} HAP monitoring schedule\n'+timer
    return result


class Runner:
    def __init__(self): self.log=None

    def run(self,args,*,input=None,env=None,allowed=(0,),timeout=120):
        data=input.encode() if isinstance(input,str) else input
        result=subprocess.run([str(x) for x in args],input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,timeout=timeout)
        if result.returncode not in allowed:
            # SQL errors can echo statements containing newly generated passwords.
            # Never include subprocess input or stdout/stderr in a terminal error.
            if self.log:
                with self.log.open('ab') as stream:
                    stream.write((f'Command failure: {Path(str(args[0])).name}; status {result.returncode}\n').encode()); stream.write(result.stderr+b'\n')
            fail(f'{Path(str(args[0])).name} failed (status {result.returncode}).'+(f' See private log {self.log}.' if self.log else ' Check its configuration and credentials.'))
        return result.stdout.decode(errors='replace')


def has_process_privilege(grants):
    for privileges in re.findall(r'(?im)^GRANT (.+?) ON \*\.\* TO ',grants):
        if privileges.strip().upper()=='ALL PRIVILEGES' or 'PROCESS' in {p.strip().upper() for p in privileges.split(',')}: return True
    return False


def expected_database(inventory,target):
    """Use the recorded environment identity without ever inventing a reset.

    Older split installations used tado_gateway_chatgpt for beta. The one-time
    fresh installation uses tado_gateway_beta. Both are supported for ordinary,
    data-preserving upgrades, but an arbitrary database name is never accepted.
    """
    value=inventory.get('environments',{}).get(target,{}).get('database')
    if value is None:
        if inventory.get('installation_mode')=='fresh-start': fail('Fresh installation record is missing its database identity')
        value='tado_gateway_production' if target=='production' else 'tado_gateway_chatgpt'
    allowed={'tado_gateway_production'} if target=='production' else {'tado_gateway_chatgpt','tado_gateway_beta'}
    if value not in allowed: fail('Recorded environment database identity is outside the supported installation scope')
    return value


class Engine:
    def __init__(self,args,runner=None):
        self.args=args; self.runner=runner or Runner(); self.base=Path(args.base)
        self.package=Path(__file__).resolve().parents[1]
        self.helper=self.package/'deployment/db-tools.php'
        self.info={}; self.metadata={}; self.vhosts={}; self.saved={}; self.units={}; self.changed_database=False
        self.existing_database_changed=False; self.runtime_resumed=False; self.original_links={}
        self.already_installed=False
        self.venv=None
        self.backup=None; self.admin_temp=None; self.mysql_prefix=[]; self.dump_prefix=[]
        self.mysql=shutil.which('mysql'); self.dump=shutil.which('mysqldump'); self.php=shutil.which('php')
        self.phase='preflight'; self.inventory={}

    def command(self,args,**kwargs): return self.runner.run(args,**kwargs)

    def sql(self,sql,*,raw=False):
        return self.command([self.mysql,*self.mysql_prefix,'--batch','--skip-column-names',*(['--raw'] if raw else [])],input=sql)

    def helper_call(self,mode,*args,input=None):
        return self.command([self.php,self.helper,mode,*args],input=json.dumps(input) if input is not None else None)

    def metadata_for(self,config): return json.loads(self.helper_call('inspect',config))

    def unit_status(self,name):
        active=self.command(['systemctl','is-active',name],allowed=(0,1,3,4)).strip()
        enabled=self.command(['systemctl','is-enabled',name],allowed=(0,1,3,4)).strip()
        return {'active':active=='active','enabled':enabled=='enabled','state':active}

    def environment(self,target):
        result={k:v for k,v in os.environ.items() if not k.startswith('CLIMATE_') and k not in ('STATE_DIRECTORY','MYSQL_PWD','PHPRC','PHP_INI_SCAN_DIR')}
        result.update(env_values(target,self.base)); return result

    def db_auth(self):
        if self.admin_temp:
            return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')
        prefix=[]
        if self.args.db_login_path:
            if not re.fullmatch(r'[A-Za-z0-9_.-]{1,64}',self.args.db_login_path): fail('Invalid MySQL login path')
            prefix.append('--login-path='+self.args.db_login_path)
        if self.args.db_host: prefix.append('--host='+self.args.db_host)
        if self.args.db_user: prefix.append('--user='+self.args.db_user)
        if self.args.db_port: prefix.append('--port='+str(self.args.db_port))
        self.mysql_prefix=prefix; self.dump_prefix=list(prefix)
        try: return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')
        except Failure:
            if not self.args.apply or not sys.stdin.isatty() or self.args.db_login_path:
                fail('MySQL administrator login failed. Use --db-login-path NAME, or --db-host 127.0.0.1 --db-user root on an interactive --apply run. No deployment changes were made.')
            password=getpass.getpass('MySQL administrator password: ')
            if any(c in password for c in ('\x00','\n','\r')): fail('Unsupported password characters')
            fd,path=tempfile.mkstemp(prefix='climate-control-db-',dir='/run'); os.fchmod(fd,0o600)
            with os.fdopen(fd,'w') as stream:
                escaped=password.replace('\\','\\\\').replace('"','\\"')
                fields=self.metadata['beta' if self.args.initialize else self.args.target]['dsn_fields']
                endpoint=self.args.db_host or fields.get('host','localhost')
                stream.write('[client]\npassword="'+escaped+'"\nhost='+endpoint+'\nuser='+(self.args.db_user or 'root')+'\n')
                if self.args.db_port or fields.get('port'): stream.write('port='+str(self.args.db_port or fields['port'])+'\n')
            password=''; self.admin_temp=Path(path)
            self.mysql_prefix=['--defaults-file='+path,*prefix]; self.dump_prefix=list(self.mysql_prefix)
            return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')

    def preflight(self):
        a=self.args
        self.already_installed=False
        self.venv=None
        self.info={}; self.metadata={}; self.vhosts={}; self.units={}; self.inventory={}
        if os.geteuid()!=0: fail('Run the deployment plan/apply as root so private configuration can be checked')
        if not self.base.is_absolute() or re.search(r'[\s"\'\\;$]',str(self.base)): fail('Base path must be an absolute simple path')
        if self.base.resolve()!=self.base: fail('Deployment base must not be a symlink')
        root_protected(self.base,directory=True)
        if not VERSION.fullmatch(a.version): fail('Invalid release version')
        for program in ['php','mysql','mysqldump','systemctl','apache2ctl','curl','runuser']:
            if not shutil.which(program): fail(f'Missing dependency: {program}; no automatic package changes are made')
        self.command(['apache2ctl','configtest'])
        modules=self.command(['apache2ctl','-M'])
        for module in ['rewrite_module','headers_module','proxy_fcgi_module','alias_module','dir_module','mime_module','authz_core_module']:
            if module not in modules: fail(f'Apache module required: {module}')
        self.php_version=self.command([self.php,'-r','if(PHP_VERSION_ID>=80200 && extension_loaded("pdo_mysql") && extension_loaded("curl") && extension_loaded("sodium") && extension_loaded("openssl") && defined("PASSWORD_ARGON2ID")){echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;exit(0);}exit(1);']).strip()
        if not re.fullmatch(r'8\.[234]',self.php_version): fail('A matching supported PHP CLI/FPM 8.2–8.4 pair is required')
        self.fpm=shutil.which('php-fpm'+self.php_version)
        if not self.fpm or not Path('/etc/php',self.php_version,'fpm/pool.d').is_dir(): fail('Matching PHP-FPM binary and pool directory missing')
        self.command([self.fpm,'-t'])
        self.info[a.target]=package_info(self.package,a.target)
        if self.info[a.target]['version']!=a.version: fail('Requested version differs from staged manifest')
        if a.initialize:
            if a.target!='production' or not a.beta_release: fail('Initialization requires production package plus --beta-release')
            self.info['beta']=package_info(a.beta_release,'beta')
            for path in [PRIVATE/'deployment.json',PRIVATE/'production',PRIVATE/'beta',STATE/'production',STATE/'beta',self.base/'production',self.base/'beta',APACHE/'routes.conf']:
                if path.exists() or path.is_symlink(): fail(f'Existing or partial split at {path}; inspect it before initialization')
            config=Path(a.legacy_config); root_protected(config)
            self.metadata['beta']=self.metadata_for(config)
            if self.metadata['beta']['database']!='tado_gateway_chatgpt': fail('Legacy config does not select expected beta database tado_gateway_chatgpt')
            root_protected(self.metadata['beta']['key_file'])
            self.metadata['production']={'database':'tado_gateway_production','database_user':'climate_production'}
            self.legacy_release=(self.base/'public').resolve().parent
            if not (self.base/'public').is_symlink() or not (self.base/'climate-gateway').is_symlink(): fail('Expected legacy public and climate-gateway symlinks')
            if (self.base/'climate-gateway').resolve()!=self.legacy_release or self.legacy_release.parent!=self.base: fail('Legacy release symlinks disagree or point outside base')
            if not (self.legacy_release/'bin/migrate.php').is_file(): fail('Legacy release is incomplete')
            # Validate the existing DB using the verified staged source, never
            # execute the old live application tree as root during preflight.
            self.command([self.php,Path(self.info['beta']['application'])/'bin/migrate.php','--check'],env={**self.environment('beta'),'CLIMATE_CONFIG':str(config)})
            self.selected_units=list(LEGACY_UNITS)
        else:
            if (PRIVATE/'deployment.json').is_symlink(): fail('Deployment record must not be a symlink')
            root_protected(PRIVATE/'deployment.json')
            self.inventory=read_json(PRIVATE/'deployment.json')
            if self.inventory.get('base')!=str(self.base): fail('Installed deployment base does not match request')
            if self.inventory.get('php_version')!=self.php_version: fail('PHP CLI/FPM version changed since the split; migrate the dedicated pools before upgrading applications')
            for name,value in self.inventory.get('connection_defaults',{}).items():
                if name in ('db_login_path','db_host','db_user','db_port','health_url','health_address','ca_file') and getattr(a,name) is None:
                    setattr(a,name,value)
            root_protected(PRIVATE/a.target/'config.php')
            self.metadata[a.target]=self.metadata_for(PRIVATE/a.target/'config.php')
            expected=expected_database(self.inventory,a.target)
            if self.metadata[a.target]['database']!=expected: fail('Environment database identity mismatch')
            installed=self.inventory['environments'][a.target]
            if version_key(a.version)<version_key(installed['version']): fail('Automatic version/schema downgrade is prohibited; use the recorded recovery procedure')
            if self.info[a.target]['schema']<installed['schema']: fail('Automatic schema downgrade is prohibited')
            if self.validate_current_installation():
                self.already_installed=True
                self.info[a.target]['installed']=installed['installed']
                self.find_vhosts()
                self.http_probe(a.target)
                return {'operation':'verify-and-repair','environment':a.target,'version':a.version,'installed':installed['installed'],'package_sha256':a.package_sha256,'status':'exact package is active; apply verifies schema and repairs missing monitoring units or HAP runtime without reinstalling application data'}
            self.selected_units=[f'climate-control-{a.target}-'+suffix for suffix in ['monitor.timer','monitor.service','hap-monitor.timer','hap-monitor.service','hap.service','p1.service']]
        server_uuid,server_version=self.db_auth()
        if not re.match(r'^8\.(0|4)\.',server_version): fail('This deployment requires the existing MySQL/Percona 8.0 or 8.4 server')
        if not has_process_privilege(self.sql('SHOW GRANTS FOR CURRENT_USER();')):
            fail('The MySQL administrator login must have a direct global PROCESS privilege (or ALL PRIVILEGES) so in-flight application connections cannot be hidden from the drain check')
        for target,meta in self.metadata.items():
            if target=='production' and a.initialize: continue
            if meta['server_uuid']!=server_uuid: fail('Administrator login and application point to different database servers')
            if not IDENTIFIER.fullmatch(meta['database']): fail('Unsupported database identifier')
            if not re.fullmatch(r'[A-Za-z0-9_.-]{1,32}',meta['database_user']): fail('Unsupported application database username')
        if a.initialize:
            fields=self.metadata['beta']['dsn_fields']
            host=fields.get('host','localhost')
            if host not in ('localhost','127.0.0.1','::1') and 'unix_socket' not in fields: fail('Automatic fresh production creation requires a local database; remote DB user grants need manual setup')
            self.production_dbhost=host
            if self.sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='tado_gateway_production';").strip()!='0': fail('Fresh production database already exists')
            if self.sql("SELECT COUNT(*) FROM mysql.user WHERE User='climate_production';").strip()!='0': fail('Fresh production database user already exists')
        self.venv=None
        legacy_hap=Path('/var/lib/climate-gateway/hap')
        existing_hap=a.initialize and any(self.unit_status(name)['active'] for name in self.selected_units if name.endswith('-hap.service'))
        hap_requested=a.with_hap or existing_hap or (a.initialize and legacy_hap.is_dir())
        # Ordinary upgrades provision HAP in the selected environment automatically.
        if not a.initialize:
            self.venv=STATE/a.target/'hap-venv'
            hap_requested=False
        if hap_requested:
            self.venv=Path('/var/lib/climate-gateway/hap-venv')
            if not (self.venv/'bin/python').is_file(): fail('Existing HAP dependency environment missing; install its pinned dependencies before --with-hap')
            root_protected(self.venv,directory=True)
            self.command([self.venv/'bin/python','-c','import aiohomekit'])
        if a.initialize:
            for tree in [legacy_hap,Path('/var/lib/climate-gateway/passkeys')]:
                if tree.is_dir():
                    for path in tree.rglob('*'):
                        if path.is_symlink() or not(path.is_file() or path.is_dir()): fail(f'Unsupported special file in legacy state: {path}')
        self.find_vhosts()
        self.http_probe(a.target,legacy=a.initialize)
        listed=self.command(['systemctl','list-units','--all','--no-legend','--plain']).splitlines()
        allowed=set(LEGACY_UNITS)
        allowed.update(f'climate-control-{target}-'+suffix for target in ENVIRONMENTS for suffix in ['monitor.timer','monitor.service','hap-monitor.timer','hap-monitor.service','hap.service','p1.service'])
        unknown=[]
        for line in listed:
            parts=line.split()
            if parts and parts[0].startswith(('climate-gateway','climate-control')) and parts[0].endswith(('.service','.timer')) and parts[0] not in allowed and 'active' in parts: unknown.append(parts[0])
        if unknown: fail('Unrecognized Climate writer units must be reviewed: '+', '.join(unknown))
        for name in self.selected_units:
            self.units[name]=self.unit_status(name)
            if self.units[name]['state']=='failed' and a.initialize: fail(f'Inspect failed service before deployment: {name}')
        for target,info in self.info.items():
            destination=self.base/target/'releases'/('climate-gateway_v'+info['version'])
            if destination.exists(): fail(f'Release destination already exists: {destination}; automatic overwrite is prohibited')
            self.command([self.php,'-l',Path(info['application'])/'public/index.php'])
        return self.plan()

    def validate_current_installation(self):
        target=self.args.target; info=self.info[target]
        destination=self.base/target/'releases'/('climate-gateway_v'+info['version'])
        if not destination.exists() and not destination.is_symlink(): return False
        installed=self.inventory['environments'][target]
        current=self.base/target/'current'
        if destination.is_symlink() or not destination.is_dir() or not current.is_symlink() or current.resolve()!=destination or installed.get('installed')!=str(destination) or installed.get('version')!=info['version'] or installed.get('schema')!=info['schema']:
            fail('Release directory already exists but is not the recorded active installation; automatic overwrite is prohibited')
        root_protected(destination,directory=True)
        receipt=destination/'DEPLOYMENT.json'
        if not receipt.is_file() or receipt.is_symlink(): fail('Active release has no regular deployment receipt; inspect it before retrying')
        root_protected(receipt)
        value=read_json(receipt)
        if not self.args.package_sha256 or value.get('package_sha256')!=self.args.package_sha256 or value.get('environment')!=target or value.get('version')!=info['version'] or value.get('schema')!=info['schema']:
            fail('Active release version exists with different or unverified package bytes; automatic overwrite is prohibited')
        for required in ['public/index.php','src/Environment.php','bin/migrate.php']:
            if not (destination/required).is_file(): fail('Recorded active application is incomplete; inspect it before retrying')
        return True

    def find_vhosts(self):
        if self.args.health_address is None: self.args.health_address='127.0.0.1'
        enabled={p.resolve() for p in Path('/etc/apache2/sites-enabled').glob('*') if p.is_file()}
        candidates=sorted(enabled)
        if self.args.vhost_file and Path(self.args.vhost_file).resolve() not in enabled: fail('--vhost-file must be an enabled site file; nested managed includes require manual integration')
        for path in candidates:
            root_protected(path)
            text=path.read_text()
            if parse_vhosts(text,self.base): self.vhosts[path]=text
        if not self.vhosts: fail('No active Apache virtual host with this exact DocumentRoot was found. Supply --vhost-file PATH for the reviewed active site.')
        if self.args.vhost_file:
            if Path(self.args.vhost_file).resolve() not in self.vhosts: fail('--vhost-file does not contain this application DocumentRoot')
        if not self.args.initialize:
            recorded={Path(p) for p in self.inventory['vhost_files']}
            if set(self.vhosts)!=recorded: fail('Enabled application virtual hosts changed since installation; integrate every matching route before upgrading')
            for text in self.vhosts.values():
                for start,end in parse_vhosts(text,self.base):
                    block=text[start:end]
                    expected='Include "'+str(APACHE/'maintenance.conf')+'"'
                    if expected not in block: fail('Managed maintenance include is missing from an application virtual host')
        protocols=[]
        for text in self.vhosts.values():
            for start,end in parse_vhosts(text,self.base):
                block=text[start:end]
                protocols.append('https' if re.search(r'(?im)^\s*SSLEngine\s+on\b',block) else 'http')
        self.health_url=self.args.health_url or ('https' if 'https' in protocols else 'http')+'://climate-control.hagoort.org'
        u=urlsplit(self.health_url)
        if u.scheme not in ('http','https') or not u.hostname or u.username or u.password or u.query or u.fragment or u.path not in ('','/'):
            fail('--health-url must be an origin such as https://climate-control.hagoort.org')
        self.health_url=self.health_url.rstrip('/')
        if self.args.ca_file: root_protected(self.args.ca_file)

    def plan(self):
        return {'operation':'initialize' if self.args.initialize else 'upgrade','base':str(self.base),'environments':{target:{'version':info['version'],'schema':info['schema'],'database':self.metadata[target]['database'],'url':self.health_url+('/beta/' if target=='beta' else '/'),'physical_control':'disabled initially' if target=='production' and self.args.initialize else ('always disabled' if target=='beta' else 'existing setting retained')} for target,info in self.info.items()},'vhost_files':[str(p) for p in self.vhosts],'php':self.php_version,'hap_dependency':('verify/reuse or provision isolated runtime for '+self.args.target) if not self.args.initialize else (str(self.venv) if self.venv else None),'cloud_beta_monitor':'disabled on initial split; enabled automatically on ordinary upgrades of the selected environment','backup_parent':str(BACKUPS),'quiescence':'scoped Apache maintenance gate, stop known writer units, wait for all application DB connections to drain','changes':['backup SQL, configuration, HAP state, active routes and service definitions','create a new production database only during initialization','preserve existing beta database and identity credentials','validate schema and isolated PHP-FPM pools before activation','check routed APIs and record immutable release pointers'],'status':'preflight passed; no deployment changes made'}

    def journal(self,phase,**extra):
        self.phase=phase
        if self.backup: atomic_write(self.backup/'journal.json',json.dumps({'phase':phase,'database_changed':self.changed_database,'existing_database_changed':self.existing_database_changed,'runtime_resumed':self.runtime_resumed,'base':str(self.base),'operation':'initialize' if self.args.initialize else 'upgrade',**extra},indent=2)+'\n')
        if self.args.initialize or self.args.debug: print(phase.replace('_',' ').capitalize(),flush=True)

    def save_file(self,path):
        path=Path(path)
        if path in self.saved: return
        self.saved[path]={'exists':path.exists(),'bytes':path.read_bytes() if path.exists() else b'','mode':stat.S_IMODE(path.stat().st_mode) if path.exists() else 0o644}

    def update_file(self,path,data,mode=0o644):
        self.save_file(path); atomic_write(path,data,mode)

    def snapshot_files(self):
        roots=[Path(self.args.legacy_config).parent if self.args.initialize else PRIVATE/self.args.target]
        roots += list(self.vhosts)
        roots += [Path('/etc/systemd/system')/n for n in self.selected_units]
        roots += [Path('/etc/php')/self.php_version/'fpm/pool.d'/f'climate-control-{target}.conf' for target in self.info]
        roots += [PRIVATE/'deployment.json',APACHE]
        if self.args.initialize: roots += [Path(self.metadata['beta']['key_file'])]
        # Certificate and private-key files referenced directly by the selected
        # vhost are included without printing their content or changing renewal.
        for text in self.vhosts.values():
            for value in re.findall(r'(?im)^\s*SSLCertificate(?:File|KeyFile|ChainFile)\s+["\']?([^\s"\']+)',text): roots.append(Path(value))
        # Certificate/private-key paths are often symlinks into an ACME archive;
        # retain both the link and its exact current target bytes.
        roots += [path.resolve() for path in roots if path.is_symlink() and path.is_file()]
        with tarfile.open(self.backup/'files.tar','x',dereference=False) as archive:
            for path in dict.fromkeys(roots):
                if path.exists() or path.is_symlink(): archive.add(path,arcname=str(path).lstrip('/'),recursive=True)
        self.original_links={p:os.readlink(p) if p.is_symlink() else None for p in [self.base/'public',self.base/'climate-gateway',*(self.base/t/'current' for t in self.info)]}
        atomic_write(self.backup/'before.json',json.dumps({'links':{str(p):v for p,v in self.original_links.items()},'units':self.units,'inventory':self.inventory},indent=2)+'\n')

    def snapshot_quiesced_state(self):
        paths=[Path('/var/lib/climate-gateway/hap'),Path('/var/lib/climate-gateway-monitor')] if self.args.initialize else [STATE/self.args.target/'hap',STATE/self.args.target/'monitor']
        with tarfile.open(self.backup/'quiesced-hap-state.tar','x',dereference=False) as archive:
            for path in paths:
                if path.exists(): archive.add(path,arcname=str(path).lstrip('/'),recursive=True)

    def gate(self):
        self.update_file(APACHE/'maintenance.conf',render_gate('all' if self.args.initialize else self.args.target))
        if self.args.initialize:
            # Initially include only the gate; beta directories do not exist yet.
            self.update_file(APACHE/'routes.conf','# Environment routes activate after schema checks.\n')
            for path,text in self.vhosts.items(): self.update_file(path,insert_include(text,self.base,APACHE/'routes.conf'))
        self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
        self.http_probe(self.args.target,maintenance=True)
        # A timer can launch a previously inactive writer after preflight. Stop
        # all existing timers first, then all existing services regardless of the
        # earlier active snapshot; that snapshot is only for failure restoration.
        for suffix in ('.timer','.service'):
            for name in self.selected_units:
                if not name.endswith(suffix): continue
                load=self.command(['systemctl','show','--property=LoadState','--value',name],allowed=(0,1,4)).strip()
                if load in ('loaded','masked'):
                    self.command(['systemctl','stop',name],timeout=330)
                    if self.command(['systemctl','is-active',name],allowed=(0,1,3,4)).strip() in ('active','activating','deactivating'): fail(f'Writer did not stop: {name}')
        deadline=time.monotonic()+self.args.drain_timeout
        target='beta' if self.args.initialize else self.args.target
        meta=self.metadata[target]
        query=f"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='{meta['database_user']}' AND DB='{meta['database']}' AND ID<>CONNECTION_ID();"
        while self.sql(query).strip()!='0':
            if time.monotonic()>=deadline: fail('Application DB connections did not drain; no schema changes started. Stop remaining writers and rerun the plan.')
            time.sleep(1)

    def backup_database(self,target):
        db=self.metadata[target]['database']; destination=self.backup/(target+'.sql')
        with destination.open('xb') as stream:
            process=subprocess.run([self.dump,*self.dump_prefix,'--single-transaction','--routines','--events','--triggers','--hex-blob','--set-gtid-purged=OFF','--no-tablespaces',db],stdout=stream,stderr=subprocess.PIPE,timeout=600)
        if process.returncode or destination.stat().st_size<128: fail('Database backup failed; schema changes were not started')
        atomic_write(self.backup/(target+'.sql.sha256'),sha256_file(destination)+'  '+destination.name+'\n')

    def prepare_directories(self):
        gid=grp.getgrnam('www-data').gr_gid
        for path in [PRIVATE,STATE]:
            path.mkdir(parents=True,exist_ok=True); os.chown(path,0,gid); path.chmod(0o750)
        for target in self.info:
            for path in [PRIVATE/target,STATE/target,self.base/target,self.base/target/'releases']:
                path.mkdir(parents=True,exist_ok=True); os.chown(path,0,gid); path.chmod(0o750)
            for name in ['hap','monitor']:
                path=STATE/target/name; path.mkdir(exist_ok=True); os.chown(path,self.www_uid,gid); path.chmod(0o700)

    def install_releases(self):
        gid=grp.getgrnam('www-data').gr_gid
        for target,info in self.info.items():
            app=Path(info['application']); dest=self.base/target/'releases'/('climate-gateway_v'+info['version'])
            for path in app.rglob('*'):
                if path.is_symlink() or not(path.is_file() or path.is_dir()): fail('Release application contains a nonregular path')
            shutil.copytree(app,dest)
            for path in [dest,*dest.rglob('*')]: os.chown(path,0,gid); path.chmod(0o750 if path.is_dir() else 0o640)
            info['installed']=str(dest)
            digest=self.args.beta_package_sha256 if self.args.initialize and target=='beta' else self.args.package_sha256
            atomic_write(dest/'DEPLOYMENT.json',json.dumps({'environment':target,'version':info['version'],'schema':info['schema'],'package_sha256':digest},indent=2)+'\n',0o640)
            os.chown(dest/'DEPLOYMENT.json',0,gid)

    def configure_initial(self):
        gid=grp.getgrnam('www-data').gr_gid
        beta_key=PRIVATE/'beta/tado.key'; shutil.copyfile(self.metadata['beta']['key_file'],beta_key)
        self.helper_call('configure-beta',self.args.legacy_config,PRIVATE/'beta/config.php',input={'key_file':str(beta_key),'origin':self.health_url})
        legacy_hap=Path('/var/lib/climate-gateway/hap')
        if legacy_hap.is_dir():
            for path in legacy_hap.rglob('*'):
                if path.is_symlink() or not(path.is_file() or path.is_dir()): fail('HAP state contains unsupported links/special files')
            shutil.copytree(legacy_hap,STATE/'beta/hap',dirs_exist_ok=True)
            for path in [STATE/'beta/hap',*(STATE/'beta/hap').rglob('*')]: os.chown(path,self.www_uid,gid); path.chmod(0o700 if path.is_dir() else 0o600)
        legacy_monitor=Path('/var/lib/climate-gateway-monitor')
        if legacy_monitor.is_dir():
            for path in legacy_monitor.rglob('*'):
                if path.is_symlink() or not(path.is_file() or path.is_dir()): fail('Monitor state contains unsupported links/special files')
            shutil.copytree(legacy_monitor,STATE/'beta/monitor',dirs_exist_ok=True)
            for path in [STATE/'beta/monitor',*(STATE/'beta/monitor').rglob('*')]: os.chown(path,self.www_uid,gid); path.chmod(0o700 if path.is_dir() else 0o600)
        passkeys=Path('/var/lib/climate-gateway/passkeys')
        if passkeys.is_dir():
            for path in passkeys.rglob('*'):
                if path.is_symlink() or not(path.is_file() or path.is_dir()): fail('Passkey dependency tree contains unsupported files')
            shutil.copytree(passkeys,STATE/'beta/passkeys')
            for path in [STATE/'beta/passkeys',*(STATE/'beta/passkeys').rglob('*')]: os.chown(path,0,gid); path.chmod(0o750 if path.is_dir() else 0o640)
        production_key=PRIVATE/'production/tado.key'; atomic_write(production_key,secrets.token_hex(32)+'\n',0o640)
        password=secrets.token_hex(32)
        fields=self.metadata['beta']['dsn_fields']
        endpoint='unix_socket='+fields['unix_socket'] if 'unix_socket' in fields else 'host='+self.production_dbhost+(';port='+fields['port'] if 'port' in fields else '')
        dsn='mysql:'+endpoint+';dbname=tado_gateway_production;charset=utf8mb4'
        self.helper_call('configure-production',Path(self.info['production']['installed'])/'config.example.php',PRIVATE/'production/config.php',input={'dsn':dsn,'user':'climate_production','password':password,'key_file':str(production_key),'origin':self.health_url})
        for target in ENVIRONMENTS:
            for path in [PRIVATE/target/'config.php',PRIVATE/target/'tado.key']: os.chown(path,0,gid); path.chmod(0o640)
        host='localhost' if 'unix_socket' in fields else self.production_dbhost
        self.changed_database=True; self.journal('creating_fresh_production_database')
        self.sql("CREATE DATABASE `tado_gateway_production` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nCREATE USER 'climate_production'@'"+host+"' IDENTIFIED BY '"+password+"';\nGRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON `tado_gateway_production`.* TO 'climate_production'@'"+host+"';\n")
        password=''
        credentials=self.helper_call('initialize',PRIVATE/'production/config.php',self.info['production']['installed'],self.info['production']['schema'],input={'email':self.metadata['beta']['admin_email']})
        atomic_write(PRIVATE/'production/initial-credentials.json',credentials+'\n',0o600)
        self.metadata['production']=self.metadata_for(PRIVATE/'production/config.php')

    def migrations(self):
        for target,info in self.info.items():
            if target!='production' or not self.args.initialize:
                # The usual 0.5.28 -> 0.5.29 upgrade has no schema changes. A
                # successful --check must not be mislabeled as irreversible DDL.
                self.journal('checking_'+target+'_schema')
                try:
                    self.command([self.php,Path(info['installed'])/'bin/migrate.php','--check'],env=self.environment(target))
                except Failure:
                    dry=self.command([self.php,Path(info['installed'])/'bin/migrate.php','--dry-run'],env=self.environment(target))
                    if not re.search(r'Migration \d{3} required:',dry): fail('Schema check failed without a recognized forward migration; no upgrade attempted')
                    self.changed_database=True; self.existing_database_changed=True; self.journal('upgrading_'+target+'_schema')
                    self.command([self.php,Path(info['installed'])/'bin/migrate.php','--upgrade'],env=self.environment(target),timeout=600)
            self.command([self.php,Path(info['installed'])/'bin/migrate.php','--check'],env=self.environment(target))
            self.command(['runuser','-u','www-data','--',self.php,Path(info['installed'])/'bin/migrate.php','--check'],env=self.environment(target))
            probe=json.loads(self.helper_call('probe',PRIVATE/target/'config.php'))
            if probe['database']!=self.metadata[target]['database'] or probe['tables']<10: fail('Post-migration DB identity/schema check failed')

    def hap_runtime_healthy(self, path):
        # Do not execute from an untrusted/writable directory; the legacy runtime
        # may be shared with production and is never modified by normal upgrades.
        try:
            if path.is_symlink() or not (path/'bin/python').is_file(): return False
            root_protected(path,directory=True)
            for parent in path.parents:
                root_protected(parent,directory=True)
            for child in (path/'bin',path/'lib'):
                root_protected(child,directory=True)
            requirements=(self.package/'application/services/hap/requirements.txt').read_text().strip()
            if not re.fullmatch(r'aiohomekit==[0-9.]+\nwebsockets==[0-9.]+',requirements): fail('Unsupported local collector requirements format')
            version,ws_version=[line.split('==')[1] for line in requirements.splitlines()]
            self.command(['runuser','-u','www-data','--',path/'bin/python','-c',
                          'import aiohomekit, zeroconf.asyncio, websockets.sync.client, importlib.metadata as m, sys; sys.exit(m.version("aiohomekit") != sys.argv[1] or m.version("websockets") != sys.argv[2])',version,ws_version],timeout=30)
            self.command(['runuser','-u','www-data','--',path/'bin/python','-m','pip','check'],timeout=60)
            return True
        except (Failure,OSError,subprocess.TimeoutExpired): return False

    def ensure_hap_runtime(self,target):
        if target not in ENVIRONMENTS: fail('Invalid HAP environment')
        parent=STATE/target
        root_protected(STATE,directory=True); root_protected(parent,directory=True)
        if parent.is_symlink() or STATE.is_symlink(): fail('Unexpected symbolic link in HAP runtime parent')
        managed=parent/'hap-venv'
        candidates=[managed,*sorted(parent.glob('hap-venv-*')),Path('/var/lib/climate-gateway/hap-venv')]
        for path in candidates:
            if self.hap_runtime_healthy(path): return path
        # Never replace an existing environment, even if its imports fail. It
        # may still be in use. Build in a new target-specific final path (venvs
        # are not relocatable). An unsuccessful install leaves no active changes.
        destination=managed if not (managed.exists() or managed.is_symlink()) else parent/('hap-venv-'+secrets.token_hex(6))
        destination.mkdir(mode=0o700)
        try:
            env={**os.environ,'DEBIAN_FRONTEND':'noninteractive','PIP_CONFIG_FILE':'/dev/null','PIP_DISABLE_PIP_VERSION_CHECK':'1','PYTHONNOUSERSITE':'1'}
            try:
                self.command(['/usr/bin/python3','-m','venv',destination],env=env,timeout=120)
            except Failure:
                self.command(['apt-get','install','-y','--no-install-recommends','python3-venv'],env=env,timeout=600)
                self.command(['/usr/bin/python3','-m','venv',destination],env=env,timeout=120)
            self.command([destination/'bin/python','-m','pip','install','--no-input','--require-virtualenv','-r',self.package/'application/services/hap/requirements.txt'],env=env,timeout=900)
            gid=grp.getgrnam('www-data').gr_gid
            for child in [destination,*destination.rglob('*')]:
                if child.is_symlink(): continue
                if not (child.is_dir() or child.is_file()): fail('Unexpected special file in HAP runtime')
                os.chown(child,0,gid)
                child.chmod(0o750 if child.is_dir() or child.stat().st_mode&0o100 else 0o640)
            if not self.hap_runtime_healthy(destination): fail('Installed HAP dependencies failed the www-data import or pip check')
            return destination
        except BaseException:
            shutil.rmtree(destination)
            raise

    def hap_socket_probe(self,target):
        # Test the real JSON protocol as the PHP worker, not merely the existence
        # of a socket. The reserved tenant/account 0-0 only lists local aliases;
        # no discovery, physical commands, pairing or credentials are returned.
        code="""$s=@stream_socket_client('unix://'.$argv[1],$n,$e,2);if(!$s)exit(1);stream_set_timeout($s,55);fwrite($s,json_encode(['scope'=>'0-0','action'=>'accounts'])."\\n");$r=json_decode(fgets($s)?:'',true);fclose($s);exit(is_array($r['data']??null)?0:1);"""
        try:
            self.command(['runuser','-u','www-data','--',self.php,'-r',code,env_values(target,self.base)['CLIMATE_HAP_SOCKET']],timeout=60)
        except (Failure,subprocess.TimeoutExpired):
            fail(f'HAP socket protocol check failed as www-data for {target}; inspect climate-control-{target}-hap.service and socket permissions')

    def wait_hap(self,target):
        deadline=time.monotonic()+25
        path=Path(env_values(target,self.base)['CLIMATE_HAP_SOCKET'])
        while not path.is_socket():
            if time.monotonic()>=deadline: fail(f'HAP socket not ready for {target}; inspect climate-control-{target}-hap.service')
            time.sleep(.25)
        self.hap_socket_probe(target)

    def wait_p1(self,target):
        code="""$s=@stream_socket_client('unix://'.$argv[1],$n,$e,1);if(!$s)exit(1);stream_set_timeout($s,2);fwrite($s,json_encode(['action'=>'health'])."\\n");$r=json_decode(fgets($s)?:'',true);fclose($s);exit(($r['ok']??false)===true?0:1);"""
        deadline=time.monotonic()+15
        while True:
            try:
                self.command(['runuser','-u','www-data','--',self.php,'-r',code,f'/run/climate-control-{target}-p1/control.sock'],timeout=4)
                return
            except (Failure,subprocess.TimeoutExpired):
                if time.monotonic()>=deadline: fail(f'P1 collector socket not ready for {target}')
                time.sleep(.25)

    def verify_monitor_units(self,target):
        for suffix in ('hap.service','p1.service','hap-monitor.timer','monitor.timer'):
            name=f'climate-control-{target}-'+suffix
            status=self.unit_status(name)
            if not status['enabled'] or not status['active']: fail(f'{name} is not enabled and active')

    def repair_current(self):
        target=self.args.target; info=self.info[target]; prefix=f'climate-control-{target}'
        # The immutable active receipt has already been checked. Do not copy
        # files, run upgrades/DDL or stop the other environment for a repair.
        self.command(['runuser','-u','www-data','--',self.php,Path(info['installed'])/'bin/migrate.php','--check'],env=self.environment(target))
        self.fpm_probe(target)
        self.venv=self.ensure_hap_runtime(target)
        unit_dir=UNIT_DIR
        changed=set()
        for name,body in render_units(target,self.base,self.php,self.venv).items():
            path=unit_dir/name
            if path.is_symlink(): fail(f'Refusing to overwrite masked or linked unit {name}')
            if path.exists(): root_protected(path)
            if not path.exists() or path.read_text()!=body:
                atomic_write(path,body,0o644); changed.add(name)
        if changed: self.command(['systemctl','daemon-reload'])
        def ensure(name,restart=False):
            status=self.unit_status(name)
            if not status['enabled']: self.command(['systemctl','enable',name])
            if restart and status['active']: self.command(['systemctl','restart',name],timeout=330)
            elif not status['active']:
                if status['state']=='failed': self.command(['systemctl','reset-failed',name])
                self.command(['systemctl','start',name],timeout=330)
        hap=prefix+'-hap.service'
        ensure(hap,hap in changed)
        try: self.wait_hap(target)
        except (Failure,subprocess.TimeoutExpired):
            self.command(['systemctl','restart',hap],timeout=330)
            self.wait_hap(target)
        ensure(prefix+'-p1.service',prefix+'-p1.service' in changed)
        self.wait_p1(target)
        ensure(prefix+'-hap-monitor.timer',prefix+'-hap-monitor.timer' in changed)
        ensure(prefix+'-monitor.timer',prefix+'-monitor.timer' in changed)
        self.verify_monitor_units(target)
        self.http_probe(target)
        if not self.inventory['environments'][target].get('hap'):
            self.inventory['environments'][target]['hap']=True
            atomic_write(PRIVATE/'deployment.json',json.dumps(self.inventory,indent=2)+'\n')

    def configure_services(self):
        for target in self.info:
            self.update_file(Path('/etc/php')/self.php_version/'fpm/pool.d'/f'climate-control-{target}.conf',render_pool(target,self.php_version,self.base))
            target_venv=self.venv if (not self.args.initialize or target=='beta' or self.args.with_hap) else None
            for name,body in render_units(target,self.base,self.php,target_venv).items(): self.update_file(Path('/etc/systemd/system')/name,body)
            self.info[target]['hap']=bool(target_venv)
        self.command([self.fpm,'-t']); self.command(['systemctl','daemon-reload'])
        self.command(['systemctl','reload','php'+self.php_version+'-fpm'])

    def fpm_probe(self,target):
        # Direct FastCGI probe executes a private helper through the NEW pool before
        # changing the live route. No temporary web-accessible endpoint is created.
        info=self.info[target]; probe=STATE/target/'deployment-probe.php'
        body='''<?php
header('Content-Type: application/json');
try {if(PHP_VERSION_ID<80200 || !extension_loaded('pdo_mysql') || !extension_loaded('curl') || !extension_loaded('sodium') || !extension_loaded('openssl') || !defined('PASSWORD_ARGON2ID'))throw new RuntimeException('FPM dependency missing');$c=require getenv('CLIMATE_CONFIG'); $db=new PDO($c['dsn'],$c['user'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); echo json_encode(['environment'=>getenv('CLIMATE_ENVIRONMENT'),'database'=>$db->query('SELECT DATABASE()')->fetchColumn()]);} catch(Throwable $e){http_response_code(503);echo '{}';}
'''
        atomic_write(probe,body,0o640); os.chown(probe,0,grp.getgrnam('www-data').gr_gid)
        try:
            deadline=time.monotonic()+20
            sock=Path('/run/php')/f'climate-control-{target}.sock'
            while not sock.exists():
                if time.monotonic()>deadline: fail('New PHP-FPM socket did not become ready')
                time.sleep(.2)
            response=fastcgi_request(str(sock),str(probe))
            payload=response.split(b'\r\n\r\n',1)[-1]
            data=json.loads(payload)
            if data.get('environment')!=target or data.get('database')!=self.metadata[target]['database']: fail('New PHP-FPM pool selected the wrong environment/database')
        finally:
            with contextlib.suppress(FileNotFoundError): probe.unlink()

    def http_probe(self,target,maintenance=False,legacy=False):
        u=urlsplit(self.health_url); port=u.port or (443 if u.scheme=='https' else 80)
        prefix='/beta' if target=='beta' and not(self.args.initialize and maintenance) else ''
        url=self.health_url+prefix+'/api/v1/session'
        cmd=['curl','--silent','--show-error','--max-time','15','--noproxy','*','--resolve',f'{u.hostname}:{port}:{self.args.health_address}','--include','--write-out','\nCLIMATE_HTTP_STATUS:%{http_code}',url]
        if self.args.ca_file: cmd[1:1]=['--cacert',self.args.ca_file]
        response=self.command(cmd,timeout=20)
        status=response.rsplit('CLIMATE_HTTP_STATUS:',1)[-1].strip()
        if maintenance:
            if status!='503' or 'Climate Control maintenance' not in response: fail('Apache maintenance gate could not be verified; refusing DB changes')
        elif status!='401' or (not legacy and not re.search(r'(?im)^X-Climate-Environment:\s*'+re.escape(target)+r'\s*$',response)):
            fail(f'HTTP route validation failed for {target}; expected its own environment header and unauthenticated 401')

    def activate(self):
        for target,info in self.info.items(): atomic_symlink(self.base/target/'current',Path(info['installed']).relative_to(self.base/target))
        if self.args.initialize:
            atomic_symlink(self.base/'public','production/current/public')
            atomic_symlink(self.base/'climate-gateway','production/current')
        self.update_file(APACHE/'routes.conf',render_routes(self.base))
        self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
        self.update_file(APACHE/'maintenance.conf',render_gate())
        self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
        for target in self.info: self.http_probe(target)

    def resume(self):
        def resume_unit(name,enabled,active):
            self.command(['systemctl','enable' if enabled else 'disable',name])
            if active:
                self.runtime_resumed=True
                self.command(['systemctl','start',name],timeout=330)
        for target,info in self.info.items():
            prefix=f'climate-control-{target}'
            if self.args.initialize:
                cloud={'enabled':target=='production','active':target=='production'}
            else: cloud={'enabled':True,'active':True}
            if self.args.initialize: resume_unit(prefix+'-monitor.timer',cloud['enabled'],cloud['active'])
            if info['hap']:
                previous='climate-gateway' if self.args.initialize else prefix
                service=self.units.get(previous+'-hap.service',{})
                timer=self.units.get(previous+'-hap-monitor.timer',{})
                inherit=(target=='beta' and self.args.initialize) or not self.args.initialize
                run_hap=not self.args.initialize or self.args.with_hap or (inherit and service.get('active',False))
                enable_hap=not self.args.initialize or self.args.with_hap or (inherit and service.get('enabled',False))
                run_timer=not self.args.initialize or self.args.with_hap or (inherit and timer.get('active',False))
                enable_timer=not self.args.initialize or self.args.with_hap or (inherit and timer.get('enabled',False))
                resume_unit(prefix+'-hap.service',enable_hap,run_hap)
                if run_hap and self.args.initialize:
                    deadline=time.monotonic()+20
                    while not Path(env_values(target,self.base)['CLIMATE_HAP_SOCKET']).exists():
                        if time.monotonic()>deadline: fail('HAP daemon did not create its isolated control socket')
                        time.sleep(.2)
                if not self.args.initialize:
                    self.wait_hap(target)
                    resume_unit(prefix+'-p1.service',True,True)
                    self.wait_p1(target)
                resume_unit(prefix+'-hap-monitor.timer',enable_timer,run_timer)
            if not self.args.initialize:
                resume_unit(prefix+'-monitor.timer',cloud['enabled'],cloud['active'])
                self.verify_monitor_units(target)
        if self.args.initialize:
            for name in LEGACY_UNITS:
                if self.units[name]['enabled']: self.command(['systemctl','disable',name])

    def save_inventory(self):
        value=dict(self.inventory) if self.inventory else {'protocol':1,'base':str(self.base),'vhost_files':[str(p) for p in self.vhosts],'environments':{}}
        for target,info in self.info.items(): value['environments'][target]={**{k:info[k] for k in ('version','schema','installed','hap')},'database':self.metadata[target]['database']}
        value['last_backup']=str(self.backup); value['php_version']=self.php_version; value['updated_utc']=dt.datetime.now(dt.timezone.utc).isoformat()
        value['connection_defaults']={name:getattr(self.args,name) for name in ('db_login_path','db_host','db_user','db_port','health_address','ca_file') if getattr(self.args,name) is not None}
        value['connection_defaults']['health_url']=self.health_url
        atomic_write(PRIVATE/'deployment.json',json.dumps(value,indent=2)+'\n')

    def restore_before_schema(self):
        for path,saved in reversed(list(self.saved.items())):
            if saved['exists']: atomic_write(path,saved['bytes'],saved['mode'])
            else:
                with contextlib.suppress(FileNotFoundError): path.unlink()
        for path,target in self.original_links.items():
            if target is not None: atomic_symlink(path,target)
            elif path.is_symlink(): path.unlink()
        with contextlib.suppress(Exception): self.command(['systemctl','daemon-reload'])
        if hasattr(self,'fpm'):
            with contextlib.suppress(Exception): self.command([self.fpm,'-t']); self.command(['systemctl','reload','php'+self.php_version+'-fpm'])
        with contextlib.suppress(Exception): self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
        for name,status in self.units.items():
            if status.get('enabled'):
                with contextlib.suppress(Exception): self.command(['systemctl','enable',name])
            if status['active']:
                with contextlib.suppress(Exception): self.command(['systemctl','start',name],timeout=330)

    def recovery_file(self):
        text=f'''# Deployment recovery

Backup: {self.backup}
Last phase: {self.phase}
Database changes may have started: {self.changed_database}
Existing database schema may have changed: {self.existing_database_changed}

The SQL dump, original files.tar, quiesced-hap-state.tar, before.json and journal.json are private root-only files. The quiesced HAP archive is the definitive pairing/snapshot copy taken after the daemon stopped.
Do not delete or overwrite the fresh production database/configuration to retry a partial initialization.

Before any existing database schema change or new-service resumption, the hook attempts to restore the exact previous routes, symlinks, FPM files and active writer units automatically. A newly provisioned production database is preserved for inspection; it is never deleted automatically.
If an existing database migration started or new services resumed, the hook keeps the affected routes in maintenance and writer units stopped. It never automatically downgrades schema or restores SQL over newer data.

Recovery requires a deliberate choice:
1. Complete forward repair, rerun schema checks with the matching environment configuration, then verify both FPM/HTTP routes before removing the maintenance gate.
2. Or restore the matching pre-upgrade SQL dump and private files from this backup in a maintenance window, restore the symlink targets listed in before.json, test Apache/FPM, and only then resume the recorded writer units.

Read before.json for exact old symlink targets and service states. files.tar paths are relative to /; inspect its listing before restoring selected paths. Do not blindly extract it over unrelated configuration.
Only the target database is included on a normal upgrade. Initial split includes the original beta database; the newly created production database must be kept or archived separately.

Gate: {APACHE/'maintenance.conf'}
Routes: {APACHE/'routes.conf'}
State record: {PRIVATE/'deployment.json'}
'''
        atomic_write(self.backup/'RECOVERY.md',text)

    def apply(self):
        import pwd
        if not self.args.initialize:
            self.venv=self.ensure_hap_runtime(self.args.target)
        self.www_uid=pwd.getpwnam('www-data').pw_uid
        BACKUPS.mkdir(mode=0o700,parents=True,exist_ok=True); root_protected(BACKUPS,directory=True); BACKUPS.chmod(0o700)
        stamp=dt.datetime.now(dt.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-'+secrets.token_hex(3)
        self.backup=BACKUPS/stamp; self.backup.mkdir(mode=0o700)
        if self.args.initialize or self.args.debug: print('Backup and recovery record: '+str(self.backup),flush=True)
        self.runner.log=self.backup/'deployment-errors.log'; atomic_write(self.runner.log,b'')
        atomic_write(self.backup/'plan.json',json.dumps(self.plan(),indent=2)+'\n')
        self.recovery_file()
        old_handlers={}
        def interrupted(signum,frame): raise Failure('Deployment interrupted by '+signal.Signals(signum).name)
        for signum in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP):
            old_handlers[signum]=signal.signal(signum,interrupted)
        try:
            self.journal('backing_up_original_files'); self.snapshot_files()
            self.journal('quiescing_application'); self.gate()
            self.journal('backing_up_database')
            self.backup_database('beta' if self.args.initialize else self.args.target)
            # Keep original Apache/config backup immutable; separately capture HAP
            # pairing/state bytes only after its daemon has stopped.
            self.snapshot_quiesced_state()
            self.journal('installing_immutable_releases'); self.prepare_directories(); self.install_releases()
            if self.args.initialize: self.configure_initial()
            self.migrations(); self.journal('configuring_isolated_services'); self.configure_services()
            for target in self.info: self.fpm_probe(target)
            self.journal('activating_routes'); self.activate()
            self.journal('resuming_environment_services'); self.resume(); self.save_inventory()
            self.journal('complete'); self.recovery_file()
            if self.args.initialize or self.args.debug: print('Deployment completed. Backup: '+str(self.backup))
            if self.args.initialize: print('Production sign-in credentials: '+str(PRIVATE/'production/initial-credentials.json')+' (root-only). Beta Cloud polling is paused; local HAP continues.')
        except BaseException as error:
            # A second ordinary termination signal must not interrupt restoration
            # halfway through; SIGKILL/power loss remain recoverable from journal.
            for signum in old_handlers: signal.signal(signum,signal.SIG_IGN)
            if not self.existing_database_changed and not self.runtime_resumed: self.restore_before_schema()
            else:
                # Close routes again if a post-activation check or service failed.
                with contextlib.suppress(Exception):
                    atomic_write(APACHE/'maintenance.conf',render_gate('all' if self.args.initialize else self.args.target),0o644)
                    self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
                for target in self.info:
                    for suffix in ['monitor.timer','monitor.service','hap-monitor.timer','hap-monitor.service','hap.service','p1.service']:
                        with contextlib.suppress(Exception): self.command(['systemctl','stop',f'climate-control-{target}-{suffix}'],timeout=330)
            self.recovery_file()
            message=str(error) if isinstance(error,(Failure,OSError,ValueError,subprocess.TimeoutExpired)) else type(error).__name__
            raise Failure(message+' Recovery instructions: '+str(self.backup/'RECOVERY.md')) from None
        finally:
            for signum,handler in old_handlers.items(): signal.signal(signum,handler)

    def close(self):
        if self.admin_temp:
            with contextlib.suppress(FileNotFoundError): self.admin_temp.unlink()


def version_key(value):
    if not VERSION.fullmatch(value): fail('Invalid version')
    numeric=value.removesuffix('-dev')
    parts=list(map(int,numeric.split('.')));return (*parts,*([0]*(4-len(parts))),0 if value.endswith('-dev') else 1)


def fastcgi_request(socket_path,script):
    def record(kind,data): return struct.pack('!BBHHBB',1,kind,1,len(data),0,0)+data
    def length(n): return bytes([n]) if n<128 else struct.pack('!I',n|0x80000000)
    params={'GATEWAY_INTERFACE':'CGI/1.1','REQUEST_METHOD':'GET','SCRIPT_FILENAME':script,'SCRIPT_NAME':'/deployment-probe.php','REQUEST_URI':'/deployment-probe.php','SERVER_SOFTWARE':'climate-deploy','SERVER_NAME':'localhost','SERVER_PROTOCOL':'HTTP/1.1','SERVER_PORT':'80','REMOTE_ADDR':'127.0.0.1','CONTENT_LENGTH':'0'}
    packed=b''.join(length(len(k.encode()))+length(len(v.encode()))+k.encode()+v.encode() for k,v in params.items())
    with socket.socket(socket.AF_UNIX,socket.SOCK_STREAM) as conn:
        conn.settimeout(20); conn.connect(socket_path)
        conn.sendall(record(1,struct.pack('!HB5x',1,0))+record(4,packed)+record(4,b'')+record(5,b''))
        result=b''
        def exact(n):
            data=b''
            while len(data)<n:
                chunk=conn.recv(n-len(data))
                if not chunk: fail('PHP-FPM closed the probe unexpectedly')
                data+=chunk
            return data
        while True:
            header=exact(8); version,kind,request_id,size,padding,_=struct.unpack('!BBHHBB',header)
            if version!=1 or request_id!=1: fail('Invalid PHP-FPM response')
            body=exact(size)
            if padding: exact(padding)
            if kind==6: result+=body
            if kind==3: break
            if len(result)>65536: fail('Oversized PHP-FPM probe response')
        return result


def parser():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--target',choices=ENVIRONMENTS,required=True); p.add_argument('--version',required=True)
    p.add_argument('--base',default=str(BASE)); p.add_argument('--source',default='')
    mode=p.add_mutually_exclusive_group(); mode.add_argument('--plan',action='store_true'); mode.add_argument('--apply',action='store_true')
    p.add_argument('--initialize',action='store_true'); p.add_argument('--beta-release')
    p.add_argument('--legacy-config',default='/etc/climate-gateway/config.php')
    p.add_argument('--vhost-file'); p.add_argument('--db-login-path'); p.add_argument('--db-host'); p.add_argument('--db-user'); p.add_argument('--db-port',type=int)
    p.add_argument('--health-url'); p.add_argument('--health-address'); p.add_argument('--ca-file')
    p.add_argument('--drain-timeout',type=int,default=300)
    p.add_argument('--quiesced',action='store_true',help='Compatibility option; never bypasses actual drain/backup checks')
    p.add_argument('--with-hap',action='store_true'); p.add_argument('--debug',action='store_true')
    p.add_argument('--package-sha256',default='')
    p.add_argument('--beta-package-sha256',default='')
    return p


def main(argv=None):
    args=parser().parse_args(argv)
    if not 1<=args.drain_timeout<=900: fail('Drain timeout must be 1–900 seconds')
    if args.db_port is not None and not 1<=args.db_port<=65535: fail('Invalid MySQL port')
    if args.db_host and (args.db_host.startswith('-') or any(c in args.db_host for c in '\r\n\x00')): fail('Invalid MySQL host')
    if args.db_user and not re.fullmatch(r'[A-Za-z0-9_.-]{1,32}',args.db_user): fail('Invalid MySQL administrator user')
    if args.package_sha256 and not re.fullmatch(r'[0-9a-f]{64}',args.package_sha256): fail('Invalid package digest')
    if args.beta_package_sha256 and not re.fullmatch(r'[0-9a-f]{64}',args.beta_package_sha256): fail('Invalid beta package digest')
    engine=Engine(args)
    try:
        plan=engine.preflight()
        if not args.apply: print(json.dumps(plan,indent=2)); return 0
        Path('/run/lock').mkdir(exist_ok=True)
        fd=os.open('/run/lock/climate-control-deployment.lock',os.O_CREAT|os.O_RDWR|os.O_NOFOLLOW,0o600)
        state=os.fstat(fd)
        if state.st_uid!=0 or not stat.S_ISREG(state.st_mode) or state.st_mode&0o022:
            os.close(fd); fail('Deployment lock must be a protected regular root-owned file')
        with os.fdopen(fd,'a') as lock:
            try: fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError: fail('Another Climate Control deployment is running')
            # Re-run preflight after acquiring the lock: no stale plan can activate.
            engine.preflight()
            if engine.already_installed:
                engine.repair_current()
                if args.debug: print(f'Active version verified: {args.target} {args.version}; monitoring operational.')
            else: engine.apply()
        return 0
    finally: engine.close()


if __name__=='__main__':
    try: sys.exit(main())
    except (Failure,OSError,ValueError,subprocess.TimeoutExpired) as error:
        print('ERROR: '+str(error),file=sys.stderr); sys.exit(1)
