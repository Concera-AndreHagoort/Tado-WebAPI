"""Check real layout at desktop and mobile widths, without upstream calls."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright
import os
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg39-previews'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
    for theme in ['light','dark']:
        for width in [1280,390]:
            page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
            page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}");page.add_script_tag(content=(root/'app.js').read_text())
            page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();const now=Math.floor(Date.now()/1000);window.fixtureAccount={id:'1',name:'Tado Cloud',connected:true,enabled:true,cache_at:now,homes:[{id:'1',name:'Vossenhol 18 - Etage 0'},{id:'2',name:'Vossenhol 18 - Etage 1'},{id:'3',name:'Vossenhol 18 - Zolder'}],health:{status:'operational'}};window.fixtureStatus={connected:true,enabled:true,quota_used:3020,quota_limit:5000,minimum_refresh_interval:60,cache_at:now,health:{status:'operational'}};request=async path=>({data:path==='/api/v1/user/homes'?{hidden_homes:[],providers:[fixtureAccount]}:path.includes('hap/status')?[]:fixtureStatus});$('provider-add-open').hidden=false;homeProviders=[fixtureAccount];pageHomes=fixtureAccount.homes.map((h,i)=>({...h,zones:Array(i===0?10:1).fill({})}));providerStatuses=new Map([['1',fixtureStatus]]);providerAccount='1';expandedProviders.delete('1');showPage('providers');renderProviderCards();}''',theme)
            button=page.locator('#provider-add-open');card=page.locator('.provider-card');heading=card.locator('.provider-card-heading');details=card.locator('.provider-card-details');actions=card.locator('.provider-card-actions')
            assert button.is_visible(),(theme,width)
            assert not details.is_visible()
            def check_gap():
                b=button.bounding_box();c=card.bounding_box();assert c['y']-(b['y']+b['height'])>=15.9,(theme,width,b,c)
            check_gap()
            if width>400:page.screenshot(path=str(output/f'{theme}-collapsed.png'))
            heading.click();assert details.is_visible();check_gap()
            assert actions.evaluate('e=>getComputedStyle(e).gap')=='12px'
            assert actions.evaluate('e=>getComputedStyle(e).paddingTop')=='16px'
            assert details.evaluate('e=>getComputedStyle(e).gap')=='20px'
            assert page.locator('#providers').evaluate('e=>e.scrollWidth<=e.clientWidth+1'),(theme,width)
            if width>400:page.screenshot(path=str(output/f'{theme}-expanded.png'))
            assert not errors,errors
            print('Provider action spacing passed',theme,width,flush=True);page.close()
    browser.close()
