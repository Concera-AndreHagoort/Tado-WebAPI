"""Exercise the actual HAP service environment setup without discovery dependencies."""
import ast
import os
from pathlib import Path

source = Path(__file__).resolve().parents[2] / 'services/hap/service.py'
module = ast.parse(source.read_text())
body = []
for node in module.body:
    if isinstance(node, ast.AsyncFunctionDef):
        break
    if isinstance(node, ast.ImportFrom) and node.module not in ('pathlib',):
        continue
    body.append(node)
code = compile(ast.Module(body=body, type_ignores=[]), str(source), 'exec')
variables = ('CLIMATE_ENVIRONMENT', 'CLIMATE_HAP_STATE', 'CLIMATE_HAP_SOCKET', 'STATE_DIRECTORY')
saved = {key: os.environ.pop(key, None) for key in variables}
try:
    for environment in ('production', 'beta'):
        os.environ['CLIMATE_ENVIRONMENT'] = environment
        context = {}
        exec(code, context)
        assert context['ROOT'] == Path(f'/var/lib/climate-control/{environment}/hap')
        assert context['SOCKET'] == Path(f'/run/climate-control-{environment}-hap/control.sock')
    os.environ.update(CLIMATE_HAP_STATE='/tmp/custom/beta-hap', CLIMATE_HAP_SOCKET='/tmp/custom/beta.sock', STATE_DIRECTORY='/tmp/ignored')
    context = {}; exec(code, context)
    assert context['ROOT'] == Path('/tmp/custom/beta-hap')
    assert context['SOCKET'] == Path('/tmp/custom/beta.sock')
    os.environ['CLIMATE_HAP_STATE'] = 'relative'
    try:
        exec(code, {})
        raise AssertionError('Relative state path accepted')
    except RuntimeError as error:
        assert 'absolute' in str(error)
finally:
    for key, value in saved.items():
        if value is None: os.environ.pop(key, None)
        else: os.environ[key] = value
print('HAP process environment and socket isolation tests passed')
