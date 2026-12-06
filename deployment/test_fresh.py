#!/usr/bin/env python3
"""One-time reset regressions. Never operate on host service/database resources."""
import contextlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch,MagicMock

sys.path.insert(0,str(Path(__file__).parent))
import deploy
import fresh


class FakeRunner:
    def __init__(self): self.calls=[]; self.log=None
    def run(self,args,**kwargs):
        args=[str(a) for a in args]; self.calls.append((args,kwargs))
        if args[:2]==['systemctl','show']: return 'loaded\n'
        if args[:2]==['systemctl','is-active']:
            return 'active\n' if args[2].startswith('php') else 'inactive\n'
        return ''


class FreshTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory(); self.root=Path(self.tmp.name)
        self.base=self.root/'www'; self.base.mkdir()
        self.private=self.root/'etc-climate'; self.state=self.root/'state'
        self.args=fresh.parser().parse_args(['--fresh-start','--target','production','--version','0.5.30-dev','--source',str(self.root/'source'),'--base',str(self.base),'--package-sha256','a'*64,'--beta-package-sha256','a'*64,'--plan'])
        self.runner=FakeRunner(); self.engine=fresh.FreshEngine(self.args,self.runner)

    def tearDown(self): self.tmp.cleanup()

    def test_account_scope_exact_and_fail_closed(self):
        usage="GRANT USAGE ON *.* TO 'climate'@'localhost'\n"
        self.assertTrue(fresh.dedicated_grants(usage+"GRANT SELECT, INSERT, UPDATE, DELETE ON `tado_gateway_chatgpt`.* TO 'climate'@'localhost'"))
        self.assertTrue(fresh.dedicated_grants(usage))
        for extra in [
            "GRANT ALL PRIVILEGES ON *.* TO 'climate'@'localhost'",
            "GRANT SELECT ON `other`.* TO 'climate'@'localhost'",
            "GRANT SELECT ON `tado%`.* TO 'climate'@'localhost'",
            "GRANT 'shared_role'@'localhost' TO 'climate'@'localhost'",
            "GRANT SELECT ON `tado_gateway_chatgpt`.`users` TO 'climate'@'localhost'",
            "REVOKE INSERT ON `other`.* FROM 'climate'@'localhost'",
        ]: self.assertFalse(fresh.dedicated_grants(usage+extra),extra)

    def test_account_sql_rejects_injection(self):
        self.assertEqual(fresh.account_sql('climate_beta','127.0.0.1'),"'climate_beta'@'127.0.0.1'")
        for user,host in [("root' --",'localhost'),('root',"localhost';DROP USER root"),('','localhost')]:
            with self.assertRaises(deploy.Failure): fresh.account_sql(user,host)

    def test_mysql_grant_wildcards_are_not_treated_as_literal_underscores(self):
        pattern=fresh.db_grant_pattern('tado_gateway_beta')
        self.assertIsNotNone(pattern.fullmatch('tadoXgatewayYbeta'))
        exact=fresh.db_grant_pattern(r'tado\_gateway\_beta')
        self.assertIsNone(exact.fullmatch('tadoXgatewayYbeta'))
        self.assertIsNotNone(exact.fullmatch('tado_gateway_beta'))
        self.assertTrue(fresh.dedicated_grants("GRANT SELECT ON `tado\\_gateway\\_beta`.* TO 'climate_beta'@'localhost'"))

    def test_deletion_rejects_root_and_symlink_ancestors(self):
        real=self.root/'real'; real.mkdir()
        link=self.root/'alias'; link.symlink_to(real,target_is_directory=True)
        for path in [Path('/'),link,link/'child']:
            with self.assertRaises(deploy.Failure): fresh.guarded_path(path,tree=True,mounts=[])
        fresh.guarded_path(link,link=True)

    def test_deletion_rejects_nested_mount(self):
        target=self.root/'data'; target.mkdir()
        for mount in [target,target/'hap/bridge']:
            with self.assertRaises(deploy.Failure): fresh.guarded_path(target,tree=True,mounts=[mount])
        fresh.guarded_path(target,tree=True,mounts=[self.root/'unrelated'])

    def test_deletion_does_not_follow_links_inside_tree(self):
        outside=self.root/'outside'; outside.mkdir(); keep=outside/'keep'; keep.write_text('unrelated')
        target=self.root/'old-state'; target.mkdir(); (target/'escape').symlink_to(outside,target_is_directory=True)
        fresh.remove_path(target,tree=True)
        self.assertTrue(keep.exists()); self.assertFalse(target.exists())

    def test_completed_one_time_reset_refuses_repeat(self):
        self.private.mkdir(); (self.private/'deployment.json').write_text(json.dumps({'fresh_start_complete':True}))
        with patch.object(fresh,'PRIVATE',self.private),patch.object(fresh,'root_protected'):
            with self.assertRaisesRegex(deploy.Failure,'already completed'): self.engine.check_completed_reset()
        self.assertEqual(self.runner.calls,[])

    def test_partial_or_legacy_record_allows_explicit_reset(self):
        self.private.mkdir(); record=self.private/'deployment.json'
        with patch.object(fresh,'PRIVATE',self.private),patch.object(fresh,'root_protected'):
            for content in [{'protocol':1},{'fresh_start_complete':False}]:
                record.write_text(json.dumps(content)); self.engine.check_completed_reset()

    def test_activation_consumes_reset_before_success(self):
        self.private.mkdir(); record=self.private/'deployment.json'
        record.write_text(json.dumps({'fresh_start_complete':False,'fresh_start_exposure_started':True}))
        with patch.object(fresh,'PRIVATE',self.private),patch.object(fresh,'root_protected'):
            with self.assertRaisesRegex(deploy.Failure,'already reached route activation'): self.engine.check_completed_reset()

    def test_stop_timers_before_services_and_clear_failed(self):
        self.engine.stop_units()
        stops=[cmd[2] for cmd,_ in self.runner.calls if cmd[:2]==['systemctl','stop']]
        self.assertEqual(set(stops),set(fresh.KNOWN_UNITS))
        timer_indices=[i for i,n in enumerate(stops) if n.endswith('.timer')]
        service_indices=[i for i,n in enumerate(stops) if n.endswith('.service')]
        self.assertLess(max(timer_indices),min(service_indices))
        reset=[cmd[2] for cmd,_ in self.runner.calls if cmd[:2]==['systemctl','reset-failed']]
        self.assertEqual(set(reset),set(fresh.KNOWN_UNITS))

    def test_running_old_service_stops_reset(self):
        run=self.runner.run
        def custom(args,**kwargs):
            if list(args)[:2]==['systemctl','is-active']: return 'active\n'
            return run(args,**kwargs)
        self.runner.run=custom
        with self.assertRaisesRegex(deploy.Failure,'still running'): self.engine.stop_units()

    def test_lock_accounts_before_killing_and_draining(self):
        self.engine.retired_accounts=[('legacy','localhost')]
        queries=[]; responses=iter(['10\n20\n',''])
        def sql(query):
            queries.append(query)
            return next(responses) if query.startswith('SELECT ID') else ''
        self.engine.sql=sql
        with patch.object(fresh.time,'sleep'): self.engine.lock_and_drain()
        self.assertTrue(queries[0].startswith("ALTER USER 'legacy'@'localhost' ACCOUNT LOCK"))
        self.assertIn('KILL CONNECTION 10;',queries); self.assertIn('KILL CONNECTION 20;',queries)
        self.assertIn("DB IN ('tado_gateway_chatgpt','tado_gateway_production','tado_gateway_beta') OR USER IN ('legacy')",queries[1])
        self.assertNotIn('COMMAND',queries[1]) # Includes sleeping connections.

    def test_database_deletion_is_exact_and_after_drain(self):
        calls=[]; self.engine.retired_accounts=[('legacy','localhost')]
        self.engine.lock_and_drain=lambda:calls.append('drained')
        self.engine.sql=lambda q:calls.append(q)
        self.engine.journal=lambda p,**k:calls.append(p)
        self.engine.reset_paths=[]; self.engine.unit_paths=[]; self.engine.pool_paths=[]
        self.engine.delete_old_installation()
        drops=[q for q in calls if q.startswith('DROP DATABASE')]
        self.assertEqual(drops,[f'DROP DATABASE IF EXISTS `{db}`;' for db in fresh.RESET_DATABASES])
        self.assertLess(calls.index('drained'),calls.index(drops[0])); self.assertTrue(self.engine.destructive_started)
        self.assertIn("DROP USER IF EXISTS 'legacy'@'localhost';",calls)

    def test_unknown_namespace_units_refuse_even_disabled(self):
        def run(args,**kwargs):
            if list(args)[:2]==['systemctl','list-unit-files']: return 'climate-gateway.service disabled\n'
            return ''
        self.runner.run=run
        with self.assertRaisesRegex(deploy.Failure,'Unrecognized Climate units'): self.engine.check_units()

    def test_cron_detection_ignores_comments(self):
        self.assertFalse(self.engine.app_reference('# /var/www/climate-gateway/bin/monitor.php\n'))
        self.assertTrue(self.engine.app_reference('* * * * * php /var/www/climate-gateway/bin/monitor.php'))
        self.assertTrue(self.engine.app_reference('ExecStart=php '+str(self.base)+'/current/bin/monitor.php'))

    def test_existing_grants_conflict_refuses_before_mutation(self):
        self.engine.old_identities=[]
        queries=[]
        def sql(query,*,raw=False):
            queries.append(query)
            if query.startswith('SELECT User, Host FROM mysql.db'): return 'shared\tlocalhost\n'
            if query.startswith('SHOW GRANTS'): return "GRANT ALL PRIVILEGES ON *.* TO 'shared'@'localhost' WITH GRANT OPTION\n"
            return ''
        self.engine.sql=sql
        with self.assertRaisesRegex(deploy.Failure,'shared/global'): self.engine.inspect_accounts()
        self.assertTrue(all(q.startswith(('SELECT','SHOW')) for q in queries))

    def test_retry_uses_raw_grants_for_previously_created_accounts(self):
        self.engine.mysql='/usr/bin/mysql'
        self.engine.args.db_user='root'
        raw_grants=("GRANT USAGE ON *.* TO `climate_beta`@`127.0.0.1`\n"
                    +r"GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON `tado\_gateway\_beta`.* TO `climate_beta`@`127.0.0.1`"+'\n')
        def run(args,**kwargs):
            query=kwargs['input']
            if query.startswith('SHOW GRANTS'):
                return raw_grants if '--raw' in args else raw_grants.replace(chr(92),chr(92)*2)
            if query.startswith('SELECT User, Host FROM mysql.db'): return 'climate_beta\t127.0.0.1\n'
            if query.startswith('SELECT SCHEMA_NAME'): return 'tado_gateway_beta\nunrelated\n'
            return ''
        self.runner.run=run
        self.engine.inspect_accounts()
        self.assertEqual(self.engine.retired_accounts,[('climate_beta','127.0.0.1')])
        self.assertFalse(fresh.dedicated_grants(raw_grants.replace(chr(92),chr(92)*2)))

    def test_future_upgrade_accepts_recorded_new_beta_database(self):
        inventory={'installation_mode':'fresh-start','fresh_start_complete':True,'environments':{'production':{'database':'tado_gateway_production'},'beta':{'database':'tado_gateway_beta'}}}
        self.assertEqual(deploy.expected_database(inventory,'beta'),'tado_gateway_beta')
        self.assertEqual(deploy.expected_database(inventory,'production'),'tado_gateway_production')
        self.assertEqual(deploy.expected_database({'environments':{'beta':{}}},'beta'),'tado_gateway_chatgpt')
        for db in ['other','tado_gateway_production',None]:
            bad={'installation_mode':'fresh-start','environments':{'beta':{'database':db}}}
            with self.assertRaises(deploy.Failure): deploy.expected_database(bad,'beta')

    def test_future_upgrade_preserves_reset_guard_and_other_environment(self):
        engine=deploy.Engine(self.args,self.runner)
        engine.inventory={'installation_mode':'fresh-start','fresh_start_complete':True,'environments':{'production':{'database':'tado_gateway_production','version':'0.5.30-dev'}}}
        engine.info={'beta':{'version':'0.5.31-dev','schema':15,'installed':'/beta/new','hap':True}}
        engine.metadata={'beta':{'database':'tado_gateway_beta'}}
        engine.php_version='8.4'; engine.health_url='https://climate.example'; engine.backup='/private/backup'
        with patch.object(deploy,'PRIVATE',self.private): engine.save_inventory()
        result=json.loads((self.private/'deployment.json').read_text())
        self.assertTrue(result['fresh_start_complete'])
        self.assertEqual(result['environments']['production']['version'],'0.5.30-dev')
        self.assertEqual(result['environments']['beta']['database'],'tado_gateway_beta')
        self.assertNotIn('fresh_start',result['connection_defaults'])

    def test_plan_main_never_calls_apply(self):
        argv=['--fresh-start','--target','production','--version','0.5.30-dev','--source',str(self.root),'--package-sha256','a'*64,'--beta-package-sha256','a'*64,'--plan']
        instance=MagicMock(); instance.preflight.return_value={'operation':'plan'}
        with patch.object(fresh,'FreshEngine',return_value=instance),contextlib.redirect_stdout(io.StringIO()): self.assertEqual(fresh.main(argv),0)
        instance.preflight.assert_called_once(); instance.apply.assert_not_called(); instance.close.assert_called_once()

    def test_apply_orders_gate_stop_erase_create_activate_and_no_backup(self):
        events=[]; self.engine.info={t:{} for t in deploy.ENVIRONMENTS}
        self.engine.plan=lambda:{'test':True}
        for name in ['install_gate','stop_units','delete_old_installation','prepare_directories','install_releases','configure_fresh','migrations','configure_services','activate','save_inventory']:
            setattr(self.engine,name,lambda name=name,**kwargs:events.append(name))
        self.engine.fpm_probe=lambda t:events.append('probe-'+t)
        self.engine.backup_database=lambda *a:events.append('FORBIDDEN_BACKUP')
        with patch.object(fresh,'JOURNALS',self.root/'journals'),patch.object(fresh,'root_protected'),patch.object(fresh.os,'chown'),contextlib.redirect_stdout(io.StringIO()): self.engine.apply()
        self.assertEqual(events,['install_gate','stop_units','delete_old_installation','prepare_directories','install_releases','configure_fresh','migrations','configure_services','probe-production','probe-beta','save_inventory','activate','save_inventory'])

    def test_apply_failure_keeps_maintenance_and_stops_writers(self):
        events=[]; self.engine.info={t:{} for t in deploy.ENVIRONMENTS}; self.engine.plan=lambda:{'test':True}
        for name in ['install_gate','stop_units','delete_old_installation','prepare_directories','install_releases']:
            setattr(self.engine,name,lambda name=name:events.append(name))
        def broken(): raise deploy.Failure('fixture failure after delete')
        self.engine.configure_fresh=broken
        self.engine.restore_before_schema=lambda:events.append('FORBIDDEN_RESTORE')
        with patch.object(fresh,'JOURNALS',self.root/'journals'),patch.object(fresh,'APACHE',self.root/'apache'),patch.object(fresh,'root_protected'),patch.object(fresh.os,'chown'),contextlib.redirect_stdout(io.StringIO()):
            with self.assertRaisesRegex(deploy.Failure,'fixture failure'): self.engine.apply()
        self.assertEqual(events.count('stop_units'),2); self.assertNotIn('FORBIDDEN_RESTORE',events)
        self.assertIn('R=503',(self.root/'apache/maintenance.conf').read_text())


class StaticConfigTests(unittest.TestCase):
    def setUp(self):
        self.php=os.environ.get('CLIMATE_TEST_PHP') or shutil.which('php')
        if not self.php: self.skipTest('PHP runtime not installed')
        self.tmp=tempfile.TemporaryDirectory(); self.root=Path(self.tmp.name)
        self.helper=Path(__file__).with_name('fresh-db-tools.php')

    def tearDown(self):
        if hasattr(self,'tmp'): self.tmp.cleanup()

    def inspect(self,body):
        path=self.root/'old.php'; path.write_text(body)
        return subprocess.run([self.php,str(self.helper),'static-identity',str(path)],text=True,capture_output=True)

    def test_static_identity_never_executes_old_php(self):
        marker=self.root/'MUST_NOT_EXIST'
        result=self.inspect("<?php file_put_contents('"+str(marker)+"','executed'); return ['dsn'=>'mysql:host=localhost;dbname=tado_gateway_chatgpt','user'=>'old_user','password'=>'secret','providers'=>['tado_gen1'=>['encryption_key_file'=>'/etc/climate-gateway/tado.key']]];")
        self.assertEqual(result.returncode,0,result.stderr); self.assertFalse(marker.exists())
        value=json.loads(result.stdout); self.assertEqual(value['database_user'],'old_user'); self.assertNotIn('secret',result.stdout)

    def test_literal_var_export_array_accepted(self):
        result=self.inspect("<?php declare(strict_types=1); return array('dsn' => 'mysql:dbname=tado_gateway_beta;host=127.0.0.1','user' => 'climate_beta','providers'=>array('tado_gen1'=>array('encryption_key_file'=>'/etc/climate-control/beta/tado.key')));")
        self.assertEqual(result.returncode,0,result.stderr); self.assertEqual(json.loads(result.stdout)['database'],'tado_gateway_beta')

    def test_computed_or_ambiguous_identity_refused(self):
        for body in ["<?php return ['dsn'=>getenv('DSN'),'user'=>'app'];","<?php return ['dsn'=>'mysql:dbname=tado_gateway_beta','user'=>'root','user'=>'app'];","<?php return ['dsn'=>'mysql:dbname=tado_gateway_beta','user'=>'app'.'2'];"]:
            result=self.inspect(body); self.assertNotEqual(result.returncode,0)


if __name__=='__main__': unittest.main()
