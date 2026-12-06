<?php
declare(strict_types=1);
namespace Climate;
require_once __DIR__.'/Measurements.php';
/** Admin-configured retrieval only; no executable mapping expressions or redirects. */
final class HttpProvider
{
    public static function settings(array $body): array
    {
        $url=$body['url']??''; $method=$body['method']??'GET'; $format=$body['format']??'auto';
        if(!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$url)||!in_array($method,['GET','POST'],true)||!in_array($format,['auto','json','xml'],true))throw new \InvalidArgumentException('Invalid HTTP request settings');
        $p=parse_url($url);if(!$p||!in_array($p['scheme']??'',['http','https'],true)||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D',$p['host']??''))throw new \InvalidArgumentException('Use an HTTP(S) URL with a DNS name or IPv4 address, without embedded credentials');
        if(str_ends_with($p['host'],'.')||str_contains($p['host'],'..'))throw new \InvalidArgumentException('Use a canonical DNS hostname');
        if(!filter_var($p['host'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&!preg_match('/[a-z]/i',$p['host']))throw new \InvalidArgumentException('Use canonical IPv4 or a DNS hostname');
        if(!filter_var($p['host'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/iD',$p['host']))throw new \InvalidArgumentException('Noncanonical IP addresses are prohibited');
        $port=$p['port']??($p['scheme']==='https'?443:80);if($port<1||$port>65535)throw new \InvalidArgumentException('Invalid port');
        if($method==='POST'&&($body['post_ack']??false)!==true)throw new \InvalidArgumentException('Confirm that POST is safe to repeat automatically');
        $payload=$body['body']??'';if(!is_string($payload)||strlen($payload)>32768||($method==='GET'&&$payload!==''))throw new \InvalidArgumentException('Invalid request body');
        $headers=$body['headers']??[];if(!is_array($headers)||count($headers)>20)throw new \InvalidArgumentException('Invalid request headers');$clean=[];
        foreach($headers as $k=>$v){if(!is_string($k)||!preg_match('/^[A-Za-z0-9-]{1,80}$/D',$k)||!is_string($v)||strlen($v)>4096||preg_match('/[\x00-\x1f\x7f]/',$v)||in_array(strtolower($k),['host','connection','content-length','transfer-encoding','upgrade','proxy-authorization','proxy-connection','expect','te','trailer','forwarded','x-forwarded-host','x-forwarded-for','x-original-url','x-rewrite-url'],true))throw new \InvalidArgumentException('Invalid or prohibited request header');$clean[strtolower($k)]=$v;}
        if($p['scheme']!=='https'&&array_diff(array_keys($clean),['accept','content-type']))throw new \InvalidArgumentException('Use HTTPS for credentials and custom headers');
        $maps=$body['mappings']??[];if(!is_array($maps)||!array_is_list($maps)||count($maps)>64)throw new \InvalidArgumentException('Maximum 64 mappings');$out=[];
        foreach($maps as $m){if(!is_array($m))throw new \InvalidArgumentException('Invalid mapping');$path=$m['path']??null;$name=$m['name']??null;$quantity=$m['quantity']??null;$factor=$m['factor']??1;$offset=$m['offset']??0;$timestamp=$m['timestamp_path']??'';$role=$m['role']??'';$forecast=$m['forecast']??false;$tilePrimary=$m['tile_primary']??null;if($tilePrimary!==null&&!is_bool($tilePrimary))throw new \InvalidArgumentException('Invalid tile preference');$valueMap=$m['value_map']??[];
            if(!is_string($path)||strlen($path)>512||!str_starts_with($path,'/')||!is_string($name)||trim($name)===''||strlen($name)>150||!is_string($quantity)||!isset(Measurements::QUANTITIES[$quantity])||!is_numeric($factor)||!is_numeric($offset)||!is_finite((float)$factor)||!is_finite((float)$offset)||abs((float)$factor)>1e12||abs((float)$offset)>1e12||!is_string($timestamp)||strlen($timestamp)>512||($timestamp!==''&&!str_starts_with($timestamp,'/'))||!is_string($role)||($role!==''&&(Measurements::ROLES[$role]??null)!==$quantity))throw new \InvalidArgumentException('Invalid measurement mapping');
            if(!is_bool($forecast)||!is_array($valueMap)||count($valueMap)>64)throw new \InvalidArgumentException('Invalid forecast or value map');
            foreach($valueMap as $k=>$v)if(strlen((string)$k)>128||(!is_int($v)&&!is_float($v))||!is_finite((float)$v))throw new \InvalidArgumentException('Value mappings must map text to finite numbers');
            if($forecast){if(count(array_keys(explode('/',$path),'*',true))!==1||count(array_keys(explode('/',$timestamp),'*',true))!==1)throw new \InvalidArgumentException('Forecast value and timestamp paths must each include exactly one array wildcard');}
            $key='http-'.substr(hash('sha256',json_encode([$path,$quantity,$role,(float)$factor,(float)$offset,$timestamp,$forecast,$valueMap],JSON_THROW_ON_ERROR)),0,40);$out[$key]=['key'=>$key,'path'=>$path,'name'=>trim($name),'quantity'=>$quantity,'factor'=>(float)$factor,'offset'=>(float)$offset,'timestamp_path'=>$timestamp,'role'=>$role,'forecast'=>$forecast,'value_map'=>$valueMap,'tile_primary'=>$tilePrimary];
        }
        return ['url'=>$url,'host'=>strtolower($p['host']),'port'=>$port,'method'=>$method,'format'=>$format,'headers'=>$clean,'body'=>$payload,'post_ack'=>$method==='POST','mappings'=>array_values($out)];
    }
    public static function allowedIp(string $ip,array $lan=[]): bool
    {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))return false;
        // Explicit RFC1918 addresses only; never loopback, link-local, metadata or reserved endpoints.
        $n=explode('.',$ip);$private=$n[0]==='10'||($n[0]==='172'&&(int)$n[1]>=16&&(int)$n[1]<=31)||($n[0]==='192'&&$n[1]==='168');
        if($private)return in_array($ip,$lan,true);
        if($n[0]==='0'||$n[0]==='127'||(int)$n[0]>=224||($n[0]==='100'&&(int)$n[1]>=64&&(int)$n[1]<=127)||($n[0]==='169'&&$n[1]==='254')||($n[0]==='198'&&in_array($n[1],['18','19'],true)))return false;
        return filter_var($ip,FILTER_VALIDATE_IP,defined('FILTER_FLAG_GLOBAL_RANGE')?FILTER_FLAG_GLOBAL_RANGE:(FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))!==false;
    }
    public static function fetch(array $s,array $lan=[]): array
    {
        $ips=filter_var($s['host'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)?[$s['host']]:gethostbynamel($s['host']);
        if(!$ips)throw new \DomainException('HTTP hostname could not be resolved');foreach($ips as $ip)if(!self::allowedIp($ip,$lan))throw new \DomainException('HTTP destination is not permitted; private LAN IPs require explicit administrator allowlisting');
        if(!function_exists('curl_init'))throw new \DomainException('PHP cURL extension unavailable');
        $c=curl_init($s['url']);$response='';$headers=[];foreach($s['headers'] as $k=>$v)$headers[]=$k.': '.$v;
        curl_setopt_array($c,[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_RESOLVE=>[$s['host'].':'.$s['port'].':'.$ips[0]],CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$headers,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$response){if(strlen($response)+strlen($chunk)>524288)return 0;$response.=$chunk;return strlen($chunk);}]);
        if($s['method']==='POST')curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$s['body']]);
        try{$ok=curl_exec($c);$code=(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE);if($ok===false||$code<200||$code>=300)throw new \DomainException('HTTP request failed'.($code?' (status '.$code.')':''));return self::parse($response,$s['format']);}finally{curl_close($c);}
    }
    public static function parse(string $response,string $format): array
    {
        if(strlen($response)>524288)throw new \DomainException('Response too large');if(str_starts_with($response,"\xEF\xBB\xBF"))$response=substr($response,3);$trim=ltrim($response);if($format==='auto')$format=str_starts_with($trim,'<')?'xml':'json';
        if($format==='json'){$data=json_decode($response,true,32,JSON_THROW_ON_ERROR);}
        else{
            // Python standard-library parser, no package or PHP XML extension required.
            $p=proc_open(['/usr/bin/python3','-I',__DIR__.'/../bin/http-xml.py'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);if(!is_resource($p))throw new \DomainException('XML parser unavailable');
            fwrite($pipes[0],$response);fclose($pipes[0]);$json=stream_get_contents($pipes[1],2097153);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);if($exit!==0||strlen($json)>2097152)throw new \DomainException('Invalid or unsupported XML response');$data=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        }
        if(!is_array($data))throw new \DomainException('Expected a JSON object/array or XML document');return $data;
    }
    public static function value(array $data,string $path): mixed
    {
        if(!str_starts_with($path,'/'))return null;foreach(explode('/',substr($path,1)) as $part){$part=str_replace(['~1','~0'],['/','~'],$part);if(!is_array($data)||!array_key_exists($part,$data))return null;$data=$data[$part];}return $data;
    }
    private static function readValue(array $data,array $m,int $now,bool $future=false): ?array
    {
        $raw=self::value($data,$m['path']);if(is_bool($raw))$raw=(int)$raw;
        if(is_scalar($raw)&&array_key_exists((string)$raw,$m['value_map']??[]))$raw=$m['value_map'][(string)$raw];
        if(!is_numeric($raw))return null;$at=$now;if($m['timestamp_path']!==''){$t=self::value($data,$m['timestamp_path']);if(is_numeric($t))$at=(int)$t;elseif(is_string($t)&&preg_match('/^\d{4}-\d{2}-\d{2}T.*(?:Z|[+-]\d{2}:\d{2})$/D',$t))$at=strtotime($t)?:0;else return null;}
        if($future&&($at<$now||$at>$now+14*86400))return null;
        $v=(float)$raw*$m['factor']+$m['offset'];try{Measurements::sample(['value'=>$v,'observed_at'=>$at],$m['quantity'],$future?max($now,$at):$now);}catch(\InvalidArgumentException $e){return null;}return ['key'=>$m['key'],'name'=>$m['name'],'quantity'=>$m['quantity'],'value'=>$v,'observed_at'=>$at,'role'=>$m['role']];
    }
    public static function metrics(array $data,array $maps,int $now): array
    {
        $result=[];foreach($maps as $m)if(empty($m['forecast'])){$value=self::readValue($data,$m,$now);if($value)$result[]=$value;}return $result;
    }
    public static function forecasts(array $data,array $maps,int $now): array
    {
        $out=[];foreach($maps as $m){if(empty($m['forecast']))continue;
            $parts=explode('/',$m['path']);$times=explode('/',$m['timestamp_path']);$vi=array_search('*',$parts,true);$ti=array_search('*',$times,true);
            $prefix=implode('/',array_slice($parts,0,$vi));$timePrefix=implode('/',array_slice($times,0,$ti));
            $rows=$prefix===''?$data:self::value($data,$prefix);$timestampRows=$timePrefix===''?$data:self::value($data,$timePrefix);
            if(!is_array($rows)||!array_is_list($rows)||!is_array($timestampRows)||!array_is_list($timestampRows)||count($rows)!==count($timestampRows))continue;
            $points=[];foreach(array_slice($rows,0,500) as $i=>$row){$copy=$m;$p=$parts;$t=$times;$p[$vi]=(string)$i;$t[$ti]=(string)$i;$copy['path']=implode('/',$p);$copy['timestamp_path']=implode('/',$t);$r=self::readValue($data,$copy,$now,true);if($r)$points[$r['observed_at']]=['at'=>$r['observed_at'],'value'=>$r['value']];}
            if($points){ksort($points,SORT_NUMERIC);$out[]=['name'=>$m['name'],'quantity'=>$m['quantity'],'role'=>$m['role'],'unit'=>Measurements::QUANTITIES[$m['quantity']]['unit'],'points'=>array_values($points)];}
        }return $out;
    }
    /** Redact common secret names and exact configured header/query/body values where possible. */
    public static function redact(mixed $v,array $secrets=[],int $depth=0): mixed
    {
        if($depth>30)return '[depth limit]';if(is_array($v)){foreach($v as $k=>&$x){if(preg_match('/password|passwd|secret|token|credential|authorization|cookie|api[-_]?key|pin[-_]?code|private[-_]?key|setup[-_]?code/i',(string)$k))$x='[redacted]';else $x=self::redact($x,$secrets,$depth+1);}unset($x);return $v;}
        if(is_string($v)){foreach($secrets as $s)if(is_string($s)&&$s!==''&&str_contains($v,$s))return '[redacted]';}return $v;
    }
    public static function redactedResponse(array $data,array $s): array
    {
        $secrets=array_values(array_diff_key($s['headers'],['accept'=>1,'content-type'=>1]));$query=[];parse_str((string)(parse_url($s['url'],PHP_URL_QUERY)??''),$query);foreach($query as $v)if(is_scalar($v))$secrets[]=(string)$v;
        foreach($secrets as $v)if(is_string($v)&&preg_match('/^(?:Bearer|Basic)\s+(.+)$/i',$v,$m))$secrets[]=$m[1];
        if($s['body']!==''){$secrets[]=$s['body'];$request=json_decode($s['body'],true);if(is_array($request))array_walk_recursive($request,static function($v)use(&$secrets){if(is_string($v)&&$v!=='')$secrets[]=$v;});}return self::redact($data,$secrets);
    }
}
