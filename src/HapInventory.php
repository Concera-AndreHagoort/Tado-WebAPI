<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Read atomic local snapshots without adding network calls to inventory requests. */
final class HapInventory
{
    public static function snapshots(array $accounts,string $tenant,bool $includeRaw=false): array
    {
        require_once __DIR__.'/HapConnections.php';
        $result=[];
        if (!ctype_digit($tenant)) return $result;
        foreach ($accounts as $row) {
            $id=(string)$row['account_id']; $bridge=$row['hap_bridge_id']??'';
            if (!Accounts::enabled($row) || ($row['connection_type']??'')!=='hap' || !ctype_digit($id) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D',$bridge)) continue;
            $path=Environment::hapState().'/snapshot-'.$tenant.'-'.$id.'-'.str_replace(':','-',$bridge).'.json';
            $raw=@file_get_contents($path,false,null,0,8388609);
            if ($raw===false || strlen($raw)>8388608) continue;
            $data=json_decode($raw,true);
            if (!is_array($data) || !empty($data['error'])) continue;
            $bridgeIdentity=HapConnections::identity($data,1);
            foreach ($data['accessories']??[] as $a) {
                if(!is_array($a))continue;
                $a['account_id']=$id;
                $a['provider_name']=$row['name']??null;
                $a['bridge_id']=$bridge;
                $a['bridge_serial']=$bridgeIdentity['serial']??self::bridgeSerial($data);
                $a['bridge_name']=$data['bridge_name']??null;
                $a['manufacturer']=$a['manufacturer']??HapConnections::identity($data,(int)($a['aid']??0))['manufacturer']??null;
                $a['bridge_manufacturer']=$bridgeIdentity['manufacturer']??null;
                if(($row['linked_hap_bridge_id']??null)===$bridge){$a['cloud_account_id']=$row['cloud_account_id']??null;$a['cloud_bridge_serial']=$row['cloud_bridge_serial']??null;}
                if($includeRaw){foreach($data['diagnostics']['original_accessories']??[] as $original)if(isset($original['aid'],$a['aid'])&&$original['aid']===$a['aid']){$a['raw_accessory']=$original;$a['raw_accessory']['unmapped_percentage_characteristics']=array_values(array_filter($data['diagnostics']['unmapped_percentage_characteristics']??[],static fn($c)=>($c['aid']??null)===$a['aid']));break;}}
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

    /** Deduplicate physical serials for read-only discovery, retaining each reporting bridge. */
    public static function devices(array $readings,int $now): array
    {
        $devices=[];$sources=[];$selected=[];
        foreach($readings as $a){
            if(!is_array($a))continue;
            $serial=$a['serial']??null;
            if(!is_string($serial)||$serial===''||strlen($serial)>128)continue;
            $at=$a['observed_at']??0;
            $valid=is_int($at)&&$at>0&&$at<=$now;
            $missing=!empty($a['missing']);$fresh=$valid&&!$missing&&$now-$at<=300;
            // A missing entry from one bridge never hides a current entry from another.
            $rank=[$fresh?2:($valid&&!$missing?1:0),$valid?$at:0];
            $key=(string)($a['account_id']??'').':'.(string)($a['bridge_id']??'unknown');
            $source=[
                'account_id'=>$a['account_id']??null,'provider_name'=>$a['provider_name']??null,
                'bridge_id'=>$a['bridge_id']??null,'bridge_serial'=>$a['bridge_serial']??null,'bridge_name'=>$a['bridge_name']??null,
                'observed_at'=>$valid?$at:null,'fresh'=>$fresh,'missing'=>$missing,
            ];
            if(!isset($sources[$serial][$key])||$rank>$sources[$serial][$key]['rank'])$sources[$serial][$key]=['rank'=>$rank,'source'=>$source];
            if(isset($selected[$serial])&&$rank<=$selected[$serial])continue;
            $selected[$serial]=$rank;
            $devices[$serial]=[
                'serial'=>$serial,'physical_serial'=>$a['physical_serial']??$serial,'standalone_hap'=>isset($a['integrated'])&&!$a['integrated'],'name'=>is_string($a['name']??null)?$a['name']:$serial,
                'device_type'=>$a['model']??null,'cloud'=>false,'hap'=>true,
                'bridge_id'=>$source['bridge_id'],'bridge_name'=>$source['bridge_name'],'bridge_serial'=>$source['bridge_serial'],
                'observed_at'=>$source['observed_at'],'field_observed_at'=>$a['field_observed_at']??[],'fresh'=>$fresh,'missing'=>$missing,
                'temperature'=>null,'humidity'=>null,'control_enabled'=>false,
            ];
            if($valid&&!$missing)foreach(['temperature','humidity','target_temperature','target_state','heating_state','heating_demand'] as $field){
                if(is_numeric($a[$field]??null)&&is_finite((float)$a[$field]))$devices[$serial][$field]=in_array($field,['target_state','heating_state'],true)?(int)$a[$field]:(float)$a[$field];
            }
        }
        ksort($devices,SORT_STRING);
        foreach($devices as $serial=>&$device){
            ksort($sources[$serial],SORT_STRING);
            $device['hap_sources']=array_values(array_map(static fn($s)=>$s['source'],$sources[$serial]));
        }
        unset($device);
        return array_values($devices);
    }

    /** Select the freshest field from verified paths, rejecting equal-time conflicts. */
    private static function observation(array $readings): ?array
    {
        if(count($readings)===1)return $readings[0];
        if(!$readings||count(array_filter($readings,static fn($a)=>($a['integrated']??false)===true))!==count($readings))return null;
        usort($readings,static fn($a,$b)=>$b['observed_at']<=>$a['observed_at']);
        $out=$readings[0];$out['field_observed_at']=[];
        foreach(['temperature','humidity','target_temperature','target_state','heating_state','firmware'] as $field){
            unset($out[$field]);$c=array_values(array_filter($readings,static fn($r)=>isset($r[$field])));if(!$c)continue;
            $latest=$c[0];$conflict=false;
            foreach($c as $r)if($r['observed_at']===$latest['observed_at']&&$r[$field]!=$latest[$field]){$conflict=true;break;}
            if(!$conflict){$out[$field]=$latest[$field];$out['field_observed_at'][$field]=$latest['observed_at'];}
        }
        return $out;
    }

    public static function merge(array $inventory,array $readings,int $now,bool $prefer=false): array
    {
        $bySerial=[]; $sources=[];
        foreach ($readings as $a) {
            if(isset($a['integrated'])&&!$a['integrated'])continue;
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
                if (($a=self::observation($c))!==null) {
                    $device['hap']=array_intersect_key($a,array_flip(['bridge_id','bridge_serial','bridge_name','observed_at','firmware','temperature','humidity','target_temperature','target_state','heating_state','field_observed_at']));
                    if (isset($a['firmware'])) $device['firmware']=$a['firmware'];
                }
            }
            unset($device);
            foreach ($home['zones'] as &$zone) {
                // Never guess the measuring device for a multi-device zone.
                $serials=array_keys($members[$zone['id']]??[]);
                if (count($serials)!==1 || count($serialZones[$serials[0]]??[])!==1) continue;
                $c=$bySerial[$serials[0]]??[];
                if (($a=self::observation($c))===null) continue;
                $zone['hap']=array_intersect_key($a,array_flip(['serial','bridge_id','bridge_serial','bridge_name','observed_at','temperature','humidity','target_temperature','target_state','heating_state','field_observed_at']));
                if (!$prefer) continue;
                foreach (['temperature','humidity'] as $field) {
                    if (!isset($a[$field]) || !is_numeric($a[$field]) || !is_finite((float)$a[$field])) continue;
                    $at=$a['field_observed_at'][$field]??$a['observed_at'];
                    $cloudAt=strtotime((string)($zone[$field.'_at']??''));
                    $cloudUsable=($zone['provider_enabled']??true)&&empty($zone['data_stale'])&&empty($zone[$field.'_retained'])&&($zone['connectivity']??'ONLINE')==='ONLINE';
                    if ($cloudUsable&&$cloudAt!==false && $cloudAt>$at&&$cloudAt<=$now) continue;
                    if(($field==='humidity'&&($a[$field]<0||$a[$field]>100))||($field==='temperature'&&($a[$field]<-50||$a[$field]>100)))continue;
                    $zone[$field]=$a[$field]+0;
                    $zone[$field.'_source']='hap';
                    $zone[$field.'_at']=gmdate('Y-m-d\TH:i:s\Z',$at);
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
