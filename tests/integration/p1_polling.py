"""Exercise the actual PHP WebSocket collector against a local test socket, no hardware."""
import base64, hashlib, socket, struct, subprocess, threading, time
from pathlib import Path
root=Path(__file__).resolve().parents[2]
# Build a valid DSMR telegram without using the production test's stdout line.
body=b'/TEST\\2METER\r\n\r\n0-0:96.1.1(41424344)\r\n1-0:1.7.0(00.428*kW)\r\n1-0:2.7.0(00.000*kW)\r\n!'
crc=0
for b in body:
    crc^=b
    for _ in range(8): crc=(crc>>1)^0xa001 if crc&1 else crc>>1
wire=body+('%04X'%crc).encode()+b'\r\n'
def frame(op,payload,fin=True):
    n=len(payload);return bytes([(0x80 if fin else 0)|op,n if n<126 else 126])+ (struct.pack('!H',n) if n>=126 else b'')+payload
code="require $argv[1];$r=new ReflectionMethod(Climate\\LocalProviders::class,'p1');$r->setAccessible(true);try{$x=$r->invoke(null,['host'=>'127.0.0.1','port'=>(int)$argv[2]],'127.0.0.1',microtime(true)+(float)$argv[3]);echo json_encode($x,JSON_THROW_ON_ERROR);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(1);}"
for scenario in ('delayed-fragment','second-poll','peer-close','deadline'):
    listener=socket.socket();listener.bind(('127.0.0.1',0));listener.listen(1);port=listener.getsockname()[1];failures=[]
    def server():
        try:
            with listener.accept()[0] as c:
                c.settimeout(8);request=b''
                while b'\r\n\r\n' not in request: request+=c.recv(1024)
                key=next(x.split(b':',1)[1].strip() for x in request.split(b'\r\n') if x.lower().startswith(b'sec-websocket-key:'))
                accept=base64.b64encode(hashlib.sha1(key+b'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest())
                c.sendall(b'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: '+accept+b'\r\n\r\n')
                if scenario=='peer-close': return
                if scenario=='deadline': time.sleep(2);return
                if scenario=='delayed-fragment': time.sleep(3.5)
                c.sendall(frame(1,wire[:30],False));c.sendall(frame(9,b'ping'));time.sleep(.15);c.sendall(frame(0,wire[30:]));assert c.recv(1024)
        except Exception as e: failures.append(str(e))
        finally: listener.close()
    t=threading.Thread(target=server);t.start();started=time.monotonic();r=subprocess.run(['php','-r',code,str(root/'src/LocalProviders.php'),str(port),'1' if scenario=='deadline' else '8'],capture_output=True,text=True,timeout=12);elapsed=time.monotonic()-started;t.join(10);assert not failures,failures
    if scenario in ('delayed-fragment','second-poll'):
        assert r.returncode==0,(scenario,r.stderr);assert '428' in r.stdout;assert 'homey-41424344' in r.stdout
        if scenario=='delayed-fragment':assert elapsed>=3.5
    elif scenario=='peer-close':assert r.returncode!=0 and 'peer closed' in r.stderr,r.stderr
    else:assert r.returncode!=0 and 'deadline' in r.stderr and elapsed<2,r.stderr
    print(scenario,'passed',round(elapsed,2),'seconds')
