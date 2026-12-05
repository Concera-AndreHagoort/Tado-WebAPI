"""Exercise real browser assets with simulated topology API; no database or provider calls."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
    for width in [1280,390]:
        page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        html=(root/'app.html').read_text().replace('<link href="/style.css?v=0.5.28-dev" rel="stylesheet"/>','').replace('<script src="/app.js?v=0.5.28-dev">','<script>').replace('<script src="/pwa.js?v=0.5.28-dev" defer></script>','')
        page.set_content(html);page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate('''() => {
          window.signed=false;window.fixtureWrites=[];window.fixtureDoc={revision:0,nodes:[],links:[],channels:[{id:'1',name:'Outdoor temperature',quantity:'temperature'}],discovery:[{serial:'SU1',cloud:false,hap:true,temperature:19,humidity:43,fresh:true}]};
          window.fetch=async(path,opt={})=>{let data={},status=200;const method=opt.method||'GET',b=opt.body?JSON.parse(opt.body):{};
            if(path==='/api/v1/auth/options')data={passkeys_available:false};
            else if(path==='/api/v1/auth/password'){signed=true;data={status:'connected'};}
            else if(path==='/api/v1/session'){if(method==='DELETE')signed=false;else if(!signed)status=401;data={status:'connected'};}
            else if(path==='/api/v1/user/preferences')data={role:'admin',interface_mode:'advanced'};
            else if(path==='/api/v1/user/homes')data={hidden_homes:[],providers:[]};
            else if(path==='/api/v1/inventory')data={homes:[],cache_at:0};
            else if(path==='/api/v1/providers/hap/status')data=[];
            else if(path==='/api/v1/topology'&&method==='POST'){
              if(b.revision!==fixtureDoc.revision)throw Error('wrong revision');fixtureWrites.push(b);fixtureDoc.revision++;
              if(b.op==='add')fixtureDoc.nodes.push({id:'n'+fixtureDoc.revision,type:b.type,name:b.name,parent:b.parent,source:null});
              if(b.op==='import')fixtureDoc.nodes.push({id:'n'+fixtureDoc.revision,type:'device',name:'SU1',parent:null,source:'tado-serial:SU1'});
              if(b.op==='edit')Object.assign(fixtureDoc.nodes.find(n=>n.id===b.id),{name:b.name,parent:b.parent});
              if(b.op==='link')fixtureDoc.links.push({id:'l1',...b});data=fixtureDoc;
            }else if(path==='/api/v1/topology')data=fixtureDoc;
            else if(path.startsWith('/api/v1/topology?'))data={sources:{},observations:[]};
            return {ok:status<400,status,json:async()=>status===200?{data}:{title:'Authentication required'}};
          };
        }''')
        page.add_script_tag(content=(root/'app.js').read_text());page.locator('#login-email').fill('admin@example.test');page.locator('#login-password').fill('example-password-long');page.locator('#password-connect').click();expect(page.locator('#inventory')).to_contain_text('No provider homes discovered');
        if width<500:page.locator('#mobile-menu').click()
        page.locator('[data-page=topology]').click();expect(page.locator('#topology-tree')).to_contain_text('No configured entities');expect(page.locator('#topology-discovery')).to_contain_text('SU1 · HAP');
        page.locator('#topology-name').fill('Building');page.locator('#topology-form button[type=submit]').click();expect(page.locator('#topology-tree')).to_contain_text('Building');
        page.locator('#topology-type').select_option('room');page.locator('#topology-name').fill('Kitchen');page.locator('#topology-parent').select_option('n1');page.locator('#topology-form button[type=submit]').click();expect(page.locator('#topology-tree')).to_contain_text('Kitchen');
        page.locator('#topology-kind').select_option('channel');page.locator('#topology-from').select_option('1');page.locator('#topology-to').select_option('n1');page.locator('#topology-role').fill('outside_temperature');page.locator('#topology-link-form button[type=submit]').click();expect(page.locator('#topology-links')).to_contain_text('Outdoor temperature');
        page.locator('#topology-import').click();expect(page.locator('#topology-tree')).to_contain_text('SU1');page.locator('#topology-tree button').filter(has_text='SU1').click();page.locator('#topology-name').fill('Local thermostat');page.locator('#topology-parent').select_option('n2');page.locator('#topology-form button[type=submit]').click();expect(page.locator('#topology-tree')).to_contain_text('Local thermostat');
        assert page.evaluate('fixtureWrites.length')==5;assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1');assert not errors,errors
        if width>500 and os.environ.get('SCREENSHOT_DIR'):page.screenshot(path=os.path.join(os.environ['SCREENSHOT_DIR'],'topology.png'),full_page=True)
        print(f'Topology browser fixture passed ({width}px)');page.close()
    browser.close()
