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
        page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e: errors.append(str(e)));page.on('dialog',lambda d:(errors.append('Unexpected native dialog: '+d.message),d.dismiss()))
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
        rows=page.locator('#topology-tree .topo-tree-row');assert rows.count()>5
        assert rows.evaluate_all("els=>els.every(e=>{const s=getComputedStyle(e,'::before');return s.content==='none'&&s.borderLeftWidth==='0px';})")
        expect(page.locator('#device-browser-title')).to_have_text('All devices');expect(page.locator('#topology-tree').get_by_role('button',name='All devices',exact=True)).to_be_visible();expect(page.locator('#topology-editor .device-card')).to_have_count(2)
        page.locator('#topology-editor button').filter(has_text='Assigned (0)').click();expect(page.locator('#topology-editor .device-card')).to_have_count(0)
        page.locator('#topology-editor button').filter(has_text='All (2)').click();expect(page.locator('#topology-editor .device-card')).to_have_count(2)
        # Use native desktop DnD, and the same accessible picker on mobile.
        if width>500:
            src=page.locator('#topology-tree .topo-tree-row').filter(has_text='Kitchen sensor');dst=page.locator('#topology-tree .topo-tree-row').filter(has_text='Kitchen').filter(has_not_text='sensor');src.drag_to(dst)
        else:
            tile=page.locator('#topology-editor .device-card').filter(has_text='Kitchen sensor');tile.click();popup=page.locator('#entity-dialog');popup.get_by_role('button',name='Topology',exact=True).click();popup.get_by_role('button',name='Expand available locations').click();popup.get_by_role('button',name='Add link to Building / ET0 / Kitchen').click();page.wait_for_function('!topologyBusy');popup.get_by_role('button',name='Close popup').click()
        expect(page.locator('#topology-tree')).to_contain_text('Unassigned devices (1)');assert writes[-1]['op']=='physical_assign'
        page.locator('#topology-tree .topo-tree-label').filter(has_text='Kitchen').filter(has_not_text='sensor').click();expect(page.locator('#topology-editor .device-card')).to_have_count(1)
        page.get_by_role('button',name='Duplicate',exact=True).click();page.locator('#app-action-body input[type=checkbox]').check();page.locator('#app-action-submit').click();expect(page.locator('#topology-tree')).to_contain_text('Kitchen (copy)');assert writes[-1]['devices']
        if width>500:
            src=page.locator('#topology-tree .topo-tree-row').filter(has_text='Living').filter(has_not_text='sensor');dst=page.locator('#topology-tree .topo-tree-row').filter(has_text='ET1');src.drag_to(dst);expect(page.locator('#topology-status')).to_contain_text('Saved');assert writes[-1]['op']=='physical_move'
        # Creation toolbar is context-sensitive and uses the same labelled action styles as the editor.
        tree=page.locator('#topology-tree');toolbar=page.locator('.topology-locations-header');editor=page.locator('#topology-editor')
        page.evaluate("topoSelect(null)");expect(toolbar.get_by_role('button',name='+ Floor',exact=True)).to_be_disabled();expect(toolbar.get_by_role('button',name='+ Room',exact=True)).to_be_disabled()
        tree.get_by_role('button',name='Building',exact=True).click();expect(toolbar.get_by_role('button',name='+ Floor',exact=True)).to_be_enabled();expect(toolbar.get_by_role('button',name='+ Room',exact=True)).to_be_disabled()
        toolbar.get_by_role('button',name='+ Floor',exact=True).click();expect(page.locator('#app-action-dialog')).to_be_visible();page.locator('#app-action-input').fill('New floor');page.locator('#app-action-input').press('Enter');page.wait_for_function('!topologyBusy');assert writes[-1]['type']=='floor' and writes[-1]['parent']=='home';expect(editor.locator('#topology-location-editor h3').first).to_have_text('New floor')
        floor_id=next(x['id'] for x in data['doc']['nodes'] if x['name']=='New floor');expect(toolbar.get_by_role('button',name='+ Room',exact=True)).to_be_enabled()
        toolbar.get_by_role('button',name='+ Room',exact=True).click();expect(page.locator('#app-action-dialog')).to_be_visible();page.locator('#app-action-input').fill('New room');page.locator('#app-action-input').press('Enter');page.wait_for_function('!topologyBusy');assert writes[-1]['type']=='room' and writes[-1]['parent']==floor_id;expect(editor.locator('#topology-location-editor h3').first).to_have_text('New room')
        expect(editor.get_by_role('button',name='Save',exact=True).locator('svg')).to_have_count(1);expect(editor.get_by_role('button',name='Duplicate',exact=True).locator('svg')).to_have_count(1);expect(editor.get_by_role('button',name='Delete',exact=True).locator('svg')).to_have_count(1)
        styles=page.evaluate("""()=>[document.querySelector('#topology-new'),...document.querySelectorAll('.topo-editor-heading .topo-action')].map(e=>{const s=getComputedStyle(e);return ['minHeight','padding','borderRadius','borderTopWidth','backgroundColor','fontSize'].map(k=>s[k]);})""");assert all(x==styles[0] for x in styles),styles
        assert tree.locator('[data-kind=home] .topo-tree-label').first.evaluate("e=>Number(getComputedStyle(e).fontWeight)")>tree.locator('[data-kind=room] .topo-tree-label').first.evaluate("e=>Number(getComputedStyle(e).fontWeight)")
        if width>500:
            page.set_viewport_size({'width':1280,'height':650});page.locator('.topology-locations').evaluate('e=>e.scrollTop=e.scrollHeight');assert toolbar.evaluate("e=>e.getBoundingClientRect().top>=e.closest('.topology-panel').getBoundingClientRect().top-2")
            page.set_viewport_size({'width':1280,'height':1000});page.locator('.topology-locations').evaluate('e=>e.scrollTop=0')
            tree.get_by_role('button',name='Kitchen',exact=True).click()
            if os.environ.get('CLIMATE_SCREENSHOT_DIR'):
                directory=Path(os.environ['CLIMATE_SCREENSHOT_DIR']);directory.mkdir(parents=True,exist_ok=True)
                page.screenshot(path=str(directory/'light.png'));page.evaluate("document.documentElement.dataset.theme='dark'");page.screenshot(path=str(directory/'dark.png'));page.evaluate("document.documentElement.dataset.theme='light'")
        toolbar.get_by_role('button',name='+ Home',exact=True).click();expect(page.locator('#app-action-dialog')).to_be_visible();page.locator('#app-action-input').fill('New home');page.locator('#app-action-input').press('Enter');page.wait_for_function('!topologyBusy');assert writes[-1]['type']=='home' and writes[-1]['parent'] is None;expect(editor.locator('#topology-location-editor h3').first).to_have_text('New home')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1');assert not errors,errors
        print(f'Physical topology browser fixture passed ({width}px, {theme})');page.close()
    browser.close()
