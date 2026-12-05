"""Discovery-first HAP setup with simulated API responses; no hardware communication."""
from pathlib import Path
import os
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
    for theme,width in [('dark',1024),('light',1024),('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':850});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.set_content((root/'app.html').read_text().replace('<link href="/style.css?v=0.5.28-dev" rel="stylesheet"/>','').replace('<script src="/app.js?v=0.5.28-dev">','<script>').replace('<script src="/pwa.js?v=0.5.28-dev" defer></script>',''))
        page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'mock'})});}")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;userRole='admin';sessionActive=true;advanced=true;authUI(true);applyMode();window.calls=[];window.paired=false;window.rejectPair=true;const bridge={name:'IB00000001',id:'00:11:22:33:44:55',address:'192.0.2.10',paired:false,owned:false};rawRequest=async(path,method='GET',body)=>{calls.push([path,method,body?.action||'']);if(method==='GET')return {data:[bridge,{name:'IB00000002',id:'00:11:22:33:44:56',address:'192.0.2.11',paired:true,owned:false}]};if(path.endsWith('/providers/hap')){if(rejectPair)throw Error('Incorrect setup code');paired=true;return {data:{id:'7',paired:true}};}if(body.action==='list')return {data:[{...bridge,paired,owned:paired},{id:'00:11:22:33:44:56',name:'Other bridge',owned:false,paired:true}]};if(body.action==='read')return {data:{accessories:[{aid:2,temperature:20.2}]}};throw Error('Unexpected call');};tadoStatus=async()=>{};providerForm('add');}''',theme)
        expect(page.locator('#hap-cards .hap-card')).to_have_count(2)
        expect(page.locator('#hap-cards button').nth(1)).to_be_disabled()
        assert page.evaluate("calls.length===1 && calls[0][1]==='GET'")
        assert page.locator('#provider-dialog').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
        if theme=='dark' and width==1024 and os.environ.get('HAP_PREVIEW'):
            page.locator('#provider-dialog').screenshot(path=os.environ['HAP_PREVIEW'])
        page.locator('#hap-cards button').first.click()
        expect(page.locator('#hap-name')).to_have_value('IB00000001')
        page.locator('#hap-pin').fill('12345678');expect(page.locator('#hap-pin')).to_have_value('123-45-678')
        page.locator('#hap-pair').click();expect(page.locator('#hap-message')).to_contain_text('Incorrect setup code');expect(page.locator('#hap-pin')).to_have_value('')
        expect(page.locator('#provider-dialog-title')).to_have_text('Add provider')
        page.evaluate('rejectPair=false');page.locator('#hap-pin').fill('12345678');page.locator('#hap-pair').click()
        expect(page.locator('#provider-dialog-title')).to_have_text('Manage provider');expect(page.locator('#hap-message')).to_contain_text('Accessory measurements received')
        expect(page.locator('#hap-cards .hap-card')).to_have_count(1);expect(page.locator('#hap-measurements')).to_contain_text('20.2');page.get_by_text('View raw HAP response').click();expect(page.locator('#hap-data')).to_contain_text('20.2');assert not errors,errors
        print(f'HAP discovery/pairing/read fixture passed: {theme} {width}')
        page.close()
    browser.close()
