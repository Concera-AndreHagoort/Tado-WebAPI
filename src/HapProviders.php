<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

/** Reconcile legacy associations without changing physical HomeKit pairings. */
final class HapProviders
{
    private static function lock(\PDO $db,string $tenant,callable $work): mixed
    {
        $name=Environment::lockName($tenant);
        $q=$db->prepare('SELECT GET_LOCK(?,5)'); $q->execute([$name]);
        if (!$q->fetchColumn()) throw new \DomainException('Provider busy');
        try { return $work(); }
        finally { $q=$db->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$name]); }
    }

    public static function emptyCloud(array $row): bool
    {
        return ($row['connection_type']??'cloud')==='cloud' && empty($row['token_box']) && empty($row['pending_box']) && empty($row['cache_json']) && (int)$row['account_id']!==1;
    }

    public static function reconcile(\PDO $db,string $tenant): array
    {
        return self::lock($db,$tenant,static function() use($db,$tenant) {
            $bridges=Hap::call($tenant,'0',['action'=>'accounts']);
            $groups=[];
            foreach ($bridges as $b) $groups[(string)$b['account_id']][]=$b;
            $count=0;
            foreach ($groups as $source=>$items) {
                $source=(string)$source;
                $rows=array_column(Accounts::rows($db,$tenant),null,'account_id');
                $row=$rows[$source]??null;
                // Prefer the physical bridge whose name matches the existing account.
                usort($items,static fn($a,$b)=>(int)(($b['name']??'')===($row['name']??null))<=>(int)(($a['name']??'')===($row['name']??null)));
                foreach ($items as $i=>$b) {
                    $id=$b['id']; $name=$b['name']?:('Tado Internet Bridge '.$id);
                    $rows=array_column(Accounts::rows($db,$tenant),null,'account_id');
                    $target=null;
                    foreach ($rows as $candidate) if (($candidate['hap_bridge_id']??null)===$id) $target=(string)$candidate['account_id'];
                    if ($target===null && $i===0 && $row && ($row['connection_type']??'cloud')!=='local' && (empty($row['token_box']) && empty($row['pending_box']) && empty($row['cache_json'])) && (empty($row['hap_bridge_id']) || $row['hap_bridge_id']===$id) && $source!=='1') $target=$source;
                    if ($target===null) foreach ($rows as $candidate) {
                        $cid=(string)$candidate['account_id'];
                        if ($cid!==$source && !isset($groups[$cid]) && self::emptyCloud($candidate) && empty($candidate['hap_bridge_id']) && $candidate['name']===$name) { $target=$cid; break; }
                    }
                    if ($target===null) $target=Accounts::create($db,$tenant,$name);
                    $q=$db->prepare("UPDATE provider_accounts SET connection_type='hap',hap_bridge_id=?,enabled=? WHERE tenant_id=? AND account_id=? AND token_box IS NULL AND pending_box IS NULL");
                    $q->execute([$id,(int)($row['enabled']??1),$tenant,$target]);
                    $check=$db->prepare("SELECT hap_bridge_id FROM provider_accounts WHERE tenant_id=? AND account_id=? AND connection_type='hap'"); $check->execute([$tenant,$target]);
                    if ($check->fetchColumn()!==$id) throw new \DomainException('Cannot reserve local provider');
                    if ($target!==$source) { Hap::call($tenant,$source,['action'=>'move','id'=>$id,'target'=>$target]); $count++; }
                }
            }
            return ['moved'=>$count];
        });
    }

    /** Only remove disconnected, unpaired Cloud records. Never delete a live authorization or pairing. */
    public static function remove(\PDO $db,string $tenant,string $id): void
    {
        self::lock($db,$tenant,static function() use($db,$tenant,$id) {
            $rows=array_column(Accounts::rows($db,$tenant),null,'account_id');
            $row=$rows[$id]??null;
            if (!$row) throw new \DomainException('Provider not found');
            $now=time();
            $reason=Accounts::removalBlocker($row,$now);
            if ($reason !== null) throw new \DomainException($reason);
            // Fail closed if local credentials cannot be checked on a HAP installation.
            if (is_dir(Environment::hapState()) || is_file(Environment::hapUnitFile()) || file_exists(Environment::hapSocket())) {
                foreach (Hap::call($tenant,'0',['action'=>'accounts']) as $b) if ((string)$b['account_id']===$id) throw new \DomainException('Provider has a local pairing');
            }
            $q=$db->prepare("DELETE FROM provider_accounts WHERE tenant_id=? AND account_id=? AND account_id<>1 AND (token_box IS NULL OR OCTET_LENGTH(token_box)=0) AND (pending_box IS NULL OR OCTET_LENGTH(pending_box)=0 OR pending_until<=?) AND connection_type='cloud' AND hap_bridge_id IS NULL");
            $q->execute([$tenant,$id,$now]);
            if ($q->rowCount() !== 1) throw new \DomainException('Provider changed; refresh and try again');
        });
    }
}
