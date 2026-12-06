"""Browser fixture: admin channel registration/assignment and room projection. No live DB."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
import os
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg524-browser'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
 for role,width,theme in [('admin',1280,'dark'),('admin',390,'light'),('operator',1280,'dark')]:
  page=browser.new_page(viewport={'width':width,'height':1000},color_scheme=theme);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  html=application_html(root)
  page.set_content(html);page.add_style_tag(content=(root/'style.css').read_text())
  page.evaluate('''({role,theme})=>{
   document.documentElement.dataset.theme=theme;window.fixtureSigned=false;window.fixtureRequests=[];
   const now=Math.floor(Date.now()/1000),zone={id:'tado_gen1:1:2',name:'Kitchen',type:'HEATING',temperature:20,target_temperature:20,power:'ON',connectivity:'ONLINE',control_enabled:true};
   const homes=[{id:'1',name:'Test home',cache_at:now,zones:[zone],devices:[]}];
   const channels=[{id:'1',provider:'shelly',device_key:'shelly-test',component_key:'temperature:100',name:'Kitchen floor',quantity:'temperature',unit:'°C',latest_value:21.4,observed_at:now,received_at:now,priority:100,max_age_seconds:300,zone_id:null,measurement_role:null}];
   const quantities={temperature:{unit:'°C'},humidity:{unit:'%'},power:{unit:'W'}},roles={room_temperature:'temperature',floor_temperature:'temperature',water_supply_temperature:'temperature',water_return_temperature:'temperature',room_humidity:'humidity',electrical_power:'power'};
   window.fetch=async(path,opt={})=>{const method=opt.method||'GET',body=opt.body?JSON.parse(opt.body):null;fixtureRequests.push({path,method,body});let status=200,data={};
    if(path==='/api/v1/auth/options')data={passkeys_available:false};
    else if(path==='/api/v1/auth/password'){fixtureSigned=true;data={status:'connected'};}
    else if(path==='/api/v1/session'){if(!fixtureSigned)status=401;data={status:'connected'};}
    else if(path==='/api/v1/user/profile')data={id:'1',email:'admin@example.test',role,enabled:true,passkeys_available:false};
    else if(path==='/api/v1/user/preferences')data={interface_mode:'advanced',role};
    else if(path==='/api/v1/user/homes')data={hidden_homes:[],providers:[]};
    else if(path==='/api/v1/inventory')data={homes,cache_at:now};
    else if(path==='/api/v1/measurement-channels'&&method==='GET')data={channels,quantities,roles};
    else if(path==='/api/v1/measurement-channels'&&method==='POST'){channels.push({id:'2',...body,unit:'°C',latest_value:null,observed_at:null,priority:100,max_age_seconds:300,zone_id:null,measurement_role:null});data=channels.at(-1);}
    else if(path==='/api/v1/measurement-channels/1/assignment'&&method==='PUT'){Object.assign(channels[0],body);data=channels[0];zone.measurements=body.zone_id?{floor_temperature:{value:21.4,unit:'°C',selected_source:'channel:1',sources:[{source_id:'channel:1',name:'Kitchen floor'}]}}:{};}
    else if(path==='/api/v1/providers/hap/status')data=[];
    return {ok:status<400,status,json:async()=>status===200?{data}:{title:'Authentication required'}};};
  }''',{'role':role,'theme':theme})
  page.add_script_tag(content=(root/'app.js').read_text())
  assert page.locator('html').get_attribute('data-theme')==theme
  page.locator('#login-email').fill('admin@example.test');page.locator('#login-password').fill('example-password-long');page.locator('#password-connect').click()
  page.wait_for_function('pageHomes.length===1');expect(page.locator('#inventory, #zone-overview')).to_have_count(0)
  if role=='admin':
   if width<500:page.locator('#mobile-menu').click()
   page.locator('[data-page=topology]').click();page.locator('#measurement-open').click()
   expect(page.locator('.measurement-card')).to_have_count(1)
   card=page.locator('.measurement-card').first
   card.get_by_label('Room',exact=True).select_option('tado_gen1:1:2');card.get_by_label('Measurement function').select_option('floor_temperature');card.get_by_label('Priority (lower first)').fill('10');card.get_by_label('Maximum age (seconds)').fill('120');card.get_by_role('button',name='Save assignment').click()
   expect(page.locator('#measurement-message')).to_have_text('Assignment saved');expect(card.get_by_label('Measurement function')).to_have_value('floor_temperature')
   assert page.evaluate("fixtureRequests.some(r=>r.path.endsWith('/assignment')&&r.body.priority===10&&r.body.max_age_seconds===120)")
   page.locator('#measurement-dialog summary').click();page.locator('#measurement-device').fill('shelly-test');page.locator('#measurement-component').fill('temperature:101');page.locator('#measurement-name').fill('Return probe');page.locator('#measurement-quantity').select_option('temperature');page.locator('#measurement-register button').click();expect(page.locator('.measurement-card')).to_have_count(2)
   page.locator('#measurement-dialog summary').click();assert page.locator('#measurement-dialog').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
   page.locator('#measurement-dialog').screenshot(path=str(output/f'measurements-{theme}-{width}.png'))
   page.locator('#measurement-close').click()
   if width<500:page.locator('#mobile-menu').click()
   page.locator('[data-page=dashboard]').click();page.wait_for_function('pageHomes.length===1');page.evaluate("openEntity('zone',pageHomes[0],pageHomes[0].zones[0])");expect(page.locator('#entity-control .room-measurements')).to_contain_text('21.4 °C');expect(page.locator('#entity-control .room-measurements')).to_contain_text('Kitchen floor')
  else:
   expect(page.locator('#measurement-open')).to_be_hidden();expect(page.locator('[data-page=topology]')).to_be_hidden()
  assert not errors,errors
  page.close()
 browser.close()
print('Measurement channel browser fixture passed (desktop dark, mobile light, operator visibility)')
