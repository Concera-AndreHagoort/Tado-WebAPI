"""Exercise the real reset/initializer/schema path against an isolated Percona.

Systemd calls and filesystem ownership are substituted only in this test. All
SQL, account locking, connection termination, credentials and migrations are
executed by the production engine/helper. No host configuration or provider API
is used. The runtime binary is an unpacked, signed Percona distribution.
"""
from pathlib import Path
from unittest import mock
import contextlib
import copy
import hashlib
import json
import os
import socket
import subprocess
import sys
import tempfile
import time

WORK=Path(__file__).resolve().parents[1]
ROOT=WORK.parent
RUNTIME=ROOT/'runtime/percona'
EXTRACTED=RUNTIME/'extracted'
PHP=ROOT/'runtime/bin/php'
APP=WORK/'fresh-application'
sys.path.insert(0,str(WORK/'clean-deployment/deployment'))
import fresh
import deploy

env=os.environ.copy()
env['LD_LIBRARY_PATH']=str(EXTRACTED/'usr/lib/x86_64-linux-gnu')+':'+str(EXTRACTED/'lib/x86_64-linux-gnu')
env['PERCONA_TELEMETRY_DISABLE']='1'
env['PATH']=str(PHP.parent)+':'+env.get('PATH','')


def run(args,**kw):
    result=subprocess.run([str(x) for x in args],capture_output=True,text=True,
                          env=kw.pop('env',env),timeout=kw.pop('timeout',90),**kw)
    if result.returncode:
        raise RuntimeError('Test command failed: '+Path(str(args[0])).name+'; status '+str(result.returncode))
    return result.stdout


def require(condition,message):
    if not condition: raise AssertionError(message)


def main():
    results=[]
    data=RUNTIME/'fresh-data'
    for path in (data,RUNTIME/'fresh-files',RUNTIME/'fresh-tmp'):path.mkdir(exist_ok=True)
    with socket.socket() as reservation:
        reservation.bind(('127.0.0.1',0));port=reservation.getsockname()[1]
    common=[EXTRACTED/'usr/sbin/mysqld','--no-defaults','--basedir='+str(EXTRACTED/'usr'),
            '--datadir='+str(data),'--plugin-dir='+str(EXTRACTED/'usr/lib/mysql/plugin'),
            '--lc-messages-dir='+str(EXTRACTED/'usr/share/mysql'),
            '--secure-file-priv='+str(RUNTIME/'fresh-files'),'--tmpdir='+str(RUNTIME/'fresh-tmp'),
            '--innodb-buffer-pool-size=67108864','--innodb-use-native-aio=OFF','--mysqlx=OFF']
    if not (data/'auto.cnf').exists():
        run([*common,'--initialize-insecure','--log-error='+str(RUNTIME/'fresh-initialize.log')])
    with (RUNTIME/'fresh-server-output.log').open('w') as log:
        server=subprocess.Popen([str(x) for x in [*common,'--port='+str(port),'--bind-address=127.0.0.1',
                                '--socket=','--pid-file='+str(RUNTIME/'fresh-server.pid'),
                                '--log-error='+str(RUNTIME/'fresh-server.log')]],env=env,stdout=log,stderr=log)
        connection=None
        try:
            for attempt in range(150):
                if server.poll() is not None: raise RuntimeError('Isolated Percona stopped unexpectedly')
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.2):break
                except OSError:time.sleep(.2)
            else:raise RuntimeError('Isolated Percona did not become ready')
            client=[EXTRACTED/'usr/bin/mysql','--no-defaults','--host=127.0.0.1','--port='+str(port),
                    '--user=root','--batch','--skip-column-names']
            def sql(statement):return run(client,input=statement).strip()
            version=sql('SELECT VERSION();')
            print('Isolated Percona target: '+version,flush=True)
            for database in [*fresh.RESET_DATABASES,'climate_reset_unrelated','tadoXgatewayYbeta']:
                sql('DROP DATABASE IF EXISTS `'+database+'`;')
            for username in ('climate_production','climate_beta','cg_reset_old'):
                for host in ('localhost','127.0.0.1','::1'):sql("DROP USER IF EXISTS '"+username+"'@'"+host+"';")
            for database in fresh.RESET_DATABASES:
                sql('CREATE DATABASE `'+database+'`; CREATE TABLE `'+database+'`.old_state (token VARCHAR(60)); INSERT INTO `'+database+"`.old_state VALUES ('old-fixture-token');")
            sql("CREATE USER 'cg_reset_old'@'127.0.0.1' IDENTIFIED BY 'fixture-only-password'; GRANT ALL PRIVILEGES ON `tado_gateway_chatgpt`.* TO 'cg_reset_old'@'127.0.0.1';")
            sql("CREATE DATABASE climate_reset_unrelated; CREATE TABLE climate_reset_unrelated.sentinel (value INT); INSERT INTO climate_reset_unrelated.sentinel VALUES (31);")
            sql("CREATE DATABASE tadoXgatewayYbeta; CREATE TABLE tadoXgatewayYbeta.users (value INT); INSERT INTO tadoXgatewayYbeta.users VALUES (73);")
            dsn=f'mysql:host=127.0.0.1;port={port};dbname=tado_gateway_chatgpt'
            holder='$db=new PDO('+json.dumps(dsn)+',"cg_reset_old","fixture-only-password",[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);echo "ready\\n";fflush(STDOUT);fgets(STDIN);try{$db->query("SELECT 1");exit(0);}catch(Throwable $e){exit(7);}'
            connection=subprocess.Popen([str(PHP),'-r',holder],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,text=True)
            require(connection.stdout.readline().strip()=='ready','Legacy connection did not open')

            with tempfile.TemporaryDirectory(prefix='climate-fresh-db-fixture-') as name,contextlib.ExitStack() as stack:
                fixture=Path(name)
                private=fixture/'private';state=fixture/'state';base=fixture/'site'
                for module in (fresh,deploy):
                    stack.enter_context(mock.patch.object(module,'PRIVATE',private))
                    stack.enter_context(mock.patch.object(module,'STATE',state))
                stack.enter_context(mock.patch.object(os,'chown',lambda *args,**kw:None))
                args=fresh.parser().parse_args(['--fresh-start','--target','production','--version','0.5.30-dev',
                                               '--base',str(base),'--source',str(fixture),'--package-sha256','a'*64,
                                               '--beta-package-sha256','a'*64,'--admin-email','fixture@example.invalid'])
                calls=[]
                class RealDatabase(fresh.FreshEngine):
                    def sql(self,statement):return sql(statement)
                    def command(self,args,**kw):
                        if args[0]=='systemctl':calls.append(list(args));return ''
                        if args[0]=='runuser':args=args[4:]
                        chosen={**env,**kw.pop('env',{})}
                        return run(args,env=chosen,**kw)
                engine=RealDatabase(args)
                engine.php=str(PHP);engine.helper=WORK/'clean-deployment/deployment/fresh-db-tools.php'
                engine.old_identities=[{'database_user':'cg_reset_old'}]
                engine.check_admin_grants();engine.inspect_accounts()
                require(engine.retired_accounts==[('cg_reset_old','127.0.0.1')],'Scoped legacy account detection')
                engine.reset_paths=[];engine.unit_paths=[];engine.pool_paths=[]
                engine.delete_old_installation()
                connection.communicate('\n',timeout=10)
                require(connection.returncode==7,'Old open DB connection was not terminated')
                connection=None
                require(sql("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('tado_gateway_chatgpt','tado_gateway_production','tado_gateway_beta');")=='0','Old schemas remain')
                require(sql("SELECT COUNT(*) FROM mysql.user WHERE User='cg_reset_old';")=='0','Retired account remains')
                require(sql('SELECT value FROM climate_reset_unrelated.sentinel;')=='31','Unrelated database changed')
                results.append('Real account discovery, lock/connection termination, three-schema reset and scoped account deletion')
                engine.info={target:{'application':str(APP),'version':'0.5.30-dev','schema':15}
                             for target in fresh.ENVIRONMENTS}
                engine.www_uid=os.getuid();engine.server_port=str(port);engine.health_url='https://climate.example.invalid'
                engine.partial_revokes=sql('SELECT @@partial_revokes;')=='1'
                engine.prepare_directories();engine.install_releases();engine.configure_fresh();engine.migrations()
                credentials={target:json.loads((private/target/'initial-credentials.json').read_text()) for target in fresh.ENVIRONMENTS}
                for field in ('administrator_password','api_key'):
                    require(credentials['production'][field]!=credentials['beta'][field],'Shared '+field)
                require((private/'production/tado.key').read_bytes()!=(private/'beta/tado.key').read_bytes(),'Shared Tado key')
                table_counts={}
                for target,db in fresh.DATABASES.items():
                    counts=sql('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=\''+db+'\' ORDER BY TABLE_NAME;').splitlines()
                    table_counts[target]=len(counts)
                    require(len(counts)>=30,'Incomplete fresh schema')
                    for table in counts:
                        require(sql(f'SELECT COUNT(*) FROM `{db}`.`{table}`;')==('1' if table in ('tenants','users','api_keys') else '0'),'Unexpected seed data: '+target+'.'+table)
                    require(sql(f"SELECT token_hash FROM `{db}`.api_keys;")==hashlib.sha256(credentials[target]['api_key'].encode()).hexdigest(),'Fresh API key hash mismatch')
                    config=private/target/'config.php'
                    checks='$c=require $argv[1];$in=json_decode(stream_get_contents(STDIN),true);$d=new PDO($c["dsn"],$c["user"],$c["password"]);if(!password_verify($in["password"],$d->query("SELECT password_hash FROM users")->fetchColumn()))exit(2);if($c["physical_control"]["enabled"]!==false)exit(3);try{$d->query("SELECT * FROM `".$in["other"]."`.users");exit(4);}catch(PDOException $e){}echo "verified";'
                    other=fresh.DATABASES['beta' if target=='production' else 'production']
                    require(run([PHP,'-r',checks,config],input=json.dumps({'password':credentials[target]['administrator_password'],'other':other}))=='verified','Authentication/isolation check')
                    require(run([PHP,'-r',checks,config],input=json.dumps({'password':credentials[target]['administrator_password'],'other':'tadoXgatewayYbeta'}))=='verified','Underscore wildcard leaked database access')
                results.append('Both real 15-migration bootstraps: '+json.dumps(table_counts)+' tables, one admin/API key, zero provider/auth/session/history/demo data')
                results.append('Distinct password/API/Tado keys, valid password hashes, DB permissions deny cross-environment and underscore-wildcard access, physical control off')
                refuse=subprocess.run([str(PHP),str(engine.helper),'initialize',str(private/'beta/config.php'),str(APP),'15'],input=json.dumps({'email':'fixture@example.invalid','environment':'beta'}),env=env,text=True,capture_output=True,timeout=30)
                require(refuse.returncode!=0,'Initializer accepted nonempty database')
                results.append('Fresh initializer refuses an already populated database')
                snapshots={}
                for target,db in fresh.DATABASES.items():
                    sql(f"INSERT INTO `{db}`.provider_accounts (tenant_id,account_id,name,token_box,cache_json) VALUES (1,1,'Retain provider','sentinel-encrypted-token','{{\"homes\":[]}}');")
                    sql(f"INSERT INTO `{db}`.monitoring_home_samples (tenant_id,home_id,observed_at,inventory_json) VALUES (1,'sentinel-home',42,'{{\"retain\":true}}');")
                    snapshots[target]=(sql(f'SELECT * FROM `{db}`.users;'),sql(f'SELECT * FROM `{db}`.api_keys;'),sql(f'SELECT * FROM `{db}`.provider_accounts;'),sql(f'SELECT * FROM `{db}`.monitoring_home_samples;'))
                for target,db in fresh.DATABASES.items():
                    args_normal=deploy.parser().parse_args(['--target',target,'--version','0.5.30-dev','--base',str(base),'--package-sha256','a'*64])
                    normal=deploy.Engine(args_normal);normal.php=str(PHP);normal.helper=WORK/'clean-deployment/deployment/db-tools.php'
                    normal.command=engine.command;normal.info={target:engine.info[target]}
                    normal.metadata={target:normal.metadata_for(private/target/'config.php')}
                    normal.migrations()
                    after=(sql(f'SELECT * FROM `{db}`.users;'),sql(f'SELECT * FROM `{db}`.api_keys;'),sql(f'SELECT * FROM `{db}`.provider_accounts;'),sql(f'SELECT * FROM `{db}`.monitoring_home_samples;'))
                    require(after==snapshots[target],'Normal upgrade database phase changed '+target+' data')
                    require(not normal.existing_database_changed,'No-op schema check reported DDL')
                results.append('Normal upgrade schema path retains users, API keys, provider token/cache and history in each fresh database')
                require(sql('SELECT value FROM climate_reset_unrelated.sentinel;')=='31','Unrelated data changed during bootstrap')
                require(sql('SELECT value FROM tadoXgatewayYbeta.users;')=='73','Similar-name unrelated data changed')
                results.append('Unrelated database survives reset, bootstrap and normal upgrade schema checks')
            report={'engine':version,'scope':'Isolated temporary Percona instance; actual SQL and PHP, systemd/ownership substituted; no live deployment/provider requests','results':results}
            (RUNTIME/'fresh-validation.json').write_text(json.dumps(report,indent=2)+'\n')
            print(json.dumps(report,indent=2),flush=True)
        finally:
            if connection is not None:
                connection.kill();connection.communicate(timeout=10)
            server.terminate()
            try:server.wait(timeout=20)
            except subprocess.TimeoutExpired:server.kill();server.wait()


if __name__=='__main__':main()
