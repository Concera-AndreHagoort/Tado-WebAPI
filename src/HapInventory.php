<?php

declare(strict_types=1);
namespace Climate;

/** Read atomic local snapshots without adding network calls to inventory requests. */
final class HapInventory
{
    public static function snapshots(array $accounts,string $tenant): array
    {
        $result=[];
        if (!ctype_digit($tenant)) return $result;
        foreach ($accounts as $row) {
            $id=(string)$row['account_id']; $bridge=$row['hap_bridge_id']??'';
            if (!Accounts::enabled($row) || ($row['connection_type']??'')!=='hap' || !ctype_digit($id) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D',$bridge)) continue;
            $path='/var/lib/climate-gateway/hap/snapshot-'.$tenant.'-'.$id.'-'.str_replace(':','-',$bridge).'.json';
            $raw=@file_get_contents($path,false,null,0,8388609);
            if ($raw===false || strlen($raw)>8388608) continue;
            $data=json_decode($raw,true);
            if (!is_array($data) || !empty($data['error'])) continue;
            foreach ($data['accessories']??[] as $a) {
                $a['bridge_id']=$bridge;
                $a['bridge_serial']=self::bridgeSerial($data);
                $a['bridge_name']=$data['bridge_name']??null;
                $result[]=$a;
            }
        }
        return $result;
    }

    /** Read the bridge identity from accessory information, never the display name. */
    public static function bridgeSerial(array $snapshot): ?string
    {
        foreach ($snapshot['diagnostics']['original_accessories']??[] as $a) {
            if (($a['aid']??null)!==1) continue;
            foreach ($a['services']??[] as $service) {
                if (strtoupper($service['type']??'')!=='0000003E-0000-1000-8000-0026BB765291') continue;
                foreach ($service['characteristics']??[] as $c) {
                    if (strtoupper($c['type']??'')==='00000030-0000-1000-8000-0026BB765291' && is_string($c['value']??null) && $c['value']!=='') return $c['value'];
                }
            }
        }
        return null;
    }

    public static function merge(array $inventory,array $readings,int $now,bool $prefer=false): array
    {
        $bySerial=[]; $sources=[];
        foreach ($readings as $a) {
            $at=$a['observed_at']??0; $serial=$a['serial']??'';
            if (!is_string($serial)||$serial===''||!is_int($at)||$at>$now) continue;
            $fresh=$now-$at<=300 && empty($a['missing']);
            if (!empty($a['bridge_id'])) {
                $key=$a['bridge_id'];
                $previous=$sources[$serial][$key]??null;
                if (!$previous || ($fresh && !$previous['fresh']) || ($fresh===$previous['fresh'] && $at>$previous['observed_at'])) {
                    $sources[$serial][$key]=[
                        'bridge_id'=>$key,'bridge_serial'=>$a['bridge_serial']??null,'bridge_name'=>$a['bridge_name']??null,
                        'observed_at'=>$at,'fresh'=>$fresh,'missing'=>!empty($a['missing'])
                    ];
                }
            }
            if (!$fresh) continue;
            $bySerial[$serial][]=$a;
        }
        $members=[]; $serialZones=[];
        foreach ($inventory['homes'] as $home) foreach ($home['devices'] as $device) {
            $serial=$device['serial']??'';
            if (!$serial) continue;
            foreach ($device['zones']??[] as $z) { $members[$z['id']][$serial]=true; $serialZones[$serial][$z['id']]=true; }
        }
        foreach ($inventory['homes'] as &$home) {
            // Cloud inventory establishes home membership, not physical radio pairing.
            $registered=[];
            foreach ($home['devices'] as $d) if (($d['type']??null)==='IB01' && !empty($d['serial'])) $registered[$d['serial']]=true;
            $registered=array_keys($registered);
            foreach ($home['devices'] as &$device) {
                if (($device['type']??null)!=='IB01' && !empty($device['serial'])) {
                    $local=array_values($sources[$device['serial']]??[]);
                    $device['cloud_home_bridges']=$registered;
                    $device['hap_sources']=$local;
                    $freshKnown=array_values(array_filter($local,static fn($s)=>$s['fresh'] && !empty($s['bridge_serial'])));
                    $device['bridge_association']=count($registered)!==1 || !$freshKnown ? 'unknown' : (count(array_filter($freshKnown,static fn($s)=>$s['bridge_serial']===$registered[0]))===count($freshKnown) ? 'match' : 'mismatch');
                }
                $c=$bySerial[$device['serial']??'']??[];
                if (count($c)===1) {
                    $a=$c[0];
                    $device['hap']=array_intersect_key($a,array_flip(['bridge_id','bridge_serial','bridge_name','observed_at','firmware','temperature','humidity','target_temperature','target_state','heating_state']));
                    if (isset($a['firmware'])) $device['firmware']=$a['firmware'];
                }
            }
            unset($device);
            foreach ($home['zones'] as &$zone) {
                // Never guess the measuring device for a multi-device zone.
                $serials=array_keys($members[$zone['id']]??[]);
                if (count($serials)!==1 || count($serialZones[$serials[0]]??[])!==1) continue;
                $c=$bySerial[$serials[0]]??[];
                if (count($c)!==1) continue;
                $a=$c[0];
                $zone['hap']=array_intersect_key($a,array_flip(['serial','bridge_id','bridge_serial','bridge_name','observed_at','temperature','humidity','target_temperature','target_state','heating_state']));
                if (!$prefer || ($zone['provider_enabled']??true)===false) continue;
                foreach (['temperature','humidity'] as $field) {
                    if (!isset($a[$field]) || !is_numeric($a[$field]) || !is_finite((float)$a[$field])) continue;
                    $cloudAt=strtotime((string)($zone[$field.'_at']??''));
                    if ($cloudAt!==false && $cloudAt>$a['observed_at']) continue;
                    $zone[$field]=$a[$field]+0;
                    $zone[$field.'_source']='hap';
                    $zone[$field.'_at']=gmdate('Y-m-d\TH:i:s\Z',$a['observed_at']);
                    $zone[$field.'_timestamp_kind']='gateway_observation';
                    $zone[$field.'_retained']=false;
                }
            }
            unset($zone);
        }
        unset($home);
        return $inventory;
    }
}
