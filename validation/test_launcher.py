"""Release selection and untrusted archive regression tests. No host changes."""
import hashlib
import importlib.machinery
import importlib.util
import json
import os
import pwd
from pathlib import Path
import stat
import tempfile
import unittest
from unittest import mock
import warnings
import zipfile

SOURCE = Path(__file__).resolve().parent.parent / 'climate-control-upgrade'
loader = importlib.machinery.SourceFileLoader('climate_launcher', str(SOURCE))
spec = importlib.util.spec_from_loader(loader.name, loader)
launcher = importlib.util.module_from_spec(spec)
loader.exec_module(launcher)


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        # The launcher requires protected ancestors; shared /tmp is not suitable.
        self.temporary = tempfile.TemporaryDirectory(prefix='climate-release-tests-', dir=pwd.getpwuid(os.getuid()).pw_dir)
        self.root = Path(self.temporary.name)
        self.source = self.root/'source'; self.source.mkdir(mode=0o700)
        self.stage = self.root/'stage'; self.stage.mkdir(mode=0o700)

    def tearDown(self):
        self.temporary.cleanup()

    def package(self, version='0.5.29-dev', target='beta', extra=None, destination=None, manifest=None):
        path = (destination or self.source)/('climate-gateway-v'+version+'.zip')
        data = {'release.json':json.dumps(manifest or {'protocol':1,'version':version,'deployable':True,'targets':[target]}),
                'deploy.sh':'echo MUST_NOT_EXECUTE\n', 'application/public/index.php':'<?php echo "fixture";\n',
                'application/src/Environment.php':'<?php // fixture\n'}
        data.update(extra or {})
        with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED) as z:
            for name, body in data.items():z.writestr(name,body)
        self.checksum(path)
        return path

    def checksum(self,path):
        path.with_name(path.name+'.sha256').write_text(hashlib.sha256(path.read_bytes()).hexdigest()+'  '+path.name+'\n')

    def stage_archive(self,path):
        staged=self.stage/'snapshot.zip'
        launcher.snapshot_archive(self.source,path.name,staged)
        return launcher.extract_archive(staged,self.stage/'application',path.name)

    def test_complete_package(self):
        result=self.stage_archive(self.package())
        self.assertEqual(result['targets'],['beta'])

    def test_archive_folder_never_selected(self):
        fossils=self.source/'@fossils';fossils.mkdir()
        self.package('9.9.9-dev',destination=fossils)
        self.package()
        self.assertEqual(launcher.candidates(self.source),['climate-gateway-v0.5.29-dev.zip'])

    def test_final_version_sorts_after_development(self):
        self.package('0.5.29-dev');self.package('0.5.29')
        self.assertEqual(launcher.candidates(self.source)[0],'climate-gateway-v0.5.29.zip')

    def test_hotfix_versions(self):
        for version in ('0.5.45','0.5.45-dev','0.5.45.1-dev','0.5.46-dev'):
            self.package(version)
        self.assertEqual(launcher.candidates(self.source),['climate-gateway-v'+v+'.zip' for v in ('0.5.46-dev','0.5.45.1-dev','0.5.45','0.5.45-dev')])
        selected=launcher.select_release(self.source,self.stage,'beta','0.5.45.1-dev')
        self.assertEqual(selected['manifest']['version'],'0.5.45.1-dev')

    def test_initial_split_uses_separate_packages(self):
        self.package('0.5.22-dev','production');self.package()
        prod=launcher.select_release(self.source,self.stage,'production','0.5.22-dev')
        beta=launcher.select_release(self.source,self.stage,'beta')
        self.assertNotEqual(prod['root'],beta['root'])
        self.assertNotEqual(prod['sha256'],beta['sha256'])
        self.assertEqual(prod['manifest']['version'],'0.5.22-dev')
        self.assertEqual(beta['manifest']['version'],'0.5.29-dev')

    def test_wrong_target_refused(self):
        self.package('0.5.22-dev','production')
        with self.assertRaisesRegex(launcher.ReleaseError,'No compatible beta'):
            launcher.select_release(self.source,self.stage,'beta')

    def test_tampering_refused(self):
        path=self.package();path.write_bytes(path.read_bytes()+b'tampered')
        with self.assertRaisesRegex(launcher.ReleaseError,'Checksum mismatch'):self.stage_archive(path)

    def test_verified_copy_unaffected_by_later_replacement(self):
        path=self.package();staged=self.stage/'snapshot.zip'
        launcher.snapshot_archive(self.source,path.name,staged)
        path.write_bytes(b'changed after verification')
        self.assertEqual(launcher.extract_archive(staged,self.stage/'application',path.name)['version'],'0.5.29-dev')

    def test_symlink_input_refused(self):
        path=self.package();real=self.root/'outside.zip';path.rename(real);path.symlink_to(real)
        with self.assertRaises(OSError):self.stage_archive(path)

    def test_unsafe_member_refused(self):
        for name in ('../outside','/absolute','application/../outside','application\\outside'):
            with self.subTest(name=name):
                path=self.package(extra={name:'bad'})
                staged=self.stage/'snapshot.zip'
                launcher.snapshot_archive(self.source,path.name,staged)
                with self.assertRaisesRegex(launcher.ReleaseError,'Unsafe ZIP path'):
                    launcher.extract_archive(staged,self.stage/'application',path.name)
                staged.unlink();(self.stage/'application').rmdir()

    def test_symlink_member_refused(self):
        path=self.package()
        with zipfile.ZipFile(path,'a') as z:
            entry=zipfile.ZipInfo('application/link');entry.create_system=3
            entry.external_attr=(stat.S_IFLNK|0o777)<<16;z.writestr(entry,'/etc/passwd')
        self.checksum(path)
        with self.assertRaisesRegex(launcher.ReleaseError,'ZIP links'):self.stage_archive(path)

    def test_duplicate_member_refused(self):
        path=self.package()
        with warnings.catch_warnings():
            warnings.simplefilter('ignore')
            with zipfile.ZipFile(path,'a') as z:z.writestr('application/public/index.php','duplicate')
        self.checksum(path)
        with self.assertRaisesRegex(launcher.ReleaseError,'Duplicate'):self.stage_archive(path)

    def test_preparation_archive_refused(self):
        path=self.package(manifest={'protocol':1,'version':'0.5.29-dev','deployable':False,'targets':[]})
        with self.assertRaisesRegex(launcher.ReleaseError,'preparation material'):self.stage_archive(path)

    def test_manifest_version_must_match(self):
        path=self.package(manifest={'protocol':1,'version':'0.5.28-dev','deployable':True,'targets':['beta']})
        with self.assertRaisesRegex(launcher.ReleaseError,'version differ'):self.stage_archive(path)

    def test_other_user_write_refused(self):
        path=self.package();path.chmod(0o666)
        with self.assertRaisesRegex(launcher.ReleaseError,'writable'):self.stage_archive(path)

    def test_launcher_bytes_are_pinned(self):
        copied=self.root/'launcher-copy'
        before=SOURCE.read_bytes();copied.write_bytes(before)
        loading=importlib.machinery.SourceFileLoader('launcher_copy',str(copied))
        copied_spec=importlib.util.spec_from_loader(loading.name,loading)
        module=importlib.util.module_from_spec(copied_spec);loading.exec_module(module)
        copied.write_bytes(b'changed while a deployment was running')
        self.assertEqual(module.LAUNCHER_BYTES,before)
        self.assertNotEqual(module.LAUNCHER_BYTES,copied.read_bytes())

    def fresh_package(self, **overrides):
        manifest={'protocol':1,'version':'0.5.30-dev','deployable':True,
                  'targets':['production','beta'],'fresh_start_protocol':1}
        manifest.update(overrides)
        return self.package('0.5.30-dev', manifest=manifest,
                            extra={'fresh.sh':'echo MUST_NOT_EXECUTE\n',
                                   'deployment/fresh.py':'# fixture\n',
                                   'deployment/fresh-db-tools.php':'<?php // fixture\n'})

    def test_fresh_check_verifies_one_dual_target_package_without_hook(self):
        self.fresh_package()
        with mock.patch.object(launcher.subprocess,'run',side_effect=AssertionError('No hook may run')):
            self.assertEqual(launcher.main(['--source',str(self.source),'--fresh-start',
                                           '--version','0.5.30-dev','--check']),0)

    def test_old_preservation_bundle_cannot_be_fresh_started(self):
        self.package('0.5.22-dev','production')
        with self.assertRaisesRegex(launcher.ReleaseError,'supporting production and beta'):
            launcher.main(['--source',str(self.source),'--fresh-start','--version','0.5.22-dev','--check'])

    def test_fresh_protocol_is_required(self):
        self.fresh_package(fresh_start_protocol=0)
        with self.assertRaisesRegex(launcher.ReleaseError,'does not support a clean start'):
            launcher.main(['--source',str(self.source),'--fresh-start','--version','0.5.30-dev','--check'])

    def test_fresh_requires_explicit_version(self):
        with self.assertRaisesRegex(launcher.ReleaseError,'explicit --version'):
            launcher.main(['--source',str(self.source),'--fresh-start','--check'])

    def test_automatic_upgrade_cannot_reset(self):
        with mock.patch.object(launcher,'settings',return_value={'source':str(self.source),'base':'/tmp/example'}):
            with self.assertRaisesRegex(launcher.ReleaseError,'beta-only'):
                launcher.main(['--source',str(self.source),'--auto','--fresh-start','--check'])

    def test_fresh_does_not_read_previous_settings(self):
        self.fresh_package()
        with mock.patch.object(launcher,'settings',side_effect=AssertionError('Legacy config must not be read')):
            self.assertEqual(launcher.main(['--source',str(self.source),'--fresh-start',
                                           '--version','0.5.30-dev','--check']),0)

    def make_command(self,flags):
        args=launcher.parser().parse_args(flags)
        package={'root':self.stage,'manifest':{'version':'0.5.30-dev'},'sha256':'a'*64}
        return launcher.hook_command(args,self.source,self.root/'site',package,package)

    def test_fresh_defaults_to_plan_and_explicit_apply_is_required(self):
        for flags,expected in [([],True),(['--plan'],True),(['--apply'],False)]:
            with self.subTest(flags=flags):
                command,planning=self.make_command(['--fresh-start','--version','0.5.30-dev',*flags])
                self.assertEqual(planning,expected)
                self.assertEqual(command[1],str(self.stage/'fresh.sh'))
                self.assertEqual(command[command.index('--target')+1],'production')
                self.assertIn('--plan' if expected else '--apply',command)
                self.assertIn('--fresh-start',command)

    def test_future_beta_auto_and_production_upgrades_use_preserving_hook(self):
        for flags in [['--auto'],['--target','production','--version','0.5.31-dev']]:
            with self.subTest(flags=flags):
                command,planning=self.make_command(flags)
                self.assertFalse(planning)
                self.assertEqual(command[1],str(self.stage/'deploy.sh'))
                self.assertNotIn('--fresh-start',command)
                self.assertNotIn('--initialize',command)
                self.assertNotIn('--beta-release',command)
                self.assertIn('--apply',command)

    def test_fresh_uses_no_shell_interpolation_for_administrator_email(self):
        email='a+tag@example.test'
        command,planning=self.make_command(['--fresh-start','--version','0.5.30-dev','--admin-email',email])
        self.assertEqual(command[command.index('--admin-email')+1],email)

    def test_fresh_flags_cannot_accompany_legacy_initialization(self):
        for flags in [['--initialize'],['--beta-version','0.5.29-dev'],['--legacy-config','/tmp/legacy.php']]:
            with self.subTest(flags=flags):
                with self.assertRaisesRegex(launcher.ReleaseError,'cannot inherit'):
                    launcher.main(['--source',str(self.source),'--fresh-start','--version','0.5.30-dev','--check',*flags])


if __name__=='__main__':unittest.main(verbosity=2)
