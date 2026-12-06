#!/usr/bin/env python3
"""Read-only P1 streaming acquisition. No database or application credentials.

Each environment has its own request socket. A local file lock elects exactly one
stream owner per resolved IPv4/port across upgraded environments. Snapshots are
atomic, bounded and timestamped; consumers independently validate DSMR data.
"""
import base64
import fcntl
import hashlib
import ipaddress
import json
import os
import re
import socketserver
import tempfile
import threading
import time
from pathlib import Path
from websockets.sync.client import connect

MAX_WORKERS = 32
CAPTURE = 65536
MAX_FRAME = 262144
PRIVATE = tuple(ipaddress.ip_network(x) for x in ('10.0.0.0/8','172.16.0.0/12','192.168.0.0/16'))
# Complete modern or explicitly legacy telegrams, including messages split over frames.
END = re.compile(rb'(?m)^!(?:[0-9A-Fa-f]{4}(?:\r?\n)?|\r?\n)')


def endpoint(ip, port):
    addr = ipaddress.IPv4Address(ip)
    if not any(addr in net for net in PRIVATE) or type(port) is not int or not 1 <= port <= 65535:
        raise ValueError('Private IPv4 P1 endpoint required')
    return str(addr), port


def extract(buffer):
    items = []
    while True:
        start = buffer.find(b'/')
        if start < 0:
            return items, b''
        buffer = buffer[start:]
        stop = END.search(buffer)
        if not stop:
            return items, buffer[-MAX_FRAME:]
        items.append(buffer[:stop.end()]); buffer = buffer[stop.end():]


def atomic_json(path, data):
    fd, name = tempfile.mkstemp(dir=path.parent, prefix='.p1-')
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(data, stream, separators=(',', ':'))
        os.replace(name, path)
    finally:
        if os.path.exists(name): os.unlink(name)


class Worker:
    def __init__(self, shared, ip, port):
        self.ip, self.port = ip, port
        key = hashlib.sha256(f'{ip}:{port}'.encode()).hexdigest()
        self.path = shared / (key + '.json')
        self.lock_path = shared / (key + '.lock')
        self.until = 0
        self.thread = None

    def renew(self, seconds):
        self.until = max(self.until, time.monotonic() + seconds)
        if self.thread is None or not self.thread.is_alive():
            self.thread = threading.Thread(target=self.run, daemon=True)
            self.thread.start()

    def active(self):
        return time.monotonic() < self.until

    def snapshot(self):
        try:
            if self.path.stat().st_size > 600000: return {}
            return json.loads(self.path.read_text())
        except (OSError, ValueError): return {}

    def run(self):
        with self.lock_path.open('a') as lock:
            while self.active():
                try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                except BlockingIOError:
                    time.sleep(2); continue
                try: self.stream()
                finally: fcntl.flock(lock, fcntl.LOCK_UN)

    def stream(self):
        state = {'collector':'persistent','connected':False,'frames':0,'bytes':0,'received_at':None,'connected_at':None,'reconnects':0,'candidates':[],'error':None}
        delay = 2
        def publish():
            state['heartbeat']=int(time.time()); atomic_json(self.path,state)
        while self.active():
            buffer = b''
            try:
                state['connected']=False; state['error']='Connecting'; publish()
                # Explicitly avoid proxies and compression. The dongle streams after handshake.
                with connect(f'ws://{self.ip}:{self.port}/ws', proxy=None, compression=None,
                             open_timeout=8, close_timeout=2, ping_interval=25, ping_timeout=10,
                             max_size=MAX_FRAME, max_queue=8) as ws:
                    state['connected']=True; state['connected_at']=int(time.time()); state['error']=None; publish()
                    last = time.monotonic()
                    while self.active():
                        try: msg=ws.recv(timeout=2)
                        except TimeoutError:
                            if time.monotonic()-last>90: raise RuntimeError('WebSocket connected but no data frames for 90 seconds')
                            publish(); continue
                        raw=msg.encode('utf-8') if isinstance(msg,str) else msg
                        if not raw: continue
                        last=time.monotonic(); delay=2; at=int(time.time())
                        state['frames']+=1; state['bytes']+=len(raw); state['received_at']=at
                        state['received_b64']=base64.b64encode(raw[-CAPTURE:]).decode()
                        items,buffer=extract(buffer+raw)
                        for item in items:
                            if len(item)<=CAPTURE:
                                state['candidates'].append({'at':at,'telegram':base64.b64encode(item).decode()})
                        # keep recent candidates, bounded even for unexpected large telegrams
                        state['candidates']=state['candidates'][-4:]
                        while sum(len(x['telegram']) for x in state['candidates'])>350000: state['candidates'].pop(0)
                        publish()
            except Exception as exc:
                state['error']=str(exc)[:240] or type(exc).__name__
            state['connected']=False; state['reconnects']+=1; publish()
            end=time.monotonic()+delay
            while self.active() and time.monotonic()<end:
                time.sleep(min(1,max(0,end-time.monotonic())))
            delay=min(60,delay*2)
        state['connected']=False; state['error']='No active polling lease'; publish()


class Collector:
    def __init__(self, shared):
        self.shared=shared; self.workers={}; self.lock=threading.Lock()

    def request(self, data):
        if data=={'action':'health'}: return {'ok':True,'protocol':1}
        if not isinstance(data,dict) or data.get('action')!='sample': raise ValueError('Invalid P1 request')
        ip, port=endpoint(data['ip'],data['port']); lease=data.get('lease',180)
        if type(lease) is not int or not 180<=lease<=10800: raise ValueError('Invalid lease')
        with self.lock:
            self.workers={k:w for k,w in self.workers.items() if w.thread and w.thread.is_alive()}
            key=(ip,port)
            if key not in self.workers:
                if len(self.workers)>=MAX_WORKERS: raise ValueError('Too many P1 endpoints')
                self.workers[key]=Worker(self.shared,ip,port)
            worker=self.workers[key];worker.renew(lease)
        return worker.snapshot()


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(3)
        try:
            raw=self.rfile.readline(4097)
            if len(raw)>4096: raise ValueError('Request too large')
            result=self.server.collector.request(json.loads(raw))
        except Exception as exc: result={'error':str(exc)[:240]}
        self.wfile.write(json.dumps(result,separators=(',',':')).encode()+b'\n')


def main():
    env=os.environ['CLIMATE_ENVIRONMENT']
    if env not in ('production','beta'): raise ValueError('Invalid environment')
    sock=Path(f'/run/climate-control-{env}-p1/control.sock')
    shared=Path('/run/climate-control-p1-shared')
    if sock.is_socket(): sock.unlink()
    os.umask(0o077)
    with socketserver.UnixStreamServer(str(sock),Handler) as server:
        server.collector=Collector(shared)
        server.serve_forever()


if __name__=='__main__': main()
