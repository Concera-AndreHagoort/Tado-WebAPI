#!/usr/bin/env python3
"""Local, non-deploying build/test tooling. Python standard library only."""
import argparse
import ast
import datetime as dt
import hashlib
import importlib.machinery
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parent.parent
VERSION = re.compile(r'\d+\.\d+\.\d+(?:\.\d+)?(?:-dev)?\Z')
APP_DIRS = ('src', 'public', 'docs', 'tests', 'bin', 'systemd', 'migrations', 'services', 'dependencies')
APP_FILES = ('README.md', 'install.sh', 'migrate.sh', 'config.example.php', 'LICENSE', 'LICENSE.md')
ROOT_PATHS = ('tools', 'deployment', 'validation', 'climate-control-upgrade', 'deploy.sh', 'fresh.sh', 'release.json', 'README.md', 'AGENTS.md', 'DEVELOPMENT.md', 'START-HERE.md', 'START-FRESH.md', 'fresh-helper-validation.json', 'LICENSE', 'LICENSE.md')
# These are generated compatibility mirrors. Never replace historical versions globally.
MIRRORS = ('public/app.html', 'public/index.php', 'bin/migrate.php', 'public/INSTALL.html')
IGNORE = {'__pycache__', '.git', '.pytest_cache', 'node_modules', '.venv', 'venv', 'test-results', 'artifacts', '.DS_Store'}


def app(root):
    return root / 'application' if (root / 'application' / 'public' / 'index.php').is_file() else root


def read_manifest(root):
    data = json.loads((root / 'release.json').read_text())
    if not VERSION.fullmatch(data['version']):
        raise ValueError('Invalid release manifest version')
    return data


def sha(path):
    with path.open('rb') as f:
        return hashlib.file_digest(f, 'sha256').hexdigest() if hasattr(hashlib, 'file_digest') else hashlib.sha256(f.read()).hexdigest()


def version_key(value):
    parts=list(map(int,value.split('-')[0].split('.')));return (*parts,*([0]*(4-len(parts))),not value.endswith('-dev'))


def set_version(root, version, baseline=None):
    manifest = read_manifest(root)
    old = manifest['version']
    if not VERSION.fullmatch(version):
        raise ValueError('Expected version such as 0.5.44-dev')
    if version_key(version) < version_key(old):
        raise ValueError('Refusing to build an older version from a newer source tree')
    application = app(root)
    if old != version:
        for name in MIRRORS:
            path = application / name
            text = path.read_text()
            if old not in text:
                raise ValueError(f'Version mirror out of sync: {name}')
            path.write_text(text.replace(old, version))
        manifest['application_baseline'] = old
        manifest['previous_adapted_version'] = old
        manifest.pop('source_archive_sha256', None)
        manifest['version'] = version
    if baseline:
        # Record an archive only if it matches the declared source baseline.
        with zipfile.ZipFile(baseline) as z:
            prior = json.loads(z.read('release.json'))
        if prior['version'] != manifest.get('application_baseline'):
            raise ValueError('Baseline archive version does not match the manifest')
        manifest['source_archive_sha256'] = sha(baseline)
    names = sorted(p.name for p in (application / 'migrations').glob('*.sql'))
    if names != [f'{n:03}.sql' for n in range(1, len(names)+1)] or not names:
        raise ValueError('Migration sequence is incomplete')
    manifest['schema_revision'] = len(names)
    manifest['built_date'] = dt.datetime.now(dt.timezone.utc).date().isoformat()
    # The changelog is the one human-maintained release description.
    changelog = (application / 'docs/CHANGELOG.md').read_text()
    m = re.search(r'^# v' + re.escape(version) + r'\s*\n(.*?)(?=^# v|\Z)', changelog, re.M | re.S)
    if not m or not m.group(1).strip():
        raise ValueError(f'Add a changelog entry headed # v{version} before releasing')
    manifest['notes'] = ' '.join(x.lstrip('- ').strip() for x in m.group(1).splitlines() if x.strip())
    (root / 'release.json').write_text(json.dumps(manifest, indent=2) + '\n')
    return manifest


def copy_source(source, destination):
    """Explicit source allowlist, supports flat Git checkout and archive layouts."""
    def copy(src, dst):
        if src.name in IGNORE or src.suffix in ('.pyc', '.pyo'):
            return
        if src.is_symlink():
            raise ValueError(f'Symbolic links not allowed in release source: {src}')
        if (src.name in ('config.php', '.env', 'initial-credentials.json', 'pairings.json') and not (src.name == 'config.php' and src.parent == app(source)/'tests')) or src.name.startswith('.env.') or src.suffix in ('.key', '.pem', '.sqlite', '.db', '.log', '.zip'):
            raise ValueError(f'Potential runtime/secret file in release source: {src}')
        if src.is_dir():
            dst.mkdir(parents=True, exist_ok=True)
            for child in sorted(src.iterdir()):
                copy(child, dst / child.name)
        elif src.is_file():
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(src, dst)
        else:
            raise ValueError(f'Unsupported source entry: {src}')
    for name in ROOT_PATHS:
        p = source / name
        if p.exists() or p.is_symlink():
            copy(p, destination / name)
    for name in APP_DIRS + APP_FILES:
        p = app(source) / name
        if p.exists() or p.is_symlink():
            copy(p, destination / 'application' / name)


def run_tests(root, ui=None, report=None, screenshots=None):
    application = app(root)
    results = []
    env = dict(os.environ, PYTHONDONTWRITEBYTECODE='1')
    # Never inherit credentials for disposable DB or real-device integration tests.
    env = {k:v for k,v in env.items() if not k.startswith('CLIMATE_TEST_') and not k.startswith('CLIMATE_HAP_') and k not in ('CLIMATE_CONFIG', 'CLIMATE_ENVIRONMENT', 'STATE_DIRECTORY')}
    def run(label, command, cwd=root, extra=None):
        start = time.monotonic()
        try:
            proc = subprocess.run([str(x) for x in command], cwd=cwd, env={**env, **(extra or {})}, capture_output=True, text=True, timeout=180)
            status = 'pass' if proc.returncode == 0 else 'fail'
            output = (proc.stdout + proc.stderr).strip()
        except (OSError, subprocess.TimeoutExpired) as exc:
            status, output = 'fail', str(exc)
        results.append({'test': label, 'status': status, 'seconds': round(time.monotonic()-start, 2), 'output': output})
        if status != 'pass':
            print(f'{status.upper()}: {label}\n{output}', flush=True)
    def skip(label, why):
        results.append({'test': label, 'status': 'skip', 'seconds': 0, 'output': why})
    if ui is None:
        for f in sorted(application.rglob('*.php')):
            run('PHP syntax '+str(f.relative_to(application)), ['php','-l',f])
        for f in sorted((application/'tests').glob('*.php')):
            run('PHP unit '+f.name, ['php',f], application)
        for f in sorted((application/'public').glob('*.js')):
            run('JS syntax '+f.name, ['node','--check',f])
        for f in sorted((application/'tests/integration').glob('*.js')):
            run('JS fixture '+f.name, ['node',f], application)
        for f in sorted(root.glob('*.sh')) + sorted(application.glob('*.sh')):
            run('Shell syntax '+str(f.relative_to(root)), ['bash','-n',f])
        for f in sorted(application.rglob('*.py')) + sorted((root/'deployment').glob('*.py')) + sorted((root/'tools').glob('*.py')):
            start=time.monotonic()
            try:
                ast.parse(f.read_bytes(), filename=str(f))
                results.append({'test':'Python syntax '+str(f.relative_to(root)), 'status':'pass','seconds':round(time.monotonic()-start,2),'output':''})
            except (SyntaxError,OSError) as exc:
                results.append({'test':'Python syntax '+str(f.relative_to(root)), 'status':'fail','seconds':round(time.monotonic()-start,2),'output':str(exc)})
                print(f'FAIL: {f}: {exc}',flush=True)
        for f in ('hap_environment.py','hap_pairing_management.py','p1_polling.py','p1_service.py'):
            run('Local integration '+f, [sys.executable, application/'tests/integration'/f])
        run('Deployment suite', [sys.executable,'-m','unittest','discover','-v','-s',root/'deployment','-p','test_*.py'])
        run('Launcher suite', [sys.executable,'-m','unittest','discover','-v','-s',root/'validation','-p','test_*.py'])
        run('Release workflow suite', [sys.executable,root/'tools/test_workflow.py'])
        pdo = subprocess.run(['php','-r','echo implode(",",PDO::getAvailableDrivers());'],capture_output=True,text=True) if shutil.which('php') else None
        if pdo and 'sqlite' in pdo.stdout.split(','):
            run('Environment HTTP integration', [sys.executable,application/'tests/integration/environment_http.py'])
        else:
            skip('Environment HTTP integration','PHP PDO SQLite unavailable')
        skip('Live MySQL/Percona integrations','Require separate empty disposable databases; never run automatically')
        skip('Physical devices and live deployment','Require explicit beta acceptance on the target server')
    else:
        directory = application/'tests/integration'
        names = [p.stem for p in sorted(directory.glob('browser_*.py')) if p.stem != 'browser_fixture'] if ui == ['all'] else ui
        with tempfile.TemporaryDirectory(prefix='climate-ui-') as tmp:
            for name in names:
                if not re.fullmatch(r'browser_[a-z_]+',name) or name=='browser_fixture' or not (directory/(name+'.py')).is_file():
                    raise ValueError('Unknown browser fixture: '+name)
                folder = (screenshots or Path(tmp))/name
                folder.mkdir(parents=True,exist_ok=True)
                run('Browser '+name,[sys.executable,directory/(name+'.py')],extra={'SCREENSHOT_DIR':str(folder),'CG38_SCREENSHOT_DIR':str(folder),'CLIMATE_SCREENSHOT_DIR':str(folder)})
    summary = {k:sum(r['status']==k for r in results) for k in ('pass','fail','skip')}
    print(f"Checks: {summary['pass']} passed, {summary['fail']} failed, {summary['skip']} skipped", flush=True)
    if report:
        report.parent.mkdir(parents=True,exist_ok=True)
        report.write_text(json.dumps({'summary':summary,'results':results},indent=2)+'\n')
    return summary, results


def load_module(name, path):
    loader = importlib.machinery.SourceFileLoader(name,str(path))
    spec = importlib.util.spec_from_loader(name,loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


def validate(archive):
    archive = archive.resolve()
    checksum = archive.with_name(archive.name+'.sha256')
    if checksum.read_text().split() != [sha(archive),archive.name]:
        raise ValueError('Checksum or checksum filename mismatch')
    launcher = load_module('climate_release_launcher',ROOT/'climate-control-upgrade')
    with tempfile.TemporaryDirectory(prefix='climate-check-') as tmp:
        unpacked = Path(tmp)/'release'
        manifest = launcher.extract_archive(archive,unpacked,archive.name)
        deploy = load_module('climate_release_deploy',ROOT/'deployment/deploy.py')
        for target in manifest['targets']:
            info = deploy.package_info(unpacked,target)
            if info['schema'] != manifest['schema_revision']:
                raise ValueError('Manifest schema does not match migrations')
        for name in MIRRORS:
            if manifest['version'] not in (unpacked/'application'/name).read_text():
                raise ValueError('Version mirror mismatch: '+name)
        for name in ('tools/release','tools/test','tools/test-ui','tools/validate','AGENTS.md','VALIDATION.md','validation/results.json','application/docs/CHANGELOG.md','deployment/deploy.py','deployment/fresh.py'):
            if not (unpacked/name).is_file():
                raise ValueError('Missing release file: '+name)
        results=json.loads((unpacked/'validation/results.json').read_text())
        if results['summary']['fail'] or not results['summary']['pass']:
            raise ValueError('Release test report has failed or no checks')
    print(f"Verified {archive.name}: version {manifest['version']}, schema {manifest['schema_revision']}, both package layout and checksum")
    return manifest


def write_zip(root, archive):
    with zipfile.ZipFile(archive,'w',compression=zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p in sorted(root.rglob('*')):
            if not p.is_file() or any(x in IGNORE for x in p.relative_to(root).parts) or p.suffix in ('.pyc','.pyo'):
                continue
            info=zipfile.ZipInfo(p.relative_to(root).as_posix(),(2020,1,1,0,0,0))
            info.create_system=3
            info.external_attr=(stat.S_IFREG | (0o755 if p.stat().st_mode & 0o111 else 0o644))<<16
            z.writestr(info,p.read_bytes(),compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)


def release(version, output, baseline, ui):
    output=output.resolve(); output.mkdir(parents=True,exist_ok=True)
    archive=output/f'climate-gateway-v{version}.zip'
    checksum=archive.with_name(archive.name+'.sha256')
    if archive.exists() or checksum.exists():
        raise ValueError('Release already exists; choose a fresh output directory')
    with tempfile.TemporaryDirectory(prefix='climate-build-') as tmp:
        stage=Path(tmp)/'source'; copy_source(ROOT,stage)
        manifest=set_version(stage,version,baseline)
        result_file=stage/'validation/results.json'
        summary, results=run_tests(stage,report=result_file)
        if ui:
            print('Running selected browser fixtures',flush=True)
            _, browser=run_tests(stage,ui=ui)
            results+=browser
        summary={k:sum(r['status']==k for r in results) for k in ('pass','fail','skip')}
        if not ui:
            results.append({'test':'Browser fixtures','status':'skip','seconds':0,'output':'Not selected; run relevant fixtures with --ui or tools/test-ui'})
            summary['skip']+=1
        result_file.write_text(json.dumps({'summary':summary,'results':results},indent=2)+'\n')
        if summary['fail']:
            raise ValueError('Tests failed; no release generated')
        report=f"# Validation — Climate Gateway {version}\n\nSchema {manifest['schema_revision']}. Automated checks: {summary['pass']} passed, {summary['fail']} failed, {summary['skip']} skipped. Counts are check invocations, not individual assertions.\n\n"
        report+='## Skipped / acceptance limits\n\n'+''.join(f"- {r['test']}: {r['output']}\n" for r in results if r['status']=='skip')
        report+='\nDetailed command output (including nested unittest skips): `validation/results.json`. No live server deployment was performed.\n'
        (stage/'VALIDATION.md').write_text(report)
        (stage/'application/VALIDATION.md').write_text(report.replace('`validation/results.json`','the full release archive `validation/results.json`'))
        # Build and validate privately before publishing the two files to the output directory.
        candidate=Path(tmp)/archive.name
        print('Packaging validated source',flush=True)
        write_zip(stage,candidate)
        sidecar=candidate.with_name(candidate.name+'.sha256');sidecar.write_text(f'{sha(candidate)}  {candidate.name}\n')
        print('Checking archive with deployment-compatible validator',flush=True)
        validate(candidate)
        # Copy into the working tree only generated version mirrors/manifest, after acceptance.
        for name in MIRRORS:
            shutil.copy2(stage/'application'/name,app(ROOT)/name)
        shutil.copy2(stage/'release.json',ROOT/'release.json')
        shutil.copy2(candidate,archive);shutil.copy2(sidecar,checksum)
        print(archive)


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    commands=parser.add_subparsers(dest='command',required=True)
    t=commands.add_parser('test');t.add_argument('--report',type=Path)
    u=commands.add_parser('test-ui');u.add_argument('fixtures',nargs='*',default=['browser_device_tiles']);u.add_argument('--report',type=Path);u.add_argument('--screenshots',type=Path)
    r=commands.add_parser('release');r.add_argument('version');r.add_argument('--output',type=Path,default=ROOT.parent/'releases');r.add_argument('--baseline-archive',type=Path);r.add_argument('--ui',nargs='+')
    v=commands.add_parser('validate');v.add_argument('archive',type=Path)
    args=parser.parse_args()
    try:
        if args.command=='test': return bool(run_tests(ROOT,report=args.report)[0]['fail'])
        if args.command=='test-ui': return bool(run_tests(ROOT,ui=args.fixtures,report=args.report,screenshots=args.screenshots)[0]['fail'])
        if args.command=='validate': validate(args.archive)
        if args.command=='release': release(args.version,args.output,args.baseline_archive,args.ui)
        return 0
    except (ValueError,OSError,KeyError,zipfile.BadZipFile) as exc:
        print(f'Error: {exc}',file=sys.stderr);return 1

if __name__=='__main__':
    sys.exit(main())
