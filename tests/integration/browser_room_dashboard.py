"""Exercise the shared room dashboard groups and local, non-control preferences."""
from pathlib import Path
import os
from playwright.sync_api import sync_playwright,expect
from browser_fixture import application_html
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for theme,width in [('dark',1280),('light',1280),('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':900});errors=[]
        page.on('pageerror',lambda e: errors.append(str(e)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate("""()=>{window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});window.fixtureStore={};Object.defineProperty(window,'localStorage',{configurable:true,value:{getItem:k=>fixtureStore[k]??null,setItem:(k,v)=>fixtureStore[k]=v}});}""")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;window.fixtureEnvironment='beta';climateEnvironment=()=>fixtureEnvironment;sessionActive=true;userRole='admin';advanced=false;authUI(true);applyMode();loadDashboardPreference('42');window.fixtureRooms=[['a','Kitchen','f0','Ground'],['b','Living','f0','Ground'],['c','Hall','f0','Ground'],['d','Bedroom','f1','First']].map(([id,name,floor_id,floor])=>({id,name,home_id:'h',home:'Home',floor_id,floor,temperature:20.1,target_temperature:21,humidity:50,mode:'MANUAL',power:'ON',online:true,enabled:true,demand_valid:true,power_demand:30,actuation_allowed:false}));roomList=fixtureRooms;renderRoomCards();}''',theme)
        rooms=page.locator('#rooms');heading=rooms.locator('.dashboard-group-toggle').first
        def shown():return rooms.locator('.zone-tile:visible h3').all_text_contents()
        assert shown()==['Kitchen','Living','Hall','Bedroom']
        heading.click();expect(heading).to_have_attribute('aria-expanded','false');assert shown()==['Bedroom']
        page.get_by_role('button',name='Edit dashboard').click();expect(rooms.get_by_label('Show Kitchen')).to_be_visible()
        rooms.get_by_label('Show Hall').uncheck();rooms.get_by_role('button',name='Move Living up').click()
        assert rooms.locator('.room-dashboard-edit-row label span').all_text_contents()==['Living','Kitchen','Hall','Bedroom']
        # Cross-floor drops must not alter ordering or assignment.
        rows=rooms.locator('.room-dashboard-edit-row');rows.filter(has_text='Bedroom').drag_to(rows.filter(has_text='Kitchen'))
        assert rows.locator('label span').all_text_contents()==['Living','Kitchen','Hall','Bedroom']
        page.get_by_role('button',name='Save dashboard').click();expect(page.locator('#notification-open')).to_be_visible();expect(page.get_by_text('Dashboard preferences saved')).not_to_be_visible();assert shown()==['Bedroom']
        heading.click();assert shown()==['Living','Kitchen','Bedroom']
        # Dashboard edit never filters the room list used by API/advanced controls.
        assert page.evaluate('roomList.length')==4
        page.get_by_role('button',name='Edit dashboard').click();rooms.get_by_label('Show Hall').check();page.get_by_role('button',name='Cancel',exact=True).click();assert shown()==['Living','Kitchen','Bedroom']
        # Simulate another user/environment, then reopen the original preferences.
        page.evaluate("loadDashboardPreference('43');renderRoomCards()") ;assert shown()==['Kitchen','Living','Hall','Bedroom']
        page.evaluate("fixtureEnvironment='production';loadDashboardPreference('42');renderRoomCards()") ;assert shown()==['Kitchen','Living','Hall','Bedroom']
        page.evaluate("fixtureEnvironment='beta';loadDashboardPreference('42');renderRoomCards()") ;assert shown()==['Living','Kitchen','Bedroom']
        page.get_by_role('button',name='Edit dashboard').click();rooms.get_by_label('Show Hall').check();rows.filter(has_text='Hall').drag_to(rows.filter(has_text='Living'));assert rows.locator('label span').all_text_contents()==['Hall','Living','Kitchen','Bedroom'];page.get_by_role('button',name='Save dashboard').click();assert shown()==['Hall','Living','Kitchen','Bedroom']
        # A newly added room is visible and new floors start expanded.
        page.evaluate("roomList=[...fixtureRooms,{...fixtureRooms[0],id:'e',name:'Attic',floor_id:'f2',floor:'Attic'}];renderRoomCards()") ;assert shown()==['Hall','Living','Kitchen','Bedroom','Attic']
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1');assert not errors,errors
        print(theme,width,'room dashboard edit, drag, collapse and preference isolation passed',flush=True);page.close()
    browser.close()
