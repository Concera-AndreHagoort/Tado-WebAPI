"""Exercise the actual PHP WebSocket collector against a local test socket, no hardware."""
import base64, hashlib, json, socket, struct, subprocess, threading, time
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
def receive_exact(c,n):
    value=b''
    while len(value)<n:
        part=c.recv(n-len(value))
        if not part:raise AssertionError('Client closed before control frame')
        value+=part
    return value

def receive_control(c,opcode):
    header=receive_exact(c,2);assert header[0]==0x80|opcode and header[1]&0x80,header
    mask=receive_exact(c,4);payload=receive_exact(c,header[1]&127)
    return bytes(x^mask[i%4] for i,x in enumerate(payload))
code="require $argv[1];$r=new ReflectionMethod(Climate\\LocalProviders::class,'p1');$r->setAccessible(true);$d=null;try{$x=$r->invokeArgs(null,[['host'=>'127.0.0.1','port'=>(int)$argv[2]],'127.0.0.1',microtime(true)+(float)$argv[3],&$d]);echo json_encode(['result'=>$x,'diagnostics'=>$d],JSON_THROW_ON_ERROR);}catch(Throwable $e){echo json_encode(['diagnostics'=>$d],JSON_THROW_ON_ERROR);fwrite(STDERR,$e->getMessage());exit(1);}"
for scenario in ('delayed-fragment','second-poll','peer-close','deadline','ping-only','bad-crc','incomplete','invalid-then-valid','binary'):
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
                if scenario in ('deadline','ping-only'):
                    if scenario=='ping-only':
                        c.sendall(frame(9,b'ping'));assert receive_control(c,10)==b'ping'
                    receive_control(c,8)
                    return
                if scenario=='delayed-fragment': time.sleep(3.5)
                if scenario=='bad-crc': c.sendall(frame(2,wire.replace(b'00.428',b'00.999')));return
                if scenario=='incomplete': c.sendall(frame(2,wire[:-10]));return
                if scenario=='binary': c.sendall(frame(2,b'\xdb\xff\x01'));return
                if scenario=='invalid-then-valid': c.sendall(frame(2,wire.replace(b'00.428',b'00.999')))
                c.sendall(frame(1,wire[:30],False));c.sendall(frame(9,b'ping'));time.sleep(.15);c.sendall(frame(0,wire[30:]));assert receive_control(c,10)==b'ping';receive_control(c,8)
        except Exception as e: failures.append(str(e))
        finally: listener.close()
    t=threading.Thread(target=server);t.start();started=time.monotonic();r=subprocess.run(['php','-r',code,str(root/'src/LocalProviders.php'),str(port),'1' if scenario in ('deadline','ping-only') else '8'],capture_output=True,text=True,timeout=12);elapsed=time.monotonic()-started;t.join(10);assert not failures,failures
    diag=json.loads(r.stdout)['diagnostics'];assert diag['handshake'] is True,diag
    if scenario in ('delayed-fragment','second-poll','invalid-then-valid'):
        assert r.returncode==0,(scenario,r.stderr);assert '428' in r.stdout;assert 'homey-41424344' in r.stdout
        if scenario=='delayed-fragment':assert elapsed>=3.5
        assert diag['bytes']>=len(wire) and diag['received_at'] and 'received_text' in diag and diag['close_sent']
        if scenario=='invalid-then-valid':assert diag['rejected_telegrams']==1 and 'checksum' in diag['last_rejection']
    elif scenario=='peer-close':assert r.returncode!=0 and 'peer closed' in r.stderr,r.stderr
    elif scenario in ('deadline','ping-only'):
        assert r.returncode!=0 and 'no data frames received' in r.stderr and elapsed<2 and diag['frames']==0 and diag['close_sent'],(r.stderr,diag)
        assert diag['control_frames']==(1 if scenario=='ping-only' else 0) and diag['ping_frames']==diag['control_frames'],diag
    elif scenario=='bad-crc':assert r.returncode!=0 and 'checksum' in r.stderr and '00.999' in diag['received_text'] and diag['rejected_telegrams']==1,r.stderr
    elif scenario=='binary':assert r.returncode!=0 and diag['received_hex']=='dbff01' and diag['received_text'] is None,diag
    else:assert r.returncode!=0 and 'incomplete or unsupported telegram' in r.stderr and diag['bytes']>0 and diag['received_text'],r.stderr
    print(scenario,'passed',round(elapsed,2),'seconds')
