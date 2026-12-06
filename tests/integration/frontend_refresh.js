'use strict';
// Exercise the actual synchronization functions with synthetic API and DOM doubles.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/app.js'), 'utf8');
const section = (a,b) => source.slice(source.indexOf(a),source.indexOf(b));
const calls = [], elements = {
    'entity-dialog': {open:true}, 'audit': {hidden:false}, 'sync-message': {},
    'performance-entity': {value: JSON.stringify(['zone','1','z'])}, 'entity-title': {},
    'entity-control': {dataset:{}, querySelector:()=>null, querySelectorAll:()=>[]}
};
let fail = false;
const context = vm.createContext({resolveNotification:()=>{},setNotification:()=>{},
    $: id => elements[id], calls, elements,
    rawRequest: async (path,method) => {calls.push(method+' '+path); if(fail) throw Error('denied'); return {data:{status:'verified'}};},
    readMode: async()=>calls.push('preferences'), applyMode:()=>calls.push('mode'),
    tadoStatus: async()=>calls.push('status'),
    loadInventory:async(force,command)=>{calls.push(['inventory',force,command?.body?.zone_id]);return true;},
    loadSavedTolerance:async(run)=>calls.push(run?'performance':'settings'), loadAudit:async(entity)=>calls.push(entity?'entity audit':'global audit'),
    renderEntityControl:(kind,entity)=>{calls.push(['render',kind,entity.target_temperature]);elements['entity-control'].dataset.snapshot=JSON.stringify(entity);},
    console
});
vm.runInContext(`let generation=1, sessionActive=true, pendingWrites=0, writeRefresh=Promise.resolve(), detailTab='configuration', popupRoom=null;\n` + section('async function request(', '/** Create a DOM') + section('function refreshOpenEntity(', '/** Only advanced mode'),context);
const run = code => vm.runInContext(code,context);
(async()=>{
    await run("request('/api/v1/control','PUT',{zone_id:'z'})");
    assert.deepEqual(JSON.parse(JSON.stringify(calls)),['PUT /api/v1/control','status',['inventory',true,'z'],'settings','global audit']);
    calls.length=0;
    await run("request('/api/v1/zones/tado_gen1%3A1%3A2/setpoint','PUT',{temperature:21})");
    assert.deepEqual(JSON.parse(JSON.stringify(calls)),['PUT /api/v1/zones/tado_gen1%3A1%3A2/setpoint','status',['inventory',true,'tado_gen1:1:2'],'settings','global audit']);
    calls.length=0;
    run("detailTab='graphs'"); await run("request('/api/v1/performance/settings?scope=zone','PUT',{})");
    assert(calls.includes('performance'));
    calls.length=0; run("detailTab='audit'"); await run("request('/api/v1/tado/refresh','POST')");
    assert(calls.includes('entity audit') && calls.includes('global audit'));
    calls.length=0; await run("request('/api/v1/session','DELETE')"); assert.equal(calls.length,1);
    calls.length=0; await run("request('/api/v1/inventory')"); assert.equal(calls.length,1);
    calls.length=0; fail=true; await assert.rejects(run("request('/api/v1/control','PUT',{})"),/denied/); assert.equal(calls.length,1); fail=false;
    assert.equal(run('pendingWrites'),0);
    calls.length=0; run("refreshOpenEntity([{id:'1',zones:[{id:'z',target_temperature:21}]}],false,null)");
    assert.deepEqual(JSON.parse(JSON.stringify(calls)),[['render','zone',21]]);
    calls.length=0; run("refreshOpenEntity([{id:'1',zones:[{id:'z',target_temperature:21}]}],false,null)"); assert.equal(calls.length,0);
    elements['entity-control'].dataset.editPending='true';
    run("refreshOpenEntity([{id:'1',zones:[{id:'z',target_temperature:22}]}],true,null)"); assert.equal(calls.length,0);
    run("refreshOpenEntity([{id:'1',zones:[{id:'z',target_temperature:22}]}],true,{body:{zone_id:'z'},data:{status:'verified'}})"); assert.equal(calls.length,1);
    calls.length=0;run("popupRoom={id:'physical-room'};refreshOpenEntity([{id:'1',zones:[{id:'z',target_temperature:25}]}],true,{body:{zone_id:'z'},data:{status:'verified'}})");assert.equal(calls.length,0); // A legacy zone refresh must not overwrite a physical room popup.
    console.log('Frontend refresh tests passed (synthetic API and DOM)');
})().catch(error=>{console.error(error);process.exitCode=1;});

// Provider-scoped visibility: shared homes use the same persisted home ID.
const panel={dataset:{},children:[],replaceChildren(){this.children=[];},append(x){this.children.push(x);}};
const settings={}, message={}, calls2=[];
const domNode=()=>({children:[],append(...xs){this.children.push(...xs);}});
const visibility=vm.createContext({$:id=>({'home-options':panel,'home-settings':settings,'home-message':message}[id]),node:domNode,document:{createElement:domNode,createTextNode:x=>x},request:async(path,method,body)=>{calls2.push({path,method,body});return {data:{hidden_homes:body.visible?[]:[body.home_id]}};}});
vm.runInContext("let generation=1, providerSequence=0, inventorySequence=0, homeSaving=false, providerAccount='1',homePreferences=[],homeProviders=[{id:'1',connected:true,homes:[{id:'a',name:'Shared'}]},{id:'2',connected:true,homes:[{id:'a',name:'Shared'},{id:'b',name:'Other'}]}];\n"+section('function renderHomeOptions()', '/** Render provider-reported'),visibility);
(async()=>{
    const run=code=>vm.runInContext(code,visibility);
    run('renderHomeOptions()'); assert.equal(panel.children.length,1);
    await run("saveHomeVisibility('a',false)"); assert.equal(panel.children[0].children[0].checked,false);
    assert.equal(calls2[0].body.home_id,'a'); assert.equal(calls2[0].body.visible,false);
    run("providerAccount='2';renderHomeOptions()"); assert.equal(panel.children.length,2);
    assert.equal(panel.children[0].children[0].checked,false); assert.equal(panel.children[1].children[0].checked,true);
    run("providerAccount='3';renderHomeOptions()"); assert.equal(settings.hidden,true);
    console.log('Provider home visibility tests passed');
})().catch(error=>{console.error(error);process.exitCode=1;});

// Exercise the real thermostat renderer with synthetic DOM and timer doubles.
(async()=>{
    const scheduled=new Map(), writes=[]; let next=0;
    function el(tag,text='',cls='') {
        return {tag,textContent:text,cls,children:[],dataset:{},value:'',disabled:false,isConnected:true,
            append(...children){this.children.push(...children);},prepend(x){this.children.unshift(x);},setAttribute(){},
            querySelector(tag){return this.children.find(x=>x.tag===tag);},contains(x){return this.children.includes(x);},
            get valueAsNumber(){return this.value.trim()===''?NaN:Number(this.value);},blur(){this.onblur?.();}};
    }
    const panel=el('div');
    const c=vm.createContext({node:el,document:{createElementNS:(_,tag)=>el(tag)},zoneTileState:()=> 'heating',formatValue:x=>String(x),reading:()=>'',sensorReading:()=>el('span'),icon:()=>el('span'),panel,sessionActive:true,
        setTimeout:fn=>{scheduled.set(++next,fn);return next;},clearTimeout:id=>scheduled.delete(id),request:async(path,method,body)=>{writes.push(body);return {data:{status:'verified'}};}});
    vm.runInContext(section('function demandLevel(', 'function statusIcon(')+section('function renderThermostat(', '/** Load tenant inventory'),c);
    for(const [value,level] of [[null,null],[0,0],[0.1,1],[33,1],[33.1,2],[66,2],[66.1,3],[100,3],[101,null],[-1,null]]) assert.equal(vm.runInContext('demandLevel('+JSON.stringify(value)+')',c),level);
    vm.runInContext("renderThermostat(panel,{id:'z',target_temperature:20.3,power:'ON',overlay_type:'MANUAL',connectivity:'ONLINE',control_enabled:true})",c);
    const controls=panel.children.find(x=>x.cls==='dial-controls');
    const [minus,plus]=controls.children;
    const input=panel.children.find(x=>x.cls==='thermostat-dial').children[1].children[1].children[1];
    assert.equal(input.value,'20.3'); assert.equal(input.step,'0.1');
    plus.onclick(); plus.onclick(); minus.onclick(); assert.equal(input.value,'20.4'); assert.equal(scheduled.size,1);
    input.onfocus(); input.value='21.7'; input.oninput(); assert.equal(scheduled.size,0); assert.equal(writes.length,0);
    input.blur(); assert.equal(scheduled.size,1);
    let fn=[...scheduled.values()][0]; scheduled.clear(); await fn(); assert.equal(writes[0].temperature,21.7);
    input.onfocus(); input.value='21.75'; input.oninput(); input.blur(); assert.equal(scheduled.size,0); assert.equal(input.value,'21.7');
    input.onfocus(); input.value='22.2'; input.oninput(); input.onkeydown({key:'Escape',preventDefault(){},stopPropagation(){}}); assert.equal(scheduled.size,0); assert.equal(input.value,'21.7');
    plus.onclick();fn=[...scheduled.values()][0];scheduled.clear();panel.isConnected=false;await fn();assert.equal(writes.length,1,'Detached dial must not send a delayed control command');
    console.log('Editable thermostat and tenth-degree button tests passed (synthetic DOM)');
})().catch(error=>{console.error(error);process.exitCode=1;});

// Audit overlays use observation time and cannot expose audit events to unprivileged views.
(()=>{
    const list={children:[],replaceChildren(){this.children=[];},append(x){this.children.push(x);}};
    const legend={children:[],append(x){this.children.push(x);}};
    const lines=[];let allowed=true;
    const context=vm.createContext({$:()=>list,canAudit:()=>allowed,node:(tag,text)=>({tag,text,setAttribute(){}}),renderAuditEvent:event=>({id:event.id}),drawPerformance:()=>{},list,legend,ctx:{setLineDash(){},beginPath(){},moveTo(x,y){lines.push([x,y]);},lineTo(){},stroke(){}},report:{start:100,end:200,audit:{events:[{id:'1',observed_at:150},{id:'2',observed_at:99}],next_cursor:'1'}}});
    vm.runInContext("let trendKind='zone',trendVisible={audit:true},popupRoom=null,roomAdvancedHistory=false;"+section('function drawTrendAudit(', 'const trendSeries ='),context);
    vm.runInContext('drawTrendAudit(report,ctx,x=>x-100,0,20,legend)',context);
    assert.deepEqual(lines,[[50,0]]);assert(list.children.some(x=>x.id==='1'));assert(!list.children.some(x=>x.id==='2'));assert(list.children.some(x=>x.text?.includes('latest 100')));
    vm.runInContext('trendVisible.audit=false;drawTrendAudit(report,ctx,x=>x-100,0,20,legend)',context);assert.equal(list.children.length,0);
    legend.children=[];vm.runInContext('popupRoom={id:1};trendVisible.audit=true;drawTrendAudit(report,ctx,x=>x-100,0,20,legend)',context);assert.equal(legend.children.length,0);assert.equal(list.children.length,0);
    vm.runInContext('roomAdvancedHistory=true;drawTrendAudit(report,ctx,x=>x-100,0,20,legend)',context);assert(list.children.some(x=>x.id==='1'));
    allowed=false;legend.children=[];vm.runInContext('trendVisible.audit=true;drawTrendAudit(report,ctx,x=>x-100,0,20,legend)',context);assert.equal(legend.children.length,0);assert.equal(list.children.length,0);
    console.log('Trend audit marker, range, visibility and permission tests passed');
})();

// Verify actual fetch options, not merely the request wrapper.
(async()=>{
    const sent=[];
    const c=vm.createContext({window:{location:{pathname:'/'}},performance:{now:()=>0},fetch:async(path,opts)=>{sent.push([path,opts]);return {ok:true,status:200,json:async()=>({data:{}})};}});
    vm.runInContext("let generation=1,key='test-only',sessionActive=false;\n"+section('function climateBasePath()', 'const deploymentLabel')+section('function validApiPath(', "$('execute').onclick")+section('async function rawRequest(', '/** Refresh cached'),c);
    for(const method of ['GET','POST','PUT','PATCH','DELETE','HEAD']) await vm.runInContext(`rawRequest('/api/v1/session','${method}')`,c);
    for(const [,o] of sent){assert.equal(o.mode,'same-origin');assert.equal(o.redirect,'error');assert.equal(o.credentials,'same-origin');assert.equal(o.headers['X-Climate-CSRF'],'1');assert.equal(o.referrerPolicy,['GET','HEAD'].includes(o.method)?'no-referrer':'strict-origin');}
    console.log('Browser request policy tests passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
