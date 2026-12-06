'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname,'../../public');
const manifest = JSON.parse(fs.readFileSync(path.join(root,'manifest.webmanifest'),'utf8'));
assert.equal(manifest.display,'standalone');
// The static fallback derives identity from start_url in each deployment.
// The PHP manifest supplies explicit environment-specific IDs (HTTP-tested).
assert.equal(manifest.id,undefined);
assert.equal(manifest.start_url,'./');
assert.equal(manifest.scope,'./');
for(const icon of manifest.icons){
    const png=fs.readFileSync(path.join(root,icon.src));
    const [w,h]=icon.sizes.split('x').map(Number);
    assert.equal(png.readUInt32BE(16),w);assert.equal(png.readUInt32BE(20),h);
}
const events={};let fetched=[],offline=false;
const worker={location:{origin:'https://climate.example.test'},addEventListener:(name,fn)=>events[name]=fn,skipWaiting:async()=>{},clients:{claim:async()=>{}}};
vm.runInNewContext(fs.readFileSync(path.join(root,'sw.js'),'utf8'),{self:worker,URL,Response,fetch:async(req,opt)=>{fetched.push([req,opt]);if(offline)throw Error('offline');return new Response('fresh');}});
function route(url,method='GET',mode='navigate'){
    let answer;events.fetch({request:{url,method,mode},respondWith:p=>answer=p});return answer;
}
(async()=>{
    for(const [url,method,mode] of [['/api/v1/session','POST','cors'],['/api/v1/inventory','GET','cors'],['/api/v1/control','PUT','cors'],['/app.js','GET','cors'],['/?api_key=fixture','GET','navigate'],['/api/v1/inventory','GET','navigate'],['https://other.example/','GET','navigate']]){
        assert.equal(route(url.startsWith('https:')?url:'https://climate.example.test'+url,method,mode),undefined);
    }
    assert.equal(fetched.length,0);
    let response=await route('https://climate.example.test/');assert.equal(await response.text(),'fresh');assert.equal(fetched[0][1].cache,'no-store');
    offline=true;response=await route('https://climate.example.test/');assert.equal(response.status,503);assert.equal(response.headers.get('Cache-Control'),'no-store');assert.match(await response.text(),/Climate Gateway is offline/);
    // Install UI fixtures, native install prompt is not a real device installation.
    const windowEvents={},buttonEvents={};let registered=false,shown=false,prompted=false;
    const button={hidden:true,addEventListener:(n,fn)=>buttonEvents[n]=fn};const dialog={open:false,showModal(){shown=true;this.open=true;},close(){this.open=false;}};const message={},diagnostic={};
    const win={isSecureContext:true,addEventListener:(n,fn)=>windowEvents[n]=fn};
    vm.runInNewContext(fs.readFileSync(path.join(root,'pwa.js'),'utf8'),{window:win,document:{getElementById:id=>({'install-app':button,'install-dialog':dialog,'install-message':message,'install-diagnostics':diagnostic}[id])},matchMedia:()=>({matches:false}),navigator:{userAgent:'Android',serviceWorker:{register:async()=>{registered=true;}}}});
    assert(registered);assert(!button.hidden);await buttonEvents.click();assert(shown);assert.match(message.textContent,/Install app/);assert.match(diagnostic.textContent,/Secure context: yes/);assert.match(diagnostic.textContent,/Browser install prompt: not currently available/);
    windowEvents.beforeinstallprompt({preventDefault(){},prompt:async()=>{prompted=true;},userChoice:Promise.resolve({outcome:'accepted'})});await buttonEvents.click();assert(prompted);assert(button.hidden);windowEvents.appinstalled();assert(!dialog.open);
    // Explicitly check rejected registration is surfaced without changing browser policy.
    win.isSecureContext=true;
    vm.runInNewContext(fs.readFileSync(path.join(root,'pwa.js'),'utf8'),{window:win,document:{getElementById:id=>({'install-app':button,'install-dialog':dialog,'install-message':message,'install-diagnostics':diagnostic}[id])},matchMedia:()=>({matches:false}),navigator:{userAgent:'Android',serviceWorker:{register:async()=>{throw Object.assign(Error('fixture'),{name:'SecurityError'});}}}});
    await new Promise(resolve=>setImmediate(resolve));await buttonEvents.click();assert.match(diagnostic.textContent,/Registration failed \(SecurityError\)/);
    console.log('PWA manifest, icon, network-only worker and install UI diagnostics fixtures passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
