<?php
declare(strict_types=1);
namespace Climate;

require_once __DIR__.'/Measurements.php';
require_once __DIR__.'/ProviderConfig.php';
require_once __DIR__.'/Environment.php';
require_once __DIR__.'/HttpProvider.php';
require_once __DIR__.'/Control.php';

/** LAN collectors plus narrowly scoped, explicitly authorized room setpoint control. */
final class LocalProviders
{
    public static function settings(array $body): array
    {
        if(($body['kind']??null)==='http_api'){
            $http=HttpProvider::settings($body);$name=$body['name']??null;$interval=$body['interval_seconds']??300;
            if(!is_string($name)||trim($name)===''||strlen($name)>150||!is_int($interval)||$interval<60||$interval>86400)throw new \InvalidArgumentException('Invalid HTTP provider name or interval');
            return ['kind'=>'http_api','name'=>trim($name),'host'=>$http['host'],'port'=>$http['port'],'interval_seconds'=>$interval,'password'=>json_encode($http,JSON_THROW_ON_ERROR),'http'=>$http];
        }
        $kind=$body['kind']??null;$host=$body['host']??null;$name=$body['name']??null;$port=$body['port']??80;$interval=$body['interval_seconds']??60;
        if(!in_array($kind,['homey_p1','shelly'],true)||!is_string($host)||strlen($host)>253||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D',$host)||!is_string($name)||trim($name)===''||strlen($name)>150||!is_int($port)||$port<1||$port>65535||!is_int($interval)||$interval<60||$interval>86400)throw new \InvalidArgumentException('Invalid local provider settings (minimum interval 60 seconds)');
        $password=$body['password']??'';if(!is_string($password)||strlen($password)>256||($kind==='homey_p1'&&$password!==''))throw new \InvalidArgumentException('Invalid local provider password');
        return ['kind'=>$kind,'host'=>strtolower($host),'name'=>trim($name),'port'=>$port,'interval_seconds'=>$interval,'password'=>$password];
    }
    public static function lanIp(string $host): string
    {
        $ips=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)?[$host]:gethostbynamel($host);
        if(!$ips)throw new \DomainException('Local device hostname could not be resolved');
        foreach($ips as $ip){$p=explode('.',$ip);if(!($p[0]==='10'||($p[0]==='172'&&(int)$p[1]>=16&&(int)$p[1]<=31)||($p[0]==='192'&&$p[1]==='168')))throw new \DomainException('Only private IPv4 LAN addresses are allowed');}
        return $ips[0];
    }
    private static function key(): string
    {
        $cfg=ProviderConfig::load(require Environment::configFile());$hex=trim((string)file_get_contents($cfg['encryption_key_file']));
        if(!preg_match('/^[a-fA-F0-9]{64}$/D',$hex))throw new \RuntimeException('Invalid provider encryption key');return hex2bin($hex);
    }
    private static function seal(string $password): ?string
    {
        if($password==='')return null;$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox($password,$nonce,self::key()));
    }
    private static function password(?string $box): string
    {
        if(!$box)return '';$b=base64_decode($box,true);if($b===false||strlen($b)<40)throw new \RuntimeException('Invalid local provider credentials');$p=sodium_crypto_secretbox_open(substr($b,24),substr($b,0,24),self::key());if($p===false)throw new \RuntimeException('Invalid local provider credentials');return $p;
    }
    private static function rpc(array $s,string $ip,string $method,?array $write=null): array
    {
        if($write===null&&!in_array($method,['Shelly.GetDeviceInfo','Shelly.GetStatus'],true)&&!preg_match('/^Thermostat\.GetConfig\?id=[0-9]{1,3}$/D',$method))throw new \LogicException('Read-only RPC required');
        if($write!==null&&($method!=='Thermostat.SetConfig'||array_keys($write)!==['id','config']||!is_int($write['id'])||$write['id']<0||$write['id']>999||array_keys($write['config'])!==['target_C']))throw new \LogicException('Only a thermostat target temperature may be written');
        $url='http://'.$s['host'].':'.$s['port'].'/rpc'.($write===null?'/'.$method:'');$c=curl_init($url);$data='';
        curl_setopt_array($c,[CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_RESOLVE=>[$s['host'].':'.$s['port'].':'.$ip],CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$data){if(str_starts_with($line,'HTTP/'))$data='';return strlen($line);},CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$data){if(strlen($data)+strlen($chunk)>1048576)return 0;$data.=$chunk;return strlen($chunk);}]);
        if($write!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['id'=>1,'method'=>$method,'params'=>$write],JSON_THROW_ON_ERROR)]);
        if($s['password']!=='')curl_setopt_array($c,[CURLOPT_HTTPAUTH=>CURLAUTH_DIGEST,CURLOPT_USERPWD=>'admin:'.$s['password']]);
        try{$ok=curl_exec($c);$code=curl_getinfo($c,CURLINFO_RESPONSE_CODE);if($code===401)throw new \DomainException('Shelly authentication failed');if($ok===false||$code!==200)throw new \DomainException('Shelly communication failed');$result=json_decode($data,true,32,JSON_THROW_ON_ERROR);if(!is_array($result)||isset($result['error']))throw new \DomainException('Invalid Shelly response');if($write!==null){if(($result['id']??null)!==1||!array_key_exists('result',$result))throw new \DomainException('Shelly setpoint response unconfirmed');return (array)$result['result'];}return $result;}finally{curl_close($c);}
    }
    private static function metric(string $key,string $name,string $quantity,mixed $value,int $at): ?array
    {
        if(!is_int($value)&&!is_float($value))return null;
        try{Measurements::sample(['value'=>$value,'observed_at'=>$at],$quantity,time());}catch(\InvalidArgumentException $e){return null;}
        return ['key'=>$key,'name'=>$name,'quantity'=>$quantity,'value'=>$value,'observed_at'=>$at];
    }
    public static function shelly(array $info,array $status,int $at): array
    {
        $mac=strtoupper(str_replace(':','',(string)($info['mac']??'')));if(!preg_match('/^[0-9A-F]{12}$/D',$mac))throw new \DomainException('Shelly device identity unavailable');
        $model=substr((string)($info['app']??$info['model']??'Shelly'),0,150);if(preg_match('/wall.?display/i',$model))$model=trim(preg_replace('/wall.?display/i','Wall Display ',$model));if($model&&!str_starts_with(strtolower($model),'shelly'))$model='Shelly '.$model;$model=substr($model,0,150);$metrics=[];
        foreach($status as $component=>$v){if(!is_array($v)||!preg_match('/^[a-z][a-z0-9_]*:[0-9]+$/D',(string)$component)||!empty($v['errors']))continue;
            $type=explode(':',$component)[0];$fields=match($type){'temperature'=>['tC'=>['Temperature','temperature']],'humidity'=>['rh'=>['Humidity','humidity']],'thermostat'=>['target_C'=>['Setpoint','temperature']],'illuminance'=>['lux'=>['Illuminance','illuminance']], 'switch','pm1','em','em1'=>['apower'=>['Power','power'],'voltage'=>['Voltage','voltage'],'current'=>['Current','current']],default=>[]};
            foreach($fields as $field=>[$name,$quantity]){if($quantity==='temperature'&&(is_numeric($v[$field]??null)&&((float)$v[$field]<=-100)))continue;$m=self::metric($component.'.'.$field,$name,$quantity,$v[$field]??null,$at);if($m)$metrics[]=$m;}
            if(isset($v['aenergy']['total'])&&is_numeric($v['aenergy']['total'])){ $m=self::metric($component.'.energy','Imported energy','energy',(float)$v['aenergy']['total']/1000,$at);if($m)$metrics[]=$m; }
        }
        return ['device_key'=>'shelly-'.$mac,'model'=>$model?:'Shelly','metrics'=>$metrics];
    }
    public static function shellyThermostat(array $status): ?array
    {
        $components=[];foreach($status as $key=>$v)if(is_array($v)&&preg_match('/^thermostat:([0-9]{1,3})$/D',(string)$key,$m))$components[]=[(int)$m[1],$v];
        if(count($components)!==1)return null;[$id,$v]=$components[0];
        if(($v['enable']??null)!==true)return null;
        $target=$v['target_C']??null;$valid=is_numeric($target)&&is_finite((float)$target)&&$target>=5&&$target<=25;
        $healthy=empty($v['errors'])&&strtolower((string)($v['type']??'heating'))!=='cooling';$schedule=($v['schedules']['enable']??null)===true;
        return ['component_id'=>$id,'target_temperature'=>$valid?(float)$target:null,'thermostat_output'=>$healthy&&is_bool($v['output']??null)?$v['output']:null,'control_supported'=>$valid&&$healthy&&!$schedule,'schedule_enabled'=>$schedule];
    }
    /** Only explicit room setpoint commands, no relay, schedule or enable changes. */
    public static function setShellyTarget(\PDO $db,string $tenant,string $account,string $expectedKey,int $component,float $target,array $config): void
    {
        if(!Control::roomSetpointsEnabled($config))throw new \DomainException('Physical control disabled');
        if(!is_finite($target)||$target<5||$target>25||$component<0||$component>999)throw new \InvalidArgumentException('Invalid Shelly target');
        $lock='local:'.substr(hash('sha256',Environment::name().':'.$tenant.':'.$account),0,48);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if(!$q->fetchColumn())throw new \DomainException('Shelly provider busy');
        try{
            $s=self::row($db,$tenant,$account);if($s['kind']!=='shelly'||!$s['enabled']||$s['device_key']!==$expectedKey)throw new \DomainException('Shelly provider changed or disabled');
            $s['password']=self::password($s['credential_box']);$ip=self::lanIp($s['host']);
            $info=self::rpc($s,$ip,'Shelly.GetDeviceInfo');$status=self::rpc($s,$ip,'Shelly.GetStatus');
            if(self::shelly($info,$status,time())['device_key']!==$expectedKey)throw new \DomainException('Shelly identity changed');
            $cfg=self::rpc($s,$ip,'Thermostat.GetConfig?id='.$component);
            $key='thermostat:'.$component;if(isset($status[$key])&&is_array($status[$key]))$status[$key]+=$cfg;
            $cap=self::shellyThermostat($status);
            if(!$cap||$cap['component_id']!==$component||!$cap['control_supported']||($cfg['enable']??null)!==true||strtolower((string)($cfg['type']??'heating'))==='cooling'||($cfg['schedules']['enable']??false)===true)throw new \DomainException('Shelly thermostat not available for manual heating setpoint');
            if(!is_numeric($cfg['target_C']??null)||abs((float)$cfg['target_C']-$target)>0.01)self::rpc($s,$ip,'Thermostat.SetConfig',['id'=>$component,'config'=>['target_C'=>$target]]);
            $after=self::rpc($s,$ip,'Thermostat.GetConfig?id='.$component);
            if(!is_numeric($after['target_C']??null)||abs((float)$after['target_C']-$target)>0.01||($after['enable']??null)!==true)throw new \DomainException('Shelly setpoint verification failed');
        }finally{$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    }
    public static function crc(string $data): int { $crc=0;for($i=0;$i<strlen($data);$i++){ $crc^=ord($data[$i]);for($j=0;$j<8;$j++)$crc=($crc&1)?(($crc>>1)^0xA001):($crc>>1); }return $crc; }
    public static function meterTime(string $value,int $now): int
    {
        if(!preg_match('/^(\d{12})([SW])$/D',$value,$m))throw new \DomainException('Invalid DSMR timestamp');
        $d=\DateTimeImmutable::createFromFormat('!ymdHis P',$m[1].' '.($m[2]==='S'?'+02:00':'+01:00'));
        if(!$d||$d->format('ymdHis')!==$m[1]||$d->getTimestamp()>$now+5)throw new \DomainException('Invalid DSMR timestamp');return min($now,$d->getTimestamp());
    }
    public static function telegram(string $text,int $now): array
    {
        if(!preg_match('~^(/.*?^!)([0-9A-Fa-f]{4})?(?:\r?\n)?$~msD',$text,$m))throw new \DomainException('Invalid DSMR telegram framing');
        if(!empty($m[2])){if(self::crc($m[1])!==hexdec($m[2]))throw new \DomainException('Invalid DSMR telegram checksum');}
        // Only accept explicitly identified legacy DSMR 2/3 without a CRC, never a truncated modern telegram.
        elseif(!preg_match('/^1-3:0\.2\.8\((?:2[0-9]|3[0-9])\)\r?$/m',$text))throw new \DomainException('DSMR checksum missing or unsupported meter format');
        if(!preg_match('/^0-0:96\.1\.1\(([0-9a-fA-F]+)\)/m',$text,$id)||strlen($id[1])>96)throw new \DomainException('Smart meter identity unavailable');
        $at=$now;if(preg_match('/^0-0:1\.0\.0\((\d{12}[SW])\)/m',$text,$ts))$at=self::meterTime($ts[1],$now);
        $metrics=[];$fields=['1-0:1.7.0'=>['import_power','Electricity import','power','kW',1000],'1-0:2.7.0'=>['export_power','Electricity export','power','kW',1000]];
        foreach([1,2] as $tariff){$fields['1-0:1.8.'.$tariff]=['import_t'.$tariff,'Electricity imported tariff '.$tariff,'energy','kWh',1];$fields['1-0:2.8.'.$tariff]=['export_t'.$tariff,'Electricity exported tariff '.$tariff,'energy','kWh',1];}
        foreach([1,2,3] as $phase){$fields['1-0:'.(12+20*$phase).'.7.0']=['voltage_l'.$phase,'Voltage L'.$phase,'voltage','V',1];$fields['1-0:'.(11+20*$phase).'.7.0']=['current_l'.$phase,'Current L'.$phase,'current','A',1];$fields['1-0:'.(1+20*$phase).'.7.0']=['import_power_l'.$phase,'Import power L'.$phase,'power','kW',1000];$fields['1-0:'.(2+20*$phase).'.7.0']=['export_power_l'.$phase,'Export power L'.$phase,'power','kW',1000];}
        foreach($fields as $obis=>[$key,$name,$quantity,$unit,$factor])if(preg_match('/^'.preg_quote($obis,'/').'\((\d+(?:\.\d+)?)\*'.preg_quote($unit,'/').'\)/m',$text,$v)){ $r=self::metric($key,$name,$quantity,(float)$v[1]*$factor,$at);if($r)$metrics[$key]=$r; }
        foreach(['import','export'] as $dir)if(isset($metrics[$dir.'_t1'],$metrics[$dir.'_t2']))$metrics[$dir.'_total']=self::metric($dir.'_total','Electricity '.$dir.' total','energy',$metrics[$dir.'_t1']['value']+$metrics[$dir.'_t2']['value'],$at);
        // M-Bus device type 003 = gas. Do not treat water or heat meters as gas.
        if(preg_match_all('/^0-([1-9]):24\.1\.0\(003\)/m',$text,$ids))foreach($ids[1] as $bus){if(preg_match('/^0-'.$bus.':24\.2\.1\((\d{12}[SW])\)\((\d+(?:\.\d+)?)\*m3\)/m',$text,$v)){$gasAt=self::meterTime($v[1],$now);$r=self::metric('gas_total_'.$bus,'Gas meter '.$bus.' total','gas_volume',(float)$v[2],$gasAt);if($r)$metrics[$r['key']]=$r;}}
        if(!$metrics)throw new \DomainException('No supported DSMR measurements');return ['device_key'=>'homey-'.strtolower($id[1]),'model'=>'Homey Energy Dongle P1','metrics'=>array_values(array_filter($metrics))];
    }
    private static function exact($s,int $n,float $deadline): string
    {
        $out='';
        while(strlen($out)<$n){
            $remaining=$deadline-microtime(true);
            if($remaining<=0)throw new \DomainException('P1 read deadline reached; no complete telegram received');
            $seconds=(int)$remaining;$micros=(int)(($remaining-$seconds)*1000000);
            stream_set_timeout($s,$seconds,max(1,$micros));
            $chunk=fread($s,$n-strlen($out));
            if($chunk===false||$chunk===''){
                $meta=stream_get_meta_data($s);
                if(feof($s))throw new \DomainException('P1 peer closed the connection before a complete telegram');
                if(!empty($meta['timed_out']))continue;
                if($chunk===false)throw new \DomainException('P1 socket read failed');
                usleep(1000);continue;
            }
            $out.=$chunk;
        }return $out;
    }
    private static function wsControl($s,int $opcode,string $payload): bool
    {
        $mask=random_bytes(4);$masked='';for($i=0;$i<strlen($payload);$i++)$masked.=$payload[$i]^$mask[$i%4]; $frame=chr(0x80|$opcode).chr(0x80|strlen($payload)).$mask.$masked;return fwrite($s,$frame)===strlen($frame);
    }
    /** Extract complete telegrams from a byte stream, retaining a fragmented suffix. */
    public static function p1Telegram(string &$buffer): ?string
    {
        while(preg_match('~^/~m',$buffer,$start,PREG_OFFSET_CAPTURE)){
            $buffer=substr($buffer,$start[0][1]);
            $next=preg_match('~^/~m',$buffer,$header,PREG_OFFSET_CAPTURE,1)?$header[0][1]:null;
            if(preg_match('~^!([0-9A-Fa-f]{4})(?=\r?\n|$)|^![^\r\n]*\r?\n~m',$buffer,$end,PREG_OFFSET_CAPTURE)&&($next===null||$end[0][1]<$next)){
                $length=$end[0][1]+strlen($end[0][0]);$telegram=substr($buffer,0,$length);$buffer=substr($buffer,$length);return $telegram;
            }
            if($next===null)return null;$buffer=substr($buffer,$next);
        }
        // No start marker yet; preserve only a bounded suffix until the next chunk.
        if(strlen($buffer)>65536)$buffer=substr($buffer,-65536);return null;
    }
    private static function p1(array $settings,string $ip,float $deadline,?array &$diagnostics=null): array
    {
        $diagnostics=['attempted_at'=>time(),'handshake'=>false,'frames'=>0,'control_frames'=>0,'ping_frames'=>0,'pong_frames'=>0,'close_received'=>false,'close_sent'=>false,'bytes'=>0,'received_at'=>null,'parse_error'=>null,'rejected_telegrams'=>0,'last_rejection'=>null];$capture='';
        $s=@stream_socket_client('tcp://'.$ip.':'.$settings['port'],$errno,$error,min(3,max(0.1,$deadline-microtime(true))));if(!$s)throw new \DomainException('P1 connection failed');
        try{stream_set_timeout($s,3);$key=base64_encode(random_bytes(16));$host=$settings['host'].':'.$settings['port'];fwrite($s,"GET /ws HTTP/1.1\r\nHost: $host\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
            $header='';while(!str_ends_with($header,"\r\n\r\n")){if(strlen($header)>16384)throw new \DomainException('Invalid P1 handshake');$header.=self::exact($s,1,$deadline);}
            $accept=base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11',true));if(!preg_match('/^HTTP\/1\.[01] 101\b/',$header)||!preg_match('/^Sec-WebSocket-Accept:\s*'.preg_quote($accept,'/').'\s*$/mi',$header))throw new \DomainException('P1 WebSocket unavailable; check Local API setting');
            $diagnostics['handshake']=true;$buffer='';
            while(microtime(true)<$deadline){$h=self::exact($s,2,$deadline);$opcode=ord($h[0])&15;$size=ord($h[1])&127;if((ord($h[0])&0x70)||(ord($h[1])&128))throw new \DomainException('Unsupported P1 frame');if($size===126)$size=unpack('n',self::exact($s,2,$deadline))[1];elseif($size===127){$v=unpack('Nhi/Nlo',self::exact($s,8,$deadline));if($v['hi']!==0)throw new \DomainException('P1 frame too large');$size=$v['lo'];}if($size>262144)throw new \DomainException('P1 frame too large');$payload=self::exact($s,$size,$deadline);
                if(in_array($opcode,[8,9,10],true)){$diagnostics['control_frames']++;if($opcode===8){$diagnostics['close_received']=true;throw new \DomainException('P1 WebSocket closed; check connection limit and Local API');}if($opcode===9){$diagnostics['ping_frames']++;if($size>125)throw new \DomainException('Invalid P1 ping');self::wsControl($s,10,$payload);continue;}$diagnostics['pong_frames']++;continue;}if(!in_array($opcode,[0,1,2],true)||$payload==='')continue;
                $diagnostics['frames']++;$diagnostics['bytes']+=strlen($payload);$diagnostics['received_at']=time();$capture=substr($capture.$payload,-65536);$buffer.=$payload;if(strlen($buffer)>524288)throw new \DomainException('P1 telegram too large');
                while(($telegram=self::p1Telegram($buffer))!==null){try{$result=self::telegram($telegram,time());$diagnostics['parse_error']=null;$diagnostics['valid_telegram_at']=$at;$result['received_at']=$at;$result['raw']=['telegram'=>$telegram,'diagnostics'=>$diagnostics];return $result;}catch(\DomainException $e){$diagnostics['parse_error']=$e->getMessage();$diagnostics['last_rejection']=$e->getMessage();$diagnostics['rejected_telegrams']++;}}
            }throw new \DomainException('P1 read deadline reached; no complete telegram received');
        }catch(\DomainException $e){
            if($diagnostics['parse_error'])throw new \DomainException('P1 data received; '.$diagnostics['parse_error'],0,$e);
            if($diagnostics['bytes']>0)throw new \DomainException('P1 data received ('.$diagnostics['bytes'].' bytes); incomplete or unsupported telegram',0,$e);
            if($diagnostics['handshake']&&str_contains($e->getMessage(),'deadline'))throw new \DomainException('P1 read deadline reached; WebSocket connected but no data frames received',0,$e);
            throw $e;
        }finally{
            if($capture!==''){$diagnostics['received_text']=preg_match('//u',$capture)?$capture:null;if(preg_match('/[^\x09\x0a\x0d\x20-\x7e]/',$capture))$diagnostics['received_hex']=bin2hex($capture);$diagnostics['capture_truncated']=$diagnostics['bytes']>strlen($capture);}
            // Release the dongle's limited client slots even on a silent/invalid stream.
            // Never extend the polling budget while closing a failed connection.
            if($diagnostics['handshake']&&!feof($s)){stream_set_blocking($s,false);try{$diagnostics['close_sent']=@self::wsControl($s,8,'');}catch(\Throwable $ignored){/* best effort close */}}
            fclose($s);
        }
    }
    /** Persistent collector owns the WebSocket; PHP validates identity and stores measurements. */
    private static function p1Service(array $settings,string $ip,?array &$diagnostics): array
    {
        $socket='/run/climate-control-'.Environment::name().'-p1/control.sock';
        $lease=max(180,min(10800,(int)($settings['interval_seconds']??60)*3));
        $deadline=microtime(true)+18;$lastError='P1 collector starting';
        do {
            $stream=@stream_socket_client('unix://'.$socket,$errno,$error,1);
            if(!$stream)throw new \DomainException('P1 collector service unavailable');
            try{stream_set_timeout($stream,2);$request=json_encode(['action'=>'sample','ip'=>$ip,'port'=>(int)$settings['port'],'lease'=>$lease],JSON_THROW_ON_ERROR)."\n";
                if(fwrite($stream,$request)!==strlen($request))throw new \DomainException('P1 collector request failed');
                $line=fgets($stream,600001);if(!$line||!str_ends_with($line,"\n"))throw new \DomainException('P1 collector response unavailable');
                $state=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            }finally{fclose($stream);}
            $diagnostics=array_diff_key($state,array_flip(['candidates','received_b64']));$diagnostics['attempted_at']=time();
            $diagnostics['handshake']=($state['connected']??false)===true;$diagnostics['parse_error']=null;
            if(isset($state['received_b64'])){$raw=base64_decode($state['received_b64'],true);if($raw!==false){$diagnostics['received_text']=preg_match('//u',$raw)?$raw:null;if(preg_match('/[^\x09\x0a\x0d\x20-\x7e]/',$raw))$diagnostics['received_hex']=bin2hex($raw);}}
            $lastError=$state['error']??'P1 collector connected; waiting for data frames';
            if(($state['heartbeat']??0)>=time()-10){
                foreach(array_reverse($state['candidates']??[]) as $item){$at=$item['at']??0;if(!is_int($at)||$at>time()||$at<time()-90)continue;$telegram=base64_decode($item['telegram']??'',true);if($telegram===false)continue;
                    try{$result=self::telegram($telegram,$at);$result['raw']=['telegram'=>$telegram,'diagnostics'=>$diagnostics];return $result;}catch(\DomainException $e){$diagnostics['parse_error']=$e->getMessage();$lastError='P1 data received; '.$e->getMessage();}}
            }else $lastError='P1 collector starting or heartbeat outdated';
            if(!empty($state['received_at'])&&empty($state['candidates'])&&empty($state['error']))$lastError='P1 data received; no complete telegram';
            usleep(500000);
        }while(microtime(true)<$deadline);
        throw new \DomainException($lastError);
    }
    public static function collect(array $s,?array &$diagnostics=null): array
    {
        if($s['kind']==='http_api'){
            $http=$s['http']??json_decode($s['password'],true,32,JSON_THROW_ON_ERROR);$cfg=require Environment::configFile();$data=HttpProvider::fetch($http,$cfg['generic_http_allowed_lan_ips']??[]);
            return ['device_key'=>$s['device_key']??('http-'.bin2hex(random_bytes(16))),'model'=>'Generic HTTP API','metrics'=>HttpProvider::metrics($data,$http['mappings'],time()),'forecasts'=>HttpProvider::forecasts($data,$http['mappings'],time()),'raw'=>HttpProvider::redactedResponse($data,$http)];
        }
        $ip=self::lanIp($s['host']);if($s['kind']==='shelly'){$info=self::rpc($s,$ip,'Shelly.GetDeviceInfo');$status=self::rpc($s,$ip,'Shelly.GetStatus');$rawStatus=$status;$targets=[];$targetAttempts=0;
            // Some Wall Display firmware exposes target_C in the thermostat configuration, not in GetStatus.
            // Read only the thermostat's configuration and retain only the setpoint, never full config.
            foreach($status as $component=>&$value){
                if(!is_array($value)||!preg_match('/^thermostat:([0-9]{1,3})$/D',(string)$component,$m)||isset($value['target_C']))continue;
                if(++$targetAttempts>1)break;try{$cfg=self::rpc($s,$ip,'Thermostat.GetConfig?id='.$m[1]);if(($cfg['enable']??true)!==false&&is_numeric($cfg['target_C']??null)){$value['target_C']=(float)$cfg['target_C'];$targets[$component]=['target_C'=>$value['target_C']];}}catch(\Throwable $e){/* optional capability, do not fail other readings */}
                if(count($targets)>=4)break;
            }unset($value);
            return self::shelly($info,$status,time())+['raw'=>HttpProvider::redact(['device_info'=>$info,'status'=>$rawStatus,'thermostat_setpoints'=>$targets],[$s['password']])];}if(Environment::name()!=='legacy')return self::p1Service($s,$ip,$diagnostics);$deadline=microtime(true)+20;
        for($attempt=0;;$attempt++)try{$result=self::p1($s,$ip,$deadline,$diagnostics);$result['raw']['diagnostics']=$diagnostics;return $result;}catch(\DomainException $e){
            // Retry an early transport close once, without extending the polling budget.
            if($attempt!==0||!empty($diagnostics['bytes'])||$deadline-microtime(true)<3||!preg_match('/connection failed|peer closed|WebSocket closed|socket read failed/',$e->getMessage()))throw $e;
            usleep(250000);
        }
    }
    private static function storeResult(\PDO $db,string $tenant,string $id,array $s,array $result): void
    {
        if($result['device_key']!==$s['device_key'])throw new \DomainException('Local device identity changed; refusing to merge measurements');
        foreach($result['metrics'] as $m){
            $age=min(86400,max($m['quantity']==='gas_volume'?7200:300,(int)$s['interval_seconds']*3));
            $db->prepare('INSERT INTO measurement_channels(tenant_id,provider,device_key,component_key,name,quantity,max_age_seconds) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),name=VALUES(name)')->execute([$tenant,$s['kind'],$s['device_key'],$m['key'],$m['name'],$m['quantity'],$age]);
            $channel=$db->lastInsertId();Measurements::ingest($db,$tenant,$channel,['value'=>$m['value'],'observed_at'=>$m['observed_at']],time());
        }
        if(isset($result['raw']))self::storeRaw($db,$tenant,$id,$result['raw'],$result['forecasts']??[]);
        $db->prepare('UPDATE local_provider_settings SET last_success=?,last_error=NULL,consecutive_failures=0 WHERE tenant_id=? AND account_id=?')->execute([$result['received_at']??time(),$tenant,$id]);
    }
    private static function storeRaw(\PDO $db,string $tenant,string $id,array $raw,array $forecasts=[]): void
    {
        $db->prepare('INSERT INTO provider_raw_snapshots(tenant_id,account_id,observed_at,payload,forecasts_json) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE observed_at=VALUES(observed_at),payload=VALUES(payload),forecasts_json=VALUES(forecasts_json)')->execute([$tenant,$id,time(),json_encode($raw,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),json_encode($forecasts,JSON_THROW_ON_ERROR)]);
    }
    private static function rawSnapshot(\PDO $db,string $tenant,string $id): array
    {
        $q=$db->prepare('SELECT observed_at,payload FROM provider_raw_snapshots WHERE tenant_id=? AND account_id=?');$q->execute([$tenant,$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);
        return ['cached_at'=>$row?(int)$row['observed_at']:null,'raw'=>$row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):null];
    }
    private static function p1Failure(\PDO $db,string $tenant,string $id,array $diagnostics,string $error): void
    {
        $old=self::rawSnapshot($db,$tenant,$id)['raw']??[];$raw=['diagnostics'=>$diagnostics+['error'=>$error]];
        if(!empty($diagnostics['received_at']))$raw['last_received']=['at'=>$diagnostics['received_at'],'text'=>$diagnostics['received_text']??'', 'hex'=>$diagnostics['received_hex']??null];
        else $raw['last_received']=$old['last_received']??(!empty($old['diagnostics']['received_at'])?['at'=>$old['diagnostics']['received_at'],'text'=>$old['diagnostics']['received_text']??$old['telegram']??'','hex'=>$old['diagnostics']['received_hex']??null]:null);
        if(isset($old['telegram']))$raw['telegram']=$old['telegram']; // last validated telegram, not the failed observation
        self::storeRaw($db,$tenant,$id,$raw);
    }
    private static function row(\PDO $db,string $tenant,string $id): array
    {
        $q=$db->prepare('SELECT l.*,a.enabled FROM local_provider_settings l JOIN provider_accounts a USING(tenant_id,account_id) WHERE l.tenant_id=? AND l.account_id=?');$q->execute([$tenant,$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row)throw new \DomainException('Local provider not found');return $row;
    }
    private static function retireMappings(\PDO $db,string $tenant,string $device,array $previous,array $next): void
    {
        $active=array_column($next,null,'key');
        foreach($previous as $mapping)if(!isset($active[$mapping['key']]))$db->prepare("UPDATE measurement_channels SET latest_value=NULL,observed_at=NULL,received_at=NULL WHERE tenant_id=? AND provider='http_api' AND device_key=? AND component_key=?")->execute([$tenant,$device,$mapping['key']]);
        foreach($active as $key=>$mapping)$db->prepare("UPDATE measurement_channels SET name=? WHERE tenant_id=? AND provider='http_api' AND device_key=? AND component_key=?")->execute([$mapping['name'],$tenant,$device,$key]);
    }
    public static function saveMappings(\PDO $db,string $tenant,string $id,array $body,array $context): array
    {
        $lock='local:'.substr(hash('sha256',Environment::name().':'.$tenant.':'.$id),0,48);$q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if(!$q->fetchColumn())throw new \DomainException('Provider busy; retry after current poll');
        try{
            $row=self::row($db,$tenant,$id);if($row['kind']!=='http_api')throw new \DomainException('Not an HTTP provider');
            $old=json_decode(self::password($row['credential_box']),true,32,JSON_THROW_ON_ERROR);
            $maps=$body['mappings']??null;if(!is_array($maps)||!$maps)throw new \InvalidArgumentException('Select at least one measurement');
            $next=HttpProvider::settings(array_replace($old,['mappings'=>$maps]));
            $db->beginTransaction();try{
                self::retireMappings($db,$tenant,$row['device_key'],$old['mappings'],$next['mappings']);
                $db->prepare('UPDATE local_provider_settings SET credential_box=?,last_attempt=0 WHERE tenant_id=? AND account_id=?')->execute([self::seal(json_encode($next,JSON_THROW_ON_ERROR)),$tenant,$id]);
                // Do not interpret cached data as a new observation, or retain forecasts with changed mappings.
                if($old['mappings']!==$next['mappings'])$db->prepare('UPDATE provider_raw_snapshots SET forecasts_json=NULL WHERE tenant_id=? AND account_id=?')->execute([$tenant,$id]);
                Audit::record($db,$tenant,'','provider',$id,'http_measurement_mappings','applied',$context,['count'=>count($old['mappings'])],['count'=>count($next['mappings'])]);$db->commit();
            }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            return ['id'=>$id,'saved'=>true,'refresh_pending'=>true];
        }finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
    public static function testConfiguration(\PDO $db,string $tenant,string $id,array $body,bool $apply,array $context): array
    {
        $lock='local:'.substr(hash('sha256',Environment::name().':'.$tenant.':'.$id),0,48);$q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if(!$q->fetchColumn())throw new \DomainException('Provider busy; retry after current poll');
        try{$old=self::row($db,$tenant,$id);
        if($old['kind']==='http_api'){$saved=json_decode(self::password($old['credential_box']),true,32,JSON_THROW_ON_ERROR);if(isset($body['url'])&&$body['url']!==$saved['url']&&((!empty($saved['headers'])&&!isset($body['headers']))||($saved['body']!==''&&!isset($body['body']))))throw new \DomainException('Changing URL requires explicitly replacing headers and body (to prevent forwarding credentials)');foreach(['url','headers','body'] as $k)if(!array_key_exists($k,$body)||$body[$k]===null)$body[$k]=$saved[$k];$body+=['kind'=>'http_api','method'=>$saved['method'],'format'=>$saved['format'],'post_ack'=>$saved['post_ack'],'mappings'=>$saved['mappings']];}
        $s=self::settings($body);if($s['kind']==='http_api')$s['device_key']=$old['device_key'];
        if($s['kind']!==$old['kind'])throw new \DomainException('Provider type cannot change');
        if($s['password']==='')$s['password']=self::password($old['credential_box']);
        $result=self::collect($s);if($apply&&$s['kind']==='http_api'&&(!$s['http']['mappings']||(!$result['metrics']&&empty($result['forecasts']))))throw new \DomainException('Select at least one valid measurement');if($result['device_key']!==$old['device_key'])throw new \DomainException('A different device was detected; add it as a new provider');
        if(!$apply)return $result;
        $db->beginTransaction();try{
            if($s['kind']==='http_api'){
                self::retireMappings($db,$tenant,$old['device_key'],$saved['mappings'],$s['http']['mappings']);
                // A changed request cannot make prior measurements from that request fresh.
                foreach(['url','method','headers','body','format'] as $field)if($saved[$field]!==$s['http'][$field]){
                    $db->prepare("UPDATE measurement_channels SET latest_value=NULL,observed_at=NULL,received_at=NULL WHERE tenant_id=? AND provider='http_api' AND device_key=?")->execute([$tenant,$old['device_key']]);break;
                }
            }
            $db->prepare('UPDATE local_provider_settings SET host=?,port=?,credential_box=?,interval_seconds=?,last_attempt=0,last_success=0,last_error=NULL,consecutive_failures=0 WHERE tenant_id=? AND account_id=?')->execute([$s['host'],$s['port'],self::seal($s['password']),$s['interval_seconds'],$tenant,$id]);
            Accounts::rename($db,$tenant,$id,$s['name']);
            self::storeResult($db,$tenant,$id,$s+['device_key'=>$old['device_key']],$result);
            $db->prepare('UPDATE local_provider_settings SET last_attempt=? WHERE tenant_id=? AND account_id=?')->execute([time(),$tenant,$id]);
            Audit::record($db,$tenant,'','provider',$id,'local_provider_settings','applied',$context,['host'=>$old['host']],['host'=>$s['host'],'name'=>$s['name']]);$db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        return ['id'=>$id];
        }finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
    public static function register(\PDO $db,string $tenant,array $body,array $context): array
    {
        $s=self::settings($body);$result=self::collect($s);if($s['kind']==='http_api'&&(!$s['http']['mappings']||(!$result['metrics']&&empty($result['forecasts']))))throw new \DomainException('Select at least one valid measurement');$box=self::seal($s['password']);
        $id=Accounts::create($db,$tenant,$s['name'],static function(string $id)use($db,$tenant,$s,$result,$box){
            $db->prepare("UPDATE provider_accounts SET connection_type='local' WHERE tenant_id=? AND account_id=?")->execute([$tenant,$id]);
            $db->prepare('INSERT INTO local_provider_settings(tenant_id,account_id,kind,host,port,device_key,model,credential_box,interval_seconds,last_attempt) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$tenant,$id,$s['kind'],$s['host'],$s['port'],$result['device_key'],$result['model'],$box,$s['interval_seconds'],time()]);
        });
        try{self::storeResult($db,$tenant,$id,$s+['device_key'=>$result['device_key']],$result);}catch(\Throwable $e){$db->prepare('UPDATE local_provider_settings SET last_error=?,consecutive_failures=LEAST(consecutive_failures+1,4294967295) WHERE tenant_id=? AND account_id=?')->execute(['Initial measurement storage failed; monitoring will retry',$tenant,$id]);}Audit::record($db,$tenant,'','provider',$id,'local_provider_added','applied',$context,null,['name'=>$s['name'],'kind'=>$s['kind']]);return ['id'=>$id];
    }
    public static function refresh(\PDO $db,string $tenant,string $id,bool $force=false): bool
    {
        $lock='local:'.substr(hash('sha256',Environment::name().':'.$tenant.':'.$id),0,48);$q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if(!$q->fetchColumn())return false;
        try{$q=$db->prepare('SELECT l.*,a.enabled FROM local_provider_settings l JOIN provider_accounts a USING(tenant_id,account_id) WHERE l.tenant_id=? AND l.account_id=?');$q->execute([$tenant,$id]);$s=$q->fetch(\PDO::FETCH_ASSOC);if(!$s||!$s['enabled']||(!$force&&time()-(int)$s['last_attempt']<(int)$s['interval_seconds']))return false;
            $db->prepare('UPDATE local_provider_settings SET last_attempt=? WHERE tenant_id=? AND account_id=?')->execute([time(),$tenant,$id]);
            try{$diagnostics=null;$s['password']=self::password($s['credential_box']);$result=self::collect($s,$diagnostics);if($s['kind']==='http_api'&&!$result['metrics']&&empty($result['forecasts'])){self::storeRaw($db,$tenant,$id,$result['raw']);throw new \DomainException('No mapped measurements received');}if($result['device_key']!==$s['device_key'])throw new \DomainException('Local device identity changed; refusing to merge measurements');
                self::storeResult($db,$tenant,$id,$s,$result);return true;
            }catch(\Throwable $e){$message=$e instanceof \DomainException?$e->getMessage():'Local provider measurement failed';if($s['kind']==='homey_p1'){try{self::p1Failure($db,$tenant,$id,$diagnostics??['attempted_at'=>time(),'handshake'=>false,'frames'=>0,'bytes'=>0],$message);}catch(\Throwable $ignored){/* preserve original polling failure */}}$db->prepare('UPDATE local_provider_settings SET last_error=?,consecutive_failures=LEAST(consecutive_failures+1,4294967295) WHERE tenant_id=? AND account_id=?')->execute([substr($message,0,255),$tenant,$id]);throw new \DomainException($message);}
        }finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
    private static function dailyMetrics(\PDO $db,array $metrics): array
    {
        $midnight=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->getTimestamp();$out=[];
        foreach($metrics as $c){$key=$c['component_key'];if(!in_array($key,['import_total','export_total'],true)&&!str_starts_with($key,'gas_total_'))continue;
            if($c['latest_value']===null||$c['observed_at']===null||$c['observed_at']<$midnight)continue;
            $q=$db->prepare('SELECT observed_at,`value` FROM measurement_samples WHERE channel_id=? AND observed_at BETWEEN ? AND ? ORDER BY observed_at DESC LIMIT 1');$q->execute([$c['id'],$midnight-($c['quantity']==='gas_volume'?7200:900),$midnight]);$base=$q->fetch(\PDO::FETCH_ASSOC);if(!$base)continue;
            $q=$db->prepare('SELECT MIN(delta) FROM (SELECT `value`-LAG(`value`) OVER (ORDER BY observed_at) AS delta FROM measurement_samples WHERE channel_id=? AND observed_at BETWEEN ? AND ?) changes');$q->execute([$c['id'],$base['observed_at'],$c['observed_at']]);$min=$q->fetchColumn();$delta=$c['latest_value']-(float)$base['value'];if($delta<0||($min!==null&&(float)$min<0))continue;
            $name=$key==='import_total'?'Electricity imported today':($key==='export_total'?'Electricity exported today':'Gas meter '.substr($key,10).' today');
            $out[]=['component_key'=>$key.'_today','name'=>$name.((int)$base['observed_at']===$midnight?'':' (estimate)'),'quantity'=>$c['quantity'],'unit'=>$c['unit'],'latest_value'=>$delta,'observed_at'=>$c['observed_at'],'max_age_seconds'=>$c['max_age_seconds'],'baseline_at'=>(int)$base['observed_at']];
        }return $out;
    }
    public static function devices(\PDO $db,string $tenant,bool $includeTileMetrics=true): array
    {
        $q=$db->prepare('SELECT l.*,a.name,a.enabled,r.forecasts_json,r.payload AS raw_payload,r.observed_at AS raw_observed_at FROM local_provider_settings l JOIN provider_accounts a USING(tenant_id,account_id) LEFT JOIN provider_raw_snapshots r USING(tenant_id,account_id) WHERE l.tenant_id=?');$q->execute([$tenant]);$channels=Measurements::channels($db,$tenant);$devices=[];
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $s){$fresh=(bool)$s['enabled']&&(int)$s['last_success']>0&&time()-(int)$s['last_success']<=max(300,(int)$s['interval_seconds']*3);$metrics=array_values(array_filter($channels,static fn($c)=>$c['provider']===$s['kind']&&$c['device_key']===$s['device_key']));
            if($s['kind']==='http_api'){try{$config=json_decode(self::password($s['credential_box']),true,32,JSON_THROW_ON_ERROR);$map=array_column($config['mappings'],null,'key');$metrics=array_values(array_filter($metrics,static fn($c)=>isset($map[$c['component_key']])));foreach($metrics as &$metric){$metric['configured_role']=$map[$metric['component_key']]['role']??'';$metric['tile_primary']=$map[$metric['component_key']]['tile_primary']??null;}unset($metric);}catch(\Throwable $e){$metrics=[];}}
            $d=['serial'=>$s['device_key'],'name'=>$s['name'],'device_type'=>$s['model'],'device_type_label'=>$s['model'],'local_provider'=>$s['kind'],'provider_enabled'=>(bool)$s['enabled'],'provider_account_id'=>(string)$s['account_id'],'cloud'=>false,'hap'=>false,'fresh'=>$fresh,'online'=>$fresh,'battery_powered'=>false,'observed_at'=>(int)$s['last_success'],'provider_paths'=>[($s['kind']==='shelly'?'Shelly-Local-API':($s['kind']==='http_api'?'Generic-HTTP-API':'Homey-P1-Local-API')).' / '.$s['name'].' / '.$s['device_key']],'metrics'=>$metrics,'tile_metrics'=>$includeTileMetrics&&$s['kind']==='homey_p1'?self::dailyMetrics($db,$metrics):[],'consecutive_failures'=>(int)$s['consecutive_failures'],'forecasts'=>json_decode($s['forecasts_json']??'[]',true)?:[],'temperature'=>null,'humidity'=>null,'control_enabled'=>false];foreach($metrics as $c)if(in_array($c['quantity'],['temperature','humidity'],true)&&$d[$c['quantity']]===null&&$fresh&&$c['observed_at']!==null&&time()-$c['observed_at']<=$c['max_age_seconds'])$d[$c['quantity']]=$c['latest_value'];if($s['kind']==='shelly'){$raw=json_decode($s['raw_payload']??'[]',true)?:[];$status=$raw['status']??[];foreach($raw['thermostat_setpoints']??[] as $k=>$v)if(isset($status[$k])&&is_array($status[$k])&&is_array($v))$status[$k]+=$v;
                $cap=self::shellyThermostat($status);if($cap)$d['thermostat']=$cap+['observed_at'=>(int)$s['raw_observed_at'],'provider_enabled'=>(bool)$s['enabled']];}
            $devices[]=$d;
        }return $devices;
    }
    /** The configured role is semantic metadata, independent from the legacy zone assignment. */
    public static function channelMetadata(\PDO $db,string $tenant,array $channels): array
    {
        $q=$db->prepare("SELECT l.device_key,l.credential_box,a.enabled,l.last_success,l.interval_seconds FROM local_provider_settings l JOIN provider_accounts a USING(tenant_id,account_id) WHERE l.tenant_id=? AND l.kind='http_api'");$q->execute([$tenant]);$providers=[];
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row){try{$config=json_decode(self::password($row['credential_box']),true,32,JSON_THROW_ON_ERROR);$providers[$row['device_key']]=['mappings'=>array_column($config['mappings'],null,'key'),'fresh'=>(bool)$row['enabled']&&(int)$row['last_success']>0&&time()-(int)$row['last_success']<=max(300,(int)$row['interval_seconds']*3)];}catch(\Throwable $e){/* inaccessible configuration is not an active source */}}
        $now=time();foreach($channels as &$c){if($c['provider']!=='http_api')continue;$provider=$providers[$c['device_key']]??[];$map=$provider['mappings'][$c['component_key']]??null;$c['configured_role']=$map['role']??null;$c['mapping_active']=$map!==null&&!$map['forecast'];$c['available']=$c['mapping_active']&&!empty($provider['fresh'])&&$c['latest_value']!==null&&$c['observed_at']!==null&&$c['observed_at']<=$now&&$now-$c['observed_at']<=$c['max_age_seconds'];}unset($c);
        return $channels;
    }
    public static function rawForDevice(\PDO $db,string $tenant,string $id,string $serial): array
    {
        $row=self::row($db,$tenant,$id);if($row['device_key']!==$serial)throw new \DomainException('Local provider device identity does not match');
        $snapshot=self::rawSnapshot($db,$tenant,$id);$q=$db->prepare('SELECT name FROM provider_accounts WHERE tenant_id=? AND account_id=?');$q->execute([$tenant,$id]);$name=$q->fetchColumn();
        return ['sources'=>$snapshot['raw']===null?[]:[['source'=>(string)$name,'observed_at'=>$snapshot['cached_at'],'payload'=>$snapshot['raw']]],'last_attempt'=>(int)$row['last_attempt'],'last_success'=>(int)$row['last_success'],'last_error'=>$row['last_error']];
    }
    public static function httpConfiguration(\PDO $db,string $tenant,string $id): array
    {
        $row=self::row($db,$tenant,$id);if($row['kind']!=='http_api')throw new \DomainException('Not an HTTP provider');$s=json_decode(self::password($row['credential_box']),true,32,JSON_THROW_ON_ERROR);
        return array_intersect_key($s,array_flip(['method','format','mappings']))+['endpoint'=>parse_url($s['url'],PHP_URL_SCHEME).'://'.$s['host'].':'.$s['port'],'has_headers'=>!empty($s['headers']),'has_body'=>$s['body']!=='','interval_seconds'=>(int)$row['interval_seconds']]+self::rawSnapshot($db,$tenant,$id);
    }
    public static function monitor(\PDO $db,callable $log): int
    {
        $rows=$db->query('SELECT l.tenant_id,l.account_id FROM local_provider_settings l JOIN provider_accounts a USING(tenant_id,account_id) WHERE a.enabled=1 AND l.last_attempt+l.interval_seconds<=UNIX_TIMESTAMP()')->fetchAll(\PDO::FETCH_ASSOC);$failed=0;foreach($rows as $r)try{if(self::refresh($db,(string)$r['tenant_id'],(string)$r['account_id']))$log('Local provider '.$r['account_id'].' synchronized');}catch(\Throwable $e){$failed++;$log('Local provider '.$r['account_id'].' failed');}return $failed?1:0;
    }
}
