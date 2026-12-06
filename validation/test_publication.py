"""No remote connection: verify opt-in behavior and source staging."""
import importlib.machinery,importlib.util,tempfile,unittest
from pathlib import Path
loader=importlib.machinery.SourceFileLoader('launcher',str(Path(__file__).resolve().parent.parent / 'climate-control-upgrade'))
spec=importlib.util.spec_from_loader(loader.name,loader);l=importlib.util.module_from_spec(spec);loader.exec_module(l)
class PublicationTests(unittest.TestCase):
    def test_opt_in_and_skip(self):
        for flags,configured,expected in [(['--auto'],False,False),(['--auto'],True,True),(['--auto','--no-publish'],True,False),(['--auto','--plan'],True,False),(['--target','production','--version','0.5.32-dev'],True,False),(['--auto','--publish'],False,True),(['--fresh-start','--version','0.5.32-dev','--apply'],True,False)]:
            self.assertEqual(l.should_publish(l.parser().parse_args(flags),configured),expected,flags)
    def test_staging_preserves_license_and_never_copies_runtime(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t);root=p/'release';repo=p/'repo';(root/'application'/'src').mkdir(parents=True);repo.mkdir();(repo/'LICENSE').write_text('existing license');(root/'application'/'config.php').write_text('secret');(root/'application'/'src'/'Core.php').write_text('source');(root/'deployment').mkdir();(root/'deployment'/'deploy.py').write_text('hook');(root/'climate-control-upgrade').write_text('launcher');(root/'application'/'src'/'__pycache__').mkdir();(root/'application'/'src'/'__pycache__'/'a.pyc').write_text('cache')
            self.assertEqual(set(l.stage_publication({'root':root},repo)),{'src','deployment','climate-control-upgrade'});self.assertEqual((repo/'LICENSE').read_text(),'existing license');self.assertFalse((repo/'config.php').exists());self.assertFalse((repo/'src'/'__pycache__').exists());self.assertTrue((repo/'deployment'/'deploy.py').is_file())
    def test_workflow_publication(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t);root=p/'release';repo=p/'repo';(root/'application').mkdir(parents=True);repo.mkdir()
            (root/'tools').mkdir();(root/'tools'/'release').write_text('builder');(root/'validation').mkdir();(root/'validation'/'test_launcher.py').write_text('test');(root/'AGENTS.md').write_text('rules');(root/'DEVELOPMENT.md').write_text('workflow');(root/'README.md').write_text('main');(root/'application'/'README.md').write_text('app');(repo/'LICENSE').write_text('existing')
            l.stage_publication({'root':root},repo)
            self.assertEqual((repo/'README.md').read_text(),'main');self.assertEqual((repo/'AGENTS.md').read_text(),'rules');self.assertTrue((repo/'tools'/'release').is_file());self.assertTrue((repo/'validation'/'test_launcher.py').is_file());self.assertEqual((repo/'LICENSE').read_text(),'existing')
if __name__=='__main__':unittest.main(verbosity=2)
