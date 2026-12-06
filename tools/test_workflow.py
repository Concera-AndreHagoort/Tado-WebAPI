#!/usr/bin/env python3
import json
from pathlib import Path
import tempfile
import unittest
import zipfile
import workflow as w

class WorkflowTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.root=Path(self.temp.name)
    def tearDown(self): self.temp.cleanup()
    def fixture(self, path, flat=False):
        path.mkdir(); app=path if flat else path/'application'
        app.mkdir(exist_ok=True)
        (path/'release.json').write_text(json.dumps({'version':'0.5.43-dev','source_archive_sha256':'old'}))
        for name in w.MIRRORS:
            p=app/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text('0.5.43-dev')
        (app/'migrations').mkdir();(app/'migrations/001.sql').write_text('SELECT 1;')
        (app/'docs').mkdir();(app/'docs/CHANGELOG.md').write_text('# v0.5.44-dev\n\n- New tools.\n\n# v0.5.43-dev\n\n- Old release.\n')
        return app
    def test_version_and_schema(self):
        path=self.root/'src';app=self.fixture(path)
        m=w.set_version(path,'0.5.44-dev');self.assertEqual(m['schema_revision'],1);self.assertEqual(m['application_baseline'],'0.5.43-dev');self.assertNotIn('source_archive_sha256',m);self.assertEqual(m['notes'],'New tools.')
        self.assertIn('# v0.5.43-dev',(app/'docs/CHANGELOG.md').read_text())
        for name in w.MIRRORS:self.assertEqual((app/name).read_text(),'0.5.44-dev')
        with self.assertRaises(ValueError):w.set_version(path,'0.5.42-dev')
    def test_hotfix_version(self):
        self.assertLess(w.version_key('0.5.45'),w.version_key('0.5.45.1-dev'))
        self.assertLess(w.version_key('0.5.45.1-dev'),w.version_key('0.5.46-dev'))
        path=self.root/'src';app=self.fixture(path)
        (app/'docs/CHANGELOG.md').write_text('# v0.5.43.1-dev\n\n- Hotfix.\n')
        self.assertEqual(w.set_version(path,'0.5.43.1-dev')['version'],'0.5.43.1-dev')
    def test_flat_source_and_runtime_exclusion(self):
        path=self.root/'src';app=self.fixture(path,True)
        (path/'config.php').write_text('private');(path/'tests').mkdir();(path/'tests/config.php').write_text('fixture');(path/'tests/__pycache__').mkdir();(path/'tests/__pycache__/x.pyc').write_text('cache')
        dst=self.root/'dst';w.copy_source(path,dst)
        self.assertTrue((dst/'application/public/index.php').is_file());self.assertTrue((dst/'application/tests/config.php').is_file());self.assertFalse((dst/'application/config.php').exists());self.assertFalse((dst/'application/tests/__pycache__').exists())
    def test_reject_sensitive_nested_files_and_symlinks(self):
        path=self.root/'src';app=self.fixture(path);p=app/'public/.env';p.write_text('secret')
        with self.assertRaises(ValueError):w.copy_source(path,self.root/'dst')
        p.unlink();(app/'public/linked').symlink_to('/etc/passwd')
        with self.assertRaises(ValueError):w.copy_source(path,self.root/'dst2')
    def test_archive_shape_and_reproducibility(self):
        path=self.root/'src';self.fixture(path)
        for name in ('one.zip','two.zip'):w.write_zip(path,self.root/name)
        self.assertEqual(w.sha(self.root/'one.zip'),w.sha(self.root/'two.zip'))
        with zipfile.ZipFile(self.root/'one.zip') as z:self.assertIn('application/public/index.php',z.namelist());self.assertIsNone(z.testzip())
    def test_missing_changelog_or_migration_rejected(self):
        path=self.root/'src';app=self.fixture(path);(app/'migrations/003.sql').write_text('SELECT 3;')
        with self.assertRaises(ValueError):w.set_version(path,'0.5.44-dev')
        path=self.root/'src2';app=self.fixture(path)
        with self.assertRaises(ValueError):w.set_version(path,'0.5.45-dev')
if __name__=='__main__':unittest.main(verbosity=2)
