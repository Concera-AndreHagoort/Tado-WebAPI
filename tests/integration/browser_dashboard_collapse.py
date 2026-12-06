"""Exercise real dashboard DOM with simulated API and localStorage (no server)."""
from pathlib import Path
import os,json
from playwright.sync_api import sync_playwright, expect
from browser_fixture import application_html

root = Path(__file__).resolve().parents[2] / 'public'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'), headless=True, args=['--no-sandbox'])
    for theme, width in [('light',1280), ('dark',1280), ('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':844});errors=[]
        page.on('pageerror',lambda e: errors.append(str(e)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate("""()=>{window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});
        window.fixtureStore={};window.fixtureStorageDisabled=false;
        Object.defineProperty(window,'localStorage',{configurable:true,value:{getItem:k=>fixtureStore[k]??null,setItem:(k,v)=>{if(fixtureStorageDisabled)throw Error('disabled');fixtureStore[k]=v;}}});}""")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''async theme=>{
            document.documentElement.dataset.theme=theme;
            window.fixtureEnvironment='beta';window.fixtureUser='42';window.fixtureWrites=[];
            climateEnvironment=()=>fixtureEnvironment;
            window.fixtureHomes=['Etage 0','Etage 1','Zolder'].map((name,i)=>({id:String(i+1),name,zones:[{id:'z'+i,name:'Room '+i,connectivity:'ONLINE',power:'OFF',temperature:20,target_temperature:19,humidity:45,heating_demand:0}],devices:[]}));
            request=async(path,method='GET')=>{if(method!=='GET')fixtureWrites.push([method,path]);return {data:path==='/api/v1/user/preferences'?{role:'viewer',interface_mode:'user',user_id:fixtureUser}:path==='/api/v1/user/homes'?{hidden_homes:[],providers:[]}:path==='/api/v1/inventory'?{homes:fixtureHomes}:{}};};
            window.fixtureRooms=fixtureHomes.map((h,i)=>({id:'r'+i,name:'Physical room '+i,home_id:'h',home:'Home',floor_id:h.id,floor:h.name,temperature:20,target_temperature:19,humidity:45,online:true,enabled:true,demand_valid:true,power_demand:0,power:'ON'}));rawRequest=async path=>({data:path==='/api/v1/rooms?verbose=yes'?{rooms:fixtureRooms}:[]});
            window.fixtureReload=async()=>{resetAuth();sessionActive=true;await load();await loadRoomList();};
            await fixtureReload();
        }''',theme)
        def states():
            return page.locator('.dashboard-group-toggle').evaluate_all("els=>els.map(e=>e.getAttribute('aria-expanded'))")
        def shown():
            return page.locator('#rooms .zone-tile:visible').count()
        expect(page.locator('.dashboard-group-toggle')).to_have_count(3)
        assert states()==['true']*3 and shown()==3
        toggle=page.locator('.dashboard-group-toggle').nth(1)
        toggle.click();assert states()==['true','false','true'] and shown()==2
        expect(page.locator('#inventory, #zone-overview')).to_have_count(0)
        assert page.evaluate("JSON.parse(fixtureStore['climate-beta-dashboard-collapsed-v1-42'])")==['room-floor:'+json.dumps(['h','2'],separators=(',',':'))]
        page.evaluate('loadInventory().then(()=>loadRoomList())');assert states()==['true','false','true'] and shown()==2
        page.evaluate('fixtureReload()');assert states()==['true','false','true'] and shown()==2
        page.evaluate("fixtureRooms[1].floor='Renamed floor';fixtureRooms.push({...fixtureRooms[0],id:'r3',floor_id:'4',floor:'New floor'});loadInventory().then(()=>loadRoomList())")
        assert states()==['true','false','true','true']
        expect(page.locator('.dashboard-group-toggle').nth(1)).to_contain_text('Renamed floor')
        page.evaluate("fixtureEnvironment='production';fixtureReload()");assert states()==['true']*4
        page.evaluate("fixtureEnvironment='beta';fixtureUser='43';fixtureReload()");assert states()==['true']*4
        page.evaluate("fixtureUser='42';fixtureReload()");assert states()==['true','false','true','true']
        page.locator('.dashboard-group-toggle').nth(1).focus();page.keyboard.press('Enter');assert states()==['true']*4
        page.evaluate("fixtureStore['climate-beta-dashboard-collapsed-v1-42']='invalid';fixtureReload()")
        assert states()==['true']*4
        page.evaluate('fixtureStorageDisabled=true');page.locator('.dashboard-group-toggle').first.click();page.evaluate('loadInventory().then(()=>loadRoomList())');assert states()[0]=='false'
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
        assert not page.evaluate('fixtureWrites')
        assert not errors,errors
        print(f'Dashboard collapse passed: {theme}, {width}px, refresh/account restore/user/environment isolation, keyboard and simulated storage failure')
        page.close()
    browser.close()
