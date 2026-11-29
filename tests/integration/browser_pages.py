"""Render and exercise the real main-page assets using isolated, simulated API responses."""
from pathlib import Path
import os
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg055-previews'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
 for theme,width,height in [('dark',1280,1450),('light',1280,1450),('dark',390,844)]:
  page=browser.new_page(viewport={'width':width,'height':height});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  page.set_content((root/'app.html').read_text().replace('<link href="/style.css?v=0.5.12-dev" rel="stylesheet"/>','').replace('<script src="/app.js?v=0.5.12-dev">','<script>'))
  page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'mock'})});}")
  page.add_script_tag(content=(root/'app.js').read_text())
  page.evaluate('''async(theme)=>{
   document.documentElement.dataset.theme=theme; advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();
   const now=Math.floor(Date.now()/1000),stamp=new Date().toISOString();
   const room=(id,name,temp,target,humidity,state)=>({id,name,temperature:temp,target_temperature:target,humidity,temperature_at:stamp,humidity_at:stamp,connectivity:state==='offline'?'OFFLINE':'ONLINE',power:state==='off'?'OFF':'ON',heating_demand:state==='heat'?32:0,control_enabled:true});
   const a={id:'1',name:'Vossenhol 18 - Etage 0',zones:[room('z1','0 - Woonkamer',19.6,20,43,'heat'),room('z2','0 - Keuken',18.4,19,46,'heat'),room('z3','0 - Bijkeuken',25.4,null,65,'offline'),room('z4','0 - Garage',3.3,null,69,'off'),room('z5','1 - Kamer Lucas',18.9,null,46,'off'),room('z6','1 - Kamer Sterre',19.8,null,45,'off'),room('z7','1 - Kamer M&A',18.5,null,45,'off'),room('z8','1 - Badkamer',22.8,21,39,'idle'),room('z9','1 - Badkamer radiator',22.9,22,38,'idle'),room('z10','2 - Zolder',19.4,null,44,'off')],devices:[{serial:'SU00000001',type:'SU02',online:true,battery:'NORMAL',room_name:'0 - Woonkamer',zones:[{id:'z1',name:'0 - Woonkamer'}]},{serial:'RU00000002',type:'VA02',online:true,battery:'NORMAL'},{serial:'SU00000003',type:'SU02',online:false,battery:'LOW'},{serial:'IB00000004',type:'IB01',online:true,battery:null}]};
   const b={id:'2',name:'Vossenhol 18 - Etage 1',zones:[room('z11','Kamer 1',21.6,18,null,'idle')],devices:[{serial:'SU00000005',type:'SU02',online:true,battery:'NORMAL'}]};
   const c={id:'3',name:'Vossenhol 18 - Zolder',zones:[room('z12','Kamer 1',21.9,18,39,'idle')],devices:[{serial:'SU00000006',type:'SU02',online:true,battery:'NORMAL'}]};
   a.zones[0].heating_demand=100;a.zones[1].heating_demand=50; b.zones[0].heating_demand=null; c.zones[0].heating_demand=12; const homes=[a,b,c], accounts=[{id:'1',name:'Tado — Primary',connected:true,cache_at:now,homes:[a,b,c].map(({id,name})=>({id,name}))},{id:'2',name:'Tado — Secondary',connected:true,cache_at:now,homes:[{id:'2',name:b.name}]}];
   const event=(id,offset,before,after,action='setting_observed',origin='external_provider',outcome='observed')=>({id:String(id),observed_at:now-offset,home_id:'1',entity_scope:'zone',entity_id:'z1',origin,confidence:'observed',action,outcome,actor_id:null,api_key_id:null,ip_address:null,evidence:'provider_setting_transition',before,after,command_id:null});
   const events=[event(1,120,{target:20},{target:21.3},'command_result','gateway_webapp','verified'),event(2,3600,{mode:'schedule'},{mode:'manual'}),event(3,7200,{online:true},{online:false},'device_observed')];let hidden=[];window.fixtureWrites=[];window.fixturePaths=[];
   request=async(path,method='GET',body)=>{fixturePaths.push(path);if(method!=='GET')fixtureWrites.push([path,method,body]);let data={};if(path==='/api/v1/user/homes'){if(method==='PUT'){hidden=body.visible?hidden.filter(x=>x!==body.home_id):[...hidden,body.home_id];}data={hidden_homes:hidden,providers:accounts};}else if(path==='/api/v1/inventory')data={homes,cache_at:now};else if(path==='/api/v1/providers' && method==='POST'){accounts.push({id:'3',name:body.name,connected:false,cache_at:0,homes:[]});data={id:'3'};}else if(path.startsWith('/api/v1/providers/') && method==='PUT'){accounts.find(a=>a.id===path.split('/').pop()).name=body.name;data={name:body.name};}else if(path.startsWith('/api/v1/tado/start'))data={verification_uri:'https://example.com/authorize',user_code:'TEST'};else if(path.startsWith('/api/v1/tado/poll')){accounts.find(a=>a.id===path.split('=').pop()).connected=true;data={status:'connected'};}else if(path.startsWith('/api/v1/tado/disconnect')){accounts.find(a=>a.id===path.split('=').pop()).connected=false;data={status:'disconnected'};}else if(path.startsWith('/api/v1/tado/status'))data={connected:accounts.find(a=>a.id===path.split('=').pop())?.connected??false,quota_used:accounts.find(a=>a.id===path.split('=').pop())?.health?.status==='budget_exhausted'?100:path.endsWith('=1')?84:26,quota_limit:100,minimum_refresh_interval:60,cache_at:now,allow_force_discovery:false,authorization_pending:true,health:accounts.find(a=>a.id===path.split('=').pop())?.health};else if(path.startsWith('/api/v1/audit'))data={events,next_cursor:null};else if(path==='/api/v1/zones')data=a.zones;else if(path.startsWith('/api/v1/tado/refresh'))data={status:'refreshed'};return {data,httpStatus:200,elapsed:34};};
   await tadoStatus();await loadInventory();showPage('dashboard');
  }''',theme)
  for name in ['dashboard','devices','providers','audit','api']:
   if width<500:page.locator('#mobile-menu').click()
   page.locator(f'#navigation [data-page={name}]').click()
   if name=='dashboard':
    expect(page.locator('#inventory .zone-tile')).to_have_count(12)
    for idx,count in [(0,3),(1,2),(11,1)]:
     expect(page.locator('#inventory .zone-tile').nth(idx).locator('.wave-active')).to_have_count(count)
    expect(page.locator('#inventory .zone-tile').nth(10).locator('.zone-demand-value')).to_have_text('—')
    expect(page.locator('#inventory .zone-tile').first.locator('.zone-demand-value')).to_have_text('100%')
   if name=='devices':
    expect(page.locator('#device-list .device-card')).to_have_count(6)
    expect(page.locator('#device-list .device-card').first).to_contain_text('0 - Woonkamer')
   if name=='providers':expect(page.locator('#provider-cards .provider-card')).to_have_count(2)
   if name=='audit':expect(page.locator('#audit-events .audit-card')).to_have_count(3)
   if name=='api':page.locator('#endpoint').select_option('/api/v1/zones');page.locator('#execute').click();expect(page.locator('#response')).to_contain_text('Woonkamer');assert page.evaluate("JSON.parse(document.getElementById('response').textContent).data.length===10")
   assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'),(name,width)
   if width>500:page.screenshot(path=str(output/f'{theme}-{name}.png'),full_page=True)
   if name=='providers':
    checkbox=page.locator('[data-account="1"] input').nth(1);checkbox.uncheck();expect(page.locator('[data-account="2"] input')).not_to_be_checked();page.locator('[data-account="2"] input').check();expect(page.locator('[data-account="1"] input').nth(1)).to_be_checked();page.locator('[data-account="2"]').get_by_role('button',name='↻ Refresh').click();expect(page.locator('#provider-feedback')).to_have_text('refreshed');assert page.evaluate("fixtureWrites.some(x=>x[0].includes('refresh?account_id=2'))")
   if name=='providers':
    page.locator('[data-account="2"]').get_by_role('button',name='Manage').click();expect(page.locator('#provider-dialog')).to_be_visible();expect(page.locator('#provider-name')).to_have_value('Tado — Secondary');page.locator('#provider-name').fill('Renamed');page.locator('#provider-save').click();expect(page.locator('#tado-message')).to_have_text('Name saved');expect(page.locator('[data-account="2"] h3')).to_have_text('Renamed');
    page.locator('#tado-start').click();expect(page.locator('#tado-link')).to_be_visible();expect(page.locator('#provider-dialog-title')).to_have_text('Authorize provider');page.locator('#tado-poll').click();expect(page.locator('#provider-dialog')).not_to_be_visible();
    page.locator('[data-account="2"]').get_by_role('button',name='Disconnect').click();expect(page.locator('#provider-disconnect-confirm')).to_be_visible();page.locator('#provider-disconnect-cancel').click();expect(page.locator('#provider-disconnect-confirm')).not_to_be_visible();page.locator('#provider-close').click();
    page.locator('#provider-add-open').click();expect(page.locator('#provider-dialog-title')).to_have_text('Add provider');expect(page.locator('#provider-existing')).not_to_be_visible();page.locator('#provider-name').fill('Third account');page.locator('#provider-add').click();expect(page.locator('#tado-link')).to_be_visible();page.locator('#tado-poll').click();expect(page.locator('#provider-dialog')).not_to_be_visible();expect(page.locator('[data-account="3"] h3')).to_have_text('Third account');
    page.evaluate("""providerStatuses.set('2',{connected:true,quota_used:100,quota_limit:100,health:{status:'budget_exhausted',reason:'Daily request budget exhausted.',next_refresh_at:1800000000}});homeProviders.find(a=>a.id==='2').health={status:'budget_exhausted',reason:'Daily request budget exhausted.',next_refresh_at:1800000000};renderProviderCards();renderProviderWarning();""" )
    expect(page.locator('[data-account="2"] .provider-health-warning')).to_contain_text('Daily request budget exhausted');expect(page.locator('[data-account="2"]').get_by_role('button',name='↻ Refresh')).to_be_disabled();expect(page.locator('[data-account="1"]').get_by_role('button',name='↻ Refresh')).to_be_enabled();
    page.screenshot(path=str(output/f'{theme}-{width}-provider-health.png'),full_page=True);page.locator('[data-account="2"]').get_by_role('button',name='Manage').click();expect(page.locator('#provider-dialog')).to_be_visible();expect(page.locator('#provider-diagnostics')).to_contain_text('Daily request budget exhausted');expect(page.locator('#tado-refresh')).to_be_disabled();page.screenshot(path=str(output/f'{theme}-{width}-provider-popup.png'));page.locator('#provider-close').click();
   if name=='audit':
    page.locator('#audit-events summary').first.click();expect(page.locator('#audit-events pre').first).to_be_visible();page.locator('#audit-home').select_option('1');expect(page.locator('#audit-events .audit-card')).to_have_count(3);assert page.evaluate("fixturePaths.some(x=>x.includes('home=1')&&x.includes('/audit'))")
  assert not errors,errors
  print(f'Main-page design fixture passed: {theme} {width}, all five pages')
  page.close()
 browser.close()
