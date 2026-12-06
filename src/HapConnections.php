<?php
declare(strict_types=1);
namespace Climate;
require_once __DIR__.'/HapInventory.php';

/** A verified cloud/bridge association is metadata only; never moves controller keys. */
final class HapConnections
{
    public static function isTado(mixed $value): bool
    {
        return is_string($value) && preg_match('/^tado(?:[\x{00b0}.\s]|$)/iu', trim($value))===1;
    }
    public static function identity(array $snapshot, int $aid): array
    {
        $out=[];
        foreach ($snapshot['diagnostics']['original_accessories']??[] as $a) {
            if ((int)($a['aid']??0)!==$aid) continue;
            foreach ($a['services']??[] as $s) {
                if (ltrim(strtoupper(explode('-', (string)($s['type']??''))[0]),'0')!=='3E') continue;
                foreach ($s['characteristics']??[] as $c) {
                    $key=['20'=>'manufacturer','30'=>'serial','21'=>'model','23'=>'name'][ltrim(strtoupper(explode('-', (string)($c['type']??''))[0]),'0')]??null;
                    if ($key!==null&&is_string($c['value']??null)) $out[$key]=$c['value'];
                }
            }
        }
        return $out;
    }
    public static function uniqueBridge(array $homes,array $identity): ?array
    {
        if (!self::isTado($identity['manufacturer']??null)||!is_string($identity['serial']??null)||$identity['serial']==='') return null;
        $matches=[];
        foreach ($homes as $home) foreach ($home['devices']??[] as $d) {
            if (($d['type']??null)==='IB01'&&($d['serial']??null)===$identity['serial']&&isset($home['account_id'])) $matches[]=['account_id'=>(string)$home['account_id'],'serial'=>$d['serial']];
        }
        return count($matches)===1?$matches[0]:null;
    }
    public static function record(\PDO $db,string $tenant,string $account,string $bridge,array $match): void
    {
        $q=$db->prepare('SELECT account_id FROM hap_connection_settings WHERE tenant_id=? AND cloud_account_id=? AND cloud_bridge_serial=? AND account_id<>?');$q->execute([$tenant,$match['account_id'],$match['serial'],$account]);if($q->fetchColumn())throw new \DomainException('Another local connection is already linked to this Cloud bridge');
        $db->prepare('INSERT INTO hap_connection_settings(tenant_id,account_id,bridge_id,cloud_account_id,cloud_bridge_serial,legacy_candidate) VALUES(?,?,?,?,?,0) ON DUPLICATE KEY UPDATE bridge_id=VALUES(bridge_id),cloud_account_id=VALUES(cloud_account_id),cloud_bridge_serial=VALUES(cloud_bridge_serial),legacy_candidate=0')->execute([$tenant,$account,$bridge,$match['account_id'],$match['serial']]);
    }
    /** Explicitly classify a paired HAP provider, using current authenticated accessory identity. */
    public static function attach(\PDO $db,string $tenant,string $account,string $cloud,string $serial,array $context): array
    {
        $lock=Environment::lockName($tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if(!$q->fetchColumn())throw new \DomainException('Provider busy');
        try {
            $row=array_column(Accounts::rows($db,$tenant),null,'account_id')[$account]??null;
            if(!$row||($row['connection_type']??null)!=='hap'||empty($row['hap_bridge_id']))throw new \InvalidArgumentException('Choose a paired HAP provider');
            $bridge=$row['hap_bridge_id'];
            if(!empty($row['cloud_bridge_serial'])&&($row['cloud_bridge_serial']!==$serial||(string)$row['cloud_account_id']!==$cloud))throw new \DomainException('Connection already belongs to another bridge');
            $snapshot=Hap::call($tenant,$account,['action'=>'read','id'=>$bridge]);
            $match=self::uniqueBridge(Accounts::inventory($db,$tenant)['homes'],self::identity($snapshot,1));
            if(!$match||$match!==['account_id'=>$cloud,'serial'=>$serial])throw new \DomainException('HAP bridge identity does not uniquely match the selected Cloud bridge');
            self::record($db,$tenant,$account,$bridge,$match);
            Audit::record($db,$tenant,'','provider',$account,'hap_connection_link','applied',$context,null,$match);
            return $match;
        } finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
    /** Old providers may migrate only after a successful authenticated monitor read. */
    public static function migrateLegacy(\PDO $db,string $tenant,string $account,string $bridge,array $snapshot): void
    {
        $lock=Environment::lockName($tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if(!$q->fetchColumn())return;
        try {
            $row=array_column(Accounts::rows($db,$tenant),null,'account_id')[$account]??null;
            if(empty($row['legacy_candidate'])||($row['hap_bridge_id']??null)!==$bridge||!empty($row['cloud_bridge_serial']))return;
            $match=self::uniqueBridge(Accounts::inventory($db,$tenant)['homes'],self::identity($snapshot,1));
            if(!$match)return;
            self::record($db,$tenant,$account,$bridge,$match);
        } finally {$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
    /** Stable standalone identity even if the same physical serial appears in Cloud. */
    public static function scope(array $homes,array $readings): array
    {
        $members=[];$bridges=[];$accessoryIds=[];
        foreach($readings as $a)if(!empty($a['serial'])&&isset($a['aid']))$accessoryIds[($a['account_id']??'').':'.($a['bridge_id']??'').':'.$a['serial']][(string)$a['aid']]=true;
        foreach($homes as $home)foreach($home['devices']??[] as $d){
            $serial=$d['serial']??null;if(!is_string($serial)||$serial==='')continue;
            $account=(string)($home['account_id']??'');$members[$serial][]=$account;
            if(($d['type']??null)==='IB01')$bridges[$serial][]=$account;
        }
        foreach($readings as &$a){
            $physical=$a['serial']??null;
            $cloud=(string)($a['cloud_account_id']??'');$bridge=$a['cloud_bridge_serial']??null;
            $valid=is_string($physical)&&$physical!==''&&$cloud!==''&&is_string($bridge)&&($a['bridge_serial']??null)===$bridge&&self::isTado($a['bridge_manufacturer']??null)&&self::isTado($a['manufacturer']??null)&&($bridges[$bridge]??[])===[$cloud]&&($members[$physical]??[])===[$cloud]&&count($accessoryIds[($a['account_id']??'').':'.($a['bridge_id']??'').':'.$physical]??[])<=1;
            $a['physical_serial']=is_string($physical)&&$physical!==''?$physical:null;
            $a['integrated']=$valid;
            if(!$valid){
                // AID is a bridge-local identity, not a cross-provider serial.
                $identity=($a['physical_serial']??'no-serial').':'.($a['aid']??'unknown');
                $a['serial']='hap-'.substr(hash('sha256',($a['account_id']??'').':'.($a['bridge_id']??'').':'.$identity),0,40);
            }
        }unset($a);
        return $readings;
    }
}
