<?php

declare(strict_types=1);
namespace Climate;

require_once __DIR__ . '/Environment.php';

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\CBOR\CborDecoder;
use lbuchs\WebAuthn\Binary\ByteBuffer;

/** Optional WebAuthn integration. Cryptographic verification is delegated to the pinned library. */
final class Passkeys
{
    public const COOKIE='__Host-climate_passkey'; // Legacy name.
    public static function cookieName(): string { return Environment::cookieName('passkey'); }
    public const AUTOLOAD='/var/lib/climate-gateway/passkeys/vendor/autoload.php';

    /** Use one explicit HTTPS origin and its exact DNS hostname as the RP ID. */
    public static function origin(mixed $value): ?array
    {
        if(!is_string($value)||strlen($value)>300||!filter_var($value,FILTER_VALIDATE_URL))return null;
        $parts=parse_url($value);$host=$parts['host']??'';$port=$parts['port']??443;
        if(($parts['scheme']??'')!=='https'||!is_string($host)||$host!==strtolower($host)||!str_contains($host,'.')||filter_var($host,FILTER_VALIDATE_IP)||!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||$port<1||$port>65535)return null;
        $canonical='https://'.$host.($port===443?'':':'.$port);
        return $value===$canonical?['origin'=>$canonical,'rp_id'=>$host]:null;
    }

    private static function settings(array $config,array $server): ?array
    {
        $p=$config['passkeys']??[];
        if(!is_array($p)||($p['enabled']??false)!==true)return null;
        $settings=self::origin($p['origin']??null);
        if(!$settings||($server['HTTPS']??'')!=='on'||'https://'.($server['HTTP_HOST']??'')!==$settings['origin'])return null;
        if(!is_readable(Environment::passkeyAutoload())||!extension_loaded('openssl'))return null;
        if(PHP_SAPI!=='cli'&&(is_writable(Environment::passkeyAutoload())||is_writable(dirname(Environment::passkeyAutoload()))))return null;
        // The vendor tree is provisioned by the administrator, outside the document root.
        require_once Environment::passkeyAutoload();
        return class_exists(WebAuthn::class)&&class_exists(CborDecoder::class)?$settings:null;
    }

    public static function available(array $config,array $server): bool
    {
        try{return self::settings($config,$server)!==null;}catch(\Throwable){return false;}
    }

    private static function requireSettings(array $config,array $server): array
    {
        try{$settings=self::settings($config,$server);}catch(\Throwable){$settings=null;}
        if(!$settings)throw new AccountException(503,'Passkeys are not configured for this HTTPS hostname');
        if(!BrowserSession::sameOrigin($server))throw new AccountException(403,'Invalid request origin');
        return $settings;
    }

    private static function library(array $settings): WebAuthn
    {
        return new WebAuthn('Climate Gateway',$settings['rp_id'],['none'],true);
    }

    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary),'+/','-_'),'=');
    }

    public static function decode(mixed $value,int $max,int $min=1): string
    {
        if(!is_string($value)||strlen($value)>intdiv($max*4+2,3)||!preg_match('/^[A-Za-z0-9_-]+$/D',$value))throw new \InvalidArgumentException('Invalid passkey data');
        $binary=base64_decode(strtr($value,'-_','+/'),true);
        if($binary===false||strlen($binary)<$min||strlen($binary)>$max||self::encode($binary)!==$value)throw new \InvalidArgumentException('Invalid passkey data');
        return $binary;
    }

    /** Exact-origin and cross-origin checks are intentionally stricter than the library defaults. */
    public static function clientData(string $binary,string $origin,string $type,string $challenge): void
    {
        $data=json_decode($binary,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['type']??null)!==$type||($data['origin']??null)!==$origin||($data['crossOrigin']??false)!==false||array_key_exists('topOrigin',$data)||($data['tokenBinding']['status']??null)==='present'||!hash_equals($challenge,self::decode($data['challenge']??null,64)))throw new AccountException(400,'Passkey request could not be verified');
    }

    /** Require presence and verification; reject invalid backup or attested-data flag combinations. */
    public static function flags(string $data,bool $create): void
    {
        if(strlen($data)<37)throw new AccountException(400,'Invalid authenticator data');
        $flags=ord($data[32]);
        if(($flags&0x05)!==0x05||(($flags&0x10)!==0&&($flags&0x08)===0)||((($flags&0x40)!==0)!==$create))throw new AccountException(400,'Invalid authenticator flags');
    }

    private static function challengeCookie(string $token,int $expires): void
    {
        setcookie(self::cookieName(),$token,['expires'=>$expires,'path'=>Environment::cookiePath(),'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }

    private static function challengeToken(): string
    {
        $token=$_COOKIE[self::cookieName()]??'';
        return is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)?$token:'';
    }

    private static function storeChallenge(\PDO $db,WebAuthn $wa,array $settings,string $purpose,?array $user,?string $session,?string $name): void
    {
        $old=self::challengeToken();$now=time();$token=Core::token();
        if($old!=='')$db->prepare('DELETE FROM passkey_challenges WHERE token_hash=?')->execute([hash('sha256',$old)]);
        $db->prepare('DELETE FROM passkey_challenges WHERE expires_at<=? LIMIT 1000')->execute([$now]);
        $db->prepare('INSERT INTO passkey_challenges(token_hash,challenge,purpose,user_id,session_hash,credential_version,origin,name,expires_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([
            hash('sha256',$token),$wa->getChallenge()->getBinaryString(),$purpose,$user['id']??null,$session===null?null:hash('sha256',$session),$user===null?null:hash('sha256',$user['password_hash']),$settings['origin'],$name,$now+180
        ]);
        self::challengeCookie($token,$now+180);
    }

    /** Consume the challenge before cryptographic verification, including failed attempts. */
    private static function consumeChallenge(\PDO $db,array $settings,string $purpose,?string $user=null,?string $session=null): array
    {
        $token=self::challengeToken();self::challengeCookie('',time()-3600);
        if($token==='')throw new AccountException(400,'Passkey challenge expired; start again');
        $hash=hash('sha256',$token);
        $db->beginTransaction();
        try{
            $q=$db->prepare('SELECT * FROM passkey_challenges WHERE token_hash=? FOR UPDATE');$q->execute([$hash]);$row=$q->fetch(\PDO::FETCH_ASSOC);
            $db->prepare('DELETE FROM passkey_challenges WHERE token_hash=?')->execute([$hash]);$db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        if(!$row||$row['purpose']!==$purpose||$row['origin']!==$settings['origin']||(int)$row['expires_at']<=time()||($user===null?$row['user_id']!==null:(string)$row['user_id']!==$user)||($session===null?$row['session_hash']!==null:!hash_equals((string)$row['session_hash'],hash('sha256',$session))))throw new AccountException(400,'Passkey challenge expired or invalid; start again');
        return $row;
    }

    public static function list(\PDO $db,string $id): array
    {
        $q=$db->prepare('SELECT credential_hash AS id,name,rp_id,created_at,last_used_at FROM user_passkeys WHERE user_id=? ORDER BY created_at DESC');$q->execute([$id]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    private static function handle(\PDO $db,string $id): string
    {
        $db->prepare('INSERT INTO passkey_user_handles(user_id,user_handle) VALUES (?,?) ON DUPLICATE KEY UPDATE user_id=user_id')->execute([$id,random_bytes(32)]);
        $q=$db->prepare('SELECT user_handle FROM passkey_user_handles WHERE user_id=?');$q->execute([$id]);$handle=$q->fetchColumn();
        if(!is_string($handle)||strlen($handle)!==32)throw new \RuntimeException('Passkey user handle unavailable');
        return $handle;
    }

    public static function createOptions(\PDO $db,string $id,string $cookie,array $body,array $config,array $server,string $ip): array
    {
        $settings=self::requireSettings($config,$server);
        $name=$body['name']??'My passkey';
        if(!is_string($name)||strlen(trim($name))<1||strlen($name)>80||preg_match('/[\x00-\x1f\x7f]/',$name))throw new \InvalidArgumentException('Invalid passkey name');
        $user=UserAccounts::confirmPassword($db,$id,$body['current_password']??null,$ip);
        $q=$db->prepare('SELECT credential_id FROM user_passkeys WHERE user_id=? AND rp_id=?');$q->execute([$id,$settings['rp_id']]);$existing=$q->fetchAll(\PDO::FETCH_COLUMN);
        if(count(self::list($db,$id))>=10)throw new AccountException(409,'Remove a passkey before adding another');
        $wa=self::library($settings);
        $args=$wa->getCreateArgs(self::handle($db,$id),$user['email'],$user['email'],120,true,true,null,$existing);
        // ES256 and RS256 are the supported library key paths; do not advertise EdDSA.
        $args->publicKey->pubKeyCredParams=array_values(array_filter($args->publicKey->pubKeyCredParams,static fn($p)=>in_array($p->alg,[-7,-257],true)));
        unset($args->publicKey->extensions);
        self::storeChallenge($db,$wa,$settings,'create',$user,$cookie,trim($name));
        return ['publicKey'=>$args->publicKey];
    }

    /** Accept only keys from the advertised algorithms. */
    private static function supportedKey(mixed $pem): bool
    {
        if(!is_string($pem)||strlen($pem)>4096)return false;
        $key=openssl_pkey_get_public($pem);if($key===false)return false;$details=openssl_pkey_get_details($key);
        return is_array($details)&&(($details['type']===OPENSSL_KEYTYPE_EC&&($details['ec']['curve_name']??'')==='prime256v1')||($details['type']===OPENSSL_KEYTYPE_RSA&&$details['bits']>=2048&&$details['bits']<=4096));
    }

    public static function createFinish(\PDO $db,string $id,string $cookie,array $body,array $config,array $server): void
    {
        $settings=self::requireSettings($config,$server);
        $challenge=self::consumeChallenge($db,$settings,'create',$id,$cookie);
        $client=self::decode($body['clientDataJSON']??null,8192);$attestation=self::decode($body['attestationObject']??null,65536);$credential=self::decode($body['rawId']??null,1023);
        self::clientData($client,$settings['origin'],'webauthn.create',$challenge['challenge']);
        try{
            $decoded=CborDecoder::decode($attestation);
            if(!is_array($decoded)||($decoded['fmt']??null)!=='none'||($decoded['attStmt']??null)!==[]||!(($decoded['authData']??null) instanceof ByteBuffer))throw new \RuntimeException('Invalid none attestation');
            self::flags($decoded['authData']->getBinaryString(),true);
            $wa=self::library($settings);
            $result=$wa->processCreate($client,$attestation,$challenge['challenge'],true,true,false);
            if(!is_string($result->credentialId??null)||!hash_equals($credential,$result->credentialId)||!self::supportedKey($result->credentialPublicKey??null))throw new \RuntimeException('Unsupported credential');
        }catch(\Throwable){throw new AccountException(400,'Passkey registration could not be verified');}
        $db->beginTransaction();
        try{
            $user=UserAccounts::byId($db,$id,true);
            if(!$user||!$user['enabled']||!UserAccounts::sessionActive($db,$id,$cookie,$config)||!hash_equals((string)$challenge['credential_version'],hash('sha256',$user['password_hash'])))throw new AccountException(403,'Account credentials changed; start again');
            if(count(self::list($db,$id))>=10)throw new AccountException(409,'Remove a passkey before adding another');
            try{
                $db->prepare('INSERT INTO user_passkeys(credential_hash,credential_id,user_id,rp_id,public_key,signature_counter,name,created_at) VALUES (?,?,?,?,?,?,?,?)')->execute([hash('sha256',$credential),$credential,$id,$settings['rp_id'],$result->credentialPublicKey,(int)($result->signatureCounter??0),$challenge['name'],time()]);
            }catch(\PDOException $e){if((int)($e->errorInfo[1]??0)===1062)throw new AccountException(409,'Passkey already registered');throw $e;}
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    public static function getOptions(\PDO $db,array $config,array $server,string $ip): array
    {
        $settings=self::requireSettings($config,$server);UserAccounts::passkeyLimit($db,$ip);
        $wa=self::library($settings);$args=$wa->getGetArgs([],120,true,true,true,true,true,true);
        self::storeChallenge($db,$wa,$settings,'get',null,null,null);
        return ['publicKey'=>$args->publicKey];
    }

    public static function getFinish(\PDO $db,string $cookie,array $body,array $config,array $server,string $ip): void
    {
        $settings=self::requireSettings($config,$server);UserAccounts::passkeyLimit($db,$ip);
        $remember=BrowserSession::remember($body);
        $challenge=self::consumeChallenge($db,$settings,'get');
        $client=self::decode($body['clientDataJSON']??null,8192);$authData=self::decode($body['authenticatorData']??null,8192,37);$signature=self::decode($body['signature']??null,2048);$credential=self::decode($body['rawId']??null,1023);$handle=self::decode($body['userHandle']??null,32,32);
        self::clientData($client,$settings['origin'],'webauthn.get',$challenge['challenge']);self::flags($authData,false);
        $hash=hash('sha256',$credential);$q=$db->prepare('SELECT user_id FROM user_passkeys WHERE credential_hash=? AND rp_id=?');$q->execute([$hash,$settings['rp_id']]);$id=$q->fetchColumn();
        if($id===false)throw new AccountException(401,'Passkey sign-in failed');
        $db->beginTransaction();
        try{
            $user=UserAccounts::byId($db,(string)$id,true);
            if(!$user||!$user['enabled'])throw new AccountException(401,'Passkey sign-in failed');
            $q=$db->prepare('SELECT p.*,h.user_handle FROM user_passkeys p JOIN passkey_user_handles h ON h.user_id=p.user_id WHERE p.credential_hash=? AND p.user_id=? AND p.rp_id=? FOR UPDATE');$q->execute([$hash,$id,$settings['rp_id']]);$stored=$q->fetch(\PDO::FETCH_ASSOC);
            if(!$stored||!hash_equals($stored['credential_id'],$credential)||!hash_equals($stored['user_handle'],$handle))throw new AccountException(401,'Passkey sign-in failed');
            try{
                $wa=self::library($settings);
                if(!$wa->processGet($client,$authData,$signature,$stored['public_key'],$challenge['challenge'],(int)$stored['signature_counter'],true,true))throw new \RuntimeException('Invalid assertion');
                $counter=$wa->getSignatureCounter()??0;
            }catch(\Throwable){throw new AccountException(401,'Passkey sign-in failed');}
            $db->prepare('UPDATE user_passkeys SET signature_counter=?,last_used_at=? WHERE credential_hash=?')->execute([$counter,time(),$hash]);
            [$token,$expires]=UserAccounts::createSession($db,(string)$id,$cookie,$config);$db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        BrowserSession::cookie($token,BrowserSession::cookieExpiry($expires,$remember));
    }

    public static function remove(\PDO $db,string $id,string $credential,array $body,string $ip): void
    {
        $account=UserAccounts::confirmPassword($db,$id,$body['current_password']??null,$ip);
        $db->beginTransaction();
        try{
            $user=UserAccounts::byId($db,$id,true);
            if(!$user||!$user['enabled']||$user['password_hash']!==$account['password_hash'])throw new AccountException(403,'Account credentials changed');
            $q=$db->prepare('DELETE FROM user_passkeys WHERE credential_hash=? AND user_id=?');$q->execute([$credential,$id]);
            if($q->rowCount()!==1)throw new AccountException(404,'Passkey not found');
            UserAccounts::revokeUserSessions($db,$id);$db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
}
