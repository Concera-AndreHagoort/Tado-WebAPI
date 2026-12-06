<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Core.php';
require_once __DIR__.'/../src/Hap.php';
require_once __DIR__.'/../src/Accounts.php';
require_once __DIR__.'/../src/Inventory.php';
require_once __DIR__.'/../src/HapConnections.php';
$log=static fn(string $message)=>fwrite(STDERR,$message."\n");
try {
    $db=Climate\Core::db();
    $accounts=$db->query("SELECT tenant_id,account_id,hap_bridge_id FROM provider_accounts WHERE enabled=1 AND connection_type='hap' ORDER BY tenant_id,account_id")->fetchAll(PDO::FETCH_ASSOC);
    if(!$accounts){$log('HAP monitoring: no enabled local providers');exit(0);}
    if(!file_exists(Climate\Environment::hapSocket())){$log('HAP monitoring: local socket unavailable');exit(1);}
    $ok=$failed=$accessories=0;
    foreach($accounts as $account){
        $tenant=(string)$account['tenant_id'];$id=(string)$account['account_id'];$bridge=$account['hap_bridge_id']??null;
        if(!is_string($bridge)||!preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D',$bridge)){$log('HAP monitoring: missing bridge association for account '.$id);$failed++;continue;}
        try{
            // Same scoped read as manual Refresh. Do not silently skip an empty alias list.
            $snapshot=Climate\Hap::call($tenant,$id,['action'=>'read','id'=>$bridge]);
            $now=time();$at=$snapshot['observed_at']??0;
            if(!is_int($at)||$at<=0||$at>$now||$now-$at>300)throw new RuntimeException('Invalid observation timestamp');
            $count=count(array_filter($snapshot['accessories']??[],static fn($a)=>is_array($a)&&empty($a['missing'])&&($a['observed_at']??0)===$at));
            try{Climate\HapConnections::migrateLegacy($db,$tenant,$id,$bridge,$snapshot);}catch(Throwable $e){$log('HAP legacy association deferred for account '.$id);}
            $accessories+=$count;$ok++;$log('HAP account '.$id.': read successful, current observations='.$count.' timestamp='.gmdate('c',$at));
        }catch(Throwable $e){$failed++;$reason=in_array($e->getMessage(),['Local HAP component is not installed or running','HAP communication failed','HAP response timed out','Invalid HAP response','Invalid observation timestamp'],true)?$e->getMessage():'Bridge read or pairing unavailable';$log('HAP account '.$id.': automatic bridge read failed: '.$reason);}
    }
    $log('HAP monitoring: configured='.count($accounts).' successful='.$ok.' failed='.$failed.' observations='.$accessories);
    exit($failed?1:0);
}catch(Throwable $e){$log('HAP monitoring initialization failed');exit(1);}
