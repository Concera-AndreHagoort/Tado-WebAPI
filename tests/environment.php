<?php

declare(strict_types=1);
require_once __DIR__ . '/../src/Environment.php';
require_once __DIR__ . '/../src/BrowserSession.php';
require_once __DIR__ . '/../src/Control.php';
require_once __DIR__ . '/../src/ProviderConfig.php';
require_once __DIR__ . '/../src/Tado.php';
use Climate\Environment;
use Climate\BrowserSession;
use Climate\Control;
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$variables = ['CLIMATE_ENVIRONMENT','CLIMATE_BASE_PATH','CLIMATE_CONFIG','CLIMATE_HAP_STATE','CLIMATE_HAP_SOCKET','CLIMATE_MONITOR_STATE','CLIMATE_PASSKEY_AUTOLOAD','STATE_DIRECTORY'];
$saved=[]; foreach ($variables as $v) { $saved[$v]=getenv($v); putenv($v); }
$dir=sys_get_temp_dir().'/climate-environment-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try {
    check(Environment::name()==='legacy' && Environment::basePath()==='', 'Legacy context');
    check(BrowserSession::cookieName()===BrowserSession::COOKIE && Environment::cookiePath()==='/', 'Legacy session cookie');
    check(Environment::hapState()==='/var/lib/climate-gateway/hap', 'Legacy HAP path');
    putenv('CLIMATE_ENVIRONMENT=production');
    check(Environment::cookieName('session')==='__Host-climate_production_session' && Environment::cookiePath()==='/', 'Production session cookie');
    check(Environment::routePath('/api/v1/session')==='/api/v1/session', 'Root API remains unchanged');
    check(Environment::hapState()==='/var/lib/climate-control/production/hap', 'Production HAP state');
    check(Environment::hapSocket()==='/run/climate-control-production-hap/control.sock', 'Production HAP socket');
    check(Control::enabled(['physical_control'=>['enabled'=>true]]), 'Production explicit control');
    file_put_contents($dir.'/key',str_repeat('a',64));
    $config=['dsn'=>'mysql:dbname=production;host=localhost','physical_control'=>['enabled'=>true],'providers'=>['tado_gen1'=>['encryption_key_file'=>$dir.'/key']]];
    file_put_contents($dir.'/config.php','<?php return '.var_export($config,true).';');putenv('CLIMATE_CONFIG='.$dir.'/config.php');
    $productionLock=Environment::lockName('1');
    check(strlen($productionLock)<=64 && $productionLock!==Environment::lockName('2'),'Bounded tenant lock');
    putenv('CLIMATE_ENVIRONMENT=beta');
    check(Environment::basePath()==='/beta' && Environment::cookiePath()==='/beta/', 'Beta scope');
    check(BrowserSession::cookieName()==='__Secure-climate_beta_session' && Environment::cookieName('passkey')==='__Secure-climate_beta_passkey', 'Beta cookie names');
    check(Environment::routePath('/beta/api/v1/session')==='/api/v1/session' && Environment::routePath('/beta/')==='/' && Environment::routePath('/beta')==='/', 'Beta API routing');
    foreach(['/api/v1/session','/betamax/api/v1/session','//beta/api/v1/session','/beta2/',''] as $path) check(Environment::routePath($path)===null,'Reject out-of-scope path '.$path);
    check(Environment::lockName('1')!==$productionLock,'Separate environment locks');
    $oldLock=Environment::lockName('1');$config['dsn']='mysql:dbname=beta;host=localhost';file_put_contents($dir.'/config.php','<?php return '.var_export($config,true).';');
    check(Environment::lockName('1')!==$oldLock,'Separate database locks');
    foreach([[],['physical_control'=>['enabled'=>true]],['physical_control'=>['enabled'=>false]],['physical_control'=>true]] as $c) check(!Control::enabled($c),'Beta physical control forced off');
    check(!Control::allowed(['physical_control'=>['enabled'=>true]],'admin','HEATING'),'Admin cannot override beta guard');
    class NoDatabaseAccess extends PDO { public function __construct() {} public function prepare(string $query,array $options=[]): PDOStatement|false { throw new RuntimeException('Unexpected database access'); } }
    $tado=new Climate\Tado(new NoDatabaseAccess(),'1');
    try { $tado->control('tado_gen1:1:2','1',['mode'=>'off'],[]); throw new RuntimeException('Beta write accepted'); }
    catch (DomainException $e) { check($e->getMessage()==='Physical control disabled','Beta rejects physical write before provider access'); }
    putenv('CLIMATE_BASE_PATH=');
    try { Environment::basePath(); throw new RuntimeException('Wrong beta base accepted'); } catch (RuntimeException $e) { check($e->getMessage()==='Invalid deployment base path','Reject inconsistent configuration'); }
    putenv('CLIMATE_BASE_PATH');
    putenv('STATE_DIRECTORY=/tmp/other-unit');
    check(Environment::monitorState()==='/var/lib/climate-control/beta/monitor','Explicit environment overrides unrelated systemd state');
    check(Environment::hapState()==='/var/lib/climate-control/beta/hap','HAP state stays separate');
    putenv('CLIMATE_HAP_STATE=/custom/beta/hap');putenv('CLIMATE_HAP_SOCKET=/custom/beta/control.sock');putenv('CLIMATE_MONITOR_STATE=/custom/beta/monitor');putenv('CLIMATE_PASSKEY_AUTOLOAD=/custom/readonly/vendor/autoload.php');
    check(Environment::hapState()==='/custom/beta/hap' && Environment::hapSocket()==='/custom/beta/control.sock' && Environment::monitorState()==='/custom/beta/monitor' && Environment::passkeyAutoload()==='/custom/readonly/vendor/autoload.php','Explicit path overrides');
    putenv('CLIMATE_HAP_STATE=relative');
    try { Environment::hapState(); throw new RuntimeException('Relative state accepted'); } catch (RuntimeException $e) { check(str_starts_with($e->getMessage(),'Invalid deployment path:'),'Reject relative state'); }
    putenv('CLIMATE_ENVIRONMENT=unknown');
    try { Environment::name(); throw new RuntimeException('Unknown environment accepted'); } catch (RuntimeException $e) { check($e->getMessage()==='Invalid deployment environment','Reject unknown environment'); }
} finally {
    foreach($saved as $k=>$v) putenv($v===false?$k:$k.'='.$v);
    foreach(['config.php','key'] as $name) if(is_file($dir.'/'.$name))unlink($dir.'/'.$name);rmdir($dir);
}
echo "Environment routing, cookies, state, named locks and beta control tests passed\n";
