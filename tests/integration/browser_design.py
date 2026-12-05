"""Render actual app assets with deterministic simulated API data (no hardware writes)."""
from pathlib import Path
import os
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg054-previews'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
 for theme,width,height in [('dark',1280,1200),('light',1280,1200),('dark',390,844)]:
  page=browser.new_page(viewport={'width':width,'height':height});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  page.set_content((root/'app.html').read_text().replace('<link href="/style.css?v=0.5.28-dev" rel="stylesheet"/>','').replace('<script src="/app.js?v=0.5.28-dev">','<script>').replace('<script src="/pwa.js?v=0.5.28-dev" defer></script>',''))
  page.add_style_tag(content=(root/'style.css').read_text())
  page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'mock'})});}")
  page.add_script_tag(content=(root/'app.js').read_text())
  page.evaluate('''(theme) => {
    document.documentElement.dataset.theme=theme;
    advanced=true; userRole='admin'; sessionActive=true;
    const z={id:'tado_gen1:1:2',name:'0 - Woonkamer',temperature:19.6,temperature_at:new Date().toISOString(),target_temperature:21.0,humidity:43,humidity_at:new Date().toISOString(),connectivity:'ONLINE',power:'ON',overlay_type:'TADO_MODE',control_enabled:true,heating_demand:32};const h={id:'1',name:'Fixture home',zones:[z],devices:[]};updatePerformanceEntities([h]);
    const end=Math.floor(Date.now()/1000),start=end-86400;
    const points=Array.from({length:1441},(_,i)=>({at:start+i*60,trend_temperature:19.6+1.0*Math.sin(i/1440*Math.PI*2),trend_target:i<360?19:i<720?21:20,humidity:43+3*Math.sin(i/1440*6.28),trend_demand:i<720?100:32}));points.at(-1).trend_target=21;
    const event=(id,offset,before,after,action='setting_observed',origin='external_provider',outcome='observed')=>({id:String(id),observed_at:end-offset,home_id:'1',entity_scope:'zone',entity_id:z.id,origin,confidence:'observed',action,outcome,actor_id:null,api_key_id:null,ip_address:null,evidence:'provider_setting_transition',before,after,command_id:null});
    const events=[event(1,120,{target:20},{target:21.3},'command_result','gateway_webapp','verified'),event(2,3600,{mode:'schedule'},{mode:'manual'}),event(3,7200,{online:true},{online:false},'device_observed')];
    const report={start,end,lower:.2,upper:.2,points,metrics:{in_range:60480,below:7920,above:3600,coverage_percentage:83.33,inactive_seconds:10000,unclassified_seconds:4400,unknown_seconds:14400},regulation:{mae_c:.18,rmse_c:.25,bias_c:.1,overshoot_c:.3,undershoot_c:.4,iae_c_hours:3.2,ise_c2_hours:1.2,steady_tir_percentage:86,mean_heating_demand_percentage:32,steady_seconds:70000},temperature_forecast:{observation_at:end,baseline_temperature_c:19.6,rate_c_per_hour:.3,hours:[1,2,3,4].map(h=>({hours:h,at:end+h*3600,temperature_c:19.6+h*.3}))}};
    request=async(path,method,body)=>({data:path.startsWith('/api/v1/performance/settings')?{lower:body?.lower??.2,upper:body?.upper??.2,source:'zone'}:path.startsWith('/api/v1/performance?')?structuredClone(report):path.startsWith('/api/v1/audit')?{events,next_cursor:null}:{}});
    openEntity('zone',h,z);
  }''',theme)
  for tab,maximum in [('control',460),('graphs',900),('metrics',680),('configuration',540),('audit',680)]:
   page.locator(f'#entity-tabs [data-detail={tab}]').click()
   if tab=='graphs':page.locator('#trend-forecast-summary .forecast-grid').wait_for()
   if tab=='metrics':page.locator('.performance-gauge').wait_for()
   if tab=='configuration':page.wait_for_function("document.getElementById('tolerance-status').textContent.startsWith('Loaded')")
   if tab=='audit':page.locator('#entity-audit-events .audit-card').first.wait_for()
   dialog=page.locator('#entity-dialog');box=dialog.bounding_box();assert box['width']<=min(maximum,width-16)+1,(tab,box)
   assert page.locator(f'#entity-tabs [data-detail={tab}]').evaluate("e=>getComputedStyle(e).textDecorationLine")=='underline'
   assert dialog.evaluate('e=>e.scrollWidth<=e.clientWidth+1'),(tab,width)
   if width>400:dialog.screenshot(path=str(output/f'{theme}-{tab}.png'))
   if tab=='control':
    assert page.locator('.dial-stats .wave-active').count()==1
   if tab=='graphs':
    demand=page.locator('#trend-legend .trend-trend_demand');assert demand.get_attribute('aria-pressed')=='false';demand.click();assert page.locator('#trend-values .trend-trend_demand strong').inner_text()=='32%'
    if width>400:dialog.screenshot(path=str(output/f'{theme}-heating-demand.png'))
    demand.click();assert page.locator('#trend-values .trend-trend_demand').count()==0
    assert page.locator('#trend-forecast-summary .forecast-grid > div').count()==4
    page.locator('#trend-legend .trend-forecast').click();assert not page.locator('#trend-forecast-summary').is_visible();page.locator('#trend-legend .trend-forecast').click();assert page.locator('#trend-forecast-summary').is_visible()
    page.locator('#trend-full').click();assert dialog.bounding_box()['width']==width;page.locator('#trend-full').click()
   if tab=='metrics':assert page.locator('.gauge-center strong').inner_text()=='84.0%'
   if tab=='configuration':
    page.locator('#performance-lower').fill('0.4');assert '20.6°' in page.locator('#tolerance-visual').inner_text()
    page.locator('#tolerance-scopes [data-scope=home]').click();page.wait_for_function("document.getElementById('tolerance-status').textContent.startsWith('Loaded')");assert page.locator('#tolerance-scope').input_value()=='home'
   if tab=='audit':
    page.locator('#entity-audit-events summary').first.click();assert page.locator('#entity-audit-events pre').first.is_visible();page.locator('#entity-audit-refresh').click();page.locator('#entity-audit-events .audit-card').first.wait_for()
  assert not errors,errors
  print(f'Design fixture passed: {theme} {width}x{height}, all five tabs')
  page.close()
 browser.close()
