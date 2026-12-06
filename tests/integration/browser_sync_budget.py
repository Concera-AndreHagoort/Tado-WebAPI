"""Exercise the actual provider card and editable sync settings, without upstream calls."""
from browser_fixture import application_html
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[2]/'public'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
    for theme in ['light','dark']:
        page=browser.new_page(viewport={'width':1280,'height':1000});errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text());page.evaluate("() => {window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});}");page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;advanced=true;userRole='admin';sessionActive=true;authUI(true);applyMode();const now=Math.floor(Date.now()/1000);window.fixtureAccount={id:'1',name:'Tado Cloud',connected:true,enabled:true,cache_at:now,homes:[],health:{status:'operational'}};window.fixtureStatus={connected:true,enabled:true,quota_used:20,quota_limit:20000,minimum_refresh_interval:60,cache_at:now,health:{status:'operational'}};window.writes=[];request=async path=>({data:path==='/api/v1/user/homes'?{hidden_homes:[],providers:[fixtureAccount]}:path.includes('hap/status')?[]:fixtureStatus});rawRequest=async(path,method,body)=>{writes.push({path,method,body});fixtureStatus.quota_limit=body.daily_request_limit;fixtureStatus.minimum_refresh_interval=body.minimum_refresh_interval;return {data:body}};homeProviders=[fixtureAccount];providerStatuses=new Map([['1',fixtureStatus]]);providerAccount='1';expandedProviders.add('1');showPage('providers');renderProviderCards();}''',theme)
        card=page.locator('.provider-card');expect(card.locator('.budget-ok')).to_have_text('99.9%');expect(card).to_contain_text('Used 20 / 20000');expect(card).to_contain_text('Sync budget left');expect(card).not_to_contain_text('Daily budget used')
        for used,cls,pct in [(18000,'budget-ok','10%'),(18500,'budget-low','7.5%'),(20000,'budget-empty','0%')]:
            page.evaluate('used=>{fixtureStatus.quota_used=used;renderProviderCards()}',used);expect(card.locator('.'+cls)).to_have_text(pct)
        page.evaluate('fixtureStatus.quota_used=20;renderProviderCards()');card.get_by_role('button',name='Manage').click();expect(page.locator('#sync-budget')).to_have_value('20000');page.locator('#sync-budget').fill('15000');page.locator('#sync-interval').fill('120');page.locator('#sync-save').click();expect(page.locator('#sync-settings-status')).to_have_text('Settings saved');expect(page.locator('#sync-budget')).to_have_value('15000');assert page.evaluate('writes.at(-1).body.minimum_refresh_interval')==120;assert not errors,errors
        print('Provider sync budget fixture passed:',theme);page.close()
    browser.close()
