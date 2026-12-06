<?php
declare(strict_types=1);
namespace Climate;
require_once __DIR__.'/Environment.php';
final class ProviderSync
{
    public static function effective(array $defaults,array $row): array {
        foreach(['daily_request_limit','minimum_refresh_interval'] as $key)if(isset($row[$key]))$defaults[$key]=(int)$row[$key];
        $defaults['rate_limited_until']=(int)($row['rate_limited_until']??0);return $defaults;
    }
    public static function validate(array $body): array {
        $limit=$body['daily_request_limit']??null;$interval=$body['minimum_refresh_interval']??null;
        if(!is_int($limit)||$limit<1||$limit>1000000||!is_int($interval)||$interval<60||$interval>86400)throw new \InvalidArgumentException('Budget must be 1–1000000 and refresh interval 60–86400 seconds');
        return ['daily_request_limit'=>$limit,'minimum_refresh_interval'=>$interval];
    }
    public static function save(\PDO $db,string $tenant,string $account,array $body,array $context): array {
        $values=self::validate($body);require_once __DIR__.'/ProviderConfig.php';$lock=Environment::lockName($tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if(!$q->fetchColumn())throw new \DomainException('Provider busy');
        try{$db->beginTransaction();try{
            $row=array_column(Accounts::rows($db,$tenant),null,'account_id')[$account]??null;
            if(!$row||($row['connection_type']??'cloud')!=='cloud')throw new \InvalidArgumentException('Cloud provider required');
            $before=array_intersect_key(self::effective(ProviderConfig::load(require Environment::configFile()),$row),$values);
            $db->prepare('INSERT INTO provider_sync_settings(tenant_id,account_id,daily_request_limit,minimum_refresh_interval) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE daily_request_limit=VALUES(daily_request_limit),minimum_refresh_interval=VALUES(minimum_refresh_interval)')->execute([$tenant,$account,$values['daily_request_limit'],$values['minimum_refresh_interval']]);
            require_once __DIR__.'/Audit.php';Audit::record($db,$tenant,'','provider',$account,'provider_settings','applied',$context,$before+['name'=>$row['name']],$values+['name'=>$row['name']]);
            $db->commit();return $values;
        }catch(\Throwable $e){$db->rollBack();throw $e;}}finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
    }
}
