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
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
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
  page.goto(url); expect(page.get_by_text('Fixture room',exact=True)).to_be_visible()
  expect(page.get_by_text('Empty fixture home',exact=True).last).to_be_visible()
  mobile=size['width']<500
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click()
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=providers]').click()
  expect(page.locator('#home-settings')).to_be_visible()
  page.get_by_label('Fixture home',exact=True).uncheck()
  expect(page.locator('#home-message')).to_have_text('Saved'); assert hidden==['1']
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=dashboard]').click()
  expect(page.get_by_text('Fixture room',exact=True)).to_have_count(0)
  page.reload(); expect(page.get_by_text('Fixture room',exact=True)).to_have_count(0)
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=providers]').click()
  expect(page.get_by_label('Fixture home',exact=True)).not_to_be_checked()
  page.get_by_label('Fixture home',exact=True).check()
  expect(page.locator('#home-message')).to_have_text('Saved'); assert hidden==[]
  if mobile: page.locator('#mobile-menu').click()
  page.locator('[data-page=dashboard]').click()
  expect(page.get_by_text('Fixture room',exact=True)).to_be_visible()
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click()
  expect(page.locator('#inventory .temp')).to_have_text('20.0°'); expect(page.locator('#inventory .tile-indicator')).to_contain_text('45%')
  expect(page.locator('[data-page=audit]')).to_be_hidden()
  expect(page.get_by_text('Cached discovery:',exact=False)).to_have_count(0)
  page.get_by_text('Fixture room',exact=True).click(); expect(page.locator('[data-detail=audit]')).to_be_hidden(); page.locator('#entity-close').click()
  mobile=size['width']<500
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#interface-mode').click(); expect(page.locator('#interface-mode')).to_have_text('User mode')
  if role=='viewer':
   expect(page.locator('[data-page=audit]')).to_be_hidden(); page.get_by_text('Fixture room',exact=True).click(); expect(page.locator('[data-detail=audit]')).to_be_hidden(); page.locator('#entity-close').click()
  else:
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=audit]').click(); expect(page.locator('#audit-events')).to_contain_text('External provider'); expect(page.locator('#audit-events')).to_contain_text('Actor unknown'); expect(page.locator('#audit-events details')).not_to_have_attribute('open',''); page.locator('#audit-events summary').click(); expect(page.locator('#audit-events pre')).to_be_visible(); page.locator('#audit-events summary').click(); expect(page.locator('#audit-events pre')).to_be_hidden(); page.locator('#audit-more').click(); expect(page.locator('#audit-events article')).to_have_count(2)
   page.locator('#audit-origin').select_option('external_provider'); expect(page.locator('#audit-events article')).to_have_count(1); assert any(q.get('origin')==['external_provider'] for p,q in requests if p.endswith('/audit'))
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=dashboard]').click(); page.get_by_text('Fixture room',exact=True).click(); page.locator('[data-detail=audit]').click(); expect(page.locator('#entity-audit-events')).to_contain_text('Target temperature: 20°C → 21°C'); assert any(q.get('scope')==['zone'] and q.get('id')==['tado_gen1:1:2'] for p,q in requests if p.endswith('/audit')); page.locator('#entity-close').click()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=devices]').click(); page.get_by_text('BRIDGE1',exact=True).click(); page.locator('[data-detail=audit]').click(); page.locator('#entity-audit-events summary').click(); expect(page.locator('#entity-audit-events')).to_contain_text('not proof of device initiation'); assert any(q.get('scope')==['device'] and q.get('id')==['BRIDGE1'] for p,q in requests if p.endswith('/audit')); page.locator('#entity-close').click()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('[data-page=providers]').click(); expect(page.locator('#last-discovery')).to_be_visible() if role=='admin' else expect(page.locator('#provider-admin')).to_be_hidden()
   if mobile: page.locator('#mobile-menu').click()
   page.locator('#theme').click()
  if mobile: page.locator('#mobile-menu').click()
  page.locator('#disconnect').click(); expect(page.locator('#auth-form')).to_be_visible(); expect(page.locator('#audit-events article')).to_have_count(0)
  assert not errors,errors
  print(f'Browser fixture: {role} {size["width"]}x{size["height"]} passed')
  page.close()
 browser.close()
server.shutdown()
