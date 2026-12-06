"""Render HAP-only inventory aggregated by the real PHP discovery code."""
from browser_fixture import application_html
from pathlib import Path
import json
import os
import subprocess
import time
from playwright.sync_api import sync_playwright, expect

application=Path(__file__).resolve().parents[2]
root=application/'public'
now=int(time.time())
readings=[]
for account,indices,missing in [('4',range(10),{1,2}),('5',range(1,11),{3})]:
    for index in indices:
        readings.append({'serial':f'SU-FIXTURE-{index:02}','account_id':account,'bridge_id':f'00:11:22:33:44:{account.zfill(2)}','provider_name':'ET0' if account=='4' else 'ZOLDER','observed_at':now-600 if index in missing else now,'missing':index in missing,'temperature':20+index/10,'humidity':40+index})
php='require '+json.dumps(str(application/'src/HapInventory.php'))+';$d=json_decode(stream_get_contents(STDIN),true);echo json_encode(Climate\\HapInventory::devices($d["readings"],$d["now"]),JSON_THROW_ON_ERROR);'
result=subprocess.run(['php','-r',php],input=json.dumps({'readings':readings,'now':now}),text=True,capture_output=True,check=True)
devices=json.loads(result.stdout)
assert len(devices)==11 and all(d['fresh'] for d in devices)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for width in (1280,390):
        page=browser.new_page(viewport={'width':width,'height':1000})
        errors=[];page.on('pageerror',lambda error:errors.append(str(error)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''async devices=>{
            advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();
            window.fixtureInventory={homes:[],cache_at:0,local_devices:devices};
            rawRequest=async path=>({data:path==='/api/v1/rooms?verbose=yes'?{rooms:[]}:path==='/api/v1/topology?layout=physical'?{nodes:[],links:[],devices:fixtureInventory.local_devices.map(d=>({...d,id:'serial:'+d.serial,assignments:[]}))}:[]});
            request=async path=>({data:path==='/api/v1/inventory'?fixtureInventory:{hidden_homes:[],providers:[]}});
            await loadInventory();showPage('topology');await loadTopology();
        }''',devices)
        expect(page.locator('#deployment-label')).to_be_visible();expect(page.locator('#deployment-label')).to_have_text('Production')
        expect(page.locator('#device-list .device-provider-group')).to_have_count(2)
        expect(page.locator('#device-list .device-card')).to_have_count(11)
        expect(page.locator('#device-list button.device-provider-toggle')).to_have_count(2)
        expect(page.locator('#device-list article button, #device-list article input')).to_have_count(0)
        expect(page.locator('#device-overview .overview-item').first).to_contain_text('11')
        page.locator('#device-search').fill('SU-FIXTURE-01');card=page.locator('#device-list .device-card');expect(card).to_have_count(1);card.click()
        popup=page.locator('#entity-dialog');expect(popup.locator('#entity-control')).to_contain_text('SU-FIXTURE-01');popup.get_by_text('Reporting bridges',exact=True).click();expect(popup).to_contain_text('ET0 · Not present in this snapshot');expect(popup).to_contain_text('ZOLDER · Recent observation');popup.get_by_role('button',name='Close popup').click();page.locator('#device-search').clear()
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
        if os.environ.get('SCREENSHOT_DIR'):
            page.screenshot(path=str(Path(os.environ['SCREENSHOT_DIR'])/f'local-devices-{width}.png'),full_page=True)
        await_refresh="""async()=>{fixtureInventory.local_devices=fixtureInventory.local_devices.slice(0,2);await loadInventory();await loadTopology();}"""
        page.evaluate(await_refresh);expect(page.locator('#device-list .device-card')).to_have_count(2)
        page.evaluate('resetAuth()');expect(page.locator('#device-list .device-card')).to_have_count(0)
        assert not errors,errors
        print(f'HAP-only devices browser fixture passed: {width}px, 11 distinct accessories, per-bridge state, refresh and logout')
        page.close()
    browser.close()
