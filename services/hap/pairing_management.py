"""Explicit HAP pairing operations; never automatically invoked by monitoring."""
import json
import os
import re
import uuid
from pathlib import Path


def atomic_json(path, value):
    tmp = path.with_suffix('.tmp')
    with open(tmp, 'w', opener=lambda p, f: os.open(p, f, 0o600)) as f:
        json.dump(value, f)
        f.flush()
        os.fsync(f.fileno())
    os.chmod(tmp, 0o600)
    tmp.replace(path)


def validate_request(value, device):
    if not isinstance(value, dict) or value.get('bridge_id') != device:
        raise ValueError('Enrollment bridge mismatch')
    identifier = value.get('controller_id', '')
    key = value.get('controller_public_key', '')
    if not isinstance(identifier, str) or not re.fullmatch(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', identifier):
        raise ValueError('Invalid controller ID')
    if not isinstance(key, str) or not re.fullmatch(r'[0-9a-f]{64}', key):
        raise ValueError('Invalid controller public key')
    return identifier, key


def prepare(path, device):
    # A pending enrollment retains the same key across retries. The secret never leaves this environment.
    if path.exists():
        data = json.loads(path.read_text())
    else:
        from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
        from cryptography.hazmat.primitives.serialization import Encoding, PrivateFormat, PublicFormat, NoEncryption
        key = Ed25519PrivateKey.generate()
        data = {'bridge_id': device, 'controller_id': str(uuid.uuid4()),
                'controller_public_key': key.public_key().public_bytes(Encoding.Raw, PublicFormat.Raw).hex(),
                'secret': key.private_bytes(Encoding.Raw, PrivateFormat.Raw, NoEncryption()).hex()}
        atomic_json(path, data)
    return {k: data[k] for k in ('bridge_id', 'controller_id', 'controller_public_key')}


async def pairing_status(pairing):
    own = pairing.pairing_data['iOSPairingId']
    try:
        rows = await pairing.list_pairings()
        return {'known': True, 'controllers': [{'id': r['pairingId'], 'administrator': int(r['permissions']) == 1,
                'current': r['pairingId'] == own} for r in rows],
                'last_administrator': sum(int(r['permissions']) == 1 for r in rows) == 1 and any(r['pairingId'] == own and int(r['permissions']) == 1 for r in rows)}
    except Exception:
        return {'known': False, 'controllers': [], 'last_administrator': None}


async def authorize(pairing, request, device):
    identifier, key = validate_request(request, device)
    # Never authorize an administrator from a copied request, and never modify an existing different key.
    rows = await pairing.list_pairings()
    existing = next((r for r in rows if r['pairingId'] == identifier), None)
    if existing:
        if existing['publicKey'].lower() != key or int(existing['permissions']) != 0:
            raise ValueError('Controller already exists with different credentials or permissions')
    else:
        await pairing.add_pairing(identifier, key, 'User')
    rows = await pairing.list_pairings()
    if not any(r['pairingId'] == identifier and r['publicKey'].lower() == key and int(r['permissions']) == 0 for r in rows):
        raise ValueError('Controller registration could not be verified')
    return {'bridge_id': device, 'controller_id': identifier, 'controller_public_key': key,
            'accessory_public_key': pairing.pairing_data['AccessoryLTPK']}


async def unpair(controller, alias, file, acknowledged):
    if acknowledged is not True:
        raise ValueError('Risk acknowledgement required')
    pairing = controller.aliases[alias]
    # Do NOT use Controller.remove_pairing: it removes local data even on failure.
    # Read the durable credential file first; never discard it on an uncertain remote outcome.
    stored = json.loads(file.read_text())
    if alias not in stored:
        raise ValueError('Pairing credentials are not durably stored')
    own = pairing.pairing_data['iOSPairingId']
    await pairing.remove_pairing(own)
    # Only after the remote operation returned successfully, persist the deletion.
    updated = dict(stored)
    del updated[alias]
    atomic_json(file, updated)
    controller.aliases.pop(alias, None)
    pairing.controller.aliases.pop(alias, None)
    controller.pairings.pop(pairing.id.lower(), None)
    pairing.controller.pairings.pop(pairing.id.lower(), None)
    try:
        await pairing.shutdown()
    except Exception:
        pass
    return {'unpaired': True}
