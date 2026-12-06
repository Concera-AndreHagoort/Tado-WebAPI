 'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const root=path.join(__dirname,'../../public');
const source=fs.readFileSync(path.join(root,'app.js'),'utf8');
const section=(a,b)=>source.slice(source.indexOf(a),source.indexOf(b));
(async()=>{
    const themeKeys=[];
    for (const [pathname,prefix,environment] of [['/','','production'],['/app.html','','production'],['/beta/','/beta','beta'],['/beta/app.html','/beta','beta'],['/betamax/','','production']]) {
        const calls=[],button={},document={documentElement:{dataset:{}}};
        const c=vm.createContext({window:{location:{pathname}},performance:{now:()=>0},document,$:()=>button,matchMedia:()=>({matches:false}),localStorage:{getItem:k=>{themeKeys.push(k);return null;},setItem:k=>themeKeys.push(k)},fetch:async(url,options)=>{calls.push({url,options});return {ok:true,status:200,json:async()=>({data:{}})};}});
        vm.runInContext("let generation=1,key='',sessionActive=false;\n"+section('function climateBasePath()', 'const deploymentLabel')+section('function validApiPath(',"$('execute').onclick")+section('async function rawRequest(', '/** Refresh cached')+section('function initializeTheme()', '/** Show request body'),c);
        assert.equal(vm.runInContext('climateEnvironment()',c),environment);
        await vm.runInContext("rawRequest('/api/v1/inventory?home=1')",c);
        assert.equal(calls[0].url,prefix+'/api/v1/inventory?home=1');
        button.onclick();assert.equal(themeKeys.at(-1),'climate-'+environment+'-theme');
        for(const target of ['https://other.invalid/api/v1/session','/beta/api/v1/session','/api/v1/../secret','/api/v1/%2e%2e/secret']) await assert.rejects(vm.runInContext('rawRequest('+JSON.stringify(target)+')',c),/Invalid API path/);
        assert.equal(calls.length,1);
    }
    const html=fs.readFileSync(path.join(root,'app.html'),'utf8');
    assert(!/(?:href|src)="\/(?!\/)/.test(html),'Assets and manual links must resolve within their deployment');
    if(fs.existsSync(path.join(root,'manifest.webmanifest'))){
        const manifest=JSON.parse(fs.readFileSync(path.join(root,'manifest.webmanifest'),'utf8'));
        for(const base of ['https://climate.invalid/','https://climate.invalid/beta/']) {
            const manifestUrl=base+'manifest.webmanifest';
            for(const field of ['start_url','scope'])assert.equal(new URL(manifest[field],manifestUrl).href,base);
            // The static fallback omits id: its identity is its resolved start URL.
            const start=new URL(manifest.start_url,manifestUrl);
            assert.equal(manifest.id,undefined);
            assert.equal(start.href,base);
            for(const icon of manifest.icons)assert(new URL(icon.src,manifestUrl).href.startsWith(base+'icons/'));
        }
        const events={},requests=[];
        vm.runInNewContext(fs.readFileSync(path.join(root,'sw.js'),'utf8'),{URL,Response,self:{location:{origin:'https://climate.invalid',href:'https://climate.invalid/beta/sw.js'},registration:{scope:'https://climate.invalid/beta/'},addEventListener:(k,fn)=>events[k]=fn,skipWaiting:async()=>{},clients:{claim:async()=>{}}},fetch:async(request)=>{requests.push(request.url);throw Error('offline');}});
        const route=pathname=>{let result;events.fetch({request:{url:'https://climate.invalid'+pathname,method:'GET',mode:'navigate'},respondWith:r=>result=r});return result;};
        for(const url of ['/','/app.html','/api/v1/session','/beta/api/v1/inventory','/beta/app.js','/betamax/'])assert.equal(route(url),undefined);
        const response=await route('/beta/');assert.equal(response.status,503);assert.match(await response.text(),/href="\/beta\/"/);assert.equal(requests.length,1);
        const buttons={},winEvents={},button={addEventListener:(k,v)=>buttons[k]=v},dialog={},message={},diagnostic={};let registration;
        vm.runInNewContext(fs.readFileSync(path.join(root,'pwa.js'),'utf8'),{window:{location:{pathname:'/beta/'},isSecureContext:true,addEventListener:(k,v)=>winEvents[k]=v},document:{getElementById:id=>({'install-app':button,'install-dialog':dialog,'install-message':message,'install-diagnostics':diagnostic}[id])},matchMedia:()=>({matches:false}),navigator:{serviceWorker:{register:async(url,options)=>{registration={url,options};}}}});
        assert.equal(registration.url,'/beta/sw.js');assert.equal(registration.options.scope,'/beta/');
    }
    console.log('Production/beta fetch, preferences, relative assets and PWA scope tests passed');
})().catch(error=>{console.error(error);process.exitCode=1;});
