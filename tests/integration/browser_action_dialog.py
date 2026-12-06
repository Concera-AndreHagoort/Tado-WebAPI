"""Exercise the shared application modal and real action call sites; mock APIs only."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for theme,width in [('light',1280),('dark',1280),('light',390),('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':750});errors=[]
        page.set_default_timeout(5000);expect.set_options(timeout=5000)
        page.on('pageerror',lambda e:errors.append(str(e)));page.on('dialog',lambda d:(errors.append('Native dialog: '+d.message),d.dismiss()))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}");page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();window.writes=[];topologyWrite=async body=>{writes.push(body)};request=async(path,method)=>{writes.push({path,method});return {data:{}}};tadoStatus=async()=>{};rawRequest=async(path,method)=>{if(method==='DELETE'){writes.push({path,method});return {data:{}}}if(path==='/api/v1/user/passkeys')return {data:[{id:'p1',name:'Test key',rp_id:'example.test',created_at:0}]};return {data:{}}};topologyDoc={nodes:[{id:'h',type:'home',name:'Building',parent:null},{id:'f',type:'floor',name:'ET0',parent:'h'},{id:'r',type:'room',name:'Kitchen',parent:'f'}],devices:[{id:'d',serial:'SU1',name:'Sensor',assignments:['r'],device_type:'SU02',cloud:true}],links:[],provider_homes:[{id:'ph',name:'Provider home'}]};showPage('topology');renderTopology();topoSelect('f');}''',theme)
        modal=page.locator('#app-action-dialog');submit=modal.locator('#app-action-submit');field=modal.locator('#app-action-input');cancel=modal.locator('#app-action-cancel')
        def count():return page.evaluate('writes.length')
        def last():return page.evaluate('writes.at(-1)')
        def no_write(before):expect(modal).not_to_be_visible();assert count()==before
        def create():page.locator('#topology-new-room').click();expect(modal).to_be_visible()
        create();assert field.evaluate('e=>document.activeElement===e');expect(submit).to_be_disabled();field.fill('   ');expect(submit).to_be_disabled();assert count()==0
        field.fill('New room');expect(submit).to_be_enabled();page.keyboard.press('Escape');no_write(0)
        create();field.fill('  New room  ');field.press('Enter');expect(modal).not_to_be_visible();assert last()=={'op':'physical_add','type':'room','name':'New room','parent':'f'}
        create();field.fill('Cancelled');cancel.click();no_write(1)
        # Shared theme variables and bounded viewport, even with mobile keyboard-sized view.
        create();assert modal.evaluate("e=>getComputedStyle(e).backgroundColor===getComputedStyle(document.documentElement).backgroundColor");assert modal.evaluate('e=>e.getBoundingClientRect().width<=innerWidth-10 && e.scrollWidth<=e.clientWidth+1');
        if os.environ.get('CG38_SCREENSHOT_DIR') and width==1280:
            out=Path(os.environ['CG38_SCREENSHOT_DIR']);out.mkdir(parents=True,exist_ok=True);modal.screenshot(path=str(out/f'{theme}-input.png'))
        modal.get_by_role('button',name='Close dialog').click();no_write(1)
        editor=page.locator('#topology-editor');editor.get_by_role('button',name='Duplicate',exact=True).click();expect(modal).to_be_visible();rooms=modal.get_by_label('Include all rooms');devices=modal.get_by_label('Include device assignments');expect(rooms).to_be_checked();expect(devices).not_to_be_checked();devices.check();rooms.uncheck();expect(devices).to_be_disabled();expect(devices).not_to_be_checked();rooms.check();devices.check();submit.click();assert last()['op']=='physical_duplicate' and last()['rooms'] and last()['devices']
        editor.get_by_role('button',name='Delete',exact=True).click();expect(modal).to_contain_text('ET0');before=count();cancel.click();no_write(before)
        editor.get_by_role('button',name='Delete',exact=True).click();submit.click();assert last()['op']=='physical_delete'
        editor.get_by_text('Import rooms from provider').click();editor.get_by_role('button',name='Import rooms',exact=True).click();expect(modal).to_contain_text('Provider home');submit.click();assert last()['op']=='physical_import_rooms' and last()['home_id']=='ph'
        # The same handler used by drag/drop onto the Unassigned devices node.
        page.evaluate("()=>{document.querySelector('[data-kind=unassigned]').topoAction({kind:'device',id:'d',from:'r'});}");expect(modal).to_be_visible();before=count();cancel.click();no_write(before)
        page.evaluate("()=>{document.querySelector('[data-kind=unassigned]').topoAction({kind:'device',id:'d',from:'r'});}");submit.click();assert last()['op']=='physical_unassign'
        # Provider confirmation paths.
        page.evaluate("homeProviders=[{id:'2',name:'Unused provider',connected:false,can_remove:true,homes:[]},{id:'3',name:'Multi bridge',connected:false,connection_type:'hap',homes:[]}];hapAccounts=new Map([['3',['IB1','IB2']]]);expandedProviders.add('2');expandedProviders.add('3');showPage('providers');renderProviderCards();")
        remove=page.locator('[data-account="2"]').get_by_role('button',name='Remove',exact=True);remove.click();before=count();expect(modal).to_contain_text('Unused provider');cancel.click();no_write(before);remove.click();submit.click();assert last()=={'path':'/api/v1/providers/2','method':'DELETE'}
        page.locator('[data-account="3"]').get_by_role('button',name='Separate bridges',exact=True).click();expect(modal).to_contain_text('pairing credentials');submit.click();assert last()=={'path':'/api/v1/providers/hap/reconcile','method':'POST'}
        # Modal over an existing dialog: Escape must close only the top modal.
        page.evaluate("async()=>{accountProfile={email:'test@example.test'};$('account-passkeys').hidden=false;$('account-dialog').showModal();await loadPasskeys();}");account=page.locator('#account-dialog');account.locator('#passkey-password').fill('test password');account.get_by_role('button',name='Remove passkey').click();expect(modal).to_contain_text('Test key');before=count();page.keyboard.press('Escape');no_write(before);expect(account).to_be_visible();account.get_by_role('button',name='Remove passkey').click();submit.click();assert last()=={'path':'/api/v1/user/passkeys/p1','method':'DELETE'};expect(account).not_to_be_visible()
        # A session reset cancels any in-flight prompt without writing.
        page.evaluate("window.dialogResult='pending';appDialog({kind:'input',title:'Test',input:{label:'Name'}}).then(v=>window.dialogResult=v);resetAuth();");page.wait_for_function('window.dialogResult===null');expect(modal).not_to_be_visible();
        assert not errors,errors
        print(f'Action dialog fixture passed ({theme}, {width}px)');page.close()
    browser.close()
