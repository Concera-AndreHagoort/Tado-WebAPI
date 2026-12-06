'use strict';
// Render the shipped local-device and topology-audit functions with a minimal text-safe DOM.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../public/app.js'),'utf8');
const section=(a,b)=>source.slice(source.indexOf(a),source.indexOf(b));
function node(tag,text='',className=''){return {tag,text,className,children:[],append(...children){this.children.push(...children);}};}
const root=node('section');
const context=vm.createContext({renderDeviceTile:d=>{const el=node('article');el.classList={add:()=>{}};el.setAttribute=(key,value)=>{el[key]=value;};el.append(node('h3',d.name));return el;},node,$:()=>root,pageHomeHeading:(name,count)=>node('h3',name+' '+count)});
vm.runInContext(section('function attachDevicePopup(', 'function openDevicePopup('),context);
vm.runInContext(section('function renderLocalSourceDetails(', '/** Visibility is global'),context);
context.device={serial:'TEST1',name:'<script>unsafe text</script>',fresh:true,hap_sources:[{bridge_name:'First <script>',fresh:true,missing:false,observed_at:100},{bridge_name:'Second',fresh:false,missing:true,observed_at:80}]};
const details=vm.runInContext('renderLocalSourceDetails(device)',context);
assert.equal(details.children.filter(n=>n.tag==='p').length,2);
assert(details.children.some(n=>n.text.includes('First <script>')&&n.text.includes('Recent observation')));
assert(details.children.some(n=>n.text.includes('Not present in this snapshot')));
assert(!JSON.stringify(details).includes('"tag":"button"'));
vm.runInContext(section('function auditChange(', '/** Render the same compact'),context);
context.event={action:'topology_change',before:{nodes:[{name:'Before'}],revision:1},after:{operation:'edit',nodes:[{name:'After'}],revision:2}};
const text=vm.runInContext('auditChange(event)',context);
assert(text.includes('Entity edited')&&text.includes('After')&&text.includes('Before')&&text.includes('revision 2'));
context.event={action:'topology_change',before:{},after:{operation:'link',links:[{from_name:'Boiler',to_name:'Living room'}],revision:3}};
assert(vm.runInContext('auditChange(event)',context).includes('Boiler → Living room'));
console.log('Local discovery display, per-source status and topology audit descriptions passed');
