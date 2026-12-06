<?php

declare(strict_types=1);
namespace Climate;

final class AccountException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message) { parent::__construct($message); }
}

/** Tenant-scoped accounts; browser credentials are separate from integration API keys. */
final class UserAccounts
{
    public const ROLES = ['admin','operator','viewer'];
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$eW1LU0VLclZISko2WkVrdQ$yDIQoY0tpoCNfpD0BflnMSMRDIeAbo44Jaw4jrFiEik';

    public static function interfaceMode(string $role, mixed $mode): string
    {
        return $role==='admin' && $mode==='advanced' ? 'advanced' : 'user';
    }

    public static function email(mixed $value): string
    {
        if (!is_string($value)) throw new \InvalidArgumentException('Invalid email');
        $value = strtolower(trim($value));
        if (strlen($value)>254 || !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Invalid email');
        return $value;
    }

    public static function password(mixed $value, bool $new=false): string
    {
        if (!is_string($value) || strlen($value)>1024 || strlen($value)<($new?14:1) || str_contains($value,"\0")) {
            throw new \InvalidArgumentException($new?'Password must contain 14–1024 bytes':'Invalid password');
        }
        return $value;
    }

    public static function role(mixed $value): string
    {
        if (!in_array($value,self::ROLES,true)) throw new \InvalidArgumentException('Invalid user role');
        return $value;
    }

    /** Atomic fixed-window limiter. Every attempted verification consumes quota. */
    private static function limit(\PDO $db, string $scope, int $maximum, int $now): void
    {
        $hash=hash('sha256',$scope); $cutoff=$now-900;
        $q=$db->prepare('INSERT INTO account_login_limits(scope_hash,window_at,attempts) VALUES (?,?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_at<=?,1,LEAST(attempts+1,100000)),window_at=IF(window_at<=?,VALUES(window_at),window_at)');
        $q->execute([$hash,$now,$cutoff,$cutoff]);
        $q=$db->prepare('SELECT attempts FROM account_login_limits WHERE scope_hash=?');
        $q->execute([$hash]);
        if ((int)$q->fetchColumn()>$maximum) throw new AccountException(429,'Too many authentication attempts; try again later');
    }

    private static function throttle(\PDO $db, string $action, string $identity, string $ip): void
    {
        $now=time();
        $db->prepare('DELETE FROM account_login_limits WHERE window_at<? LIMIT 1000')->execute([$now-1800]);
        self::limit($db,$action.':ip:'.$ip,40,$now);
        self::limit($db,$action.':identity:'.$identity,15,$now);
        self::limit($db,$action.':pair:'.$identity.':'.$ip,8,$now);
    }

    public static function byId(\PDO $db, string $id, bool $lock=false): ?array
    {
        $q=$db->prepare('SELECT u.id,u.tenant_id,u.email,u.password_hash,u.role,COALESCE(s.enabled,1) AS enabled FROM users u LEFT JOIN user_account_state s ON s.user_id=u.id WHERE u.id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$id]);
        return $q->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private static function verify(?array $account, string $password): bool
    {
        $valid=password_verify($password,$account['password_hash']??self::DUMMY_HASH);
        return $valid && $account!==null && (bool)$account['enabled'];
    }

    /** Reauthenticate for credential enrollment/removal; rate-limited independently of login. */
    public static function confirmPassword(\PDO $db,string $id,mixed $value,string $ip): array
    {
        $password=self::password($value);
        self::throttle($db,'reauth',$id,$ip);
        $account=self::byId($db,$id);
        if(!self::verify($account,$password))throw new AccountException(403,'Current password is incorrect');
        return $account;
    }

    public static function passkeyLimit(\PDO $db,string $ip): void
    {
        $now=time();
        $db->prepare('DELETE FROM account_login_limits WHERE window_at<? LIMIT 1000')->execute([$now-1800]);
        self::limit($db,'passkey:ip:'.$ip,40,$now);
    }

    /** Verify a still-live cookie when finishing credential enrollment under a user-row lock. */
    public static function sessionActive(\PDO $db,string $id,string $cookie,array $config): bool
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$cookie))return false;
        [, $idle]=BrowserSession::limits($config);$now=time();$args=[hash('sha256',$cookie),$id,$now,$now-$idle];
        $q=$db->prepare('SELECT 1 FROM account_sessions WHERE token_hash=? AND user_id=? AND expires_at>? AND last_seen>?');$q->execute($args);
        if($q->fetchColumn())return true;
        $q=$db->prepare('SELECT 1 FROM browser_sessions s JOIN api_keys k ON k.id=s.api_key_id WHERE s.token_hash=? AND k.user_id=? AND s.expires_at>? AND s.last_seen>?');$q->execute($args);
        return (bool)$q->fetchColumn();
    }

    /** Called under a transaction after the account has been verified and locked. */
    public static function createSession(\PDO $db,string $id,string $cookie,array $config): array
    {
        if(!$db->inTransaction())throw new \LogicException('Account transaction required');
        [$lifetime,$idle]=BrowserSession::limits($config);
        $now=time();$expires=$now+$lifetime;$token=Core::token();
        BrowserSession::revoke($db,$cookie);
        $db->prepare('DELETE FROM account_sessions WHERE expires_at<=? OR last_seen<=?')->execute([$now,$now-$idle]);
        $db->prepare('INSERT INTO account_sessions(token_hash,user_id,expires_at,last_seen) VALUES (?,?,?,?)')->execute([hash('sha256',$token),$id,$expires,$now]);
        return [$token,$expires];
    }

    /** Authenticate without creating an integration key, and rotate the browser credential. */
    public static function login(\PDO $db, array $body, string $ip, string $cookie, array $config): void
    {
        $remember=BrowserSession::remember($body);
        $email=self::email($body['email']??null); $password=self::password($body['password']??null);
        self::throttle($db,'login',$email,$ip);
        $q=$db->prepare('SELECT u.id,u.tenant_id,u.email,u.password_hash,u.role,COALESCE(s.enabled,1) AS enabled FROM users u LEFT JOIN user_account_state s ON s.user_id=u.id WHERE u.email=?');
        $q->execute([$email]); $account=$q->fetch(\PDO::FETCH_ASSOC) ?: null;
        if (!self::verify($account,$password)) throw new AccountException(401,'Invalid email or password');
        $db->beginTransaction();
        try {
            $latest=self::byId($db,(string)$account['id'],true);
            if (!$latest || !$latest['enabled'] || $latest['password_hash']!==$account['password_hash']) throw new AccountException(401,'Invalid email or password');
            // Rehash only after a successful login and while the account row is locked.
            if (password_needs_rehash($latest['password_hash'],PASSWORD_ARGON2ID)) $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_ARGON2ID),$latest['id']]);
            [$token,$expires]=self::createSession($db,(string)$latest['id'],$cookie,$config);
            $db->commit();
        } catch (\Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
        BrowserSession::cookie($token,BrowserSession::cookieExpiry($expires,$remember));
    }

    private static function publicAccount(array $row): array
    {
        return ['id'=>(string)$row['id'],'email'=>$row['email'],'role'=>$row['role'],'enabled'=>(bool)$row['enabled']];
    }

    public static function profile(\PDO $db, string $id): array
    {
        $row=self::byId($db,$id);
        if (!$row || !$row['enabled']) throw new AccountException(401,'Invalid credentials');
        return self::publicAccount($row);
    }

    public static function list(\PDO $db, string $tenant): array
    {
        $q=$db->prepare('SELECT u.id,u.email,u.role,COALESCE(s.enabled,1) AS enabled FROM users u LEFT JOIN user_account_state s ON s.user_id=u.id WHERE u.tenant_id=? ORDER BY u.email');
        $q->execute([$tenant]);
        return array_map(self::publicAccount(...),$q->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Revoke browser credentials on role, enablement or password changes; API keys remain separate. */
    public static function revokeUserSessions(\PDO $db, string $id): void
    {
        $db->prepare('DELETE FROM account_sessions WHERE user_id=?')->execute([$id]);
        $db->prepare('DELETE s FROM browser_sessions s JOIN api_keys k ON k.id=s.api_key_id WHERE k.user_id=?')->execute([$id]);
    }

    public static function changePassword(\PDO $db, string $id, array $body, string $ip): void
    {
        $current=self::password($body['current_password']??null); $new=self::password($body['password']??null,true);
        self::throttle($db,'reauth',$id,$ip);
        $db->beginTransaction();
        try {
            $row=self::byId($db,$id,true);
            if (!self::verify($row,$current)) throw new AccountException(403,'Current password is incorrect');
            $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_ARGON2ID),$id]);
            self::revokeUserSessions($db,$id);
            $db->commit();
        } catch (\Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    }

    /** Admin changes are serialized by tenant and reauthenticate the administrator. */
    public static function manage(\PDO $db, string $tenant, string $actor, ?string $target, array $body, string $ip): array
    {
        $current=self::password($body['current_password']??null);
        $role=array_key_exists('role',$body)?self::role($body['role']):null;
        $new=array_key_exists('password',$body)?self::password($body['password'],true):null;
        $enabled=$body['enabled']??null;
        if (array_key_exists('enabled',$body) && !is_bool($enabled)) throw new \InvalidArgumentException('Invalid enabled setting');
        if ($target===null) {
            $email=self::email($body['email']??null);
            if ($role===null||$new===null) throw new \InvalidArgumentException('Role and password required');
        } elseif ($target===$actor) throw new AccountException(403,'Use your own credential settings; administrators cannot change their own role or disable themselves');
        elseif ($role===null && $new===null && $enabled===null) throw new \InvalidArgumentException('No changes supplied');
        self::throttle($db,'reauth',$actor,$ip);
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE'); $q->execute([$tenant]);
            if (!$q->fetchColumn()) throw new AccountException(403,'Forbidden');
            $admin=self::byId($db,$actor,true);
            if (!$admin || (string)$admin['tenant_id']!==$tenant || $admin['role']!=='admin' || !self::verify($admin,$current)) throw new AccountException(403,'Administrator credentials required');
            if ($target===null) {
                try {
                    $db->prepare('INSERT INTO users(tenant_id,email,password_hash,role) VALUES (?,?,?,?)')->execute([$tenant,$email,password_hash($new,PASSWORD_ARGON2ID),$role]);
                } catch (\PDOException $e) {
                    if ((int)($e->errorInfo[1]??0)===1062) throw new AccountException(409,'Email address is unavailable');
                    throw $e;
                }
                $target=(string)$db->lastInsertId();
                if ($enabled===false) $db->prepare('INSERT INTO user_account_state(user_id,enabled) VALUES (?,0)')->execute([$target]);
            } else {
                $row=self::byId($db,$target,true);
                if (!$row || (string)$row['tenant_id']!==$tenant) throw new AccountException(404,'User not found');
                if ($role!==null) $db->prepare('UPDATE users SET role=? WHERE id=? AND tenant_id=?')->execute([$role,$target,$tenant]);
                if ($new!==null) {
                    $db->prepare('UPDATE users SET password_hash=? WHERE id=? AND tenant_id=?')->execute([password_hash($new,PASSWORD_ARGON2ID),$target,$tenant]);
                    // Administrative recovery invalidates old passkeys as well as browser sessions.
                    $db->prepare('DELETE FROM user_passkeys WHERE user_id=?')->execute([$target]);
                }
                if ($enabled!==null) $db->prepare('INSERT INTO user_account_state(user_id,enabled) VALUES (?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)')->execute([$target,(int)$enabled]);
                // The authenticated administrator cannot demote/disable self, so at least that administrator remains.
                self::revokeUserSessions($db,$target);
            }
            $result=self::publicAccount(self::byId($db,$target));
            $db->commit();
            return $result;
        } catch (\Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    }
}
