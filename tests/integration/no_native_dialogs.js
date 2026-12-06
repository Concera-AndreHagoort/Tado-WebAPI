'use strict';
// Regression policy: application scripts must not invoke native browser dialogs.
// This also rejects qualified and literal bracket-access calls/references.
// The sole exception is BeforeInstallPromptEvent.prompt(), not Window.prompt().
const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const root=path.resolve(__dirname,'../../public');
function scan(file, source) {
    if (path.basename(file)==='pwa.js') source=source.replace(/\bawait\s+event\.prompt\(\)/g,'');
    const violations=[];
    for (const [i,line] of source.split('\n').entries()) {
        if (/\b(?:alert|confirm|prompt)\s*(?:\?\.\s*)?\(/.test(line) || /\b(?:window|globalThis|self|top|parent)\s*(?:\?\.|\.)\s*(?:alert|confirm|prompt)\b/.test(line) || /\[\s*['"](?:alert|confirm|prompt)['"]\s*\]\s*(?:\?\.\s*)?\(/.test(line) || /\b(?:window|globalThis|self|top|parent)\s*\[\s*['"](?:alert|confirm|prompt)['"]\s*\]/.test(line)) violations.push(`${file}:${i+1}: ${line.trim()}`);
    }
    return violations;
}
function walk(dir){return fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(path.join(dir,e.name)):[path.join(dir,e.name)]);}
const violations=[];
for(const file of walk(root)) {
    const ext=path.extname(file);if(!['.js','.mjs','.cjs','.html','.php'].includes(ext))continue;
    const source=fs.readFileSync(file,'utf8');
    if(['.js','.mjs','.cjs'].includes(ext))violations.push(...scan(file,source));
    else for(const match of source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script\s*>|\bon[a-z]+\s*=\s*(["'])([\s\S]*?)\2/gi))violations.push(...scan(file,match[1]??match[3]));
}
assert.deepEqual(violations,[]);
for(const s of ['alert(1)','window.confirm("test")','globalThis["prompt"]("test")','self.alert?.(1)','parent["confirm"]'])assert(scan('example.js',s).length,s);
assert.equal(scan('pwa.js','await event.prompt()').length,0);
console.log('Native JavaScript dialog policy passed (PWA install event exempt).');
