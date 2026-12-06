"""Mock physical HAP operations; assert no local deletion on failure."""
import asyncio, json, tempfile, sys
from pathlib import Path
from types import SimpleNamespace
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/'services/hap'))
from pairing_management import prepare, authorize, unpair, pairing_status, atomic_json

class Pairing:
    def __init__(self):
        self.id='aa:bb:cc:dd:ee:ff';self.pairing_data={'iOSPairingId':'admin','AccessoryLTPK':'a'*64}
        self.rows=[{'pairingId':'admin','permissions':1,'publicKey':'b'*64}];self.fail=False;self.calls=[]
        self.controller=SimpleNamespace(aliases={},pairings={})
    async def list_pairings(self):return self.rows
    async def add_pairing(self,identifier,key,role):
        assert role=='User';self.calls.append('add');self.rows.append({'pairingId':identifier,'permissions':0,'publicKey':key})
    async def remove_pairing(self,identifier):
        self.calls.append('remove');assert identifier=='admin'
        if self.fail:raise TimeoutError()
    async def shutdown(self):pass

async def test():
    with tempfile.TemporaryDirectory() as tmp:
        root=Path(tmp);p=Pairing();pending=root/'enrollment.json';request=prepare(pending,p.id)
        assert request==prepare(pending,p.id) and 'secret' not in request and pending.stat().st_mode&0o777==0o600
        approval=await authorize(p,request,p.id);assert approval['accessory_public_key']=='a'*64 and 'secret' not in approval
        assert await authorize(p,request,p.id)==approval and p.calls==['add']
        assert (await pairing_status(p))['last_administrator'] is True
        alias='1-1:'+p.id;other='1-2:11:22:33:44:55:66';file=root/'pairings.json';stored={alias:p.pairing_data,other:{'dummy':True}};atomic_json(file,stored)
        c=SimpleNamespace(aliases={alias:p},pairings={p.id:p});p.controller.aliases[alias]=p;p.controller.pairings[p.id]=p
        try:await unpair(c,alias,file,False);raise AssertionError('No acknowledgement accepted')
        except ValueError:pass
        assert 'remove' not in p.calls
        p.fail=True
        try:await unpair(c,alias,file,True);raise AssertionError('Timeout accepted')
        except TimeoutError:pass
        assert json.loads(file.read_text())==stored and alias in c.aliases
        p.fail=False;assert await unpair(c,alias,file,True)=={'unpaired':True};assert json.loads(file.read_text())=={other:{'dummy':True}} and alias not in c.aliases
    print('HAP pairing management fixtures passed: independent public keys, approval, last-admin warning, acknowledgement, failure preservation, selective removal')
asyncio.run(test())
