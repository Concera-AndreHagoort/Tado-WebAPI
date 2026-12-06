<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0 || !stream_isatty(STDIN) || !stream_isatty(STDOUT) || $argc !== 1) {
    fwrite(STDERR, "Run as root in an interactive terminal after initializing the schema.\n"); exit(1);
}
require __DIR__.'/../src/Core.php';
require __DIR__.'/../src/UserAccounts.php';
use Climate\Core;
use Climate\UserAccounts;
function setupInput(string $prompt): string {
    echo $prompt; $line=fgets(STDIN);
    if ($line===false) throw new RuntimeException('Input cancelled.');
    return rtrim($line,"\r\n");
}
$mode=null;
$restore=static function()use(&$mode):void { if($mode!==null){exec('stty '.escapeshellarg($mode).' < /dev/tty',$unused,$status);if($status===0)$mode=null;} };
register_shutdown_function($restore);
if(function_exists('pcntl_async_signals')){pcntl_async_signals(true);foreach([SIGINT,SIGTERM,SIGHUP] as $signal)pcntl_signal($signal,static function(int $signal)use($restore):never{$restore();exit(128+$signal);});}
$db=null;
try {
    $db=Core::db();
    if($db->query('SELECT 1 FROM tenants LIMIT 1')->fetchColumn() || $db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn())throw new RuntimeException('Installation already contains accounts. Use bin/tools/reset-password.php instead.');
    $email=UserAccounts::email(setupInput('Administrator email: '));
    exec('stty -g < /dev/tty',$out,$status);if($status!==0||count($out)!==1)throw new RuntimeException('Cannot read terminal settings.');
    $mode=trim($out[0]);
    try{exec('stty -echo < /dev/tty',$unused,$status);if($status!==0)throw new RuntimeException('Cannot hide input.');$password=setupInput('Password (14-1024 bytes): ');echo "\n";$confirm=setupInput('Repeat password: ');echo "\n";}finally{$restore();}
    if($mode!==null||$password!==$confirm)throw new RuntimeException('Password confirmation or terminal restoration failed.');
    $hash=password_hash(UserAccounts::password($password,true),PASSWORD_ARGON2ID);unset($password,$confirm);
    if((int)$db->query("SELECT GET_LOCK('climate-gateway-initial-account',10)")->fetchColumn()!==1)throw new RuntimeException('Another setup is running.');
    $db->beginTransaction();
    if($db->query('SELECT 1 FROM tenants LIMIT 1')->fetchColumn() || $db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn())throw new RuntimeException('Installation already contains accounts.');
    $db->prepare('INSERT INTO tenants(name) VALUES (?)')->execute(['New installation']);$tenant=$db->lastInsertId();
    $db->prepare('INSERT INTO users(tenant_id,email,password_hash,role) VALUES (?,?,?,?)')->execute([$tenant,$email,$hash,'admin']);$uid=$db->lastInsertId();
    $db->prepare('INSERT INTO zones(tenant_id,name,temperature) VALUES (?,?,?)')->execute([$tenant,'Demo room',20.4]);
    $key=Core::token();$db->prepare('INSERT INTO api_keys(user_id,token_hash) VALUES (?,?)')->execute([$uid,hash('sha256',$key)]);
    $db->commit();echo "API key (shown once; store securely): $key\n";
} catch(Throwable $e){if($db&&$db->inTransaction())$db->rollBack();fwrite(STDERR,($e instanceof PDOException?'Database setup failed.':$e->getMessage())."\n");exit(1);}
