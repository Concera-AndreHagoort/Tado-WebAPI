"""Exercise the real notification UI with isolated health snapshots, not live providers."""
from browser_fixture import application_html
from pathlib import Path
import os
from playwright.sync_api import sync_playwright,expect
root=Path(__file__).resolve().parents[2]/'public'
output=Path(os.environ.get('SCREENSHOT_DIR','/tmp/cg053-notifications'));output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN','/usr/bin/chromium'),headless=True,args=['--no-sandbox'])
    for theme,width in [('dark',1280),('light',1280),('dark',390)]:
        page=browser.new_page(viewport={'width':width,'height':1000});errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.set_content(application_html(root));page.add_style_tag(content=(root/'style.css').read_text())
        page.evaluate("window.fetch=async()=>({ok:false,status:401,json:async()=>({title:'fixture'})});window.setInterval=()=>0;")
        page.add_script_tag(content=(root/'app.js').read_text())
        page.evaluate('''theme=>{document.documentElement.dataset.theme=theme;userRole='admin';sessionActive=true;advanced=true;authUI(true);applyMode();window.fixtureProviders=[{id:'2',name:'Homey Energy Dongle',connection_type:'local',connected:true,enabled:true,health:{status:'refresh_failed',reason:'WebSocket connected but no data frames for 90 seconds'}},{id:'3',name:'Paused provider',connected:true,enabled:false,health:{status:'refresh_failed',reason:'Do not display'}}];homeProviders=fixtureProviders;request=async(path)=>({data:path==='/api/v1/user/homes'?{providers:fixtureProviders,hidden_homes:[]}:[]});renderProviderWarning();showPage('dashboard');loadInventory=async()=>true;}''',theme)
        header=page.locator('#notification-open');tab=page.locator('#notification-tab-icon');panel=page.locator('#notifications');rows=panel.locator('.notification-card');severity=panel.locator('#notification-severity')
        expect(header).to_be_visible();expect(header.locator('svg')).to_have_attribute('data-severity','warning');expect(tab.locator('svg')).to_have_attribute('data-severity','warning');expect(page.locator('#dashboard')).not_to_contain_text('WebSocket connected');expect(page.locator('#provider-warning, #inventory-sync, #sync-message')).to_have_count(0)
        header.click();expect(panel).to_be_visible();expect(page.locator('[data-page=notifications]')).to_have_attribute('aria-current','page');expect(rows).to_have_count(1);expect(rows.first).to_contain_text('WebSocket connected but no data frames for 90 seconds')
        page.evaluate("renderProviderWarning();renderProviderWarning();setNotification('message','info','system','Refresh complete','Information');setNotification('example-error','error','system','Example error','Failure');")
        expect(rows).to_have_count(3);expect(header.locator('svg')).to_have_attribute('data-severity','error');expect(tab.locator('svg')).to_have_attribute('data-severity','error')
        page.evaluate("setNotification('rooms-unavailable','error','system','Rooms unavailable','Fixture');setNotification('inventory-unavailable','error','system','Inventory unavailable','Fixture')")
        expect(header.locator('svg')).to_have_attribute('data-severity','critical');expect(tab.locator('svg')).to_have_attribute('data-severity','critical');expect(rows.first).to_contain_text('Climate data unavailable')
        severity.select_option('warning');expect(rows).to_have_count(1);expect(header.locator('svg')).to_have_attribute('data-severity','critical');severity.select_option('');panel.locator('#notification-source').select_option('provider');expect(rows).to_have_count(1);panel.locator('#notification-source').select_option('')
        page.evaluate("resolveNotification('rooms-unavailable');resolveNotification('inventory-unavailable');resolveNotification('example-error');fixtureProviders[0].health={status:'operational'};renderProviderWarning();")
        expect(header.locator('svg')).to_have_attribute('data-severity','info');expect(rows).to_have_count(1);rows.first.get_by_role('button',name='Mark as read').click();expect(header).to_be_hidden();expect(tab).to_be_hidden();expect(panel).to_contain_text('No active notifications.');panel.locator('#notification-status').select_option('resolved');expect(rows).to_have_count(6);expect(panel).to_contain_text('Homey Energy Dongle');panel.locator('#notification-status').select_option('active')
        # Recovery is based on a later successful snapshot. Missing health is not proof of recovery.
        page.evaluate("fixtureProviders[0].health={status:'refresh_failed',reason:'WebSocket connected but no data frames for 90 seconds'};renderProviderWarning();delete fixtureProviders[0].health;renderProviderWarning();")
        expect(rows).to_have_count(1);page.evaluate("fixtureProviders[0].health={status:'refresh_failed',reason:'WebSocket connected but no data frames for 90 seconds'};renderProviderWarning();")
        if width<500:page.locator('#mobile-menu').click()
        page.locator('[data-page=dashboard]').click();expect(header).to_be_visible();header.click();expect(panel).to_be_visible()
        page.screenshot(path=str(output/f'{theme}-{width}.png'),full_page=True)
        # Device popup: scoped issues and explicitly related provider alerts.
        page.evaluate("""()=>{topologyAllowed=()=>false;const now=Math.floor(Date.now()/1000);window.devA={serial:'same',provider_account_id:'2',local_provider:'homey_p1',device_type:'Homey P1',name:'Device A',fresh:false,online:false,metrics:[{id:'p',component_key:'power',name:'Power',latest_value:428,quantity:'power',unit:'W',observed_at:now-900,max_age_seconds:300}]};window.devB={...devA,provider_account_id:'9',name:'Device B',metrics:structuredClone(devA.metrics)};deviceLocals=[devA,devB];refreshDeviceNotifications();setNotification('other-system','critical','system','Unrelated system','Not device-specific');openDevicePopup(devA);} """)
        popup=page.locator('#entity-dialog');expect(popup.get_by_role('button',name='Notifications')).to_be_visible();reading=popup.locator('.device-primary-item.measurement-stale strong').first;expect(reading).to_contain_text('428 W');expect(reading).to_have_attribute('title',__import__('re').compile('Last known.*freshness limit'));expect(popup.locator('.device-primary-item').first).not_to_contain_text('min ago');assert reading.evaluate("e=>getComputedStyle(e).color!==getComputedStyle(e.parentElement.querySelector('small')).color")
        popup.get_by_role('button',name='Notifications').click();dp=popup.locator('#entity-notifications');expect(dp).to_be_visible();expect(dp.locator('.notification-card')).to_have_count(2);expect(dp.locator('details.notification-measurements')).to_have_count(1);expect(dp.locator('details.notification-measurements li')).not_to_be_visible();dp.locator('details.notification-measurements summary').click();expect(dp.locator('details.notification-measurements li')).to_have_text('Power');expect(dp).to_contain_text('Device A');expect(dp).to_contain_text('Homey Energy Dongle');expect(dp).not_to_contain_text('Device B');expect(dp).not_to_contain_text('Unrelated system');expect(popup.locator('#performance')).to_be_hidden()
        # Main view groups the provider and offline device, retains the measurement details,
        # and allows the warning to be found independently through the severity filter.
        popup.get_by_role('button',name='Close popup').click()
        group=panel.locator('.notification-group').filter(has=page.locator('.notification-group-title',has_text='Homey Energy Dongle'))
        expect(group).to_have_count(1);expect(group.locator('.notification-card')).to_have_count(2)
        card=group.locator('.notification-card').filter(has_text='Device A');expect(card.locator('details summary')).to_have_text('Outdated measurements (1)')
        expect(card.locator('details li')).not_to_be_visible();card.locator('details summary').click();expect(card.locator('details li')).to_be_visible()
        severity.select_option('warning');expect(panel.locator('.notification-card').filter(has_text='Device A')).to_have_count(1);expect(panel.locator('.notification-card').filter(has_text='Device A').locator('details summary')).to_have_text('Outdated measurements (1)');severity.select_option('')
        card.get_by_role('button',name='View device').click();expect(popup.locator('#entity-title')).to_have_text('Device A');popup.get_by_role('button',name='Notifications').click();expect(dp).not_to_contain_text('Device B')
        page.evaluate("devA.fresh=true;devA.online=true;devA.metrics[0].observed_at=Math.floor(Date.now()/1000);fixtureProviders[0].health={status:'operational'};renderProviderWarning();refreshDeviceNotifications()")
        expect(dp).to_contain_text('No pending notifications');expect(popup.locator('#device-notification-tab-icon')).to_be_hidden();popup.get_by_role('button',name='Close popup').click();page.evaluate("resolveNotification('other-system');devB.fresh=true;devB.online=true;devB.metrics[0].observed_at=Math.floor(Date.now()/1000);refreshDeviceNotifications();fixtureProviders[0].health={status:'refresh_failed',reason:'WebSocket connected but no data frames for 90 seconds'};renderProviderWarning()")
        # Viewer must be able to reach notifications without exposing admin pages/actions.
        page.evaluate("userRole='viewer';advanced=false;applyMode();showPage('dashboard')");header.click();expect(panel).to_be_visible();expect(panel.get_by_role('button',name='View provider')).to_have_count(0);expect(page.locator('[data-page=providers]')).to_be_hidden()
        page.evaluate("showPage('dashboard');resetAuth()")
        expect(header).to_be_hidden();expect(panel).to_be_hidden();assert page.locator('#notification-list').inner_text()=='';assert page.evaluate('notificationRecords.size')==0
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1');assert not errors,errors
        print(theme,width,'notifications, matching severity icons, recovery, filters, mobile and session isolation passed',flush=True);page.close()
    browser.close()
