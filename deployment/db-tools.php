<?php
declare(strict_types=1);
/* Private deployment helper. All secrets travel over stdin/stdout pipes only. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
function connection(array $config): PDO {
    return new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
}
function input(): array {
    $value=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new RuntimeException('Invalid input');
    return $value;
}
function saveConfig(string $path,array $config): void {
    if (file_exists($path) || is_link($path)) throw new RuntimeException('Config destination exists');
    $body="<?php\ndeclare(strict_types=1);\nreturn ".var_export($config,true).";\n";
    if (file_put_contents($path,$body,LOCK_EX)!==strlen($body)) throw new RuntimeException('Config write failed');
    chmod($path,0640);
}
try {
    $mode=$argv[1]??'';
    if ($mode==='inspect') {
        $c=require $argv[2];
        if (!is_array($c) || !is_string($c['dsn']??null) || !str_starts_with($c['dsn'],'mysql:')) throw new RuntimeException('Unsupported configuration');
        $fields=[];
        foreach (explode(';',substr($c['dsn'],6)) as $field) if (str_contains($field,'=')) { [$key,$value]=explode('=',$field,2); $fields[trim($key)]=$value; }
        $db=connection($c);
        $email=$db->query("SELECT email FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();
        if (!is_string($email) || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('No valid administrator email');
        $providers=$c['providers']['tado_gen1']??[];
        echo json_encode(['database'=>$db->query('SELECT DATABASE()')->fetchColumn(),'database_user'=>$c['user'],'dsn_fields'=>$fields,'server_uuid'=>$db->query('SELECT @@server_uuid')->fetchColumn(),'key_file'=>$providers['encryption_key_file']??'/etc/climate-gateway/tado.key','admin_email'=>$email,'physical_control_enabled'=>(bool)($c['physical_control']['enabled']??false),'cloud_enabled'=>(bool)($providers['enabled']??true)],JSON_THROW_ON_ERROR);
    } elseif ($mode==='configure-beta') {
        $c=require $argv[2]; $values=input();
        $c['providers']['tado_gen1']['encryption_key_file']=$values['key_file'];
        $c['physical_control']['enabled']=false;
        $c['passkeys']['enabled']=false;
        $c['passkeys']['origin']=$values['origin'];
        saveConfig($argv[3],$c);
    } elseif ($mode==='configure-production') {
        $c=require $argv[2]; $values=input();
        $c['dsn']=$values['dsn']; $c['user']=$values['user']; $c['password']=$values['password'];
        $c['providers']['tado_gen1']['encryption_key_file']=$values['key_file'];
        $c['physical_control']['enabled']=false;
        $c['passkeys']['enabled']=false;
        $c['passkeys']['origin']=$values['origin'];
        saveConfig($argv[3],$c);
    } elseif ($mode==='initialize') {
        $values=input(); $email=$values['email']??null;
        if (!is_string($email) || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid administrator email');
        $c=require $argv[2]; $db=connection($c);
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
        $db->prepare('INSERT INTO tenants(name) VALUES (?)')->execute(['Climate Control production']); $tenant=$db->lastInsertId();
        $db->prepare('INSERT INTO users(tenant_id,email,password_hash,role) VALUES (?,?,?,?)')->execute([$tenant,$email,password_hash($password,PASSWORD_ARGON2ID),'admin']); $user=$db->lastInsertId();
        $db->prepare('INSERT INTO api_keys(user_id,token_hash) VALUES (?,?)')->execute([$user,hash('sha256',$apiKey)]);
        $db->commit();
        echo json_encode(['administrator_email'=>$email,'administrator_password'=>$password,'api_key'=>$apiKey,'note'=>'The v0.5.22 application signs in using the API key. Production has a fresh database and no provider credentials. Physical control is disabled.'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
    } elseif ($mode==='probe') {
        $c=require $argv[2]; $db=connection($c);
        echo json_encode(['database'=>$db->query('SELECT DATABASE()')->fetchColumn(),'tables'=>(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),'server_uuid'=>$db->query('SELECT @@server_uuid')->fetchColumn()],JSON_THROW_ON_ERROR);
    } else throw new RuntimeException('Unknown helper mode');
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,'Deployment database helper failed: '.get_class($e).'; code '.preg_replace('/[^A-Za-z0-9_-]/','',(string)$e->getCode())."\n");
    exit(1);
}
