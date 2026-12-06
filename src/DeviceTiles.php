<?php
declare(strict_types=1);
namespace Climate;
final class DeviceTiles {
    public static function validate(array $body): array {
        $key=$body['device_key']??null;if(!array_key_exists('measurements',$body))throw new \InvalidArgumentException('Measurement selection required');$keys=$body['measurements'];
        if(!is_string($key)||strlen($key)>300||!preg_match('/^(cloud|local):[^\x00-\x1f]+$/D',$key))throw new \InvalidArgumentException('Invalid device key');
        if($keys!==null){
            if(!is_array($keys)||!array_is_list($keys)||count($keys)>64)throw new \InvalidArgumentException('Invalid measurement selection');
            foreach($keys as $k)if(!is_string($k)||$k===''||strlen($k)>190||preg_match('/[\x00-\x1f]/',$k))throw new \InvalidArgumentException('Invalid measurement key');
            if(count(array_unique($keys))!==count($keys))throw new \InvalidArgumentException('Duplicate measurement key');
        }
        return [$key,$keys];
    }
    public static function read(\PDO $db,string $tenant): array {
        $q=$db->prepare('SELECT device_key,measurement_keys FROM device_tile_preferences WHERE tenant_id=?');$q->execute([$tenant]);$out=[];
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)$out[$row['device_key']]=json_decode($row['measurement_keys'],true,16,JSON_THROW_ON_ERROR);
        return $out;
    }
    public static function save(\PDO $db,string $tenant,array $body): array {
        [$key,$keys]=self::validate($body);
        if($keys===null)$db->prepare('DELETE FROM device_tile_preferences WHERE tenant_id=? AND device_key=?')->execute([$tenant,$key]);
        else $db->prepare('INSERT INTO device_tile_preferences(tenant_id,device_key,measurement_keys) VALUES(?,?,?) ON DUPLICATE KEY UPDATE measurement_keys=VALUES(measurement_keys)')->execute([$tenant,$key,json_encode($keys,JSON_THROW_ON_ERROR)]);
        return ['device_key'=>$key,'measurements'=>$keys];
    }
}
