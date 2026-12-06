"""Persistent stream ownership and framing against a local real WebSocket."""
import importlib.util, tempfile, threading, time, base64
from pathlib import Path
from websockets.sync.server import serve
path=Path(__file__).resolve().parents[2]/'services/p1/service.py'
spec=importlib.util.spec_from_file_location('p1_service',path);p1=importlib.util.module_from_spec(spec);spec.loader.exec_module(p1)
assert p1.endpoint('192.168.5.68',80)==('192.168.5.68',80)
for ip in ('127.0.0.1','169.254.169.254','8.8.8.8'):
    try: p1.endpoint(ip,80);raise AssertionError('unsafe endpoint')
    except ValueError: pass
body=b'/TEST\r\n0-0:96.1.1(41424344)\r\n1-0:1.7.0(00.428*kW)\r\n!ABCD\r\n'
assert p1.extract(body[:20])[0]==[]
assert p1.extract(body+body)[0]==[body,body]
counts=[0,0];lock=threading.Lock();stop=threading.Event()
def handler(ws):
    assert ws.request.path=='/ws'
    with lock: counts[0]+=1;counts[1]+=1
    try:
        time.sleep(0.3);ws.send(body[:20]);ws.send(body[20:]);
        while not stop.wait(.15): ws.send(body)
    except Exception: pass
    finally:
        with lock: counts[1]-=1
with serve(handler,'127.0.0.1',0) as server, tempfile.TemporaryDirectory() as temp:
    t=threading.Thread(target=server.serve_forever,daemon=True);t.start();port=server.socket.getsockname()[1]
    a=p1.Worker(Path(temp),'127.0.0.1',port);b=p1.Worker(Path(temp),'127.0.0.1',port);a.renew(5);b.renew(5)
    deadline=time.monotonic()+4
    while time.monotonic()<deadline and a.snapshot().get('frames',0)<4:time.sleep(.1)
    state=b.snapshot();assert state['connected'] and state['frames']>=4 and counts==[1,1],(state,counts)
    assert base64.b64decode(state['candidates'][-1]['telegram'])==body
    a.until=b.until=0;stop.set();a.thread.join(4);b.thread.join(4);server.shutdown();t.join(3)
print('Persistent WebSocket, fragmented stream and shared ownership passed')
