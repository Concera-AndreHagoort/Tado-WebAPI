"""Browser fixture: physical layout, assignment, reordering and duplication. Real PHP pure model."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os, json, subprocess
root=Path(__file__).resolve().parents[2]/'public'
php='require '+json.dumps(str(root.parent/'src/Topology.php'))+';$d=json_decode(stream_get_contents(STDIN),true);$doc=$d["doc"];if(isset($d["body"])){$doc=Climate\\TopologyLayout::change($doc,$d["body"],$d["devices"],[]);$doc["revision"]++;}echo json_encode(["doc"=>$doc,"view"=>Climate\\TopologyLayout::view($doc,$d["devices"],[])],JSON_THROW_ON_ERROR);'
def n(id,type,name,parent):return dict(id=id,type=type,name=name,parent=parent,source=None)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for width,theme in [(1280,'light'),(390,'dark')]:
        page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        data={'doc':{'revision':0,'nodes':[n('home','home','Building',None),n('f0','floor','ET0','home'),n('f1','floor','ET1','home'),n('r0','room','Kitchen','f0'),n('r1','room','Living','f0')],'links':[]},'devices':[{'serial':'SU1','name':'Kitchen sensor','device_type':'SU02','cloud':True,'hap':False,'online':True,'temperature':19,'humidity':43},{'serial':'SU2','name':'Living sensor','device_type':'SU02','cloud':False,'hap':True,'fresh':True,'temperature':20}]}
        writes=[]
        def fixture(body=None):
            args={**data};
            if body is not None:
                assert body['revision']==data['doc']['revision'];writes.append(body);args['body']=body
            result=json.loads(subprocess.run(['php','-r',php],input=json.dumps(args),capture_output=True,text=True,check=True).stdout);data['doc']=result['doc'];return result['view']
        page.expose_function('fixtureTopology',fixture)
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''async theme=>{document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();rawRequest=async(path,method='GET',body)=>({data:await window.fixtureTopology(method==='POST'?body:null)});showPage('topology');await loadTopology();}''',theme)
        expect(page.locator('#topology-editor > h3')).to_have_text('All devices');expect(page.locator('#topology-tree')).not_to_contain_text('All devices');expect(page.locator('#topology-editor .device-card')).to_have_count(2)
        page.locator('#topology-editor button').filter(has_text='Assigned (0)').click();expect(page.locator('#topology-editor .device-card')).to_have_count(0)
        page.locator('#topology-editor button').filter(has_text='All (2)').click();expect(page.locator('#topology-editor .device-card')).to_have_count(2)
        # Use native desktop DnD, and the same accessible picker on mobile.
        if width>500:
            src=page.locator('#topology-tree .topo-tree-row').filter(has_text='Kitchen sensor');dst=page.locator('#topology-tree .topo-tree-row').filter(has_text='Kitchen').filter(has_not_text='sensor');src.drag_to(dst)
        else:
            tile=page.locator('#topology-editor .device-card').filter(has_text='Kitchen sensor');tile.click();popup=page.locator('#entity-dialog');popup.get_by_label('Link to location').select_option('r0');popup.get_by_role('button',name='Add link',exact=True).click();page.wait_for_function('!topologyBusy');popup.get_by_role('button',name='Close popup').click()
        expect(page.locator('#topology-tree')).to_contain_text('Unassigned devices (1)');assert writes[-1]['op']=='physical_assign'
        page.locator('#topology-tree .topo-tree-label').filter(has_text='Kitchen').filter(has_not_text='sensor').click();expect(page.locator('#topology-editor .device-card')).to_have_count(1)
        page.get_by_role('button',name='Duplicate',exact=True).click();page.locator('.topo-duplicate input[type=checkbox]').check();page.locator('.topo-duplicate button[type=submit]').click();expect(page.locator('#topology-tree')).to_contain_text('Kitchen (copy)');assert writes[-1]['devices']
        if width>500:
            src=page.locator('#topology-tree .topo-tree-row').filter(has_text='Living').filter(has_not_text='sensor');dst=page.locator('#topology-tree .topo-tree-row').filter(has_text='ET1');src.drag_to(dst);expect(page.locator('#topology-status')).to_contain_text('Saved');assert writes[-1]['op']=='physical_move'
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1');assert not errors,errors
        print(f'Physical topology browser fixture passed ({width}px, {theme})');page.close()
    browser.close()
