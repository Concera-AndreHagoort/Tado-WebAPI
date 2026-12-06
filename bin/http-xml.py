#!/usr/bin/env python3
"""Bounded UTF-8 XML conversion. No DTD, entities, XInclude or network resolution."""
import sys, json, xml.etree.ElementTree as ET, re
try:
    raw=sys.stdin.buffer.read(524289)
    if len(raw)>524288: raise ValueError()
    text=raw.decode('utf-8-sig')
    if re.search(r'<!\s*(DOCTYPE|ENTITY)',text,re.I) or '\x00' in text: raise ValueError()
    root=ET.fromstring(text)
    count=0
    def convert(el,depth=0):
        global count
        count+=1
        if depth>20 or count>10000: raise ValueError()
        children=list(el); val=(el.text or '').strip()
        if not children and not el.attrib: return val
        obj={'@'+k:v for k,v in el.attrib.items()}
        if val: obj['#text']=val
        groups={}
        for c in children: groups.setdefault(c.tag,[]).append(convert(c,depth+1))
        for k,items in groups.items(): obj[k]=items[0] if len(items)==1 else items
        return obj
    out=json.dumps({root.tag:convert(root)},ensure_ascii=False)
    if len(out.encode())>2097152: raise ValueError()
    sys.stdout.write(out)
except Exception:
    sys.exit(1)
