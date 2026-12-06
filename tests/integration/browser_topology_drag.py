"""Pointer-based drag tests over real DOM child controls; PHP model backs each write."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os,json,subprocess
root=Path(__file__).resolve().parents[2]/'public'
php='require '+json.dumps(str(root.parent/'src/Topology.php'))+';$d=json_decode(stream_get_contents(STDIN),true);$doc=$d["doc"];if(isset($d["body"])){$doc=Climate\\TopologyLayout::change($doc,$d["body"],$d["devices"],[]);$doc["revision"]++;}echo json_encode(["doc"=>$doc,"view"=>Climate\\TopologyLayout::view($doc,$d["devices"],[])],JSON_THROW_ON_ERROR);'
def n(id,type,name,parent):return dict(id=id,type=type,name=name,parent=parent,source=None)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for theme in ['light','dark']:
        page=browser.new_page(viewport={'width':1440,'height':1200});errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        data={'doc':{'revision':0,'nodes':[n('h','home','Building',None),n('f','floor','ET0','h'),n('g','floor','ET1','h'),n('r','room','Kitchen','f'),n('s','room','Living','g')],'links':[]},'devices':[{'serial':'SU1','name':'Kitchen sensor','device_type':'SU02','cloud':True,'hap':False,'online':True,'battery':'NORMAL','battery_powered':True,'provider_paths':['Tado-Cloud-API / Building ET0 / Kitchen / Smart Thermostat SU1']},{'serial':'IB1','name':'Bridge','device_type':'IB01','cloud':True,'hap':False,'online':True,'provider_paths':['Tado-Cloud-API / Building ET0 / Internet Bridge IB1']},{'serial':'VA1','name':'Valve','device_type':'VA02','cloud':True,'hap':False,'online':True,'provider_paths':['Tado-Cloud-API / Building ET1 / Living / Radiator Thermostat VA1']}]}
        writes=[]
        def fixture(body=None):
            args={**data}
            if body is not None:
                assert body['revision']==data['doc']['revision'];writes.append(body);args['body']=body
            result=json.loads(subprocess.run(['php','-r',php],input=json.dumps(args),capture_output=True,text=True,check=True).stdout);data['doc']=result['doc'];return result['view']
        page.expose_function('fixtureTopology',fixture)
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}");page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''async theme=>{document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();rawRequest=async(path,method='GET',body)=>({data:await window.fixtureTopology(method==='POST'?body:null)});showPage('topology');await loadTopology();}''',theme)
        tree=page.locator('#topology-tree');editor=page.locator('#topology-editor')
        expect(tree.locator('.topo-tree-label').first).to_have_attribute('aria-label','Building');expect(tree).to_contain_text('Unassigned devices (3)');expect(editor).to_contain_text('Tado-Cloud-API / Building ET0 / Kitchen / Smart Thermostat SU1')
        # Same base card metrics and colors as the real Devices tab, both themes.
        styles=page.evaluate('''()=>{const d=topologyDoc.devices[0],home={name:'Building ET0',id:'1'};const a=renderDeviceTile({...d,type:d.device_type},home);document.getElementById('device-list').append(a);const b=document.querySelector('#topology-editor .device-card');const fields=['backgroundColor','color','borderRadius','padding','gap','display','borderTopColor'];const style=e=>fields.map(k=>getComputedStyle(e)[k]);return [style(a),style(b)];}''');assert styles[0]==styles[1],styles
        # Compare with the real design reference, not merely two equal device cards.
        palette=page.evaluate('''()=>{const a=document.querySelector('#device-list .device-card'),b=document.querySelector('#topology-editor .device-card');const ref=document.createElement('article');ref.className='overview-item';document.getElementById('device-list').append(ref);const css=e=>getComputedStyle(e);const fields=['--bg','--panel','--ink','--muted','--line','--accent','--input'];const vars=e=>fields.map(k=>css(e).getPropertyValue(k).trim());const offline=renderDeviceTile({serial:'OFF1',type:'SU02',online:false},{name:'Reference home',id:'1'});document.getElementById('device-list').append(offline);const dashboard=document.createElement('article');dashboard.className='entity-tile zone-tile zone-satisfied';document.getElementById('inventory').append(dashboard);const provider=document.createElement('article');provider.className='provider-card';document.getElementById('provider-cards').append(provider);const audit=document.createElement('article');audit.className='audit-card';document.getElementById('audit').append(audit);const api=document.querySelector('#api .panel');return {root:vars(document.documentElement),a:vars(a),b:vars(b),bg:[a,b,offline,ref,dashboard,provider,audit,api].map(e=>css(e).backgroundColor),ink:[a,b,offline,ref,dashboard,provider,audit,api].map(e=>css(e).color),emblems:[a,b].map(e=>css(e.querySelector('.device-emblem')).backgroundColor),chips:[a,b].map(e=>css(e.querySelector('.device-card-status > span')).backgroundColor),status:css(offline.querySelector('.device-card-status > span')).color};}''');assert palette['a']==palette['b']==palette['root'],palette
        assert len(set(palette['bg']))==len(set(palette['ink']))==1,palette
        assert palette['bg'][0]==('rgb(255, 255, 255)' if theme=='light' else 'rgb(32, 41, 45)'),palette
        assert len(set(palette['emblems']+palette['chips']))==1,palette
        assert palette['status']!=palette['ink'][0],palette

        def label(text):return tree.locator('.topo-tree-label').filter(has_text=text)
        def exact(text):return tree.get_by_role('button',name=text,exact=True)
        def drag(src,dst):
            src.scroll_into_view_if_needed();dst.scroll_into_view_if_needed();src.scroll_into_view_if_needed()
            a=src.bounding_box();b=dst.bounding_box();assert a and b
            x=a['x']+a['width']/2;y=a['y']+a['height']/2;tx=b['x']+b['width']/2;ty=b['y']+b['height']/2
            page.mouse.move(x,y);page.mouse.down();page.mouse.move(x+8,y,steps=2);page.mouse.move(tx,ty,steps=10);page.mouse.up();page.wait_for_function('!topologyBusy')
        tile=editor.locator('.device-card').filter(has_text='Kitchen sensor')
        # Right tile heading -> actual tree label, not a synthetic drop event.
        drag(tile.locator('.topo-grip'),exact('Building'));expect(tree).to_contain_text('Unassigned devices (2)');assert writes[-1]['to']=='h'
        # Ordinary device cannot be dropped onto floor.
        valve=label('Valve · Radiator Thermostat VA1');count=len(writes);drag(valve.locator('.topo-grip'),exact('ET1'));assert len(writes)==count
        # Unassigned tree grip -> room label; then moving existing assignment -> other room.
        drag(valve.locator('.topo-grip'),exact('Kitchen'));expect(tree).to_contain_text('Unassigned devices (1)');assert writes[-1]['to']=='r'
        drag(label('Valve · Radiator Thermostat VA1').locator('.topo-grip'),exact('Living'));choice=page.locator('#topology-drop-dialog');expect(choice).to_be_visible();choice.get_by_role('button',name='Assign',exact=True).click();page.wait_for_function('!topologyBusy');assert writes[-1]['from'] is None and writes[-1]['to']=='s';expect(label('Valve · Radiator Thermostat VA1')).to_have_count(2)
        # Cancel must not write; dropping onto an existing location is also a no-op.
        count=len(writes);drag(editor.locator('.device-card').filter(has_text='VA1').locator('.topo-grip'),exact('Building'));expect(choice).to_be_visible();choice.get_by_role('button',name='Cancel',exact=True).click();assert len(writes)==count
        drag(editor.locator('.device-card').filter(has_text='VA1').locator('.topo-grip'),exact('Kitchen'));expect(choice).not_to_be_visible();assert len(writes)==count
        # From the all-devices card with multiple links, move a chosen existing link only.
        drag(editor.locator('.device-card').filter(has_text='VA1').locator('.topo-grip'),exact('Building'));expect(choice).to_be_visible();choice.get_by_label('Move from').select_option('r');choice.get_by_role('button',name='Move',exact=True).click();page.wait_for_function('!topologyBusy');assert writes[-1]['from']=='r' and writes[-1]['to']=='h';expect(label('Valve · Radiator Thermostat VA1')).to_have_count(2)
        # Tree and card use the same modal; all links shown and independent removal/add.
        label('Valve · Radiator Thermostat VA1').first.click();popup=page.locator('#entity-dialog');links=popup.locator('#entity-topology')
        def open_links():
            popup.get_by_role('button',name='Topology',exact=True).click()
            expect(links).to_be_visible();expect(links.locator('.popup-location-scroll')).to_have_count(0)
        expect(editor.locator('.device-card').filter(has_text='VA1')).not_to_contain_text('Building / ET1 / Living');expect(editor.locator('.device-card').filter(has_text='VA1')).to_contain_text('Tado-Cloud-API / Building ET1 / Living / Radiator Thermostat VA1');open_links();expect(links.locator('.popup-assignment-tile')).to_have_count(2)
        expect(links.locator('.popup-assignment-tile').filter(has_text='Living')).to_contain_text('Building / ET1')
        # Default collapsed: two columns, tree expands and stays open while adding/removing.
        assert links.locator('.popup-assigned-grid').evaluate("el=>getComputedStyle(el).gridTemplateColumns.split(' ').length")==2
        links.get_by_role('button',name='Expand available locations').click();expect(links.locator('.popup-location-scroll')).to_be_visible()
        assert links.locator('.popup-assigned-grid').evaluate("el=>getComputedStyle(el).gridTemplateColumns.split(' ').length")==1
        expect(links.locator('[data-location-id="f"] .popup-topology-icon')).to_have_count(0)
        links.get_by_role('button',name='Collapse Building / ET0').click();expect(links.locator('[data-location-id="r"]')).to_have_count(0)
        links.get_by_role('button',name='Expand Building / ET0').click()
        links.get_by_role('button',name='Remove link to Building / ET1 / Living').click();page.wait_for_function('!topologyBusy');expect(links.locator('.popup-assignment-tile')).to_have_count(1)
        drag(links.locator('[data-location-id="r"] .topo-grip'),links.locator('.popup-assigned-scroll'));expect(links.locator('.popup-assignment-tile')).to_have_count(2);assert writes[-1]['to']=='r' and writes[-1]['from'] is None
        expect(links.locator('[data-location-id="r"] .popup-location-check')).to_be_visible();expect(links.locator('[data-location-id="r"] .popup-topology-icon')).to_have_count(0)
        links.get_by_role('button',name='Add link to Building / ET1 / Living').click();page.wait_for_function('!topologyBusy');expect(links.locator('.popup-assignment-tile')).to_have_count(3)
        expect(links.get_by_role('button',name='Collapse available locations')).to_be_visible()
        page.set_viewport_size({'width':1440,'height':650});assert links.locator('.popup-location-scroll').evaluate("e=>getComputedStyle(e).overflowY==='auto'&&e.getBoundingClientRect().bottom<=innerHeight")
        page.set_viewport_size({'width':1440,'height':1200})
        links.get_by_role('button',name='Collapse available locations').click();expect(links.locator('.popup-location-scroll')).to_have_count(0)
        popup.get_by_role('button',name='Overview',exact=True).click();expect(links).not_to_be_visible();expect(popup.get_by_role('textbox',name='Device name')).to_be_visible()
        popup.get_by_role('button',name='Close popup').click();expect(editor.locator('select')).to_have_count(0)
        # Same popup opened via a Devices-tab card, including a real provider-history selection.
        page.evaluate('''()=>{const d=topologyDoc.devices.find(d=>d.serial==='VA1');const home={id:'cloud-home',name:'Cloud home',zones:[],devices:[{...d,type:d.device_type}]};pageHomes=[home];updatePerformanceEntities([home]);document.getElementById('device-list').replaceChildren(renderDeviceTile(home.devices[0],home));showPage('devices');}''');page.locator('#device-list .device-card').click();open_links();expect(links.locator('.popup-assignment-tile').filter(has_text='Kitchen')).to_contain_text('Building / ET0');expect(popup.get_by_role('button',name='Trend')).to_be_visible();popup.get_by_role('button',name='Close popup').click();page.evaluate("showPage('topology')")
        editor.locator('.device-card').filter(has_text='VA1').click();open_links();expect(links.locator('.popup-assignment-tile').filter(has_text='Kitchen')).to_contain_text('Building / ET0');expect(popup.get_by_role('button',name='Trend')).to_be_visible();popup.get_by_role('button',name='Close popup').click()
        # Both panels use the available viewport height and scroll independently.
        page.set_viewport_size({'width':1440,'height':650});page.wait_for_function('''()=>[...document.querySelectorAll('.physical-layout .topology-panel')].every(e=>getComputedStyle(e).overflowY==='auto'&&e.getBoundingClientRect().bottom<=innerHeight+1)''');page.set_viewport_size({'width':1440,'height':1200})
        # Internet Bridge allowed on floor, then accessible removal in its floor panel.
        drag(label('Bridge · Internet Bridge IB1').locator('.topo-grip'),exact('ET0'));expect(tree).to_contain_text('Unassigned devices (0)');assert writes[-1]['to']=='f'
        exact('ET0').click();expect(editor).to_contain_text('Assigned Internet Bridges');expect(editor.locator('.device-card')).to_have_count(1);editor.locator('.device-card').click();open_links();expect(links.locator('.popup-assignment-tile')).to_contain_text('ET0');links.get_by_role('button',name='Remove link to Building / ET0').click();page.wait_for_function('!topologyBusy');popup.get_by_role('button',name='Close popup').click();expect(tree).to_contain_text('Unassigned devices (1)')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1');assert not errors,errors
        print(f'Pointer drag, shared styling, paths and bridge-only floors passed ({theme})');page.close()
    browser.close()
