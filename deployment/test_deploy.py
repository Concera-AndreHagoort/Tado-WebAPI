#!/usr/bin/env python3
"""Deployment regression tests; never invoke host service or database commands."""
import importlib.util
import io
import contextlib
import json
import os
from pathlib import Path
import re
import socket
import struct
import subprocess
import tempfile
import threading
import unittest
from unittest.mock import patch

SPEC=importlib.util.spec_from_file_location('deployment',Path(__file__).with_name('deploy.py'))
deploy=importlib.util.module_from_spec(SPEC); SPEC.loader.exec_module(deploy)


class FakeRunner:
    def __init__(self): self.calls=[]; self.log=None
    def run(self,args,**kwargs): self.calls.append(([str(v) for v in args],kwargs)); return ''


class DeploymentTests(unittest.TestCase):
    def setUp(self):
        self.temporary=tempfile.TemporaryDirectory(); self.root=Path(self.temporary.name)
        self.base=self.root/'www'; self.base.mkdir()
        self.args=deploy.parser().parse_args(['--target','beta','--version','0.5.29-dev','--base',str(self.base),'--plan','--drain-timeout','1'])
        self.runner=FakeRunner(); self.engine=deploy.Engine(self.args,self.runner)

    def tearDown(self): self.temporary.cleanup()

    def test_patch_only_matching_vhost_and_preserve_tls(self):
        original=f'''<VirtualHost *:443>
ServerName unrelated.example
DocumentRoot /var/www/other/public
SSLCertificateFile /tls/other.pem
</VirtualHost>
<VirtualHost *:443>
ServerName climate-control.hagoort.org
DocumentRoot "{self.base}/public"
SSLCertificateFile /tls/climate.pem
SSLCertificateKeyFile /tls/climate.key
</VirtualHost>
'''
        result=deploy.insert_include(original,self.base,Path('/etc/apache2/climate-control/routes.conf'))
        self.assertIn('SSLCertificateFile /tls/climate.pem\nSSLCertificateKeyFile /tls/climate.key',result)
        self.assertEqual(result.split('</VirtualHost>',1)[0],original.split('</VirtualHost>',1)[0])
        self.assertEqual(result.count('Include "'),2)
        self.assertEqual(deploy.insert_include(result,self.base,Path('/etc/apache2/climate-control/routes.conf')),result)

    def test_reject_ambiguous_proxy_or_beta_alias(self):
        for directive in ['ProxyPass / http://backend/','Alias /beta/ /other/']:
            text=f'<VirtualHost *:443>\nDocumentRoot {self.base}/public\n{directive}\n</VirtualHost>\n'
            with self.assertRaises(deploy.Failure): deploy.insert_include(text,self.base,Path('/managed.conf'))

    def test_gate_scope_preserves_other_environment(self):
        prod=deploy.render_gate('production'); beta=deploy.render_gate('beta')
        self.assertIn('!^/beta(?:/|$)',prod)
        self.assertIn(' %{REQUEST_URI} ^/beta(?:/|$)',beta)
        self.assertNotIn('RewriteRule',deploy.render_gate())
        for path in ['/beta','/beta/','/beta/api/v1/session']:
            self.assertTrue(re.match(r'^/beta(?:/|$)',path))
        for path in ['/','/api/v1/session','/betamax']:
            self.assertFalse(re.match(r'^/beta(?:/|$)',path))

    def test_distinct_pool_paths_and_environment(self):
        prod=deploy.render_pool('production','8.4',self.base)
        beta=deploy.render_pool('beta','8.4',self.base)
        self.assertIn('listen = /run/php/climate-control-production.sock',prod)
        self.assertIn('env[CLIMATE_BASE_PATH] = "/beta"',beta)
        self.assertNotIn("env[CLIMATE_BASE_PATH]",prod)
        self.assertNotIn(' = ""',prod+beta)
        self.assertIn('env[CLIMATE_CONFIG] = "/etc/climate-control/beta/config.php"',beta)
        self.assertIn('request_terminate_timeout = 300s',prod)
        self.assertNotIn('/etc/climate-gateway/config.php',prod+beta)

    def test_units_do_not_share_hap_state_or_socket(self):
        for target in deploy.ENVIRONMENTS:
            result=deploy.render_units(target,self.base,'/usr/bin/php8.4',Path('/shared/hap-venv'))
            service=result[f'climate-control-{target}-hap.service']
            self.assertIn(f'StateDirectory=climate-control/{target}/hap',service)
            self.assertIn(f'/run/climate-control-{target}-hap/control.sock',service)
            self.assertIn(f'{self.base}/{target}/current/services/hap/service.py',service)
        self.assertEqual(len(deploy.render_units('production',self.base,'/usr/bin/php8.4',None)),2)

    def test_package_migration_sequence_and_target(self):
        package=self.root/'package'; app=package/'application'
        for required in ['public/index.php','src/Core.php','src/Environment.php','bin/migrate.php','config.example.php']:
            path=app/required; path.parent.mkdir(parents=True,exist_ok=True); path.write_text('<?php')
        (app/'migrations').mkdir()
        for n in range(1,13): (app/'migrations'/f'{n:03}.sql').write_text('SELECT 1;')
        (package/'release.json').write_text(json.dumps({'version':'0.5.22-dev','targets':['production']}))
        self.assertEqual(deploy.package_info(package,'production')['schema'],12)
        with self.assertRaises(deploy.Failure): deploy.package_info(package,'beta')
        (app/'migrations/006.sql').unlink()
        with self.assertRaises(deploy.Failure): deploy.package_info(package,'production')

    def test_atomic_link_refuses_real_directory(self):
        destination=self.root/'current'; destination.mkdir()
        with self.assertRaises(deploy.Failure): deploy.atomic_symlink(destination,'release')
        self.assertTrue(destination.is_dir()); self.assertFalse(destination.is_symlink())

    def test_atomic_link_changes_only_pointer(self):
        destination=self.root/'current'; destination.symlink_to('old')
        deploy.atomic_symlink(destination,'new')
        self.assertEqual(os.readlink(destination),'new')

    def test_gate_is_verified_before_stopping_and_draining(self):
        self.engine.metadata={'beta':{'database_user':'app','database':'beta_db'}}
        self.engine.selected_units=['climate-control-beta-monitor.timer','climate-control-beta-monitor.service']
        self.engine.units={n:{'active':True} for n in self.engine.selected_units}
        old_run=self.runner.run
        def run(args,**kwargs):
            result=old_run(args,**kwargs)
            return 'loaded\n' if 'LoadState' in ' '.join(map(str,args)) else result
        self.runner.run=run
        order=[]; results=iter(['2','1','0'])
        self.engine.http_probe=lambda *args,**kwargs: order.append('http503')
        self.engine.sql=lambda query: order.append(query) or next(results)
        with patch.object(deploy,'APACHE',self.root/'apache'),patch.object(deploy.time,'sleep'):
            self.engine.gate()
        self.assertEqual(order[0],'http503')
        self.assertEqual(len(order),4)
        self.assertTrue(all("USER='app' AND DB='beta_db'" in query for query in order[1:]))
        self.assertTrue(all('COMMAND' not in query for query in order[1:])) # Include sleeping in-flight PDO.
        stops=[cmd for cmd,_ in self.runner.calls if cmd[:2]==['systemctl','stop']]
        self.assertEqual(len(stops),2)

    def test_inactive_at_preflight_writer_is_stopped_after_its_timer(self):
        self.engine.metadata={'beta':{'database_user':'app','database':'beta_db'}}
        self.engine.selected_units=['climate-control-beta-monitor.service','climate-control-beta-monitor.timer']
        self.engine.units={n:{'active':False} for n in self.engine.selected_units}
        self.engine.http_probe=lambda *a,**k:None; self.engine.sql=lambda query:'0'
        old_run=self.runner.run
        def run(args,**kwargs):
            result=old_run(args,**kwargs)
            return 'loaded\n' if 'LoadState' in ' '.join(map(str,args)) else result
        self.runner.run=run
        with patch.object(deploy,'APACHE',self.root/'apache'): self.engine.gate()
        stops=[args[2] for args,_ in self.runner.calls if args[:2]==['systemctl','stop']]
        self.assertEqual(stops,['climate-control-beta-monitor.timer','climate-control-beta-monitor.service'])

    def test_process_privilege_cannot_be_confused_with_schema_grant(self):
        self.assertTrue(deploy.has_process_privilege("GRANT ALL PRIVILEGES ON *.* TO 'root'@'localhost' WITH GRANT OPTION"))
        self.assertTrue(deploy.has_process_privilege("GRANT SELECT, PROCESS, CREATE USER ON *.* TO 'admin'@'localhost'"))
        self.assertFalse(deploy.has_process_privilege("GRANT ALL PRIVILEGES ON `climate`.* TO 'admin'@'localhost'"))
        self.assertFalse(deploy.has_process_privilege("GRANT SELECT ON *.* TO 'admin'@'localhost'"))

    def test_drain_timeout_happens_without_ddl(self):
        self.engine.metadata={'beta':{'database_user':'app','database':'beta_db'}}
        self.engine.selected_units=[]; self.engine.http_probe=lambda *a,**k:None
        queries=[]; self.engine.sql=lambda query: queries.append(query) or '1'
        with patch.object(deploy,'APACHE',self.root/'apache'),patch.object(deploy.time,'monotonic',side_effect=[0,2]):
            with self.assertRaisesRegex(deploy.Failure,'did not drain'): self.engine.gate()
        self.assertFalse(self.engine.changed_database)
        self.assertTrue(all(query.startswith('SELECT') for query in queries))

    def test_restore_before_ddl_restores_exact_vhost_bytes(self):
        path=self.root/'site.conf'; path.write_bytes(b'original\r\n')
        self.engine.update_file(path,'new\n')
        added=self.root/'new.conf'; self.engine.update_file(added,'added\n')
        self.engine.units={'writer.service':{'active':True}}
        self.engine.restore_before_schema()
        self.assertEqual(path.read_bytes(),b'original\r\n'); self.assertFalse(added.exists())
        self.assertIn((['systemctl','start','writer.service'],{'timeout':330}),self.runner.calls)

    def test_http_checks_route_identity(self):
        self.engine.health_url='https://climate-control.hagoort.org'
        self.engine.command=lambda *a,**k:'HTTP/1.1 401 Unauthorized\r\nX-Climate-Environment: beta\r\n\r\n{}\nCLIMATE_HTTP_STATUS:401'
        self.engine.http_probe('beta')
        with self.assertRaises(deploy.Failure): self.engine.http_probe('production')
        self.engine.command=lambda *a,**k:'HTTP/1.1 503 Service Unavailable\r\n\r\nClimate Control maintenance\nCLIMATE_HTTP_STATUS:503'
        self.engine.http_probe('beta',maintenance=True)

    def test_version_downgrade_order(self):
        self.assertLess(deploy.version_key('0.5.22-dev'),deploy.version_key('0.5.29-dev'))
        self.assertLess(deploy.version_key('0.5.29-dev'),deploy.version_key('0.5.29'))

    def _active_installation(self):
        destination=self.base/'beta/releases/climate-gateway_v0.5.29-dev'; destination.mkdir(parents=True)
        for required in ['public/index.php','src/Environment.php','bin/migrate.php']:
            path=destination/required; path.parent.mkdir(parents=True,exist_ok=True); path.write_text('<?php')
        (self.base/'beta/current').symlink_to('releases/'+destination.name)
        self.engine.args.package_sha256='a'*64
        self.engine.info={'beta':{'version':'0.5.29-dev','schema':15}}
        self.engine.inventory={'environments':{'beta':{'version':'0.5.29-dev','schema':15,'installed':str(destination)}}}
        receipt={'environment':'beta','version':'0.5.29-dev','schema':15,'package_sha256':'a'*64}
        (destination/'DEPLOYMENT.json').write_text(json.dumps(receipt))
        return destination

    def test_exact_active_package_is_idempotent(self):
        destination=self._active_installation()
        with patch.object(deploy,'root_protected'): self.assertTrue(self.engine.validate_current_installation())
        self.assertEqual(self.runner.calls,[])

    def test_same_version_different_digest_or_inactive_release_is_refused(self):
        destination=self._active_installation()
        self.engine.args.package_sha256='b'*64
        with patch.object(deploy,'root_protected'):
            with self.assertRaisesRegex(deploy.Failure,'different or unverified'): self.engine.validate_current_installation()
        self.engine.args.package_sha256='a'*64
        (self.base/'beta/current').unlink(); (self.base/'beta/current').symlink_to('releases/other')
        with patch.object(deploy,'root_protected'):
            with self.assertRaisesRegex(deploy.Failure,'not the recorded active'): self.engine.validate_current_installation()

    def test_php_config_helpers_disable_control_without_outputting_secrets(self):
        php=os.environ.get('CLIMATE_TEST_PHP','/workspace/scratch/4d0773e808df/runtime/bin/php')
        if not Path(php).is_file(): self.skipTest('Set CLIMATE_TEST_PHP to test PHP config helpers')
        source=self.root/'source.php'; dest=self.root/'production.php'
        source.write_text("<?php return ['providers'=>['tado_gen1'=>['api_url'=>'https://example.test/']], 'physical_control'=>['enabled'=>true]];")
        values={'dsn':'mysql:host=localhost;dbname=new_db','user':'new_user','password':'secret-used-only-in-test','key_file':'/private/new.key','origin':'https://example.test'}
        result=subprocess.run([php,str(Path(__file__).with_name('db-tools.php')),'configure-production',str(source),str(dest)],input=json.dumps(values),text=True,capture_output=True,check=True)
        self.assertEqual(result.stdout,''); self.assertEqual(result.stderr,'')
        result=subprocess.run([php,'-r','$c=require $argv[1];echo json_encode(["control"=>$c["physical_control"]["enabled"],"passkeys"=>$c["passkeys"]["enabled"],"dsn"=>$c["dsn"]]);',str(dest)],text=True,capture_output=True,check=True)
        self.assertEqual(json.loads(result.stdout),{'control':False,'passkeys':False,'dsn':values['dsn']})
        self.assertEqual(dest.stat().st_mode&0o777,0o640)

    def test_invalid_admin_email_rejected_before_loading_database_config(self):
        php=os.environ.get('CLIMATE_TEST_PHP','/workspace/scratch/4d0773e808df/runtime/bin/php')
        if not Path(php).is_file(): self.skipTest('Set CLIMATE_TEST_PHP to test PHP config helpers')
        source=self.root/'config.php'; marker=self.root/'config-was-loaded'
        source.write_text("<?php file_put_contents("+json.dumps(str(marker))+",'loaded');return [];")
        result=subprocess.run([php,str(Path(__file__).with_name('db-tools.php')),'initialize',str(source),str(self.root),'12'],input=json.dumps({'email':'invalid-email'}),text=True,capture_output=True)
        self.assertNotEqual(result.returncode,0); self.assertFalse(marker.exists()); self.assertEqual(result.stdout,'')

    def test_existing_schema_check_does_not_invoke_upgrade_or_mark_ddl(self):
        self.engine.info={'beta':{'installed':str(self.root/'beta')}}
        self.engine.metadata={'beta':{'database':'tado_gateway_chatgpt'}}
        self.engine.helper_call=lambda *a,**k:json.dumps({'database':'tado_gateway_chatgpt','tables':30})
        with contextlib.redirect_stdout(io.StringIO()): self.engine.migrations()
        self.assertFalse(self.engine.changed_database); self.assertFalse(self.engine.existing_database_changed)
        self.assertFalse(any('--upgrade' in args for args,_ in self.runner.calls))

    def test_recognized_forward_migration_marks_existing_database(self):
        self.engine.info={'beta':{'installed':str(self.root/'beta')}}
        self.engine.metadata={'beta':{'database':'tado_gateway_chatgpt'}}
        self.engine.helper_call=lambda *a,**k:json.dumps({'database':'tado_gateway_chatgpt','tables':30})
        calls=[]
        def command(args,**kwargs):
            calls.append([str(v) for v in args])
            if len(calls)==1: raise deploy.Failure('check failed')
            if '--dry-run' in args: return 'Migration 016 required: new field\n'
            return ''
        self.engine.command=command
        with contextlib.redirect_stdout(io.StringIO()): self.engine.migrations()
        self.assertTrue(self.engine.existing_database_changed)
        self.assertEqual(sum('--upgrade' in args for args in calls),1)

    def test_new_production_db_does_not_block_safe_old_route_restore(self):
        self._failure_recovery(existing_ddl=False,expected_restore=True)

    def test_existing_database_ddl_prevents_automatic_route_downgrade(self):
        self._failure_recovery(existing_ddl=True,expected_restore=False)

    def test_ordinary_upgrade_enables_target_monitoring_without_flag(self):
        self.engine.info={'beta':{'hap':True}}
        self.engine.units={}
        self.engine.wait_hap=lambda target: self.assertEqual(target,'beta')
        self.engine.verify_monitor_units=lambda target: self.assertEqual(target,'beta')
        self.assertFalse(self.args.with_hap)
        self.engine.resume()
        commands=[args for args,_ in self.runner.calls]
        for suffix in ('hap.service','hap-monitor.timer','monitor.timer'):
            name='climate-control-beta-'+suffix
            self.assertIn(['systemctl','enable',name],commands)
            self.assertIn(['systemctl','start',name],commands)
        self.assertFalse(any('production' in ' '.join(cmd) for cmd in commands))
        self.assertTrue(self.engine.runtime_resumed)

    def test_legacy_initial_split_retains_cloud_schedule_policy(self):
        self.args.initialize=True
        self.engine.info={'production':{'hap':False},'beta':{'hap':False}}
        self.engine.units={name:{'enabled':False} for name in deploy.LEGACY_UNITS}
        self.engine.resume()
        commands=[args for args,_ in self.runner.calls]
        self.assertIn(['systemctl','enable','climate-control-production-monitor.timer'],commands)
        self.assertIn(['systemctl','disable','climate-control-beta-monitor.timer'],commands)
        self.assertNotIn(['systemctl','start','climate-control-beta-monitor.timer'],commands)

    def repair_fixture(self, active):
        self.engine.info={'beta':{'installed':str(self.base/'beta/current')}}
        self.engine.inventory={'environments':{'beta':{'hap':True},'production':{'hap':True}}}
        self.engine.fpm_probe=lambda t:self.assertEqual(t,'beta')
        self.engine.http_probe=lambda t:self.assertEqual(t,'beta')
        self.engine.wait_hap=lambda t:self.assertEqual(t,'beta')
        runtime=self.root/'runtime';self.engine.ensure_hap_runtime=lambda t:runtime
        unit_dir=self.root/'units';unit_dir.mkdir()
        units=deploy.render_units('beta',self.base,self.engine.php,runtime)
        statuses={name:{'enabled':active,'active':active,'state':'active' if active else 'failed'} for name in units}
        if active:
            for name,body in units.items(): (unit_dir/name).write_text(body)
        self.engine.unit_status=lambda name:statuses[name]
        original=self.runner.run
        def run(args,**kw):
            value=original(args,**kw)
            if args[0]=='systemctl' and len(args)==3:
                name=args[2]
                if args[1]=='enable':statuses[name]['enabled']=True
                if args[1] in ('start','restart'):statuses[name].update(active=True,state='active')
            return value
        self.runner.run=run
        return unit_dir,units

    def test_same_version_repair_creates_missing_units_and_starts_failed_services(self):
        unit_dir,units=self.repair_fixture(False)
        with patch.object(deploy,'UNIT_DIR',unit_dir),patch.object(deploy,'root_protected'):
            self.engine.repair_current()
        self.assertEqual(set(p.name for p in unit_dir.iterdir()),set(units))
        commands=[args for args,_ in self.runner.calls]
        for suffix in ('hap.service','hap-monitor.timer','monitor.timer'):
            name='climate-control-beta-'+suffix
            self.assertIn(['systemctl','enable',name],commands)
            self.assertIn(['systemctl','reset-failed',name],commands)
            self.assertIn(['systemctl','start',name],commands)
        self.assertIn(['systemctl','daemon-reload'],commands)
        self.assertFalse(any('production' in ' '.join(cmd) for cmd in commands))
        self.assertFalse(any('--upgrade' in cmd for cmd in commands))

    def test_same_version_healthy_repair_never_restarts_or_reloads(self):
        unit_dir,_=self.repair_fixture(True)
        with patch.object(deploy,'UNIT_DIR',unit_dir),patch.object(deploy,'root_protected'):
            self.engine.repair_current()
        self.assertFalse(any(args[0]=='systemctl' for args,_ in self.runner.calls))

    def test_same_version_socket_failure_restarts_only_target_hap_once(self):
        unit_dir,_=self.repair_fixture(True)
        attempts=[]
        def wait(target):
            attempts.append(target)
            if len(attempts)==1: raise deploy.Failure('fixture socket error')
        self.engine.wait_hap=wait
        with patch.object(deploy,'UNIT_DIR',unit_dir),patch.object(deploy,'root_protected'):
            self.engine.repair_current()
        self.assertEqual(attempts,['beta','beta'])
        self.assertEqual([args for args,_ in self.runner.calls if args[0]=='systemctl'],[['systemctl','restart','climate-control-beta-hap.service']])

    def test_healthy_shared_runtime_reused_without_modification(self):
        state=self.root/'state'; (state/'beta').mkdir(parents=True)
        legacy=Path('/var/lib/climate-gateway/hap-venv')
        self.engine.hap_runtime_healthy=lambda path:path==legacy
        with patch.object(deploy,'STATE',state),patch.object(deploy,'root_protected'):
            self.assertEqual(self.engine.ensure_hap_runtime('beta'),legacy)
        self.assertEqual(self.runner.calls,[])
        self.assertEqual(list((state/'beta').iterdir()),[])

    def test_missing_runtime_provisioned_in_target_only(self):
        state=self.root/'state'; (state/'beta').mkdir(parents=True);(state/'production').mkdir()
        (state/'production'/'sentinel').write_text('keep')
        dest=state/'beta'/'hap-venv'
        self.engine.hap_runtime_healthy=lambda path:path==dest and (dest/'installed').exists()
        original=self.runner.run
        def run(args,**kw):
            value=original(args,**kw)
            if 'venv' in args: (dest/'bin').mkdir(exist_ok=True)
            if 'install' in args and 'pip' in args: (dest/'installed').write_text('ready')
            return value
        self.runner.run=run
        with patch.object(deploy,'STATE',state),patch.object(deploy,'root_protected'),patch.object(deploy.os,'chown'):
            self.assertEqual(self.engine.ensure_hap_runtime('beta'),dest)
        self.assertEqual((state/'production'/'sentinel').read_text(),'keep')
        self.assertTrue((dest/'installed').exists())
        self.assertFalse(any('production' in ' '.join(cmd) for cmd,_ in self.runner.calls))

    def test_runtime_install_failure_keeps_existing_runtime_and_pairing(self):
        state=self.root/'state'; (state/'beta'/'hap').mkdir(parents=True)
        (state/'beta'/'hap'/'pairings.json').write_text('unchanged')
        original=state/'beta'/'hap-venv';original.mkdir();(original/'keep').write_text('keep')
        self.engine.hap_runtime_healthy=lambda path:False
        self.runner.run=lambda args,**kw: (_ for _ in ()).throw(deploy.Failure('fixture failed'))
        with patch.object(deploy,'STATE',state),patch.object(deploy,'root_protected'):
            with self.assertRaises(deploy.Failure): self.engine.ensure_hap_runtime('beta')
        self.assertEqual((original/'keep').read_text(),'keep')
        self.assertEqual((state/'beta'/'hap'/'pairings.json').read_text(),'unchanged')
        self.assertEqual(sorted(p.name for p in (state/'beta').iterdir()),['hap','hap-venv'])

    def _failure_recovery(self,existing_ddl,expected_restore):
        self.engine.args.initialize=True; self.engine.args.target='production'
        self.engine.info={'production':{},'beta':{}}
        self.engine.plan=lambda:{'test':'failure recovery'}
        self.engine.snapshot_files=lambda:None
        self.engine.snapshot_quiesced_state=lambda:None
        self.engine.gate=lambda:None
        self.engine.backup_database=lambda *a:None
        self.engine.prepare_directories=lambda:None
        self.engine.install_releases=lambda:None
        def configured(): self.engine.changed_database=True
        self.engine.configure_initial=configured
        def migrated(): self.engine.existing_database_changed=existing_ddl
        self.engine.migrations=migrated
        self.engine.configure_services=lambda:None
        def probe(*a): raise deploy.Failure('test FPM failure')
        self.engine.fpm_probe=probe
        restored=[]; self.engine.restore_before_schema=lambda:restored.append(True)
        with patch.object(deploy,'BACKUPS',self.root/'backups'),patch.object(deploy,'APACHE',self.root/'apache'),patch.object(deploy,'root_protected'),contextlib.redirect_stdout(io.StringIO()):
            with self.assertRaisesRegex(deploy.Failure,'Recovery instructions'): self.engine.apply()
        self.assertEqual(bool(restored),expected_restore)
        self.assertTrue((self.engine.backup/'RECOVERY.md').is_file())
        if not expected_restore:
            self.assertIn('R=503',(self.root/'apache/maintenance.conf').read_text())
            self.assertTrue(any(args[:2]==['systemctl','stop'] for args,_ in self.runner.calls))

    def test_fastcgi_probe_reads_framed_response(self):
        # The workspace disallows Unix sockets. Exercise framing with a stream
        # which intentionally returns one byte per recv, as a real socket may.
        body=b'Content-Type: application/json\r\n\r\n{"environment":"beta","database":"beta_db"}'
        stream=struct.pack('!BBHHBB',1,6,1,len(body),0,0)+body+struct.pack('!BBHHBB',1,3,1,8,0,0)+b'\0'*8
        class FakeSocket:
            def __init__(self): self.remaining=stream; self.sent=b''
            def __enter__(self): return self
            def __exit__(self,*args): pass
            def settimeout(self,value): pass
            def connect(self,path): self.path=path
            def sendall(self,value): self.sent+=value
            def recv(self,n): value=self.remaining[:min(n,1)]; self.remaining=self.remaining[len(value):]; return value
        connection=FakeSocket()
        with patch.object(deploy.socket,'socket',return_value=connection): response=deploy.fastcgi_request('/fake/fpm.sock','/private/probe.php')
        self.assertIn(b'SCRIPT_FILENAME',connection.sent); self.assertIn(b'/private/probe.php',connection.sent)
        self.assertIn(b'"environment":"beta"',response)


if __name__=='__main__': unittest.main()
