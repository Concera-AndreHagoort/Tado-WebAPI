"""Exercise real account/device DOM using simulated API responses (not an auth verifier)."""
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
import os
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg523-browser'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
 for role,width,theme in [('admin',1280,'dark'),('operator',390,'light'),('viewer',1280,'dark')]:
  page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  html=(root/'app.html').read_text().replace('<link href="/style.css?v=0.5.28-dev" rel="stylesheet"/>','').replace('<script src="/app.js?v=0.5.28-dev">','<script>').replace('<script src="/pwa.js?v=0.5.28-dev" defer></script>','')
  page.set_content(html);page.add_style_tag(content=(root/'style.css').read_text())
  page.evaluate('''({role,theme})=>{
   document.documentElement.dataset.theme=theme;window.fixtureRole=role;window.fixtureMode='advanced';window.fixtureSigned=false;window.fixtureRequests=[];window.fixtureHidden=[];
   const now=Math.floor(Date.now()/1000),homes=[{id:'1',name:'Test home',cache_at:now,zones:[{id:'tado_gen1:1:2',name:'Living room',type:'HEATING',temperature:20,target_temperature:20,power:'ON',connectivity:'ONLINE',control_enabled:role!=='viewer'}],devices:[{type:'IB01',serial:'IB1',online:true,battery:'NORMAL',battery_powered:false},{type:'BR02',serial:'BR1',online:true,battery:'NORMAL',battery_powered:false},{type:'SU02',serial:'SU1',online:true,battery:'NORMAL',battery_powered:true,cloud_home_bridges:['IB1'],bridge_association:'mismatch',hap_sources:[{bridge_serial:'IB1',fresh:true,observed_at:now},{bridge_serial:'IB2',fresh:true,observed_at:now},{bridge_serial:'IB3',fresh:false,observed_at:now-600}]}]}];
   const users=[{id:'1',email:'admin@example.test',role,enabled:true},{id:'2',email:'operator@example.test',role:'operator',enabled:true}];
   window.fetch=async(path,opt={})=>{const method=opt.method||'GET',body=opt.body?JSON.parse(opt.body):null;fixtureRequests.push({path,method,body});let status=200,data={};
    if(path==='/api/v1/auth/options')data={passkeys_available:false};
    else if(path==='/api/v1/auth/password'){fixtureSigned=true;data={status:'connected'};}
    else if(path==='/api/v1/session'){if(method==='DELETE')fixtureSigned=false;else if(!fixtureSigned)status=401;data={status:'connected'};}
    else if(path==='/api/v1/user/profile')data={...users[0],passkeys_available:false};
    else if(path==='/api/v1/user/passkeys')data=[];
    else if(path==='/api/v1/user/password'){fixtureSigned=false;data={status:'password_changed'};}
    else if(path==='/api/v1/user/preferences'){if(method==='PUT')fixtureMode=body.interface_mode;data={interface_mode:fixtureMode,role};}
    else if(path==='/api/v1/user/homes'){if(method==='PUT')fixtureHidden=body.visible?[]:[body.home_id];data={hidden_homes:fixtureHidden,providers:[]};}
    else if(path==='/api/v1/inventory')data={homes,cache_at:now};
    else if(path==='/api/v1/admin/users'&&method==='GET')data=users;
    else if(path==='/api/v1/admin/users'&&method==='POST'){users.push({id:'3',email:body.email,role:body.role,enabled:true});data=users.at(-1);}
    else if(path==='/api/v1/admin/users/2'&&method==='PUT'){Object.assign(users[1],{role:body.role,enabled:body.enabled});data=users[1];}
    else if(path==='/api/v1/providers/hap/status')data=[];
    return {ok:status<400,status,json:async()=>status===200?{data}:{title:'Authentication required'}};};
  }''',{'role':role,'theme':theme})
  page.add_script_tag(content=(root/'app.js').read_text())
  expect(page.locator('#auth-form')).to_be_visible();expect(page.locator('#passkey-connect')).to_be_hidden()
  if role=='operator':page.locator('#remember-login').uncheck()
  page.locator('#login-email').fill('admin@example.test');page.locator('#login-password').fill('example-password-long');page.locator('#password-connect').click()
  expect(page.locator('#inventory .zone-tile')).to_have_count(1)
  assert page.locator('#login-password').input_value()==''
  assert page.evaluate("fixtureRequests.find(r=>r.path==='/api/v1/auth/password').body.remember")== (role!='operator')
  if width<500:page.locator('#mobile-menu').click()
  if role=='admin':
   expect(page.locator('#interface-mode')).to_be_visible();expect(page.locator('#interface-mode')).to_have_attribute('aria-label','User mode')
   page.locator('[data-page=devices]').click();expect(page.locator('.device-card')).to_have_count(3)
   for serial in ['IB1','BR1']:
    card=page.locator('.device-card').filter(has=page.locator('.device-card-heading').get_by_text(serial,exact=True));expect(card.locator('.device-card-status > span')).to_have_count(1)
   thermostat=page.locator('.device-card').filter(has=page.get_by_text('SU1',exact=True));expect(thermostat).to_contain_text('HAP: 2 bridges');expect(thermostat).not_to_contain_text('Bridge mismatch');thermostat.click();expect(page.locator('#entity-control')).to_contain_text('Recently observed: IB1');expect(page.locator('#entity-control')).to_contain_text('Recently observed: IB2');expect(page.locator('#entity-control')).to_contain_text('Last known: IB3');page.locator('#entity-close').click()
   page.locator('#account-open').click();expect(page.locator('#account-admin')).to_be_visible();expect(page.locator('#account-users .account-user')).to_have_count(2)
   page.locator('#admin-current').fill('example-password-long');page.locator('#new-user-email').fill('viewer@example.test');page.locator('#new-user-password').fill('another-long-password');page.locator('#new-user-role').select_option('viewer');page.locator('#account-create button').click();expect(page.locator('#account-users .account-user')).to_have_count(3);assert page.locator('#admin-current').input_value()==''
   page.locator('#admin-current').fill('example-password-long');target=page.locator('.account-user').filter(has_text='operator@example.test');target.locator('select').select_option('viewer');target.locator('input[type=checkbox]').uncheck();target.get_by_role('button',name='Save changes').click();expect(page.locator('#account-message')).to_have_text('User updated');expect(page.locator('.account-user').filter(has_text='operator@example.test')).to_contain_text('Disabled')
   page.locator('#account-dialog').screenshot(path=str(output/'account-admin-dark.png'));page.locator('#account-close').click();page.locator('#interface-mode').click();expect(page.locator('#interface-mode')).to_have_attribute('aria-label','Advanced mode');expect(page.locator('[data-page=providers]')).to_be_hidden()
   page.locator('#account-open').click();expect(page.locator('#account-admin')).to_be_hidden()
  else:
   expect(page.locator('#interface-mode')).to_be_hidden();expect(page.locator('[data-page=providers]')).to_be_hidden();page.locator('#account-open').click();expect(page.locator('#account-admin')).to_be_hidden()
  expect(page.locator('#account-password')).to_be_visible();expect(page.locator('#passkey-register')).to_be_hidden();expect(page.locator('#account-home-options').get_by_label('Test home')).to_be_checked()
  page.locator('#account-home-options').get_by_label('Test home').uncheck();expect(page.locator('#account-message')).to_have_text('Home visibility saved');assert page.evaluate('fixtureHidden')==['1']
  page.locator('#account-home-options').get_by_label('Test home').check();expect(page.locator('#account-message')).to_have_text('Home visibility saved');assert page.evaluate('fixtureHidden')==[]
  assert page.locator('#account-dialog').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
  page.locator('#account-current').fill('example-password-long');page.locator('#account-new').fill('another-long-password');page.locator('#account-confirm').fill('another-long-password');page.locator('#account-password button').click();expect(page.locator('#auth-form')).to_be_visible();expect(page.locator('#status')).to_contain_text('Password changed')
  assert not errors,errors
  print(f'Account UI fixture passed: {role} {width}px {theme} (mock API)');page.close()
 browser.close()
