"""One management view: filters, provider groups, counts, compact cards, location control and responsive layout."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
import os
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for width,theme in [(1280,'light'),(1280,'dark'),(390,'dark')]:
        page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.route('https://fixture.invalid/provider-images/**',lambda r:r.fulfill(path=root/'provider-images'/r.request.url.rsplit('/',1)[1].split('?',1)[0],content_type='image/svg+xml'))
        page.set_content(application_html(root).replace('<head>','<head><base href="https://fixture.invalid/">'));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})})");page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''async theme=>{
            document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();
            const store=new Map();Object.defineProperty(window,'localStorage',{configurable:true,value:{getItem:k=>store.get(k)||null,setItem:(k,v)=>store.set(k,v)}});loadDevicePreference('101');
            const now=Math.floor(Date.now()/1000),metric={component_key:'temperature:0.tC',quantity:'temperature',name:'Temperature',unit:'°C',latest_value:20.5,observed_at:now,max_age_seconds:300};
            homeProviders=[{id:'cloud1',name:'Tado Cloud'},{id:'shelly1',name:'Shelly wall'},{id:'p1',name:'Homey P1'}];
            pageHomes=[{id:'h1',name:'Provider home',account_id:'cloud1',zones:[],devices:[{serial:'RU-SECRET',type:'RU02',online:false},{serial:'IB-SECRET',type:'IB01',online:true}]}];
            window.fixture={revision:1,nodes:[{id:'home',name:'Home',type:'home',parent:null},{id:'floor',name:'Floor',type:'floor',parent:'home'},{id:'room',name:'Living',type:'room',parent:'floor'}],links:[],channels:[],devices:[
              {id:'ru',serial:'RU-SECRET',name:'Living sensor',device_type:'RU02',cloud:true,hap:true,fresh:true,online:false,assignments:['room','home'],cloud_homes:[{id:'h1'}],battery:'LOW',hap_sources:[{bridge_serial:'IB-SECRET',fresh:true}],temperature:20.2,observed_at:now,provider_paths:['Tado-Cloud-API / Provider home / RU-SECRET']},
              {id:'ib',serial:'IB-SECRET',name:'Bridge',device_type:'IB01',cloud:true,online:true,assignments:['floor'],cloud_homes:[{id:'h1'}],can_assign_floor:true},
              {id:'s',serial:'S-SECRET',name:'Shelly wall',device_type:'Shelly Wall Display X1',local_provider:'shelly',provider_account_id:'shelly1',fresh:true,online:true,assignments:['room'],metrics:[metric],thermostat:{component_id:0,target_temperature:20}},
              {id:'p',serial:'P-SECRET',name:'Homey energy',device_type:'Homey Energy Dongle P1',local_provider:'homey_p1',provider_account_id:'p1',fresh:false,online:false,assignments:[]},
              {id:'unknown',serial:'U-SECRET',name:'Unknown accessory',device_type:'Unknown device',cloud:false,hap:false,assignments:[]}
            ]};
            window.requests=[];rawRequest=async(path,method='GET',body)=>{requests.push([path,method,body]);if(path==='/api/v1/topology?layout=physical')return {data:fixture};if(path==='/api/v1/rooms/room')return {data:{id:'room',name:'Living'}};if(path==='/api/v1/measurement-channels')return {data:{quantities:{},channels:[]}};return {data:{sources:[]}};};loadInventory=async()=>{};window.roomOpened=null;openRoomPopup=r=>roomOpened=r.id;
            showPage('topology');await loadTopology();
        }''',theme)
        expect(page.locator('[data-page=devices]')).to_have_count(0);expect(page.locator('[data-page=topology]')).to_have_text('Device Management')
        expect(page.locator('#measurement-open')).to_be_visible();page.locator('#measurement-open').click();expect(page.locator('#measurement-dialog')).to_be_visible();page.locator('#measurement-close').click()
        counts=page.locator('#device-overview .overview-item strong');expect(counts).to_have_text(['3','1','1','2']);expect(page.locator('#device-overview-note')).to_contain_text('1 device(s) with unknown connectivity')
        cards=page.locator('#device-list .device-card');expect(cards).to_have_count(5);expect(page.locator('#device-list .device-provider-group')).to_have_count(4)
        assert page.locator('#device-list .management-device-grid').first.evaluate('e=>getComputedStyle(e).gridTemplateColumns.split(\" \").length') == (1 if width==390 else 2)
        expect(cards.filter(has_text='Shelly wall')).to_contain_text('20.5 °C');expect(cards.filter(has_text='Shelly wall')).not_to_contain_text('S-SECRET')
        expect(cards.filter(has_text='Living sensor')).not_to_contain_text('RU-SECRET');expect(cards.filter(has_text='Living sensor')).to_contain_text('ONLINE');expect(cards.filter(has_text='Living sensor')).to_contain_text('LOW')
        page.locator('#device-type-filter').select_option('Thermostat');expect(cards).to_have_count(1);expect(cards).to_contain_text('Shelly wall');page.locator('#device-type-filter').select_option('all')
        page.locator('#device-provider-filter').select_option('cloud:cloud1');expect(cards).to_have_count(2);page.locator('#device-search').fill('RU-SECRET');expect(cards).to_have_count(1);page.locator('#device-status-filter').select_option('Offline');expect(cards).to_have_count(0);page.locator('#device-status-filter').select_option('Online');expect(cards).to_have_count(1)
        page.locator('#device-search').clear();page.locator('#device-provider-filter').select_option('all');page.locator('#device-status-filter').select_option('all')
        page.get_by_role('button',name='Unassigned (2)',exact=True).click();expect(cards).to_have_count(2);page.locator('#device-status-filter').select_option('Offline');expect(cards).to_have_count(1);expect(cards).to_contain_text('Homey energy');page.locator('#device-status-filter').select_option('all')
        page.locator('#device-collapse').click();expect(page.locator('#device-list .device-provider-content:visible')).to_have_count(0);page.evaluate("devicePreferenceKey=null;deviceCollapsed.clear();loadDevicePreference('101');renderDeviceGroups()");expect(page.locator('#device-list .device-provider-content:visible')).to_have_count(0);page.locator('#device-expand').click();expect(page.locator('#device-list .device-provider-content:visible')).to_have_count(2)
        page.locator('#topology-full-width').click();expect(page.locator('.topology-locations')).to_be_hidden();expect(cards).to_have_count(2);assert page.locator('#device-list .management-device-grid').first.evaluate('e=>getComputedStyle(e).gridTemplateColumns.split(\" \").length') >= (1 if width==390 else 2);assert width!=390 or page.locator('#device-list .management-device-grid').first.evaluate('e=>getComputedStyle(e).gridTemplateColumns.split(\" \").length')==1;page.locator('#topology-full-width').click();expect(page.locator('.topology-locations')).to_be_visible();expect(cards).to_have_count(2)
        page.locator('#topology-tree').get_by_role('button',name='Living',exact=True).click();expect(page.locator('#device-browser')).to_be_hidden();expect(page.locator('#topology-location-editor .device-card')).to_have_count(2);page.get_by_role('button',name='Room control',exact=True).click();page.wait_for_function("roomOpened==='room'")
        page.locator('#topology-tree').get_by_role('button',name='All devices',exact=True).click();expect(cards).to_have_count(5)
        cards.filter(has_text='Living sensor').click();popup=page.locator('#entity-dialog');expect(popup.locator('#entity-control')).to_contain_text('RU-SECRET');expect(popup.locator('#entity-control')).to_contain_text('Tado-Cloud-API / Provider home');popup.get_by_role('button',name='Close popup').click()
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1');assert not errors,errors
        if os.environ.get('CLIMATE_SCREENSHOT_DIR'):page.screenshot(path=str(Path(os.environ['CLIMATE_SCREENSHOT_DIR'])/f'{theme}-{width}.png'),full_page=True)
        print(f'Device Management passed ({theme}, {width}px)');page.close()
    browser.close()
