<?php
declare(strict_types=1);
/* Private CLI helper. Never execute a legacy configuration while planning reset. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
function freshInput(): array {
    $value=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new RuntimeException('Invalid input');
    return $value;
}
function freshConnection(array $config): PDO {
    return new PDO($config['dsn'],$config['user'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function freshFields(string $dsn): array {
    if (!str_starts_with($dsn,'mysql:')) throw new RuntimeException('Unsupported DSN');
    $fields=[];
    foreach (explode(';',substr($dsn,6)) as $field) if (str_contains($field,'=')) { [$key,$value]=explode('=',$field,2); $fields[trim($key)]=$value; }
    return $fields;
}
function literalString(array|string $token): string {
    if (!is_array($token) || $token[0]!==T_CONSTANT_ENCAPSED_STRING) throw new RuntimeException('Expected literal configuration value');
    $text=$token[1]; $quote=$text[0]; $body=substr($text,1,-1);
    if ($quote==="'") return str_replace(["\\'","\\\\"],["'","\\"],$body);
    /* Identities/paths need no PHP interpolation or exotic escape handling. */
    if ($quote!=='"' || str_contains($body,'\\') || str_contains($body,'$')) throw new RuntimeException('Unsupported literal escaping');
    return $body;
}
function staticIdentity(string $path): array {
    $body=file_get_contents($path);
    if (!is_string($body) || strlen($body)>1048576) throw new RuntimeException('Invalid configuration file');
    $tokens=array_values(array_filter(token_get_all($body),fn($t)=>!is_array($t)||!in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)));
    $start=null;
    foreach ($tokens as $i=>$t) if (is_array($t) && $t[0]===T_RETURN) { if ($start!==null) throw new RuntimeException('Ambiguous configuration return'); $start=$i+1; }
    if ($start===null) throw new RuntimeException('No literal configuration return');
    if (is_array($tokens[$start]??null) && $tokens[$start][0]===T_ARRAY) $start++;
    if (!in_array($tokens[$start]??null,['[','('],true)) throw new RuntimeException('Expected literal configuration array');
    $depth=1; $values=[];
    for ($i=$start+1;$i<count($tokens) && $depth>0;$i++) {
        $t=$tokens[$i];
        if (is_string($t) && in_array($t,['[','('],true)) { $depth++; continue; }
        if (is_string($t) && in_array($t,[']',')'],true)) { $depth--; continue; }
        if (!is_array($t) || $t[0]!==T_CONSTANT_ENCAPSED_STRING || !is_array($tokens[$i+1]??null) || $tokens[$i+1][0]!==T_DOUBLE_ARROW) continue;
        $name=literalString($t);
        if (($depth===1 && in_array($name,['dsn','user'],true)) || $name==='encryption_key_file') {
            if (isset($values[$name])) throw new RuntimeException('Repeated identity key');
            $values[$name]=literalString($tokens[$i+2]??'');
            if (!in_array($tokens[$i+3]??null,[',',']',')'],true)) throw new RuntimeException('Computed identity value');
        }
    }
    if (!isset($values['dsn'],$values['user'])) throw new RuntimeException('Missing literal identity');
    $fields=freshFields($values['dsn']);
    return ['database'=>$fields['dbname']??null,'database_user'=>$values['user'],'dsn_fields'=>$fields,'key_file'=>$values['encryption_key_file']??'/etc/climate-gateway/tado.key'];
}
try {
    $mode=$argv[1]??'';
    if ($mode==='static-identity') {
        echo json_encode(staticIdentity($argv[2]),JSON_THROW_ON_ERROR);
    } elseif ($mode==='validate-email') {
        $values=freshInput();
        if (!is_string($values['email']??null) || !filter_var($values['email'],FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid email');
        echo "valid\n";
    } elseif ($mode==='configure') {
        /* This template belongs to the verified release, never to the old install. */
        $c=require $argv[2]; $values=freshInput();
        $c['dsn']=$values['dsn']; $c['user']=$values['user']; $c['password']=$values['password'];
        $c['providers']['tado_gen1']['encryption_key_file']=$values['key_file'];
        $c['physical_control']['enabled']=false;
        $c['hap']['prefer_measurements']=false;
        $c['passkeys']['enabled']=false; $c['passkeys']['origin']=$values['origin'];
        $path=$argv[3];
        if (file_exists($path)||is_link($path)) throw new RuntimeException('Configuration already exists');
        $body="<?php\ndeclare(strict_types=1);\nreturn ".var_export($c,true).";\n";
        if (file_put_contents($path,$body,LOCK_EX)!==strlen($body)) throw new RuntimeException('Configuration write failed');
        chmod($path,0640);
    } elseif ($mode==='initialize') {
        $values=freshInput(); $email=$values['email']??null; $environment=$values['environment']??null;
        if (!is_string($email)||!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($environment,['production','beta'],true)) throw new RuntimeException('Invalid bootstrap identity');
        $c=require $argv[2]; $db=freshConnection($c);
        if ($db->query('SHOW FULL TABLES')->fetch()) throw new RuntimeException('Fresh database is not empty');
        $files=glob($argv[3].'/migrations/*.sql'); sort($files,SORT_STRING);
        $expected=(int)$argv[4];
        if (count($files)!==$expected || $expected<1) throw new RuntimeException('Wrong migration set');
        foreach ($files as $index=>$file) {
            if (basename($file)!==sprintf('%03d.sql',$index+1)) throw new RuntimeException('Migration gap');
            foreach (explode(';',file_get_contents($file)) as $sql) if (trim($sql)!=='') $db->exec($sql);
        }
        $password=bin2hex(random_bytes(24)); $apiKey=bin2hex(random_bytes(32));
        $db->beginTransaction();
        $db->prepare('INSERT INTO tenants(name) VALUES (?)')->execute(['Climate Control '.$environment]); $tenant=$db->lastInsertId();
        $db->prepare('INSERT INTO users(tenant_id,email,password_hash,role) VALUES (?,?,?,?)')->execute([$tenant,$email,password_hash($password,PASSWORD_ARGON2ID),'admin']); $user=$db->lastInsertId();
        $db->prepare('INSERT INTO api_keys(user_id,token_hash) VALUES (?,?)')->execute([$user,hash('sha256',$apiKey)]);
        $db->commit();
        echo json_encode(['environment'=>$environment,'administrator_email'=>$email,'administrator_password'=>$password,'api_key'=>$apiKey,'note'=>'Fresh installation. Sign in using the administrator email and password or API key. No Tado authorization, provider accounts, HAP pairings, history or old API keys were imported. Physical control is disabled.'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
    } elseif ($mode==='probe'||$mode==='inspect') {
        $c=require $argv[2]; $db=freshConnection($c); $fields=freshFields($c['dsn']);
        $result=['database'=>$db->query('SELECT DATABASE()')->fetchColumn(),'database_user'=>$c['user'],'dsn_fields'=>$fields,'tables'=>(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),'server_uuid'=>$db->query('SELECT @@server_uuid')->fetchColumn(),'key_file'=>$c['providers']['tado_gen1']['encryption_key_file']];
        echo json_encode($result,JSON_THROW_ON_ERROR);
    } else throw new RuntimeException('Unknown helper mode');
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,'Fresh database helper failed: '.get_class($e).'; code '.preg_replace('/[^A-Za-z0-9_-]/','',(string)$e->getCode())."\n");
    exit(1);
}
