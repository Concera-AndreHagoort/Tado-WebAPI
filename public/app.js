const predictionFields=['enabled','demand_enabled','use_prediction','minimum_minutes','minimum_samples','window_minutes','gap_minutes','demand_band','prediction_influence','prediction_horizon'];
'use strict';
const $ = id => document.getElementById(id);
/** Same-origin deployments use distinct URL and preference namespaces. */
function climateBasePath() { return /^\/beta(?:\/|$)/.test(window.location?.pathname || '') ? '/beta' : ''; }
function climateEnvironment() { return climateBasePath() ? 'beta' : 'production'; }
function climateApiPath(path) {
    if (!validApiPath(path)) throw Error('Invalid API path');
    return climateBasePath() + path;
}
const deploymentLabel = $('deployment-label');
if (deploymentLabel) deploymentLabel.textContent = climateEnvironment() === 'beta' ? 'Beta · CoCoS equipment control disabled' : 'Production';
let topologyDoc=null, topologySelected=null, topologyBusy=false, topologySequence=0, topologyEffectiveSequence=0;
let popupDevice=null;
let popupRoom=null,roomList=[],roomListSequence=0,roomActionMessage='',roomConfigEditor=null,roomAdvancedHistory=false;
let popupTopologyExpanded=false;
const popupTopologyClosed=new Set();
let topologyFilter='all',topologyClosed=new Set(),topologyDrag=null,topologyFullWidth=false;
let key = '', generation = 0, sessionActive = false;
let activeAppDialog=null;
let accountProfile=null, accountBusy=false;
let dashboardPreferenceKey=null, dashboardCollapsed=new Set();
let roomDashboardPrefs={hidden:[],order:{}}, roomDashboardDraft=null, roomDashboardMessage='',roomGroupPrefs={};
let deviceTilePrefs={}, devicePreferenceKey=null, deviceCollapsed=new Set(), deviceHomes=[], deviceLocals=[];
let measurementRevision=0, measurementBusy=false;
let providerStatuses = new Map(), pageHomes = [];
const expandedProviders = new Set();
let hapAccounts = new Map(), hapHealth = new Map();
let providerAccount = '', homePreferences = [], homeProviders = [], homeSaving = false, providerSequence = 0, homeLabels = new Map();
let writeRefresh = Promise.resolve(), pendingWrites = 0, inventorySequence = 0;
const notificationRecords=new Map();let notificationRefreshBusy=false,notificationSequence=0;
const notificationLevels={info:1,warning:2,error:3,critical:4};
/** Update authenticated navigation and controls. */
function authUI(connected) { $('tado').hidden = !connected; $('navigation').hidden = !connected; if (!connected) {
    for (const p of ['dashboard', 'providers', 'api', 'audit', 'topology', 'notifications'])
        $(p).hidden = true;
}
else if (['dashboard', 'providers', 'api', 'audit', 'topology', 'notifications'].every(p => $(p).hidden))
    showPage('dashboard'); $('auth-form').hidden = connected; $('disconnect').hidden = !connected; $('account-open').hidden = !connected; $('dashboard-refresh').hidden = !connected; if(!connected)$('notification-open').hidden=true;else renderNotifications(); }
/** Clear in-memory credentials and rendered account data. */
function resetAuth() { roomListSequence++;roomList=[];hapLinkTarget=null;if(activeAppDialog)activeAppDialog(null); dashboardPreferenceKey=null; dashboardCollapsed.clear();roomGroupPrefs={};roomDashboardPrefs={hidden:[],order:{}};roomDashboardDraft=null;roomDashboardMessage='';devicePreferenceKey=null;deviceCollapsed.clear();deviceHomes=[];deviceLocals=[];deviceTilePrefs={};$('device-search').value='';$('device-type-filter').value='all'; clearTopology(); closeMeasurements(); clearAccountDialog(); $('login-password').value=''; providerStatuses.clear(); expandedProviders.clear(); hapAccounts.clear(); hapHealth.clear(); pageHomes=[]; for(const id of ['provider-cards','device-overview']) $(id).replaceChildren(); $('provider-cards').dataset.signature=''; $('audit-home').replaceChildren(new Option('All homes','')); delete $('audit-home').dataset.signature; $('provider-feedback').textContent=''; resetNotifications(); if ($('provider-dialog').open) $('provider-dialog').close(); providerMode='manage'; providerAccount=''; homePreferences=[]; homeProviders=[]; homeSaving=false; providerSequence++; homeLabels.clear(); $('home-options').dataset.signature=''; $('home-options').replaceChildren(); $('provider-account').replaceChildren(); $('provider-name').value=''; $('home-message').textContent=''; $('home-settings').hidden=true; closeEntity(); advanced = false; userRole = ''; generation++; key = ''; sessionActive = false; applyMode(); $('copy').disabled = true; $('tado-data').textContent = ''; $('tado-status').textContent = ''; $('tado-link').hidden = true; $('tado-message').textContent = ''; authUI(false); $('rooms').replaceChildren();$('room-dashboard-actions').replaceChildren(); $('device-list').replaceChildren(); $('audit-events').replaceChildren(); $('audit-more').hidden = true; $('performance-entity').replaceChildren(); $('performance-result').replaceChildren(); $('tolerance-status').textContent = ''; $('performance-lower').value = '0.2'; $('performance-upper').value = '0.2'; clearPerformanceChart(); $('response').textContent = ''; $('response-meta').textContent = ''; $('body').value = ''; }
/** Read and remove API key from the browser URL. */
function urlKey() { const url = new URL(window.location.href); const fragment = new URLSearchParams(url.hash.slice(1)); const present = fragment.has('api_key') || url.searchParams.has('api_key'); if (!present)
    return null; const value = fragment.get('api_key') ?? url.searchParams.get('api_key'); fragment.delete('api_key'); url.searchParams.delete('api_key'); url.hash = fragment.toString(); history.replaceState(null, '', url.pathname + url.search + url.hash); return value; }
/** Validate credentials and load the dashboard. */
async function connect(value) { resetAuth(); key = value.trim(); $('key').value = ''; $('rooms').replaceChildren(); $('device-list').replaceChildren(); $('response').textContent = ''; if (!/^[a-f0-9]{64}$/.test(key)) {
    key = '';
    $('status').textContent = 'Invalid API key format';
    return;
}
    const current = generation;
    try {
        await request('/api/v1/session', 'POST', {remember: $('remember-login').checked});
        if (current !== generation) return;
        key = ''; sessionActive = true;
        await load();
    } catch (error) { if (current === generation) { resetAuth(); $('status').textContent = error.message; } }
}
/** Execute an authenticated API request and collect response metadata. */
async function rawRequest(path, method = 'GET', body) { const requestGeneration = generation; const started = performance.now(); const r = await fetch(climateApiPath(path), { method, mode: 'same-origin', redirect: 'error', referrerPolicy: method.toUpperCase() === 'GET' || method.toUpperCase() === 'HEAD' ? 'no-referrer' : 'strict-origin', cache: 'no-store', credentials: 'same-origin', headers: { ...(key ? { Authorization: 'Bearer ' + key } : {}), 'X-Climate-CSRF': '1', 'Content-Type': 'application/json' }, ...(body ? { body: JSON.stringify(body) } : {}) }); const j = await r.json(); if (!r.ok) {
    if (r.status === 401 && sessionActive && requestGeneration === generation) { resetAuth(); $('status').textContent = 'Session expired; please connect again'; }
    const e = Error(j.title || 'Request failed');
    e.payload = j;
    e.httpStatus = r.status;
    throw e;
} return Object.assign(j, { httpStatus: r.status, elapsed: Math.round(performance.now() - started) }); }
/** Refresh cached application state after every authenticated modifying request. */
async function request(path, method = 'GET', body) {
    const current = generation;
    const modifies = ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method.toUpperCase())
        && path.split('?')[0] !== '/api/v1/session' && sessionActive;
    if (!modifies) return rawRequest(path, method, body);
    pendingWrites++;
    try {
        const result = await rawRequest(path, method, body);
        const refresh = async () => {
            if (current !== generation || !sessionActive) return;
            try {
                await refreshLocalData(path, result.data, body, current);
            } catch (error) {
                if (current === generation) setNotification('save-refresh','error','system','Saved; refresh failed',error.message);
            }
        };
        writeRefresh = writeRefresh.then(refresh, refresh);
        await writeRefresh;
        return result;
    } finally { pendingWrites--; }
}

/** Reload local API data without issuing another provider write or discovery. */
async function refreshLocalData(path, data, body, current) {
    const valid = () => current === generation && sessionActive;
    if (!valid()) return;
    if (path.split('?')[0] === '/api/v1/user/preferences') {
        await readMode(current);
        if (!valid()) return;
        applyMode();
    }
    await tadoStatus();
    if (!valid()) return;
    const zoneCommand = path.match(/^\/api\/v1\/zones\/([^/]+)\/(setpoint|mode)$/);
    const command = path === '/api/v1/control' ? {data, body}
        : zoneCommand ? {data, body: {zone_id: decodeURIComponent(zoneCommand[1])}} : null;
    const updated = await loadInventory(true, command);
    if (!valid()) return;
    if ($('entity-dialog').open) {
        if (detailTab === 'configuration') await loadSavedTolerance();
        else if (['graphs', 'metrics'].includes(detailTab)) await loadSavedTolerance(true);
        else if (detailTab === 'audit') await loadAudit(true);
    }
    if (valid() && !$('audit').hidden) await loadAudit(false);
    if (valid() && updated) {resolveNotification('save-refresh');setNotification('save-updated','info','system','Changes saved','Application data updated successfully.');}
}
/** Create a DOM element using safe text content. */
function node(tag, text, cls) { const e = document.createElement(tag); e.textContent = text; if (cls)
    e.className = cls; return e; }
/** Initialize authenticated application state. */
async function load() { const current = generation; try {
    await readMode(current);
    if (current !== generation) return;
    authUI(true);
    applyMode();
    $('status').textContent = '';
    await tadoStatus();
    await loadInventory();
}
catch (e) {
    if (current !== generation)
        return;
    resetAuth();
    $('status').textContent = e.message;
} }
$('connect').onclick = () => connect($('key').value);
$('disconnect').onclick = async () => { try { await request('/api/v1/session', 'DELETE'); resetAuth(); $('key').value = ''; $('status').textContent = 'Disconnected'; } catch (error) { $('status').textContent = 'Sign out failed: ' + error.message; } };
/** Accept provider-qualified identifiers and percent-encoded path/query values. */
function validApiPath(path) {
    if (!/^\/api\/v1\/[a-zA-Z0-9_/?=&.:%+-]+$/.test(path) || /%(?![0-9a-fA-F]{2})/.test(path)) return false;
    try {
        const segments = path.split('?')[0].split('/').map(decodeURIComponent);
        return !segments.some(segment => segment === '.' || segment === '..' || /[\\/\x00-\x1f]/.test(segment));
    } catch (error) { return false; }
}
$('execute').onclick = async () => { $('copy').disabled = true; const current = generation; try {
    const path = $('custom-path').value || $('endpoint').value;
    if (!validApiPath(path))
        throw Error('Invalid API path');
    const result = await request(path, $('method').value, !$('body-field').hidden && $('body').value ? JSON.parse($('body').value) : undefined);
    if (current === generation) {
        const { httpStatus, elapsed, ...payload } = result;
        renderJson(payload);
        $('response-meta').textContent = 'HTTP ' + httpStatus + ' · ' + elapsed + ' ms';
    }
}
catch (e) {
    if (current === generation) {
        if (e.payload) { renderJson(e.payload); } else { $('response').textContent = e.message; $('copy').disabled = true; }
        $('response-meta').textContent = e.httpStatus ? 'HTTP ' + e.httpStatus : 'Request failed';
    }
} };
/** Refresh provider status without cloud discovery. */
function providerPath(action, account = providerAccount) {
    return '/api/v1/tado/' + (action === 'force' ? 'refresh?force=true&' : action + '?') + 'account_id=' + encodeURIComponent(account || '1');
}
async function tadoStatus() { const current = generation, sequence = ++providerSequence;let healthReceived=false; try {
    const {data:preferences}=await request('/api/v1/user/homes');
    if (current !== generation || sequence !== providerSequence) return;
    homePreferences=preferences.hidden_homes;
    if(Array.isArray(preferences.providers)){healthReceived=true;homeProviders=preferences.providers;resolveNotification('health-unavailable',true);renderProviderWarning();}
    const accounts=homeProviders.filter(a=>userRole==='admin' || a.connected);
    $('provider-admin').hidden=userRole!=='admin';$('provider-add-open').hidden=userRole!=='admin';$('provider-details').hidden=userRole!=='admin';
    const select=$('provider-account');
    if (providerMode!=='add' && !accounts.some(a=>a.id===providerAccount)) providerAccount=accounts[0]?.id || '';
    select.replaceChildren();
    for (const account of accounts) { const option=node('option',account.name + (account.connected?' (connected)':'')); option.value=account.id; select.append(option); }
    select.value=providerAccount;
    renderHomeOptions();
    if (userRole !== 'admin') { providerStatuses.clear(); renderProviderCards(); return; }
    try { const {data}=await request('/api/v1/providers/hap/status'); if(current!==generation||sequence!==providerSequence)return; if(Array.isArray(data)) { hapAccounts=new Map(); hapHealth=new Map(); for(const b of data){const id=String(b.account_id);if(!hapAccounts.has(id))hapAccounts.set(id,[]);hapAccounts.get(id).push(b.id);hapHealth.set(id,b);} } } catch(e) { if(current!==generation||sequence!==providerSequence)return; hapAccounts=new Map(); hapHealth=new Map(); }
    const results=await Promise.all(accounts.map(async account=>{try{if(account.connection_type==='local')return [account.id,{enabled:account.enabled,health:account.health}];return [account.id,(await request(providerPath('status',account.id))).data];}catch(error){return [account.id,{error:error.message}];}}));
    if(current!==generation || sequence!==providerSequence)return;
    providerStatuses=new Map(results); renderProviderCards();
    if (!providerAccount) { $('tado-status').textContent='Add a provider account to begin'; for (const action of ['start','poll','refresh','force','disconnect']) $('tado-'+action).disabled=true; return; }
    const selected=providerAccount;if(homeProviders.find(a=>a.id===selected)?.connection_type==='local')return;
    const d = providerStatuses.get(selected); if(!d || d.error){$('provider-toggle').disabled=true;for(const action of ['start','poll','refresh','force','disconnect'])$('tado-'+action).disabled=true;renderProviderHealth($('provider-diagnostics'),homeProviders.find(a=>a.id===selected)?.health || fallbackProviderHealth(homeProviders.find(a=>a.id===selected),d));$('quota-text').textContent='—';$('quota').value=0;$('interval').textContent='—';$('last-discovery').textContent='—';throw Error(d?.error || 'Status unavailable');}
    if (selected!==providerAccount || sequence!==providerSequence || current!==generation) return;
    const enabled=d.enabled!==false;
    $('provider-toggle').setAttribute('aria-checked',String(enabled)); $('provider-toggle').disabled=false;
    $('tado-start').disabled=!enabled; $('tado-poll').disabled=!enabled; $('tado-disconnect').disabled=false;
    if (current !== generation)
        return;
    $('tado-status').textContent = d.connected ? 'Authorization: Connected' : 'Authorization: Not connected';
    $('quota-text').textContent = d.quota_used + ' / ' + d.quota_limit + ' · '+Math.max(0,d.quota_limit-d.quota_used)+' left';$('sync-reset').textContent='Resets '+new Date((Math.floor(Date.now()/86400000)+1)*86400000).toLocaleString();
    $('quota').max = d.quota_limit || 1;
    $('quota').value = d.quota_used;
    $('interval').textContent = d.minimum_refresh_interval + ' seconds';
    if($('sync-budget').dataset.account!==selected || !$('sync-budget').dataset.dirty){$('sync-budget').value=d.quota_limit;$('sync-interval').value=d.minimum_refresh_interval;$('sync-budget').dataset.account=selected;delete $('sync-budget').dataset.dirty;}
    $('sync-save').disabled=!!d.error;
    $('last-discovery').textContent = d.cache_at ? new Date(d.cache_at * 1000).toLocaleString() : 'Never';
    $('tado-start').hidden = false; $('tado-start').textContent=d.connected?'Reauthorize':'Connect Tado';
    renderProviderHealth($('provider-diagnostics'),d.health || fallbackProviderHealth(homeProviders.find(a=>a.id===selected),d));
    $('tado-poll').hidden = !enabled || !d.authorization_pending;
    if(!enabled) $('tado-link').hidden=true;
    $('tado-refresh').disabled = !enabled || !d.connected || (d.quota_used >= d.quota_limit || d.rate_limited_until>Date.now()/1000);
    $('tado-force').disabled = !enabled || !d.connected || !d.allow_force_discovery || (d.quota_used >= d.quota_limit || d.rate_limited_until>Date.now()/1000);
    $('tado-disconnect').hidden = !d.connected && !d.authorization_pending;
}
catch (e) {
    if (current === generation && sequence === providerSequence) {
        $('tado-status').textContent = e.message;
        if(!healthReceived)setNotification('health-unavailable','warning','system','Provider status unavailable',e.message);
    }
} }
let busy = false, providerMode = 'manage', hapLinkTarget=null;
$('provider-account').onchange=()=>{ if (busy || homeSaving) { $('provider-account').value=providerAccount; return; } providerAccount=$('provider-account').value; renderHomeOptions(); $('home-message').textContent=''; $('tado-link').hidden=true; $('tado-message').textContent=''; $('tado-data').textContent=''; tadoStatus(); };
function closeProvider() { if (!busy && !hapBusy) {hapLinkTarget=null;$('provider-dialog').close();} }
$('provider-close').onclick=closeProvider;
$('provider-dialog').addEventListener('cancel',e=>{e.preventDefault();closeProvider();});
$('provider-dialog').addEventListener('close',()=>{$('hap-pin').value='';$('hap-data').textContent='';providerMode='manage';$('provider-name').value='';$('tado-link').hidden=true;});
function providerForm(mode, account) {
    $('cloud-setup-guide').replaceChildren();
    $('hap-pin').value='';$('hap-cards').replaceChildren();$('hap-measurements').replaceChildren();$('hap-raw').hidden=true;$('hap-data').textContent='';$('hap-message').textContent='';$('hap-panel').open=false;
    providerMode=mode;
    const local=mode==='manage'&&(account?.connection_type==='hap'||hapAccounts.has(String(account?.id)));
    $('provider-type').textContent=local?(account?.connected?'Tado · Cloud + HAP':'Local HAP · Standalone'):'Tado · Cloud API';
    $('provider-cloud-details').hidden=local&&!account?.connected; $('provider-diagnostics').hidden=local&&!account?.connected;
    $('provider-dialog-title').textContent=mode==='add'?'Add provider':'Manage provider';
    $('provider-disconnect-confirm').hidden=true;
    $('provider-name').value=account?.name || '';delete $('sync-budget').dataset.dirty;$('sync-budget').dataset.account='';$('sync-settings-status').textContent='';const sync=providerStatuses.get(String(account?.id??providerAccount));$('sync-budget').value=sync?.quota_limit??'';$('sync-interval').value=sync?.minimum_refresh_interval??'';
    $('provider-toggle').setAttribute('aria-checked',String((providerStatuses.get(account?.id)?.enabled ?? account?.enabled)!==false));
    $('provider-toggle').disabled=mode==='add' || !providerStatuses.has(account?.id) || !!providerStatuses.get(account?.id)?.error;
    $('provider-add').hidden=mode!=='add'; $('provider-save').hidden=mode==='add'; $('provider-existing').hidden=mode==='add';
    $('tado-link').hidden=true; $('tado-message').textContent=''; $('tado-data').textContent='';
    $('provider-choice').hidden=mode!=='add';if(mode==='add')renderLocalProviderChoices(); $('provider-name-form').hidden=mode==='add'; $('provider-cloud-back').hidden=mode!=='add';
    $('hap-add-slot').hidden=mode!=='add'; $('hap-manage-slot').hidden=mode==='add'||!local; $('hap-heading-title').textContent=mode==='add'?'Discovered local devices (HAP)':'Connected Internet Bridge';
    (mode==='add'?$('hap-add-slot'):$('hap-panel')).append($('hap-content'));
    $('hap-discovery').hidden=false; $('hap-pair-form').hidden=true; $('hap-raw').hidden=true;$('hap-measurements').replaceChildren(); hapSelected=null; hapLoadedFor=null;
    if (!$('provider-dialog').open) $('provider-dialog').showModal();
    if(mode==='add')hapDiscover(); else if(local) $('hap-panel').open=true;
}
$('provider-add').onclick=async()=>{
    if (busy || providerMode!=='add') return; busy=true; const current=generation;
    try { const {data}=await request('/api/v1/providers','POST',{name:$('provider-name').value}); if (current!==generation) return; providerAccount=data.id; providerForm('manage',{name:$('provider-name').value}); await tadoStatus(); }
    catch(e) { if(current===generation) $('tado-message').textContent=e.message; return; } finally {busy=false;}
    if(current===generation && !$('tado-start').disabled) await $('tado-start').onclick();
};
$('provider-save').onclick=async()=>{
    if(busy || !providerAccount)return;busy=true;const current=generation;
    try{await request('/api/v1/providers/'+encodeURIComponent(providerAccount),'PUT',{name:$('provider-name').value});if(current===generation){await tadoStatus();$('tado-message').textContent='Name saved';}}
    catch(e){if(current===generation)$('tado-message').textContent=e.message;}finally{busy=false;}
};
async function changeProviderEnabled(id, enabled, popup=false) {
    if(busy || homeSaving || !sessionActive) return;
    busy=true; const current=generation;
    try {
        await request('/api/v1/providers/'+encodeURIComponent(id),'PUT',{enabled});
        if(current!==generation)return;
        await tadoStatus(); if(current!==generation)return;
        const message=enabled?'Provider enabled; monitoring will resume.':'Provider disabled; authorization retained.';
        $(popup?'tado-message':'provider-feedback').textContent=message;
    } catch(e) { if(current===generation) $(popup?'tado-message':'provider-feedback').textContent=e.message; }
    finally {busy=false;}
}
$('provider-toggle').onclick=()=>{if(providerAccount)changeProviderEnabled(providerAccount,$('provider-toggle').getAttribute('aria-checked')!=='true',true);};
for (const action of ['start', 'poll', 'refresh', 'force', 'disconnect'])
    $('tado-' + action).onclick = async (confirmed=false) => { if (busy) return;
        if (action === 'disconnect' && confirmed!==true) { $('provider-disconnect-confirm').hidden=false; $('provider-disconnect-yes').focus(); return; }
        busy = true; $('tado-message').textContent = 'Working…'; $('tado').setAttribute('aria-busy', 'true'); const current = generation; try {
        const j = await request(providerPath(action), 'POST');
        if (current !== generation)
            return;
        const d = j.data;
        if (action === 'start') {
            const url = new URL(d.verification_uri_complete || d.verification_uri);
            if (url.protocol !== 'https:')
                throw Error('Invalid authorization URL');
            $('tado-link').href = url.href;
            $('tado-link').hidden = false;
            $('tado-poll').hidden = false;
            $('provider-dialog-title').textContent='Authorize provider';
            $('tado-link').focus();
            $('tado-message').textContent = 'Authorize using code ' + d.user_code + ' then click Check authorization.';
        }
        else {
            $('tado-message').textContent = d.status || (d.cached ? 'Cached discovery' : 'Live discovery completed');
            if (d.status === 'connected' || action === 'disconnect')
                $('tado-link').hidden = true;
        }
        $('tado-data').textContent = action === 'start' ? '' : JSON.stringify(d, null, 2);
        if (action !== 'start') { await tadoStatus(); if (current!==generation) return; }
        if (action === 'disconnect') { $('provider-disconnect-confirm').hidden=true; if ($('provider-dialog').open) $('provider-dialog').close(); $('provider-feedback').textContent='Provider disconnected'; }
        if (action === 'poll' && d.status === 'connected' && $('provider-dialog').open) { $('provider-dialog').close(); $('provider-feedback').textContent='Provider authorized'; }
    }
    catch (e) {
        if (current === generation) { $('tado-message').textContent = e.message; await tadoStatus(); }
    }
    finally {
        busy = false;
        $('tado').removeAttribute('aria-busy');
    } };
$('provider-disconnect-cancel').onclick=()=>{$('provider-disconnect-confirm').hidden=true;};
$('provider-disconnect-yes').onclick=()=>{if(!$('provider-disconnect-confirm').hidden && $('provider-dialog').open) $('tado-disconnect').onclick(true);};
for (const [method, path] of [['GET', 'status'], ['GET', 'discover'], ['POST', 'start'], ['POST', 'poll'], ['POST', 'refresh'], ['POST', 'refresh?force=true'], ['POST', 'disconnect']]) {
    const o = node('option', method + ' /api/v1/tado/' + path);
    o.value = '/api/v1/tado/' + path;
    o.dataset.method = method;
    $('endpoint').append(o);
}
/** Switch the visible application page. */
function showPage(page) { if ((!advanced && !['dashboard','notifications'].includes(page)) || (page === 'audit' && !canAudit())) page = 'dashboard'; for (const p of ['dashboard', 'providers', 'api', 'audit', 'topology', 'notifications'])
    $(p).hidden = p !== page; for (const b of document.querySelectorAll('[data-page]')) {
    if (b.dataset.page === page)
        b.setAttribute('aria-current', 'page');
    else
        b.removeAttribute('aria-current');
} if(page==='topology'){sizeTopology();} if(page==='notifications')renderNotifications(); }
for (const b of document.querySelectorAll('[data-page]'))
    b.onclick = () => { showPage(b.dataset.page); if (b.dataset.page === 'performance') loadSavedTolerance(true); if (b.dataset.page === 'providers') tadoStatus(); if(b.dataset.page==='notifications')void refreshNotificationHealth(); if (b.dataset.page === 'topology') {renderTopologyPanel();loadTopology();loadInventory();} if (b.dataset.page==='dashboard') loadInventory(); if (b.dataset.page === 'audit' && canAudit()) loadAudit(false); };
/** Restore a non-sensitive display preference, falling back to the OS theme. */
function initializeTheme() {
    let preference;
    try { preference = localStorage.getItem('climate-' + climateEnvironment() + '-theme'); } catch (error) { /* Storage may be disabled. */ }
    document.documentElement.dataset.theme = ['light', 'dark'].includes(preference)
        ? preference : (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
}
initializeTheme();
$('theme').onclick = () => {
    const root = document.documentElement;
    root.dataset.theme = root.dataset.theme === 'light' ? 'dark' : 'light';
    try { localStorage.setItem('climate-' + climateEnvironment() + '-theme', root.dataset.theme); } catch (error) { /* Optional preference. */ }
};
/** Show request body only for applicable methods. */
function updateMethod() { $('body-field').hidden = ['GET', 'DELETE'].includes($('method').value); }
$('endpoint').onchange = () => { $('method').value = $('endpoint').selectedOptions[0].dataset.method || 'GET'; $('custom-path').value = $('endpoint').value; updateMethod(); };
$('method').onchange = updateMethod;
$('endpoint').onchange();
/** Render JSON using text nodes only; never interpret provider data as HTML. */
function renderJson(payload) {
    const output = $('response');
    const json = JSON.stringify(payload, null, 2);
    output.replaceChildren();
    const pattern = /("(?:\\.|[^"\\])*"(?:\s*:)?|\b(?:true|false|null)\b|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/g;
    let offset = 0;
    for (const match of json.matchAll(pattern)) {
        output.append(document.createTextNode(json.slice(offset, match.index)));
        const token = match[0];
        output.append(node('span', token, token.startsWith('"') ? 'json-string' : 'json-value'));
        offset = match.index + token.length;
    }
    output.append(document.createTextNode(json.slice(offset)));
    const lines=Array.from(output.childNodes);let line=node('span','','json-line');const fragment=document.createDocumentFragment();fragment.append(line);
    for(const part of lines){const chunks=part.textContent.split('\n');chunks.forEach((chunk,i)=>{if(i){fragment.append(document.createTextNode('\n'));line=node('span','','json-line');fragment.append(line);}if(chunk)line.append(part.nodeType===1?node('span',chunk,part.className):document.createTextNode(chunk));});}
    output.replaceChildren(fragment);$('copy').disabled = false;
}
$('copy').onclick = async () => { try {
    await navigator.clipboard.writeText($('response').textContent);
    $('response-meta').textContent += ' · Copied';
}
catch (e) {
    $('response-meta').textContent = 'Clipboard unavailable';
} };


/** Determine the operational tile state; OFF takes precedence over demand. */
function zoneTileState(zone) {
    if (zone.connectivity === 'OFFLINE') return 'offline';
    if (zone.connectivity !== 'ONLINE') return 'unknown';
    if (zone.power === 'OFF') return 'off';
    if (zone.power !== 'ON' || zoneDemand(zone) == null) return 'unknown';
    return zoneDemand(zone) > 0 ? 'heating' : 'satisfied';
}

/** Accessible text accompanies every status colour. */
function tileLabel(state) {
    return {offline: '× Offline', unknown: '? Unknown', off: '⏻ Off / frost protection', heating: '↑ Heating', satisfied: '✓ No heating demand'}[state];
}

/** Application-owned modal for input, confirmation and messages. Never use blocking browser dialogs. */
function appDialog(options) {
    if(activeAppDialog)return Promise.resolve(null);
    const dialog=$('app-action-dialog'), form=$('app-action-form'), body=$('app-action-body');
    const previous=document.activeElement, current=generation;
    const kind=options.kind||'info', destructive=kind==='delete'||kind==='error';
    dialog.dataset.kind=kind;dialog.classList.toggle('guided-dialog',!!options.guide||!!options.wide);
    $('app-action-title').textContent=options.title;
    $('app-action-context').textContent='Climate Gateway · '+(options.context||'Notification');
    const emblem=$('app-action-icon');emblem.replaceChildren(icon(options.icon||({delete:'trash',error:'warning',warning:'warning',success:'check',duplicate:'copy',input:'plus',confirm:'unknown',info:'info'})[kind]||'info',''));
    emblem.firstElementChild.setAttribute('aria-hidden','true');
    $('app-action-message').textContent=options.message||'';$('app-action-message').hidden=!options.message;
    body.replaceChildren();let input=null, rooms=null, devices=null,ack=null;const fields={};
    if(options.input){
        const label=node('label',options.input.label);label.htmlFor='app-action-input';
        input=node('input');input.id='app-action-input';input.type='text';input.required=true;input.maxLength=150;input.placeholder=options.input.placeholder||'';input.value=options.input.value||'';input.autocomplete='off';
        body.append(label,input);
    }
    function checkField(text,checked){const label=node('label','','app-action-check'),field=node('input');field.type='checkbox';field.checked=checked;label.append(field,document.createTextNode(text));body.append(label);return field;}
    if(options.fields)for(const f of options.fields){const label=node('label',f.label),field=node(f.type==='textarea'?'textarea':f.type==='select'?'select':'input');field.id='app-field-'+f.key;label.htmlFor=field.id;if(f.type==='select'){for(const choice of f.options||[])field.append(new Option(choice.label,choice.value));}else if(f.type!=='textarea')field.type=f.type||'text';field.value=f.value??'';field.required=!!f.required;field.readOnly=!!f.readOnly;field.maxLength=f.maxLength||4096;field.autocomplete='off';if(f.type==='number'){field.min=String(f.min||1);field.max=String(f.max||65535);}fields[f.key]=field;body.append(label,field);}
    if(options.acknowledgement)ack=checkField(options.acknowledgement,false);
    if(options.copyRooms)rooms=checkField('Include all rooms',true);
    if(options.copyDevices)devices=checkField('Include device assignments',false);
    if(rooms&&devices)rooms.onchange=()=>{devices.disabled=!rooms.checked;if(!rooms.checked)devices.checked=false;};
    if(options.detail){const detail=node('div','','app-action-detail');detail.append(node('strong',options.detail.title),node('small',options.detail.path));body.append(detail);}
    if(options.content)body.append(options.content);
    if(options.note)body.append(node('p',options.note,'muted app-action-note'));
    if(options.guide){const fieldsPanel=node('div','','provider-guide-fields');fieldsPanel.append(...body.childNodes);const split=node('div','','provider-guide-split');split.append(fieldsPanel,providerGuide(options.guide));body.append(split);}
    body.hidden=!body.childElementCount;
    const cancel=$('app-action-cancel'), submit=$('app-action-submit');
    cancel.hidden=options.cancel===false;cancel.replaceChildren(icon('close',''),node('span','Cancel'));cancel.firstElementChild.setAttribute('aria-hidden','true');submit.classList.toggle('app-action-danger',destructive);submit.replaceChildren(icon(options.actionIcon||(kind==='delete'?'trash':kind==='duplicate'?'copy':kind==='input'?'plus':'check'),''),node('span',options.action||'OK'));
    submit.firstElementChild.setAttribute('aria-hidden','true');
    function validate(){submit.disabled=(!!input&&!input.value.trim())||(!!ack&&!ack.checked)||Object.values(fields).some(f=>f.required&&!f.value.trim());if(input)input.setCustomValidity(input.value.trim()?'':'Enter a name.');}
    if(input)input.oninput=validate;if(ack)ack.onchange=validate;for(const f of Object.values(fields))f.oninput=validate;validate();
    return new Promise(resolve=>{
        let settled=false;
        const finish=value=>{
            if(settled)return;settled=true;activeAppDialog=null;
            if(dialog.open)dialog.close();form.onsubmit=null;cancel.onclick=null;$('app-action-close').onclick=null;dialog.oncancel=null;dialog.onclose=null;body.replaceChildren();
            if(previous?.isConnected&&current===generation)previous.focus({preventScroll:true});
            resolve(current===generation?value:null);
        };
        activeAppDialog=finish;
        form.onsubmit=e=>{e.preventDefault();validate();if(submit.disabled||!form.reportValidity())return;finish({name:input?.value.trim(),rooms:!!rooms?.checked,devices:!!devices?.checked,acknowledged:!!ack?.checked,fields:Object.fromEntries(Object.entries(fields).map(([k,f])=>[k,f.value]))});};
        cancel.onclick=$('app-action-close').onclick=()=>finish(null);
        dialog.oncancel=e=>{e.preventDefault();finish(null);};
        dialog.onclose=()=>{if(!dialog.open)finish(null);};
        try{dialog.showModal();(input||Object.values(fields)[0]||(cancel.hidden?submit:cancel)).focus();}catch(e){finish(null);}
    });
}
function appMessage(title,message,kind='info',context='Notification'){return appDialog({title,message,kind,context,cancel:false});}

/** Inline save feedback stays visible in the form, without blocking the user. */
function createSaveFeedback(){
    const element=node('div','','save-feedback'),message=node('div'),heading=node('strong'),detail=node('small');
    element.setAttribute('role','status');element.setAttribute('aria-live','polite');element.setAttribute('aria-atomic','true');message.append(heading,detail);
    let timer;
    return {element,show(kind,title,description=''){
        clearTimeout(timer);element.dataset.state=kind;element.replaceChildren();
        if(kind!=='idle'){const symbol=icon(({success:'check',warning:'warning',error:'warning',pending:'refresh'})[kind]||'info','');symbol.setAttribute('aria-hidden','true');element.append(symbol);}
        heading.textContent=title;detail.textContent=description;detail.hidden=!description;element.append(message);
        if(kind==='success')timer=setTimeout(()=>{if(element.isConnected)element.dataset.state='saved';},4000);
    }};
}


/** Create a local SVG icon without external assets or HTML injection. */
function icon(name, label) {
    const paths = {
        monitor:'M3 4h18v13H3Z M12 17v4 M7 21h10',
        gauge:'M4 19a9 9 0 1 1 16 0Z M12 13l4-4 M7 15h.01 M17 15h.01',
        chevron:'M6 9l6 6 6-6',
        plus:'M12 5v14 M5 12h14',
        check:'M5 12l4 4L19 6',
        close:'M6 6l12 12 M18 6 6 18',
        link:'M10 13l4-4 M8 16l-1 1a4 4 0 0 1-6-6l5-5a4 4 0 0 1 6 0 M16 8l1-1a4 4 0 0 1 6 6l-5 5a4 4 0 0 1-6 0',
        move:'M12 2v20 M2 12h20 M9 5l3-3 3 3 M9 19l3 3 3-3 M5 9l-3 3 3 3 M19 9l3 3-3 3',
        trash:'M3 6h18 M9 6V3h6v3 M6 6l1 15h10l1-15 M10 10v7 M14 10v7',
        grip:'M9 5h.01 M15 5h.01 M9 12h.01 M15 12h.01 M9 19h.01 M15 19h.01',
        radiator:'M4 6h16v13H4Z M8 6v13 M12 6v13 M16 6v13 M2 10h2 M20 10h2 M6 19v2 M18 19v2',
        thermostat:'M3 5h18v14H3Z M7 12h3 M8.5 10.5v3 M15 12h3',
        receiver:'M4 5h16v14H4Z M8 9h.01 M12 9h.01 M16 9h.01 M8 15h8',
        door:'M4 21h16 M6 21V3h12v18 M14 12h1',
        inbox:'M3 4h18l2 11v5H1v-5l2-11 M1 15h7l2 3h4l2-3h7',
        house:'M3 10 12 3l9 7v11h-7v-7h-4v7H3Z',
        cloud:'M6 18a5 5 0 0 1-1-10 7 7 0 0 1 13-1 5.5 5.5 0 0 1 0 11Z',
        battery:'M2 7h18v10H2Z M22 10v4 M5 10h12v4H5Z',
        'battery-low':'M2 7h18v10H2Z M22 10v4 M5 10h3v4H5Z',
        router:'M3 14h18v6H3Z M7 17h.01 M11 17h.01 M6 14V5 M18 14V5',
        refresh:'M20 7a9 9 0 1 0 1 9 M20 2v5h-5',
        user:'M12 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8 M4 21v-3a8 8 0 0 1 16 0v3',
        sun:'M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10 M12 2v2 M12 20v2 M2 12h2 M20 12h2 M5 5l2 2 M17 17l2 2 M19 5l-2 2 M7 17l-2 2',
        logout:'M10 3H3v18h7 M9 12h13 M17 7l5 5-5 5',
        terminal:'M3 5h18v14H3Z M7 9l3 3-3 3 M13 15h4',
        code:'M8 6l-6 6 6 6 M16 6l6 6-6 6 M14 4l-4 16',
        play:'M6 3l15 9-15 9Z',
        copy:'M8 8h13v13H8Z M16 8V3H3v13h5',
        flame: 'M12 22c-5 0-8-3-8-7 0-4 3-7 5-9 0 3 2 4 3 4 2-3 2-6 1-8 5 4 7 8 7 13 0 4-3 7-8 7Z',
        thermometer: 'M9 14V5a3 3 0 0 1 6 0v9a5 5 0 1 1-6 0Z M12 8v9',
        snowflake: 'M12 2v20 M3 7l18 10 M3 17L21 7 M9 4l3 3 3-3 M9 20l3-3 3 3',
        'wifi-off': 'M2 2l20 20 M3 9a15 15 0 0 1 4-3 M11 5a15 15 0 0 1 10 4 M6 13a10 10 0 0 1 4-2 M14 11l4 2 M9 17a5 5 0 0 1 6 0 M12 21h.01',
        wifi: 'M3 9a15 15 0 0 1 18 0 M6 13a10 10 0 0 1 12 0 M9 17a5 5 0 0 1 6 0 M12 21h.01',
        droplet: 'M12 2C9 7 5 11 5 15a7 7 0 0 0 14 0c0-4-4-8-7-13Z',
        target: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10 M12 12h.01',
        settings: 'M4 6h16 M4 12h16 M4 18h16 M8 4v4 M16 10v4 M10 16v4',
        chart: 'M3 3v18h18 M6 15l5-5 4 3 6-7',
        layers: 'M12 3 2 9l10 6 10-6-10-6 M2 13l10 6 10-6 M2 17l10 6 10-6',
        warning: 'M12 3 2 21h20Z M12 9v5 M12 17h.01',
        error:'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M8 8l8 8 M16 8l-8 8',
        critical:'M8 2h8l6 6v8l-6 6H8l-6-6V8Z M12 7v7 M12 17h.01',
        info:'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M12 11v6 M12 7h.01',
        unknown: 'M9 8a3 3 0 1 1 5 2c-2 1-2 2-2 4 M12 19h.01'
    };
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('class', 'status-icon');
    svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', label);
    const path = document.createElementNS(svg.namespaceURI, 'path');
    path.setAttribute('d', paths[name] ?? paths.unknown);
    svg.append(path); return svg;
}
/** Display the approved three-wave demand indicator, without inferring delivered heat. */
function demandLevel(value) {
    return typeof value !== 'number' || !Number.isFinite(value) || value < 0 || value > 100 ? null : value === 0 ? 0 : value <= 33 ? 1 : value <= 66 ? 2 : 3;
}
function zoneDemand(zone) {
    if(zone.room_control)return zone.demand_valid&&demandLevel(zone.power_demand)!==null?zone.power_demand:null;
    return zone.connectivity === 'ONLINE' && zone.provider_enabled !== false && !zone.data_stale && demandLevel(zone.heating_demand) !== null ? zone.heating_demand : null;
}
function demandIcon(value) {
    const level=demandLevel(value), svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 42 30'); svg.setAttribute('class','status-icon demand-waves');
    svg.setAttribute('role','img'); svg.setAttribute('aria-label',level===null?'Heating demand unavailable':`${['No','Low','Medium','High'][level]} heating demand: ${value}%`);
    for(let i=0;i<3;i++) {
        const path=document.createElementNS(svg.namespaceURI,'path');
        path.setAttribute('d',`M${9+i*12} 26 q-5 -5 0 -11 t0 -11`);
        path.setAttribute('class',level!==null&&i<level?'wave-active':'wave-inactive'); svg.append(path);
    }
    return svg;
}
function statusIcon(state, zone) {
    if(state==='heating' && zoneDemand(zone)!==null) return demandIcon(zoneDemand(zone));
    if(state==='unknown'&&zone.connectivity==='ONLINE'&&Number.isFinite(zone.temperature))return icon('thermometer','Temperature available; heating demand unavailable');
    return icon({heating:'flame', satisfied:'thermometer', off:'snowflake', offline:'wifi-off', unknown:'unknown'}[state], tileLabel(state));
}
function formatValue(value, unit) {
    return typeof value === 'number' && Number.isFinite(value) ? (unit === '%' ? value.toFixed(0) : value.toFixed(1)) + unit : '—';
}
/** Keep last reported sensor values independent of timestamp and connectivity. */
function reading(zone, field, unit) {
    return formatValue(zone[field], unit);
}

/** Shared heating tile for physical rooms and provider heating zones. */
function roomCorrectionMark(room){
    const offset=room.temperature_correction;
    if(!Number.isFinite(offset)||offset===0||!Number.isFinite(room.temperature)||!Number.isFinite(room.uncorrected_temperature))return null;
    const mark=node('span','±','room-temperature-correction');
    mark.title='Original: '+formatValue(room.uncorrected_temperature,' °C')+' · Correction: '+(offset>0?'+':'')+offset.toFixed(1)+' °C';
    mark.setAttribute('aria-label',mark.title);return mark;
}
function roomDemandStrategyLabel(strategy){return ({devices:'Use demand from devices',calculated:'Use calculated demand',highest:'Use highest demand',average:'Use average demand',lowest:'Use lowest demand'})[strategy]||'Use calculated demand';}
function heatingTile(zone) {
    const state = zoneTileState(zone);
    const card = node('article', '', 'room zone-tile zone-' + state);
    const heading = node('div', '', 'tile-heading');
    heading.append(node('h3', zone.name), statusIcon(state, zone));
    if(zone.room_control&&zone.enabled===false)heading.append(node('small','Disabled','room-disabled-label'));
    const temperatureRow=node('div','','zone-temperature-row');
    const demand=zoneDemand(zone);
    temperatureRow.append(sensorReading(zone, 'temperature', '°', 'temp'),node('span',formatValue(demand,'%'),'zone-demand-value'+(demand>0?' active':'')));
    card.append(heading, temperatureRow);
    const sourceLabel=zone.measurement_source_label||(zone.temperature_source==='hap'||zone.humidity_source==='hap'?'Local HAP measurements':zone.temperature!=null||zone.humidity!=null?'Tado Cloud measurements':'');
    card.append(node('small',sourceLabel,'muted zone-measurement-source'));
    const bottom = node('div', '', 'tile-bottom');
    const target=node('span',zone.power==='OFF'?'OFF':formatValue(zone.target_temperature,'°'),'zone-setpoint');
    if(zone.room_control&&zone.target_temperature==null&&Number.isFinite(zone.manual_target)&&zone.power!=='OFF'){target.textContent=formatValue(zone.manual_target,'°')+(zone.mode==='MANUAL'||zone.mode==='TIMER'?'':' (manual preset)');target.title='Configured manual setpoint; effective setpoint unavailable';target.classList.add('last-known-reading');}
    bottom.append(target);
    const humidity = node('span', '', 'tile-indicator');
    humidity.append(icon('droplet', 'Humidity'), sensorReading(zone, 'humidity', '%'));
    bottom.append(humidity);
    card.append(bottom,node('div','','zone-status-bar'));
    return card;
}
/** Make measurement age and unavailable connectivity explicit without hiding values. */
function sensorReading(zone, field, unit, cls = '') {
    const element = node(cls === 'temp' ? 'div' : 'span', (cls === 'room-reading' ? 'Room: ' : '') + reading(zone, field, unit), cls);
    const stamp = Date.parse(zone[field + '_at']);
    const time = Number.isFinite(stamp) ? new Date(stamp).toLocaleString() : 'Unknown';
    if(zone.room_control){element.title='Room measurement · '+time;if(zone[field]==null)element.classList.add('last-known-reading');if(field==='temperature'){const mark=roomCorrectionMark(zone);if(mark){element.append(mark);element.title+=' · '+mark.title;}}return element;}
    const local=zone[field + '_source']==='hap';
    const freshLocal=local&&Number.isFinite(stamp)&&stamp<=Date.now()&&Date.now()-stamp<=300000&&!zone[field+'_retained'];
    element.title = 'Measurement: ' + time + ' · Source: ' + (local?'Local HAP':'Tado Cloud') + ' · Cloud connection: ' + (zone.connectivity ?? 'Unknown');
    if (zone[field + '_retained']) element.title += ' · Last known value (not supplied in latest response)';
    if (!freshLocal&&(zone.connectivity !== 'ONLINE' || zone[field + '_retained'] || zone.data_stale || local)) element.classList.add('last-known-reading');
    return element;
}
/** Editable thermostat dial; only provider verification confirms a physical write. */
function renderThermostat(panel, zone) {
    const state = zoneTileState(zone);
    const dial = node('div', '', 'thermostat-dial');
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 260 210'); svg.setAttribute('aria-hidden', 'true');
    const target = zone.target_temperature;
    let activePath;
    for (const active of [false, true]) {
        const path = document.createElementNS(svg.namespaceURI, 'path');
        path.setAttribute('d', 'M48 176 A104 104 0 1 1 212 176');
        path.setAttribute('class', active ? 'dial-active' : 'dial-track');
        if (active) { activePath=path; path.setAttribute('pathLength', '100'); }
        svg.append(path);
    }
    const center = node('div', '', 'dial-center');
    const targetDisplay=node('strong', '');
    const targetRow=node('div','','dial-target-row');
    center.append(node('span', 'Target temperature'), targetRow, sensorReading(zone, 'temperature', '°C', 'dial-room-reading'), node('span','Room temperature'));
    targetRow.append(targetDisplay);
    dial.append(svg, center); panel.append(dial);
    const controls = node('div', '', 'dial-controls');
    const modes = node('div', '', 'control-options dial-modes');
    const overrides = node('div', '', 'control-options dial-overrides');
    const timer = node('div', '', 'dial-controls dial-timer');
    const status = node('p', '', 'dial-note');
    const room=zone.room_control===true,min=room?zone.comfort_minimum:5,max=room?zone.maximum_setpoint:25;
    const enabled = zone.control_enabled && (room||zone.connectivity === 'ONLINE');
    let mode = room?(zone.mode==='TIMER'?'manual':zone.mode.toLowerCase()):(zone.power === 'OFF' ? 'off' : zone.overlay_type ? 'manual' : 'schedule');
    let override = room?(zone.mode==='TIMER'?'timer':'permanent'):(zone.overlay_type === 'MANUAL' ? 'permanent' : zone.overlay_type === 'TIMER' ? 'timer' : 'schedule');
    let hasTemperature = Number.isFinite(target);
    let temperature = hasTemperature ? Math.max(min, Math.min(max, Math.round(target*10)/10)) : (room?zone.manual_target:20);
    let minutes = Number.isFinite(zone.overlay_duration_seconds) && zone.overlay_duration_seconds > 0 ? Math.max(15, Math.min(1440, Math.round(zone.overlay_duration_seconds / 900) * 15)) : 120, pending = null, busy = false, typing = false;
    const buttons = [];
    const make = (parent, label, action) => {
        const button = node('button', label);
        button.type='button';button.disabled = !enabled;
        button.onclick = action;
        parent.append(button); buttons.push(button); return button;
    };
    const modeButtons = ['schedule','manual','off'].map(v => make(modes, v === 'off' ? 'OFF' : v[0].toUpperCase()+v.slice(1), () => {mode=v; if(v==='manual')hasTemperature=true; change();}));
    const minus = make(controls, '−', () => {mode='manual'; hasTemperature=true; temperature=Math.max(min,(Math.round(temperature*10)-1)/10); change();});
    const targetInput = node('input', '', 'target-temperature-input');
    targetInput.type='number'; targetInput.setAttribute('form','standalone-room-control'); targetInput.min=String(min); targetInput.max=String(max); targetInput.step='0.1';
    targetInput.setAttribute('aria-label','Target temperature in degrees Celsius');
    targetRow.append(targetInput);
    const degree=node('span','°','dial-degree'); targetRow.append(degree);
    const pencil=node('button','✎','dial-pencil'); pencil.type='button'; pencil.setAttribute('aria-label','Edit target temperature'); targetRow.append(pencil);
    pencil.onclick=()=>{if(!targetInput.disabled){targetInput.focus();targetInput.select();}};
    const editHint=node('button','✎ Edit target temperature','dial-edit-hint');
    editHint.type='button'; editHint.onclick=()=>{if(!targetInput.disabled){targetInput.focus();targetInput.select();}};
    const plus = make(controls, '+', () => {mode='manual'; hasTemperature=true; temperature=Math.min(max,(Math.round(temperature*10)+1)/10); change();});
    const overrideValues=room?['timer','permanent']:['schedule','timer','permanent'];
    const overrideButtons = overrideValues.map(v => make(overrides, ({schedule:'Until next schedule',timer:'Timer',permanent:'Permanent'})[v], () => {override=v; change();}));
    const timeLabel = node('strong', '');
    make(timer,'−',()=>{minutes=Math.max(15,minutes-15);change();}); timer.append(timeLabel);
    make(timer,'+',()=>{minutes=Math.min(1440,minutes+15);change();});
    function draw() {
        targetInput.value=hasTemperature?temperature.toFixed(1):'';
        targetInput.placeholder='—';
        targetInput.disabled=!enabled||busy||mode==='off';
        const unavailable=!room&&zone.connectivity!=='ONLINE';
        const showValue=mode!=='off'&&!unavailable&&(enabled||typeof target==='number');
        targetDisplay.hidden=showValue; targetInput.hidden=!showValue; degree.hidden=!showValue; pencil.hidden=!showValue||!enabled; pencil.disabled=busy; editHint.hidden=!showValue||!enabled; editHint.disabled=busy; controls.hidden=mode==='off'||unavailable;
        targetDisplay.textContent=unavailable?'—':mode==='off'?'OFF':'—';
        activePath.setAttribute('visibility',showValue&&hasTemperature?'visible':'hidden');
        activePath.setAttribute('stroke-dasharray',Math.max(0,Math.min(100,(temperature-5)/20*100))+' 100');
        modeButtons.forEach((b,i)=>b.setAttribute('aria-pressed',String(['schedule','manual','off'][i]===mode)));
        overrideButtons.forEach((b,i)=>b.setAttribute('aria-pressed',String(overrideValues[i]===override)));
        overrides.hidden=mode!=='manual'; timer.hidden=mode!=='manual'||override!=='timer';
        timeLabel.textContent=Math.floor(minutes/60)+'h '+minutes%60+'m';
        buttons.forEach(b=>b.disabled=!enabled||busy);if(room&&!zone.schedule_available)modeButtons[0].disabled=true;if(room&&zone.manual_sync_only){modeButtons[0].disabled=true;modeButtons[2].disabled=true;overrideButtons[overrideValues.indexOf('timer')].disabled=true;} minus.disabled=plus.disabled=!enabled||busy||mode==='off';
    }
    function pendingState(value){if(value)panel.dataset.editPending='true';else delete panel.dataset.editPending;panel.roomControlStateChanged?.();}
    targetInput.onfocus=()=>{
        if (enabled && !busy) pendingState(true);
    };
    targetInput.oninput=()=>{
        clearTimeout(pending);
        typing=true;
        pendingState(true);
        const draft=targetInput.valueAsNumber;
        if(Number.isFinite(draft)&&draft>=min&&draft<=max){activePath.setAttribute('visibility','visible');activePath.setAttribute('stroke-dasharray',(draft-5)/20*100+' 100');}
        status.textContent='Enter a temperature and press Enter or leave the field';
    };
    function cancelTemperature(message) {
        typing=false; draw();
        if (pending !== null) { change(); return; }
        status.textContent=message;
        pendingState(false);
        delete panel.dataset.snapshot;
    }
    function commitTemperature() {
        if (!enabled || busy || mode==='off') return;
        if (!typing) { if (pending===null) pendingState(false); return; }
        typing=false;
        const value=targetInput.valueAsNumber;
        if (!Number.isFinite(value) || value<min || value>max || Math.abs(value*10-Math.round(value*10))>1e-8) {
            cancelTemperature('Enter a temperature from '+min+' to '+max+'°C in 0.1°C steps');
            return;
        }
        mode='manual'; if(room&&zone.manual_sync_only)override='permanent'; hasTemperature=true; temperature=Math.round(value*10)/10; change();
    }
    targetInput.onblur=commitTemperature;
    targetInput.onkeydown=event=>{
        if (event.key==='Enter') {event.preventDefault(); targetInput.blur();}
        if (event.key==='Escape') {event.preventDefault(); event.stopPropagation(); cancelTemperature('Ready'); targetInput.blur();}
    };
    function change() {
        pendingState(true);
        draw(); clearTimeout(pending); status.textContent='Pending…';
        pending=setTimeout(async()=>{
            pending=null;
            if (!panel.isConnected || !panel.contains(dial) || !sessionActive || busy || (room&&popupRoom?.id!==zone.id)) return;
            busy=true; draw(); status.textContent='Synchronizing…';
            try {
                if(room){
                    const body={revision:zone.revision,mode,...(mode==='manual'?{temperature,override,minutes}:{})};
                    const {data}=await rawRequest('/api/v1/rooms/'+encodeURIComponent(zone.id)+'/mode','PUT',body);
                    if(!panel.isConnected||!panel.contains(dial)||popupRoom?.id!==zone.id)return;
                    zone.revision=data.revision;roomActionMessage=roomSyncMessage(data.sync);panel.roomControlConfirmed?.(data);
                    pendingState(false);busy=false;
                    await loadRoomList(true);if(panel.contains(dial)){status.textContent=roomActionMessage;draw();}return;
                }
                const {data}=await request('/api/v1/control','PUT',{zone_id:zone.id,mode,temperature,override,minutes});
                if (!panel.contains(dial)) return; // refreshed from the authoritative inventory
                status.textContent=data.status==='verified'?'Confirmed — refresh pending':'Unconfirmed — reopen room to check';
                if(data.status!=='verified') {buttons.forEach(b=>b.disabled=true);targetInput.disabled=true;panel.dataset.controlLocked='true';return;}
                delete panel.dataset.snapshot;
                busy=false; draw();
            } catch(e) {if(room){roomActionMessage=e.message+' — setpoint not confirmed';busy=false;if(panel.contains(dial)){pendingState(false);delete panel.dataset.controlLocked;await loadRoomList(true);if(panel.contains(dial)){draw();status.textContent=roomActionMessage;}}}else{status.textContent=e.message+' — reopen room to check';buttons.forEach(b=>b.disabled=true);targetInput.disabled=true;if(panel.contains(dial))panel.dataset.controlLocked='true';}}
            finally { if (panel.contains(dial)) pendingState(false); }
        },1000);
    }
    panel.prepend(modes); panel.append(editHint,controls,overrides,timer,status);
    status.textContent=room?(roomActionMessage||(!zone.enabled?'Room demand disabled · setpoint can still be changed':(!(zone.thermostat_sync_enabled??zone.physical_control_enabled)?'Local room control · physical synchronization disabled':roomSyncMessage(zone.sync)))):(enabled?'Ready':'Read-only · Control not enabled or zone offline'); draw();
    const stats = node('div', '', 'dial-stats');
    for (const [name, label, value] of [['droplet','Humidity',reading(zone,'humidity','%')], ['demand','Demand',formatValue(zoneDemand(zone),'%')], [state === 'offline' ? 'wifi-off' : state === 'unknown' ? 'unknown' : 'wifi','Connection',zone.connectivity ?? 'Unknown']]) {
        const item = node('div'); item.append(name==='demand'?demandIcon(zoneDemand(zone)):icon(name,label), (label === 'Humidity' ? sensorReading(zone,'humidity','%','sensor-stat') : node('strong',value)), node('small',label)); stats.append(item);
    }
    panel.append(stats);
}

/** Load tenant inventory from the local cache; never trigger cloud discovery. */
async function loadInventory(refreshPopup = false, command = null) {
    const current = generation, sequence = ++inventorySequence;
    if(!$('dashboard').hidden||!$('notifications').hidden||popupRoom)void loadRoomList();
    try {
        const [{data},{data:preferences}] = await Promise.all([request('/api/v1/inventory'),request('/api/v1/user/homes')]);
        if (current !== generation || sequence !== inventorySequence) return false;
        resolveNotification('inventory-unavailable');
        const activeHomes=data.homes.filter(h=>h.provider_enabled!==false && !preferences.hidden_homes.includes(h.id));
        const activeAt=activeHomes.length?Math.min(...activeHomes.map(h=>h.cache_at||0)):0;
        if(activeHomes.length&&(!activeAt||Date.now()/1000-activeAt>180)){
            setNotification('inventory-age','warning','system','Provider inventory may be outdated',activeAt?'Last provider synchronization: '+new Date(activeAt*1000).toLocaleString():'No provider data received yet');
        }else resolveNotification('inventory-age');
        homePreferences=preferences.hidden_homes;
        homeLabels=new Map(data.homes.map(h=>[h.id,h.name]));
        if(Array.isArray(preferences.providers)){homeProviders=preferences.providers;resolveNotification('health-unavailable',true);renderProviderWarning();}
        renderHomeOptions();
        pageHomes=data.homes;deviceTilePrefs=data.device_tile_preferences||{}; renderProviderCards(); updateAuditHomes();
        const visibleHomes=data.homes.filter(h=>!homePreferences.includes(h.id));
        if(popupDevice&&$('entity-dialog').open&&detailTab==='control'){const d=(data.local_devices||[]).find(x=>x.serial===popupDevice.serial);if(d&&$('entity-control').dataset.snapshot!==JSON.stringify(d))renderEntityControl('device',d);}
        updatePerformanceEntities(visibleHomes);
        deviceHomes=visibleHomes;deviceLocals=data.local_devices||[];refreshDeviceNotifications();if(!topologyDrag&&!document.activeElement?.closest('#device-list'))renderDeviceGroups();
        refreshOpenEntity(visibleHomes, refreshPopup, command);
        return true;
    } catch (error) {
        if (current === generation && sequence === inventorySequence) { setNotification('inventory-unavailable','error','system','Inventory unavailable',error.message+' · Displayed data may be outdated.'); }
        return false;
    }
}

/** Technical source diagnostics belong in the shared device Overview. */
function renderLocalSourceDetails(device){
    const sources=node('details'),summary=node('summary','Reporting bridges');sources.append(summary);
    for(const source of device.hap_sources||[]){
        const status=source.fresh?'Recent observation':source.missing?'Not present in this snapshot':'Last known / unavailable';
        const label=source.provider_name||source.bridge_name||source.bridge_serial||source.bridge_id||'HAP';
        sources.append(node('p',label+' · '+status+(source.observed_at?' · '+new Date(source.observed_at*1000).toLocaleString():'')));
    }
    return sources;
}

/** Visibility is global per home, including homes shared by multiple accounts. */
function renderHomeOptions() {
    const container=$('home-options');
    const account=homeProviders.find(a=>a.id===providerAccount && a.connected);
    $('home-settings').hidden=!account;
    const homes=account?.homes || [];
    const signature=JSON.stringify([providerAccount,homeSaving,homes.map(h=>[h.id,h.name,homePreferences.includes(h.id)])]);
    if (container.dataset.signature===signature) return;
    container.dataset.signature=signature; container.replaceChildren();
    for (const home of homes) {
        const label=node('label',''); const input=document.createElement('input');
        input.type='checkbox'; input.checked=!homePreferences.includes(home.id); input.disabled=homeSaving;
        input.onchange=()=>saveHomeVisibility(home.id,input.checked);
        label.append(input,document.createTextNode(' '+home.name)); container.append(label);
    }
    if(account && !homes.length) container.append(node('p','No homes discovered yet.','muted'));
}
async function saveHomeVisibility(id, visible) {
    if (homeSaving) return;
    const current=generation;
    homeSaving=true; providerSequence++; inventorySequence++; renderHomeOptions(); $('home-message').textContent='Saving…';
    try {
        const {data}=await request('/api/v1/user/homes','PUT',{home_id:id,visible});
        if(current!==generation) return;
        homePreferences=data.hidden_homes;
        $('home-message').textContent='Saved';
    } catch(e) { if(current===generation) $('home-message').textContent=e.message; }
    finally { if(current===generation) {homeSaving=false; renderHomeOptions();} }
}

/** Render provider-reported connectivity, without inventing historical uptime. */
/** Dashboard collapse is a presentation preference, scoped to this browser, environment and user. */
function loadDashboardPreference(userId) {
    const storageKey = userId == null || String(userId)==='' ? null : 'climate-'+climateEnvironment()+'-dashboard-collapsed-v1-'+String(userId);
    if(storageKey===dashboardPreferenceKey)return;
    dashboardPreferenceKey=storageKey;
    dashboardCollapsed=new Set();roomGroupPrefs={};roomDashboardPrefs={hidden:[],order:{}};roomDashboardDraft=null;roomDashboardMessage='';
    if(!storageKey)return;
    try {
        const saved=JSON.parse(localStorage.getItem(storageKey)||'[]');
        if(Array.isArray(saved))dashboardCollapsed=new Set(saved.filter(id=>typeof id==='string'));
        const groups=JSON.parse(localStorage.getItem(storageKey+'-room-settings-groups')||'{}');if(groups&&typeof groups==='object'&&!Array.isArray(groups))roomGroupPrefs=groups;
        const prefs=JSON.parse(localStorage.getItem(storageKey+'-rooms')||'{}');
        if(prefs&&Array.isArray(prefs.hidden))roomDashboardPrefs.hidden=prefs.hidden.filter(id=>typeof id==='string');
        if(prefs?.order&&typeof prefs.order==='object'&&!Array.isArray(prefs.order))for(const [id,ids] of Object.entries(prefs.order)){if(id.startsWith('room-floor:')&&Array.isArray(ids))roomDashboardPrefs.order[id]=[...new Set(ids.filter(x=>typeof x==='string'))];}
    } catch(error) { /* Optional preference: keep all groups expanded. */ }
}
function dashboardHomeHeading(home,grid,unit='zone',forceExpanded=false) {
    const id=String(home.id);
    grid.id='dashboard-group-'+encodeURIComponent(id);
    const heading=node('div','','page-home-heading dashboard-home-heading');
    const title=node('h3');
    const button=node('button','','dashboard-group-toggle');button.type='button';
    button.setAttribute('aria-controls',grid.id);
    const arrow=icon('chevron','');arrow.classList.add('dashboard-group-chevron');arrow.setAttribute('aria-hidden','true');
    const house=icon('house','');house.setAttribute('aria-hidden','true');
    button.append(arrow,house,node('span',home.name,'dashboard-group-name'));if(home.floorClimate){for(const [f,glyph,unit] of [['temperature','thermometer','°C'],['humidity','droplet','%']]){const v=home.floorClimate[f];const stat=node('span','','floor-climate-value');stat.append(icon(glyph,''),node('span',formatValue(v.value,unit)));stat.title='Floor average · '+v.count+' valid room measurements';button.append(stat);}}button.append(node('small',home.zones.length+' '+unit+(home.zones.length===1?'':'s')));
    const update=()=>{const collapsed=!forceExpanded&&dashboardCollapsed.has(id);grid.hidden=collapsed;button.setAttribute('aria-expanded',String(!collapsed));};
    button.disabled=forceExpanded;
    button.onclick=()=>{
        if(forceExpanded)return;
        if(dashboardCollapsed.has(id))dashboardCollapsed.delete(id);else dashboardCollapsed.add(id);
        update();
        try{if(dashboardPreferenceKey)localStorage.setItem(dashboardPreferenceKey,JSON.stringify([...dashboardCollapsed]));}catch(error){/* Keep in-memory preference if storage is unavailable. */}
    };
    update();title.append(button);heading.append(title);return heading;
}
/** Main-page presentation uses local inventory and account status only. */
function pageHomeHeading(name,count) {
    const heading=node('div','','page-home-heading'); heading.append(icon('house','Home'),node('h3',name),node('small',count)); return heading;
}
function overviewItem(label,value,glyph,state='normal') {
    const item=node('div','','overview-item state-'+state); item.append(icon(glyph,label),node('strong',String(value)),node('small',label));return item;
}
function batteryPowered(d) {if(typeof d.battery_powered==='boolean')return d.battery_powered;const type=d.type||d.device_type||'';if(/^(IB|BR|WR)/.test(type))return false;return ['SU02','SU02B','RU02','VA02','ST01','SRT01'].includes(type)||['NORMAL','LOW','CRITICAL','VERY_LOW','OK','FULL'].includes(String(d.battery||'').toUpperCase());}
function lowBattery(d) {return batteryPowered(d) && typeof d.battery==='string' && ['LOW','CRITICAL','VERY_LOW'].includes(d.battery.toUpperCase());}
function updateAuditHomes(){
    const select=$('audit-home'),old=select.value,homes=pageHomes.filter(h=>!homePreferences.includes(h.id));
    const signature=JSON.stringify(homes.map(h=>[h.id,h.name]));if(select.dataset.signature===signature)return;select.dataset.signature=signature;
    select.replaceChildren(new Option('All homes',''),...homes.map(h=>new Option(h.name,h.id)));select.value=homes.some(h=>h.id===old)?old:'';
}
function providerHealthLabel(status) { return ({operational:'✓ Operational',disconnected:'Disconnected',budget_exhausted:'Budget exhausted',rate_limited:'Rate limited',authorization_failed:'Authorization failed',refresh_failed:'Refresh failed',incomplete_inventory:'Incomplete discovery',disabled:'Provider disabled',stale:'Data outdated',monitoring_paused:'Monitoring paused',unknown:'Status unavailable'})[status] || 'Status unavailable'; }
function fallbackProviderHealth(account,status) {
    if(account?.enabled===false || status?.enabled===false)return {status:'disabled',reason:'Provider paused. Authorization is retained.'};
    if (!account?.connected && !status?.connected) return {status:'disconnected'};
    if(status?.error)return {status:'unknown',reason:'Unable to retrieve provider status.'};
    if(status && status.quota_used>=status.quota_limit)return {status:'budget_exhausted',reason:'Daily request budget exhausted.',next_refresh_at:(Math.floor(Date.now()/86400000)+1)*86400};
    return {status:status?'operational':'unknown'};
}
function renderProviderHealth(root,health,connected=true) {
    if(root.id==='provider-diagnostics')root.replaceChildren();
    if(!health || ['operational','disconnected'].includes(health.status))return;
    const panel=node('div','','provider-health-warning'+(['authorization_failed','refresh_failed'].includes(health.status)?' provider-health-error':''));panel.append(node('strong',providerHealthLabel(health.status)),node('p',health.reason || 'Provider health is not available.'));
    if(connected)panel.append(node('small','Authorization stored · Cached data may be outdated'));
    if(health.next_refresh_at)panel.append(node('small',(health.retry_is_monitoring_only?'Next automatic retry: ':'Next eligible refresh: ')+new Date(health.next_refresh_at*1000).toLocaleString()));
    root.append(panel);
}
/** Notifications are derived from authorized health snapshots and local application events.
 * Resolved history is bounded to this authenticated browser session; never persisted in browser storage.
 */
function notificationLabel(severity){return ({info:'Information',warning:'Warning',error:'Error',critical:'Critical'})[severity];}
function setNotification(id,severity,source,title,message,options={}){
    if(!notificationLevels[severity])return;
    const old=notificationRecords.get(id),now=Date.now();
    const same=old?.active&&old.severity===severity&&old.title===title&&old.message===String(message||'');
    const at=Number.isFinite(options.at)&&options.at>0&&options.at*1000<=now?options.at*1000:now;
    notificationRecords.set(id,{id,severity,source,title,message:String(message||''),providerId:options.providerId??null,providerIds:options.providerIds??[],deviceKey:options.deviceKey??null,kind:options.kind??null,measurementNames:options.measurementNames??[],active:true,firstAt:old?.active?old.firstAt:at,lastAt:same?old.lastAt:at,resolvedAt:null});
    pruneNotifications();if(!options.defer)renderNotifications();
}
function resolveNotification(id,defer=false){const n=notificationRecords.get(id);if(!n?.active)return;n.active=false;n.resolvedAt=Date.now();pruneNotifications();if(!defer)renderNotifications();}
function pruneNotifications(){const resolved=[...notificationRecords.values()].filter(n=>!n.active).sort((a,b)=>a.resolvedAt-b.resolvedAt);while(resolved.length>200)notificationRecords.delete(resolved.shift().id);}
function resetNotifications(){notificationSequence++;notificationRefreshBusy=false;notificationRecords.clear();$('notification-list').replaceChildren();delete $('notification-list').dataset.signature;$('notification-summary').textContent='';for(const [id,value] of [['notification-severity',''],['notification-source',''],['notification-status','active']])$(id).value=value;renderNotifications();}
function renderProviderWarning(){
    // Use stable provider identifiers, not display names. Explicitly paused accounts are not incidents.
    const current=new Set();
    for(const a of homeProviders){if(!a.connected||a.enabled===false||!a.health||['operational','disabled','disconnected'].includes(a.health.status))continue;
        const id='provider:'+String(a.id);current.add(id);
        const severity=({authorization_failed:'error',refresh_failed:'warning',incomplete_inventory:'warning',stale:'warning',monitoring_paused:'warning',budget_exhausted:'warning',rate_limited:'warning',unknown:'warning'})[a.health.status]||'warning';
        setNotification(id,severity,'provider',a.name,providerHealthLabel(a.health.status)+(a.health.reason?' — '+a.health.reason:''),{providerId:String(a.id),at:a.health.last_failure_at,defer:true});
    }
    for(const n of notificationRecords.values())if(n.source==='provider'&&n.active&&!current.has(n.id)){
        const a=homeProviders.find(a=>String(a.id)===n.providerId);
        // Missing health is not proof of recovery. Explicit removal/disable or operational state resolves.
        if(!a||!a.connected||a.enabled===false||['operational','disabled','disconnected'].includes(a.health?.status))resolveNotification(n.id,true);
    }
    renderNotifications();
}
function notificationIcon(severity){const i=icon(severity,notificationLabel(severity));i.classList.add('notification-symbol');i.dataset.severity=severity;return i;}
function notificationDeviceProviders(d,home){
    const ids=new Set();const add=id=>{if(id!==null&&id!==undefined&&String(id)!=='')ids.add(String(id));};
    add(home?.account_id);add(d.provider_account_id);for(const source of d.hap_sources||[])add(source.account_id);
    if(home&&d.serial)for(const a of homeProviders)if(a.cloud_bridge_serial===d.serial&&String(a.cloud_account_id)===String(home.account_id))add(a.id);
    return ids;
}
function refreshDeviceNotifications(){
    const current=new Set(),seen=new Set();
    for(const {d:device,home:h} of [...pageHomes.flatMap(home=>(home.devices||[]).map(d=>({d,home}))),...deviceLocals.map(d=>({d,home:null}))]){
        const {d,home,key}=tileContext(device,h);if(!d.serial||(!home&&!d.provider_account_id&&!d.hap_sources?.[0]?.account_id)||seen.has(key))continue;seen.add(key);
        const providers=notificationDeviceProviders(d,home);
        if(home?.provider_enabled===false||d.provider_enabled===false||[...providers].some(id=>homeProviders.some(a=>String(a.id)===id&&a.enabled===false)))continue;
        const title=d.name||deviceTypeName(d),add=(kind,severity,message,measurementNames=[])=>{const id='device:'+key+':'+kind;current.add(id);setNotification(id,severity,'device',title,message,{deviceKey:key,providerIds:[...providers].sort(),kind,measurementNames,defer:true});};
        if(deviceConnectivity(d)==='Offline')add('offline','error','Device is offline. Current measurements may be unavailable.');
        if(lowBattery(d))add('battery',['CRITICAL','VERY_LOW'].includes(String(d.battery).toUpperCase())?'error':'warning','Battery status: '+d.battery+'.');
        const stale=tileMeasurements(d,home).filter(m=>m.stale&&!technicalTileKeys.has(m.key)&&m.key!=='battery');
        if(stale.length){const names=[...new Set(stale.map(m=>m.name))];add('measurements','warning','Outdated measurements: '+names.length+'.',names);}
    }
    for(const n of notificationRecords.values())if(n.source==='device'&&n.active&&!current.has(n.id)&&seen.has(n.deviceKey))resolveNotification(n.id,true);
    renderNotifications();
}
// Group only by confirmed provider/device identities. Multiple provider associations are not guessed.
function notificationGroups(records){
    const groups=new Map();
    for(const n of records){
        const provider=n.source==='provider'?n.providerId:n.providerIds?.length===1?n.providerIds[0]:null;
        const key=provider!=null?'provider:'+provider:n.deviceKey?'device:'+n.deviceKey:'system';
        if(!groups.has(key))groups.set(key,{provider,records:[]});groups.get(key).records.push(n);
    }
    return [...groups.values()];
}
function notificationDeviceTarget(key){
    const matches=new Map();
    for(const {d,home} of [...pageHomes.flatMap(home=>(home.devices||[]).map(d=>({d,home}))),...deviceLocals.map(d=>({d,home:null}))]){
        const ctx=tileContext(d,home);if(ctx.key===key)matches.set(ctx.key,ctx);
    }
    return matches.get(key)||null;
}
function notificationDetails(n,openIds){
    const details=node('details','','notification-measurements');details.dataset.notificationDetail=n.id;details.open=openIds.has(n.id);
    details.append(node('summary','Outdated measurements ('+n.measurementNames.length+')'));
    const list=node('ul');for(const name of n.measurementNames)list.append(node('li',name));
    details.append(list,node('p','Check the measurement tooltip for the timestamp and source.','muted'));return details;
}
function renderNotificationCards(root,records,inDevice=false){
    const openIds=new Set([...root.querySelectorAll('details[data-notification-detail][open]')].map(el=>el.dataset.notificationDetail));
    root.replaceChildren();
    const offline=new Map(records.filter(n=>n.active&&n.kind==='offline'&&n.deviceKey).map(n=>[n.deviceKey,n.id]));
    const attached=new Map();for(const n of records)if(n.active&&n.kind==='measurements'&&offline.has(n.deviceKey))attached.set(offline.get(n.deviceKey),n);
    const hidden=new Set([...attached.values()].map(n=>n.id));
    function card(n){
        const el=node('article','','notification-card'),body=node('div','','notification-body'),title=node('div','','notification-title');
        el.dataset.severity=n.severity;el.dataset.notification=n.id;title.append(node('strong',n.title),node('small',notificationLabel(n.severity),'notification-severity-label'));body.append(title);
        if(n.measurementNames?.length)body.append(notificationDetails(n,openIds));else body.append(node('p',n.message));
        const related=attached.get(n.id);if(related)body.append(notificationDetails(related,openIds));
        body.append(node('small',(n.active?'Active':'Resolved')+' · '+(inDevice&&n.source==='provider'?'Related provider':({provider:'Provider',device:'Device',system:'Climate Gateway'}[n.source]||'Climate Gateway'))+' · '+new Date(n.firstAt).toLocaleString()+(n.resolvedAt?' · Resolved '+new Date(n.resolvedAt).toLocaleString():''),'muted'));
        if(!inDevice&&n.active&&n.source==='provider'&&advanced&&userRole==='admin'){const go=node('button','View provider','page-secondary');go.type='button';go.onclick=()=>{const account=homeProviders.find(a=>String(a.id)===n.providerId);const target=String(account?.integrated_hap&&account.cloud_account_id?account.cloud_account_id:n.providerId);expandedProviders.add(target);delete $('provider-cards').dataset.signature;showPage('providers');renderProviderCards();[...$('provider-cards').children].find(c=>c.dataset.account===target)?.scrollIntoView({block:'nearest'});void tadoStatus();};body.append(go);}
        if(!inDevice&&n.source==='device'&&advanced&&userRole==='admin'&&notificationDeviceTarget(n.deviceKey)){const go=node('button','View device','page-secondary');go.type='button';go.onclick=()=>{const target=notificationDeviceTarget(n.deviceKey);if(target&&sessionActive&&advanced&&userRole==='admin')openDevicePopup(target.d,target.home);};body.append(go);}
        if(!inDevice&&n.active&&n.severity==='info'){const dismiss=node('button','Mark as read','page-secondary');dismiss.type='button';dismiss.onclick=()=>resolveNotification(n.id);body.append(dismiss);}
        el.append(notificationIcon(n.severity),body);return el;
    }
    const visible=records.filter(n=>!hidden.has(n.id));
    if(inDevice){for(const n of visible)root.append(card(n));return hidden.size;}
    for(const group of notificationGroups(visible)){
        const section=node('section','','notification-group');
        if(group.provider!=null&&group.records.length>1){const provider=homeProviders.find(a=>String(a.id)===group.provider);const label=provider?.name||group.records.find(n=>n.source==='provider')?.title;if(label)section.append(node('h3',label,'notification-group-title'));}
        const entities=new Map();for(const n of group.records){const key=n.deviceKey?'device:'+n.deviceKey:n.id;if(!entities.has(key))entities.set(key,[]);entities.get(key).push(n);}
        for(const items of entities.values()){const block=node('div','','notification-device-group');for(const n of items)block.append(card(n));section.append(block);}root.append(section);
    }
    return hidden.size;
}
function renderDeviceNotifications(){
    const panel=$('entity-notifications');if(!panel||!popupDevice||!$('entity-dialog').open)return;
    const ref=popupDevice,home=pageHomes.find(h=>String(h.id)===String(ref.homeId));
    const refContext=tileContext(ref.device,home),context=notificationDeviceTarget(refContext.key)||refContext,ids=notificationDeviceProviders(context.d,context.home);
    const active=[...notificationRecords.values()].filter(n=>n.active&&((n.source==='device'&&n.deviceKey===context.key)||(n.source==='provider'&&ids.has(n.providerId)))).sort((a,b)=>notificationLevels[b.severity]-notificationLevels[a.severity]||b.lastAt-a.lastAt);
    const indicator=$('device-notification-tab-icon');indicator.replaceChildren();indicator.hidden=!active.length;if(active.length)indicator.append(notificationIcon(active[0].severity));
    if(detailTab!=='notifications')return;
    const signature=JSON.stringify([context.key,active]);if(panel.dataset.signature===signature)return;panel.dataset.signature=signature;
    let list=panel.querySelector('.notification-list');if(!list){panel.replaceChildren(node('h3','Pending notifications'));list=node('div','','notification-list');panel.append(list);}
    if(!active.length){list.replaceChildren(node('p','No pending notifications for this device.','muted'));return;}
    renderNotificationCards(list,active,true);
}
function renderNotifications(){
    const header=$('notification-open'),tab=$('notification-tab-icon'),list=$('notification-list');if(!header||!tab||!list)return;
    const bothUnavailable=notificationRecords.get('rooms-unavailable')?.active&&notificationRecords.get('inventory-unavailable')?.active;
    if(bothUnavailable)setNotification('core-data-unavailable','critical','system','Climate data unavailable','Both room and inventory requests failed. Live climate data cannot be verified.',{defer:true});else resolveNotification('core-data-unavailable',true);
    const records=[...notificationRecords.values()],active=records.filter(n=>n.active).sort((a,b)=>notificationLevels[b.severity]-notificationLevels[a.severity]||b.lastAt-a.lastAt),highest=active[0]?.severity;
    header.hidden=!sessionActive||!highest;tab.hidden=!highest;header.replaceChildren();tab.replaceChildren();if(!highest){header.title='';header.setAttribute('aria-label','View notifications');tab.title='';}
    if(highest){const label=notificationLabel(highest)+' · '+active.length+' active notification'+(active.length===1?'':'s');header.append(notificationIcon(highest));tab.append(notificationIcon(highest));header.title=label+' · View notifications';header.setAttribute('aria-label','View notifications: '+label);tab.title=label;}
    renderDeviceNotifications();
    if($('notifications').hidden)return;
    const severity=$('notification-severity').value,source=$('notification-source').value,status=$('notification-status').value;
    const selected=records.filter(n=>(!severity||n.severity===severity)&&(!source||n.source===source)&&(!status||(status==='active')===n.active)).sort((a,b)=>Number(b.active)-Number(a.active)||notificationLevels[b.severity]-notificationLevels[a.severity]||b.lastAt-a.lastAt);
    const summary=active.length+' active · '+(records.length-active.length)+' resolved this session';
    // Avoid destroying focused notification actions on unchanged polls.
    const signature=JSON.stringify([selected,advanced,userRole,homeProviders.map(a=>[a.id,a.name]),selected.filter(n=>n.deviceKey).map(n=>!!notificationDeviceTarget(n.deviceKey))]);if(list.dataset.signature===signature)return;list.dataset.signature=signature;
    if(!selected.length){$('notification-summary').textContent=summary;list.replaceChildren(node('p',!active.length&&status==='active'&&!severity&&!source?'No active notifications.':'No notifications match these filters.','muted'));return;}
    const grouped=renderNotificationCards(list,selected);$('notification-summary').textContent=summary+(grouped?' · '+grouped+' related measurement warning'+(grouped===1?'':'s')+' grouped':'');
}
async function refreshNotificationHealth(){
    if(!sessionActive||notificationRefreshBusy)return;
    const current=generation,seq=++notificationSequence,inventory=inventorySequence,providers=providerSequence;notificationRefreshBusy=true;
    try{const {data}=await request('/api/v1/user/homes');if(current!==generation||seq!==notificationSequence||inventory!==inventorySequence||providers!==providerSequence)return;if(!Array.isArray(data.providers))throw Error('Provider health response unavailable');homeProviders=data.providers;resolveNotification('health-unavailable',true);renderProviderWarning();}
    catch(e){if(current===generation&&seq===notificationSequence&&inventory===inventorySequence&&providers===providerSequence)setNotification('health-unavailable','warning','system','Provider status unavailable',e.message);}
    finally{if(current===generation&&seq===notificationSequence)notificationRefreshBusy=false;}
}
$('notification-open').onclick=()=>{showPage('notifications');closeMobileMenu();void refreshNotificationHealth();};
$('notification-refresh').onclick=()=>void loadInventory(true);
for(const field of ['severity','source','status'])$('notification-'+field).onchange=renderNotifications;
function renderProviderCards(){
    const root=$('provider-cards');const accounts=homeProviders.filter(a=>(userRole==='admin'||a.connected)&&!(a.integrated_hap&&homeProviders.some(c=>String(c.id)===String(a.cloud_account_id)&&c.connected)));
    const signature=JSON.stringify([homeProviders,[...hapHealth].map(([id,b])=>[id,!!b.observed_at&&Date.now()/1000-b.observed_at>300]),accounts,[...providerStatuses],homePreferences,homeSaving,pageHomes.map(h=>[h.id,h.zones.length]),userRole,[...hapAccounts],[...hapHealth]]);
    if(root.dataset.signature===signature)return;root.dataset.signature=signature;root.replaceChildren();
    for(const a of accounts){
        if(a.connection_type==='local'){root.append(renderLocalProviderCard(a));continue;}
        const status=providerStatuses.get(a.id),health=status?.error && (!a.health || a.health.status==='operational')?fallbackProviderHealth(a,status):status?.health || a.health || fallbackProviderHealth(a,status),card=node('article','','provider-card');card.dataset.account=a.id;
        const bridges=hapAccounts.get(String(a.id))||[],local=a.connection_type==='hap'||bridges.length>0,localOnly=local&&!a.connected;
        const heading=node('button','','provider-card-heading'), emblem=node('span','','provider-emblem'),title=node('div');
        heading.type='button';heading.setAttribute('aria-expanded',String(expandedProviders.has(a.id)));
        emblem.append(icon(localOnly?'router':'cloud','Provider'));
        title.append(node('h3',a.name),node('small',local?(a.connected?'Tado · Cloud + HAP':'Local HAP · Standalone'):'Tado · Cloud API'));
        const label=a.connection_type==='hap'&&!a.hap_bridge_id?'Unpaired':a.enabled===false?'Provider disabled':localOnly?(hapHealth.get(String(a.id))?.error?'Communication failed':hapHealth.get(String(a.id))?.observed_at?(Date.now()/1000-hapHealth.get(String(a.id)).observed_at>300?'Measurements stale':'Operational'):(bridges.length?'Paired · awaiting readings':'Local connection unavailable')):providerHealthLabel(health.status);
        heading.append(emblem,title,node('span',label,a.enabled!==false&&(localOnly?label==='Operational':health.status==='operational')?'state-normal':health.status==='disconnected'?'muted':'provider-health-state'),node('span','⌄','provider-chevron'));
        const details=node('div','','provider-card-details');details.hidden=!expandedProviders.has(a.id);
        heading.onclick=()=>{const open=details.hidden;details.hidden=!open;heading.setAttribute('aria-expanded',String(open));if(open)expandedProviders.add(a.id);else expandedProviders.delete(a.id);};
        card.append(heading,details);if(!localOnly)renderProviderHealth(details,health,a.connected);
        if(local){const section=node('section','','provider-homes');section.append(node('h4','Local Internet Bridges'));for(const id of bridges)section.append(node('p',(bridges.length===1?hapHealth.get(String(a.id))?.name||a.name:id)));if(!bridges.length)section.append(node('p','Local HAP service or association unavailable','muted'));section.append(node('small',(hapHealth.get(String(a.id))?.count??0)+' accessories · measurements available in Manage'));details.append(section);}
        const members=a.homes||[],known=members.map(h=>pageHomes.find(x=>x.id===h.id));
        const stats=node('div','','provider-stats');for(const [label,value] of [['Homes',members.length],['Zones',known.every(Boolean)?known.reduce((n,h)=>n+h.zones.length,0):'—']]){const item=node('div');item.append(node('strong',String(value)),node('small',label));stats.append(item);}
        const used=status?.quota_used??a.quota_used,limit=status?.quota_limit??a.quota_limit;
        const budget=node('div'),pct=Number.isFinite(used)&&Number.isFinite(limit)&&limit>0?Math.max(0,100*(limit-used)/limit):null;
        const value=pct===null?'—':(pct===0?'0':pct<0.1?'<0.1':(Math.floor(pct*10)/10).toFixed(1).replace(/\.0$/,''))+'%';
        budget.append(node('strong',value,pct===null?'':pct===0?'budget-empty':pct<10?'budget-low':'budget-ok'),node('small','Sync budget left'),node('small',pct===null?'—':'Used '+used+' / '+limit));stats.append(budget);if(!localOnly)details.append(stats);
        if(a.connected){const linked=homeProviders.filter(h=>h.integrated_hap&&String(h.cloud_account_id)===String(a.id));if(linked.length){const localSection=node('section','','provider-homes');localSection.append(node('h4','Local HAP connections'));for(const h of linked)localSection.append(node('p',h.cloud_bridge_serial+' · '+hapConnectionLabel(h)));localSection.append(node('small','Manage local connections in the Internet Bridge device popup.','muted'));details.append(localSection);}const section=node('section','','provider-homes');const title=node('h4');title.append(icon('house','Home'),document.createTextNode(' Visible homes'));section.append(title);for(const home of members){const label=node('label'),input=document.createElement('input');input.type='checkbox';input.checked=!homePreferences.includes(home.id);input.disabled=homeSaving;input.onchange=async()=>{if(homeSaving||busy){input.checked=!homePreferences.includes(home.id);return;}const current=generation;const visible=input.checked;const result=saveHomeVisibility(home.id,visible);renderProviderCards();await result;if(current!==generation)return;renderProviderCards();$('provider-feedback').textContent=$('home-message').textContent;};label.append(input,document.createTextNode(home.name));section.append(label);}section.append(node('p',a.enabled===false?'Provider paused; homes are not monitored.':'Hidden homes continue to be monitored.','muted'));details.append(section);}
        const actions=node('div','','provider-card-actions');actions.append(node('small',localOnly?('Last read: '+(hapHealth.get(String(a.id))?.observed_at?new Date(hapHealth.get(String(a.id)).observed_at*1000).toLocaleString():'Never')):'Last synchronized: '+(a.cache_at?new Date(a.cache_at*1000).toLocaleString():'Never')));
        if(userRole==='admin'){
            const actionButton=(label,action,cls='')=>{const b=node('button',label,cls);b.type='button';b.onclick=async()=>{if(busy||homeSaving)return;providerAccount=a.id;$('provider-account').value=a.id;$('tado-link').hidden=true;$('tado-message').textContent='';$('tado-data').textContent='';await tadoStatus();if(providerAccount!==a.id||busy||!sessionActive)return;const target=$('tado-'+action);if(!target.disabled&&!target.hidden){const current=generation;await target.onclick();if(current===generation)$('provider-feedback').textContent=$('tado-message').textContent;}};return b;};
            const manage=node('button','Manage','page-secondary');manage.onclick=async()=>{if(busy||homeSaving)return;providerAccount=a.id;$('provider-account').value=a.id;$('tado-link').hidden=true;$('tado-message').textContent='';$('tado-data').textContent='';await tadoStatus();if(!sessionActive||providerAccount!==a.id)return;providerForm('manage',a);};actions.append(manage);const enabled=a.enabled!==false;const toggle=node('button',enabled?'Disable':'Enable','page-secondary');toggle.type='button';toggle.disabled=a.connection_type==='hap'&&!a.hap_bridge_id;toggle.onclick=()=>changeProviderEnabled(a.id,!enabled);actions.append(toggle);
            if(a.can_remove!==false&&!status?.authorization_pending&&!a.connected&&!local&&String(a.id)!=='1') {const remove=node('button','Remove','provider-danger');remove.onclick=async()=>{if(busy||hapBusy)return;const current=generation;if(!await appDialog({kind:'delete',context:'Providers',title:'Remove provider',message:'Remove unused provider '+a.name+'?',action:'Remove'})||current!==generation||busy||hapBusy||!sessionActive)return;busy=true;try{await request('/api/v1/providers/'+encodeURIComponent(a.id),'DELETE');await tadoStatus();$('provider-feedback').textContent='Provider removed';}catch(e){$('provider-feedback').textContent=e.message;}finally{busy=false;}};actions.append(remove);}
            if(localOnly&&bridges.length===1){const unpair=node('button','Unpair','provider-danger');unpair.onclick=()=>hapUnpair(a,bridges[0]);const enroll=node('button','Authorize controller','page-secondary');enroll.onclick=()=>hapAuthorize(a,bridges[0]);actions.append(enroll,unpair);}
            if(bridges.length>1){const repair=node('button','Separate bridges','page-secondary');repair.onclick=async()=>{if(busy||hapBusy)return;const current=generation;if(!await appDialog({kind:'confirm',context:'Providers',title:'Separate bridges',message:'Create separate providers for the associated bridges?',note:'Existing pairing credentials will be retained.',action:'Separate bridges',actionIcon:'layers'})||current!==generation||busy||hapBusy||!sessionActive)return;busy=true;try{await request('/api/v1/providers/hap/reconcile','POST');await tadoStatus();$('provider-feedback').textContent='Bridge associations updated';}catch(e){$('provider-feedback').textContent=e.message;}finally{busy=false;}};actions.append(repair);}
            if(a.connected){const disconnect=node('button','Disconnect','provider-danger');disconnect.onclick=async()=>{await manage.onclick();if(providerAccount===a.id && $('provider-dialog').open){$('tado-disconnect').onclick();}};const refresh=actionButton('↻ Refresh','refresh','page-primary');disconnect.disabled=!status||!!status.error;refresh.disabled=!enabled||!status||!!status.error||status.quota_used>=status.quota_limit||status.rate_limited_until>Date.now()/1000;actions.append(disconnect,refresh);}else if(!localOnly){const connect=actionButton('Connect','start','page-primary');connect.onclick=async()=>{await manage.onclick();if(providerAccount===a.id&&!busy&&!$('tado-start').disabled)await $('tado-start').onclick();};connect.disabled=!enabled;actions.append(connect);}
        }details.append(actions);root.append(card);
    }
    if(!accounts.length)root.append(node('p','No provider accounts connected.','muted'));
}

/** Distinguish Cloud home registration from local observation; never infer radio pairing. */
function deviceBridgeInfo(device, detailed=false) {
    const box=node('div','','device-bridge-info');
    const registered=device.cloud_home_bridges||[], sources=device.hap_sources||[];
    if(device.type==='IB01'||(!registered.length&&!sources.length))return box;
    const bridgeChip=(glyph,label,value)=>{
        const chip=node('small','','device-bridge-chip');
        chip.append(icon(glyph,label),node('span',label+': ','device-bridge-label'),node('strong',value));
        return chip;
    };
    if(device.cloud!==false)box.append(bridgeChip('cloud','Cloud',registered.join(', ')||'Unknown'));
    const current=sources.filter(source=>source.fresh===true), historical=sources.filter(source=>source.fresh!==true);
    const label=source=>source.bridge_serial||source.bridge_name||source.bridge_id||'Unknown';
    if (!detailed) {
        const summary=current.length ? current.length+' '+(current.length===1?'bridge':'bridges') : historical.length ? 'Last known only' : 'Not observed';
        const chip=bridgeChip('layers','HAP',summary);
        chip.title=[...current.map(source=>label(source)+' (recent observation)'),...historical.map(source=>label(source)+' (last known)')].join('\n')||'No local HAP observation';
        box.append(chip);
    } else {
        for (const [group,items] of [['Recently observed',current],['Last known',historical]]) for (const source of items) {
            box.append(bridgeChip('layers',group,label(source)));
            if(source.observed_at)box.append(node('small','Observed: '+new Date(source.observed_at*1000).toLocaleString()));
        }
        if(!sources.length)box.append(bridgeChip('layers','HAP','Not observed'));
        if(device.bridge_association==='mismatch')box.append(node('small','Cloud home bridge differs from one or more recently observed HAP sources. This does not establish a radio pairing or a fault.'));
    }
    return box;
}
function loadDevicePreference(userId){
    const k=userId==null?null:'climate-'+climateEnvironment()+'-devices-collapsed-v1-'+String(userId);if(k===devicePreferenceKey)return;devicePreferenceKey=k;deviceCollapsed=new Set();try{const v=JSON.parse(localStorage.getItem(k)||'[]');if(k&&Array.isArray(v))deviceCollapsed=new Set(v.filter(x=>typeof x==='string'));}catch(e){}
}
function saveDevicePreference(){try{if(devicePreferenceKey)localStorage.setItem(devicePreferenceKey,JSON.stringify([...deviceCollapsed]));}catch(e){}}
function deviceCategory(d){const t=d.device_type||d.type||'',label=deviceTypeName(d).toLowerCase();if(d.local_provider==='http_api')return d.metrics?.some(c=>['outside_temperature','outside_humidity','solar_irradiance','air_pressure','wind_speed','precipitation','precipitation_rate','dew_point'].includes(c.configured_role))?'Weather station':'HTTP data source';if(d.local_provider==='homey_p1')return 'Energy meter';if(d.local_provider==='shelly'&&/wall.?display/i.test(label))return 'Wall display';if(/^IB/.test(t)||/bridge|gateway/.test(label))return 'Gateway';if(/^(VA|SRT)/.test(t)||/radiator/.test(label))return 'Radiator valve';if(/^(BR|WR)/.test(t)||/receiver|extension kit/.test(label))return 'Heating controller';if(/^RU/.test(t)||/room unit|temperature sensor/.test(label))return 'Temperature sensor';if(/^(SU|ST)/.test(t)||/thermostat/.test(label))return 'Thermostat';if(/humidity|h&t|temperature/.test(label))return 'Temperature sensor';if(/energy|meter/.test(label))return 'Energy meter';return 'Other';}
/** The physical topology is authoritative; inventory is a read-only fallback until it loads. */
function deviceConnectivity(d){
    if(d.online===true||d.hap&&d.fresh===true||d.hap_sources?.some(source=>source.fresh===true))return 'Online';
    if(d.online===false||d.local_provider&&d.fresh===false)return 'Offline';
    return 'Unknown';
}
function managedDevices(){
    if(topologyDoc)return (topologyDoc.devices||[]).map(d=>({d,home:null}));
    const seen=new Set(),items=[];
    for(const home of deviceHomes)for(const d of home.devices||[]){const key=d.serial||d.id;if(key&&seen.has(key))continue;if(key)seen.add(key);items.push({d,home});}
    for(const d of deviceLocals)items.push({d,home:null});
    return items;
}
function deviceCategories(d){const category=deviceCategory(d),types=[category];if(category==='Wall display'&&d.thermostat!=null)types.push('Thermostat');return types;}
function deviceGroup(item){
    const {d,home}=item;
    if(home||d.cloud===true){
        const h=home||pageHomes.find(h=>d.cloud_homes?.some(x=>String(x.id)===String(h.id)))||pageHomes.find(h=>h.devices?.some(x=>x.serial===d.serial));
        const id=String(h?.account_id??'cloud');return {id:'cloud:'+id,name:homeProviders.find(a=>String(a.id)===id)?.name||'Tado Cloud',cloud:true};
    }
    if(!d.local_provider&&!d.hap&&!d.hap_sources?.length)return {id:'unknown',name:'Unidentified devices',cloud:false};
    const source=d.hap_sources?.[0],id=String(d.provider_account_id??source?.account_id??d.local_provider??'hap');
    return {id:'local:'+id,name:homeProviders.find(a=>String(a.id)===id)?.name||(d.local_provider?({homey_p1:'Homey Energy Dongle',shelly:'Shelly Local API',http_api:'Generic HTTP API'})[d.local_provider]||deviceTypeName(d):source?.provider_name||'Local HAP'),cloud:false};
}
function deviceGroups(items=managedDevices()){
    const groups=new Map();for(const item of items){const g=deviceGroup(item);if(!groups.has(g.id))groups.set(g.id,{...g,items:[]});groups.get(g.id).items.push(item);}return [...groups.values()];
}
function renderDeviceOverviewCounts(items){
    const devices=items.map(x=>x.d),unknown=devices.filter(d=>deviceConnectivity(d)==='Unknown').length;
    $('device-overview').replaceChildren(overviewItem('Online',devices.filter(d=>deviceConnectivity(d)==='Online').length,'wifi'),overviewItem('Offline',devices.filter(d=>deviceConnectivity(d)==='Offline').length,'wifi-off','alert'),overviewItem('Low battery',devices.filter(lowBattery).length,'battery-low','warning'),overviewItem('Unassigned',topologyDoc?devices.filter(d=>!d.assignments.length).length:'—','layers'));
    const note=$('device-overview-note');note.textContent=[unknown?unknown+' device(s) with unknown connectivity':'',!topologyDoc?'Assignments unavailable until topology is loaded.':''].filter(Boolean).join(' · ');note.hidden=!note.textContent;
}
function filterOptions(select,options,label){const signature=JSON.stringify(options);if(select.dataset.options===signature)return;select.dataset.options=signature;const old=select.value;select.replaceChildren(new Option(label,'all'),...options.map(([value,name])=>new Option(name,value)));select.value=options.some(([value])=>value===old)?old:'all';}
function renderDeviceGroups(){
    if(topologyDrag)return;
    const items=managedDevices(),groups=deviceGroups(items),root=$('device-list'),filter=$('device-type-filter'),search=$('device-search'),provider=$('device-provider-filter'),connectivity=$('device-status-filter');
    renderDeviceOverviewCounts(items);
    if($('device-browser').hidden)return;
    const types=[...new Set(items.flatMap(({d})=>deviceCategories(d)))].sort();filterOptions(filter,types.map(t=>[t,t]),'All device types');filterOptions(provider,groups.map(g=>[g.id,g.name]),'All providers');
    const q=search.value.trim().toLowerCase(),assignment=topologySelected==='unassigned'?'unassigned':topologyFilter;
    const match=({d,home})=>(filter.value==='all'||deviceCategories(d).includes(filter.value))&&(connectivity.value==='all'||deviceConnectivity(d)===connectivity.value)&&(!topologyDoc||assignment==='all'||(assignment==='assigned'?d.assignments.length:!d.assignments.length))&&[d.name,d.serial,d.physical_serial,deviceTypeName(d),...deviceProviderPaths(d,home)].join(' ').toLowerCase().includes(q);
    root.replaceChildren();let visible=0;
    for(const g of groups){
        if(provider.value!=='all'&&provider.value!==g.id)continue;
        const filtered=g.items.filter(match);if(!filtered.length)continue;visible+=filtered.length;
        const section=node('section','','device-provider-group'),body=node('div','','device-provider-content'),heading=node('button','','dashboard-group-toggle device-provider-toggle');heading.type='button';body.id='device-group-'+encodeURIComponent(g.id);heading.setAttribute('aria-controls',body.id);const arrow=icon('chevron','');arrow.classList.add('dashboard-group-chevron');heading.append(arrow,icon(g.cloud?'cloud':'layers',''),node('span',g.name,'dashboard-group-name'),node('small',filtered.length+(filtered.length===1?' device':' devices')));
        const update=()=>{body.hidden=deviceCollapsed.has(g.id);heading.setAttribute('aria-expanded',String(!body.hidden));};heading.onclick=()=>{if(deviceCollapsed.has(g.id))deviceCollapsed.delete(g.id);else deviceCollapsed.add(g.id);saveDevicePreference();update();};update();
        const grid=node('div','','management-device-grid');for(const {d,home} of filtered){const card=topologyDoc?topoDeviceTile(d):renderDeviceTile(d,home);if(!topologyDoc&&!home)attachDevicePopup(card,d);grid.append(card);}body.append(grid);section.append(heading,body);root.append(section);
    }
    if(!visible)root.append(node('p',items.length?'No matching devices':'No devices discovered.','muted'));
}
$('device-search').oninput=renderDeviceGroups;for(const id of ['device-type-filter','device-provider-filter','device-status-filter'])$(id).onchange=renderDeviceGroups;
$('device-expand').onclick=()=>{deviceCollapsed.clear();saveDevicePreference();renderDeviceGroups();};$('device-collapse').onclick=()=>{for(const g of deviceGroups())deviceCollapsed.add(g.id);saveDevicePreference();renderDeviceGroups();};
function deviceThumbnail(d){
    const category=deviceCategory(d),model=deviceTypeName(d).toLowerCase(),type=d.device_type||d.type||'';
    const asset=category==='Wall display'?(/\bxl\b|displayxl/.test(model)?'display-xl':'display-x1'):category==='Heating controller'?(/^WR/.test(type)||/wireless receiver/.test(model)?'wireless-receiver':'receiver'):({'Thermostat':'thermostat','Temperature sensor':'sensor','Gateway':'bridge','Radiator valve':'radiator','Energy meter':'meter','HTTP data source':'http','Weather station':'http'})[category];
    if(!asset)return null;const img=node('img');img.className='device-thumbnail';img.src='./provider-images/device-'+asset+'.svg?v=43';img.alt=deviceTypeName(d)+' (product illustration)';img.draggable=false;return img;
}
function tileContext(d,home=null){
    if(!home&&!d.standalone_hap&&!d.local_provider){const matches=pageHomes.filter(h=>(!d.cloud_homes?.length||d.cloud_homes.some(x=>String(x.id)===String(h.id)))&&h.devices?.some(x=>x.serial===d.serial));if(matches.length===1)home=matches[0];}
    if(home){const actual=home.devices?.find(x=>x.serial===d.serial);if(actual)d={...d,...actual};}
    return {d,home,key:home?'cloud:'+home.id+':'+d.serial:'local:'+(d.provider_account_id||d.hap_sources?.[0]?.account_id||'')+':'+d.serial};
}
function tileMeasurements(device,home=null){
    const context=tileContext(device,home),d=context.d;home=context.home;const out=[],now=Date.now()/1000;
    const stamp=v=>typeof v==='number'?v:typeof v==='string'?Date.parse(v)/1000:NaN;
    const add=(key,name,value,unit,at,stale=false,source='',priority=100,age=300)=>{if(value==null||typeof value==='number'&&!Number.isFinite(value))return;const t=stamp(at);out.push({key,name,value,unit,at:Number.isFinite(t)?t:null,stale:stale||!Number.isFinite(t)||t>now+5||now-t>age,staleReason:!Number.isFinite(t)?'Timestamp unavailable':t>now+5?'Invalid future timestamp':now-t>age?'Observation exceeded its freshness limit ('+age+' seconds)':stale?'Provider or device did not confirm a current observation':'',source,priority});};
    const category=deviceCategory(d),zone=d.zones?.length===1?home?.zones?.find(z=>z.id===d.zones[0].id):null;
    const ranks={temperature:0,humidity:2,illuminance:3,solar_irradiance:3,pressure:4,wind_speed:5,precipitation:6,co2:7,power:8,energy:9,gas_volume:10};
    for(const c of [...(d.metrics||[]),...(d.tile_metrics||[])]){const k=c.component_key||String(c.id),rank=d.local_provider==='homey_p1'?({import_power:0,export_power:1,import_total_today:2,export_total_today:4,import_total:d.tile_metrics?.some(x=>x.component_key==='import_total_today')?20:2,export_total:21}[k]??(k.startsWith('gas_total_')?(k.endsWith('_today')?3:d.tile_metrics?.some(x=>x.component_key===k+'_today')?22:3):100)):(/setpoint|target_C/i.test(c.name+' '+k)?1:(ranks[c.quantity]??100));add('channel:'+k,c.name,c.latest_value,c.unit||'',c.observed_at,!d.fresh,c.configured_role?c.configured_role.replace(/_/g,' '):({homey_p1:'Homey P1',shelly:'Shelly',http_api:'HTTP API'})[d.local_provider],rank,c.max_age_seconds||300);if(out.length&&out[out.length-1].key==='channel:'+k)out[out.length-1].tilePrimary=c.tile_primary;}
    if(!d.local_provider){
        const hap=d.hap&&typeof d.hap==='object'?d.hap:(d.standalone_hap||!home?d:null);
        const kinds=[['temperature','Temperature','°C',0],['target_temperature','Setpoint','°C',1],['humidity','Humidity','%',3],['heating_demand','Heating demand','%',2]];
        if(['Thermostat','Temperature sensor','Radiator valve','Wall display'].includes(category)||hap){
            for(const [field,label,unit,rank] of kinds){const at=hap?.field_observed_at?.[field]??hap?.observed_at;const providerAt=zone?.[field+'_at'];const zAt=field==='target_temperature'?home?.cache_at:field==='heating_demand'?(zone?.heating_demand_observed_at??providerAt):providerAt;const hFresh=hap?.[field]!=null&&!hap?.missing&&Number.isFinite(stamp(at))&&stamp(at)<=now&&now-stamp(at)<300;const validDemandStamp=field!=='heating_demand'||(Number.isFinite(stamp(providerAt))&&stamp(providerAt)>0&&stamp(providerAt)<=now&&home?.cache_at>0&&home.cache_at<=now&&now-home.cache_at<300&&home.provider_enabled!==false&&zone.provider_enabled!==false&&demandLevel(zone[field])!==null);const zFresh=zone?.[field]!=null&&validDemandStamp&&Number.isFinite(stamp(zAt))&&stamp(zAt)<=now&&now-stamp(zAt)<300&&!zone?.data_stale&&!zone?.[field+'_retained']&&zone?.connectivity==='ONLINE';
                // Cloud zone readings are explicitly labelled as room-level, never represented as individual sensor measurements.
                if(hap?.[field]!=null&&(!zFresh||hFresh&&stamp(at)>=stamp(zAt)))add(field,label,hap[field],unit,at,!hFresh,'Local HAP',rank);
                else if(zone?.[field]!=null){add(field,(field==='target_temperature'?'Room setpoint':'Room '+label.toLowerCase()),zone[field],unit,zAt,!zFresh,zone[field+'_source']==='hap'?'Room · HAP':'Room · Cloud',rank);if(field==='heating_demand'&&out.at(-1)?.key===field)out.at(-1).providerAt=stamp(providerAt);}
                else if(d[field]!=null)add(field,label,d[field],unit,d.observed_at,!d.fresh,'Local HAP',rank);
            }
        }
        if(category==='Gateway'&&home){const at=home.cache_at;add('cloud_status','Cloud',d.online===true?'Online':d.online===false?'Offline':'Unknown','',at,home.provider_enabled===false,'Cloud',0);const connected=(home.devices||[]).filter(x=>x.serial!==d.serial&&x.cloud_home_bridges?.includes(d.serial)).length; if(connected)add('devices','Home devices',connected,'',at,false,'Cloud association',1);const links=homeProviders.filter(a=>a.cloud_bridge_serial===d.serial&&String(a.cloud_account_id)===String(home.account_id));if(links.length===1){const link=links[0],health=hapHealth.get(String(link.id));add('hap_status','HAP',hapConnectionLabel(link),'',health?.observed_at??at,!!health?.error,'Local HAP',1);}}
        if(d.battery!=null&&batteryPowered(d))add('battery','Battery',d.battery,'',home?.cache_at??d.observed_at,false,'Provider',4);
    }
    return out.sort((a,b)=>a.priority-b.priority||a.name.localeCompare(b.name));
}
const technicalTileKeys=new Set(['cloud_status','hap_status','devices']);
function primaryKeys(items,d){items=items.filter(m=>!technicalTileKeys.has(m.key)&&m.key!=='battery');const explicit=items.filter(m=>m.tilePrimary===true);const limit=d.local_provider==='http_api'?6:4;return [...explicit,...items.filter(m=>m.tilePrimary==null).slice(0,Math.max(0,limit-explicit.length))].map(m=>m.key);}
function renderPrimaryMeasurements(device,home=null,override=undefined,compact=false){const context=tileContext(device,home),items=tileMeasurements(context.d,context.home),keys=override===undefined?(deviceTilePrefs[context.key]??primaryKeys(items,context.d)):override,grid=node('div','','device-primary-grid');for(const key of keys){if(compact&&technicalTileKeys.has(key))continue;const m=items.find(x=>x.key===key);if(!m){const missing=node('div','','device-primary-item');missing.append(node('small',key.replace(/^channel:/,'')),node('strong','—'),node('small','Unavailable','muted'));grid.append(missing);continue;}const item=node('div','','device-primary-item');const value=typeof m.value==='number'?m.value.toLocaleString(undefined,{maximumFractionDigits:['°C','%'].includes(m.unit)?1:3,minimumFractionDigits:m.unit==='°C'?1:0}):String(m.value);item.append(node('small',compact&&m.key==='heating_demand'?'Heating demand':m.name),node('strong',value+(m.unit?' '+m.unit:'')));if(!compact&&m.source)item.append(node('small',m.source,'muted'));const reading=item.querySelector('strong');const detail=(m.source?m.source+' · ':'')+(m.at?new Date(m.at*1000).toLocaleString():'Timestamp unavailable')+(Number.isFinite(m.providerAt)?' · Provider timestamp: '+new Date(m.providerAt*1000).toLocaleString():'');if(m.stale){item.classList.add('measurement-stale');reading.tabIndex=0;reading.title='Last known · '+(m.at?(m.at>Date.now()/1000?'Timestamp in the future':Math.max(0,Math.floor((Date.now()/1000-m.at)/60))+' min ago'):'Time unknown')+' · '+(m.staleReason||'Current observation not confirmed')+' · '+detail;reading.setAttribute('aria-label',reading.textContent+' · '+reading.title);}else reading.title=detail;item.title=reading.title;grid.append(item);}return grid;}
function renderTileConfiguration(){
    const ref=popupDevice,panel=$('entity-tile');panel.replaceChildren();if(!ref)return;const home=pageHomes.find(h=>h.id===ref.homeId),device=(home?.devices||deviceLocals).find(d=>d.serial===ref.serial)||ref.device,context=tileContext(device,home),items=tileMeasurements(device,home).filter(m=>!technicalTileKeys.has(m.key));let automatic=!Object.prototype.hasOwnProperty.call(deviceTilePrefs,context.key),keys=[...(deviceTilePrefs[context.key]??primaryKeys(items,device))].filter(k=>!technicalTileKeys.has(k));
    const mode=node('select'),editor=node('div','','tile-choice-layout'),choices=node('div','','tile-choice-list'),preview=node('div','','tile-choice-preview'),status=node('p','','muted'),save=node('button','Save device tile','page-primary');mode.setAttribute('aria-label','Measurement selection mode');mode.append(new Option('Automatic selection','auto'),new Option('Custom selection','custom'));mode.value=automatic?'auto':'custom';editor.append(choices,preview);panel.append(node('h3','Primary measurements'),node('p','Choose the measurements shown on this device in Device Management. Room-level values are labelled separately.','muted'),mode,editor,save,status);
    function draw(){choices.replaceChildren(node('h4','Available measurements'));preview.replaceChildren(node('h4','Tile preview'));const list=automatic?primaryKeys(items,device):keys;for(const m of items){const l=node('label','','tile-choice'),c=node('input');c.type='checkbox';c.checked=list.includes(m.key);c.disabled=automatic;c.onchange=()=>{keys=c.checked?[...keys,m.key]:keys.filter(k=>k!==m.key);draw();};l.append(c,node('span',m.name));choices.append(l);}if(!items.length)choices.append(node('p','No measurements available yet','muted'));for(const [i,key] of list.entries()){const row=node('div','','tile-order-row'),up=node('button','↑','page-secondary'),down=node('button','↓','page-secondary'),remove=node('button','×','page-secondary');up.type=down.type=remove.type='button';up.setAttribute('aria-label','Move '+key+' up');down.setAttribute('aria-label','Move '+key+' down');remove.setAttribute('aria-label','Remove '+key);up.disabled=automatic||i===0;down.disabled=automatic||i===list.length-1;remove.disabled=automatic;const swap=j=>{[keys[i],keys[j]]=[keys[j],keys[i]];draw();};up.onclick=()=>swap(i-1);down.onclick=()=>swap(i+1);remove.onclick=()=>{keys=keys.filter(k=>k!==key);draw();};row.append(node('span',items.find(m=>m.key===key)?.name||key),up,down,remove);if(!automatic){row.draggable=true;row.ondragstart=e=>e.dataTransfer.setData('text/plain',key);row.ondragover=e=>e.preventDefault();row.ondrop=e=>{e.preventDefault();const from=keys.indexOf(e.dataTransfer.getData('text/plain'));if(from>=0){const moved=keys.splice(from,1)[0];keys.splice(i,0,moved);draw();}};}preview.append(row);}preview.append(renderPrimaryMeasurements(device,home,list,true));}
    mode.onchange=()=>{automatic=mode.value==='auto';draw();};save.onclick=async()=>{save.disabled=true;const current=generation;try{await rawRequest('/api/v1/devices/tile','PUT',{device_key:context.key,measurements:automatic?null:keys});if(current!==generation)return;if(automatic)delete deviceTilePrefs[context.key];else deviceTilePrefs[context.key]=[...keys];renderDeviceGroups();if(topologyDoc)renderTopology();if(popupDevice===ref){status.textContent='Saved';renderEntityControl('device',device);}}catch(e){if(current===generation&&popupDevice===ref)status.textContent=e.message;}finally{save.disabled=false;}};draw();
}
function renderDeviceOverview(panel,entity){const header=node('div','','device-overview-card'),image=deviceThumbnail(entity),text=node('div');if(image){image.classList.add('device-overview-image');header.append(image);image.onerror=()=>image.replaceWith(icon(deviceGlyph(entity),deviceTypeName(entity)));}else header.append(icon(deviceGlyph(entity),deviceTypeName(entity)));text.append(node('h3',deviceTypeName(entity)),node('p','Serial: '+(entity.physical_serial??entity.serial??'—')),node('p','Connectivity: '+deviceConnectivity(entity)));if(entity.firmware)text.append(node('p','Firmware: '+entity.firmware));if(batteryPowered(entity))text.append(node('p','Battery: '+(entity.battery??'Unknown')));header.append(text);panel.append(header);const readings=renderPrimaryMeasurements(entity,pageHomes.find(h=>h.id===popupDevice?.homeId));if(readings.childElementCount)panel.append(node('h3','Primary measurements'),readings);panel.append(deviceBridgeInfo(entity,true));const technical=tileMeasurements(entity,pageHomes.find(h=>h.id===popupDevice?.homeId)).filter(m=>technicalTileKeys.has(m.key));if(technical.length)panel.append(node('h3','Connections'),renderPrimaryMeasurements(entity,pageHomes.find(h=>h.id===popupDevice?.homeId),technical.map(m=>m.key)));const paths=deviceProviderPaths(entity,pageHomes.find(h=>h.id===popupDevice?.homeId));if(paths.length){panel.append(node('h3','Provider paths'));for(const path of paths)panel.append(node('p',path,'device-provider-path'));}if(entity.hap_sources?.length)panel.append(renderLocalSourceDetails(entity));if(entity.local_provider){if(userRole==='admin'&&entity.provider_account_id){const bar=node('div','','device-filters'),refresh=node('button','↻ Refresh','page-secondary'),feedback=node('p','','muted local-refresh-status');feedback.setAttribute('role','status');refresh.onclick=()=>refreshLocalProvider(entity.provider_account_id,refresh,feedback);bar.append(refresh,feedback);panel.append(bar);}renderLocalMetrics(panel,entity);}}

function deviceTypeName(device){const type=device.device_type||device.type;return device.device_type_label||({IB01:'Internet Bridge',BR02:'Extension Kit',SU02:'Smart Thermostat',SU02B:'Smart Thermostat',RU02:'Room Unit',VA02:'Radiator Thermostat',ST01:'Smart Thermostat',SRT01:'Radiator Thermostat',WR01:'Wireless Receiver',WR02:'Wireless Receiver'})[type]||type||'Unknown device';}
function deviceGlyph(device){if(device.local_provider==='shelly')return 'monitor';if(device.local_provider==='homey_p1')return 'gauge';const type=device.device_type||device.type,label=deviceTypeName(device).toLowerCase();return type==='IB01'||label.includes('internet bridge')?'router':/^(VA|SRT)/.test(type||'')||label.includes('radiator')?'radiator':/^(BR|WR)/.test(type||'')||label.includes('receiver')||label.includes('extension kit')?'receiver':/^(SU|ST|RU)/.test(type||'')||label.includes('thermostat')||label.includes('room unit')?'thermostat':label.includes('temperature')?'thermometer':'unknown';}
function deviceProviderPaths(device,home=null){if(device.provider_paths?.length)return device.provider_paths;const suffix=deviceTypeName(device)+' '+(device.physical_serial||device.serial||'');const paths=[];const homeName=home?.name||device.home_name||device.cloud_home;if(homeName&&device.cloud!==false){const zones=(device.zones||[]).map(z=>z.name).filter(Boolean);for(const zone of zones.length?zones:[device.room_name||null])paths.push(['Tado-Cloud-API',homeName,zone,suffix].filter(Boolean).join(' / '));}for(const source of device.hap_sources||[])paths.push([device.standalone_hap?'HAP':'Tado-HAP',source.provider_name||source.bridge_name||source.bridge_serial||source.bridge_id||'Unknown bridge',suffix].join(' / '));return [...new Set(paths)];}
/** Reuse the zone glyphs, but never promote a stale or binary reading to numeric demand. */
function deviceClimateStatus(device,home=null){
    const context=tileContext(device,home),d=context.d;home=context.home;
    const category=deviceCategory(d);
    if(!['Thermostat','Temperature sensor','Radiator valve','Wall display'].includes(category))return null;
    const connectivity=deviceConnectivity(device).toUpperCase(),now=Date.now()/1000;
    const enabled=device.provider_enabled!==false&&d.provider_enabled!==false&&home?.provider_enabled!==false;
    const measurements=tileMeasurements(device,home);
    const fresh=m=>m&&!m.stale&&Number.isFinite(m.at)&&m.at<=now&&Number.isFinite(m.value);
    const temperature=measurements.find(m=>fresh(m)&&(m.key==='temperature'||(m.unit==='°C'&&!/setpoint|target/i.test(m.key+' '+m.name)&&/temperature/i.test(m.name))));
    const demand=measurements.find(m=>m.key==='heating_demand'&&fresh(m)&&demandLevel(m.value)!==null);
    const zone=d.zones?.length===1?home?.zones?.find(z=>z.id===d.zones[0].id):null;
    const zoneFresh=zone&&home.cache_at>0&&home.cache_at<=now&&now-home.cache_at<=300&&zone.connectivity==='ONLINE'&&!zone.data_stale;
    const off=enabled&&zoneFresh&&zone.power==='OFF';
    const model={connectivity,provider_enabled:enabled,temperature:enabled?temperature?.value:null,heating_demand:enabled?demand?.value:null,power:off?'OFF':demand?'ON':null};
    let state=zoneTileState(model),glyph=statusIcon(state,model);
    const hap=d.hap&&typeof d.hap==='object'?d.hap:(d.standalone_hap?d:null);
    const localFresh=field=>{const v=hap?.field_observed_at?.[field]??hap?.observed_at,t=typeof v==='number'?v:Date.parse(v)/1000;return !hap?.missing&&Number.isFinite(t)&&t>0&&t<=now&&now-t<300;};
    if(enabled&&connectivity==='ONLINE'&&!demand&&!off&&hap&&localFresh('heating_state')&&[0,1].includes(hap.heating_state)){
        const localOff=localFresh('target_state')&&hap.target_state===0;
        state=localOff?'off':hap.heating_state===1?'local-heating':'satisfied';
        glyph=icon(localOff?'snowflake':hap.heating_state===1?'flame':'thermometer',localOff?'Local HAP · Off':hap.heating_state===1?'Local HAP · Heating active (percentage unavailable)':'Local HAP · Heating inactive (percentage unavailable)');
    }
    // Measurement-only sensors show availability, not a fictional 0% demand.
    if(state==='unknown'&&connectivity==='ONLINE'&&enabled&&temperature&&category==='Temperature sensor'&&!measurements.some(m=>m.key==='heating_demand')){
        state='measurement';glyph=icon('thermometer','Temperature available');
    }
    glyph.classList.add('device-climate-status','device-climate-'+state);
    if(demand&&enabled&&connectivity==='ONLINE'&&!off)glyph.setAttribute('aria-label',(demand.source?demand.source+' · ':'')+glyph.getAttribute('aria-label'));
    const label=glyph.getAttribute('aria-label');const title=document.createElementNS(glyph.namespaceURI,'title');title.textContent=label;glyph.prepend(title);
    return glyph;
}
function renderDeviceTile(device,home=null){

        const state=deviceConnectivity(device),card=node('article','','room device-card');
        const heading=node('div','','device-card-heading'),info=node('div'),name=deviceTypeName(device);
        const label=device.name&&device.name!==device.serial?device.name:device.room_name||device.zones?.map(z=>z.name).join(' · ')||name;info.append(node('h3',label));if(label!==name)info.append(node('small',name));
        const glyph=icon(deviceGlyph(device),name);if(state==='Offline')glyph.classList.add('state-alert');const emblem=node('span','','device-emblem');const thumbnail=deviceThumbnail(device);emblem.append(thumbnail||glyph);if(thumbnail)thumbnail.onerror=()=>emblem.replaceChildren(glyph);heading.append(emblem,info,node('span','›','device-chevron'));card.append(heading);
        const primary=renderPrimaryMeasurements(device,home,undefined,true);if(primary.childElementCount)card.append(primary);
        const bottom=node('div','','device-card-status'),connection=node('span','','state-'+(state==='Offline'?'alert':state==='Online'?'normal':'unknown')),battery=node('span','','state-'+(lowBattery(device)?'warning':'unknown'));
        connection.append(icon(state==='Online'?'wifi':state==='Offline'?'wifi-off':'unknown',state),document.createTextNode(state.toUpperCase()));bottom.append(connection);if(lowBattery(device)){battery.append(icon('battery-low','Battery'),document.createTextNode(device.battery));bottom.append(battery);}const climateStatus=deviceClimateStatus(device,home);if(climateStatus){bottom.classList.add('has-climate-status');bottom.append(climateStatus);}card.append(bottom);
        if(device.connection_at){const stamp=new Date(device.connection_at);if(Number.isFinite(stamp.getTime()))card.title='Last connection: '+stamp.toLocaleString();}
        card.setAttribute('aria-label',label+', '+state);if(home)attachDevicePopup(card,device,home);return card;

}

/** Request a fresh provider snapshot and redraw local inventory. */
$('dashboard-refresh').onclick = async () => {
    if (busy || !sessionActive) return;
    busy = true;
    const current = generation;
    $('dashboard-refresh').disabled = true;
    $('dashboard-refresh').setAttribute('aria-busy','true');
    try {
        if (userRole !== 'admin') { if(await loadInventory(true)){resolveNotification('manual-refresh');setNotification('refresh-complete','info','system','Refresh complete','Cached application data refreshed.');} return; }
        const {data:accounts}=await request('/api/v1/providers');
        const errors=[];
        for (const account of accounts.filter(a=>a.connected && a.enabled!==false)) {
            if(current!==generation) return;
            try { if(account.connection_type==='local'){await rawRequest('/api/v1/providers/'+encodeURIComponent(account.id)+'/local','POST',{action:'refresh'});continue;}const {data:status}=await request(providerPath('status',account.id)); await request(providerPath(status.allow_force_discovery?'force':'refresh',account.id),'POST'); }
            catch(e) { errors.push(account.name+': '+e.message); }
        }
        if(errors.length) throw Error(errors.join('; '));
        resolveNotification('manual-refresh');setNotification('refresh-complete','info','system','Refresh complete','Provider refresh completed successfully.');
    } catch (error) {
        if (current === generation) setNotification('manual-refresh','warning','system','Refresh failed',error.message);
    } finally {
        if(current===generation){$('dashboard-refresh').disabled=false;$('dashboard-refresh').removeAttribute('aria-busy');if(userRole==='admin')await loadInventory(true);}
        busy = false;
    }
};

/** Poll local data only; cloud requests are handled separately. */
setInterval(() => {
    if (sessionActive && !busy && !pendingWrites && !document.hidden && (!$('dashboard').hidden || !$('topology').hidden || !$('notifications').hidden || $('entity-dialog').open)) {
        loadInventory();
    }
    if (sessionActive && !busy && !pendingWrites && !document.hidden && !$('providers').hidden) tadoStatus();
    if(sessionActive&&!busy&&!pendingWrites&&!document.hidden&&$('dashboard').hidden&&$('topology').hidden&&$('providers').hidden&&$('notifications').hidden&&!$('entity-dialog').open)void refreshNotificationHealth();
    if(topologyAllowed()&&!busy&&!pendingWrites&&!document.hidden&&!$('topology').hidden&&!topologyBusy&&!topologyDrag&&!$('entity-dialog').open&&!$('app-action-dialog').open&&!$('topology-drop-dialog').open&&!topologyDoc?.nodes.some(n=>n.id===topologySelected)&&!document.activeElement?.closest('#topology-tree, #device-list, #topology-assignment-filters'))loadTopology();
}, 5000);

// Refresh visible audit history for changes from other API clients; never overwrite configuration edits.
setInterval(() => {
    if (!sessionActive || busy || pendingWrites || document.hidden) return;
    if (!$('audit').hidden && !auditHasMorePages(false)) loadAudit(false);
    if ($('entity-dialog').open && detailTab === 'audit' && !auditHasMorePages(true)) loadAudit(true);
    if ($('entity-dialog').open && detailTab === 'topology' && !topologyBusy && !topologyDrag) refreshPopupTopology();
}, 60000);

function auditHasMorePages(entity) {
    return $(entity ? 'entity-audit-events' : 'audit-events').dataset.paginated === 'true';
}

/** Populate report choices without resetting the selected entity. */
function updatePerformanceEntities(homes) {
    const select = $('performance-entity');
    const previous = select.value;
    select.replaceChildren();
    for (const home of homes) {
        for (const [kind, entities] of [['zone', home.zones], ['device', home.devices]]) {
            for (const entity of entities) {
                const id = kind === 'zone' ? entity.id : entity.serial;
                if (!id) continue;
                const option = node('option', `${home.name} · ${kind} · ${entity.name ?? entity.type + ' ' + id}`);
                option.value = JSON.stringify([kind, home.id, id]);
                select.append(option);
            }
        }
    }
    if(popupRoom){select.value='';return;}
    if ([...select.options].some(option => option.value === previous)) select.value = previous;
    else if ($('entity-dialog').open&&!popupRoom){if(popupDevice)select.value='';else closeEntity();}
}

/** Clear historical chart pixels when signing out or changing reports. */
function clearPerformanceChart() {
    const canvas = $('performance-chart');
    $('trend-audit-events').replaceChildren();
    canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
}

/** Draw real observations on independent temperature and humidity axes. */
let trendReport = null, trendKind = '', reportSequence = 0, reportPending = false;
const trendVisible = {trend_temperature:true, trend_target:true, humidity:true, trend_demand:true, trend_power_demand:true, historical:true, band:true, audit:true, forecast:true};
function drawTrendAudit(report,ctx,x,top,bottom,legend) {
    const list=$('trend-audit-events'); list.replaceChildren();
    if (!canAudit() || !report.audit || (popupRoom&&!roomAdvancedHistory)) return;
    const button=node('button','Audit events','trend-audit'); button.title='Markers indicate observation time'; button.type='button';
    button.setAttribute('aria-pressed',String(trendVisible.audit));
    button.onclick=()=>{trendVisible.audit=!trendVisible.audit;drawPerformance(report,trendKind);}; legend.append(button);
    if (!trendVisible.audit) return;
    if(report.audit.error){list.append(node('p','Audit unavailable: '+report.audit.error));return;}
    list.append(node('h3','Recent events','detail-section-title'),node('p','Audit markers show observation time.','field-help'));
    ctx.strokeStyle='#d58b40';ctx.lineWidth=1;ctx.setLineDash([3,3]);
    for(const event of report.audit.events){const at=Number(event.observed_at);if(!Number.isFinite(at)||at<report.start||at>report.end)continue;ctx.beginPath();ctx.moveTo(x(at),top);ctx.lineTo(x(at),bottom);ctx.stroke();list.append(renderAuditEvent(event,trendKind==='device',true));}
    ctx.setLineDash([]);
    if(!report.audit.events.length)list.append(node('p','No audit events in this period.'));
    if(report.audit.next_cursor)list.append(node('p','Showing the latest 100 audit events. Select a shorter period for more detail.'));
}
const trendSeries = [['trend_temperature','Temperature','#7cb8e8'],['trend_target','Setpoint','#8cc9a6'],['humidity','Humidity','#c3a0e9'],['trend_demand','Tado demand','#d79145'],['trend_power_demand','Calculated demand','#319d83'],['band','Tolerance','#65a882']];
let forecastHorizon=4;
function drawPerformance(report, kind) {
    trendReport = report; trendKind = kind;
    if (detailTab !== 'graphs'&&!roomAdvancedHistory) return;
    const canvas = $('performance-chart'), ctx = canvas.getContext('2d');
    const width = Math.max(240, canvas.clientWidth), height = Math.max(240, canvas.clientHeight);
    const ratio = window.devicePixelRatio || 1;
    canvas.width = Math.round(width * ratio); canvas.height = Math.round(height * ratio);
    ctx.scale(ratio, ratio);
    const left = 42, right = width - 42, top = 24, bottom = height - 34;
    const forecast = kind==='zone' ? report.temperature_forecast : null;
    const future = forecast?.hours?.filter(p=>Number.isFinite(p.temperature_c)) || [];
    const showForecast = trendVisible.forecast && future.length>0;
    const historical=(report.forecast_history||[]).filter(p=>p.hours===forecastHorizon).sort((a,b)=>a.at-b.at);
    const chartEnd = showForecast ? report.end+4*3600 : report.end;
    const x = at => left + (at - report.start) / (chartEnd - report.start) * (right-left);
    const points = report.points.filter(p => p.at >= report.start);
    ctx.font = '12px sans-serif'; ctx.fillStyle = getComputedStyle(canvas).color;
    for (let i=0;i<=4;i++) {
        const at = report.start + (chartEnd-report.start)*i/4;
        ctx.textAlign = i===0?'left':i===4?'right':'center';
        const label=i===4?(showForecast?'+4h':'Now'):(report.end-report.start>86400?new Date(at*1000).toLocaleDateString([], {day:'numeric',month:'short'}):new Date(at*1000).toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}));
        ctx.fillText(label, x(at), height-8);
    }
    ctx.textAlign='left';
    const legend=$('trend-legend'), values=$('trend-values'), forecastSummary=$('trend-forecast-summary'); legend.replaceChildren(); values.replaceChildren(); forecastSummary.replaceChildren(); forecastSummary.hidden=true;
    if (kind === 'device') {
        for(let i=0;i+1<points.length;i++) {const a=points[i],b=points[i+1];ctx.fillStyle=b.at-a.at>180||!a.state||!b.state?'#89949d':a.state==='online'?'#299764':'#dc6262';ctx.fillRect(x(a.at),top+30,x(b.at)-x(a.at),40);}
        legend.textContent='Green: online · Red: offline · Grey: unknown'; drawTrendAudit(report,ctx,x,top,bottom,legend); return;
    }
    const temperatures=points.flatMap(p=>[p.trend_temperature,p.trend_target,p.trend_target==null?null:p.trend_target-report.lower,p.trend_target==null?null:p.trend_target+report.upper]).filter(Number.isFinite);
    if(trendVisible.historical) temperatures.push(...historical.map(p=>p.temperature_c).filter(Number.isFinite));
    if(showForecast) temperatures.push(...future.map(p=>p.temperature_c),forecast.baseline_temperature_c);
    const humidities=points.map(p=>p.humidity).filter(Number.isFinite);
    const min=temperatures.length?Math.floor(temperatures.reduce((a,b)=>Math.min(a,b),Infinity))-0.5:0, max=temperatures.length?Math.ceil(temperatures.reduce((a,b)=>Math.max(a,b),-Infinity))+0.5:30;
    const hmin=!trendVisible.trend_demand&&!trendVisible.trend_power_demand&&!trendVisible.historical&&!showForecast&&humidities.length?Math.max(0,Math.floor(Math.min(...humidities)/5)*5-5):0, hmax=!trendVisible.trend_demand&&!trendVisible.trend_power_demand&&!trendVisible.historical&&!showForecast&&humidities.length?Math.min(100,Math.ceil(Math.max(...humidities)/5)*5+5):100;
    const y=v=>bottom-(v-min)/(max-min)*(bottom-top), yh=v=>bottom-(v-hmin)/(hmax-hmin)*(bottom-top);
    ctx.fillStyle='#7cb8e8';ctx.fillText('°C',4,12);ctx.fillStyle=(trendVisible.trend_demand||trendVisible.trend_power_demand||trendVisible.historical||showForecast)?getComputedStyle(canvas).color:'#c3a0e9';ctx.fillText((trendVisible.trend_demand||trendVisible.trend_power_demand||trendVisible.historical||showForecast)?'%':'%RH',right+4,12);
    for(let i=0;i<=6;i++){const py=top+(bottom-top)*i/6;ctx.strokeStyle='#89949d33';ctx.beginPath();ctx.moveTo(left,py);ctx.lineTo(right,py);ctx.stroke();ctx.fillStyle='#7cb8e8';ctx.textAlign='right';ctx.fillText((max-(max-min)*i/6).toFixed(1),left-5,py+4);ctx.fillStyle=(trendVisible.trend_demand||trendVisible.trend_power_demand||trendVisible.historical||showForecast)?getComputedStyle(canvas).color:'#c3a0e9';ctx.textAlign='left';ctx.fillText((hmax-(hmax-hmin)*i/6).toFixed(0),right+5,py+4);}
    if(trendVisible.band) for(let i=0;i+1<points.length;i++){const a=points[i],b=points[i+1];if(a.trend_target==null||b.trend_target==null||b.at-a.at>180)continue;ctx.fillStyle='#29976433';ctx.fillRect(x(a.at),y(a.trend_target+report.upper),x(b.at)-x(a.at),y(a.trend_target-report.lower)-y(a.trend_target+report.upper));}
    for(const [field,originalLabel,color] of trendSeries){
        const label=(popupRoom||report.device_report)&&field==='trend_demand'?'Thermostat demand':popupRoom&&field==='trend_power_demand'?'Effective room demand':report.device_report&&field==='trend_power_demand'?'Calculated estimate':originalLabel;
        const button=node('button',label);button.type='button';button.classList.add('trend-'+field);button.setAttribute('aria-pressed',String(trendVisible[field]));button.onclick=()=>{trendVisible[field]=!trendVisible[field];drawPerformance(report,kind);};legend.append(button);
        if(field==='band'||((field==='trend_demand'||field==='trend_power_demand')&&!trendVisible[field]))continue;
        const last=points.at(-1), currentFields={trend_temperature:'temperature',trend_target:'target_temperature',humidity:'humidity',trend_demand:'heating_demand',trend_power_demand:'calculated_estimate'}, v=report.device_report?(report.current?.[currentFields[field]]??null):last&&report.end-last.at<=180?last[field]:null;
        const item=node('div');item.append((field==='trend_demand'||field==='trend_power_demand')?demandIcon(v):icon(field==='humidity'?'droplet':field==='trend_target'?'target':'thermometer',label),node('strong',v==null?'—':v.toFixed(field==='humidity'||(field==='trend_demand'||field==='trend_power_demand')?0:1)+(field==='humidity'||(field==='trend_demand'||field==='trend_power_demand')?'%':'°C')),node('small',field==='trend_temperature'?(report.device_report?'Device temperature':'Room temperature'):field==='trend_target'?'Target temperature':label));if(popupRoom&&!report.device_report&&field==='trend_temperature'){const mark=roomCorrectionMark({temperature:v,uncorrected_temperature:last?.uncorrected_temperature,temperature_correction:last?.temperature_correction});if(mark)item.querySelector('strong').append(mark);}item.classList.add('trend-'+field);values.append(item);
        if(!trendVisible[field])continue;
        const scale=field==='humidity'||(field==='trend_demand'||field==='trend_power_demand')?yh:y;ctx.strokeStyle=color;ctx.fillStyle=color;ctx.lineWidth=2;ctx.setLineDash(field==='trend_target'?[5,4]:[]);
        for(let i=0;i<points.length;i++){const a=points[i],b=points[i+1];if(!Number.isFinite(a[field]))continue;ctx.fillRect(x(a.at)-1,scale(a[field])-1,2,2);if(!b||!Number.isFinite(b[field])||b.at-a.at>180)continue;ctx.beginPath();ctx.moveTo(x(a.at),scale(a[field]));if(field==='trend_target'||(field==='trend_demand'||field==='trend_power_demand'))ctx.lineTo(x(b.at),scale(a[field]));ctx.lineTo(x(b.at),scale(b[field]));ctx.stroke();}ctx.setLineDash([]);
    }
    if(report.device_report){for(const [label,v] of [['Uptime',report.availability?.availability_percentage],['Time in range',report.metrics?.tir_percentage]]){const item=node('div');item.append(icon('chart',label),node('strong',formatValue(v,'%')),node('small',label));values.append(item);}const note=node('small','Device observations · calculated estimate is diagnostic only','field-help');legend.append(note);}
    if(!report.device_report){const historicalToggle=node('button','Historical temperature / demand'); historicalToggle.style.color='#a78bfa'; historicalToggle.type='button'; historicalToggle.setAttribute('aria-pressed',String(trendVisible.historical)); historicalToggle.onclick=()=>{trendVisible.historical=!trendVisible.historical;drawPerformance(report,kind);}; legend.append(historicalToggle);
    const horizon=node('select'); horizon.setAttribute('aria-label','Historical forecast horizon'); for(let h=1;h<=4;h++){const option=node('option',h+'h ahead');option.value=String(h);horizon.append(option);} horizon.value=String(forecastHorizon);horizon.onchange=()=>{forecastHorizon=Number(horizon.value);drawPerformance(report,kind);};legend.append(horizon);}
    function drawPrediction(series,field,scale,color){ctx.strokeStyle=color;ctx.fillStyle=color;ctx.lineWidth=2;ctx.setLineDash([4,4]);let prev=null;for(const p of series){if(!Number.isFinite(p[field])){prev=null;continue;}ctx.fillRect(x(p.at)-2,scale(p[field])-2,4,4);if(prev&&p.at-prev.at<=1800){ctx.beginPath();ctx.moveTo(x(prev.at),scale(prev[field]));ctx.lineTo(x(p.at),scale(p[field]));ctx.stroke();}prev=p;}ctx.setLineDash([]);}
    if(trendVisible.historical){drawPrediction(historical,'temperature_c',y,'#a78bfa');drawPrediction(historical,'power_demand',yh,'#e879f9');}
    if(showForecast){const series=forecast.hours||[];ctx.strokeStyle='#f472b6';ctx.lineWidth=2;ctx.setLineDash([5,4]);let prev=null;for(const p of series){if(!Number.isFinite(p.power_demand)){prev=null;continue;}ctx.fillStyle='#f472b6';ctx.fillRect(x(p.at)-2,yh(p.power_demand)-2,4,4);if(prev){ctx.beginPath();ctx.moveTo(x(prev.at),yh(prev.power_demand));ctx.lineTo(x(p.at),yh(p.power_demand));ctx.stroke();}prev=p;}ctx.setLineDash([]);}
    if (forecast) {
        const button=node('button','Forecast (4h)','trend-forecast'); button.type='button'; button.setAttribute('aria-pressed',String(trendVisible.forecast)); button.onclick=()=>{trendVisible.forecast=!trendVisible.forecast;drawPerformance(report,kind);}; legend.append(button);
        if(trendVisible.forecast){
            forecastSummary.hidden=false;
            forecastSummary.append(node('h3','Expected room temperature','detail-section-title'));
            const grid=node('div','','forecast-grid');
            for(let hour=1;hour<=4;hour++){
                const point=forecast.hours?.find(p=>p.hours===hour), item=node('div','','trend-forecast');
                item.append(node('small','+'+hour+'h'+(hour===4?' · Expected in 4h':'')),node('strong',formatValue(point?.temperature_c,'°C')),node('small',formatValue(point?.power_demand,'%')+' calculated demand')); grid.append(item);
            }
            forecastSummary.append(grid,node('p','Dashed purple: historical temperature · magenta: historical calculated demand · pink: future calculated demand.','field-help'));
            if(!future.length)forecastSummary.append(node('p',forecast.reason||'Forecast unavailable','field-help'));
            forecastSummary.title=forecast.assumption||'';
        }
        if(showForecast){
            ctx.fillStyle='#44c7ce10';ctx.fillRect(x(report.end),top,right-x(report.end),bottom-top);
            ctx.strokeStyle='#89949d';ctx.lineWidth=1;ctx.beginPath();ctx.moveTo(x(report.end),top);ctx.lineTo(x(report.end),bottom);ctx.stroke();
            ctx.strokeStyle=getComputedStyle(canvas).getPropertyValue('--forecast-color').trim()||'#a5d6c7';ctx.lineWidth=2;ctx.setLineDash([6,4]);ctx.beginPath();const anchor=Math.max(report.start,forecast.observation_at); const baseline=forecast.baseline_temperature_c+(forecast.rate_c_per_hour||0)*(anchor-forecast.observation_at)/3600;ctx.moveTo(x(anchor),y(baseline));
            for(const p of future)ctx.lineTo(x(p.at),y(p.temperature_c));ctx.stroke();ctx.setLineDash([]);
            ctx.fillStyle=getComputedStyle(canvas).getPropertyValue('--forecast-color').trim()||'#a5d6c7';ctx.textAlign='center';ctx.fillText('Now',x(report.end),top-7); const last=future.at(-1);ctx.beginPath();ctx.arc(x(last.at),y(last.temperature_c),3,0,2*Math.PI);ctx.fill();ctx.textAlign='right';ctx.fillText(last.temperature_c.toFixed(1)+'°',Math.min(right,x(last.at))-4,Math.max(top+12,y(last.temperature_c)-8));
        }
    }
    drawTrendAudit(report,ctx,x,top,bottom,legend);
}
/** Expand the trend inside the modal, including browsers without fullscreen support. */
function setTrendFull(on) {
    $('entity-dialog').classList.toggle('trend-fullscreen',on);
    $('trend-full').textContent=on?'×':'⛶';
    $('trend-full').setAttribute('aria-label',on?'Exit fullscreen trend':'Fullscreen trend');
    if(trendReport) requestAnimationFrame(()=>{if(trendReport)drawPerformance(trendReport,trendKind);});
}
$('trend-full').onclick=()=>setTrendFull(!$('entity-dialog').classList.contains('trend-fullscreen'));
window.addEventListener('resize',()=>{if(trendReport&&$('entity-dialog').open&&(detailTab==='graphs'||roomAdvancedHistory))drawPerformance(trendReport,trendKind);});
function updateTrendPeriods(){for(const b of $('trend-periods').children)b.setAttribute('aria-pressed',String(b.dataset.minutes===$('performance-days').value));}
for(const option of $('performance-days').options){const b=node('button',({15:'15m',30:'30m',60:'1h',360:'6h',720:'12h',1440:'24h',10080:'7d',43200:'30d'})[option.value]);b.type='button';b.dataset.minutes=option.value;b.onclick=()=>{$('performance-days').value=option.value;updateTrendPeriods();loadPerformance();};$('trend-periods').append(b);}
updateTrendPeriods();
setInterval(()=>{if(sessionActive&&!document.hidden&&$('entity-dialog').open&&(detailTab==='graphs'||roomAdvancedHistory)&&!reportPending)loadPerformance();},60000);
/** Fetch a tenant-scoped report with independently adjustable tolerances. */
async function loadPerformance() {
    const current = generation;
    const selected = $('performance-entity').value;
    if ((!selected&&!popupRoom&&!popupDevice?.serial) || !sessionActive) return;
    const ref=popupDevice;let [kind, home, id] = popupRoom?['zone',popupRoom.home_id,popupRoom.id]:ref?.serial?['device',ref.homeId||'',ref.serial]:JSON.parse(selected);
    const result = $('performance-result');
    const sequence = ++reportSequence;
    const revision = detailRevision;
    reportPending = true;
    $('trend-status').textContent = 'Updating…';
    try {
        const query = new URLSearchParams({kind, home, id, minutes: $('performance-days').value, comfort_minimum: $('comfort-minimum').value, settling: String(Number($('settling').value) * 60), ...(advanced && $('tolerance-scope').value === 'entity' ? {lower: $('performance-lower').value, upper: $('performance-upper').value} : {})});
        const deviceQuery=new URLSearchParams({serial:id,minutes:$('performance-days').value});if(ref?.homeId)deviceQuery.set('home_id',ref.homeId);if(ref?.device?.provider_account_id)deviceQuery.set('account_id',ref.device.provider_account_id);
        const {data} = await request(popupRoom?'/api/v1/rooms/'+encodeURIComponent(id)+'/history?minutes='+encodeURIComponent($('performance-days').value):ref?.serial?'/api/v1/devices/history?'+deviceQuery:'/api/v1/performance?' + query);
        if (sequence !== reportSequence || current !== generation || revision !== detailRevision || selected !== $('performance-entity').value || !$('entity-dialog').open) return;
        if(detailTab==='graphs' && canAudit()&&!popupRoom&&(!ref||ref.homeId)){
            try {const auditQuery=new URLSearchParams({scope:kind,home,id,from:String(Math.floor(data.start)),to:String(Math.ceil(data.end))});
                const auditResponse=await request('/api/v1/audit?'+auditQuery);data.audit=auditResponse.data;
            }catch(error){data.audit={error:error.message};}
            if(sequence!==reportSequence||current!==generation||revision!==detailRevision||selected!==$('performance-entity').value||!$('entity-dialog').open||detailTab!=='graphs')return;
        }
        if(data.device_report&&data.thermal)kind='zone';
        const m = data.metrics;
        const percent = value => value == null ? 'N/A' : value.toFixed(2) + '%';
        const duration = seconds => `${Math.floor(seconds / 3600)}h ${Math.floor(seconds % 3600 / 60)}m ${seconds % 60}s`;
        result.replaceChildren(node('h3', kind === 'zone' ? 'Temperature regulation' : 'Device availability'));
        if (kind === 'zone') {
            const total = m.in_range + m.below + m.above;
            for (const [label, seconds] of [['Time in range', m.in_range], ['Below range', m.below], ['Above range', m.above]]) {
                result.append(node('p', `${label}: ${percent(total ? 100 * seconds / total : null)} · ${duration(seconds)}`));
            }
            result.append(node('p', 'Chart: blue = temperature, green = setpoint, shaded green = tolerance band.'));
        } else {
            result.append(node('p', 'Availability: ' + percent(m.availability_percentage)), node('p', 'Online: ' + duration(m.online)), node('p', 'Offline: ' + duration(m.offline)), node('p', 'Observed state since: ' + (data.observed_since == null ? 'Unknown' : new Date(data.observed_since * 1000).toLocaleString())));
        }
        if (m.coverage_percentage < 95) result.append(node('p', 'Low evaluation coverage: results may not represent the selected period.', 'performance-warning'));
        if (kind === 'zone') result.append(node('p', 'Observed inactive / low-target time: ' + duration(m.inactive_seconds)), node('p', 'Other excluded / unknown time: ' + duration(m.unclassified_seconds)));
        result.append(node('p', 'Evaluation coverage: ' + percent(m.coverage_percentage)), node('p', 'Excluded / unknown: ' + duration(m.unknown_seconds)));
        if(data.device_report&&data.thermal)result.append(node('p','Uptime: '+percent(data.availability.availability_percentage)),node('p','Online: '+duration(data.availability.online)),node('p','Offline: '+duration(data.availability.offline)));
        const r = data.regulation;
        const number = (v, unit) => v == null ? 'N/A' : v.toFixed(3) + ' ' + unit;
        if (r && kind === 'zone') {
            for (const [label, value, unit] of [['MAE', r.mae_c, '°C'], ['RMSE', r.rmse_c, '°C'], ['Bias', r.bias_c, '°C'], ['Maximum positive deviation', r.overshoot_c, '°C'], ['Maximum negative deviation', r.undershoot_c, '°C'], ['IAE', r.iae_c_hours, '°C·h'], ['ISE', r.ise_c2_hours, '°C²·h'], ['Steady-state TIR', r.steady_tir_percentage, '%'], ['Mean heating demand (valid tracking)', r.mean_heating_demand_percentage, '%']]) result.append(node('p', label + ': ' + number(value, unit)));
            result.append(node('p', 'Steady-state evaluated: ' + duration(r.steady_seconds)));
        } else if (r) {
            result.append(node('p', 'Observed failures: ' + r.observed_failures), node('p', 'Completed repairs: ' + r.completed_repairs), node('p', 'Observed MTTR: ' + number(r.mttr_seconds == null ? null : r.mttr_seconds / 60, 'min')), node('p', 'Mean observed failure interval: ' + number(r.mean_failure_interval_seconds == null ? null : r.mean_failure_interval_seconds / 3600, 'h')));
        }
        const cards = node('div', '', 'performance-kpis');
        for (const paragraph of [...result.querySelectorAll('p')]) {
            if (paragraph.classList.contains('performance-warning') || paragraph.textContent.startsWith('Chart:')) continue;
            const text = paragraph.textContent;
            const split = text.indexOf(': ');
            if (split < 0) continue;
            const card = node('div', '', 'performance-kpi');
            card.append(node('span', text.slice(0, split)), node('strong', text.slice(split + 2)));
            cards.append(card);
            paragraph.remove();
        }
        result.append(cards);
        renderPerformanceSummary(result,data,kind);
        if(popupRoom&&$('entity-dialog').classList.contains('room-advanced-performance')){
            const columns=node('div','','room-performance-columns'),overview=node('div','','room-performance-overview'),details=node('div','','room-performance-details');
            const heading=result.querySelector('h3:first-child'),cards=result.querySelector('.performance-kpis:not(.sample-statistics)'),detailHeading=cards?.previousElementSibling,footer=result.querySelector('.detail-footer');
            for(const el of [...result.children]){if(el===heading||el===footer)continue;if(el===cards||el===detailHeading)details.append(el);else overview.append(el);}
            columns.append(overview,details);result.replaceChildren(heading,columns,footer);
        }
        drawPerformance(data, kind);
        $('trend-status').textContent = 'Live · 60s';
    } catch (error) {
        if (sequence === reportSequence && current === generation && revision === detailRevision) { result.textContent = error.message; $('trend-status').textContent = error.message; }
    } finally { if(sequence===reportSequence) reportPending=false; }
}


/** Shared arc presentation; keep the underlying report metrics unchanged. */
function renderPerformanceSummary(result,data,kind){
    const m=data.metrics, total=kind==='zone'?m.in_range+m.below+m.above:0;
    const value=kind==='zone'?(total?100*m.in_range/total:null):m.availability_percentage;
    const summary=node('div','','performance-summary'), gauge=node('div','','performance-gauge');
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 280 192');svg.setAttribute('aria-hidden','true');
    for(const active of [false,true]){if(active&&value==null)continue;const path=document.createElementNS(svg.namespaceURI,'path');path.setAttribute('d','M45 167 A115 115 0 1 1 235 167');path.setAttribute('class',active?'gauge-active':'gauge-track');if(active){path.setAttribute('pathLength','100');path.setAttribute('stroke-dasharray',Math.max(0,Math.min(100,value))+' 100');}svg.append(path);}
    const center=node('div','','gauge-center');center.append(node('small',kind==='zone'?'Time in range':'Availability'),node('strong',value==null?'N/A':value.toFixed(1)+'%'),node('small',kind==='zone'?'Within configured tolerance':'Observed connectivity'));gauge.append(svg,center);summary.append(gauge);
    if(kind==='zone'){
        summary.append(node('p','Tolerance −'+data.lower.toFixed(1)+'°C / +'+data.upper.toFixed(1)+'°C','field-help'));
        const bar=node('div','','range-bar'), legend=node('div','','range-legend');
        for(const [label,seconds,cls] of [['Below range',m.below,'below'],['In range',m.in_range,'within'],['Above range',m.above,'above']]){const pct=total?100*seconds/total:null;const segment=node('span','','range-'+cls);segment.style.width=(pct??0)+'%';bar.append(segment);const stat=node('div','','range-'+cls);stat.append(node('strong',pct==null?'N/A':pct.toFixed(1)+'%'),node('small',label));legend.append(stat);}
        summary.append(bar,legend);
        const observed=data.points.filter(p=>p.at>=data.start&&p.at<=data.end).map(p=>p.trend_temperature).filter(Number.isFinite), stats=node('div','','performance-kpis sample-statistics');
        const values=observed.length?[observed.reduce((a,b)=>a+b,0)/observed.length,observed.reduce((a,b)=>Math.min(a,b),Infinity),observed.reduce((a,b)=>Math.max(a,b),-Infinity)]:[null,null,null];
        const sampled=[['Average (samples)',values[0]],['Minimum (samples)',values[1]],['Maximum (samples)',values[2]],['Average deviation (MAE)',data.regulation?.mae_c]];
        for(const [label,v] of sampled){const card=node('div','','performance-kpi');card.append(node('span',label),node('strong',v==null?'N/A':v.toFixed(2)+'°C'));stats.append(card);}
        for(const [label,seconds] of [['Evaluated time',total],['Excluded time',m.unknown_seconds]]){const card=node('div','','performance-kpi');card.append(node('span',label),node('strong',Math.floor(seconds/3600)+'h '+Math.floor(seconds%3600/60)+'m'));stats.append(card);}
        summary.append(node('h3','Temperature statistics','detail-section-title separated'),stats);
    }
    result.insertBefore(summary,result.children[1]||null);
    const cards=result.querySelector('.performance-kpis:not(.sample-statistics)');if(cards)result.insertBefore(node('h3','Detailed statistics','detail-section-title separated'),cards);
    result.append(node('p',kind==='zone'?'Unknown and inactive periods are excluded from TIR.':'Unknown periods are excluded from availability.','detail-footer'));
}
/** Draw the selected tolerance range around the actual current target. */
function updateToleranceVisual(){
    const container=$('tolerance-visual');container.replaceChildren();
    const target=JSON.parse($('entity-control').dataset.snapshot||'{}').target_temperature;
    const lower=Number($('performance-lower').value),upper=Number($('performance-upper').value);
    const valid=Number.isFinite(target)&&$('performance-lower').value!==''&&$('performance-upper').value!==''&&Number.isFinite(lower)&&Number.isFinite(upper)&&lower>=0&&upper>=0&&lower<=5&&upper<=5;
    const graphic=node('div','','tolerance-graphic');graphic.append(node('strong',Number.isFinite(target)?'Target '+target.toFixed(1)+'°C':'Target unavailable'));
    const bar=node('div','','tolerance-bar');for(const cls of ['below','within','above'])bar.append(node('span','','range-'+cls));graphic.append(bar);
    const boundaries=node('div','','tolerance-boundaries');boundaries.append(node('span',valid?(target-lower).toFixed(1)+'°':'—'),node('span',valid?(target+upper).toFixed(1)+'°':'—'));graphic.append(boundaries);
    const legend=node('div','','range-legend');for(const [label,cls] of [['Below','below'],['In range','within'],['Above','above']])legend.append(node('small',label,'range-'+cls));graphic.append(legend);container.append(graphic);
    for(const b of $('tolerance-scopes').children)b.setAttribute('aria-pressed',String(b.dataset.scope===$('tolerance-scope').value));
}
for(const [value,label] of [['entity','Room'],['home','Home'],['tenant','Tenant']]){const b=node('button',label);b.type='button';b.dataset.scope=value;b.onclick=()=>{$('tolerance-scope').value=value;$('tolerance-scope').onchange();};$('tolerance-scopes').append(b);}
for(const id of ['performance-lower','performance-upper'])$(id).addEventListener('input',updateToleranceVisual);
for(const [index,name] of ['thermometer','chart','layers'].entries()){const title=$('entity-config').querySelectorAll('h3')[index];title.prepend(icon(name,title.textContent));}

/** Read or persist the selected tolerance scope without changing historical samples. */
let toleranceReadSequence = 0, toleranceAppliedSequence = 0;
async function loadSavedTolerance(run = false, action = 'GET') {
    if(popupRoom||popupDevice?.serial){if(run)await loadPerformance();return;}
    const sequence = action === 'GET' ? ++toleranceReadSequence : toleranceReadSequence;
    const selected = $('performance-entity').value;
    if (!selected || !sessionActive) return;
    const [kind, home, id] = JSON.parse(selected);
    if (kind === 'device' && action !== 'GET') return;
    const level = $('tolerance-scope').value;
    const scope = level === 'entity' ? kind : level;
    const query = new URLSearchParams({scope, home: scope === 'tenant' ? '' : home, id: level === 'entity' ? id : ''});
    const current = generation;
    const revision = detailRevision;
    const status = $('tolerance-status');
    const controls = ['tolerance-load', 'tolerance-save', 'tolerance-reset'].map($);
    controls.forEach(control => control.disabled = true);
    try {
        const body = action === 'reset' ? {inherit: true} : {lower: Number($('performance-lower').value), upper: Number($('performance-upper').value)};
        if (action === 'save' && (!$('performance-lower').value || !$('performance-upper').value)) throw new Error('Enter both tolerances');
        const {data} = await request('/api/v1/performance/settings?' + query, action === 'GET' ? 'GET' : 'PUT', action === 'GET' ? undefined : body);
        if (current !== generation || revision !== detailRevision || selected !== $('performance-entity').value || level !== $('tolerance-scope').value || (action === 'GET' && sequence !== toleranceReadSequence)) return;
        if (action === 'GET' || toleranceAppliedSequence <= sequence) {
            if (action === 'GET') toleranceAppliedSequence = sequence;
            $('performance-lower').value = data.lower;
            $('performance-upper').value = data.upper;
            status.textContent = (action === 'GET' ? 'Loaded' : 'Saved') + ' · source: ' + data.source;
            updateToleranceVisual();
        } else {
            status.textContent = status.textContent.replace(/^Loaded/, 'Saved');
        }
        if (run) await loadPerformance();
    } catch (error) {
        if (current === generation && revision === detailRevision) status.textContent = error.message;
        if (run && current === generation && revision === detailRevision) { $('performance-lower').value = '0.2'; $('performance-upper').value = '0.2'; await loadPerformance(); }
    } finally {
        controls.forEach(control => control.disabled = false);
        $('tolerance-save').disabled = $('tolerance-reset').disabled = userRole !== 'admin';
    }
}
$('tolerance-load').onclick = () => loadSavedTolerance();
$('tolerance-save').onclick = () => loadSavedTolerance(false, 'save');
$('tolerance-reset').onclick = () => loadSavedTolerance(false, 'reset');
$('tolerance-scope').onchange = () => {updateToleranceVisual();loadSavedTolerance();};
$('performance-entity').onchange = () => {
    $('tolerance-scope').value = 'entity';
    loadSavedTolerance(true);
};

/** User interface preference is independent of the server-side role. */
let advanced = false, userRole = '', detailTab = 'control', detailRevision = 0;
function applyMode() {
    if(userRole!=='admin')advanced=false;
    $('interface-mode').hidden = !sessionActive || $('navigation').hidden || userRole!=='admin';
    setHeaderIcon('interface-mode','layers',advanced ? 'User mode' : 'Advanced mode');
    for (const b of document.querySelectorAll('[data-page]')) b.hidden = (!advanced && !['dashboard','notifications'].includes(b.dataset.page)) || (b.dataset.page === 'audit' && !canAudit());
    $('measurement-open').hidden = !advanced || !sessionActive;
    if (!advanced) { clearTopology(); closeMeasurements(); if($('notifications').hidden)showPage('dashboard'); }
}
async function readMode(current) {
    const {data} = await request('/api/v1/user/preferences');
    if (current !== generation) return;
    loadDashboardPreference(data.user_id);loadDevicePreference(data.user_id);
    userRole = data.role;
    advanced = userRole==='admin' && data.interface_mode === 'advanced';
}
$('interface-mode').onclick = async () => {
    if(userRole!=='admin')return;
    const current = generation;
    const button = $('interface-mode');
    button.disabled = true;
    try {
        const {data} = await request('/api/v1/user/preferences', 'PUT', {interface_mode: advanced ? 'user' : 'advanced'});
        if (current !== generation) return;
        advanced = userRole==='admin' && data.interface_mode === 'advanced';
        closeEntity();
        applyMode();
    } catch (error) { if (current === generation) $('status').textContent = error.message; }
    finally { button.disabled = false; }
};
/** Provide keyboard-accessible tile navigation without nested controls. */
function attachEntity(card, kind, home, entity) {
    card.tabIndex = 0;
    card.setAttribute('role', 'button');
    card.classList.add('entity-tile');
    card.onclick = () => openEntity(kind, home, entity);
    card.onkeydown = event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); card.click(); }
    };
}
function attachDevicePopup(card,device,home=null){
    card.tabIndex=0;card.setAttribute('role','button');card.classList.add('entity-tile');
    card.onclick=e=>{if(!e.target.closest('summary,details,button,input,select,a'))openDevicePopup(device,home);};
    card.onkeydown=e=>{if(e.target===card&&(e.key==='Enter'||e.key===' ')){e.preventDefault();card.click();}};
}
function openDevicePopup(device,home=null){
    popupRoom=null;roomActionMessage='';$('entity-room-config').hidden=true;
    const serial=device.serial;
    if(!home&&serial&&!device.standalone_hap&&!device.local_provider){const matches=pageHomes.filter(h=>(!device.cloud_homes?.length||device.cloud_homes.some(x=>String(x.id)===String(h.id)))&&h.devices?.some(d=>d.serial===serial));if(matches.length===1)home=matches[0];}
    const actual={...device,...(home?.devices?.find(d=>d.serial===serial)||{}),type:device.device_type||device.type,online:deviceConnectivity(device)==='Online'?true:deviceConnectivity(device)==='Offline'?false:null};
    const option=home&&serial?JSON.stringify(['device',home.id,serial]):'';
    const hasHistory=option&&[...$('performance-entity').options].some(o=>o.value===option);
    if(hasHistory&&!$('entity-dialog').open)openEntity('device',home,actual);
    else if(hasHistory){$('performance-entity').value=option;renderEntityControl('device',actual);}
    else{detailRevision++;$('performance-entity').value='';$('entity-title').textContent=device.name||deviceTypeName(device);renderEntityControl('device',actual);if(!$('entity-dialog').open)$('entity-dialog').showModal();}
    const picture=$('entity-device-picture'),thumb=deviceThumbnail(actual);picture.replaceChildren(thumb||icon(deviceGlyph(actual),deviceTypeName(actual)));picture.hidden=false;if(thumb)thumb.onerror=()=>picture.replaceChildren(icon(deviceGlyph(actual),deviceTypeName(actual)));
    popupDevice={serial,id:device.id,homeId:home?.id,device:actual,bridge:!!home&&actual.type==='IB01'};popupTopologyExpanded=false;popupTopologyClosed.clear();
    $('entity-topology').replaceChildren();$('entity-device-name').replaceChildren();renderEntityControl('device',actual);showDetail('control');
    if(topologyAllowed()) refreshPopupTopology();
}
async function refreshPopupTopology(){
    const ref=popupDevice;if(!ref||!topologyAllowed())return;
    const panel=$('entity-topology');if(!panel.children.length)panel.append(node('p','Loading topology…','muted'));
    const ok=await loadTopology();if(popupDevice!==ref)return;
    if(!ok&&!topologyBusy){const status=panel.querySelector('.linked-topology-status');if(status)status.textContent='Topology refresh failed';else panel.replaceChildren(node('p','Topology could not be loaded.','muted'),topoButton('Retry',refreshPopupTopology));}
}
function popupIconButton(glyph,label,action){const b=topoButton('',action);b.classList.add('popup-topology-icon');b.title=label;b.setAttribute('aria-label',label);b.append(icon(glyph,label));return b;}
function renderLinkedTopology(){
    if(!popupDevice||!topologyAllowed()||!topologyDoc||!$('entity-dialog').open)return;
    const panel=$('entity-topology'),namePanel=$('entity-device-name');
    const oldList=panel.querySelector('.popup-assigned-scroll'),oldTree=panel.querySelector('.popup-location-scroll');
    const listTop=oldList?.scrollTop||0,treeTop=oldTree?.scrollTop||0;
    const d=topologyDoc.devices.find(x=>popupDevice.id&&x.id===popupDevice.id)||topologyDoc.devices.find(x=>popupDevice.serial&&x.serial===popupDevice.serial);
    panel.replaceChildren();
    if(!d){namePanel.replaceChildren();panel.append(node('p','Device not available in topology.','muted'));return;}
    // Preserve the existing device-name editor separately from the assignment view.
    if(!namePanel.querySelector('input')||namePanel.dataset.device!==d.id){
        const name=node('input');name.value=d.name||d.serial||'';name.maxLength=150;name.setAttribute('aria-label','Device name');
        namePanel.dataset.device=d.id;namePanel.replaceChildren(node('label','Device name'),name,topoButton('Save name',()=>topologyWrite({op:'physical_device_name',id:d.id,name:name.value})));
    }
    const shell=node('div','','popup-topology-layout');shell.classList.toggle('expanded',popupTopologyExpanded);
    const assigned=node('div','','popup-assigned-pane');assigned.append(node('h3','Assigned to ('+d.assignments.length+')'));
    const list=node('div','','popup-assigned-scroll');const grid=node('div','','popup-assigned-grid');
    const currentLinks=new Set(d.assignments);
    for(const id of currentLinks){
        const loc=topologyDoc.nodes.find(n=>n.id===id);if(!loc)continue;
        const tile=node('article','','popup-assignment-tile');const head=node('div','','popup-assignment-heading');
        head.append(node('strong',loc.name),popupIconButton('trash','Remove link to '+topologyPath(id),()=>topologyWrite({op:'physical_unassign',id:d.id,from:id})));tile.append(head,node('small',topologyPath(loc.parent)||'Home-wide assignment','muted'));grid.append(tile);
    }
    const expand=()=>{popupTopologyExpanded=!popupTopologyExpanded;renderLinkedTopology();panel.querySelector('.popup-location-toggle')?.focus();};
    if(!currentLinks.size){const empty=node('div','','popup-assignment-empty');empty.append(node('p','No assignments','muted'),topoButton('+ Add assignment',()=>{if(!popupTopologyExpanded)expand();}));grid.append(empty);}
    list.append(grid);assigned.append(list);
    topoDrop(assigned,data=>data.kind==='popup-location'&&data.device===d.id&&!currentLinks.has(data.id)&&topoLocations(d).some(n=>n.id===data.id),data=>topoAssign(d,data.id));
    shell.append(assigned);
    const available=node('div','','popup-location-pane');
    const toggle=topoButton(popupTopologyExpanded?'›':'‹',expand);toggle.classList.add('popup-location-toggle');toggle.setAttribute('aria-expanded',String(popupTopologyExpanded));toggle.setAttribute('aria-label',popupTopologyExpanded?'Collapse available locations':'Expand available locations');toggle.title=toggle.getAttribute('aria-label');
    const heading=node('div','','popup-location-heading');heading.append(node('h3',popupTopologyExpanded?'Available locations':'Available homes / floors / rooms'),toggle);available.append(heading);
    if(popupTopologyExpanded){
        const tree=node('div','','popup-location-scroll');tree.setAttribute('aria-label','Available homes / floors / rooms');
        function branch(parent,depth){for(const loc of topologyDoc.nodes.filter(n=>n.parent===parent)){
            const row=node('div','','popup-location-row');row.dataset.locationId=loc.id;row.style.setProperty('--depth',String(depth));
            const children=topologyDoc.nodes.some(n=>n.parent===loc.id);
            if(children){const closed=popupTopologyClosed.has(loc.id);const fold=topoButton(closed?'›':'⌄',()=>{if(closed)popupTopologyClosed.delete(loc.id);else popupTopologyClosed.add(loc.id);renderLinkedTopology();});fold.classList.add('popup-location-fold');fold.setAttribute('aria-label',(closed?'Expand ':'Collapse ')+topologyPath(loc.id));fold.setAttribute('aria-expanded',String(!closed));row.append(fold);}else row.append(node('span','','popup-location-indent'));
            const label=node('span','','popup-location-label');label.append(icon(loc.type==='home'?'house':loc.type==='floor'?'layers':'door',loc.type),node('span',loc.name));row.append(label);
            if(currentLinks.has(loc.id)){const check=node('span','✓','popup-location-check');check.setAttribute('aria-label','Already assigned');check.title='Already assigned';row.append(check);}
            else if(topoCanAssign(d,loc)){const add=topoButton('+',()=>topoAssign(d,loc.id));add.classList.add('popup-topology-icon');add.setAttribute('aria-label','Add link to '+topologyPath(loc.id));add.title=add.getAttribute('aria-label');row.append(add,topoGrip());topoDrag(row,{kind:'popup-location',id:loc.id,device:d.id});}
            tree.append(row);if(children&&!popupTopologyClosed.has(loc.id))branch(loc.id,depth+1);
        }}branch(null,0);if(!topologyDoc.nodes.length)tree.append(node('p','No locations configured.','muted'));available.append(tree);
    }
    shell.append(available);panel.append(shell);
    const footer=node('div','','popup-topology-footer');const status=node('span','','linked-topology-status');status.setAttribute('role','status');footer.append(status,node('span','Live · 60s','muted'));panel.append(footer);
    list.scrollTop=listTop;const tree=available.querySelector('.popup-location-scroll');if(tree)tree.scrollTop=treeTop;
}
function restoreRoomWorkspace(){
    roomAdvancedHistory=false;const dialog=$('entity-dialog'),report=$('performance');if(report.parentElement!==dialog)dialog.insertBefore(report,$('entity-audit'));dialog.classList.remove('room-advanced-workspace','room-advanced-performance');$('entity-tabs').hidden=false;
}
function closeEntity() {
    restoreRoomWorkspace();roomConfigEditor=null;
    popupRoom=null;roomActionMessage='';$('entity-room-config').hidden=true;$('entity-room-config').replaceChildren();
    popupDevice=null;$('entity-notifications').hidden=true;$('entity-notifications').replaceChildren();delete $('entity-notifications').dataset.signature;$('device-notification-tab-icon').replaceChildren();$('device-notification-tab-icon').hidden=true;$('entity-tile').hidden=true;$('entity-tile').replaceChildren();$('entity-device-picture').hidden=true;$('entity-device-picture').replaceChildren();$('entity-raw').hidden=true;$('entity-raw').replaceChildren();popupTopologyExpanded=false;popupTopologyClosed.clear();$('entity-connections').hidden=true;$('entity-connections').replaceChildren();$('entity-topology').hidden=true;$('entity-topology').replaceChildren();$('entity-device-name').hidden=true;$('entity-device-name').replaceChildren();
    detailRevision++;
    trendReport=null; setTrendFull(false); $('trend-legend').replaceChildren(); $('trend-values').replaceChildren(); $('trend-forecast-summary').replaceChildren(); $('trend-forecast-summary').hidden=true;
    if ($('entity-dialog').open) $('entity-dialog').close();
    $('entity-control').replaceChildren();
    $('entity-audit-events').replaceChildren(); $('entity-audit-more').hidden = true;
    $('performance-result').replaceChildren();
    clearPerformanceChart();
}
async function guardRoomConfiguration(action) {
    const editor=roomConfigEditor;
    if(popupRoom&&detailTab==='configuration'&&editor){
        if(editor.saving())return;
        if(editor.dirty()){
            const current=generation,revision=detailRevision;
            const answer=await appDialog({kind:'warning',context:'Room configuration',title:'Unsaved changes',message:'Your room settings have not been saved. Discard these changes?',action:'Discard changes'});
            if(!answer||current!==generation||revision!==detailRevision||roomConfigEditor!==editor)return;
        }
    }
    action();
}
$('entity-close').onclick = ()=>void guardRoomConfiguration(closeEntity);
$('entity-dialog').addEventListener('cancel', event => { event.preventDefault(); void guardRoomConfiguration(closeEntity); });
/** Open the selected entity; unsupported physical writes remain disabled. */
function openEntity(kind, home, entity) {
    popupRoom=null;roomActionMessage='';$('entity-room-config').hidden=true;
    popupDevice=null;$('entity-notifications').hidden=true;$('entity-notifications').replaceChildren();delete $('entity-notifications').dataset.signature;$('device-notification-tab-icon').replaceChildren();$('device-notification-tab-icon').hidden=true;$('entity-tile').hidden=true;$('entity-tile').replaceChildren();$('entity-device-picture').hidden=true;$('entity-device-picture').replaceChildren();$('entity-raw').hidden=true;$('entity-raw').replaceChildren();popupTopologyExpanded=false;popupTopologyClosed.clear();$('entity-connections').hidden=true;$('entity-connections').replaceChildren();$('entity-topology').hidden=true;$('entity-topology').replaceChildren();$('entity-device-name').hidden=true;$('entity-device-name').replaceChildren();
    detailRevision++;
    const id = kind === 'zone' ? entity.id : entity.serial;
    if (!id) return;
    $('performance-entity').value = JSON.stringify([kind, home.id, id]);
    if (!$('performance-entity').value) return;
    $('entity-title').textContent = entity.name ?? entity.type ?? id;
    $('tolerance-scope').value = 'entity';
    $('performance-lower').value = '0.2'; $('performance-upper').value = '0.2';
    $('comfort-minimum').value = '10'; $('settling').value = '30';
    $('tolerance-status').textContent = '';
    renderEntityControl(kind, entity);
    $('entity-dialog').showModal();
    showDetail('control');
}
/** Redraw the selected entity without resetting its dialog, tab or report options. */
function renderEntityControl(kind, entity) {
    const panel = $('entity-control');
    panel.replaceChildren();
    delete panel.dataset.editPending;
    delete panel.dataset.controlLocked;
    panel.dataset.snapshot = JSON.stringify(entity);
    $('entity-dialog').classList.toggle('zone-detail',kind==='zone');
    if (kind === 'zone') { renderThermostat(panel, entity); renderRoomMeasurements(panel,entity); }
    else renderDeviceOverview(panel,entity);
}

function refreshOpenEntity(homes, force, command) {
    if(popupRoom)return;
    if (!$('entity-dialog').open) return;
    const selected = $('performance-entity').value;
    if (!selected) return;
    const [kind, homeId, id] = JSON.parse(selected);
    const home = homes.find(item => item.id === homeId);
    const entity = home && (kind === 'zone' ? home.zones : home.devices).find(item => (kind === 'zone' ? item.id : item.serial) === id);
    if (!entity) return;
    const panel = $('entity-control');
    const ownCommand = kind === 'zone' && command && command.body?.zone_id === id;
    if ((panel.dataset.editPending || panel.dataset.controlLocked) && !ownCommand) return;
    if (!force && panel.dataset.snapshot === JSON.stringify(entity)) return;
    $('entity-title').textContent = entity.name ?? entity.type ?? id;
    renderEntityControl(kind, entity);
    if(detailTab==='configuration')updateToleranceVisual();
    if (ownCommand) {
        const status = panel.querySelector('.dial-note');
        if (status) status.textContent = command.data?.status === 'verified' ? 'Confirmed' : 'Unconfirmed — reopen room to check';
        if (command.data?.status !== 'verified') {
            panel.querySelectorAll('button,input').forEach(button => button.disabled = true);
            panel.dataset.controlLocked = 'true'; // preserve the unconfirmed-command lock until the room is reopened
        }
    }
}
/** Only advanced mode exposes analysis and configuration. */
async function renderRawDevice(refreshMessage=''){
    const ref=popupDevice,rev=detailRevision,panel=$('entity-raw');panel.replaceChildren(node('p','Loading cached responses…','muted'));if(!ref)return;
    try{const {data}=await rawRequest('/api/v1/devices/raw?serial='+encodeURIComponent(ref.serial)+(ref.device?.local_provider&&ref.device.provider_account_id?'&account_id='+encodeURIComponent(ref.device.provider_account_id):ref.homeId?'&home_id='+encodeURIComponent(ref.homeId):''));if(ref!==popupDevice||rev!==detailRevision)return;panel.replaceChildren();const sources=data.sources||[];if(ref.device?.local_provider&&ref.device.provider_account_id){const bar=node('div','','device-filters'),refresh=node('button','↻ Refresh','page-secondary'),feedback=node('p',refreshMessage,'muted local-refresh-status');feedback.setAttribute('role','status');refresh.onclick=async()=>{await refreshLocalProvider(ref.device.provider_account_id,refresh,feedback);if(ref===popupDevice&&rev===detailRevision)await renderRawDevice(feedback.textContent);};bar.append(refresh,feedback);panel.append(bar);if(data.last_attempt)panel.append(node('p','Last attempt: '+new Date(data.last_attempt*1000).toLocaleString()+' · Last valid measurements: '+(data.last_success?new Date(data.last_success*1000).toLocaleString():'Never')+(data.last_error?' · '+data.last_error:''),'muted'));}if(!sources.length){panel.append(node('p','No cached raw information available yet.','muted'));return;}const pick=node('select'),search=node('input'),out=node('pre','','device-raw-output'),tree=node('div','','device-raw-tree'),mode=node('select'),copy=node('button','Copy JSON','page-secondary'),download=node('button','Download JSON','page-secondary'),meta=node('p','','muted');pick.setAttribute('aria-label','Data source');sources.forEach((s,i)=>pick.append(new Option(s.source,String(i))));search.placeholder='Search raw data';search.setAttribute('aria-label','Search raw data');mode.append(new Option('JSON text','text'),new Option('Expandable tree','tree'));if(ref.device?.local_provider==='homey_p1')mode.append(new Option('Received telegram / bytes','telegram'));mode.setAttribute('aria-label','Raw data view');const selected=()=>sources[Number(pick.value)||0],text=()=>JSON.stringify(selected().payload,null,2);const telegram=()=>{const p=selected().payload||{};return p.diagnostics?.received_text||p.diagnostics?.received_hex||p.last_received?.text||p.last_received?.hex||p.telegram||'No payload received';};const draw=()=>{const s=selected(),t=mode.value==='telegram'?telegram():text(),q=search.value.toLowerCase();meta.textContent='Cached response · '+(s.observed_at?new Date(s.observed_at*1000).toLocaleString():'Timestamp unavailable')+' · known secrets redacted';out.textContent=q?t.split('\n').filter(l=>l.toLowerCase().includes(q)).join('\n')||'No matches':t;out.hidden=mode.value==='tree';tree.hidden=!out.hidden;tree.replaceChildren();if(out.hidden){let count=0;const branch=(key,v,depth)=>{if(++count>3000)return node('span','Display limit reached');if(v&&typeof v==='object'&&depth<16){const d=node('details');d.open=depth<1||!!q;d.append(node('summary',key+' · '+Object.keys(v).length));for(const [k,x] of Object.entries(v))if(!q||JSON.stringify([k,x]).toLowerCase().includes(q))d.append(branch(k,x,depth+1));return d;}return node('div',key+': '+JSON.stringify(v));};tree.append(branch('Response',s.payload,0));}};pick.onchange=search.oninput=mode.onchange=draw;copy.onclick=async()=>{try{await navigator.clipboard.writeText(text());meta.textContent='JSON copied';}catch(e){meta.textContent='Clipboard unavailable; select the JSON text or download it.';}};download.onclick=()=>{const url=URL.createObjectURL(new Blob([text()],{type:'application/json'})),a=node('a');a.href=url;a.download='device-response.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);};const tools=node('div','','device-filters');tools.append(pick,mode,search,copy,download);panel.append(tools,meta,out,tree);draw();}catch(e){if(ref===popupDevice&&rev===detailRevision)panel.replaceChildren(node('p',e.message,'muted'));}
}
function showDetail(tab) {
    if(popupRoom){showRoomDetail(tab);return;}
    $('entity-room-config').hidden=true;
    const selected = $('performance-entity').value;
    const device = !!popupDevice || (selected && JSON.parse(selected)[0] === 'device');
    const localOnly=!!popupDevice && !selected;
    const allowTopology=!!popupDevice&&topologyAllowed();const allowConnections=!!popupDevice?.bridge&&userRole==='admin';
    if ((tab==='notifications'&&!popupDevice)||(tab==='connections'&&!allowConnections)||(tab==='topology'&&!allowTopology) || (tab==='raw'&&(!popupDevice?.serial||userRole!=='admin')) || (localOnly&&!['control','topology','connections','raw','tile','graphs','metrics','notifications'].includes(tab)) || (!advanced && ['metrics','configuration'].includes(tab)) || (tab === 'audit' && !canAudit()) || (device && tab === 'configuration')||(tab==='tile'&&(!popupDevice?.serial||userRole!=='admin'))) tab = 'control';
    detailTab = tab;
    $('entity-dialog').classList.toggle('control-view',tab==='control'&&!device);
    $('entity-dialog').dataset.view = tab;
    detailRevision++;
    for (const b of document.querySelectorAll('[data-detail]')) {
        b.hidden = (b.dataset.detail==='notifications'&&!popupDevice)||(b.dataset.detail==='connections'&&!allowConnections)||(b.dataset.detail==='topology'&&!allowTopology) || (b.dataset.detail==='raw'&&(!popupDevice?.serial||userRole!=='admin')) || (localOnly&&!['control','topology','connections','raw','tile','graphs','metrics','notifications'].includes(b.dataset.detail)) || (!advanced && ['metrics','configuration'].includes(b.dataset.detail)) || (b.dataset.detail === 'audit' && !canAudit()) || (device && b.dataset.detail === 'configuration')||(b.dataset.detail==='tile'&&(!popupDevice?.serial||userRole!=='admin'));
        if (b.dataset.detail === 'control') b.textContent = device ? 'Overview' : 'Control';
        b.setAttribute('aria-pressed', String(b.dataset.detail === tab));
    }
    $('entity-control').hidden = tab !== 'control';
    $('entity-topology').hidden=tab!=='topology'||!allowTopology;
    $('entity-device-name').hidden=tab!=='control'||!allowTopology;
    $('entity-connections').hidden=tab!=='connections';if(tab==='connections')renderBridgeConnections();$('entity-raw').hidden=tab!=='raw';if(tab==='raw')renderRawDevice();$('performance').hidden = ['control','audit','topology','connections','raw','tile','notifications'].includes(tab);$('entity-tile').hidden=tab!=='tile';if(tab==='tile')renderTileConfiguration();
    $('entity-notifications').hidden=tab!=='notifications';renderDeviceNotifications();
    $('entity-audit').hidden = tab !== 'audit';
    if (tab === 'audit') loadAudit(true);
    $('entity-config').hidden = tab !== 'configuration';
    $('trend-toolbar').hidden = tab === 'configuration';
    $('trend-full').hidden = tab !== 'graphs';
    if(tab==='configuration') updateToleranceVisual();
    if(tab==='graphs') {trendReport=null;clearPerformanceChart();$('trend-legend').replaceChildren();$('trend-values').replaceChildren();$('trend-forecast-summary').hidden=true;$('trend-audit-events').replaceChildren();}
    if(tab !== 'graphs') setTrendFull(false);
    $('report-note').hidden = tab !== 'configuration';
    $('performance-result').hidden = tab !== 'metrics';
    $('trend-view').hidden = tab !== 'graphs';
    if (tab === 'configuration') {loadSavedTolerance();loadPredictionSettings();}
    if (tab === 'metrics') $('performance-result').replaceChildren(node('p','Loading performance…','muted'));
    if (tab === 'graphs' || tab === 'metrics') loadSavedTolerance(true);
}
for (const b of document.querySelectorAll('[data-detail]')) b.onclick = () => {if(b.dataset.detail!==detailTab)void guardRoomConfiguration(()=>showDetail(b.dataset.detail));};
$('performance-days').onchange = () => {updateTrendPeriods();loadPerformance();};
const initialKey = urlKey();
if (initialKey !== null) connect(initialKey);
else {
    const current = generation;
    request('/api/v1/session').then(() => { if (current === generation) { sessionActive = true; return load(); } }).catch(() => {});
}
/** Compact mobile navigation uses the existing controls, not duplicate actions. */
const mobileMenu = $('mobile-menu');
function closeMobileMenu() { document.body.classList.remove('menu-open'); mobileMenu.setAttribute('aria-expanded', 'false'); }
mobileMenu.onclick = () => { const open = document.body.classList.toggle('menu-open'); mobileMenu.setAttribute('aria-expanded', String(open)); };
for (const button of document.querySelectorAll('.global-header .actions button, #navigation button')) button.addEventListener('click', closeMobileMenu);
document.addEventListener('keydown', event => { if (event.key === 'Escape') closeMobileMenu(); });


/** Audit is restricted to authorized advanced operators; the API checks roles independently. */
function canAudit() { return advanced && ['admin','operator'].includes(userRole); }
/** Describe recorded settings and requests without implying unverified changes. */
function auditChange(event) {
    const before = event.before || {}, after = event.after || {};
    if(event.action==='provider_settings')return 'Synchronization settings updated · '+(after.name||'Provider')+' · '+after.daily_request_limit+' requests/day · '+after.minimum_refresh_interval+' s';
    if(event.action==='topology_change'){
        const op=({add:'Entity added',edit:'Entity edited',delete:'Entity removed',group_home:'Home grouped as floor',link:'Assignment saved',unlink:'Assignment removed',import:'Provider inventory imported',physical_add:'Location created',physical_edit:'Location edited',physical_move:'Location moved / reordered',physical_duplicate:'Location duplicated',physical_delete:'Location removed',physical_assign:'Device assigned',physical_unassign:'Device unassigned',physical_device_name:'Device renamed',physical_import_rooms:'Provider rooms imported',physical_channel:'Measurement assigned',physical_channel_remove:'Measurement unassigned'})[after.operation]||'Topology updated';
        const names=[...(after.nodes||[]),...(before.nodes||[])].map(n=>n.name).filter(Boolean);
        const links=(after.links?.length?after.links:before.links)||[];
        const assignments=links.map(l=>(l.from_name||l.from)+' → '+(l.to_name||l.to)+(l.role?' ('+l.role+')':''));
        const labels=[...new Set([...names,...assignments])];
        return op+(labels.length?' · '+labels.slice(0,4).join(', '):'')+' · revision '+after.revision;
    }
    const temperature = value => value == null ? 'unknown' : Number(value) + '°C';
    const mode = value => ({MANUAL:'Manual', TIMER:'Timed override', TADO_MODE:'Until next schedule change', manual:'Manual', permanent:'Manual', timer:'Timed override', schedule:'Schedule', off:'Off', heat:'Heating', ON:'On', OFF:'Off'})[value] || value || 'Schedule';
    if (event.action === 'command_intent') {
        if (after.mode === 'manual') return 'Requested ' + temperature(after.temperature) + ' (' + (after.override === 'schedule' ? 'Until next schedule change' : mode(after.override || after.mode)) + (after.minutes ? ', ' + after.minutes + ' min' : '') + ')';
        return 'Requested ' + (after.mode ? mode(after.mode) : 'setting change');
    }
    if (event.action === 'command_result' && event.outcome !== 'verified') return 'Command not confirmed';
    if (event.action === 'tolerance_reset') return 'Reset temperature tolerances to defaults';
    const changes = [];
    for (const [field, label, format] of [
        ['target','Target temperature',temperature], ['target_temperature','Target temperature',temperature],
        ['power','Heating',mode], ['termination','Control mode',mode], ['mode','Control mode',mode],
        ['lower','Lower tolerance',temperature], ['upper','Upper tolerance',temperature],
        ['online','Connectivity',v=>v===true?'Online':v===false?'Offline':'Unknown'], ['battery','Battery',v=>v??'Unknown']
    ]) {
        if (!Object.hasOwn(after, field)) continue;
        const old = before[field], next = after[field];
        if (old === next || (old != null && next != null && String(old) === String(next))) continue;
        changes.push(label + ': ' + (Object.hasOwn(before, field) ? format(old) + ' → ' : '') + format(next));
    }
    const description = changes.join('; ');
    if (event.action === 'command_result') return description ? description + ' (confirmed)' : 'Command confirmed (no recorded change)';
    if (event.action === 'tolerance_save') return description || 'Saved temperature tolerances';
    return description || ({device_observed:'Device state changed',setting_observed:'Setting change detected',simulator_setpoint:'Simulator target updated',simulator_mode:'Simulator mode updated'})[event.action] || 'Audit event: ' + String(event.action).replaceAll('_',' ');
}

/** Render the same compact, accessible disclosure in every audit view. */
function renderAuditEvent(event, associatedDevice, styled = false, itemContextGlobal = false) {
    const item = node('article','','audit-event');
    const disclosure = node('details','');
    const summary = node('summary','');
    const origin = ({gateway_webapp:'WebApp',gateway_api:'Gateway API',external_provider:'External provider',unknown:'Unknown origin'})[event.origin] ?? event.origin;
    const actor = event.actor_id == null ? 'Actor unknown' : (event.actor_name || 'User ' + event.actor_id);
    const time = new Date(Number(event.event_at ?? event.observed_at)*1000).toLocaleString(undefined,{timeZoneName:'short'});
    const entityKey = JSON.stringify([event.entity_scope,event.home_id,event.entity_id]);
    const option = [...$('performance-entity').options].find(option => option.value === entityKey);
    const target = option ? option.textContent.replace(' · zone · ', ' · ').replace(' · device · ', ' · ') : (homeLabels.get(event.home_id) || (event.home_id ? 'Home '+event.home_id : '')) + (event.entity_scope==='home' ? '' : (event.home_id?' · ':'')+event.entity_scope+' '+(event.entity_id||'all'));
    const description = target + ' — ' + auditChange(event);
    const attribution = origin + ' · ' + actor;
    if(styled){
        item.classList.add('audit-card');
        const change=auditChange(event), colon=change.indexOf(': '), title=colon<0?change:change.slice(0,colon)+' changed', value=colon<0?'':change.slice(colon+2);
        const glyph=event.action==='device_observed'?(event.after?.online===false?'wifi-off':'wifi'):change.includes('temperature')?'thermometer':'settings';
        const emblem=node('span','','audit-emblem');emblem.append(icon(glyph,title));
        if(event.after?.online===false||event.outcome==='unconfirmed')item.classList.add('audit-alert');
        const content=node('span','','audit-content'), header=node('span','','audit-card-header');
        header.append(node('strong',title),node('time',new Date(Number(event.event_at??event.observed_at)*1000).toLocaleTimeString()));content.append(header);
        if(itemContextGlobal)content.append(node('span',target,'audit-card-context'));
        if(value)content.append(node('strong',value,'audit-card-value'));
        const attributionRow=node('span','','audit-card-attribution');attributionRow.append(node('span',origin+' · '+actor),node('span',String(event.outcome||'').replace(/^./,c=>c.toUpperCase()),'audit-outcome'));content.append(attributionRow);
        summary.append(emblem,content,node('span','⌄','audit-chevron'));
    }else{
    for (const [cls,value] of [['audit-time',time],['audit-change',description],['audit-originator',attribution]]) {
        const span = node('span',value,cls);
        span.title = value;
        summary.append(span);
    }
    }
    disclosure.append(summary);
    const details = node('div','','audit-detail');
    details.append(node('p',description),node('p',attribution));
    details.append(node('p','Observed: ' + new Date(Number(event.observed_at)*1000).toLocaleString(undefined,{timeZoneName:'short'})));
    details.append(node('p','Action: ' + event.action + ' · Outcome: ' + event.outcome + ' · Confidence: ' + event.confidence));
    if (event.actor_id != null) details.append(node('p','User ID: ' + event.actor_id));
    if (event.api_key_id != null) details.append(node('p','API key ID: ' + event.api_key_id));
    if (event.ip_address) details.append(node('p','IP: ' + event.ip_address));
    if (associatedDevice && event.entity_scope === 'zone') details.append(node('p','Associated room event; not proof of device initiation.','muted'));
    details.append(node('p','Evidence: ' + event.evidence,'muted'));
    if (event.command_id != null) details.append(node('p','Command #' + event.command_id,'muted'));
    if (event.tolerance_id != null) details.append(node('p','Tolerance record #' + event.tolerance_id,'muted'));
    if (event.before !== null || event.after !== null) details.append(node('pre',JSON.stringify({before:event.before,after:event.after},null,2)));
    disclosure.append(details);
    item.append(disclosure);
    return item;
}

/** Group only uniquely correlated observations with their verified result on the same page. */
function groupAuditEvents(events) {
    const key = event => JSON.stringify([event.home_id, event.entity_scope, event.entity_id, event.command_id]);
    const results = new Map();
    for (const event of events) {
        if (event.action === 'command_result' && event.outcome === 'verified' && event.command_id != null) results.set(key(event), event);
    }
    const grouped = new Map();
    const hidden = new Set();
    for (const event of events) {
        if (event.action !== 'setting_observed' || event.confidence !== 'correlated' || event.command_id == null) continue;
        const result = results.get(key(event));
        if (!result) continue;
        if (!grouped.has(result.id)) grouped.set(result.id, []);
        grouped.get(result.id).push(event);
        hidden.add(event.id);
    }
    return events.filter(event => !hidden.has(event.id)).map(event => ({event, observations: grouped.get(event.id) ?? []}));
}

/** Load a bounded page of audit history and ignore responses from superseded views. */
async function loadAudit(entity, cursor = null) {
    if (!canAudit()) return;
    const prefix = entity ? 'entity-audit' : 'audit';
    const panel = $(prefix + '-events'), more = $(prefix + '-more');
    const revision = detailRevision, current = generation;
    const requestId = String(Number(panel.dataset.requestId || 0) + 1);
    panel.dataset.requestId = requestId;
    const valid = () => current === generation && canAudit() && panel.dataset.requestId === requestId
        && (entity ? revision === detailRevision && detailTab === 'audit' && $('entity-dialog').open : !$('audit').hidden);
    const params = new URLSearchParams(cursor ? panel.dataset.auditQuery || '' : '');
    if (entity) {
        const value = $('performance-entity').value;
        if (!value) return;
        const [scope, home, id] = JSON.parse(value);
        params.set('scope',scope); params.set('home',home); params.set('id',id);
    } else if (!cursor) {
        params.set('visible_only','1'); if($('audit-home').value)params.set('home',$('audit-home').value);
        for (const field of ['origin','action','outcome']) {
            const value = $('audit-' + field).value;
            if (value) params.set(field,value);
        }
        const days = Number($('audit-period').value);
        if (days) params.set('from',String(Math.floor(Date.now()/1000)-days*86400));
    }
    if (!cursor) { panel.dataset.auditQuery = params.toString(); panel.dataset.paginated = 'false'; }
    else panel.dataset.paginated = 'true';
    if (cursor) params.set('cursor',cursor);
    more.hidden = true;
    const expanded = new Set([...panel.querySelectorAll('details[open]')].map(item => item.parentElement.dataset.eventId));
    if (!cursor) panel.replaceChildren(node('p','Loading audit history…'));
    try {
        const {data} = await request('/api/v1/audit?' + params.toString());
        if (!valid()) return;
        if (!cursor) {panel.replaceChildren();delete panel.dataset.lastDay;}
        if (!data.events.length && !cursor) panel.append(node('p','No audit events recorded yet.'));
        for (const {event, observations} of groupAuditEvents(data.events)) {
            const associatedDevice = entity && params.get('scope') === 'device';
            const item = renderAuditEvent(event, associatedDevice, true, !entity);
            for (const observation of observations) {
                item.firstElementChild.append(renderAuditEvent(observation, associatedDevice, true, !entity));
            }
            item.dataset.eventId = event.id;
            item.firstElementChild.open = expanded.has(String(event.id));
            {
                const date=new Date(Number(event.event_at??event.observed_at)*1000), day=date.toDateString();
                if(panel.dataset.lastDay!==day){const heading=node('h4',(day===new Date().toDateString()?'Today · ':'')+date.toLocaleDateString(undefined,{day:'numeric',month:'long',year:'numeric'}),'audit-date');panel.append(heading);panel.dataset.lastDay=day;}
            }
            panel.append(item);
        }
        more.hidden = !data.next_cursor;
        more.onclick = () => loadAudit(entity,data.next_cursor);
    } catch (error) {
        if (valid()) panel.append(node('p','Audit unavailable: ' + error.message));
    }
}
$('entity-audit-refresh').onclick = () => loadAudit(true);
$('audit-refresh').onclick = () => loadAudit(false);
for (const field of ['home','period','origin','action','outcome']) $('audit-' + field).onchange = () => loadAudit(false);

function setHeaderIcon(id,glyph,label){const b=$(id);b.replaceChildren(icon(glyph,label));b.title=label;b.setAttribute('aria-label',label);}
for(const [id,glyph,label] of [['dashboard-refresh','refresh','Refresh'],['theme','sun','Switch theme'],['disconnect','logout','Sign out'],['interface-mode','layers','Advanced mode'],['account-open','user','Account settings']])setHeaderIcon(id,glyph,label);

$('provider-add-open').onclick=()=>{if(busy||homeSaving)return;providerForm('add');};

for(const [selector,glyph] of [['#api .api-request h3','terminal'],['#api .response h3','code'],['#api #execute','play'],['#api #copy','copy']]){const element=document.querySelector(selector);element.prepend(icon(glyph,element.textContent.trim()));}

// Optional HAP commissioning. Setup codes never enter logs or persistent browser state.
let hapBusy=false, hapSelected=null, hapLoadedFor=null;
$('provider-cloud-icon').replaceChildren(providerPicture('tado'));
$('provider-cloud-choice').onclick=()=>{if(hapBusy||busy)return;$('provider-choice').hidden=true;$('hap-add-slot').hidden=true;$('provider-name-form').hidden=false;$('cloud-setup-guide').replaceChildren(providerGuide('tado'));$('provider-name').focus();};
$('provider-cloud-back').onclick=()=>{if(!busy)providerForm('add');};
function hapPath(){return providerMode==='add'?'/api/v1/providers/hap':'/api/v1/providers/'+encodeURIComponent(providerAccount)+'/hap';}
function hapCard(b){
    const card=node('div','','hap-card'), title=node('div','','hap-card-text');
    title.append(node('strong',/tado|^IB[0-9]/i.test(b.name||'')?'Tado Internet Bridge':'HomeKit accessory'),node('span',b.name||b.id),node('small',[b.address,b.offline?'Offline':b.owned?'Paired to this provider':b.paired?(b.managed?'Paired to another provider':'Paired externally or credentials missing'):'Available for pairing'].filter(Boolean).join(' · ')));
    card.append(providerPicture(/tado|^IB[0-9]/i.test(b.name||'')?'hap':'generic'),title);return card;
}
async function hapDiscover(){
    if(hapBusy||busy||userRole!=='admin'||(providerMode!=='add'&&!providerAccount))return;
    hapBusy=true;const current=generation,path=hapPath(),valid=()=>current===generation&&$('provider-dialog').open&&path===hapPath();
    hapLoadedFor=path; $('hap-discover').disabled=true;$('hap-message').textContent='Searching for local HomeKit accessories…';$('hap-cards').replaceChildren();$('hap-raw').hidden=true;$('hap-measurements').replaceChildren();
    try{
        const {data}=await (providerMode==='add'?rawRequest(path):rawRequest(path,'POST',{action:'list'}));
        if(!valid())return;
        for(const b of data.filter(b=>providerMode==='add'||b.owned)){const card=hapCard(b),button=node('button',b.owned?'Read accessories':b.managed?'Paired locally':b.paired?'Enroll controller':'Connect','page-primary');button.type='button';button.disabled=!!b.offline||(b.managed&&!b.owned)||(providerMode==='manage'&&homeProviders.find(a=>String(a.id)===String(providerAccount))?.enabled===false);button.onclick=()=>b.owned?hapRead(b):b.paired?hapEnroll(b):hapSelect(b);card.append(button);$('hap-cards').append(card);}
        $('hap-message').textContent=data.length?data.length+' bridge(s) '+(providerMode==='add'?'found':'associated'):'No HomeKit accessories found. Make sure they are powered on and connected to your network.';
    }catch(e){if(valid())$('hap-message').textContent=e.message;}finally{hapBusy=false;$('hap-discover').disabled=false;}
    if(valid()&&providerMode==='manage'){const ids=hapAccounts.get(String(providerAccount))||[];if(ids.length===1&&hapHealth.get(String(providerAccount))?.observed_at)await hapRead({id:ids[0]},true);}
}
function hapSelect(b){if(hapBusy||busy)return;hapSelected=b;$('hap-selected').replaceChildren(...hapCard(b).childNodes);$('hap-setup-guide').replaceChildren(providerGuide(/tado|^IB[0-9]/i.test(b.name||'')?'hap':'generic'));$('hap-name').value=b.name||b.id;$('hap-name-label').hidden=providerMode!=='add';$('hap-pin').value='';$('hap-discovery').hidden=true;$('hap-pair-form').hidden=false;$('hap-message').textContent='';$('hap-raw').hidden=true;$('hap-measurements').replaceChildren();$('hap-pin').focus();}
$('hap-back').onclick=()=>{if(hapBusy)return;hapSelected=null;$('hap-pin').value='';$('hap-pair-form').hidden=true;$('hap-discovery').hidden=false;$('hap-message').textContent='';};
$('hap-pin').oninput=()=>{const d=$('hap-pin').value.replace(/\D/g,'').slice(0,8);$('hap-pin').value=[d.slice(0,3),d.slice(3,5),d.slice(5)].filter(Boolean).join('-');};
$('hap-pair').onclick=async()=>{
    if(hapBusy||busy||!hapSelected||userRole!=='admin')return;
    const pin=$('hap-pin').value;if(!/^\d{3}-\d{2}-\d{3}$/.test(pin)){$('hap-message').textContent='Enter the eight-digit HomeKit code.';return;}
    const target=hapLinkTarget;const adding=providerMode==='add',name=$('hap-name').value.trim(),bridge=hapSelected,current=generation,path=hapPath();
    if(adding&&!name){$('hap-message').textContent='Enter a provider name.';return;}
    hapBusy=true;$('hap-pair').disabled=true;$('hap-pin').value='';$('hap-message').textContent='Connecting to Internet Bridge…';
    let paired=false;
    try{const {data}=await rawRequest(path,'POST',adding?{name,id:bridge.id,pin}:{action:'pair',id:bridge.id,pin});if(current!==generation||!$('provider-dialog').open)return;
        if(adding){providerAccount=String(data.id);hapAccounts.set(providerAccount,[bridge.id]);providerForm('manage',{id:providerAccount,name});$('hap-panel').open=true;await tadoStatus();}
        $('hap-pair-form').hidden=true;$('hap-discovery').hidden=false;paired=true;
    }catch(e){if(current===generation)$('hap-message').textContent=e.message;}finally{hapBusy=false;$('hap-pair').disabled=false;}
    if(paired&&current===generation){if(target){await finishBridgePairing(providerAccount,target);return;}await hapDiscover();await hapRead(bridge); }
};
async function hapRead(b,cached=false){
    if(hapBusy||busy||providerMode==='add')return;
    hapBusy=true;const current=generation,path=hapPath();$('hap-message').textContent='Reading accessories…';$('hap-raw').hidden=true;$('hap-measurements').replaceChildren();
    try{const {data}=await rawRequest(path,'POST',{action:cached?'snapshot':'read',id:b.id});if(current!==generation||path!==hapPath()||!$('provider-dialog').open)return;
        const root=$('hap-measurements');root.append(node('h3',data.bridge_name||b.name||b.id));
        if(data.observed_at)root.append(node('small','Last read: '+new Date(data.observed_at*1000).toLocaleString()));
        for(const a of data.accessories||[]){const card=node('div','','hap-reading');card.append(node('strong',a.cloud_matches?.length===1&&a.cloud_matches[0].zones?.length===1?a.cloud_matches[0].zones[0].name:a.name||a.serial||'Accessory '+a.aid));if(a.serial)card.append(node('small',a.serial+(a.firmware?' · Firmware '+a.firmware:'')));if(a.cloud_matches?.length===1)card.append(node('small',a.cloud_matches[0].zones.map(z=>z.name).join(' · ')));if(a.missing||a.observed_at&&Date.now()/1000-a.observed_at>300)card.append(node('small','Last known data · stale'));if(a.observed_at)card.append(node('small',new Date(a.observed_at*1000).toLocaleString()));const metrics=node('div','','provider-stats');for(const [key,label,unit] of [['temperature','Temperature',' °C'],['target_temperature','Target',' °C'],['humidity','Humidity','%'],['heating_state','Heating state',''],['target_state','Target state',''],['battery','Battery','%']]){if(a[key]===undefined||a[key]===null)continue;const item=node('div');const value=['heating_state','target_state'].includes(key)?({0:'Off',1:'Heating',2:'Cooling'})[a[key]]??'Unknown':String(a[key])+unit;item.append(node('strong',value),node('small',label));metrics.append(item);}card.append(metrics);root.append(card);}
        $('hap-data').textContent=JSON.stringify(data,null,2);$('hap-raw').hidden=false;$('hap-raw').open=false;$('hap-message').textContent=(data.error?'Last read failed; showing last known data. ': '')+(data.accessories?.length?'Accessory measurements received':'No supported accessory measurements returned');
    }catch(e){if(current===generation)$('hap-message').textContent=e.message;}finally{hapBusy=false;}
}
$('hap-discover').onclick=hapDiscover;
$('hap-panel').addEventListener('toggle',()=>{if($('hap-panel').open&&providerMode==='manage'&&!hapBusy&&hapLoadedFor!==hapPath())hapDiscover();});

async function loadPredictionSettings(action='GET') {
    const selected=$('performance-entity').value;if(!selected||!sessionActive)return;
    const [kind,home,id]=JSON.parse(selected);if(kind!=='zone')return;
    const rev=detailRevision, gen=generation, status=$('pred-status');
    const controls=predictionFields.map(k=>$('pred-'+k));controls.forEach(c=>c.disabled=true);$('pred-save').disabled=$('pred-reset').disabled=true;
    try {
        let body={};if(action==='save')for(const k of predictionFields){const el=$('pred-'+k);if(el.type!=='checkbox'&&(!el.value||!el.checkValidity()))throw new Error('Invalid '+k);body[k]=el.type==='checkbox'?el.checked:Number(el.value);}
        const {data}=await request('/api/v1/prediction/settings?'+new URLSearchParams({home,id}),action==='GET'?'GET':'PUT',action==='GET'?undefined:body);
        if(rev!==detailRevision||gen!==generation||selected!==$('performance-entity').value)return;
        for(const k of predictionFields){const el=$('pred-'+k);if(el.type==='checkbox')el.checked=data[k];else el.value=data[k];}status.textContent=action==='GET'?'Loaded':'Saved';
    }catch(e){if(rev===detailRevision&&gen===generation)status.textContent=e.message;}
    finally{if(rev===detailRevision&&gen===generation){controls.forEach(c=>c.disabled=userRole!=='admin');$('pred-save').disabled=$('pred-reset').disabled=userRole!=='admin';}}
}
$('pred-save').onclick=()=>loadPredictionSettings('save');$('pred-reset').onclick=()=>loadPredictionSettings('reset');

/** Browser-account credentials are never stored in localStorage or API Explorer output. */
function clearAccountDialog(){
    const dialog=$('account-dialog');
    if(dialog?.open)dialog.close();
    for(const id of ['account-current','account-new','account-confirm','admin-current','new-user-password','passkey-password'])if($(id))$(id).value='';
    $('account-users')?.replaceChildren();$('passkey-list')?.replaceChildren();$('account-home-options')?.replaceChildren();$('account-identity').textContent='';$('account-message').textContent='';accountProfile=null;
}
function credentialMessage(message){$('account-message').textContent=message;}
async function browserSignIn(path, body){
    const current=generation;
    await rawRequest(path,'POST',body);
    if(current!==generation)return;
    sessionActive=true;key='';await load();
}
$('password-login').onsubmit=async e=>{
    e.preventDefault();if(accountBusy)return;
    const credentials={email:$('login-email').value,password:$('login-password').value,remember:$('remember-login').checked};
    resetAuth();$('login-password').value='';accountBusy=true;$('password-connect').disabled=true;
    try{await browserSignIn('/api/v1/auth/password',credentials);}catch(error){$('status').textContent=error.message;}
    finally{accountBusy=false;$('password-connect').disabled=false;}
};
async function showAccount(){
    if(!sessionActive||accountBusy)return;
    clearAccountDialog();const current=generation;accountBusy=true;
    try{
        const {data}=await rawRequest('/api/v1/user/profile');if(current!==generation||!sessionActive)return;
        accountProfile=data;$('account-identity').textContent=data.email+' · '+data.role;
        $('account-admin').hidden=data.role!=='admin'||!advanced;
        $('account-passkeys').hidden=false;
        const canPasskey=!!data.passkeys_available&&!!window.PublicKeyCredential&&!!navigator.credentials;
        $('passkey-register').hidden=!canPasskey;
        $('passkey-note').textContent=canPasskey?'Use your device’s fingerprint, face recognition, PIN or security key to sign in.':'Passkey enrollment is unavailable for this HTTPS hostname or browser.';
        $('account-dialog').showModal();
        renderAccountHomes();
        if(!$('account-admin').hidden)await loadAccountUsers();
        await loadPasskeys();
    }catch(error){if(current===generation){if($('account-dialog').open)credentialMessage(error.message);else $('status').textContent=error.message;}}
    finally{accountBusy=false;}
}
$('account-open').onclick=showAccount;
$('account-close').onclick=()=>{if(!accountBusy)clearAccountDialog();};
$('account-dialog').addEventListener('cancel',e=>{e.preventDefault();if(!accountBusy)clearAccountDialog();});
$('account-password').onsubmit=async e=>{
    e.preventDefault();if(accountBusy||!accountProfile)return;
    const current=generation, password=$('account-new').value;
    if(password!==$('account-confirm').value){credentialMessage('New passwords do not match');return;}
    const body={current_password:$('account-current').value,password};
    for(const id of ['account-current','account-new','account-confirm'])$(id).value='';accountBusy=true;
    try{await rawRequest('/api/v1/user/password','PUT',body);if(current===generation){resetAuth();$('status').textContent='Password changed. Sign in with your new password.';}}
    catch(error){if(current===generation)credentialMessage(error.message);}finally{accountBusy=false;}
};
function adminConfirmation(){const password=$('admin-current').value;if(!password)throw Error('Enter your administrator password');$('admin-current').value='';return password;}
async function loadAccountUsers(){
    const current=generation;const {data}=await rawRequest('/api/v1/admin/users');if(current!==generation||!accountProfile||!$('account-dialog').open)return;
    const root=$('account-users');root.replaceChildren();
    for(const user of data){
        const card=node('div','','account-user');card.append(node('strong',user.email),node('small',user.role+(user.enabled?' · Enabled':' · Disabled')));
        if(user.id!==accountProfile.id){
            const role=node('select');role.setAttribute('aria-label','Role for '+user.email);
            for(const [value,title] of [['viewer','Viewer'],['operator','Operator'],['admin','Administrator']])role.add(new Option(title,value));role.value=user.role;
            const label=node('label','','account-check'),enabled=node('input');enabled.type='checkbox';enabled.checked=user.enabled;label.append(enabled,document.createTextNode('Enabled'));
            const password=node('input');password.type='password';password.autocomplete='new-password';password.placeholder='New password (optional)';password.setAttribute('aria-label','Reset password for '+user.email);password.minLength=14;password.maxLength=1024;
            const save=node('button','Save changes');save.type='button';save.onclick=async()=>{
                if(accountBusy)return;const gen=generation;let body;
                try{body={current_password:adminConfirmation(),role:role.value,enabled:enabled.checked,...(password.value?{password:password.value}:{})};password.value='';}catch(error){credentialMessage(error.message);return;}
                accountBusy=true;save.disabled=true;
                try{await rawRequest('/api/v1/admin/users/'+encodeURIComponent(user.id),'PUT',body);if(gen===generation){await loadAccountUsers();credentialMessage('User updated');}}
                catch(error){if(gen===generation)credentialMessage(error.message);}finally{accountBusy=false;save.disabled=false;}
            };
            card.append(role,label,password,save);
        }else card.append(node('small','Your account · role and status cannot be changed here'));
        root.append(card);
    }
}
$('account-create').onsubmit=async e=>{
    e.preventDefault();if(accountBusy||accountProfile?.role!=='admin'||!advanced)return;const gen=generation;let body;
    try{body={current_password:adminConfirmation(),email:$('new-user-email').value,password:$('new-user-password').value,role:$('new-user-role').value};$('new-user-password').value='';}catch(error){credentialMessage(error.message);return;}
    accountBusy=true;
    try{await rawRequest('/api/v1/admin/users','POST',body);if(gen===generation){$('new-user-email').value='';$('new-user-role').value='viewer';await loadAccountUsers();credentialMessage('User added');}}
    catch(error){if(gen===generation)credentialMessage(error.message);}finally{accountBusy=false;}
};

/** WebAuthn uses binary browser inputs; the API transports canonical base64url strings. */
function passkeyBinary(value){const s=value.replace(/-/g,'+').replace(/_/g,'/');return Uint8Array.from(atob(s.padEnd(Math.ceil(s.length/4)*4,'=')),c=>c.charCodeAt(0));}
function passkeyEncode(value){const bytes=new Uint8Array(value);let s='';for(const byte of bytes)s+=String.fromCharCode(byte);return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');}
function passkeyOptions(options,create){
    const o={...options,challenge:passkeyBinary(options.challenge)};
    if(create){o.user={...o.user,id:passkeyBinary(o.user.id)};if(o.excludeCredentials)o.excludeCredentials=o.excludeCredentials.map(c=>({...c,id:passkeyBinary(c.id)}));}
    else if(o.allowCredentials)o.allowCredentials=o.allowCredentials.map(c=>({...c,id:passkeyBinary(c.id)}));
    return {publicKey:o};
}
function passkeyPayload(credential,create){
    if(!credential||credential.type!=='public-key')throw Error('No passkey returned');
    const response=credential.response,body={rawId:passkeyEncode(credential.rawId),clientDataJSON:passkeyEncode(response.clientDataJSON)};
    if(create)body.attestationObject=passkeyEncode(response.attestationObject);
    else {body.authenticatorData=passkeyEncode(response.authenticatorData);body.signature=passkeyEncode(response.signature);body.userHandle=response.userHandle?passkeyEncode(response.userHandle):null;}
    return body;
}
async function loadAuthOptions(){
    try{const {data}=await rawRequest('/api/v1/auth/options');$('passkey-connect').hidden=!(data.passkeys_available&&window.PublicKeyCredential&&navigator.credentials);}catch(error){$('passkey-connect').hidden=true;}
}
$('passkey-connect').onclick=async()=>{
    if(accountBusy)return;resetAuth();accountBusy=true;$('passkey-connect').disabled=true;
    const gen=generation;
    try{
        const {data}=await rawRequest('/api/v1/auth/passkey/options','POST');
        const credential=await navigator.credentials.get(passkeyOptions(data.publicKey,false));
        if(gen===generation)await browserSignIn('/api/v1/auth/passkey/finish',{...passkeyPayload(credential,false),remember:$('remember-login').checked});
    }catch(error){if(gen===generation)$('status').textContent=error.name==='NotAllowedError'?'Passkey sign-in cancelled or unavailable':error.message;}
    finally{accountBusy=false;$('passkey-connect').disabled=false;}
};
async function loadPasskeys(){
    const current=generation;const {data}=await rawRequest('/api/v1/user/passkeys');if(current!==generation||!accountProfile||!$('account-dialog').open)return;
    const root=$('passkey-list');root.replaceChildren();if(!Array.isArray(data)||!data.length){root.append(node('p','No registered passkeys','muted'));return;}
    for(const passkey of data){
        const item=node('div','','account-user');item.append(node('strong',passkey.name),node('small','Hostname: '+passkey.rp_id),node('small','Added: '+new Date(Number(passkey.created_at)*1000).toLocaleString()),node('small',passkey.last_used_at?'Last used: '+new Date(Number(passkey.last_used_at)*1000).toLocaleString():'Not used yet'));
        const remove=node('button','Remove passkey');remove.type='button';remove.onclick=async()=>{
            if(accountBusy)return;const password=$('passkey-password').value;if(!password){credentialMessage('Enter your current password');return;}const current=generation;if(!await appDialog({kind:'delete',context:'Account',title:'Remove passkey',message:'Remove this passkey and sign out all browser sessions?',detail:{title:passkey.name,path:passkey.rp_id},action:'Remove passkey'})||current!==generation||accountBusy||!sessionActive||!$('account-dialog').open)return;
            $('passkey-password').value='';accountBusy=true;const gen=generation;
            try{await rawRequest('/api/v1/user/passkeys/'+encodeURIComponent(passkey.id),'DELETE',{current_password:password});if(gen===generation){resetAuth();$('status').textContent='Passkey removed. Sign in again.';}}
            catch(error){if(gen===generation)credentialMessage(error.message);}finally{accountBusy=false;}
        };item.append(remove);root.append(item);
    }
}
$('passkey-register').onsubmit=async e=>{
    e.preventDefault();if(accountBusy||!accountProfile?.passkeys_available)return;
    const password=$('passkey-password').value;if(!password){credentialMessage('Enter your current password');return;}
    const gen=generation,name=$('passkey-name').value;$('passkey-password').value='';accountBusy=true;
    try{
        const {data}=await rawRequest('/api/v1/user/passkeys/options','POST',{current_password:password,name});
        const credential=await navigator.credentials.create(passkeyOptions(data.publicKey,true));
        if(gen!==generation)return;
        await rawRequest('/api/v1/user/passkeys/finish','POST',passkeyPayload(credential,true));
        if(gen===generation){await loadPasskeys();credentialMessage('Passkey registered');}
    }catch(error){if(gen===generation)credentialMessage(error.name==='NotAllowedError'?'Passkey registration cancelled or unavailable':error.message);}
    finally{accountBusy=false;}
};
loadAuthOptions();

function renderAccountHomes(){
    const root=$('account-home-options');root.replaceChildren();
    const homes=new Map();for(const home of pageHomes)homes.set(home.id,home.name);for(const provider of homeProviders)for(const home of provider.homes||[])if(!homes.has(home.id))homes.set(home.id,home.name);
    if(!homes.size){root.append(node('p','No homes discovered yet.','muted'));return;}
    for(const [id,name] of homes){const label=node('label','','account-check'),input=node('input');input.type='checkbox';input.checked=!homePreferences.includes(id);input.onchange=async()=>{
        if(accountBusy){input.checked=!homePreferences.includes(id);return;}const gen=generation;accountBusy=true;input.disabled=true;
        try{const {data}=await request('/api/v1/user/homes','PUT',{home_id:id,visible:input.checked});if(gen===generation){homePreferences=data.hidden_homes;credentialMessage('Home visibility saved');}}
        catch(error){if(gen===generation)credentialMessage(error.message);}finally{accountBusy=false;if(gen===generation&&$('account-dialog').open)renderAccountHomes();}
    };label.append(input,document.createTextNode(name));root.append(label);}
}

/** Provider-neutral sensor configuration, kept separate from existing controls. */
const measurementLabel=key=>key.replaceAll('_',' ').replace(/^./,c=>c.toUpperCase());
function closeMeasurements(){
    measurementRevision++;measurementBusy=false;
    if($('measurement-dialog').open)$('measurement-dialog').close();
    $('measurement-list').replaceChildren();$('measurement-message').textContent='';$('measurement-register').reset();
}
$('measurement-close').onclick=closeMeasurements;
$('measurement-dialog').addEventListener('cancel',e=>{e.preventDefault();closeMeasurements();});
$('measurement-open').onclick=()=>{
    if(!sessionActive||!advanced||userRole!=='admin')return;
    closeMeasurements();$('measurement-dialog').showModal();loadMeasurements();
};
async function loadMeasurements(){
    const revision=++measurementRevision;
    try{
        const {data}=await request('/api/v1/measurement-channels');
        if(revision!==measurementRevision||!$('measurement-dialog').open)return;
        const options=$('measurement-quantity');options.replaceChildren(...Object.entries(data.quantities).map(([k,v])=>new Option(measurementLabel(k)+' ('+v.unit+')',k)));
        const list=$('measurement-list');list.replaceChildren();
        const rooms=pageHomes.flatMap(h=>h.zones.map(z=>({id:z.id,name:h.name+' / '+z.name})));
        if(!data.channels.length)list.append(node('p','No external channels registered. Shelly discovery will be available in a later release.','muted'));
        for(const c of data.channels){
            const card=node('section','','measurement-card');card.append(node('h3',c.name),node('small',c.provider+' / '+c.device_key+' / '+c.component_key,'muted'));
            const value=c.latest_value===null?'No measurement received':String(c.latest_value)+' '+c.unit;
            const fresh=c.observed_at!==null&&Date.now()/1000-c.observed_at<=c.max_age_seconds;
            card.append(node('p',value+(c.observed_at?' · '+(fresh?'Recent':'Last known')+' · '+new Date(c.observed_at*1000).toLocaleString():'')));
            const form=node('form','','measurement-fields');
            const field=(title,input)=>{const id='measurement-'+c.id+'-'+form.children.length;input.id=id;const label=node('label',title);label.htmlFor=id;const wrapper=node('div','','measurement-field');wrapper.append(label,input);form.append(wrapper);};
            const room=node('select');room.append(new Option('Unassigned',''),...rooms.map(z=>new Option(z.name,z.id)));
            if(c.zone_id&&!rooms.some(z=>z.id===c.zone_id))room.append(new Option('Previously assigned (not discovered)',c.zone_id));room.value=c.zone_id??'';
            const role=node('select');role.append(...Object.entries(data.roles).filter(([,q])=>q===c.quantity).map(([k])=>new Option(measurementLabel(k),k)));if(c.measurement_role)role.value=c.measurement_role;
            role.disabled=!room.value;room.onchange=()=>{role.disabled=!room.value;};
            const priority=node('input');priority.type='number';priority.min='1';priority.max='1000';priority.value=c.priority;priority.required=true;
            const age=node('input');age.type='number';age.min='30';age.max='86400';age.value=c.max_age_seconds;age.required=true;
            field('Room',room);field('Measurement function',role);field('Priority (lower first)',priority);field('Maximum age (seconds)',age);
            const save=node('button','Save assignment');save.type='submit';form.append(save);card.append(form);list.append(card);
            form.onsubmit=async e=>{e.preventDefault();await measurementWrite('/api/v1/measurement-channels/'+encodeURIComponent(c.id)+'/assignment','PUT',{zone_id:room.value||null,measurement_role:room.value?role.value:null,priority:Number(priority.value),max_age_seconds:Number(age.value)},'Assignment saved');};
        }
    }catch(e){if(revision===measurementRevision)$('measurement-message').textContent=e.message;}
}
async function measurementWrite(path,method,body,message){
    if(measurementBusy||!sessionActive||!advanced||userRole!=='admin')return;
    const revision=measurementRevision;measurementBusy=true;
    $('measurement-message').textContent='Saving…';
    try{
        await request(path,method,body);
        if(revision!==measurementRevision||!$('measurement-dialog').open)return;
        $('measurement-message').textContent=message;
        if(method==='POST')$('measurement-register').reset();
        await loadMeasurements();
    }catch(e){if(revision===measurementRevision)$('measurement-message').textContent=e.message;}
    finally{measurementBusy=false;}
}
$('measurement-register').onsubmit=async e=>{
    e.preventDefault();await measurementWrite('/api/v1/measurement-channels','POST',{provider:$('measurement-provider').value,device_key:$('measurement-device').value,component_key:$('measurement-component').value,name:$('measurement-name').value,quantity:$('measurement-quantity').value},'Channel registered');
};
function renderRoomMeasurements(panel,zone){
    const entries=Object.entries(zone.measurements||{}).filter(([,r])=>r.sources?.some(s=>s.source_id.startsWith('channel:')));
    if(!entries.length)return;
    const section=node('section','','room-measurements');section.append(node('h3','Additional measurements'));
    for(const [role,r] of entries){
        const row=node('div','','measurement-summary');row.append(node('span',measurementLabel(role)),node('strong',r.value===null?'Unavailable':String(r.value)+' '+r.unit));
        const selected=r.sources.find(s=>s.source_id===r.selected_source);row.append(node('small',selected?selected.name:'No fresh source','muted'));section.append(row);
    }
    section.append(node('small','Advisory measurements; thermostat control remains unchanged.','muted'));panel.append(section);
}

// Physical topology editor: one tree, one context panel; all writes revision checked.

function clearTopology(){if($('topology-drop-dialog').open)$('topology-drop-dialog').close();topologyDoc=null;topologySelected=null;topologyBusy=false;topologySequence++;topologyEffectiveSequence++;topologyFilter='all';topologyClosed.clear();topologyDrag=null;topologyFullWidth=false;$('topology-tree').replaceChildren();$('topology-location-editor').replaceChildren();$('device-browser').hidden=false;$('topology-location-editor').hidden=true;$('device-browser-title').textContent='All devices';$('device-list').replaceChildren();$('topology-assignment-filters').replaceChildren();$('topology-review').replaceChildren();$('device-provider-filter').value='all';$('device-status-filter').value='all';$('device-overview-note').hidden=true;updateTopologyWidth();$('topology-status').textContent='';updateTopoCreation();}
function topologyAllowed(){return sessionActive&&advanced&&userRole==='admin';}
function topologyName(id){return topologyDoc?.nodes.find(n=>n.id===id)?.name||id;}
function topologyPath(id){const names=[],seen=new Set();while(id&&!seen.has(id)){seen.add(id);const n=topologyDoc.nodes.find(x=>x.id===id);if(!n)break;names.unshift(n.name);id=n.parent;}return names.join(' / ');}
// One labelled action style for the location editor and shared device popup. Tree rows and icon-only controls retain their compact geometry.
function styleTopoAction(b,label){const glyph=label.startsWith('+ ')?'plus':({'Save':'check','Save name':'check','Duplicate':'copy','Delete':'trash','Remove':'trash','Remove assignment':'trash','Refresh':'refresh','Retry':'refresh','Assign':'link','Assign measurement':'link','Move':'move','Cancel':'close','Import rooms':'layers'})[label];if(!glyph)return b;b.classList.add('topo-action');if(['Delete','Remove','Remove assignment'].includes(label))b.classList.add('topo-action-danger');const svg=icon(glyph,'');svg.setAttribute('aria-hidden','true');b.replaceChildren(svg,node('span',label.startsWith('+ ')?label.slice(2):label));b.setAttribute('aria-label',label);return b;}
function topoButton(label,action){const b=node('button',label,'page-secondary');b.type='button';b.onclick=action;return styleTopoAction(b,label);}
function topoCreationParents(){const n=topologyDoc?.nodes.find(x=>x.id===topologySelected);const floor=n?.type==='room'?topologyDoc.nodes.find(x=>x.id===n.parent):n?.type==='floor'?n:null;const home=n?.type==='home'?n:floor?topologyDoc.nodes.find(x=>x.id===floor.parent):null;return {home,floor};}
function updateTopoCreation(){const {home,floor}=topoCreationParents();for(const [id,disabled] of [['topology-new',!topologyDoc],['topology-new-floor',!home],['topology-new-room',!floor]]){const b=$(id);if(b)b.disabled=disabled;}}

function topoSelect(id){topologySelected=id;if(id==='unassigned')topologyFilter='unassigned';else if(id===null)topologyFilter='all';renderTopology();$('topology-editor').scrollTop=0;}
// Use pointer capture rather than browser-dependent native dragging of button/SVG descendants.
// A dedicated grip supports touch while ordinary touch scrolling remains available elsewhere.
function topoGrip(){const grip=node('span','','topo-grip');grip.append(icon('grip','Drag to move or assign'));grip.title='Drag to move or assign';return grip;}
function topoDrag(el,data){
    el.classList.add('topo-draggable');let suppressed=0;
    el.addEventListener('click',e=>{if(e.detail&&performance.now()<suppressed){e.preventDefault();e.stopImmediatePropagation();}},true);
    el.addEventListener('pointerdown',e=>{
        if(e.button!==0||!e.isPrimary||topologyBusy||topologyDrag)return;
        const grip=e.target.closest('.topo-grip'),label=e.target.closest('.topo-tree-label');
        if(e.pointerType!=='mouse'&&!grip)return;
        if(!grip&&!label&&e.target.closest('button,input,select,textarea,a,summary'))return;
        const x=e.clientX,y=e.clientY,pointer=e.pointerId;let started=false,active=null,lastX=x,lastY=y,frame=0;
        // Pointer capture on the actual source avoids drop events being swallowed by child controls.
        const highlight=()=>{const hit=document.elementFromPoint(lastX,lastY)?.closest('.topo-drop-target');const next=hit&&hit.topoAccept?.(data)?hit:null;if(next!==active){active?.classList.remove('topo-drop');active=next;active?.classList.add('topo-drop');}};
        const scroll=()=>{if(!started)return;const pane=document.elementFromPoint(lastX,lastY)?.closest('.physical-layout .topology-panel,.popup-location-scroll,.popup-assigned-scroll');if(pane){const bounds=pane.getBoundingClientRect();const delta=lastY<bounds.top+36?-12:lastY>bounds.bottom-36?12:0;if(delta){pane.scrollTop+=delta;highlight();}}else{const delta=lastY<48?-12:lastY>innerHeight-48?12:0;if(delta){window.scrollBy(0,delta);highlight();}}frame=requestAnimationFrame(scroll);};
        const move=ev=>{if(ev.pointerId!==pointer)return;lastX=ev.clientX;lastY=ev.clientY;if(!started&&Math.hypot(lastX-x,lastY-y)<6)return;if(!started){try{el.setPointerCapture(pointer);}catch{return;}started=true;topologyDrag=data;el.classList.add('topo-dragging');for(const t of document.querySelectorAll('.topo-drop-target'))if(t.topoAccept?.(data))t.classList.add('topo-valid-target');frame=requestAnimationFrame(scroll);}ev.preventDefault();highlight();};
        const finish=(ev,commit)=>{if(ev.pointerId!==pointer)return;document.removeEventListener('pointermove',move);document.removeEventListener('pointerup',up);document.removeEventListener('pointercancel',cancel);el.removeEventListener('lostpointercapture',cancel);if(el.hasPointerCapture(pointer))el.releasePointerCapture(pointer);cancelAnimationFrame(frame);if(!started)return;ev.preventDefault();suppressed=performance.now()+400;const action=commit&&active?.topoAction;topologyDrag=null;el.classList.remove('topo-dragging');document.querySelectorAll('.topo-drop,.topo-valid-target').forEach(t=>t.classList.remove('topo-drop','topo-valid-target'));if(action)action(data);};
        const up=ev=>{lastX=ev.clientX;lastY=ev.clientY;if(started)highlight();finish(ev,true);};const cancel=ev=>finish(ev,false);
        document.addEventListener('pointermove',move,{passive:false});document.addEventListener('pointerup',up);document.addEventListener('pointercancel',cancel);el.addEventListener('lostpointercapture',cancel);
    });
}
function topoDrop(el,accept,action){el.classList.add('topo-drop-target');el.topoAccept=accept;el.topoAction=action;}
function topoAssign(d,to,from=null){return topologyWrite({op:'physical_assign',id:d.id,to,from});}
function topoDropDevice(data,to){
    const d=topologyDoc.devices.find(x=>x.id===data.id);if(!d||d.assignments.includes(to))return;
    if(!d.assignments.length)return topoAssign(d,to);
    const dialog=$('topology-drop-dialog'),body=$('topology-drop-body');body.replaceChildren(node('p',(d.name||d.serial)+' → '+topologyPath(to)),node('p','Assign keeps existing links. Move replaces one existing link.','muted'));
    const sources=data.from&&d.assignments.includes(data.from)?[data.from]:d.assignments;
    const select=topoOptions(sources.map(id=>topologyDoc.nodes.find(n=>n.id===id)).filter(Boolean));select.setAttribute('aria-label','Move from');
    if(sources.length>1)body.append(node('label','Move from'),select);
    const run=from=>{dialog.close();topoAssign(d,to,from);};
    body.append(topoButton('Assign',()=>run(null)),topoButton('Move',()=>run(select.value)),topoButton('Cancel',()=>dialog.close()));dialog.showModal();
}
function updateTopologyWidth(){const layout=document.querySelector('.physical-layout');layout.classList.toggle('device-management-full',topologyFullWidth);const b=$('topology-full-width');b.textContent=topologyFullWidth?'Show locations':'Full-width devices';b.setAttribute('aria-pressed',String(topologyFullWidth));}
$('topology-full-width').onclick=()=>{topologyFullWidth=!topologyFullWidth;if(topologyFullWidth&&topologyDoc?.nodes.some(n=>n.id===topologySelected)){topologySelected=null;topologyFilter='all';}updateTopologyWidth();if(topologyDoc)renderTopology();else renderTopologyPanel();sizeTopology();};
function sizeTopology(){const layout=document.querySelector('.physical-layout');if(!layout||$('topology').hidden)return;const top=layout.getBoundingClientRect().top;layout.style.setProperty('--topology-height',Math.max(180,window.innerHeight-Math.max(0,top)-20)+'px');}
window.addEventListener('resize',sizeTopology);

function topoCanAssign(device,location){if(device?.local_provider==='homey_p1')return location.type==='home';return ['home','room'].includes(location.type)||(location.type==='floor'&&device?.can_assign_floor===true);}
function topoLocations(device){return topologyDoc.nodes.filter(n=>topoCanAssign(device,n));}
function topoOptions(items,selected){const s=node('select');for(const n of items)s.append(new Option(topologyPath(n.id),n.id));if(selected)s.value=selected;return s;}
function topoTreeRow(label,id,depth,kind,expandable=false,device=null){const row=node('div','','topo-tree-row');row.style.setProperty('--depth',String(depth));if(expandable){const fold=topoButton(topologyClosed.has(id)?'›':'⌄',()=>{if(topologyClosed.has(id))topologyClosed.delete(id);else topologyClosed.add(id);renderTopology();});fold.setAttribute('aria-expanded',String(!topologyClosed.has(id)));fold.setAttribute('aria-label',(topologyClosed.has(id)?'Expand ':'Collapse ')+label);row.append(fold);}else row.append(node('span','','topo-tree-indent'));const b=node('button',label,'page-secondary');b.type='button';b.onclick=()=>topoSelect(id);b.setAttribute('aria-label',label);row.dataset.topologyId=id;row.dataset.kind=kind;b.classList.add('topo-tree-label');if(topologySelected===id)b.classList.add('topo-selected');b.prepend(icon(kind==='home'?'house':kind==='floor'?'layers':kind==='room'?'door':kind==='unassigned'?'inbox':kind==='all'?'layers':deviceGlyph(device||{}),label));row.append(b);return row;}
function renderTopology(){if(!topologyDoc)return;const tree=$('topology-tree'),left=tree.closest('.topology-panel'),leftScroll=left.scrollTop,rightScroll=$('topology-editor').scrollTop;tree.replaceChildren();updateTopoCreation();const devices=topologyDoc.devices||[],unassigned=devices.filter(d=>!d.assignments.length);
    function deviceRow(d,depth,from){const type=deviceTypeName(d),name=d.name&&d.name!==d.serial&&d.name!==type?d.name+' · ':'';const row=topoTreeRow(name+type+' '+(d.physical_serial||d.serial||''),d.id,depth,'device',false,d);const button=row.querySelector('.topo-tree-label');button.onclick=()=>openDevicePopup(d);const info=node('span','','topo-device-tree-text');info.append(node('span',name+type+' '),node('small',d.physical_serial||d.serial||''));if(from===null)for(const path of deviceProviderPaths(d))info.append(node('small',path,'device-provider-path'));button.replaceChildren(deviceThumbnail(d)||icon(deviceGlyph(d),type),info,topoGrip());row.title=deviceProviderPaths(d).join('\n');topoDrag(row,{kind:'device',id:d.id,from});tree.append(row);}
    function add(parent,depth){for(const n of topologyDoc.nodes.filter(n=>n.parent===parent)){
        const children=topologyDoc.nodes.filter(x=>x.parent===n.id);const assigned=devices.filter(d=>d.assignments.includes(n.id));const row=topoTreeRow(n.name,n.id,depth,n.type,children.length>0||assigned.length>0);const label=row.querySelector('.topo-tree-label');const amount=(count,word)=>count+' '+word+(count===1?'':'s');const count=n.type==='home'?amount(children.length,'floor')+' · '+amount(topologyDoc.nodes.filter(x=>x.type==='room'&&children.some(f=>f.id===x.parent)).length,'room'):n.type==='floor'?amount(children.length,'room'):assigned.length?String(assigned.length):'';if(count){const badge=node('small',count,'topo-tree-count');badge.setAttribute('aria-hidden','true');label.append(badge);}if(n.type!=='home'){row.querySelector('.topo-tree-label').append(topoGrip());topoDrag(row,{kind:n.type,id:n.id,parent:n.parent});}
        topoDrop(row,d=>d.id!==n.id&&((d.kind==='device'&&topoCanAssign(devices.find(item=>item.id===d.id),n))||(d.kind==='room'&&['floor','room'].includes(n.type))||(d.kind==='floor'&&['home','floor'].includes(n.type))),d=>{
            if(d.kind==='device')return topoDropDevice(d,n.id);
            const same=d.kind===n.type;return topologyWrite({op:'physical_move',id:d.id,parent:same?n.parent:n.id,before:same?n.id:null});
        });tree.append(row);
        if(!topologyClosed.has(n.id)){devices.filter(d=>d.assignments.includes(n.id)).forEach(d=>deviceRow(d,depth+1,n.id));add(n.id,depth+1);}
    }}tree.append(topoTreeRow('All devices',null,0,'all'));add(null,0);
    const u=topoTreeRow('Unassigned devices ('+unassigned.length+')','unassigned',0,'unassigned',unassigned.length>0);topoDrop(u,d=>d.kind==='device'&&devices.some(item=>item.id===d.id&&item.assignments.length),async d=>{const current=generation;if(await appDialog({kind:'delete',context:'Topology',title:'Remove assignments',message:'Remove all location assignments for this device?',note:'The device and its measurement history will be retained.',action:'Remove links'})&&current===generation)topologyWrite({op:'physical_unassign',id:d.id});});tree.append(u);if(!topologyClosed.has('unassigned'))unassigned.forEach(d=>deviceRow(d,1,null));
    renderTopologyPanel();renderDeviceOverviewCounts(managedDevices());sizeTopology();left.scrollTop=leftScroll;$('topology-editor').scrollTop=rightScroll;
}
function topoDeviceTile(d,location=null){const model={...d,type:d.device_type,online:deviceConnectivity(d)==='Online'?true:deviceConnectivity(d)==='Offline'?false:null};const card=renderDeviceTile(model);card.classList.add('topo-device-card');card.querySelector('.device-card-heading').prepend(topoGrip());topoDrag(card,{kind:'device',id:d.id,from:location});const footer=node('div','','topo-device-actions');// Physical location links are shown only in the device Topology tab and tree.
    if(footer.childElementCount)card.append(footer);attachDevicePopup(card,d);return card;}
function renderTopologyPanel(){
    const panel=$('topology-location-editor'),n=topologyDoc?.nodes.find(x=>x.id===topologySelected);panel.replaceChildren();panel.hidden=!n;$('device-browser').hidden=!!n;if(n)$('device-list').replaceChildren();
    if(!n){
        $('device-browser-title').textContent=topologySelected==='unassigned'?'Unassigned devices':'All devices';
        const filters=$('topology-assignment-filters');filters.replaceChildren();
        if(topologyDoc)for(const f of ['all','assigned','unassigned']){const count=topologyDoc.devices.filter(d=>f==='all'||(f==='assigned'?d.assignments.length:!d.assignments.length)).length;const b=topoButton(f[0].toUpperCase()+f.slice(1)+' ('+count+')',()=>{topologySelected=null;topologyFilter=f;renderTopologyPanel();});b.setAttribute('aria-pressed',String((topologySelected==='unassigned'?'unassigned':topologyFilter)===f));filters.append(b);}
        const reviewRoot=$('topology-review');reviewRoot.replaceChildren();if(topologyDoc?.review?.length){const review=node('details');review.append(node('summary','Legacy assignments to review ('+topologyDoc.review.length+')'));for(const item of topologyDoc.review)review.append(node('p',item));reviewRoot.append(review);}
        renderDeviceGroups();return;
    }
    const heading=node('div','','topo-editor-heading');heading.append(node('h3',n.name));panel.append(heading,node('p',n.type[0].toUpperCase()+n.type.slice(1),'muted'));const name=node('input');name.value=n.name;name.maxLength=150;panel.append(node('label','Name'),name);let parent=null;if(n.type!=='home'){parent=topoOptions(topologyDoc.nodes.filter(x=>x.type===(n.type==='floor'?'home':'floor')),n.parent);panel.append(node('label',n.type==='floor'?'Home':'Floor'),parent);}
    const actions=node('div','','topology-toolbar');actions.append(topoButton('Save',()=>topologyWrite({op:'physical_edit',id:n.id,name:name.value,parent:parent?.value??null})));if(n.type!=='home')actions.append(topoButton('Duplicate',()=>topoDuplicate(panel,n)));if(n.type==='floor')actions.append(topoButton('+ Floor',()=>topoCreate('floor',n.parent)));actions.append(topoButton('Delete',async()=>{const current=generation;if(await appDialog({kind:'delete',context:'Topology',title:'Delete '+n.type,message:'Are you sure you want to delete '+n.name+'?',detail:{title:n.name,path:topologyPath(n.id)},note:'Devices and measurement history will be retained. Links to deleted locations will be removed.',action:'Delete'})&&current===generation)topologyWrite({op:'physical_delete',id:n.id});}));if(n.type==='room')actions.append(topoButton('Room control',async()=>{try{const current=generation,{data}=await rawRequest('/api/v1/rooms/'+encodeURIComponent(n.id));if(current===generation&&topologySelected===n.id&&sessionActive)openRoomPopup(data.room||data);}catch(e){if(sessionActive)void appMessage('Unable to open room',e.message,'error','Device Management');}}));heading.append(actions);
    const children=topologyDoc.nodes.filter(x=>x.parent===n.id);if(n.type!=='room'){panel.append(node('h4',n.type==='home'?'Floors':'Rooms'),topoButton(n.type==='home'?'+ Floor':'+ Room',()=>topoCreate(n.type==='home'?'floor':'room',n.id)));for(const item of children){const row=node('div','','topology-row');row.append(topoButton(item.name,()=>topoSelect(item.id)));const index=children.indexOf(item);if(index>0)row.append(topoButton('↑',()=>topologyWrite({op:'physical_move',id:item.id,parent:n.id,before:children[index-1].id})));if(index<children.length-1)row.append(topoButton('↓',()=>topologyWrite({op:'physical_move',id:item.id,parent:n.id,before:children[index+2]?.id??null})));panel.append(row);}}
    if(n.type==='floor'&&topologyDoc.provider_homes?.length){const imp=node('details');imp.append(node('summary','Import rooms from provider'));const pick=node('select');for(const h of topologyDoc.provider_homes)pick.append(new Option(h.name,h.id));imp.append(pick,topoButton('Import rooms',async()=>{const current=generation,home_id=pick.value;if(await appDialog({kind:'confirm',context:'Topology',title:'Import rooms',message:'Import rooms from '+(pick.selectedOptions[0]?.textContent||'this provider')+'?',note:'Existing device assignments will not be overwritten.',action:'Import rooms',actionIcon:'layers'})&&current===generation)topologyWrite({op:'physical_import_rooms',id:n.id,home_id});}));panel.append(imp);}
    {panel.append(node('h4',n.type==='floor'?'Assigned Internet Bridges':'Assigned devices'));const available=topologyDoc.devices.filter(x=>topoCanAssign(x,n)&&!x.assignments.includes(n.id));if(available.length){const pick=node('select');for(const item of available)pick.append(new Option(deviceProviderPaths(item)[0]||item.name+' · '+deviceTypeName(item)+' '+(item.serial||''),item.id));panel.append(pick,topoButton('+ Add device',()=>topoAssign({id:pick.value},n.id)));}const deviceGrid=node('div','','management-device-grid');for(const item of topologyDoc.devices.filter(x=>x.assignments.includes(n.id)))deviceGrid.append(topoDeviceTile(item,n.id));if(deviceGrid.childElementCount)panel.append(deviceGrid);
        const channels=topologyDoc.channels||[];if(n.type!=='floor'&&channels.length){const details=node('details');details.append(node('summary','Measurement sources'));const c=node('select');for(const ch of channels)c.append(new Option(ch.name+' · '+ch.quantity,ch.id));const role=node('input');role.placeholder='Measurement role';const priority=node('input');priority.type='number';priority.min='1';priority.max='1000';priority.value='200';details.append(c,role,priority,topoButton('Assign measurement',()=>topologyWrite({op:'physical_channel',kind:'channel',from:c.value,to:n.id,role:role.value,priority:Number(priority.value)})));for(const l of topologyDoc.links.filter(l=>l.kind==='channel'&&l.to===n.id)){details.append(node('p',(channels.find(ch=>String(ch.id)===l.from)?.name||l.from)+' · '+l.role),topoButton('Remove assignment',()=>topologyWrite({op:'physical_channel_remove',id:l.id})));}panel.append(details);}
    }
}
async function topoCreate(type,parent){
    const current=generation, location=parent?topologyPath(parent):null;
    const result=await appDialog({kind:'input',context:'Topology',title:'Add '+type,icon:type==='home'?'house':type==='floor'?'layers':'door',message:location?'Create a new '+type+' in '+location+'.':'Create a new home.',input:{label:type[0].toUpperCase()+type.slice(1)+' name',placeholder:'Enter '+type+' name'},action:'Add '+type});
    if(result&&current===generation)await topologyWrite({op:'physical_add',type,name:result.name,parent});
}
async function topoDuplicate(panel,n){
    const current=generation,result=await appDialog({kind:'duplicate',context:'Topology',title:'Duplicate '+n.type,message:'Create a copy of '+n.name+'.',input:{label:'New '+n.type+' name',value:n.name+' (copy)'},copyRooms:n.type==='floor',copyDevices:true,note:'Existing physical devices will be linked, not duplicated.',action:'Duplicate'});
    if(result&&current===generation)await topologyWrite({op:'physical_duplicate',id:n.id,name:result.name,rooms:result.rooms,devices:result.devices});
}
async function loadTopology(){if(!topologyAllowed()||topologyDrag)return;const seq=++topologySequence,current=generation;try{const {data}=await rawRequest('/api/v1/topology?layout=physical');if(seq!==topologySequence||current!==generation||!topologyAllowed()||topologyDrag)return;if(!Array.isArray(data?.devices)||!Array.isArray(data?.nodes))throw Error('Device inventory unavailable');topologyDoc=data;if(data.device_tile_preferences)deviceTilePrefs=data.device_tile_preferences;renderTopology();renderLinkedTopology();$('topology-status').textContent='Configuration revision '+data.revision;sizeTopology();return true;}catch(e){if(seq===topologySequence&&current===generation)$('topology-status').textContent=e.message;}}
async function topologyWrite(body){if(topologyBusy||!topologyAllowed()||!topologyDoc)return;topologyBusy=true;const current=generation;try{const before=new Set(topologyDoc.nodes.map(n=>n.id));await rawRequest('/api/v1/topology','POST',{...body,revision:topologyDoc.revision});if(current!==generation)return;if(body.op==='physical_delete')topologySelected=null;const loaded=await loadTopology();if(loaded&&current===generation){if(body.op==='physical_add'||body.op==='physical_duplicate'){const created=topologyDoc.nodes.find(n=>!before.has(n.id));if(created){let ancestor=created.parent;while(ancestor){topologyClosed.delete(ancestor);ancestor=topologyDoc.nodes.find(n=>n.id===ancestor)?.parent;}topoSelect(created.id);}}$('topology-status').textContent='Saved · configuration revision '+topologyDoc.revision;sizeTopology();const status=$('entity-topology').querySelector('.linked-topology-status');if(status)status.textContent='Saved';}}catch(e){if(current===generation){const msg=e.message;await loadTopology();$('topology-status').textContent=msg;const status=$('entity-topology').querySelector('.linked-topology-status');if(status)status.textContent=msg;if(current===generation&&sessionActive)void appMessage('Unable to save changes',msg,'error','Topology');}}finally{if(current===generation)topologyBusy=false;}}
for(const [id,label,action] of [['topology-refresh','Refresh',loadTopology],['topology-new','+ Home',()=>topoCreate('home',null)],['topology-new-floor','+ Floor',()=>{const {home}=topoCreationParents();if(home)topoCreate('floor',home.id);}],['topology-new-room','+ Room',()=>{const {floor}=topoCreationParents();if(floor)topoCreate('room',floor.id);}]]){const b=$(id);if(b){styleTopoAction(b,label);b.onclick=action;}}
for(const id of ['sync-budget','sync-interval'])$(id).oninput=()=>{$('sync-budget').dataset.dirty='1';};
$('sync-save').onclick=async()=>{if(busy||!providerAccount)return;const budget=$('sync-budget'),interval=$('sync-interval');if(!budget.reportValidity()||!interval.reportValidity()||!budget.value||!interval.value)return;const account=providerAccount,current=generation;busy=true;try{await rawRequest('/api/v1/providers/'+encodeURIComponent(account),'PUT',{daily_request_limit:Number(budget.value),minimum_refresh_interval:Number(interval.value)});if(current!==generation||account!==providerAccount)return;delete budget.dataset.dirty;await tadoStatus();$('sync-settings-status').textContent='Settings saved';}catch(e){if(current===generation)$('sync-settings-status').textContent=e.message;}finally{busy=false;}};

/** Provider-local configuration uses the shared themed action dialog. */
function renderLocalProviderChoices(){
    const root=$('provider-choice');if(root.querySelector('[data-local-kind]'))return;
    for(const [kind,title,desc,glyph] of [['homey_p1','Homey · Energy Dongle','Local P1 electricity and gas measurements','gauge'],['shelly','Shelly · Local API','Wall displays and sensors','monitor'],['http_api','Generic HTTP API','GET / POST · JSON / XML · Custom measurements','cloud']]){
        const b=node('button','','hap-card cloud-choice');b.type='button';b.dataset.localKind=kind;const text=node('span');text.append(node('strong',title),node('small',desc));b.append(providerPicture(kind==='homey_p1'?'homey':kind==='http_api'?'http':'shelly'),text,node('span','›'));b.onclick=()=>localProviderForm(kind);root.append(b);
    }
}
async function localProviderForm(kind,existing=null){
    if(kind==='http_api')return httpProviderForm(existing);
    const current=generation;if(busy)return;
    const title=kind==='homey_p1'?'Homey Energy Dongle':'Shelly Local API';
    const fields=[{key:'name',label:'Provider name',required:true,value:existing?.name||title,maxLength:150},{key:'host',label:'LAN IPv4 address or hostname',required:true,value:existing?.local_host||'',maxLength:253},{key:'port',label:'Port',type:'number',required:true,value:existing?.local_port||80,min:1,max:65535},{key:'interval',label:'Synchronization interval (seconds)',type:'number',required:true,value:existing?.local_interval||60,min:60,max:86400}];
    if(kind==='shelly')fields.push({key:'password',label:existing?'New device password (leave empty to retain)':'Device password (optional)',type:'password',maxLength:256});
    const r=await appDialog({title,kind:'input',context:'Providers',guide:kind==='homey_p1'?'homey':'shelly',message:kind==='homey_p1'?'Enable Local API in the Homey app before connecting.':'Read-only local Shelly RPC; no relay or thermostat controls.',fields,action:'Test connection'});
    if(!r||current!==generation)return;
    const b={kind,name:r.fields.name,host:r.fields.host,port:Number(r.fields.port),interval_seconds:Number(r.fields.interval),password:r.fields.password||''};
    try{busy=true;const path=existing?'/api/v1/providers/'+encodeURIComponent(existing.id)+'/local':'/api/v1/providers/local';const {data}=await rawRequest(path,'POST',{...b,test:true,action:'test'});if(current!==generation)return;busy=false;
        if(!await appDialog({title:'Connection successful',kind:'confirm',context:'Providers',message:data.model+' · '+data.metrics.length+' measurement channels detected.',detail:{title:'Detected measurement channels',path:data.metrics.map(m=>m.name||m.quantity||m.key||'Measurement').join(' · ')||'No measurements reported'},note:'The device will be monitored read-only.',action:existing?'Save provider':'Add provider'})||current!==generation)return;
        busy=true;await rawRequest(path,'POST',{...b,action:existing?'configure':'register'});if(current!==generation)return;closeProviderAfterLocal();await tadoStatus();await loadInventory(true);$('provider-feedback').textContent='Local provider saved';
    }catch(e){if(current===generation){busy=false;await appMessage('Local provider connection failed',e.message,'error','Providers');}}finally{busy=false;}
}
// A response mapper uses exact JSON Pointer paths; XML is shown as a normalized tree.
const httpQuantities={dew_point:'Dew point (°C)',precipitation_rate:'Precipitation rate (mm/h)',solar_irradiance:'Solar irradiance (W/m²)',temperature:'Temperature (°C)',humidity:'Humidity (%)',pressure:'Atmospheric pressure (hPa)',wind_speed:'Wind speed (km/h)',precipitation:'Precipitation (mm)',percentage:'Percentage (%)',power:'Power (W)',energy:'Energy (kWh)',gas_volume:'Gas volume (m³)',voltage:'Voltage (V)',current:'Current (A)',flow:'Flow (L/min)',illuminance:'Illuminance (lx)',co2:'CO₂ (ppm)',status:'Numeric status',custom:'Custom numeric'};
const httpRoles={dew_point:'dew_point',precipitation_rate:'precipitation_rate',solar_irradiance:'solar_irradiance',outside_temperature:'temperature',room_temperature:'temperature',floor_temperature:'temperature',water_supply_temperature:'temperature',water_return_temperature:'temperature',outside_humidity:'humidity',room_humidity:'humidity',wind_speed:'wind_speed',air_pressure:'pressure',precipitation:'precipitation',cloud_cover:'percentage',electrical_power:'power',electrical_energy:'energy',gas_volume:'gas_volume',water_flow:'flow',light_intensity:'illuminance',air_co2:'co2'};
function httpMappingEditor(data,previous){
    const shell=node('div','','http-map-layout'),left=node('div','','http-map-fields'),right=node('div','','http-map-config'),rows=new Map(),values=new Map(),search=node('input');search.placeholder='Search response fields';search.setAttribute('aria-label','Search response fields');left.append(node('h3','Response fields'),search);const list=node('div','','http-map-scroll');left.append(list);right.append(node('h3','Selected measurements'));const addPath=node('button','+ Add path manually','page-secondary');addPath.type='button';addPath.onclick=()=>add('',null);right.append(addPath);const configs=node('div','','http-map-scroll');right.append(configs);shell.append(left,right);let total=0,rowSequence=0;
    function branch(value,path,label,depth){if(++total>5000||depth>24)return null;values.set(path,value);if(value!==null&&typeof value==='object'){const d=node('details');d.open=depth<2;d.append(node('summary',label+' · '+Object.keys(value).length));for(const [key,v] of Object.entries(value)){if(total>=5000)break;const p=path+'/'+key.replace(/~/g,'~0').replace(/\//g,'~1'),child=branch(v,p,key,depth+1);if(child)d.append(child);}return d;}const line=node('div','','http-field-line');line.dataset.path=path;const b=node('button','+','page-secondary');b.type='button';b.setAttribute('aria-label','Map '+path);b.disabled=value===null||value==='[redacted]';const t=node('span');t.append(node('strong',label),node('small',path+' · '+String(value).slice(0,160),'muted'));line.append(t,b);b.onclick=()=>add(path,value);return line;}
    function add(path,value,old={}){if(rows.size>=64)return;const rowKey=++rowSequence;const card=node('div','','http-map-card');const heading=node('div','','http-map-heading'),remove=node('button','Remove','page-secondary');remove.type='button';heading.append(node('strong',path||'New measurement'),remove);card.append(heading);const name=node('input'),quantity=node('select'),role=node('select'),factor=node('input'),offset=node('input'),time=node('input'),forecast=node('input'),valueMap=node('textarea'),fieldPath=node('input'),preview=node('p','','muted');const tilePrimary=node('select');tilePrimary.append(new Option('Automatic','auto'),new Option('Show','yes'),new Option('Hide','no'));tilePrimary.value=old.tile_primary===true?'yes':old.tile_primary===false?'no':'auto';fieldPath.value=path;forecast.type='checkbox';forecast.checked=!!old.forecast;valueMap.placeholder='{"OFF":0,"ON":1}';valueMap.value=old.value_map&&Object.keys(old.value_map).length?JSON.stringify(old.value_map):'';name.value=old.name||path.split('/').pop();name.maxLength=150;for(const [k,v] of Object.entries(httpQuantities))quantity.append(new Option(v,k));quantity.value=old.quantity||'custom';function roles(){const before=role.options.length?role.value:(old.role||'');role.replaceChildren(new Option('No specific role',''),...Object.entries(httpRoles).filter(([k,v])=>v===quantity.value).map(([k])=>new Option(k.replace(/_/g,' '),k)));role.value=[...role.options].some(o=>o.value===before)?before:'';}roles();factor.type=offset.type='number';factor.step=offset.step='any';factor.value=old.factor??1;offset.value=old.offset??0;time.value=old.timestamp_path||'';time.placeholder='/timestamp (optional)';const field=(label,el)=>{const l=node('label',label);l.append(el);card.append(l);};field('Measurement name',name);field('Response path (JSON Pointer)',fieldPath);field('Interpret as',quantity);field('Measurement role',role);field('Show on device tile',tilePrimary);field('Multiplier',factor);field('Offset',offset);field('Timestamp path (Unix seconds / ISO 8601)',time);field('Value map (optional JSON object: text to number)',valueMap);const fl=node('label','','http-forecast-check');fl.append(forecast,document.createTextNode('Forecast array (use * as an array index in both paths)'));card.append(fl,preview);const update=()=>{let raw=values.get(fieldPath.value.trim());try{const map=valueMap.value.trim()?JSON.parse(valueMap.value):{};if(typeof raw==='boolean')raw=Number(raw);if(Object.prototype.hasOwnProperty.call(map,String(raw)))raw=map[String(raw)];}catch(e){preview.textContent='Invalid value map';return;}const v=raw===null||raw===undefined||raw===''||!['number','string'].includes(typeof raw)?NaN:Number(raw)*Number(factor.value)+Number(offset.value);preview.textContent='Interpreted cached value: '+(Number.isFinite(v)?v:'Unavailable')+' · '+httpQuantities[quantity.value];};quantity.onchange=()=>{roles();update();};factor.oninput=offset.oninput=fieldPath.oninput=valueMap.oninput=update;update();remove.onclick=()=>{rows.delete(rowKey);card.remove();};rows.set(rowKey,{name,quantity,role,factor,offset,time,forecast,valueMap,fieldPath,tilePrimary});configs.append(card);}
    list.append(data&&Object.keys(data).length?(branch(data,'','Response',0)||node('p','No fields')):node('p','No cached response. Existing mappings can still be edited, or add a path manually.','muted'));for(const m of previous||[])if(values.has(m.path))add(m.path,values.get(m.path),m);else add(m.path,null,m);search.oninput=()=>{const q=search.value.toLowerCase();for(const line of list.querySelectorAll('.http-field-line'))line.hidden=!!q&&!line.textContent.toLowerCase().includes(q);if(q)for(const d of list.querySelectorAll('details'))d.open=true;};
    return {shell,read:()=>[...rows.entries()].map(([path,r])=>({path:r.fieldPath.value.trim(),name:r.name.value.trim(),quantity:r.quantity.value,role:r.role.value,factor:Number(r.factor.value),offset:Number(r.offset.value),timestamp_path:r.time.value.trim(),forecast:r.forecast.checked,tile_primary:r.tilePrimary.value==='auto'?null:r.tilePrimary.value==='yes',value_map:r.valueMap.value.trim()?JSON.parse(r.valueMap.value):{}}))};
}
async function httpProviderForm(existing=null,editConnection=false){
    const current=generation;if(busy)return;const path=existing?'/api/v1/providers/'+encodeURIComponent(existing.id)+'/local':'/api/v1/providers/local';let saved={};try{if(existing){({data:saved}=await rawRequest(path));if(current!==generation)return;}}catch(e){return appMessage('Unable to load provider',e.message,'error','Providers');}
    if(existing&&!editConnection){
        const editor=httpMappingEditor(saved.raw||{},saved.mappings||[]),content=node('div'),connection=node('button','Edit connection','page-secondary');connection.type='button';connection.onclick=()=>activeAppDialog?.({editConnection:true});
        const info=node('div','','provider-homes');info.append(node('h3',existing.name),node('p',(saved.method||'GET')+' · '+(saved.endpoint||existing.local_host||'Stored endpoint')+' · '+(saved.format||'auto')+' · every '+(saved.interval_seconds||existing.local_interval||300)+' seconds'),node('small','Stored request path, query, headers and body are not displayed. '+(saved.cached_at?'Cached response: '+new Date(saved.cached_at*1000).toLocaleString():'No cached response yet.')),connection);
        content.append(info,editor.shell);
        while(current===generation){const answer=await appDialog({title:'Manage HTTP provider',kind:'input',context:'Providers · Generic HTTP API',message:'Edit measurement types, roles, units and transformations using the last cached response. A live connection is not required.',content,wide:true,note:'Changing a response path, type, role or transformation creates a new measurement identity. Existing history is preserved; review any room source assignments that used the old measurement.',action:'Save mappings'});
        if(!answer||current!==generation)return;if(answer.editConnection)return httpProviderForm(existing,true);
        try{const mappings=editor.read();if(!mappings.length)throw Error('Select at least one measurement.');busy=true;await rawRequest(path,'POST',{action:'mappings',mappings});if(current!==generation)return;await tadoStatus();await loadInventory(true);$('provider-feedback').textContent='HTTP mappings saved. Updated values will arrive at the next poll.';await appMessage('Mappings saved','Updated measurement definitions are saved. The next successful poll will populate their values.','success','Providers');return;}
        catch(e){if(current===generation){await appMessage('Unable to save mappings',e.message,'error','Providers');}}finally{busy=false;}}return;
    }
    const fields=[{key:'name',label:'Provider name',required:true,value:existing?.name||'HTTP data source',maxLength:150},{key:'url',label:existing?'Replace full URL (leave empty to keep stored endpoint)':'HTTP or HTTPS URL',required:!existing,value:'',maxLength:2048},{key:'method',label:'Request method',type:'select',options:[{label:'GET',value:'GET'},{label:'POST',value:'POST'}],required:true,value:saved.method||'GET'},{key:'format',label:'Response format',type:'select',options:[{label:'Automatic',value:'auto'},{label:'JSON',value:'json'},{label:'XML',value:'xml'}],value:saved.format||'auto'},{key:'headers',label:existing?'New headers as JSON (empty keeps '+(saved.has_headers?'stored headers':'no headers')+', {} clears)':'Request headers as JSON (optional)',type:'textarea',maxLength:32768},{key:'body',label:existing?'New POST body (empty retains unless replacing URL)':'POST body (optional)',type:'textarea',maxLength:32768},{key:'interval',label:'Synchronization interval (seconds)',type:'number',required:true,value:saved.interval_seconds||existing?.local_interval||300,min:60,max:86400}];
    if(existing)fields.push({key:'body_replace',label:'Empty POST body action',type:'select',options:[{label:'Keep stored body',value:'no'},{label:'Clear stored body',value:'yes'}],value:'no'});
    const r=await appDialog({title:'Generic HTTP API',kind:'input',context:'Providers',guide:'http',message:existing?'Stored endpoint: '+(saved.endpoint||existing.local_host||'Configured')+'. Full path/query and credentials are protected. Replace the full URL only when changing the connection.':'Retrieve JSON or XML and configure how the response becomes measurements.',fields,action:'Continue'});if(!r||current!==generation)return;
    try{const method=r.fields.method.trim().toUpperCase(),format=r.fields.format.trim().toLowerCase()||'auto';if(!['GET','POST'].includes(method)||!['auto','json','xml'].includes(format))throw Error('Use GET or POST and auto, json or xml.');let headers=r.fields.headers.trim()?JSON.parse(r.fields.headers):existing?null:{};if(headers!==null&&(typeof headers!=='object'||Array.isArray(headers)))throw Error('Headers must be a JSON object.');if(method==='POST'){const ack=await appDialog({title:'Allow repeated POST requests',kind:'warning',context:'Providers',message:'POST can change data on the remote system. The connection test, registration and monitor will all send this request.',acknowledgement:'I confirm this endpoint is safe to call repeatedly.',action:'Test connection'});if(!ack?.acknowledged||current!==generation)return;}const b={kind:'http_api',name:r.fields.name,url:r.fields.url.trim()||null,method,format,headers,body:method==='GET'?'':r.fields.body|| (existing&&!r.fields.url.trim()&&r.fields.body_replace?.trim().toLowerCase()!=='yes'?null:''),interval_seconds:Number(r.fields.interval),post_ack:method==='POST',mappings:saved.mappings||[]};busy=true;const {data}=await rawRequest(path,'POST',{...b,test:true,action:'test'});busy=false;if(current!==generation)return;const editor=httpMappingEditor(data.raw||{},b.mappings);const answer=await appDialog({title:'Map response measurements',kind:'input',context:'Providers · Generic HTTP API',message:'Select numeric or Boolean fields, set the measurement type and optional timestamp. XML is converted into a structured tree.',content:editor.shell,wide:true,action:'Save provider'});if(!answer||current!==generation)return;b.mappings=editor.read();if(!b.mappings.length)throw Error('Select at least one measurement.');busy=true;await rawRequest(path,'POST',{...b,action:existing?'configure':'register'});if(current!==generation)return;closeProviderAfterLocal();await tadoStatus();await loadInventory(true);$('provider-feedback').textContent='HTTP provider saved';}
    catch(e){if(current===generation){busy=false;await appMessage('HTTP provider configuration failed',e.message,'error','Providers');}}finally{busy=false;}
}
function closeProviderAfterLocal(){if($('provider-dialog').open)$('provider-dialog').close();}
async function refreshLocalProvider(account,button=null,status=null){
    if(busy){if(status)status.textContent='Another operation is in progress.';return false;}
    const current=generation;let message='',ok=false;busy=true;if(button)button.disabled=true;if(status)status.textContent='Refreshing…';$('provider-feedback').textContent='Refreshing local provider…';
    try{const {data}=await rawRequest('/api/v1/providers/'+encodeURIComponent(account)+'/local','POST',{action:'refresh'});ok=data.refreshed===true;message=ok?'Provider refreshed successfully.':'Provider is busy or disabled; no refresh performed.';}
    catch(e){message='Refresh failed: '+e.message;}
    finally{busy=false;if(button)button.disabled=false;}
    if(current!==generation)return false;
    // Failures may include new raw diagnostics; refresh cache even when parsing fails.
    await tadoStatus();await loadInventory(true);if(current!==generation)return false;
    $('provider-feedback').textContent=message;if(status)status.textContent=message;const visible=popupDevice?.device?.provider_account_id==account&&detailTab==='control'?$('entity-control').querySelector('.local-refresh-status'):null;if(visible)visible.textContent=message;return ok;
}
async function openLocalRaw(account){
    let device=deviceLocals.find(d=>String(d.provider_account_id)===String(account));if(!device){await loadInventory();device=deviceLocals.find(d=>String(d.provider_account_id)===String(account));}
    if(!device)return appMessage('Raw data unavailable','The provider is not in the current inventory.','error','Providers');openDevicePopup(device);showDetail('raw');
}
function renderLocalProviderCard(a){
    const card=node('article','','provider-card');card.dataset.account=a.id;const heading=node('button','','provider-card-heading');heading.type='button';heading.setAttribute('aria-expanded',String(expandedProviders.has(a.id)));const emblem=node('span','','provider-emblem'),title=node('div');emblem.append(icon(a.local_kind==='shelly'?'monitor':'gauge','Provider'));title.append(node('h3',a.name),node('small',a.local_kind==='shelly'?'Shelly · Local API':a.local_kind==='http_api'?'Generic HTTP API':'Homey · Energy Dongle'));
    const health=a.health||{status:'unknown'};heading.append(emblem,title,node('span',providerHealthLabel(health.status),health.status==='operational'?'state-normal':'provider-health-state'),node('span','⌄','provider-chevron'));const details=node('div','','provider-card-details');details.hidden=!expandedProviders.has(a.id);heading.onclick=()=>{details.hidden=!details.hidden;heading.setAttribute('aria-expanded',String(!details.hidden));if(details.hidden)expandedProviders.delete(a.id);else expandedProviders.add(a.id);};card.append(heading,details);
    const section=node('section','','provider-homes');section.append(node('h4',a.local_model||'Local device'),node('p',a.local_host+':'+a.local_port),node('small',(a.local_kind==='http_api'?'Configured HTTP retrieval':'Read-only')+' · every '+a.local_interval+' seconds · no Cloud budget'));if(health.reason)section.append(node('p',health.reason,'provider-health-state'));if(a.local_failures)section.append(node('small','Consecutive failed polls: '+a.local_failures+' · Last valid measurements retained.'));details.append(section);
    const actions=node('div','','provider-card-actions');actions.append(node('small','Last synchronized: '+(a.cache_at?new Date(a.cache_at*1000).toLocaleString():'Never')));if(userRole==='admin'){
        const manage=node('button','Manage','page-secondary');manage.onclick=()=>localProviderForm(a.local_kind,a);const toggle=node('button',a.enabled?'Disable':'Enable','page-secondary');toggle.onclick=()=>changeProviderEnabled(a.id,!a.enabled);const refresh=node('button','↻ Refresh','page-primary');refresh.disabled=!a.enabled;refresh.onclick=()=>refreshLocalProvider(a.id,refresh);const raw=node('button','Raw data','page-secondary');raw.onclick=()=>openLocalRaw(a.id);actions.append(manage,toggle,raw,refresh);
    }details.append(actions);return card;
}
function renderLocalMetrics(panel,d){
    const metrics=d.metrics||[];if(d.forecasts?.length){panel.append(node('h3','Forecasts'));for(const forecast of d.forecasts){const details=node('details','','provider-homes');details.append(node('summary',forecast.name+' · '+forecast.points.length+' forecast points'),node('p',d.fresh?'Forecast from last response':'Last known forecast · stale','muted'));for(const point of forecast.points.slice(0,100))details.append(node('p',new Date(point.at*1000).toLocaleString()+' · '+point.value+' '+forecast.unit));panel.append(details);}}panel.append(node('h3','Measurements'));const grid=node('div','','metrics');for(const c of metrics){const item=node('div');const stale=!d.fresh||!c.observed_at||Date.now()/1000-c.observed_at>c.max_age_seconds;const value=node('strong',c.latest_value==null?'—':Number(c.latest_value).toLocaleString(undefined,{maximumFractionDigits:3})+' '+c.unit);item.append(node('span',c.name+(c.configured_role?' · '+c.configured_role.replace(/_/g,' '):'')),value);if(stale){item.classList.add('measurement-stale');value.tabIndex=0;value.title='Last known · '+(c.observed_at?new Date(c.observed_at*1000).toLocaleString():'Timestamp unavailable')+' · '+(!d.fresh?'Device observation not current':'Measurement timestamp missing or expired');value.setAttribute('aria-label',value.textContent+' · '+value.title);}else item.append(node('small',new Date(c.observed_at*1000).toLocaleString()));grid.append(item);}panel.append(grid);
    const history=node('div','','provider-homes'),pick=node('select'),output=node('div');for(const c of metrics)pick.append(new Option(c.name+' · '+c.unit,c.id));const button=node('button','Show last 24 hours','page-secondary');button.disabled=!metrics.length;button.onclick=async()=>{const current=generation,serial=popupDevice?.serial;try{const {data}=await rawRequest('/api/v1/measurement-channels/'+encodeURIComponent(pick.value)+'/samples');if(current!==generation||popupDevice?.serial!==serial)return;output.replaceChildren();const rows=Array.isArray(data)?data:[];if(!rows.length){output.append(node('p','No samples yet','muted'));return;}const channel=metrics.find(x=>String(x.id)===pick.value);if(['energy','gas_volume'].includes(channel?.quantity)&&rows.length>1){let amount=0,resets=0;for(let i=1;i<rows.length;i++){const delta=rows[i].value-rows[i-1].value;if(delta>=0)amount+=delta;else resets++;}output.append(node('p','Recorded increase: '+amount.toFixed(3)+' '+channel.unit+(resets?' · meter reset / discontinuity excluded':'')));}const table=node('div');for(const row of rows.slice(-60).reverse())table.append(node('p',new Date(row.observed_at*1000).toLocaleString()+' · '+row.value+' '+(channel?.unit||''),'muted'));output.append(table);}catch(e){output.textContent=e.message;}};history.append(node('h4','Measurement history'),pick,button,output);panel.append(history);
}
async function hapUnpair(a,bridge){
    if(busy||hapBusy)return;const current=generation,path='/api/v1/providers/'+encodeURIComponent(a.id)+'/hap';let status=null;
    try{({data:status}=await rawRequest(path,'POST',{action:'pairing_status',id:bridge}));}catch(e){/* unknown controller list requires the same explicit warning */}
    if(current!==generation)return;
    const result=await appDialog({kind:'delete',context:'Providers · HAP',title:'Unpair Internet Bridge',message:'Remove the current HAP controller pairing from '+a.name+'?',detail:{title:a.name,path:bridge},note:'Warning: removing this pairing can remove ALL HAP pairings from the bridge, including Production, Apple Home and other controllers. '+(status?.last_administrator?'This is the last administrator pairing. All pairings will be removed.':status?.known?'Registered controller count: '+status.controllers.length+'.':'Registered controllers could not be verified.')+' Existing history and topology assignments are retained.',acknowledgement:'I understand that all pairings may be lost and want to continue.',action:'Unpair'});
    if(!result?.acknowledged||current!==generation)return;busy=true;try{await rawRequest(path,'POST',{action:'unpair',id:bridge,acknowledged:true});await tadoStatus();await loadInventory(true);$('provider-feedback').textContent='HAP pairing removed';if(detailTab==='connections')renderBridgeConnections();}catch(e){busy=false;await appMessage('Unable to confirm unpairing',e.message+' Local credentials are retained if removal failed or could not be confirmed.','error','Providers');}finally{busy=false;}
}
async function hapAuthorize(a,bridge){
    if(busy||hapBusy)return;const current=generation;const r=await appDialog({kind:'confirm',context:'Providers · HAP',title:'Authorize additional controller',message:'Paste the enrollment request generated by the other Climate Gateway environment. This authorizes a new non-administrator HAP controller.',fields:[{key:'request',label:'Public enrollment request',type:'textarea',required:true}],acknowledgement:'I trust this controller and authorize access to this bridge.',action:'Authorize'});if(!r?.acknowledged||current!==generation)return;
    try{busy=true;const {data}=await rawRequest('/api/v1/providers/'+encodeURIComponent(a.id)+'/hap','POST',{action:'authorize_controller',id:bridge,request:JSON.parse(r.fields.request),acknowledged:true});busy=false;if(current!==generation)return;await appDialog({kind:'success',context:'Providers · HAP',title:'Controller authorized',message:'Copy the public approval below into the requesting environment. No private key is included.',fields:[{key:'approval',label:'Public enrollment approval',type:'textarea',value:JSON.stringify(data),readOnly:true}],action:'Done',cancel:false});}catch(e){busy=false;if(current===generation)await appMessage('Authorization failed',e.message,'error','Providers');}finally{busy=false;}
}
async function hapEnroll(bridge){
    if(busy||hapBusy)return;const current=generation,target=hapLinkTarget;try{busy=true;const {data}=await rawRequest('/api/v1/providers/hap/enrollment','POST',{action:'prepare',id:bridge.id});busy=false;if(current!==generation)return;const result=await appDialog({kind:'input',context:'Providers · HAP',title:'Enroll independent HAP controller',guide:/tado|^IB[0-9]/i.test(bridge.name||'')?'hap':'generic',message:'Copy the public request into Authorize controller on an already paired administrator environment running this release. Then paste its approval below. The private key remains in this environment.',fields:[{key:'request',label:'Public enrollment request',type:'textarea',readOnly:true,value:JSON.stringify(data)},{key:'name',label:'Provider name',required:true,value:bridge.name||bridge.id,maxLength:150},{key:'approval',label:'Public enrollment approval',type:'textarea',required:true}],action:'Connect'});if(!result||current!==generation)return;busy=true;const enrolled=await rawRequest('/api/v1/providers/hap/enrollment','POST',{action:'complete',id:bridge.id,name:result.fields.name,approval:JSON.parse(result.fields.approval)});if(current!==generation)return;if(target){busy=false;await finishBridgePairing(enrolled.data.id,target);return;}closeProviderAfterLocal();await tadoStatus();await loadInventory(true);$('provider-feedback').textContent='Independent HAP controller paired';}catch(e){busy=false;if(current===generation)await appMessage('Enrollment failed',e.message,'error','Providers');}finally{busy=false;}
}

/** Local, original setup illustrations: no external image loading. */
function providerPicture(kind){const img=node('img');img.className='provider-picture';img.src='./provider-images/'+(kind==='http'?'device-http':kind)+'.svg';img.alt=({homey:'Homey P1 dongle',shelly:'Shelly X1 and XL displays',tado:'Tado heating devices',hap:'Tado Internet Bridge',generic:'HomeKit accessory',http:'HTTP data source'})[kind]+' (illustration)';return img;}
function providerGuide(kind){
    const guides={
        http:{steps:[['Endpoint','Enter an HTTP or HTTPS API URL. For private LAN endpoints ask the server administrator to allowlist the destination IP.'],['Request','GET is the default. POST is permitted only for an endpoint that is safe to repeat automatically. Use HTTPS for credentials. Enter custom headers as a JSON object; use Authorization for Basic or Bearer authentication.'],['Map measurements','Test the connection, select numeric response fields and configure their meaning, units and optional timestamp. No scripts or expressions are executed.']]},
        homey:{steps:[['Connect the dongle','Plug the dongle into the P1 port and set up Wi-Fi in the Homey app.'],['Enable Local API','In Homey: Devices → press and hold Energy Dongle → Settings → Advanced Settings → Local API → Enabled.'],['Find its IP address','Use your router’s connected-device list. Enter the private address and leave port 80 unless configured otherwise.']],url:'https://support.homey.app/hc/en-us/articles/18985951863452-Homey-Energy-Dongle-Local-API'},
        shelly:{steps:[['Connect to Wi-Fi','Use the display settings to connect the unit to your network.'],['Find the IP address','On the display: Settings → Network. Copy the IP shown on the screen.'],['Device authentication','If authentication is enabled in the device web interface, enter its local password. This is not your Shelly Cloud password.']],url:'https://kb.shelly.cloud/knowledge-base/shelly-wall-display-web-interface-guide'},
        tado:{steps:[['Tado account','Use the account that already contains your registered homes and heating devices.'],['Connect Tado','Choose a name, create the provider and follow the authorization link. Sign in with Tado and approve access.'],['Local bridge','After discovery, open an Internet Bridge in Device Management and select Connections to configure HAP.']],url:'https://support.tado.com/'},
        hap:{steps:[['Locate the bridge','Keep it powered and on the same local network.'],['Find the setup code','The eight-digit HomeKit code is printed on the side of compatible Tado Internet Bridges.'],['Already paired?','Use Enroll controller with an authorized administrator. Do not reset the bridge to add beta.']],url:'https://support.tado.com/en/articles/3387324-how-do-i-set-up-tado-with-apple-homekit'},
        generic:{steps:[['Identify the accessory','Verify the manufacturer and model on the physical device.'],['Find the HomeKit setup code','Check the accessory label, packaging or manufacturer setup guide. Use the eight-digit code, not a Wi-Fi password.'],['Already paired?','Use additional controller enrollment through an administrator where supported. Never reset a working device just to test beta.']]}
    };const guide=guides[kind],details=node('details','','provider-setup-guide');details.open=true;details.append(node('summary','Setup instructions'));const content=node('div','','provider-guide-content');content.append(providerPicture(kind),node('small','Device illustration · not a product photograph','muted'));
    for(const [i,[title,text]] of guide.steps.entries()){content.append(node('strong',(i+1)+'. '+title),node('p',text));}if(guide.url){const a=node('a','Official manufacturer instructions');a.href=guide.url;a.target='_blank';a.rel='noopener noreferrer';content.append(a);}details.append(content);return details;
}
function hapConnectionLabel(a){if(a.enabled===false)return 'Monitoring paused';const h=hapHealth.get(String(a.id));return h?.error?'Communication failed':h?.observed_at?(Date.now()/1000-h.observed_at<=300?'Operational':'Measurements stale'):'Awaiting local observation';}
function renderBridgeConnections(){
    const panel=$('entity-connections'),ref=popupDevice;panel.replaceChildren();if(!ref?.bridge)return;
    const home=pageHomes.find(h=>String(h.id)===String(ref.homeId));if(!home){panel.append(node('p','Cloud inventory unavailable.','muted'));return;}
    const cloud=homeProviders.find(a=>String(a.id)===String(home.account_id));const cloudId=String(home.account_id??'');
    const primary=node('section','','provider-connection-card');primary.append(node('h3','Tado Cloud API'),node('p',(cloud?.name||'Cloud provider')+' · '+providerHealthLabel(cloud?.health?.status||'unknown')),node('small','Primary device inventory · '+home.name,'muted'));panel.append(primary);
    const local=node('section','','provider-connection-card');local.append(node('h3','Local HAP connection'),node('p','Additional local measurements for verified Tado devices.','muted'));
    const linked=homeProviders.filter(a=>a.integrated_hap&&a.cloud_bridge_serial===ref.serial&&String(a.cloud_account_id)===cloudId);
    for(const a of linked){const line=node('p',a.name+' · '+hapConnectionLabel(a));local.append(line);const actions=node('div','','actions');const refresh=topoButton('Refresh',async()=>{if(busy)return;busy=true;try{await rawRequest('/api/v1/providers/'+encodeURIComponent(a.id)+'/hap','POST',{action:'read',id:a.hap_bridge_id});await tadoStatus();await loadInventory(true);}catch(e){busy=false;await appMessage('HAP refresh failed',e.message,'error','Connections');}finally{busy=false;if(popupDevice===ref)renderBridgeConnections();}});refresh.disabled=a.enabled===false;const toggle=topoButton(a.enabled?'Disable':'Enable',async()=>{await changeProviderEnabled(a.id,!a.enabled);if(popupDevice===ref)renderBridgeConnections();});actions.append(refresh,toggle,topoButton('Authorize controller',()=>hapAuthorize(a,a.hap_bridge_id)),topoButton('Unpair',()=>hapUnpair(a,a.hap_bridge_id)));local.append(actions);}
    if(!linked.length){local.append(node('p','No local connection linked.','muted'));const pick=node('select');pick.setAttribute('aria-label','Existing HAP provider');pick.append(new Option('Choose an existing paired HAP provider',''));for(const a of homeProviders.filter(a=>a.connection_type==='hap'&&a.hap_bridge_id&&!a.integrated_hap))pick.append(new Option(a.name,a.id));const link=topoButton('Verify and link',async()=>{if(!pick.value||busy)return;await finishBridgePairing(pick.value,{cloud_account:cloudId,serial:ref.serial});});link.disabled=true;pick.onchange=()=>{link.disabled=!pick.value||!cloudId;};local.append(pick,link);const add=topoButton('Configure new HAP connection',()=>{if(!cloudId)return;hapLinkTarget={cloud_account:cloudId,serial:ref.serial};providerForm('add');$('provider-choice').hidden=true;$('provider-dialog-title').textContent='Configure HAP connection · '+ref.serial;});add.disabled=!cloudId;local.append(add);}
    const accessories=pageHomes.flatMap(h=>h.devices||[]).filter(d=>(d.hap_sources||[]).some(s=>s.bridge_serial===ref.serial));local.append(node('small',accessories.length+' matched device(s) in current Cloud inventory. Unmatched accessories stay independent.','muted'));local.append(providerGuide('hap'));panel.append(local);
}
async function finishBridgePairing(account,target){
    if(busy)return;const current=generation;busy=true;hapLinkTarget=null;
    try{await rawRequest('/api/v1/providers/hap/link','POST',{account:String(account),cloud_account:String(target.cloud_account),serial:target.serial});if(current!==generation)return;closeProviderAfterLocal();await tadoStatus();await loadInventory(true);if(detailTab==='connections')renderBridgeConnections();}
    catch(e){if(current===generation){busy=false;await appMessage('Unable to verify bridge association',e.message+' The existing HAP pairing is retained as a standalone provider.','error','Connections');}}finally{busy=false;}
}

// Physical rooms are independent of provider zones. The existing dial, report renderer and dialog are reused.

function roomSyncResults(sync,thermostats=[]){const box=node('div','','room-sync-results');for(const r of sync?.results||[]){const d=thermostats.find(x=>x.id===r.device_id||x.zone_id===r.zone_id);box.append(node('p',(d?.name||r.name||r.zone_id||r.device_id||'Thermostat')+' · '+(r.status==='verified'?'Synchronized':r.reason||'Not confirmed'),r.status==='verified'?'room-sync-ok':'field-help'));}return box;}
function roomSyncMessage(sync){return ({verified:'Setpoint synchronized',not_required:'Room setpoint saved · no physical targets',not_requested:'Ready',physical_control_disabled:'Room setpoint saved · physical synchronization disabled',pending:'Physical synchronization pending',unconfirmed:'Setpoint saved · synchronization unconfirmed; demand withheld'})[sync?.status]||'Room configuration saved';}
function roomModel(r){const types=[...new Set(['temperature','humidity'].flatMap(f=>r.measurements?.[f]?.source_types||[]))];const sourceLabel=types.length===1&&types[0]==='hap'?'Local HAP measurements':types.length===1&&types[0]==='cloud'?'Tado Cloud measurements':types.length>1?'Combined room measurements':r.temperature!=null||r.humidity!=null?'Room measurements':'';return {...r,measurement_source_label:sourceLabel,room_control:true,connectivity:r.online?'ONLINE':'OFFLINE',temperature_at:r.observed_at,humidity_at:r.measurements?.humidity?.observed_at?new Date(r.measurements.humidity.observed_at*1000).toISOString():null,overlay_duration_seconds:r.timer_until?Math.max(0,r.timer_until-Date.now()/1000):null,overlay_type:r.mode==='TIMER'?'TIMER':r.mode==='MANUAL'?'MANUAL':null};}
function roomFloorKey(r){return 'room-floor:'+JSON.stringify([r.home_id||r.home,r.floor_id||r.floor]);}
function roomOrderedGroup(group,id,prefs){const order=prefs.order[id]||[],index=new Map(order.map((x,i)=>[x,i]));return [...group].sort((a,b)=>(index.get(a.id)??Infinity)-(index.get(b.id)??Infinity));}
function renderRoomCards(){
    const grid=$('rooms'),actions=$('room-dashboard-actions');grid.replaceChildren();grid.hidden=false;actions.replaceChildren();
    const editing=roomDashboardDraft!==null,prefs=roomDashboardDraft||roomDashboardPrefs;
    const button=(label,action)=>{const b=node('button',label,'page-secondary');b.type='button';b.onclick=action;return b;};
    if(editing){
        actions.append(node('span','Select visible rooms and reorder within each floor.','muted'),button('Cancel',()=>{roomDashboardDraft=null;roomDashboardMessage='';renderRoomCards();}),button('Save dashboard',()=>{roomDashboardPrefs=roomDashboardDraft;roomDashboardDraft=null;roomDashboardMessage='Dashboard preferences saved';try{if(dashboardPreferenceKey)localStorage.setItem(dashboardPreferenceKey+'-rooms',JSON.stringify(roomDashboardPrefs));else roomDashboardMessage='Dashboard updated for this session';}catch(e){roomDashboardMessage='Dashboard updated for this session; browser storage unavailable';}setNotification('dashboard-saved','info','system','Dashboard preferences',roomDashboardMessage);renderRoomCards();}));
    }else{actions.append(button('Edit dashboard',()=>{roomDashboardMessage='';roomDashboardDraft=JSON.parse(JSON.stringify(roomDashboardPrefs));renderRoomCards();}));}
    if(!roomList.length){if(!notificationRecords.get('rooms-unavailable')?.active)grid.append(node('p','No physical rooms configured. Create rooms and assign devices in Device Management.','muted'));return;}
    const groups=new Map();for(const r of roomList){const key=roomFloorKey(r);if(!groups.has(key))groups.set(key,[]);groups.get(key).push(r);}
    let visible=0;
    for(const [id,group] of groups){
        const ordered=roomOrderedGroup(group,id,prefs),rooms=editing?ordered:ordered.filter(r=>!prefs.hidden.includes(r.id));if(!rooms.length)continue;visible+=rooms.length;
        const floorClimate={};for(const f of ['temperature','humidity']){const now=Date.now()/1000;const values=group.filter(r=>r['floor_include_'+f]!==false&&Number.isFinite(r.measurements?.[f]?.value)&&r.measurements[f].observed_at>0&&r.measurements[f].observed_at<=now&&r.measurements[f].valid_until>now).map(r=>r.measurements[f].value);floorClimate[f]={value:values.length?values.reduce((a,b)=>a+b,0)/values.length:null,count:values.length};}
        const first=group[0],label=[first.home,first.floor].filter(Boolean).join(' / '),tiles=node('div','',editing?'room-dashboard-edit-list':'inventory-grid');
        grid.append(dashboardHomeHeading({id,name:label||'Rooms',zones:rooms,floorClimate},tiles,'room',editing),tiles);
        const move=(from,to)=>{if(!roomDashboardDraft)return;const ids=ordered.map(r=>r.id),i=ids.indexOf(from),j=ids.indexOf(to);if(i<0||j<0||i===j)return;ids.splice(i,1);ids.splice(j,0,from);roomDashboardDraft.order[id]=ids;renderRoomCards();};
        for(const [i,r] of rooms.entries()){
            if(editing){const row=node('div','','room-dashboard-edit-row');row.dataset.roomId=r.id;row.draggable=true;row.ondragstart=e=>{e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',r.id);};row.ondragover=e=>{e.preventDefault();e.dataTransfer.dropEffect='move';};row.ondrop=e=>{e.preventDefault();move(e.dataTransfer.getData('text/plain'),r.id);};const label=node('label'),check=node('input');check.type='checkbox';check.checked=!prefs.hidden.includes(r.id);check.setAttribute('aria-label','Show '+r.name);check.onchange=()=>{const hidden=new Set(roomDashboardDraft.hidden);if(check.checked)hidden.delete(r.id);else hidden.add(r.id);roomDashboardDraft.hidden=[...hidden];};label.append(check,node('span',r.name));const up=button('↑',()=>move(r.id,rooms[i-1]?.id)),down=button('↓',()=>move(r.id,rooms[i+1]?.id));up.disabled=i===0;down.disabled=i===rooms.length-1;up.setAttribute('aria-label','Move '+r.name+' up');down.setAttribute('aria-label','Move '+r.name+' down');row.append(label,node('small',formatValue(r.temperature,'°C'),'muted'),up,down);tiles.append(row);continue;}
            const card=heatingTile(roomModel(r));card.title=!r.enabled?'Room regulation disabled'+(Number.isFinite(r.advisory_power_demand)?' · Estimated demand (not active): '+r.advisory_power_demand+'%':''):r.demand_valid?'Effective room demand · '+roomDemandStrategyLabel(r.demand_strategy):('Demand unavailable · '+(r.demand_reason||'unknown').replaceAll('_',' '));
            card.tabIndex=0;card.setAttribute('role','button');card.setAttribute('aria-label','Room '+r.name);card.classList.add('entity-tile');card.onclick=()=>openRoomPopup(r);card.onkeydown=e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();card.click();}};tiles.append(card);
        }
    }
    if(!visible)grid.append(node('p','All rooms are hidden. Use Edit dashboard to show rooms.','muted'));
}
async function loadRoomList(force=false){
    const seq=++roomListSequence,current=generation;try{const {data}=await rawRequest('/api/v1/rooms?verbose=yes');if(current!==generation||seq!==roomListSequence||!sessionActive)return false;
        if(!Array.isArray(data.rooms))throw Error('Room inventory unavailable');roomList=data.rooms;resolveNotification('rooms-unavailable');renderRoomCards();$('room-status').textContent=data.environment==='beta'?(data.thermostat_sync_enabled?'Beta · thermostat setpoint testing enabled; CoCoS equipment control disabled':'Beta · room demand for validation only; physical control disabled'):'';
        if(popupRoom){const r=roomList.find(x=>x.id===popupRoom.id);if(!r){closeEntity();return true;}popupRoom=r;if(roomConfigEditor?.refresh)roomConfigEditor.refresh(r,force);if(detailTab==='control'&&(force||(!$('entity-control').dataset.editPending&&!$('entity-control').dataset.controlLocked))){if(force)$('entity-control').dataset.roomSignature='';renderPhysicalRoomControl(r);}}
        return true;
    }catch(e){if(current===generation&&seq===roomListSequence){setNotification('rooms-unavailable','error','system','Rooms unavailable',e.message);roomList=[];renderRoomCards();}return false;}
}
function renderPhysicalRoomControl(r,panel=$('entity-control')){
    const model=roomModel(r);const signature=JSON.stringify({...model,calculated_at:0,temperature_forecast:null,power_demand_details:null});if(panel.dataset.roomSignature===signature)return;
    panel.replaceChildren();panel.dataset.roomSignature=signature;delete panel.dataset.editPending;delete panel.dataset.controlLocked;renderThermostat(panel,model);
    if(r.air_quality!=null)panel.append(node('p','CO₂: '+r.air_quality+' ppm'));
    panel.append(node('p',r.demand_valid?'Effective room demand: '+r.power_demand+'% · '+roomDemandStrategyLabel(r.demand_strategy):'Demand unavailable · '+(r.demand_reason||'unknown').replaceAll('_',' '),'field-help'));
    panel.append(node('p','Device demand: '+formatValue(r.device_demand,'%')+' · Calculated demand: '+formatValue(r.calculated_demand,'%'),'field-help'));
    if(!r.enabled)panel.append(node('p','Room disabled. Enable it at the top of the room configuration. Monitoring remains active.'+(Number.isFinite(r.advisory_power_demand)?' Current estimate (not active): '+r.advisory_power_demand+'%.':''),'field-help')); 
    if(r.manual_sync_only)panel.append(node('p','Shelly targets support manual setpoints only. Remove the Shelly synchronization target to use Schedule, Timer or OFF; this does not change the local thermostat.','field-help'));
    if(!r.physical_control_enabled)panel.append(node('p',r.thermostat_sync_enabled?'Thermostat setpoint testing enabled. CoCoS equipment control remains disabled.':'Physical control disabled. Do not use this environment to drive live equipment.','field-help'));
    if(r.sync?.results?.length)panel.append(roomSyncResults(r.sync));
    if(r.thermostat_sync_enabled&&['unconfirmed','pending','physical_control_disabled'].includes(r.sync?.status)&&r.control_enabled&&r.mode==='MANUAL'){const retry=node('button','Retry synchronization','page-secondary');retry.type='button';retry.onclick=async()=>{retry.disabled=true;panel.dataset.editPending='true';panel.roomControlStateChanged?.();pendingWrites++;try{const {data}=await rawRequest('/api/v1/rooms/'+encodeURIComponent(r.id)+'/setpoint','PUT',{revision:r.revision,temperature:r.manual_target});roomActionMessage=roomSyncMessage(data.sync);panel.roomControlConfirmed?.(data);delete panel.dataset.editPending;panel.roomControlStateChanged?.();await loadRoomList(true);}catch(e){if(retry.isConnected)retry.after(node('p',e.message,'field-help'));}finally{pendingWrites--;delete panel.dataset.editPending;panel.roomControlStateChanged?.();retry.disabled=false;}};panel.append(retry);}
}
function openRoomPopup(r){
    if($('entity-dialog').open)closeEntity();popupRoom=r;roomActionMessage='';popupDevice=null;detailRevision++;$('performance-entity').value='';$('entity-title').textContent=r.name;$('entity-device-picture').hidden=true;$('entity-control').dataset.roomSignature='';$('entity-dialog').classList.add('zone-detail');$('entity-dialog').showModal();showRoomDetail(advanced&&userRole==='admin'?'configuration':'control');
}
function showRoomDetail(tab){
    restoreRoomWorkspace();roomConfigEditor=null;
    const setup=advanced&&userRole==='admin';if(setup)tab='configuration';else if(!['control','graphs'].includes(tab))tab='control';detailTab=tab;detailRevision++;$('entity-dialog').dataset.view=tab;$('entity-dialog').classList.toggle('control-view',tab==='control');
    for(const b of document.querySelectorAll('[data-detail]')){b.hidden=setup||!['control','graphs'].includes(b.dataset.detail);b.setAttribute('aria-pressed',String(b.dataset.detail===tab));if(b.dataset.detail==='control')b.textContent='Control';}
    for(const id of ['entity-control','entity-room-config','entity-device-name','entity-topology','entity-connections','entity-tile','entity-raw','entity-notifications','entity-audit','performance'])$(id).hidden=true;
    $('entity-config').hidden=true;$('report-note').hidden=true;$('performance-result').hidden=tab!=='metrics';$('trend-view').hidden=tab!=='graphs';$('trend-toolbar').hidden=!['graphs','metrics'].includes(tab);$('trend-full').hidden=tab!=='graphs';
    if(tab!=='graphs')setTrendFull(false);if(tab==='control'){$('entity-control').hidden=false;$('entity-control').dataset.roomSignature='';renderPhysicalRoomControl(popupRoom);}
    if(tab==='configuration'){$('entity-dialog').classList.add('room-advanced-workspace');$('entity-tabs').hidden=true;$('entity-room-config').hidden=false;void renderRoomConfiguration();}
    if(['graphs','metrics'].includes(tab)){$('performance').hidden=false;trendReport=null;clearPerformanceChart();$('trend-legend').replaceChildren();$('trend-values').replaceChildren();$('trend-forecast-summary').hidden=true;$('performance-result').textContent='Loading…';void loadPerformance();}
}
async function renderRoomConfiguration(){
    const ref=popupRoom?.id,rev=detailRevision,current=generation,panel=$('entity-room-config');panel.replaceChildren(node('p','Loading configuration…','muted'));
    try{const {data}=await rawRequest('/api/v1/rooms/'+encodeURIComponent(ref)+'/configuration');if(current!==generation||rev!==detailRevision||popupRoom?.id!==ref)return;
        const s=JSON.parse(JSON.stringify(data.settings)),form=node('form','','room-settings-form');s.demand_strategy??='calculated';s.temperature_correction??=0;panel.replaceChildren(form);
        const heading=node('div','','room-workspace-heading'),headingText=node('div');headingText.append(node('h2',popupRoom.name),node('p',[popupRoom.home,popupRoom.floor].filter(Boolean).join(' / '),'muted'));const roomSwitch=node('button','','room-enabled-switch page-secondary');roomSwitch.type='button';roomSwitch.setAttribute('role','switch');roomSwitch.setAttribute('aria-label','Room enabled');
        function drawRoomSwitch(){roomSwitch.setAttribute('aria-checked',String(s.enabled));roomSwitch.replaceChildren(node('span','','room-switch-track'),node('span',s.enabled?'Room enabled':'Room disabled'));}
        roomSwitch.onclick=()=>{if(saving||controlPending())return;s.enabled=!s.enabled;drawRoomSwitch();updateSaveState();};drawRoomSwitch();headingText.append(roomSwitch);heading.append(headingText);form.append(heading);
        const layout=node('div','','room-workspace-layout'),main=node('div','','room-workspace-main'),summary=node('aside','','room-workspace-summary');layout.append(main,summary);form.append(layout);
        const metrics=node('div','','room-workspace-metrics');main.append(metrics);
        const strategyGroup=node('div','','room-demand-strategy'),strategyLabel=node('label','Demand strategy'),strategySelect=node('select');
        for(const key of ['devices','calculated','highest','average','lowest'])strategySelect.append(new Option(roomDemandStrategyLabel(key),key));
        strategySelect.value=s.demand_strategy;strategySelect.oninput=strategySelect.onchange=()=>{s.demand_strategy=strategySelect.value;};strategyLabel.append(strategySelect);strategyGroup.append(strategyLabel);
        const demandComparison=node('small','','muted');strategyGroup.append(demandComparison);main.append(strategyGroup);const nav=node('nav','','room-workspace-tabs');nav.setAttribute('aria-label','Room setup sections');main.append(nav);const cards=node('div','','room-workspace-cards');main.append(cards);const tabs=['Overview','Devices & sensors','Heating control','History','Performance','Advanced'];const sections=[];
        const controlColumn=node('div','','room-overview-control'),controlPanel=node('div','','room-shared-control'),controlNotice=node('p','','field-help'),stack=node('div','','room-overview-settings');controlColumn.append(controlNotice,controlPanel);cards.append(controlColumn,stack);
        const collapseKey=dashboardPreferenceKey?dashboardPreferenceKey+'-room-settings-groups':null,collapsePrefs=roomGroupPrefs;
        function rememberGroup(name,open){if(roomGroupPrefs!==collapsePrefs)return;collapsePrefs[name]=open;try{if(collapseKey)localStorage.setItem(collapseKey,JSON.stringify(collapsePrefs));}catch(e){}}
        function disclosure(title,body,defaultOpen=true,glyph=null){const el=node('details','','room-workspace-disclosure'),h=node('summary');if(glyph)h.append(icon(glyph,''));h.append(node('span',title));el.append(h,body);el.open=typeof collapsePrefs[title]==='boolean'?collapsePrefs[title]:defaultOpen;el.ontoggle=()=>rememberGroup(title,el.open);return el;}
        const section=(title,desc,views)=>{const body=node('div','','room-workspace-card-body');const el=disclosure(title,body,!['Quick settings','Demand calculation'].includes(title),({'Quick settings':'settings','Demand calculation':'flame','Measurements':'thermometer','Synchronize room settings with':'link','Thermostat demand priority':'layers','Prediction and calculated demand':'gauge','History':'chart','Performance':'chart'})[title]||'settings');el.classList.add('room-workspace-card');if(desc)body.append(node('p',desc,'field-help'));if(['History','Performance'].includes(title))el.classList.add('room-workspace-history');sections.push({el,body,views,title});cards.append(el);return body;};
        const quick=section('Quick settings','Basic room settings and comfort limits.',['Overview','Heating control']);const demand=section('Demand calculation','How heating demand is determined.',['Overview','Heating control']);const sourcesCard=section('Measurements','Choose sources and how to combine their values.',['Overview','Devices & sensors']);const syncCard=section('Synchronize room settings with','Choose which thermostats receive this room’s setpoint.',['Overview','Devices & sensors']);const priorityCard=section('Thermostat demand priority','The priority order selects the schedule and legacy reported demand. The room device-demand strategy uses the highest fresh numeric demand across unique assigned provider zones.',['Heating control','Devices & sensors']);const predictionCard=section('Prediction and calculated demand','Advanced calculation and freshness settings.',['Advanced']);const historyCard=section('History','Detailed measurements, forecast and audit events.',['History']);historyCard.classList.add('room-workspace-history');const performanceCard=section('Performance','Temperature regulation and detailed statistics.',['Performance']);performanceCard.classList.add('room-workspace-history','room-workspace-performance');
        function selectTab(tab){
            if(controlPanel.dataset.editPending==='true')return;reportSequence++;reportPending=false;const overview=tab==='Overview';cards.classList.toggle('room-overview-layout',overview);controlColumn.hidden=!overview;stack.hidden=!overview;for(const {el,views} of sections){el.hidden=!views.includes(tab);(overview?stack:cards).append(el);}if(overview){const demandGroup=sections.find(x=>x.title==='Demand calculation').el;stack.prepend(demandGroup);}for(const b of nav.children)b.setAttribute('aria-pressed',String(b.textContent===tab));
            roomAdvancedHistory=tab==='History';const report=$('performance'),metricsView=tab==='Performance';
            $('entity-dialog').classList.toggle('room-advanced-performance',metricsView);
            if(roomAdvancedHistory||metricsView){(metricsView?performanceCard:historyCard).append(report);report.hidden=false;$('trend-toolbar').hidden=false;$('trend-full').hidden=true;$('trend-view').hidden=metricsView;$('performance-result').hidden=!metricsView;$('performance-result').textContent='Loading…';trendReport=null;clearPerformanceChart();void loadPerformance();}
            else{report.hidden=true;if(report.parentElement!==$('entity-dialog'))$('entity-dialog').insertBefore(report,$('entity-audit'));}
        }
        for(const tab of tabs){const b=node('button',tab,'page-secondary');b.type='button';b.prepend(icon(({'Overview':'house','Devices & sensors':'monitor','Heating control':'flame','History':'chart','Performance':'chart','Advanced':'settings'})[tab],''));b.onclick=()=>selectTab(tab);nav.append(b);}
        const meta=node('div','','room-setting-grid room-quick-meta');for(const [label,value] of [['Room name',popupRoom.name],['Floor',popupRoom.floor||'—']]){const l=node('div');l.append(node('small',label,'muted'),node('strong',value));meta.append(l);}quick.append(meta);const manage=node('button','Edit name or floor in Device Management','page-secondary');manage.type='button';manage.onclick=()=>void guardRoomConfiguration(async()=>{closeEntity();showPage('topology');if(!topologyDoc)await loadTopology();if(topologyDoc)topoSelect(ref);});quick.append(manage);
        const preview=node('div','','room-workspace-preview'),thermostatSummary=node('div','','room-workspace-summary-list'),sensorSummary=node('div','','room-workspace-summary-list'),mini=node('div','','room-workspace-mini');summary.append(preview,disclosure('Assigned thermostats',thermostatSummary),disclosure('Primary sensors',sensorSummary),disclosure('Temperature (24h)',mini));const syncResults=node('div');summary.append(syncResults);
        function refreshSummary(r=popupRoom){drawRoomSwitch();strategySelect.value=s.demand_strategy;demandComparison.textContent='Device: '+formatValue(r.device_demand,'%')+' · Calculated: '+formatValue(r.calculated_demand,'%')+(s.demand_strategy!==r.demand_strategy&&r.demand_strategy?' · Save to apply selected strategy':'');for(const h of sourcesCard.querySelectorAll('summary[data-source-field]')){const f=h.dataset.sourceField;const selected=(data.available_sources[f]||[]).filter(c=>s.sources[f].includes(c.id));h.textContent=h.dataset.label+' · '+(selected.length===1?selected[0].name:s.sources[f].length+' selected')+' · '+s.aggregation[f];}metrics.replaceChildren();for(const [label,value,unit,glyph] of [['Temperature',r.temperature,'°C','thermometer'],[s.target_temperature!==r.manual_target?'Setpoint (draft)':'Setpoint',s.target_temperature!==r.manual_target?s.target_temperature:r.target_temperature,'°C','target'],['Humidity',r.humidity,'%','droplet'],[s.target_temperature!==r.manual_target?'Saved demand':'Demand',r.demand_valid?r.power_demand:null,'%','flame']]){const item=node('div','','room-workspace-metric');const reading=node('strong',value==null?'—':Number(value).toFixed(unit==='°C'?1:0)+unit);if(label==='Temperature'){const mark=roomCorrectionMark(r);if(mark)reading.append(mark);}item.append(icon(glyph,''),node('small',label),reading);metrics.append(item);}preview.replaceChildren(icon('door',''),node('h3',r.name),node('p',(r.floor||'')+' · '+Number(s.target_temperature).toFixed(1)+'°C','muted'));thermostatSummary.replaceChildren();for(const d of data.thermostats){const row=node('div','','room-summary-row');row.append(node('span',d.name),node('small',d.online===true?'Online':d.online===false?'Offline':'Unknown','muted'));thermostatSummary.append(row);}if(!data.thermostats.length)thermostatSummary.append(node('p','No thermostats assigned.','muted'));sensorSummary.replaceChildren();for(const [f,label] of [['temperature','Temperature'],['humidity','Humidity'],['air_quality','Air quality']]){const selected=(data.available_sources[f]||[]).filter(c=>s.sources[f].includes(c.id));const row=node('div','','room-summary-row');row.append(node('span',label),node('small',selected.map(c=>c.name).join(', ')||'Not selected','muted'));sensorSummary.append(row);}syncResults.replaceChildren(roomSyncResults(r.sync,data.thermostats));}
        function miniChart(report){mini.replaceChildren();const pts=(report.points||[]).filter(p=>Number.isFinite(p.trend_temperature)&&Number.isFinite(p.at));if(pts.length<2){mini.append(node('p','Not enough temperature history yet.','muted'));return;}const lo=Math.floor(Math.min(...pts.map(p=>p.trend_temperature))-1),hi=Math.ceil(Math.max(...pts.map(p=>p.trend_temperature))+1),start=report.start,end=report.end;const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg');svg.setAttribute('viewBox','0 0 250 120');svg.setAttribute('role','img');svg.setAttribute('aria-label','Actual temperature over the last 24 hours');for(let i=0;i<4;i++){const y=10+i*30,l=document.createElementNS(ns,'line');l.setAttribute('x1','26');l.setAttribute('x2','245');l.setAttribute('y1',y);l.setAttribute('y2',y);l.setAttribute('stroke','var(--line)');svg.append(l);const text=document.createElementNS(ns,'text');text.setAttribute('x','0');text.setAttribute('y',y+4);text.setAttribute('fill','var(--muted)');text.setAttribute('font-size','10');text.textContent=(hi-i*(hi-lo)/3).toFixed(1)+'°';svg.append(text);}let segment=[];const flush=()=>{if(segment.length<2){segment=[];return;}const line=document.createElementNS(ns,'polyline');line.setAttribute('points',segment.join(' '));line.setAttribute('fill','none');line.setAttribute('stroke','var(--accent)');line.setAttribute('stroke-width','2');svg.append(line);segment=[];};let previous=null;for(const p of pts){if(previous!==null&&p.at-previous>180)flush();segment.push((26+219*(p.at-start)/Math.max(1,end-start))+','+(10+90*(hi-p.trend_temperature)/(hi-lo)));previous=p.at;}flush();mini.append(svg,node('small','Last 24 hours · observed data','muted'));}
        mini.append(node('p','Loading history…','muted'));void rawRequest('/api/v1/rooms/'+encodeURIComponent(ref)+'/history?minutes=1440').then(({data:report})=>{if(form.isConnected&&popupRoom?.id===ref)miniChart(report);}).catch(()=>{if(form.isConnected)mini.replaceChildren(node('p','History unavailable.','muted'));});
        const field=(parent,label,el)=>{const l=node('label',label);l.append(el);parent.append(l);return el;};
        const number=(parent,label,key,min,max,step=0.1)=>{const input=node('input');input.type='number';input.min=String(min);input.max=String(max);input.step=String(step);input.required=true;input.value=s[key];input.oninput=()=>{s[key]=input.valueAsNumber;};return field(parent,label,input);};
        const check=(parent,label,checked,change,disabled=false)=>{const l=node('label','','room-source-option'),input=node('input');input.type='checkbox';input.checked=checked;input.disabled=disabled;input.onchange=()=>change(input.checked);l.append(input,node('span',label));parent.append(l);};
        check(quick,'Include temperature in floor average',s.floor_include_temperature!==false,v=>s.floor_include_temperature=v);check(quick,'Include humidity in floor average',s.floor_include_humidity!==false,v=>s.floor_include_humidity=v);
        const grid=node('div','','room-inline-fields');quick.append(grid);const setpointField=number(grid,'Temperature setpoint (°C)','target_temperature',5,25);number(grid,'Minimum comfort setpoint (°C)','comfort_minimum',5,25);number(grid,'Maximum setpoint (°C)','maximum_setpoint',5,25);const tolerance=node('div','','room-inline-fields');demand.append(tolerance);number(tolerance,'Lower tolerance (°C)','lower_tolerance',0,5);number(tolerance,'Upper tolerance (°C)','upper_tolerance',0,5);number(tolerance,'Settling exclusion (minutes)','settling_minutes',0,1440,1);number(predictionCard,'Maximum measurement age (seconds)','max_age_seconds',30,3600,1);
        syncCard.append(node('p',data.thermostat_sync_enabled?'Physical setpoint synchronization enabled.':'Physical synchronization disabled in this environment.','field-help'));syncCard.append(node('p','Tado zones share one command; Shelly supports manual setpoints only.','field-help'));
        if(!data.thermostats.length)syncCard.append(node('p','No eligible thermostat detected. Assign a thermostat in Device Management.','muted'));
        for(const d of data.thermostats)check(syncCard,d.name+' · '+d.zone_name+(d.control_supported?'':(' (unavailable for synchronization'+(d.control_reason?' — '+d.control_reason:'')+')')),s.setpoint_devices.includes(d.id),v=>s.setpoint_devices=v?[...s.setpoint_devices,d.id]:s.setpoint_devices.filter(x=>x!==d.id),!d.control_supported&&!s.setpoint_devices.includes(d.id));
        for(const id of s.setpoint_devices.filter(id=>!data.thermostats.some(d=>d.id===id)))check(syncCard,'Unavailable target · '+id,true,v=>{if(!v)s.setpoint_devices=s.setpoint_devices.filter(x=>x!==id);});
        for(const [f,label] of [['temperature','Temperature'],['humidity','Humidity'],['air_quality','Air quality (CO₂)']]){
            const group=node('details','','room-setting-group room-source-group');sourcesCard.append(group);const groupHeading=node('summary',label);groupHeading.dataset.sourceField=f;groupHeading.dataset.label=label;group.append(groupHeading);const sourceKey='measurement:'+f;group.open=collapsePrefs[sourceKey]===true;group.ontoggle=()=>rememberGroup(sourceKey,group.open);const sources=data.available_sources[f]||[];
            for(const c of sources){const suffix=c.value==null?' · unavailable':' · '+c.value+(c.available?'':' (unavailable)');check(group,c.name+suffix,s.sources[f].includes(c.id),v=>{s.sources[f]=v?[...s.sources[f],c.id]:s.sources[f].filter(x=>x!==c.id);});}
            for(const id of s.sources[f].filter(id=>!sources.some(c=>c.id===id)))check(group,'Previously selected · unavailable ('+id+')',true,v=>{if(!v)s.sources[f]=s.sources[f].filter(x=>x!==id);});
            if(!sources.length&&!s.sources[f].length)group.append(node('p','No matching room sensors assigned.','muted'));
            const sel=node('select');sel.append(new Option('Average','average'),new Option('Highest','highest'),new Option('Latest measurement','latest'));sel.value=s.aggregation[f];sel.onchange=()=>s.aggregation[f]=sel.value;field(group,'Calculation method',sel);
            if(f==='temperature'){number(group,'Temperature correction (°C)','temperature_correction',-5,5);group.append(node('small','Applied to the combined room temperature. Individual device measurements remain unchanged.','field-help'));}
        }
        priorityCard.append(node('p','A valid 0% is not skipped. A Shelly on/off report is not a percentage.','field-help'));
        const list=node('div','','room-priority-list');priorityCard.append(list);
        function order(){list.replaceChildren();for(const [i,id] of s.priority.entries()){const row=node('div','','tile-order-row'),d=data.thermostats.find(x=>x.id===id);row.append(node('span',(i+1)+'. '+(d?d.name+' · '+d.zone_name:'Unavailable · '+id)));for(const [label,delta] of [['↑',-1],['↓',1]]){const b=node('button',label,'page-secondary');b.type='button';b.disabled=i+delta<0||i+delta>=s.priority.length;b.setAttribute('aria-label','Move '+(d?.name||id)+(delta<0?' up':' down'));b.onclick=()=>{[s.priority[i],s.priority[i+delta]]=[s.priority[i+delta],s.priority[i]];order();updateSaveState();};row.append(b);}const remove=node('button','×','page-secondary');remove.type='button';remove.setAttribute('aria-label','Remove '+(d?.name||id));remove.onclick=()=>{s.priority=s.priority.filter(x=>x!==id);order();updateSaveState();};row.append(remove);row.draggable=true;row.ondragstart=e=>e.dataTransfer.setData('text/plain',id);row.ondragover=e=>e.preventDefault();row.ondrop=e=>{e.preventDefault();if(roomConfigEditor?.saving())return;const from=s.priority.indexOf(e.dataTransfer.getData('text/plain'));if(from>=0){const moved=s.priority.splice(from,1)[0];s.priority.splice(i,0,moved);order();updateSaveState();}};list.append(row);}const add=node('select');add.append(new Option('Add thermostat…',''),...data.thermostats.filter(d=>!s.priority.includes(d.id)).map(d=>new Option(d.name+' · '+d.zone_name,d.id)));add.onchange=()=>{if(add.value){s.priority.push(add.value);order();updateSaveState();}};field(list,'Add to priority list',add);}
        order();
        const pred=s.prediction;check(predictionCard,'Enable forecasts',pred.enabled,v=>pred.enabled=v);check(predictionCard,'Use prediction in demand',pred.use_prediction,v=>pred.use_prediction=v);
        const predGrid=node('div','','room-setting-grid');predictionCard.append(predGrid);for(const [key,label,min,max,step] of [['demand_band','Demand band (°C)',0.1,10,0.1],['prediction_horizon','Prediction horizon (hours)',1,4,1],['prediction_influence','Prediction influence (%)',0,100,1],['minimum_minutes','Minimum history (minutes)',5,360,1],['minimum_samples','Minimum samples',3,100,1],['window_minutes','Maximum history window (minutes)',15,360,1],['gap_minutes','Maximum gap (minutes)',1,120,1]]){const el=node('input');el.type='number';el.min=min;el.max=max;el.step=step;el.required=true;el.value=pred[key];el.oninput=()=>pred[key]=el.valueAsNumber;field(predGrid,label,el);}
        const footer=node('div','','room-save-footer'),feedback=createSaveFeedback(),save=node('button','Save room configuration','primary');save.type='submit';
        const cancel=node('button','Cancel','page-secondary');cancel.type='button';cancel.onclick=()=>void guardRoomConfiguration(closeEntity);footer.append(feedback.element,cancel,save);heading.append(footer);selectTab('Overview');refreshSummary();
        let saved=JSON.stringify(s),saving=false;
        const dirty=()=>JSON.stringify(s)!==saved;
        const active=()=>current===generation&&rev===detailRevision&&popupRoom?.id===ref&&form.isConnected;
        function controlPending(){return controlPanel.dataset.editPending==='true';}
        function updateControlLock(){const pending=controlPending();for(const {el} of sections)el.inert=pending;roomSwitch.disabled=pending||saving;strategyGroup.inert=pending||saving;controlPanel.inert=saving||dirty()||(!pending&&popupRoom?.revision!==data.revision);controlNotice.textContent=dirty()?'Save or discard configuration changes before using the temperature control.':(!pending&&popupRoom?.revision!==data.revision?'Room settings changed elsewhere. Reopen to reload.':'');controlNotice.hidden=!controlNotice.textContent;save.disabled=saving||pending||!dirty();}
        function refreshAdvanced(r=popupRoom,force=false){refreshSummary(r);if(!controlPending()&&!saving&&!dirty()&&r.revision===data.revision){if(force)controlPanel.dataset.roomSignature='';renderPhysicalRoomControl(r,controlPanel);}updateControlLock();}
        controlPanel.roomControlStateChanged=updateControlLock;
        controlPanel.roomControlConfirmed=result=>{if(!active()||!Number.isInteger(result.revision)||!result.settings)return;data.revision=result.revision;Object.assign(s,result.settings);setpointField.value=s.target_temperature;saved=JSON.stringify(s);refreshSummary();feedback.show(['pending','unconfirmed'].includes(result.sync?.status)?'warning':'success','Room setpoint saved',roomSyncMessage(result.sync));};
        roomConfigEditor={dirty,saving:()=>saving||controlPending(),refresh:refreshAdvanced};
        function updateSaveState(){
            if(saving)return;
            refreshSummary();
            updateControlLock();
            if(dirty())feedback.show('idle','Unsaved changes');else feedback.show('idle','No unsaved changes');
        }
        form.addEventListener('invalid',e=>{const section=sections.find(x=>x.el.contains(e.target));if(section?.el.hidden)selectTab(section.views[0]);for(let d=e.target.closest('details');d;d=d.parentElement.closest('details'))d.open=true;},true);form.addEventListener('input',e=>{if(!controlPanel.contains(e.target))updateSaveState();});form.addEventListener('change',e=>{if(!controlPanel.contains(e.target))updateSaveState();});updateSaveState();refreshAdvanced();
        form.onsubmit=async e=>{
            e.preventDefault();if(saving||controlPending()||!dirty())return;
            saving=true;updateControlLock();pendingWrites++;save.textContent='Saving…';form.setAttribute('aria-busy','true');
            const controls=[...form.querySelectorAll('input,select,button')].map(el=>[el,el.disabled]);
            controls.forEach(([el])=>el.disabled=true);feedback.show('pending','Saving room configuration…');
            let confirmed=false;
            try{
                const {mode,timer_until,...configuration}=s;
                const result=await rawRequest('/api/v1/rooms/'+encodeURIComponent(ref)+'/configuration','PUT',{...configuration,revision:data.revision});
                if(!active())return;
                if(!Number.isInteger(result.data?.revision)||result.data.revision<=data.revision)throw Error('The server did not confirm the new revision. Reload to verify.');
                data.revision=result.data.revision;if(result.data.settings)Object.assign(s,result.data.settings);setpointField.value=s.target_temperature;saved=JSON.stringify(s);confirmed=true;
                const sync=result.data.sync;roomActionMessage=sync?.status==='not_requested'?'No physical synchronization requested':roomSyncMessage(sync);
                const warning=['pending','unconfirmed'].includes(sync?.status);
                feedback.show(warning?'warning':'success','Settings saved successfully',roomActionMessage);syncResults.replaceChildren(roomSyncResults(sync,data.thermostats));
                const refreshed=await loadRoomList(true);
                if(active()&&!refreshed)feedback.show('warning','Settings saved successfully',roomActionMessage+' · Room refresh failed; refresh the dashboard to check current demand.');
            }catch(error){if(active())feedback.show(confirmed?'warning':'error',confirmed?'Settings saved successfully':'Save not confirmed',confirmed?'Room refresh failed: '+error.message:error.message+' — your edits are retained.');}
            finally{
                pendingWrites--;saving=false;
                if(active()){controls.forEach(([el,disabled])=>el.disabled=disabled);save.textContent='Save room configuration';form.removeAttribute('aria-busy');refreshAdvanced();}
            }
        };
    }catch(e){if(current===generation&&rev===detailRevision&&popupRoom?.id===ref)panel.replaceChildren(node('p',e.message,'muted'));}
}
