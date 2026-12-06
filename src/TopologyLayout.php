<?php
declare(strict_types=1);
namespace Climate;

/** Physical location editor. Provider identities remain separate from physical locations. */
final class TopologyLayout
{
    private static function id(): string {return bin2hex(random_bytes(16));}
    private static function find(array $doc,mixed $id): array {
        foreach($doc['nodes'] as $n)if($n['id']===$id)return $n;
        throw new \InvalidArgumentException('Unknown topology entry');
    }
    private static function name(mixed $v): string {
        if(!is_string($v)||trim($v)===''||strlen($v)>150||preg_match('/[\x00-\x1f\x7f]/',$v))throw new \InvalidArgumentException('Invalid name');return trim($v);
    }
    private static function location(array $doc,mixed $id,bool $allowFloor=false): array {
        $n=self::find($doc,$id);if(!in_array($n['type'],$allowFloor?['home','floor','room']:['home','room'],true))throw new \InvalidArgumentException('Only Internet Bridges may be assigned to floors; select a home or room');return $n;
    }
    private static function bridge(mixed $type): bool {
        return is_string($type)&&in_array(strtolower(trim($type)),['ib01','internet bridge','tado internet bridge'],true);
    }
    /** Only provider-reported type, never a user-editable name, permits floor assignment. */
    private static function rememberDeviceType(array &$doc,string $id,array $discovery): bool {
        $bySerial=array_column($discovery,null,'serial');
        foreach($doc['nodes'] as &$n)if($n['id']===$id){
            $source=$n['source']??'';$serial=str_starts_with($source,'tado-serial:')?substr($source,12):null;
            $type=$serial!==null?($bySerial[$serial]['device_type']??null):null;
            if(is_string($type)&&$type!=='')$n['provider_device_type']=$type;
            return self::bridge($n['provider_device_type']??null);
        }
        return false;
    }
    private static function add(array &$doc,string $type,string $name,?string $parent,?string $source=null,?string $id=null): string {
        if(count($doc['nodes'])>=2000)throw new \InvalidArgumentException('Topology entity limit reached');
        $id??=self::id();$doc['nodes'][]=['id'=>$id,'type'=>$type,'name'=>$name,'parent'=>$parent,'source'=>$source];return $id;
    }
    private static function link(array &$doc,string $from,string $to,?string $id=null): void {
        foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['from']===$from&&$l['to']===$to)return;
        if(count($doc['links'])>=10000)throw new \InvalidArgumentException('Topology assignment limit reached');
        $doc['links'][]=['id'=>$id??self::id(),'kind'=>'serves','from'=>$from,'to'=>$to,'role'=>'','priority'=>200,'max_age_seconds'=>null];
    }
    private static function deterministic(string $kind,string $id): string {return substr(hash('sha256','layout31:'.$kind.':'.$id),0,32);}
    private static function floor(array &$doc,string $home): string {
        $id=self::deterministic('floor',$home);
        foreach($doc['nodes'] as $n)if($n['id']===$id)return $id;
        return self::add($doc,'floor','Rooms',$home,null,$id);
    }
    /** Normalize deterministically on read; persist only with a revision-checked write. Retain the old document. */
    public static function normalize(array $doc): array {
        if(($doc['layout_version']??0)===1)return $doc;
        $doc['layout_version']=1;$doc['legacy_layout']=['nodes'=>$doc['nodes'],'links'=>$doc['links']];
        $types=array_column($doc['nodes'],'type','id');$zoneRooms=[];$review=[];
        foreach($doc['nodes'] as $i=>$n){
            if($n['type']==='room'&&($types[$n['parent']]??null)==='home')$doc['nodes'][$i]['parent']=self::floor($doc,$n['parent']);
        }
        foreach($doc['legacy_layout']['nodes'] as $n)if($n['type']==='zone'){
            $targets=[];foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['from']===$n['id']&&($types[$l['to']]??null)==='room')$targets[]=$l['to'];
            if(!$targets){$parent=$n['parent'];if(($types[$parent]??null)==='home')$parent=self::floor($doc,$parent);
                if(($types[$n['parent']]??null)==='home'||($types[$parent]??null)==='floor'){
                    $matches=array_values(array_filter($doc['nodes'],static fn($r)=>$r['type']==='room'&&$r['parent']===$parent&&$r['name']===$n['name']));
                    if(count($matches)===1)$targets=[$matches[0]['id']];
                    else $targets=[self::add($doc,'room',$n['name'],$parent,null,self::deterministic('room',$n['id']))];
                }
            }
            $zoneRooms[$n['id']]=$targets;
            foreach($targets as $target)self::link($doc,$n['id'],$target,self::deterministic('zone-link',$n['id'].':'.$target));
        }
        $types=array_column($doc['nodes'],'type','id');
        foreach($doc['legacy_layout']['nodes'] as $n)if($n['type']==='device'){
            $targets=[];
            foreach($doc['legacy_layout']['links'] as $l)if($l['kind']==='serves'&&$l['from']===$n['id']){
                if(in_array($types[$l['to']]??null,['home','room'],true))$targets[]=$l['to'];
                elseif(isset($zoneRooms[$l['to']]))$targets=array_merge($targets,$zoneRooms[$l['to']]);
                else $review[]='Review legacy device assignment: '.$n['name'].' (previous target '.$l['to'].')';
            }
            if(($types[$n['parent']]??null)==='room'||(!$targets&&($types[$n['parent']]??null)==='home'))$targets[]=$n['parent'];
            elseif($n['parent']!==null)$review[]='Review legacy device location: '.$n['name'];
            foreach($doc['nodes'] as &$row)if($row['id']===$n['id'])$row['parent']=null;unset($row);
            foreach(array_unique($targets) as $target)self::link($doc,$n['id'],$target,self::deterministic('device-link',$n['id'].':'.$target));
            // Legacy device links to provider zones are replaced by physical room links; original retained above.
            $doc['links']=array_values(array_filter($doc['links'],static fn($l)=>!($l['kind']==='serves'&&$l['from']===$n['id']&&!in_array($types[$l['to']]??null,['home','room'],true))));
        }
        foreach($doc['legacy_layout']['nodes'] as $n)if($n['type']==='installation')$review[]='Legacy installation retained: '.$n['name'];
        foreach($doc['legacy_layout']['links'] as $l)if($l['kind']==='channel'&&!in_array($types[$l['to']]??null,['home','room'],true)){
            $targets=$zoneRooms[$l['to']]??[];
            if(count($targets)===1){foreach($doc['links'] as &$current)if($current['id']===$l['id'])$current['to']=$targets[0];unset($current);}
            else{$review[]='Review measurement channel '.$l['from'].' (previous location '.$l['to'].')';$doc['links']=array_values(array_filter($doc['links'],static fn($row)=>$row['id']!==$l['id']));}
        }
        $doc['layout_review']=array_values(array_unique($review));return $doc;
    }
    public static function view(array $doc,array $discovery,array $channels): array {
        $doc=self::normalize($doc);$bySerial=array_column($discovery,null,'serial');$devices=[];$nodes=array_column($doc['nodes'],null,'id');
        foreach($doc['nodes'] as $n)if($n['type']==='device'){
            $serial=str_starts_with($n['source']??'','tado-serial:')?substr($n['source'],12):null;
            $d=$serial!==null?($bySerial[$serial]??['serial'=>$serial,'name'=>$serial,'cloud'=>false,'hap'=>false,'fresh'=>false]):['serial'=>null,'name'=>$n['name'],'cloud'=>false,'hap'=>false,'fresh'=>false];
            if($serial!==null)unset($bySerial[$serial]);
            if($n['name']!==$serial)$d['name']=$n['name'];
            $d['device_type']=$d['device_type']??$n['provider_device_type']??null;
            $d['device_type_label']=$d['device_type_label']??Topology::deviceTypeLabel($d['device_type']);
            $d['can_assign_floor']=self::bridge($d['device_type']);
            $d['id']=$n['id'];$d['assignments']=[];
            foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['from']===$n['id']&&in_array($nodes[$l['to']]['type']??null,['home','floor','room'],true))$d['assignments'][]=$l['to'];
            $devices[]=$d;
        }
        foreach($bySerial as $serial=>$d){$d['id']='serial:'.$serial;$d['assignments']=[];$d['can_assign_floor']=self::bridge($d['device_type']??null);$devices[]=$d;}
        return ['revision'=>$doc['revision']??0,'nodes'=>array_values(array_filter($doc['nodes'],static fn($n)=>in_array($n['type'],['home','floor','room'],true))), 'devices'=>$devices,'channels'=>$channels,'links'=>$doc['links'],'review'=>$doc['layout_review']??[]];
    }
    private static function device(array &$doc,mixed $id,array $discovery): string {
        if(!is_string($id))throw new \InvalidArgumentException('Invalid device');
        if(str_starts_with($id,'serial:')){
            $serial=substr($id,7);$d=array_column($discovery,null,'serial')[$serial]??null;
            if(!$d)throw new \InvalidArgumentException('Device not discovered');
            foreach($doc['nodes'] as $n)if($n['type']==='device'&&$n['source']==='tado-serial:'.$serial)return $n['id'];
            return self::add($doc,'device',self::name($serial),null,'tado-serial:'.$serial);
        }
        if(self::find($doc,$id)['type']!=='device')throw new \InvalidArgumentException('Not a device');return $id;
    }
    private static function removeAssignment(array &$doc,string $id,?string $from): void {
        $types=array_column($doc['nodes'],'type','id');
        $doc['links']=array_values(array_filter($doc['links'],static fn($l)=>!($l['kind']==='serves'&&$l['from']===$id&&in_array($types[$l['to']]??null,['home','floor','room'],true)&&($from===null||$l['to']===$from))));
    }
    public static function change(array $doc,array $body,array $discovery,array $channels,array $homes=[]): array {
        $doc=self::normalize($doc);$op=$body['op'];
        if($op==='physical_import_rooms'){
            $floor=self::find($doc,$body['id']??null);if($floor['type']!=='floor')throw new \InvalidArgumentException('Choose a floor');
            $home=null;foreach($homes as $h)if((string)$h['id']===($body['home_id']??null)){$home=$h;break;}
            if(!$home||!($home['provider_enabled']??true))throw new \InvalidArgumentException('Provider home unavailable');
            $rooms=[];
            foreach($home['zones']??[] as $z){
                $source='tado-zone:'.$z['id'];$zone=null;
                foreach($doc['nodes'] as $n)if($n['source']===$source){$zone=$n['id'];break;}
                if($zone===null)$zone=self::add($doc,'zone',self::name($z['name']),$floor['id'],$source);
                $room=null;foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['from']===$zone){$candidate=self::find($doc,$l['to']);if($candidate['type']==='room'){$room=$candidate['id'];break;}}
                if($room===null){$matches=array_values(array_filter($doc['nodes'],static fn($n)=>$n['type']==='room'&&$n['parent']===$floor['id']&&$n['name']===$z['name']));
                    $room=count($matches)===1?$matches[0]['id']:self::add($doc,'room',self::name($z['name']),$floor['id']);self::link($doc,$zone,$room);
                }
                $rooms[$z['id']]=$room;
            }
            foreach($home['devices']??[] as $d){if(empty($d['serial']))continue;
                $targets=[];foreach($d['zones']??[] as $z)if(isset($rooms[$z['id']]))$targets[]=$rooms[$z['id']];if(!$targets)continue;
                $id=self::device($doc,'serial:'.$d['serial'],$discovery);
                $has=false;foreach($doc['links'] as $l)if($l['kind']==='serves'&&$l['from']===$id){$has=true;break;}if(!$has)foreach(array_unique($targets) as $to)self::link($doc,$id,$to);
            }return $doc;
        }
        if(in_array($op,['physical_assign','physical_unassign','physical_device_name'],true)){
            $id=self::device($doc,$body['id']??null,$discovery);
            if($op==='physical_device_name'){foreach($doc['nodes'] as &$n)if($n['id']===$id)$n['name']=self::name($body['name']??null);unset($n);return $doc;}
            $bridge=self::rememberDeviceType($doc,$id,$discovery);
            $from=$body['from']??null;if($from!==null)self::location($doc,$from,true);
            if($op==='physical_unassign'){self::removeAssignment($doc,$id,$from);return $doc;}
            $location=self::location($doc,$body['to']??null,$bridge);$source=self::find($doc,$id)['source']??'';if(str_starts_with($source,'tado-serial:homey-')&&$location['type']!=='home')throw new \InvalidArgumentException('P1 meters can only be assigned to a home');$to=$location['id'];if($from!==null)self::removeAssignment($doc,$id,$from);self::link($doc,$id,$to);return $doc;
        }
        if($op==='physical_channel' || $op==='physical_channel_remove'){
            if($op==='physical_channel')self::location($doc,$body['to']??null);
            $body['op']=$op==='physical_channel'?'link':'unlink';
            return Topology::change($doc,$body,$channels);
        }
        if($op==='physical_add'){
            $type=$body['type']??null;$parent=$body['parent']??null;
            self::validateParent($doc,$type,$parent);self::add($doc,$type,self::name($body['name']??null),$parent);return $doc;
        }
        $n=self::find($doc,$body['id']??null);$id=$n['id'];$type=$n['type'];
        if(!in_array($type,['home','floor','room'],true))throw new \InvalidArgumentException('Not a physical location');
        if($op==='physical_edit'||$op==='physical_move'){
            $parent=$body['parent']??null;self::validateParent($doc,$type,$parent);$before=$body['before']??null;
            if($before!==null){$s=self::find($doc,$before);if($s['type']!==$type||$s['parent']!==$parent||$before===$id)throw new \InvalidArgumentException('Invalid sort destination');}
            $n['parent']=$parent;if($op==='physical_edit')$n['name']=self::name($body['name']??null);
            if($op==='physical_edit'){foreach($doc['nodes'] as &$r)if($r['id']===$id)$r=$n;unset($r);return $doc;}
            $doc['nodes']=array_values(array_filter($doc['nodes'],static fn($r)=>$r['id']!==$id));$pos=count($doc['nodes']);if($before!==null)foreach($doc['nodes'] as $i=>$r)if($r['id']===$before){$pos=$i;break;}array_splice($doc['nodes'],$pos,0,[$n]);$orders=[];foreach($doc['nodes'] as &$r)if(in_array($r['type'],['home','floor','room'],true)){$key=$r['parent']??'';$r['order']=$orders[$key]??0;$orders[$key]=$r['order']+1;}unset($r);return $doc;
        }
        if($op==='physical_duplicate'){
            if($type==='home')throw new \InvalidArgumentException('Duplicate a floor or room');
            $copy=self::add($doc,$type,self::name($body['name']??null),$n['parent']);$map=[];
            if($type==='room'||$type==='floor')$map[$id]=$copy;
            if($type==='floor'&&($body['rooms']??false)===true){foreach($doc['nodes'] as $r)if($r['type']==='room'&&$r['parent']===$id)$map[$r['id']]=self::add($doc,'room',$r['name'],$copy);}
            if(($body['devices']??false)===true){$types=array_column($doc['nodes'],'type','id');foreach($doc['links'] as $l)if($l['kind']==='serves'&&isset($map[$l['to']])&&($types[$l['from']]??null)==='device')self::link($doc,$l['from'],$map[$l['to']]);}
            return $doc;
        }
        if($op==='physical_delete'){
            foreach($doc['nodes'] as $r)if($r['parent']===$id&&in_array($r['type'],['home','floor','room'],true))throw new \InvalidArgumentException('Move or remove child locations first');
            // Never delete device identities, provider entities or measurements.
            foreach($doc['nodes'] as &$r)if($r['parent']===$id)$r['parent']=$n['parent'];unset($r);
            $doc['links']=array_values(array_filter($doc['links'],static fn($l)=>$l['to']!==$id&&$l['from']!==$id));
            $doc['nodes']=array_values(array_filter($doc['nodes'],static fn($r)=>$r['id']!==$id));return $doc;
        }
        throw new \InvalidArgumentException('Unknown physical topology operation');
    }
    private static function validateParent(array $doc,mixed $type,mixed $parent): void {
        if($type==='home'&&$parent===null)return;
        if(!in_array($type,['floor','room'],true)||self::find($doc,$parent)['type']!==($type==='floor'?'home':'floor'))throw new \InvalidArgumentException('Invalid physical location');
    }
}
