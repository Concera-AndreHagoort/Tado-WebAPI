from browser_fixture import application_html
import sys, os

# Run a real Chromium DOM fixture without requiring a listening HTTP server.
if '--control-forecast' in sys.argv:
 from pathlib import Path
 from playwright.sync_api import sync_playwright
 p=Path(__file__).resolve().parents[2]/'public'
 with sync_playwright() as s:
  b=s.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
  page=b.new_page(viewport={'width':1280,'height':900},color_scheme='dark')
  page.set_content(application_html(p))
  page.add_style_tag(content=(p/'style.css').read_text())
  page.evaluate('''() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'mock'})});}''')
  page.add_script_tag(content=(p/'app.js').read_text())
  page.evaluate('''() => {advanced=true;userRole='admin';const z={id:'tado_gen1:1:2',name:'Living room',temperature:20.4,temperature_at:new Date().toISOString(),target_temperature:21.3,humidity:54,humidity_at:new Date().toISOString(),connectivity:'ONLINE',power:'ON',overlay_type:'TADO_MODE',control_enabled:true,heating_demand:32}; const h={id:'1',name:'Fixture',zones:[z],devices:[]};updatePerformanceEntities([h]);openEntity('zone',h,z);}''')
  print(page.locator('#entity-dialog').bounding_box(),page.locator('.target-temperature-input').bounding_box(),page.locator('.thermostat-dial').bounding_box())
  import os
  if os.environ.get('CONTROL_SCREENSHOT'): page.locator('#entity-dialog').screenshot(path=os.environ['CONTROL_SCREENSHOT'])
  assert page.locator('#entity-dialog').bounding_box()['width']<=461
  assert page.locator('.thermostat-dial').bounding_box()['y']<=page.locator('.target-temperature-input').bounding_box()['y']
  assert page.locator('.target-temperature-input').input_value()=='21.3'
  assert page.locator('#entity-dialog').bounding_box()['height']<740
  page.locator('.dial-controls button').nth(1).click()
  assert page.locator('.target-temperature-input').input_value()=='21.4'
  page.locator('.target-temperature-input').fill('21.7')
  page.locator('.target-temperature-input').press('Enter')
  assert page.locator('.target-temperature-input').input_value()=='21.7'
  page.evaluate('''() => {detailTab='graphs';document.getElementById('entity-dialog').classList.remove('control-view');document.getElementById('entity-control').hidden=true;document.getElementById('performance').hidden=false;document.getElementById('trend-view').hidden=false;const end=Math.floor(Date.now()/1000);const report={start:end-3600,end,lower:.2,upper:.2,points:[{at:end-60,trend_temperature:20.3,trend_target:21,humidity:54},{at:end,trend_temperature:20.4,trend_target:21,humidity:54}],temperature_forecast:{observation_at:end,baseline_temperature_c:20.4,rate_c_per_hour:.2,hours:[1,2,3,4].map(h=>({hours:h,at:end+h*3600,temperature_c:20.4+h*.2}))}};drawPerformance(report,'zone');}''')
  assert page.locator('#trend-forecast-summary .trend-forecast strong').last.inner_text()=='21.2°C'
  page.locator('#trend-legend .trend-forecast').click()
  assert page.locator('#trend-legend .trend-forecast').get_attribute('aria-pressed')=='false'
  print('Browser fixture: compact thermostat, direct input, 0.1 step, and forecast legend passed')
  b.close()
 sys.exit(0)

import json, threading, http.server, functools
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path.cwd()/'public'
class Quiet(http.server.SimpleHTTPRequestHandler):
 def log_message(self,*args): pass
server=http.server.ThreadingHTTPServer(('127.0.0.1',0),functools.partial(Quiet,directory=str(root)))
threading.Thread(target=server.serve_forever,daemon=True).start()
url=f'http://127.0.0.1:{server.server_port}/app.html'
inventory={'cache_at':1700000000,'homes':[{'id':'1','name':'Fixture home','zones':[{'id':'tado_gen1:1:2','name':'Fixture room','type':'HEATING','temperature':20,'temperature_at':'2020-01-01T00:00:00Z','target_temperature':21,'humidity':45,'humidity_at':'2020-01-01T00:00:00Z','connectivity':'ONLINE','power':'ON','heating_demand':0,'control_enabled':False}], 'devices':[{'serial':'TEST1','type':'VA02','online':True},{'serial':'BRIDGE1','type':'IB01','online':True}]}]}
inventory['homes'].append({'id':'2','name':'Empty fixture home','zones':[],'devices':[]})
event={'id':'1','observed_at':1700000000,'home_id':'1','entity_scope':'zone','entity_id':'tado_gen1:1:2','origin':'external_provider','confidence':'observed','action':'setting_observed','outcome':'observed','actor_id':None,'api_key_id':None,'ip_address':None,'evidence':'provider_setting_transition','before':{'target':20},'after':{'target':21},'command_id':None}
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
 for size,role in [({'width':1280,'height':900},'admin'),({'width':390,'height':844},'operator'),({'width':1280,'height':900},'viewer')]:
  page=browser.new_page(viewport=size)
  errors=[]; requests=[]; mode=['user']; signed=[True]; hidden=[]; accounts=[{'id':'1','name':'Fixture account','connected':True,'homes':[{'id':'1','name':'Fixture home'},{'id':'2','name':'Empty fixture home'}]}]
  page.on('pageerror',lambda e: errors.append(str(e)))
  def route(r):
   from urllib.parse import urlsplit,parse_qs
   q=urlsplit(r.request.url); path=q.path; params=parse_qs(q.query); requests.append((path,params)); status=200
   if path.endswith('/session'):
    if r.request.method=='DELETE': signed[0]=False
    data={'status':'connected'}
   elif path.endswith('/user/profile'): data={'id':'1','email':'fixture@example.test','role':role,'enabled':True,'passkeys_available':False}
   elif path.endswith('/user/passkeys'): data=[]
   elif path.endswith('/admin/users'): data=[{'id':'1','email':'fixture@example.test','role':role,'enabled':True}]
   elif path.endswith('/zones'): data=[]
   elif path.endswith('/preferences'):
    if r.request.method=='PUT': mode[0]=r.request.post_data_json['interface_mode']
    data={'interface_mode':mode[0],'role':role}
   elif path.endswith('/user/homes'):
    if r.request.method=='PUT':
     body=r.request.post_data_json
     if 'home_id' in body:
      if body['visible']: hidden[:]=[h for h in hidden if h!=body['home_id']]
      elif body['home_id'] not in hidden: hidden.append(body['home_id'])
     else: hidden[:]=body['hidden_homes']
    data={'hidden_homes':hidden,'providers':accounts}
   elif path.endswith('/providers'):
    if r.request.method=='POST':
     accounts.append({'id':'2','name':r.request.post_data_json['name'],'connected':False}); data={'id':'2'}
    else: data=accounts
   elif path.endswith('/inventory'): data=inventory
   elif path.endswith('/tado/status'): data={'connected':True,'quota_used':1,'quota_limit':100,'minimum_refresh_interval':60,'cache_at':1700000000,'allow_force_discovery':False}
   elif path.endswith('/audit'):
    if role=='viewer': status=403; data={}
    else: data={'events':[dict(event,id='2' if 'cursor' in params else '1')],'next_cursor':None if 'cursor' in params else '1'}
   else: data={}
   r.fulfill(status=status,json={'data':data})
  page.route('**/api/v1/**',route)
  page.goto(url); page.wait_for_function('pageHomes.length===2');expect(page.locator('#inventory, #zone-overview')).to_have_count(0)
  assert page.evaluate("pageHomes.some(h=>h.name==='Empty fixture home')")
  mobile=size['width']<500
  if role!='admin':
   mode[0]='advanced';page.reload();page.wait_for_function('pageHomes.length===2');expect(page.locator('#inventory, #zone-overview')).to_have_count(0)
   if mobile:page.locator('#mobile-menu').click()
   expect(page.locator('#interface-mode')).to_be_hidden();expect(page.locator('[data-page=providers]')).to_be_hidden();expect(page.locator('[data-page=audit]')).to_be_hidden()
   page.locator('#account-open').click();expect(page.locator('#account-dialog')).to_be_visible();expect(page.locator('#account-admin')).to_be_hidden();expect(page.locator('#account-password')).to_be_visible();expect(page.locator('#account-home-options').get_by_label('Fixture home',exact=True)).to_be_checked()
   page.locator('#account-home-options').get_by_label('Fixture home',exact=True).uncheck();expect(page.locator('#account-message')).to_have_text('Home visibility saved');assert hidden==['1']
   page.locator('#account-home-options').get_by_label('Fixture home',exact=True).check();expect(page.locator('#account-message')).to_have_text('Home visibility saved');assert hidden==[]
   page.locator('#account-close').click();page.wait_for_function('pageHomes.length===2');page.evaluate("openEntity('zone',pageHomes[0],pageHomes[0].zones[0])");expect(page.locator('[data-detail=configuration]')).to_be_hidden();expect(page.locator('[data-detail=graphs]')).to_be_visible();page.locator('#entity-close').click()
   if mobile:page.locator('#mobile-menu').click()
   page.locator('#disconnect').click();expect(page.locator('#auth-form')).to_be_visible();assert not errors,errors
   print(f'Browser fixture: {role} protected user mode {size["width"]}x{size["height"]} passed');page.close();continue
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click()
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=providers]').click()
  page.locator('#provider-cards .provider-card-heading').first.click()
  expect(page.locator('#provider-cards .provider-homes')).to_be_visible()
  page.locator('#provider-cards').get_by_label('Fixture home',exact=True).uncheck()
  expect(page.locator('#provider-feedback')).to_have_text('Saved'); assert hidden==['1']
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=dashboard]').click()
  expect(page.locator('#inventory, #zone-overview')).to_have_count(0);page.wait_for_function("homePreferences.includes('1')")
  page.reload(); expect(page.locator('#inventory, #zone-overview')).to_have_count(0);page.wait_for_function("homePreferences.includes('1')")
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=providers]').click()
  page.locator('#provider-cards .provider-card-heading').first.click()
  expect(page.locator('#provider-cards').get_by_label('Fixture home',exact=True)).not_to_be_checked()
  page.locator('#provider-cards').get_by_label('Fixture home',exact=True).check()
  expect(page.locator('#provider-feedback')).to_have_text('Saved'); assert hidden==[]
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=dashboard]').click()
  page.wait_for_function('pageHomes.length===2');expect(page.locator('#inventory, #zone-overview')).to_have_count(0)
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click()
  assert page.evaluate("(()=>{const t=heatingTile(pageHomes[0].zones[0]);return t.querySelector('.temp').textContent==='20.0°'&&t.querySelector('.tile-indicator').textContent.includes('45%')})()")
  expect(page.locator('[data-page=audit]')).to_be_hidden()
  expect(page.get_by_text('Cached discovery:',exact=False)).to_have_count(0)
  page.wait_for_function('pageHomes.length===2');page.evaluate("openEntity('zone',pageHomes[0],pageHomes[0].zones[0])"); expect(page.locator('[data-detail=audit]')).to_be_hidden(); page.locator('#entity-close').click()
  mobile=size['width']<500
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click(); expect(page.locator('#interface-mode')).to_have_attribute('aria-label','User mode')
  if role=='viewer':
   expect(page.locator('[data-page=audit]')).to_be_hidden(); page.wait_for_function('pageHomes.length===2');page.evaluate("openEntity('zone',pageHomes[0],pageHomes[0].zones[0])"); expect(page.locator('[data-detail=audit]')).to_be_hidden(); page.locator('#entity-close').click()
  else:
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=audit]').click(); expect(page.locator('#audit-events')).to_contain_text('External provider'); expect(page.locator('#audit-events')).to_contain_text('Actor unknown'); expect(page.locator('#audit-events details')).not_to_have_attribute('open',''); page.locator('#audit-events summary').click(); expect(page.locator('#audit-events pre')).to_be_visible(); page.locator('#audit-events summary').click(); expect(page.locator('#audit-events pre')).to_be_hidden(); page.locator('#audit-more').click(); expect(page.locator('#audit-events article')).to_have_count(2)
   page.locator('#audit-origin').select_option('external_provider'); expect(page.locator('#audit-events article')).to_have_count(1); assert any(q.get('origin')==['external_provider'] for p,q in requests if p.endswith('/audit'))
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=dashboard]').click(); page.wait_for_function('pageHomes.length===2');page.evaluate("openEntity('zone',pageHomes[0],pageHomes[0].zones[0])"); page.locator('[data-detail=audit]').click(); expect(page.locator('#entity-audit-events')).to_contain_text('Target temperature: 20°C → 21°C'); assert any(q.get('scope')==['zone'] and q.get('id')==['tado_gen1:1:2'] for p,q in requests if p.endswith('/audit')); page.locator('#entity-close').click()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=topology]').click(); page.locator('#device-search').fill('BRIDGE1');page.locator('#device-list .device-card').click(); page.locator('[data-detail=audit]').click(); page.locator('#entity-audit-events summary').click(); expect(page.locator('#entity-audit-events')).to_contain_text('not proof of device initiation'); assert any(q.get('scope')==['device'] and q.get('id')==['BRIDGE1'] for p,q in requests if p.endswith('/audit')); page.locator('#entity-close').click()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=providers]').click(); expect(page.locator('#provider-cards .provider-card')).to_be_visible() if role=='admin' else expect(page.locator('#provider-admin')).to_be_hidden()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('#theme').click()
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#disconnect').click(); expect(page.locator('#auth-form')).to_be_visible(); expect(page.locator('#audit-events article')).to_have_count(0)
  assert not errors,errors
  print(f'Browser fixture: {role} {size["width"]}x{size["height"]} passed')
  page.close()
 browser.close()
server.shutdown()
