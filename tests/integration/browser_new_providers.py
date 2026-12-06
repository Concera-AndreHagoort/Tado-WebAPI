"""Read-only provider configuration and HAP warning, simulated HTTP responses."""
from browser_fixture import application_html
from pathlib import Path
import os
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for theme,width in [('light',1280),('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':900});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}");page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;userRole='admin';sessionActive=true;advanced=true;authUI(true);applyMode();window.calls=[];rawRequest=async(path,method='GET',body)=>{calls.push([path,method,body]);if(method==='GET')return {data:[]};if(body.action==='test')return {data:{model:body.kind==='homey_p1'?'Homey Energy Dongle P1':'Shelly Wall Display XL',metrics:[{}]}};if(body.action==='register')return {data:{id:'4'}};if(body.action==='pairing_status')return {data:{known:true,last_administrator:true,controllers:[{}]}};if(body.action==='unpair')return {data:{unpaired:true}};throw Error('Unexpected request');};tadoStatus=async()=>{};loadInventory=async()=>{};providerForm('add');}''',theme)
        for kind in ['homey_p1','shelly']:
            if not page.locator('#provider-dialog').evaluate('e=>e.open'):page.evaluate("providerForm('add')")
            page.locator('[data-local-kind="'+kind+'"]').click();expect(page.locator('#app-action-dialog')).to_be_visible();page.locator('#app-field-host').fill('192.168.3.8');page.locator('#app-action-submit').click();expect(page.locator('#app-action-title')).to_have_text('Connection successful');page.locator('#app-action-submit').click();expect(page.locator('#app-action-dialog')).not_to_be_visible();expect(page.locator('#provider-dialog')).not_to_be_visible()
        assert page.evaluate("calls.filter(x=>x[2]?.action==='register').length===2")
        page.evaluate("()=>{hapUnpair({id:'8',name:'Bridge'},'00:11:22:33:44:55');}");expect(page.locator('#app-action-title')).to_have_text('Unpair Internet Bridge');expect(page.locator('#app-action-body')).to_contain_text('ALL HAP pairings');expect(page.locator('#app-action-submit')).to_be_disabled();page.locator('#app-action-cancel').click();assert page.evaluate("!calls.some(x=>x[2]?.action==='unpair')")
        page.evaluate("()=>{hapUnpair({id:'8',name:'Bridge'},'00:11:22:33:44:55');}");expect(page.locator('#app-action-title')).to_have_text('Unpair Internet Bridge');page.locator('#app-action-body input[type=checkbox]').check();page.locator('#app-action-submit').click();expect(page.locator('#app-action-dialog')).not_to_be_visible();assert page.evaluate("calls.some(x=>x[2]?.action==='unpair'&&x[2].acknowledged===true)")
        assert not errors,errors
        print(f'New provider registration and HAP risk confirmation fixture passed: {theme}, {width}px');page.close()
    browser.close()
