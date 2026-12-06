"""Bridge connection UI with isolated simulated API responses; no physical pairing."""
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
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;userRole='admin';sessionActive=true;advanced=true;authUI(true);applyMode();window.calls=[];const d={serial:'IB1',type:'IB01',name:'Bridge',online:true};const h={id:'1',account_id:'1',name:'Home',zones:[],devices:[d]};pageHomes=[h];homeProviders=[{id:'1',name:'Tado Cloud',connected:true,connection_type:'cloud',health:{status:'operational'}},{id:'4',name:'Standalone HAP',connection_type:'hap',hap_bridge_id:'00:11:22:33:44:55',enabled:true}];rawRequest=async(path,method='GET',body)=>{calls.push([path,method,body]);if(path==='/api/v1/providers/hap/link'){Object.assign(homeProviders[1],{integrated_hap:true,cloud_account_id:'1',cloud_bridge_serial:'IB1'});return {data:{account_id:'1',serial:'IB1'}};}if(path==='/api/v1/providers/hap')return {data:[]};if(path.startsWith('/api/v1/topology'))return {data:{revision:1,nodes:[],devices:[]}};throw Error('Unexpected request '+path);};tadoStatus=async()=>{};loadInventory=async()=>{};openDevicePopup(d,h);}''',theme)
        popup=page.locator('#entity-dialog');popup.get_by_role('button',name='Connections',exact=True).click();panel=page.locator('#entity-connections');expect(panel).to_contain_text('No local connection linked');expect(panel.locator('img')).to_have_count(1)
        panel.get_by_role('button',name='Configure new HAP connection').click();expect(page.locator('#provider-dialog-title')).to_contain_text('Configure HAP connection');expect(page.locator('#provider-choice')).not_to_be_visible();page.locator('#provider-close').click();expect(panel).to_be_visible()
        panel.get_by_role('combobox',name='Existing HAP provider').select_option('4');panel.get_by_role('button',name='Verify and link').click();expect(panel).to_contain_text('Standalone HAP');expect(panel.get_by_role('button',name='Unpair')).to_be_visible();assert page.evaluate("calls.some(x=>x[0]==='/api/v1/providers/hap/link'&&x[2].cloud_account==='1'&&x[2].serial==='IB1'&&x[2].account==='4')")
        assert popup.evaluate('e=>e.scrollWidth<=e.clientWidth+1');assert not errors,errors
        print(f'Bridge Connections and explicit link fixture passed: {theme}, {width}px');page.close()
    browser.close()
