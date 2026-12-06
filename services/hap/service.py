"""Experimental local HAP reader. Unix socket only; no cloud or heating writes."""
import asyncio
import json
import os
import re
import time
from pathlib import Path
from pairing_management import prepare, authorize, unpair, pairing_status, validate_request
from aiohomekit.controller import Controller
from aiohomekit.zeroconf import ZeroconfServiceListener
from zeroconf.asyncio import AsyncZeroconf, AsyncServiceBrowser

ENVIRONMENT = os.environ.get('CLIMATE_ENVIRONMENT', '')
if ENVIRONMENT not in ('', 'production', 'beta'):
    raise RuntimeError('Invalid deployment environment')
DEFAULT_ROOT = f'/var/lib/climate-control/{ENVIRONMENT}/hap' if ENVIRONMENT else '/var/lib/climate-gateway/hap'
DEFAULT_SOCKET = f'/run/climate-control-{ENVIRONMENT}-hap/control.sock' if ENVIRONMENT else '/run/climate-gateway-hap/control.sock'
ROOT = Path(os.environ.get('CLIMATE_HAP_STATE') or os.environ.get('STATE_DIRECTORY') or DEFAULT_ROOT)
SOCKET = Path(os.environ.get('CLIMATE_HAP_SOCKET') or DEFAULT_SOCKET)
if not ROOT.is_absolute() or not SOCKET.is_absolute():
    raise RuntimeError('HAP deployment paths must be absolute')

async def main():
    os.umask(0o077)
    ROOT.mkdir(parents=True, exist_ok=True)
    zc = AsyncZeroconf()
    controller = Controller(async_zeroconf_instance=zc)
    listener = ZeroconfServiceListener()
    browser = AsyncServiceBrowser(zc.zeroconf, ["_hap._tcp.local.", "_hap._udp.local."], listener=listener)
    await controller.async_start()
    pairings = ROOT / 'pairings.json'
    if pairings.exists():
        controller.load_data(str(pairings))
    lock = asyncio.Lock()
    def is_tado(d):
        desc = d.description
        return ('tado' in (desc.name + ' ' + str(getattr(desc, 'model', ''))).lower()
                or re.match(r'^IB[0-9]+(?:[- .]|$)', desc.name, re.I) is not None)

    def snapshot_path(alias):
        return ROOT / ('snapshot-' + alias.replace(':', '-') + '.json')

    def snapshot(alias):
        path = snapshot_path(alias)
        return json.loads(path.read_text()) if path.exists() else {}

    def save_snapshot(alias, value):
        path = snapshot_path(alias)
        tmp = path.with_suffix('.tmp')
        tmp.write_text(json.dumps(value, allow_nan=False))
        tmp.replace(path)

    def bridge_info(alias):
        pairing = controller.aliases[alias]
        state = snapshot(alias)
        return {'id': alias.split(':', 1)[1], 'owned': True, 'paired': True,
                'managed': True, 'name': state.get('bridge_name'), 'address': pairing.pairing_data.get('AccessoryIP'),
                'observed_at': state.get('observed_at'), 'error': state.get('error'),
                'count': len(state.get('accessories', []))}

    async def dispatch(req):
        scope = req['scope']
        if not re.fullmatch(r'[0-9]+-[0-9]+', scope):
            raise ValueError('Invalid account')
        prefix = scope + ':'
        action = req['action']
        if action == 'accounts' and scope.endswith('-0'):
            tenant_prefix = scope.split('-')[0] + '-'
            return [{'account_id': a.split(':', 1)[0].split('-')[1], **bridge_info(a)}
                    for a in controller.aliases if a.startswith(tenant_prefix)]
        if action == 'discover' and not scope.endswith('-0'):
            return [bridge_info(a) for a in controller.aliases if a.startswith(prefix)]
        if action == 'discover':
            found = {}
            # The pinned controller enumerates its current discovery cache.
            # Give mDNS time to populate it, including immediately after startup.
            for _ in range(5):
                async for d in controller.async_discover(5):
                    device = d.description.id.lower()
                    owned = prefix + device in controller.aliases
                    known = any(a.endswith(':'+device) for a in controller.aliases)
                    address = getattr(d.description, 'address', None)
                    serial = re.search(r'IB[0-9]+', d.description.name, re.I) if is_tado(d) else None
                    key = serial.group(0).upper() if serial else device
                    candidate = {'id': device, 'name': d.description.name, 'address': str(address) if address else None, 'paired': bool(d.paired or known), 'owned': owned, 'managed': known}
                    old = found.get(key)
                    if not old or candidate['managed'] or (not old['managed'] and not candidate['paired']):
                        found[key] = candidate
                await asyncio.sleep(1)
            # Include our offline bridges for management, not for new pairing.
            for alias in controller.aliases:
                if alias.startswith(prefix):
                    device = alias[len(prefix):]
                    found.setdefault(device, {'id':device, 'name':device, 'paired':True, 'owned':True, 'offline':True})
            return list(found.values())
        if action == 'list':
            return [bridge_info(a) for a in controller.aliases if a.startswith(prefix)]
        if action == 'prepare_enrollment' and scope.endswith('-0'):
            device = req['id'].lower()
            if not re.fullmatch(r'(?:[0-9a-f]{2}:){5}[0-9a-f]{2}', device):
                raise ValueError('Invalid bridge ID')
            if any(a.endswith(':'+device) for a in controller.aliases):
                raise ValueError('Bridge already paired in this environment')
            discovery = await controller.async_find(device, timeout=10)
            if not discovery.paired:
                raise ValueError('Additional enrollment requires a paired HAP accessory')
            pending = ROOT / ('enroll-' + scope.split('-')[0] + '-' + device.replace(':','-') + '.json')
            return prepare(pending, device)
        if scope.endswith('-0'):
            raise ValueError('Account required')
        device = req['id'].lower()
        if not re.fullmatch(r'(?:[0-9a-f]{2}:){5}[0-9a-f]{2}', device):
            raise ValueError('Invalid bridge ID')
        alias = prefix + device
        if action == 'pairing_status':
            return await pairing_status(controller.aliases[alias])
        if action == 'authorize_controller':
            return await authorize(controller.aliases[alias], req['request'], device)
        if action == 'unpair':
            return await unpair(controller, alias, pairings, req.get('acknowledged'))
        if action == 'complete_enrollment':
            if any(a.startswith(prefix) or a.endswith(':'+device) for a in controller.aliases):
                raise ValueError('Provider or bridge already paired')
            pending = ROOT / ('enroll-' + scope.split('-')[0] + '-' + device.replace(':','-') + '.json')
            data = json.loads(pending.read_text())
            approval = req['approval']
            identifier, public_key = validate_request(approval, device)
            if identifier != data['controller_id'] or public_key != data['controller_public_key']:
                raise ValueError('Enrollment approval does not match local pending key')
            accessory_key = approval.get('accessory_public_key', '')
            if not isinstance(accessory_key, str) or not re.fullmatch(r'[0-9a-fA-F]{64}', accessory_key):
                raise ValueError('Invalid accessory public key')
            discovery = await controller.async_find(device, timeout=10)
            desc = discovery.description
            credentials = {'AccessoryPairingID': device, 'AccessoryLTPK': accessory_key,
                           'iOSPairingId': identifier, 'iOSDeviceLTSK': data['secret'], 'iOSDeviceLTPK': public_key,
                           'AccessoryIP': str(desc.address), 'AccessoryIPs': [str(a) for a in desc.addresses],
                           'AccessoryPort': desc.port, 'Connection': 'IP'}
            pairing = controller.load_pairing(alias, credentials)
            try:
                # Pair Verify is required before accepting the independent controller.
                await pairing.list_accessories_and_characteristics()
                tmp = ROOT / 'pairings.tmp'
                controller.save_data(str(tmp))
                os.chmod(tmp, 0o600)
                if alias not in json.loads(tmp.read_text()):
                    raise ValueError('Pairing persistence failed')
                tmp.replace(pairings)
            except BaseException:
                controller.aliases.pop(alias, None)
                pairing.controller.aliases.pop(alias, None)
                controller.pairings.pop(pairing.id.lower(), None)
                pairing.controller.pairings.pop(pairing.id.lower(), None)
                try:
                    await pairing.shutdown()
                except Exception:
                    pass
                raise
            pending.unlink(missing_ok=True)
            return {'paired': True}
        if action == 'pair':
            if any(a.startswith(prefix) for a in controller.aliases):
                raise ValueError('Provider already has a bridge')
            pin = req['pin']
            if not re.fullmatch(r'\d{3}-\d{2}-\d{3}', pin):
                raise ValueError('Invalid HomeKit code')
            if alias in controller.aliases or any(a.endswith(':'+device) for a in controller.aliases):
                raise ValueError('Already paired')
            discovery = await controller.async_find(device, timeout=10)
            finish = await discovery.async_start_pairing(alias)
            pairing = await finish(pin)
            # aiohomekit 3.2.20 IP discovery registers only the transport pairing.
            # Register the returned object before saving the top-level aliases.
            controller.aliases[alias] = pairing
            controller.pairings[pairing.id.lower()] = pairing
            pairing.controller.aliases[alias] = pairing
            pairing.controller.pairings[pairing.id.lower()] = pairing
            if alias != pairing.id.lower():
                pairing.controller.pairings.pop(alias, None)
            tmp = ROOT / 'pairings.tmp'
            controller.save_data(str(tmp))
            os.chmod(tmp, 0o600)
            tmp.replace(pairings)
            if alias not in json.loads(pairings.read_text()):
                raise ValueError('Pairing persistence failed')
            return {'paired': True}
        if action == 'move':
            target = str(req['target'])
            if not re.fullmatch(r'[1-9][0-9]*', target):
                raise ValueError('Invalid target account')
            destination = scope.split('-')[0] + '-' + target + ':' + device
            if destination in controller.aliases and alias not in controller.aliases:
                return {'moved': True}
            if alias not in controller.aliases or destination in controller.aliases:
                raise ValueError('Invalid bridge association')
            if any(a.startswith(destination.split(':',1)[0]+':') for a in controller.aliases):
                raise ValueError('Target already has a bridge')
            # Copy snapshot first; the original remains available if saving fails.
            state = snapshot(alias)
            if state:
                save_snapshot(destination, state)
            pairing = controller.aliases[alias]
            controller.aliases[destination] = pairing
            del controller.aliases[alias]
            pairing.controller.aliases[destination] = pairing
            pairing.controller.aliases.pop(alias, None)
            tmp = ROOT / 'pairings.tmp'
            try:
                controller.save_data(str(tmp))
                os.chmod(tmp, 0o600)
                saved = json.loads(tmp.read_text())
                if destination not in saved or alias in saved:
                    raise ValueError('Association persistence failed')
                tmp.replace(pairings)
            except Exception:
                controller.aliases[alias] = pairing
                controller.aliases.pop(destination, None)
                pairing.controller.aliases[alias] = pairing
                pairing.controller.aliases.pop(destination, None)
                raise
            snapshot_path(alias).unlink(missing_ok=True)
            return {'moved': True}
        if action == 'snapshot':
            if alias not in controller.aliases:
                raise ValueError('Unknown bridge')
            return snapshot(alias)
        if action == 'read':
            pairing = controller.aliases[alias]
            accessories = await pairing.list_accessories_and_characteristics()
            # Read current values explicitly rather than relying on /accessories values.
            fields = {'11':'temperature','35':'target_temperature','10':'humidity',
                      'F':'heating_state','33':'target_state','23':'name','30':'serial',
                      '21':'model','20':'manufacturer','52':'firmware','68':'battery','79':'low_battery'}
            def field(c):
                kind = c['type'].upper()
                if '-' in kind and not kind.endswith('-0000-1000-8000-0026BB765291'):
                    return None  # Vendor UUIDs must never alias a standard characteristic.
                return fields.get(kind.split('-')[0].lstrip('0'))
            ids = [(a['aid'], c['iid']) for a in accessories for s in a.get('services', [])
                   for c in s.get('characteristics', []) if field(c) and 'pr' in c.get('perms', [])]
            readings = await pairing.get_characteristics(ids) if ids else {}
            result = []
            for a in accessories:
                identity = {}
                services = []
                for s in a.get('services', []):
                    values = {}
                    for c in s.get('characteristics', []):
                        key = field(c)
                        if not key:
                            continue
                        reading = readings.get((a['aid'], c['iid']), {})
                        if 'value' in reading and reading.get('status', 0) == 0:
                            values[key] = reading['value']
                        elif key in ('name','serial','model','manufacturer','firmware') and 'value' in c:
                            values[key] = c['value']
                    if s['type'].split('-')[0].lstrip('0').upper() == '3E':
                        identity.update(values)
                    elif values:
                        services.append({'aid':a['aid'], 'iid':s['iid'], 'service_type':s['type'], **values})
                for values in services:
                    if any(k in values for k in ('temperature','target_temperature','humidity','heating_state','battery','low_battery')):
                        result.append({**identity, **values})
            now = int(time.time())
            previous = snapshot(alias)
            def identity(a):
                return (a.get('serial') or str(a['aid']), a['iid'])
            merged = {identity(a): {**a, 'missing': True} for a in previous.get('accessories', [])}
            for a in result:
                merged[identity(a)] = {**a, 'observed_at': now, 'missing': False}
            bridge_name = next((c.get('value') for a in accessories if a.get('aid') == 1 for svc in a.get('services', []) if svc['type'].split('-')[0].lstrip('0').upper() == '3E' for c in svc.get('characteristics', []) if field(c) == 'name'), None)
            value = {'observed_at': now, 'bridge_name': bridge_name, 'accessories': list(merged.values()),
                     'diagnostics': {'returned_accessories': len(accessories), 'recognized_services': len(result),
                                     'original_accessories': accessories,
                                     'unmapped_percentage_characteristics': [
                                         {'aid': a['aid'], 'iid': c['iid'], 'service_type': s['type'], 'type': c['type'], 'unit': c.get('unit'), 'description': c.get('description')}
                                         for a in accessories for s in a.get('services', []) for c in s.get('characteristics', [])
                                         if not field(c) and 'pr' in c.get('perms', []) and c.get('unit') == 'percentage'][:128]}}
            save_snapshot(alias, value)
            return value
        raise ValueError('Unknown action')
    async def handle(reader, writer):
        try:
            line = await asyncio.wait_for(reader.readline(), 5)
            req = json.loads(line)
            async with lock:
                data = await asyncio.wait_for(dispatch(req), 45)
            response = {'data':data}
        except Exception as e:
            # Do not log pairing codes, keys or raw exception messages.
            print('HAP operation failed: '+type(e).__name__, flush=True)
            if isinstance(locals().get('req'), dict) and req.get('action') == 'read':
                alias = str(req.get('scope', '')) + ':' + str(req.get('id', '')).lower()
                if alias in controller.aliases:
                    try:
                        state = snapshot(alias)
                        state['error'] = type(e).__name__
                        save_snapshot(alias, state)
                    except Exception:
                        pass
            response = {'error':'HAP operation failed ('+type(e).__name__+'). Check bridge availability, pairing status and setup code.'}
        try:
            writer.write(json.dumps(response, allow_nan=False).encode()+b'\n')
            await writer.drain()
        finally:
            writer.close()
            await writer.wait_closed()
    SOCKET.unlink(missing_ok=True)
    server = await asyncio.start_unix_server(handle, str(SOCKET), limit=65536)
    SOCKET.chmod(0o660)
    try:
        async with server:
            await server.serve_forever()
    finally:
        await controller.async_stop()
        await browser.async_cancel()
        await zc.async_close()

if __name__ == '__main__':
    asyncio.run(main())
