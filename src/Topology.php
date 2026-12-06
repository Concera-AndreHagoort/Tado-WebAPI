<?php
declare(strict_types=1);
namespace Climate;

require_once __DIR__.'/HapInventory.php';
require_once __DIR__.'/TopologyLayout.php';

/** A tenant-owned configuration document. External observations never overwrite it. */
final class Topology
{
    const PARENTS=['home'=>[], 'floor'=>['home'], 'room'=>['home','floor'], 'zone'=>['home','floor'], 'installation'=>['home','floor','room'], 'device'=>['home','floor','room','installation']];
    public static function empty(): array {return ['nodes'=>[], 'links'=>[]];}
    public static function read(\PDO $db,string $tenant,bool $lock=false): array {
        $q=$db->prepare('SELECT revision,topology_json FROM climate_topology WHERE tenant_id=?'.($lock?' FOR UPDATE':''));$q->execute([$tenant]);$r=$q->fetch(\PDO::FETCH_ASSOC);
        return $r ? ['revision'=>(int)$r['revision']]+json_decode($r['topology_json'],true,32,JSON_THROW_ON_ERROR) : ['revision'=>0]+self::empty();
    }
    private static function name(mixed $v): string {
        if(!is_string($v)||trim($v)===''||strlen($v)>150||preg_match('/[\x00-\x1f\x7f]/',$v))throw new \InvalidArgumentException('Invalid name (1-150 bytes)');return trim($v);
    }
    private static function id(): string {return bin2hex(random_bytes(16));}
    private static function find(array $doc,mixed $id): array {
        foreach($doc['nodes'] as $n)if($n['id']===$id)return $n;throw new \InvalidArgumentException('Unknown topology entity');
    }
    private static function parent(array $doc,string $type,mixed $parent): ?string {
        if($parent===null||$parent===''){if(!in_array($type,['home','device'],true))throw new \InvalidArgumentException('Select a location');return null;}
        if(!in_array(self::find($doc,$parent)['type'],self::PARENTS[$type],true))throw new \InvalidArgumentException('Invalid parent for '.$type);return $parent;
    }
    private static function add(array &$doc,string $type,string $name,?string $parent,?string $source=null): string {
        if($source!==null)foreach($doc['nodes'] as $n)if($n['source']===$source)return $n['id'];
        if(count($doc['nodes'])>=2000)throw new \InvalidArgumentException('Topology entity limit reached');
        $id=self::id();$doc['nodes'][]=['id'=>$id,'type'=>$type,'name'=>$name,'parent'=>$parent,'source'=>$source];return $id;
    }
    private static function link(array &$doc,string $kind,string $from,string $to,string $role='',int $priority=200,?int $maxAge=null): void {
        foreach($doc['links'] as &$l)if($l['kind']===$kind&&$l['from']===$from&&$l['to']===$to&&$l['role']===$role){$l['priority']=$priority;$l['max_age_seconds']=$maxAge;return;}unset($l);
        if(count($doc['links'])>=10000)throw new \InvalidArgumentException('Topology assignment limit reached');
        $doc['links'][]=['id'=>self::id(),'kind'=>$kind,'from'=>$from,'to'=>$to,'role'=>$role,'priority'=>$priority,'max_age_seconds'=>$maxAge];
    }
    /** Human-readable provider model; unknown model identifiers stay visible. */
    public static function deviceTypeLabel(?string $type): string {
        return ['IB01'=>'Internet Bridge','BR02'=>'Extension Kit','SU02'=>'Smart Thermostat','SU02B'=>'Smart Thermostat','RU02'=>'Room Unit','VA02'=>'Radiator Thermostat','ST01'=>'Smart Thermostat','SRT01'=>'Radiator Thermostat','WR01'=>'Wireless Receiver','WR02'=>'Wireless Receiver'][$type??'']??($type?:'Unknown device');
    }
    /** Discovery is independent of Cloud membership. No raw HomeKit credentials are exposed. */
    public static function discovery(array $homes,array $hap,?int $now=null): array {
        $devices=[];
        foreach(HapInventory::devices($hap,$now??time()) as $d)$devices[$d['serial']]=$d;
        foreach($homes as $h)foreach($h['devices']??[] as $d){
            $serial=$d['serial']??null;if(!is_string($serial)||$serial==='')continue;
            $devices[$serial]??=['serial'=>$serial,'name'=>$serial,'cloud'=>false,'hap'=>false,'observed_at'=>null,'temperature'=>null,'humidity'=>null,'fresh'=>false,'control_enabled'=>false,'hap_sources'=>[]];
            $devices[$serial]['cloud']=true;
            $type=is_string($d['type']??null)?$d['type']:null;
            $suffix=self::deviceTypeLabel($type).' '.$serial;
            $homeName=($h['name']??'')!==''?$h['name']:'Home '.($h['id']??'');
            $zones=array_values(array_filter(array_column($d['zones']??[],'name'),static fn($name)=>is_string($name)&&$name!==''));
            foreach($zones?:[null] as $zone){$path=implode(' / ',array_filter(['Tado-Cloud-API',$homeName,$zone,$suffix],static fn($part)=>$part!==null&&$part!==''));$devices[$serial]['provider_paths'][$path]=$path;}

            $devices[$serial]['cloud_homes'][(string)$h['id']]=['id'=>(string)$h['id'],'name'=>$h['name']??''];
            foreach($d['zones']??[] as $z)if(is_string($z['name']??null))$devices[$serial]['cloud_zones'][$z['name']]=$z['name'];
            if(is_string($d['type']??null))$devices[$serial]['device_type']=$d['type'];
            foreach(['online','battery','battery_powered','cloud_home_bridges','connection_at','room_name','zones','bridge_association'] as $key)if(isset($d[$key]))$devices[$serial][$key]=$d[$key];
            $devices[$serial]['name']=$d['name']??$d['room_name']??(count($d['zones']??[])===1?($d['zones'][0]['name']??$devices[$serial]['name']??$serial):($devices[$serial]['name']??$serial));
            if($devices[$serial]['name']===$serial&&($d['type']??'')==='IB01')$devices[$serial]['name']='Internet Bridge · '.($h['name']??'');
        }
        ksort($devices,SORT_STRING);
        foreach($devices as &$d){
            $d['cloud_homes']=array_values($d['cloud_homes']??[]);
            $d['cloud_home']=implode(', ',array_column($d['cloud_homes'],'name'));
            $d['cloud_zones']=array_values($d['cloud_zones']??[]);
            $type=is_string($d['device_type']??null)?$d['device_type']:null;
            $d['device_type_label']=self::deviceTypeLabel($type);
            foreach($d['hap_sources']??[] as $source){$bridge=($source['provider_name']??null)?: (($source['bridge_name']??null)?: (($source['bridge_serial']??null)?: (($source['bridge_id']??null)?:'Unknown bridge')));$path=(!empty($d['standalone_hap'])?'HAP / ':'Tado-HAP / ').$bridge.' / '.$d['device_type_label'].' '.($d['physical_serial']??$d['serial']);$d['provider_paths'][$path]=$path;}
            $d['provider_paths']=array_values($d['provider_paths']??[]);
            if(empty($d['name'])||$d['name']===$d['serial'])$d['name']=$d['device_type_label'];
        }unset($d);
        return array_values($devices);
    }
    /** Configured labels do not imply a provider home membership or control permission. */
    public static function labelDevices(array $devices,array $doc): array {
        $nodes=array_column($doc['nodes'],null,'id');$bySource=[];
        foreach($nodes as $n)if(is_string($n['source']??null))$bySource[$n['source']]=$n;
        foreach($devices as &$d){
            $n=$bySource['tado-serial:'.$d['serial']]??null;$d['configured']=is_array($n);$location=[];$seen=[];
            if($n){$d['name']=$n['name'];$parent=$n['parent'];
                while($parent!==null&&isset($nodes[$parent])&&!isset($seen[$parent])){$seen[$parent]=true;array_unshift($location,$nodes[$parent]['name']);$parent=$nodes[$parent]['parent'];}
            }
            $d['location']=$location;
        }unset($d);return $devices;
    }
    /** Resolve explicit sources plus ancestors and installations serving the consumer. Local assignments win. */
    public static function sources(array $doc,string $id,array $channels,int $now): array {
        $node=self::find($doc,$id);$scopes=[$id=>0];$p=$node['parent'];$depth=1;
        while($p!==null){$scopes[$p]=$depth++;$p=self::find($doc,$p)['parent'];}
        $types=array_column($doc['nodes'],'type','id');
        // Zone memberships first, then installations that serve those zones or locations.
        foreach(['zone','installation'] as $type)foreach($doc['links'] as $l)if($l['kind']==='serves'&&isset($scopes[$l['to']])&&($types[$l['from']]??null)===$type){
            $distance=1+$scopes[$l['to']];$scopes[$l['from']]=min($scopes[$l['from']]??PHP_INT_MAX,$distance);
        }
        $byId=[];foreach($channels as $c)$byId[(string)$c['id']]=$c;$result=[];
        foreach($doc['links'] as $l){if($l['kind']!=='channel'||!isset($scopes[$l['to']],$byId[$l['from']]))continue;
            $c=$byId[$l['from']];$at=$c['observed_at']??null;$age=$l['max_age_seconds']??$c['max_age_seconds']??300;
            $result[$l['role']][]=['channel_id'=>$l['from'],'name'=>$c['name'],'value'=>$c['latest_value']??null,'unit'=>$c['unit']??null,'observed_at'=>$at,'fresh'=>$at!==null&&$at<=$now&&$now-$at<=$age&&is_numeric($c['latest_value']??null),'scope'=>$l['to'],'distance'=>$scopes[$l['to']],'priority'=>$l['priority']];
        }
        foreach($result as &$rows){usort($rows,static fn($a,$b)=>($b['fresh']<=>$a['fresh'])?:($a['distance']<=>$b['distance'])?:($a['priority']<=>$b['priority'])?:strcmp($a['channel_id'],$b['channel_id']));$seen=[];$rows=array_values(array_filter($rows,static function($r)use(&$seen){if(isset($seen[$r['channel_id']]))return false;$seen[$r['channel_id']]=true;return true;}));}unset($rows);return $result;
    }
    /** Native provider readings are advisory and only linked explicitly or directly located here. */
    public static function observations(array $doc,string $id,array $homes,array $hap,int $now): array {
        $n=self::find($doc,$id);$selected=[$id=>true];
        foreach($doc['nodes'] as $row)if($row['parent']===$id&&$row['type']==='device')$selected[$row['id']]=true;
        foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['to']===$id)$selected[$l['from']]=true;
        $zones=[];foreach($homes as $h)foreach($h['zones']??[] as $z)$zones['tado-zone:'.$z['id']]=[$z,$h];
        $devices=[];foreach(self::discovery($homes,$hap,$now) as $d)$devices['tado-serial:'.$d['serial']]=$d;
        $out=[];foreach($doc['nodes'] as $row){if(!isset($selected[$row['id']])||!$row['source'])continue;$key=$row['source'];
            if(isset($zones[$key])){[$z,$h]=$zones[$key];$at=strtotime((string)($z['temperature_at']??''));$fresh=$at!==false&&$at<=$now&&$now-$at<=300&&($h['provider_enabled']??true)&&($z['connectivity']??null)==='ONLINE'&&empty($z['temperature_retained']);$out[]=['name'=>$row['name'],'source'=>'Tado Cloud','temperature'=>$z['temperature']??null,'humidity'=>$z['humidity']??null,'target_temperature'=>$z['target_temperature']??null,'observed_at'=>$at===false?null:$at,'fresh'=>$fresh];}
            elseif(isset($devices[$key])){$d=$devices[$key];$out[]=['name'=>$row['name'],'source'=>$d['hap']?'Tado HAP':'Tado Cloud','temperature'=>$d['temperature'],'humidity'=>$d['humidity'],'target_temperature'=>null,'observed_at'=>$d['observed_at'],'fresh'=>$d['fresh']];}
            elseif(str_starts_with($key,'tado-zone:')||str_starts_with($key,'tado-serial:'))$out[]=['name'=>$row['name'],'source'=>'Provider not currently discovered','temperature'=>null,'humidity'=>null,'target_temperature'=>null,'observed_at'=>null,'fresh'=>false];
        }return $out;
    }
    /** Import names/identity only; no control permission or sensor value is copied. */
    public static function import(array $doc,array $homes,array $hap=[]): array {
        foreach($homes as $h){
            $home=self::add($doc,'home',self::name($h['name']?:'Tado home '.$h['id']),null,'tado-home:'.$h['id']);$zones=[];
            foreach($h['zones']??[] as $z){
                $zone=self::add($doc,'zone',self::name($z['name']),$home,'tado-zone:'.$z['id']);$zones[$z['id']]=$zone;
            }
            foreach($h['devices']??[] as $d){
                if(!is_string($d['serial']??null)||$d['serial']==='')continue;
                $device=self::add($doc,'device',self::name($d['serial']),$home,'tado-serial:'.$d['serial']);
                foreach($d['zones']??[] as $z)if(isset($zones[$z['id']]))self::link($doc,'serves',$device,$zones[$z['id']]);
            }
        }
        foreach($hap as $d){if(!is_string($d['serial']??null)||$d['serial']==='')continue;self::add($doc,'device',self::name($d['serial']),null,'tado-serial:'.$d['serial']);}
        return $doc;
    }
    public static function change(array $doc,array $body,array $channels=[],array $homes=[],array $hap=[]): array {
        $op=$body['op']??null;
        if($op==='import')return self::import($doc,$homes,$hap);
        if($op==='add'){
            $type=$body['type']??'';if(!is_string($type)||!array_key_exists($type,self::PARENTS))throw new \InvalidArgumentException('Invalid type');
            self::add($doc,$type,self::name($body['name']??null),self::parent($doc,$type,$body['parent']??null));
        }elseif($op==='edit'){
            $n=self::find($doc,$body['id']??null);$parent=self::parent($doc,$n['type'],$body['parent']??null);
            foreach($doc['nodes'] as &$row)if($row['id']===$n['id']){$row['name']=self::name($body['name']??null);$row['parent']=$parent;}unset($row);
        }elseif($op==='group_home'){
            $n=self::find($doc,$body['id']??null);$parent=self::find($doc,$body['parent']??null);
            if($n['type']!=='home'||!str_starts_with($n['source']??'','tado-home:')||$parent['type']!=='home'||$parent['id']===$n['id'])throw new \InvalidArgumentException('Select an imported home and another home');
            foreach($doc['nodes'] as $child)if($child['parent']===$n['id']&&!in_array('floor',self::PARENTS[$child['type']],true))throw new \InvalidArgumentException('Move incompatible child locations first');
            foreach($doc['nodes'] as &$row)if($row['id']===$n['id']){$row['type']='floor';$row['parent']=$parent['id'];$row['name']=self::name($body['name']??$row['name']);}unset($row);
        }elseif($op==='delete'){
            $n=self::find($doc,$body['id']??null);foreach($doc['nodes'] as $r)if($r['parent']===$n['id'])throw new \InvalidArgumentException('Move child entities first');
            foreach($doc['links'] as $l)if($l['from']===$n['id']||$l['to']===$n['id'])throw new \InvalidArgumentException('Remove assignments first');
            $doc['nodes']=array_values(array_filter($doc['nodes'],static fn($r)=>$r['id']!==$n['id']));
        }elseif($op==='link'){
            $kind=$body['kind']??null;$to=self::find($doc,$body['to']??null);$from=$body['from']??null;
            if(!is_string($from)||$from===$to['id'])throw new \InvalidArgumentException('Invalid source');
            if(!in_array($to['type'],['home','floor','room','zone','installation'],true))throw new \InvalidArgumentException('Invalid consumer');
            if($kind==='channel'){
                if(!isset($channels[$from]))throw new \InvalidArgumentException('Unknown measurement channel');
                $role=$body['role']??'';if(!is_string($role)||!preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$role))throw new \InvalidArgumentException('Invalid measurement role');
                $quantity=$channels[$from];
                if(isset(Measurements::ROLES[$role])&&Measurements::ROLES[$role]!==$quantity)throw new \InvalidArgumentException('Measurement role incompatible with quantity');
                foreach($doc['links'] as $l)if($l['kind']==='channel'&&$l['role']===$role&&isset($channels[$l['from']])&&$channels[$l['from']]!==$quantity)throw new \InvalidArgumentException('Sources of the same role must have the same quantity');
                $priority=$body['priority']??200;$age=$body['max_age_seconds']??null;
                if(!is_int($priority)||$priority<1||$priority>1000||($age!==null&&(!is_int($age)||$age<1||$age>86400)))throw new \InvalidArgumentException('Invalid priority or freshness');
                self::link($doc,$kind,$from,$to['id'],$role,$priority,$age);
            }elseif($kind==='serves'){
                $n=self::find($doc,$from);if(!in_array($n['type'],['device','installation','zone'],true))throw new \InvalidArgumentException('Invalid service source');
                if($n['type']==='zone'&&!in_array($to['type'],['room','floor','home'],true))throw new \InvalidArgumentException('A zone serves a physical location');
                if($n['type']==='installation'&&$to['type']==='installation')throw new \InvalidArgumentException('Installation nesting is not supported');
                self::link($doc,$kind,$from,$to['id']);
            }else throw new \InvalidArgumentException('Invalid assignment type');
        }elseif($op==='unlink'){
            $id=$body['id']??null;$before=count($doc['links']);$doc['links']=array_values(array_filter($doc['links'],static fn($r)=>$r['id']!==$id));if(count($doc['links'])===$before)throw new \InvalidArgumentException('Unknown assignment');
        }else throw new \InvalidArgumentException('Unknown topology operation');
        return $doc;
    }
    public static function mutate(\PDO $db,string $tenant,array $body,array $auditContext,array $channels=[],array $homes=[],array $hap=[]): array {
        $db->beginTransaction();try{
            $q=$db->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');$q->execute([$tenant]);if(!$q->fetchColumn())throw new \InvalidArgumentException('Unknown tenant');
            $doc=self::read($db,$tenant,true);if(($body['revision']??null)!==$doc['revision'])throw new AccountException(409,'Topology changed; reload and retry');
            $revision=$doc['revision']+1;unset($doc['revision']);$before=$doc;
            if(($doc['layout_version']??0)===1&&!str_starts_with((string)($body['op']??''),'physical_'))throw new \InvalidArgumentException('Use physical topology operations for this layout');$doc=str_starts_with((string)($body['op']??''),'physical_')?TopologyLayout::change($doc,$body,array_merge(self::discovery($homes,$hap),class_exists(LocalProviders::class)?LocalProviders::devices($db,$tenant):[]),$channels,$homes):self::change($doc,$body,$channels,$homes,$hap);
            $json=json_encode($doc,JSON_THROW_ON_ERROR);if(strlen($json)>4000000)throw new \InvalidArgumentException('Topology too large');
            $db->prepare('INSERT INTO climate_topology(tenant_id,revision,topology_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),topology_json=VALUES(topology_json)')->execute([$tenant,$revision,$json]);
            require_once __DIR__.'/Audit.php';
            $old=['revision'=>$revision-1,'operation'=>$body['op']];$new=['revision'=>$revision,'operation'=>$body['op']];
            foreach(['nodes','links'] as $kind){
                $a=array_column($before[$kind],null,'id');$b=array_column($doc[$kind],null,'id');
                $old[$kind]=array_values(array_filter($a,static fn($r)=>!isset($b[$r['id']])||$b[$r['id']]!==$r));
                $new[$kind]=array_values(array_filter($b,static fn($r)=>!isset($a[$r['id']])||$a[$r['id']]!==$r));
            }
            foreach([['before'=>$before,'event'=>&$old],['before'=>$doc,'event'=>&$new]] as &$snapshot){
                $names=array_column($snapshot['before']['nodes'],'name','id');
                foreach($snapshot['event']['links'] as &$link){
                    $link['from_name']=$names[$link['from']]??('Channel '.$link['from']);
                    $link['to_name']=$names[$link['to']]??$link['to'];
                }unset($link);
            }unset($snapshot);
            Audit::record($db,$tenant,'','topology','configuration','topology_change','applied',$auditContext,$old,$new);
            $db->commit();return ['revision'=>$revision]+$doc;
        }catch(\Throwable $e){$db->rollBack();throw $e;}
    }
    /** Explicit historical import: latest nonempty snapshot per home within seven days, bounded reads. */
    public static function historicalHomes(\PDO $db,string $tenant): array {
        $q=$db->prepare('SELECT DISTINCT home_id FROM monitoring_home_samples WHERE tenant_id=? AND observed_at>=? LIMIT 100');$since=time()-604800;$q->execute([$tenant,$since]);$ids=$q->fetchAll(\PDO::FETCH_COLUMN);$out=[];
        $q=$db->prepare("SELECT inventory_json FROM monitoring_home_samples WHERE tenant_id=? AND home_id=? AND observed_at>=? AND CASE WHEN JSON_VALID(inventory_json) THEN (COALESCE(JSON_LENGTH(JSON_EXTRACT(inventory_json,'$.homes[0].zones')),0)>0 OR COALESCE(JSON_LENGTH(JSON_EXTRACT(inventory_json,'$.homes[0].devices')),0)>0) ELSE FALSE END ORDER BY observed_at DESC LIMIT 1");
        foreach($ids as $id){$q->execute([$tenant,$id,$since]);while($r=$q->fetchColumn()){$d=json_decode($r,true);foreach($d['homes']??[] as $h)if((string)$h['id']===(string)$id&&(!empty($h['zones'])||!empty($h['devices']))){$out[]=$h;break 2;}}$q->closeCursor();}
        return $out;
    }
}
