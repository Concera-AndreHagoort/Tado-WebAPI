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
const context = vm.createContext({
    $: id => elements[id], calls, elements,
    rawRequest: async (path,method) => {calls.push(method+' '+path); if(fail) throw Error('denied'); return {data:{status:'verified'}};},
    readMode: async()=>calls.push('preferences'), applyMode:()=>calls.push('mode'),
    tadoStatus: async()=>calls.push('status'),
    loadInventory:async(force,command)=>{calls.push(['inventory',force,command?.body?.zone_id]);return true;},
    loadSavedTolerance:async(run)=>calls.push(run?'performance':'settings'), loadAudit:async(entity)=>calls.push(entity?'entity audit':'global audit'),
    renderEntityControl:(kind,entity)=>{calls.push(['render',kind,entity.target_temperature]);elements['entity-control'].dataset.snapshot=JSON.stringify(entity);},
    console
});
vm.runInContext(`let generation=1, sessionActive=true, pendingWrites=0, writeRefresh=Promise.resolve(), detailTab='configuration';\n` + section('async function request(', '/** Create a DOM') + section('function refreshOpenEntity(', '/** Only advanced mode'),context);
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
