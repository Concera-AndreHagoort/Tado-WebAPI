#!/usr/bin/env python3
"""One-time destructive Climate Control reset; subsequent upgrades use deploy.py.

No old database, authorization, configuration or runtime data is backed up or
imported. Shared web/database services and certificate files are not removed.
Only an explicit --fresh-start --apply can enter the destructive phase.
"""
from __future__ import annotations

import argparse
import contextlib
import datetime as dt
import fcntl
import getpass
import grp
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import time

import deploy
from deploy import Failure, fail, atomic_write, root_protected, ENVIRONMENTS

DATABASES={'production':'tado_gateway_production','beta':'tado_gateway_beta'}
RESET_DATABASES=('tado_gateway_chatgpt','tado_gateway_production','tado_gateway_beta')
NEW_USERS={'production':'climate_production','beta':'climate_beta'}
PRIVATE=deploy.PRIVATE
STATE=deploy.STATE
APACHE=deploy.APACHE
JOURNALS=Path('/var/log/climate-control-reset')
UNIT_ROOTS=(Path('/etc/systemd/system'),Path('/run/systemd/system'),Path('/usr/lib/systemd/system'),Path('/lib/systemd/system'))
SUFFIXES=('monitor.timer','monitor.service','hap-monitor.timer','hap-monitor.service','hap.service','p1.service')
KNOWN_UNITS=tuple(deploy.LEGACY_UNITS)+tuple(f'climate-control-{target}-{suffix}' for target in ENVIRONMENTS for suffix in SUFFIXES)
LEGACY_NAME=re.compile(r'climate-gateway_v\d+\.\d+\.\d+(?:\.\d+)?(?:-dev)?\Z')
ACCOUNT_NAME=re.compile(r'[A-Za-z0-9_.-]{1,32}\Z')
ACCOUNT_HOST=re.compile(r'[A-Za-z0-9_.:%-]{1,255}\Z')


def account_sql(user,host):
    if not ACCOUNT_NAME.fullmatch(user) or not ACCOUNT_HOST.fullmatch(host): fail('Unsupported existing MySQL account spelling; review it before reset')
    return "'"+user+"'@'"+host+"'"


def dedicated_grants(grants):
    """Only USAGE globally and exact owned-schema grants qualify for retirement.

    Roles, proxy privileges, global privileges, partial revokes, table grants and
    wildcard database patterns require manual review; never guess ownership.
    """
    lines=[line.strip() for line in grants.splitlines() if line.strip()]
    if not lines: return False
    for line in lines:
        match=re.fullmatch(r'GRANT (.+?) ON (.+?) TO (.+)',line,re.I)
        if not match: return False
        privileges,scope,_=match.groups()
        if scope=='*.*':
            if privileges.upper()!='USAGE': return False
        elif scope not in {f'`{variant}`.*' for db in RESET_DATABASES for variant in (db,db.replace('_',r'\_'))}:
            return False
    return True


def db_grant_pattern(scope):
    """Interpret MySQL database grant wildcards when partial_revokes is OFF."""
    result=''; escaped=False
    for character in scope:
        if escaped: result+=re.escape(character); escaped=False
        elif character=='\\': escaped=True
        elif character=='_': result+='.'
        elif character=='%': result+='.*'
        else: result+=re.escape(character)
    if escaped: result+=re.escape('\\')
    return re.compile(result+r'\Z')


def mount_points():
    result=[]
    def unescape(value): return re.sub(r'\\([0-7]{3})',lambda m:chr(int(m[1],8)),value)
    for line in Path('/proc/self/mountinfo').read_text().splitlines():
        fields=line.split()
        if len(fields)>4: result.append(Path(unescape(fields[4])))
    return result


def guarded_path(path,*,tree=False,link=False,mounts=None):
    """Validate deletion scope without traversing a symlink root or nested mount."""
    path=Path(path)
    if not path.is_absolute() or path==Path('/'): fail('Invalid reset path')
    for parent in path.parents:
        if parent.is_symlink(): fail(f'Reset path has a symlink ancestor: {path}')
    if path.is_symlink():
        if link: return
        fail(f'Reset tree/file is a symlink: {path}')
    if path.exists():
        if tree and not path.is_dir(): fail(f'Expected an application directory: {path}')
        if not tree and not path.is_file(): fail(f'Expected an application file: {path}')
    if tree:
        for mount in mount_points() if mounts is None else mounts:
            if mount==path or path in mount.parents: fail(f'Reset directory contains a mount point: {mount}')


def remove_path(path,*,tree=False,link=False):
    guarded_path(path,tree=tree,link=link)
    path=Path(path)
    if path.is_symlink() or (path.exists() and not tree): path.unlink()
    elif path.exists(): shutil.rmtree(path)


class FreshEngine(deploy.Engine):
    def __init__(self,args,runner=None):
        super().__init__(args,runner)
        self.helper=self.package/'deployment/fresh-db-tools.php'
        self.destructive_started=False
        self.retired_accounts=[]
        self.old_identities=[]
        self.reset_paths=[]
        self.pool_paths=[]
        self.unit_paths=[]
        self.journal_directory=None
        self.exposure_started=False
        self.partial_revokes=False
        self.resolved_email=args.admin_email
        # Existing route/FPM renderers use initialization to cover both targets.
        self.args.initialize=True

    def db_auth(self):
        if self.admin_temp:
            return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')
        a=self.args
        prefix=[]
        if a.db_login_path:
            if not re.fullmatch(r'[A-Za-z0-9_.-]{1,64}',a.db_login_path): fail('Invalid MySQL login path')
            prefix.append('--login-path='+a.db_login_path)
        # Force the administrator connection to this machine, including when a
        # default client file or login path contains an unrelated remote host.
        prefix+=['--host='+a.db_host,'--user='+a.db_user]
        if a.db_port: prefix.append('--port='+str(a.db_port))
        self.mysql_prefix=prefix
        try: return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')
        except Failure:
            if not sys.stdin.isatty() or a.db_login_path:
                fail('MySQL administrator login failed. Supply a working --db-login-path, or run interactively with --db-host 127.0.0.1 --db-user root. Nothing was reset.')
            password=getpass.getpass('MySQL administrator password: ')
            if any(c in password for c in ('\x00','\n','\r')): fail('Unsupported password characters')
            fd,path=tempfile.mkstemp(prefix='climate-control-db-',dir='/run'); os.fchmod(fd,0o600)
            with os.fdopen(fd,'w') as stream:
                escaped=password.replace('\\','\\\\').replace('"','\\"')
                stream.write('[client]\npassword="'+escaped+'"\n')
            password=''; self.admin_temp=Path(path)
            self.mysql_prefix=['--defaults-file='+path,*prefix]
            return self.sql('SELECT @@server_uuid, VERSION();').strip().split('\t')

    def check_completed_reset(self):
        record=PRIVATE/'deployment.json'
        if not record.exists(): return
        guarded_path(record); root_protected(record)
        try: value=json.loads(record.read_text())
        except (ValueError,OSError):
            fail('Existing deployment.json is unreadable or malformed. Review the installation record before a destructive reset.')
        if value.get('fresh_start_complete') is True:
            fail('This one-time reset has already completed. Use climate-control-upgrade --auto for beta, or an explicit production upgrade. Existing data was not changed.')
        if value.get('fresh_start_exposure_started') is True:
            fail('The fresh installation already reached route activation. Another reset is blocked because new data may exist. Read the reset STATUS.md and complete forward repair; existing data was not changed.')

    def check_paths(self):
        self.reset_paths=[]
        # Preserve the shared TLS directory and the reusable HAP Python runtime.
        files=[Path('/etc/climate-gateway/config.php'),Path('/etc/climate-gateway/tado.key'),Path('/etc/climate-gateway/upgrade-github.conf')]
        old_command=Path('/usr/local/sbin/climate-gateway-upgrade')
        if old_command.exists() or old_command.is_symlink():
            guarded_path(old_command); root_protected(old_command)
            if old_command.stat().st_size>1048576 or not self.app_reference(old_command.read_text()):
                fail('Old standalone command has unrecognized contents: '+str(old_command))
            files.append(old_command)
        trees=[PRIVATE,STATE,deploy.BACKUPS,Path('/var/lib/climate-gateway/hap'),Path('/var/lib/climate-gateway-monitor'),Path('/var/lib/climate-gateway/passkeys'),Path('/run/climate-gateway-hap')]
        trees += [Path('/run')/f'climate-control-{t}-hap' for t in ENVIRONMENTS]
        trees += [self.base/t for t in ENVIRONMENTS]
        for child in self.base.iterdir() if self.base.exists() else ():
            if LEGACY_NAME.fullmatch(child.name): trees.append(child)
        for path in files:
            guarded_path(path)
            self.reset_paths.append((path,False,False))
        for path in trees:
            guarded_path(path,tree=True)
            self.reset_paths.append((path,True,False))
        for path in [self.base/'public',self.base/'climate-gateway']:
            if path.exists() and not path.is_symlink(): fail(f'Expected a release symlink, not an ordinary directory/file: {path}')
            guarded_path(path,link=True)
            self.reset_paths.append((path,False,True))
        # Any certificate referenced directly by these virtual hosts must be
        # outside every deleted tree/file, including its canonical target.
        for text in self.vhosts.values():
            for value in re.findall(r'(?im)^\s*SSLCertificate(?:File|KeyFile|ChainFile)\s+["\']?([^\s"\']+)',text):
                for certificate in (Path(value),Path(value).resolve()):
                    for target,tree,_ in self.reset_paths:
                        if certificate==target or (tree and target in certificate.parents): fail(f'Certificate path conflicts with reset scope: {certificate}')
        # The source/feed may never sit inside a deleted application directory.
        source=Path(self.args.source).resolve()
        for target,tree,_ in self.reset_paths:
            if source==target or (tree and target in source.parents): fail('Release source is inside the deletion scope')
        for path in [APACHE,JOURNALS]:
            guarded_path(path,tree=True)
            if path.exists(): root_protected(path,directory=True)
        for path in [APACHE/'maintenance.conf',APACHE/'routes.conf']:
            guarded_path(path)
            if path.exists(): root_protected(path)

    def check_units(self):
        names=set()
        for args in [['systemctl','list-unit-files','--no-legend','--no-pager'],['systemctl','list-units','--all','--no-legend','--plain','--no-pager']]:
            for line in self.command(args).splitlines():
                parts=line.split()
                if parts: names.add(parts[0])
        unknown=sorted(n for n in names if n.startswith(('climate-gateway','climate-control')) and n.endswith(('.service','.timer')) and n not in KNOWN_UNITS)
        if unknown: fail('Unrecognized Climate units must be reviewed before reset: '+', '.join(unknown))
        self.selected_units=list(KNOWN_UNITS)
        self.units={name:self.unit_status(name) for name in KNOWN_UNITS}
        self.unit_paths=[]
        visited=set()
        for root in UNIT_ROOTS:
            # /lib commonly aliases /usr/lib. Resolve the trusted system directory
            # once, but never follow a unit/drop-in symlink for recursive removal.
            root=root.resolve()
            if root in visited or not root.is_dir(): continue
            visited.add(root); root_protected(root,directory=True)
            for name in KNOWN_UNITS:
                path=root/name
                if path.exists() or path.is_symlink():
                    guarded_path(path,link=True); self.unit_paths.append((path,False,True))
                dropin=root/(name+'.d')
                if dropin.exists() or dropin.is_symlink():
                    guarded_path(dropin,tree=True); self.unit_paths.append((dropin,True,False))
                for kind in ('*.wants','*.requires','*.upholds'):
                    for directory in root.glob(kind):
                        link=directory/name
                        if link.exists() or link.is_symlink():
                            if not link.is_symlink(): fail(f'Unexpected non-symlink systemd dependency: {link}')
                            guarded_path(link,link=True); self.unit_paths.append((link,False,True))
            # Catch custom services outside the known names that invoke this app.
            for path in root.glob('*.service'):
                if path.name in KNOWN_UNITS or not path.is_file(): continue
                try: body=path.read_text()
                except (UnicodeError,OSError): continue
                if self.app_reference(body): fail(f'Unrecognized service references Climate Control: {path}')
        for name in KNOWN_UNITS:
            path=Path('/var/lib/systemd/timers')/('stamp-'+name)
            if name.endswith('.timer') and (path.exists() or path.is_symlink()):
                guarded_path(path); self.unit_paths.append((path,False,False))

    def app_reference(self,body):
        active='\n'.join(line for line in body.splitlines() if line.strip() and not line.lstrip().startswith('#'))
        return bool(re.search(r'climate[-_]gateway|climate[-_]control',active,re.I) or str(self.base) in active)

    def check_cron(self):
        paths=[Path('/etc/crontab')]
        for root in ['/etc/cron.d','/etc/cron.hourly','/etc/cron.daily','/etc/cron.weekly','/etc/cron.monthly','/var/spool/cron/crontabs']:
            directory=Path(root)
            if directory.is_dir(): paths.extend(directory.iterdir())
        for path in paths:
            if not path.is_file(): continue
            try: body=path.read_text()
            except UnicodeError: continue
            if self.app_reference(body): fail(f'Cron entry references the application: {path}. Remove or disable that specific entry before retrying; no reset has started.')

    def inspect_identities(self):
        self.old_identities=[]
        config_paths=[Path('/etc/climate-gateway/config.php'),PRIVATE/'production/config.php',PRIVATE/'beta/config.php']
        for config in config_paths:
            if not config.exists(): continue
            guarded_path(config); root_protected(config)
            try: meta=json.loads(self.helper_call('static-identity',config))
            except Failure:
                fail(f'Cannot safely read literal database identity from {config}. Review this custom configuration before reset; it was not executed.')
            if meta['database'] not in RESET_DATABASES: fail(f'Configuration {config} selects a database outside reset scope: {meta["database"]}')
            if not ACCOUNT_NAME.fullmatch(meta['database_user']): fail('Unsupported old application DB username')
            fields=meta['dsn_fields']
            if fields.get('host','localhost') not in ('localhost','127.0.0.1','::1'): fail(f'Old configuration {config} uses a remote DB; local reset is insufficient')
            if fields.get('unix_socket') or fields.get('host','localhost')=='localhost':
                old_socket=fields.get('unix_socket') or self.pdo_default_socket
                if not old_socket or Path(old_socket).resolve()!=Path(self.server_socket).resolve():
                    fail(f'Old configuration {config} uses a different or ambiguous MySQL socket')
            elif str(fields.get('port','3306'))!=str(self.server_port):
                fail(f'Old configuration {config} uses a different MySQL port, including its implicit 3306 default')
            key=Path(meta['key_file'])
            if not any(key==p or (tree and p in key.parents) for p,tree,_ in self.reset_paths): fail(f'Old Tado encryption key is outside the reviewed reset scope: {key}')
            self.old_identities.append(meta)

    def inspect_accounts(self):
        self.retired_accounts=[]
        # mysql grant tables identify accounts even if a partial installation has
        # already lost its config. Config values supply global/shared conflicts.
        quoted=','.join("'"+name+"'" for name in RESET_DATABASES)
        queries=[f"SELECT User, Host FROM mysql.{table} WHERE REPLACE(Db, CHAR(92), '') IN ({quoted})" for table in ('db','tables_priv','columns_priv','procs_priv')]
        query=' UNION '.join(queries)+';'
        accounts=set()
        for line in self.sql(query).splitlines():
            if line.strip(): accounts.add(tuple(line.split('\t')))
        names=set(NEW_USERS.values())|{value['database_user'] for value in self.old_identities}
        for user in sorted(names):
            for line in self.sql("SELECT User, Host FROM mysql.user WHERE User='"+user+"';").splitlines():
                if line.strip(): accounts.add(tuple(line.split('\t')))
        schema_names=self.sql('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA;').splitlines()
        for value in sorted(accounts):
            if len(value)!=2: fail('Unexpected MySQL account metadata')
            user,host=value; account=account_sql(user,host)
            # SHOW GRANTS contains literal backslash escapes for database wildcards.
            # mysql --batch without --raw doubles these, defeating scope checks.
            grants=self.sql('SHOW GRANTS FOR '+account+';',raw=True)
            if not dedicated_grants(grants):
                fail(f'MySQL account {account} has shared/global/role or nonstandard grants. It will not be deleted. Review its grants and isolate the application account before reset.')
            if not self.partial_revokes:
                for scope in re.findall(r'(?im)^GRANT .+? ON `([^`]+)`\.\* TO ',grants):
                    pattern=db_grant_pattern(scope)
                    if any(db not in RESET_DATABASES and pattern.fullmatch(db) for db in schema_names):
                        fail(f'MySQL account {account} has a wildcard grant matching a database outside reset scope. It will not be deleted.')
            self.retired_accounts.append(value)
        # Never let a user-supplied administrative identity be retired.
        if any(user==self.args.db_user for user,_ in self.retired_accounts): fail('The reset administrator is also an old application account; use a separate MySQL administrator')

    def check_admin_grants(self):
        grants=self.sql('SHOW GRANTS FOR CURRENT_USER();')
        required={'SELECT','PROCESS','CREATE','DROP','CREATE USER','ALTER','INSERT','UPDATE','DELETE','INDEX','REFERENCES'}
        global_privileges=set(); grant_option=False; can_kill=False
        for line in grants.splitlines():
            match=re.match(r'^GRANT (.+?) ON \*\.\* TO ',line,re.I)
            if not match: continue
            if match[1].upper()=='ALL PRIVILEGES': global_privileges|=required; can_kill=True
            else: global_privileges|={v.strip().upper() for v in match[1].split(',')}
            can_kill=can_kill or bool({'SUPER','CONNECTION_ADMIN'} & global_privileges)
            grant_option=grant_option or bool(re.search(r' WITH GRANT OPTION\s*$',line,re.I))
        if not required<=global_privileges or not grant_option or not can_kill:
            fail('Reset requires a MySQL administrator with direct global CREATE/DROP/CREATE USER/PROCESS/SELECT and schema privileges, GRANT OPTION, and CONNECTION_ADMIN or SUPER to close old connections. Use root; inherited roles are not assumed.')

    def preflight(self):
        a=self.args
        self.info={}; self.metadata={}; self.vhosts={}; self.inventory={}
        if os.geteuid()!=0: fail('Run this reset plan/apply as root')
        if not a.fresh_start or a.target!='production': fail('Fresh reset requires --fresh-start and covers both production and beta')
        if a.db_host not in ('localhost','127.0.0.1','::1'): fail('Fresh reset supports a local MySQL server only')
        if not self.base.is_absolute() or re.search(r'[\s"\'\\;$]',str(self.base)): fail('Base path must be an absolute simple path')
        if self.base!=deploy.BASE: fail('This one-time reset is scoped to '+str(deploy.BASE)+'; a different base needs a reviewed reset inventory')
        guarded_path(self.base,tree=True)
        if self.base.exists(): root_protected(self.base,directory=True)
        else:
            parent=self.base.parent
            while not parent.exists(): parent=parent.parent
            root_protected(parent,directory=True)
        # Only the app base itself may have its ownership/mode reset. Check all
        # existing ancestors without changing shared vhost directory permissions.
        for parent in self.base.parents:
            if parent.exists():
                root_protected(parent,directory=True)
                try: self.command(['runuser','-u','www-data','--','test','-x',str(parent)])
                except Failure: fail('The web-service user cannot traverse installation ancestor: '+str(parent))
        self.check_completed_reset()
        for program in ['php','mysql','systemctl','apache2ctl','curl','runuser']:
            if not shutil.which(program): fail('Missing dependency: '+program+'; no reset or package installation was performed')
        self.command(['apache2ctl','configtest'])
        modules=self.command(['apache2ctl','-M'])
        for module in ['rewrite_module','headers_module','proxy_fcgi_module','alias_module','dir_module','mime_module','authz_core_module']:
            if module not in modules: fail('Apache module required: '+module)
        self.php_version=self.command([self.php,'-r','if(PHP_VERSION_ID>=80200 && extension_loaded("pdo_mysql") && extension_loaded("curl") && extension_loaded("sodium") && extension_loaded("openssl") && defined("PASSWORD_ARGON2ID")){echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;exit(0);}exit(1);']).strip()
        if not re.fullmatch(r'8\.[234]',self.php_version): fail('A matching supported PHP CLI/FPM 8.2–8.4 pair is required')
        self.fpm=shutil.which('php-fpm'+self.php_version)
        if not self.fpm or not Path('/etc/php',self.php_version,'fpm/pool.d').is_dir(): fail('Matching PHP-FPM binary and pool directory missing')
        self.command([self.fpm,'-t'])
        if self.command(['systemctl','is-active','php'+self.php_version+'-fpm'],allowed=(0,1,3,4)).strip()!='active':
            fail('Required PHP-FPM service is not active; start/fix it before resetting data')
        for target in ENVIRONMENTS:
            root=self.package if target=='production' else Path(a.beta_release or self.package)
            self.info[target]=deploy.package_info(root,target)
            if self.info[target]['version']!=a.version: fail('Both environments must use the requested new release version')
            self.metadata[target]={'database':DATABASES[target],'database_user':NEW_USERS[target]}
            self.command([self.php,'-l',Path(self.info[target]['application'])/'public/index.php'])
        if not a.package_sha256 or not a.beta_package_sha256 or a.package_sha256!=a.beta_package_sha256:
            fail('Fresh reset requires one verified common release digest for both environments')
        self.find_vhosts()
        self.check_paths(); self.check_units(); self.check_cron()
        self.pool_paths=[]
        for target in ENVIRONMENTS:
            for path in Path('/etc/php').glob('*/fpm/pool.d/climate-control-'+target+'.conf'):
                guarded_path(path); root_protected(path); self.pool_paths.append(path)
        self.venv=None
        candidate=Path('/var/lib/climate-gateway/hap-venv')
        if candidate.exists() or a.with_hap:
            guarded_path(candidate,tree=True); root_protected(candidate,directory=True)
            if not (candidate/'bin/python').is_file(): fail('Existing HAP dependency environment is incomplete')
            self.command(['runuser','-u','www-data','--',candidate/'bin/python','-I','-c','import aiohomekit; import importlib.metadata; assert importlib.metadata.version("aiohomekit") == "3.2.20", "Expected pinned aiohomekit 3.2.20"'])
            self.venv=candidate
        server_uuid,version=self.db_auth()
        if not re.match(r'^8\.(0|4)\.',version): fail('Fresh reset requires MySQL/Percona 8.0 or 8.4')
        self.server_uuid=server_uuid
        self.check_admin_grants()
        self.server_port,self.server_socket=self.sql('SELECT @@port, @@socket;').strip().split('\t')
        self.partial_revokes=self.sql('SELECT @@partial_revokes;').strip()=='1'
        self.pdo_default_socket=self.command([self.php,'-r','echo ini_get("pdo_mysql.default_socket");']).strip()
        if a.db_host=='localhost':
            if not self.server_socket or not Path(self.server_socket).is_absolute() or any(c in self.server_socket for c in (';','\n','\r','\x00')):
                fail('MySQL local socket is unavailable or ambiguous; use --db-host 127.0.0.1 for an explicitly tested TCP connection')
            try: self.command(['runuser','-u','www-data','--','test','-w',self.server_socket])
            except Failure: fail('The web-service user cannot access the selected MySQL socket: '+self.server_socket)
            self.app_endpoint='unix_socket='+self.server_socket
        else:
            # The administrator already connected over this exact loopback TCP
            # address/port, so provisioning cannot silently choose another DB.
            self.app_endpoint='host='+a.db_host+';port='+self.server_port
        self.inspect_identities(); self.inspect_accounts()
        self.existing_databases=[line for line in self.sql("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('tado_gateway_chatgpt','tado_gateway_production','tado_gateway_beta') ORDER BY SCHEMA_NAME;").splitlines() if line]
        if not self.resolved_email and a.apply:
            if not sys.stdin.isatty(): fail('Noninteractive reset needs --admin-email EMAIL')
            self.resolved_email=input('New administrator email (used independently in both environments): ').strip()
        if self.resolved_email:
            try: self.helper_call('validate-email',input={'email':self.resolved_email})
            except Failure: fail('Invalid administrator email; nothing was reset')
        return self.plan()

    def plan(self):
        return {'operation':'ONE-TIME DESTRUCTIVE RESET','environments':{target:{'version':info['version'],'schema':info['schema'],'database':DATABASES[target],'database_user':NEW_USERS[target],'url':self.health_url+('/beta/' if target=='beta' else '/'),'physical_control':'disabled initially' if target=='production' else 'always disabled'} for target,info in self.info.items()},'drop_databases':list(RESET_DATABASES),'existing_databases':getattr(self,'existing_databases',[]),'retire_database_accounts':[account_sql(*a) for a in self.retired_accounts],'delete_paths':[str(p) for p,_,_ in self.reset_paths],'cancel_units':list(KNOWN_UNITS),'delete_unit_files_and_dropins':[str(p) for p,_,_ in self.unit_paths],'replace_fpm_pools':[str(p) for p in self.pool_paths],'administrator_email':self.resolved_email or 'asked interactively before apply','tado_authorization':'old local tokens, pending validation, accounts, caches and encryption keys erased; authenticate again','hap_pairings':'local pairing files erased; bridge-side pairing is not changed by deleting server files','timers':'new environment timers installed disabled and stopped','hap_dependency':str(self.venv) if self.venv else None,'backups':'none created; old /var/backups/climate-control deleted','journal_directory':str(JOURNALS),'preserved_infrastructure':['shared Apache/PHP/MySQL services','existing virtual hosts and TLS certificate files','source download directory and @fossils','reusable HAP Python dependency environment'],'future_upgrades':'normal --auto / explicit-version upgrades preserve all environment data; reset is not stored as a default','status':'preflight passed; no reset changes made'}

    def journal(self,phase,**extra):
        self.phase=phase
        if self.journal_directory:
            atomic_write(self.journal_directory/'journal.json',json.dumps({'operation':'one-time-fresh-start','phase':phase,'destructive_started':self.destructive_started,'base':str(self.base),**extra},indent=2)+'\n')
        print(phase.replace('_',' ').capitalize(),flush=True)

    def install_gate(self):
        APACHE.mkdir(parents=True,exist_ok=True,mode=0o755)
        atomic_write(APACHE/'maintenance.conf',deploy.render_gate('all'),0o644)
        # Preserve a valid previous route file during the first gate reload. If
        # absent, create a harmless placeholder rather than a broken Include.
        if not (APACHE/'routes.conf').exists(): atomic_write(APACHE/'routes.conf','# Fresh environment routes are pending.\n',0o644)
        for path,text in self.vhosts.items():
            replacement=deploy.insert_include(text,self.base,APACHE/'routes.conf')
            if replacement!=text: atomic_write(path,replacement,stat.S_IMODE(path.stat().st_mode))
        self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
        self.http_probe('production',maintenance=True)
        # Also prove /beta routes are gated, including a previous working split.
        old_initialize=self.args.initialize
        self.args.initialize=False
        try: self.http_probe('beta',maintenance=True)
        finally: self.args.initialize=old_initialize

    def stop_units(self):
        for suffix in ('.timer','.service'):
            for name in KNOWN_UNITS:
                if not name.endswith(suffix): continue
                load=self.command(['systemctl','show','--property=LoadState','--value',name],allowed=(0,1,4)).strip()
                if load in ('loaded','masked','error'):
                    self.command(['systemctl','stop',name],timeout=330)
                    self.command(['systemctl','disable',name],allowed=(0,1,4))
                active=self.command(['systemctl','is-active',name],allowed=(0,1,3,4)).strip()
                if active in ('active','activating','deactivating','reloading'): fail('Old application unit is still running: '+name)
                self.command(['systemctl','reset-failed',name],allowed=(0,1,3,4))

    def lock_and_drain(self):
        # Closing dedicated accounts prevents a slow old PHP request from opening
        # a new connection after a momentarily empty PROCESSLIST.
        for user,host in self.retired_accounts:
            self.sql('ALTER USER '+account_sql(user,host)+' ACCOUNT LOCK;')
        db_list=','.join("'"+db+"'" for db in RESET_DATABASES)
        usernames=sorted({user for user,_ in self.retired_accounts})
        user_clause=' OR USER IN ('+','.join("'"+u+"'" for u in usernames)+')' if usernames else ''
        query=f'SELECT ID FROM information_schema.PROCESSLIST WHERE (DB IN ({db_list}){user_clause}) AND ID<>CONNECTION_ID();'
        deadline=time.monotonic()+self.args.drain_timeout
        while True:
            identifiers=[value for value in self.sql(query).splitlines() if value]
            if not identifiers: break
            for value in identifiers:
                if not value.isdigit(): fail('Unexpected process metadata during reset')
                # The connection may exit between the snapshot and KILL. A second
                # inventory pass, rather than a blind ignored error, proves drain.
                try: self.sql('KILL CONNECTION '+value+';')
                except Failure: pass
            if time.monotonic()>=deadline: fail('Application database connections did not stop; reset remains in maintenance')
            time.sleep(.2)

    def delete_old_installation(self):
        # Mark before the first account or schema change: interruption may occur
        # after the server committed a statement but before its reply arrived.
        self.destructive_started=True; self.journal('deleting_old_databases_and_accounts')
        self.lock_and_drain()
        for database in RESET_DATABASES: self.sql('DROP DATABASE IF EXISTS `'+database+'`;')
        for user,host in self.retired_accounts: self.sql('DROP USER IF EXISTS '+account_sql(user,host)+';')
        self.journal('removing_old_application_state_and_units')
        for path,tree,link in self.unit_paths: remove_path(path,tree=tree,link=link)
        for path in self.pool_paths: remove_path(path)
        for path,tree,link in self.reset_paths: remove_path(path,tree=tree,link=link)
        # Clear old runtime service bookkeeping after files/drop-ins are gone.
        self.command(['systemctl','daemon-reload'])
        for name in KNOWN_UNITS: self.command(['systemctl','reset-failed',name],allowed=(0,1,3,4))

    def configure_fresh(self):
        gid=grp.getgrnam('www-data').gr_gid
        # New credentials for each environment and each loopback transport.
        self.new_accounts=[]
        for target in ENVIRONMENTS:
            key=PRIVATE/target/'tado.key'; atomic_write(key,secrets.token_hex(32)+'\n',0o640)
            password=secrets.token_hex(32)
            endpoint=getattr(self,'app_endpoint','host=127.0.0.1;port='+str(self.server_port))
            dsn=f'mysql:{endpoint};dbname={DATABASES[target]};charset=utf8mb4'
            config=PRIVATE/target/'config.php'
            self.helper_call('configure',Path(self.info[target]['installed'])/'config.example.php',config,input={'dsn':dsn,'user':NEW_USERS[target],'password':password,'key_file':str(key),'origin':self.health_url})
            for path in (key,config): os.chown(path,0,gid); path.chmod(0o640)
            self.sql('CREATE DATABASE `'+DATABASES[target]+'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;')
            # MySQL's hostname resolution can represent a loopback TCP client as
            # localhost or 127.0.0.1. Both accounts have identical narrow grants.
            for host in ('localhost','127.0.0.1','::1'):
                account=account_sql(NEW_USERS[target],host)
                schema=DATABASES[target] if self.partial_revokes else DATABASES[target].replace('_',r'\_')
                self.sql('CREATE USER '+account+" IDENTIFIED BY '"+password+"';\nGRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON `"+schema+'`.* TO '+account+';')
                self.new_accounts.append((NEW_USERS[target],host))
            password=''
            credentials=self.helper_call('initialize',config,self.info[target]['installed'],self.info[target]['schema'],input={'email':self.resolved_email,'environment':target})
            atomic_write(PRIVATE/target/'initial-credentials.json',credentials+'\n',0o600)
            self.metadata[target]=json.loads(self.helper_call('inspect',config))

    def configure_services(self):
        for target in ENVIRONMENTS:
            atomic_write(Path('/etc/php')/self.php_version/'fpm/pool.d'/f'climate-control-{target}.conf',deploy.render_pool(target,self.php_version,self.base),0o644)
            for name,body in deploy.render_units(target,self.base,self.php,self.venv).items(): atomic_write(Path('/etc/systemd/system')/name,body,0o644)
            self.info[target]['hap']=bool(self.venv)
        self.command([self.fpm,'-t']); self.command(['systemctl','daemon-reload'])
        # Reload each affected PHP master without stopping other websites.
        versions={self.php_version}|{path.parts[3] for path in self.pool_paths}
        for version in sorted(versions):
            service='php'+version+'-fpm'
            active=self.command(['systemctl','is-active',service],allowed=(0,1,3,4)).strip()
            if active=='active': self.command(['systemctl','reload',service])
            elif version==self.php_version: fail('Required PHP-FPM service is not active')
        # New services and timers intentionally remain stopped and disabled.
        for target in ENVIRONMENTS:
            for name in deploy.render_units(target,self.base,self.php,self.venv):
                self.command(['systemctl','disable',name],allowed=(0,1,4))
                self.command(['systemctl','reset-failed',name],allowed=(0,1,3,4))

    def save_inventory(self,*,exposure_started=True,complete=True):
        value={'protocol':1,'base':str(self.base),'vhost_files':[str(p) for p in self.vhosts],'php_version':self.php_version,'fresh_start_complete':complete,'fresh_start_exposure_started':exposure_started,'installation_mode':'fresh-start','environments':{},'last_backup':None,'reset_journal':str(self.journal_directory),'updated_utc':dt.datetime.now(dt.timezone.utc).isoformat()}
        for target,info in self.info.items():
            value['environments'][target]={**{k:info[k] for k in ('version','schema','installed','hap')},'database':DATABASES[target]}
        value['connection_defaults']={name:getattr(self.args,name) for name in ('db_login_path','db_host','db_user','db_port','health_address','ca_file') if getattr(self.args,name) is not None}
        value['connection_defaults']['health_url']=self.health_url
        atomic_write(PRIVATE/'deployment.json',json.dumps(value,indent=2)+'\n')

    def failure_notice(self):
        if not self.journal_directory: return
        retry=('This reset reached route activation. Another destructive reset is blocked, because users may already have written new data. Complete forward repair of these same databases and release files; do not delete the deployment record to bypass this guard.' if self.exposure_started else 'Correct the reported preflight/runtime issue, then explicitly retry the same fresh-start command while the reset is incomplete. A retry erases any partial new databases and creates both environments again.')
        text=f'''# Fresh-start reset status

Last phase: {self.phase}
Destructive phase entered: {self.destructive_started}

This operation deliberately creates no copy of old SQL, credentials or runtime
state. Data already dropped or removed cannot be restored by this installer.
The site remains in maintenance after a failure, and application writers are
stopped. Do not remove the maintenance gate to expose an incomplete install.

Review journal.json and the private errors.log in this directory.
{retry}
Once fresh_start_complete is recorded, fresh-start refuses another reset;
normal upgrades preserve the new data.

Maintenance file: {APACHE/'maintenance.conf'}
Deployment record: {PRIVATE/'deployment.json'}
'''
        atomic_write(self.journal_directory/'STATUS.md',text)

    def apply(self):
        self.www_uid=pwd.getpwnam('www-data').pw_uid
        JOURNALS.mkdir(parents=True,exist_ok=True,mode=0o700); root_protected(JOURNALS,directory=True); JOURNALS.chmod(0o700)
        self.journal_directory=JOURNALS/(dt.datetime.now(dt.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-'+secrets.token_hex(3))
        self.journal_directory.mkdir(mode=0o700)
        self.runner.log=self.journal_directory/'errors.log'; atomic_write(self.runner.log,b'')
        atomic_write(self.journal_directory/'plan.json',json.dumps(self.plan(),indent=2)+'\n')
        self.failure_notice()
        handlers={}
        def interrupted(signum,frame): raise Failure('Reset interrupted by '+signal.Signals(signum).name)
        for signum in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP): handlers[signum]=signal.signal(signum,interrupted)
        try:
            self.journal('enabling_maintenance'); self.install_gate()
            self.journal('cancelling_old_timers_and_services'); self.stop_units()
            self.delete_old_installation()
            self.journal('installing_new_releases'); self.base.mkdir(parents=True,exist_ok=True)
            os.chown(self.base,0,grp.getgrnam('www-data').gr_gid); self.base.chmod(0o750)
            self.prepare_directories(); self.install_releases()
            self.journal('creating_two_fresh_databases'); self.configure_fresh()
            self.migrations()
            self.journal('configuring_fresh_services'); self.configure_services()
            for target in ENVIRONMENTS: self.fpm_probe(target)
            # Commit the reset-consumed guard BEFORE public routes can accept any
            # new writes. A later failure requires forward repair, never erasure.
            self.save_inventory(exposure_started=True,complete=False); self.exposure_started=True
            self.journal('activating_fresh_routes'); self.activate()
            self.save_inventory(); self.journal('complete'); self.failure_notice()
            for target in ENVIRONMENTS: print(target.capitalize()+' new sign-in credentials: '+str(PRIVATE/target/'initial-credentials.json'))
            print('Fresh start completed. All application polling/HAP services are paused until you configure the new environments. Future upgrades preserve their data.')
        except BaseException as error:
            for signum in handlers: signal.signal(signum,signal.SIG_IGN)
            with contextlib.suppress(Exception):
                atomic_write(APACHE/'maintenance.conf',deploy.render_gate('all'),0o644)
                self.command(['apache2ctl','configtest']); self.command(['systemctl','reload','apache2'])
            with contextlib.suppress(Exception): self.stop_units()
            self.failure_notice()
            message=str(error) if isinstance(error,(Failure,OSError,ValueError,subprocess.TimeoutExpired)) else type(error).__name__
            raise Failure(message+' Reset status: '+str(self.journal_directory/'STATUS.md')) from None
        finally:
            for signum,handler in handlers.items(): signal.signal(signum,handler)


def parser():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--fresh-start',action='store_true',required=True)
    p.add_argument('--target',choices=('production',),required=True); p.add_argument('--version',required=True)
    p.add_argument('--base',default=str(deploy.BASE)); p.add_argument('--source',required=True)
    mode=p.add_mutually_exclusive_group(); mode.add_argument('--plan',action='store_true'); mode.add_argument('--apply',action='store_true')
    p.add_argument('--beta-release'); p.add_argument('--package-sha256',required=True); p.add_argument('--beta-package-sha256',required=True)
    p.add_argument('--admin-email')
    p.add_argument('--vhost-file'); p.add_argument('--db-login-path'); p.add_argument('--db-host',default='localhost'); p.add_argument('--db-user',default='root'); p.add_argument('--db-port',type=int)
    p.add_argument('--health-url'); p.add_argument('--health-address'); p.add_argument('--ca-file')
    p.add_argument('--drain-timeout',type=int,default=300); p.add_argument('--with-hap',action='store_true'); p.add_argument('--debug',action='store_true')
    p.add_argument('--quiesced',action='store_true',help='Compatibility option; never bypasses actual maintenance, service stop or database drain')
    # Compatibility attributes used by the shared normal deployment helpers.
    p.set_defaults(initialize=True,legacy_config='/etc/climate-gateway/config.php')
    return p


def main(argv=None):
    args=parser().parse_args(argv)
    if not deploy.VERSION.fullmatch(args.version): fail('Invalid release version')
    if not 1<=args.drain_timeout<=900: fail('Drain timeout must be 1–900 seconds')
    if args.db_port is not None and not 1<=args.db_port<=65535: fail('Invalid MySQL port')
    if not ACCOUNT_NAME.fullmatch(args.db_user): fail('Invalid MySQL administrator user')
    for digest in (args.package_sha256,args.beta_package_sha256):
        if not re.fullmatch(r'[0-9a-f]{64}',digest): fail('Invalid verified package digest')
    engine=FreshEngine(args)
    try:
        if not args.apply:
            print(json.dumps(engine.preflight(),indent=2)); return 0
        # The launcher holds its own upgrade lock. Also serialize with both the
        # old standalone updater and normal deployment hooks. Never unlink locks.
        with contextlib.ExitStack() as stack:
            for name in ('climate-gateway-upgrade.lock','climate-control-deployment.lock'):
                path=Path('/run/lock')/name
                fd=os.open(path,os.O_CREAT|os.O_RDWR|os.O_NOFOLLOW,0o600)
                value=os.fstat(fd)
                if value.st_uid!=0 or not stat.S_ISREG(value.st_mode) or value.st_mode&0o022:
                    os.close(fd); fail('Unprotected deployment lock: '+str(path))
                lock=stack.enter_context(os.fdopen(fd,'a'))
                try: fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
                except BlockingIOError: fail('Another Climate deployment is running')
            engine.preflight(); engine.apply()
        return 0
    finally: engine.close()


if __name__=='__main__':
    try: sys.exit(main())
    except (Failure,OSError,ValueError,subprocess.TimeoutExpired) as error:
        print('ERROR: '+str(error),file=sys.stderr); sys.exit(1)
