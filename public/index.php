<?php

declare(strict_types=1);

require __DIR__ . '/../src/Core.php';
require_once __DIR__ . '/../src/Control.php';
require __DIR__ . '/../src/ProviderConfig.php';
require __DIR__ . '/../src/Tado.php';
require __DIR__ . '/../src/Inventory.php';
require __DIR__ . '/../src/Monitoring.php';
require __DIR__ . '/../src/Performance.php';
require __DIR__ . '/../src/Forecast.php';
require_once __DIR__ . '/../src/Tolerances.php';
require_once __DIR__ . '/../src/PredictionHistory.php';
require __DIR__ . '/../src/BrowserSession.php';
require __DIR__ . '/../src/UserAccounts.php';
require __DIR__ . '/../src/Passkeys.php';
require __DIR__ . '/../src/Audit.php';
require __DIR__ . '/../src/Hap.php';
require __DIR__ . '/../src/HapProviders.php';
require __DIR__ . '/../src/HapInventory.php';
require_once __DIR__ . '/../src/HapConnections.php';
require __DIR__ . '/../src/Measurements.php';
require_once __DIR__ . '/../src/LocalProviders.php';
require_once __DIR__ . '/../src/DeviceTiles.php';
require __DIR__ . '/../src/Topology.php';
require_once __DIR__ . '/../src/Rooms.php';
require_once __DIR__ . '/../src/DeviceHistory.php';
use Climate\BrowserSession;
use Climate\Core;
use Climate\UserAccounts;
use Climate\Passkeys;
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
$environment = Climate\Environment::name();
if ($environment !== 'legacy') header('X-Climate-Environment: ' . $environment);
$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$basePath = Climate\Environment::basePath();
if ($basePath !== '' && $requestPath === $basePath) {
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $basePath . '/' . ($query === '' ? '' : '?' . $query), true, 308);
    exit;
}
$path = Climate\Environment::routePath(is_string($requestPath) ? $requestPath : null);
if ($path === null) { http_response_code(404); exit; }
$method = $_SERVER['REQUEST_METHOD'];
if ($path === '/' || $path === '/app.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/app.html');
    exit;
}
header('Content-Type: application/json');

/**
 * Send a successful JSON API response and terminate.
 *
 * @param array<mixed> $data
 * @param int $status
 * @return never
 */
function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(['data' => $data, 'meta' => ['api_version' => '1.0']], JSON_THROW_ON_ERROR);
    exit;
}

/**
 * Send a problem JSON response and terminate.
 *
 * @param int $status
 * @param string $title
 * @return never
 */
function fail(int $status, string $title): never
{
    http_response_code($status);
    header('Content-Type: application/problem+json');
    echo json_encode(['type' => 'about:blank', 'title' => $title, 'status' => $status]);
    exit;
}
/** Bound credential requests and reject non-object JSON. */
function accountBody(int $limit=8192, bool $allowEmpty=false): array
{
    $raw=file_get_contents('php://input',false,null,0,$limit+1);
    if (strlen($raw)>$limit) fail(413,'Request too large');
    if ($allowEmpty && $raw === '') return [];
    $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($body) || array_is_list($body)) fail(422,'Invalid request body');
    return $body;
}
try {
    $db = Core::db();
    $cookie = $_COOKIE[BrowserSession::cookieName()] ?? '';
    if (!is_string($cookie)) $cookie='';
    $bearer = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $sessionPath = $path === '/api/v1/session';
    $ip = filter_var($_SERVER['REMOTE_ADDR']??'',FILTER_VALIDATE_IP) ?: 'unknown';
    if ($path==='/api/v1/auth/options') {
        if($method!=='GET')fail(405,'Method not allowed');
        reply(['passkeys_available'=>Passkeys::available(require Climate\Environment::configFile(),$_SERVER)]);
    }
    if ($path==='/api/v1/auth/passkey/options' || $path==='/api/v1/auth/passkey/finish') {
        if($method!=='POST')fail(405,'Method not allowed');
        if($bearer!==''||!BrowserSession::sameOrigin($_SERVER))fail(403,'Invalid login origin');
        $config=require Climate\Environment::configFile();
        if($path==='/api/v1/auth/passkey/options')reply(Passkeys::getOptions($db,$config,$_SERVER,$ip));
        Passkeys::getFinish($db,$cookie,accountBody(131072),$config,$_SERVER,$ip);
        reply(['status'=>'connected']);
    }
    if ($path==='/api/v1/auth/password') {
        if ($method!=='POST') fail(405,'Method not allowed');
        if ($bearer!=='' || !BrowserSession::sameOrigin($_SERVER)) fail(403,'Invalid login origin');
        UserAccounts::login($db,accountBody(),$ip,$cookie,require Climate\Environment::configFile());
        reply(['status'=>'connected']);
    }
    if ($sessionPath && $method === 'DELETE') {
        if (!BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid request origin');
        BrowserSession::revoke($db, $cookie);
        BrowserSession::cookie('', time() - 3600);
        reply(['status' => 'signed_out']);
    }
    $accountSession=false;
    if ($bearer !== '') {
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $bearer, $m)) fail(401, 'Invalid credentials');
        $q = $db->prepare('SELECT k.id AS key_id,u.id AS user_id,u.tenant_id,u.role FROM api_keys k JOIN users u ON u.id=k.user_id LEFT JOIN user_account_state a ON a.user_id=u.id WHERE k.token_hash=? AND COALESCE(a.enabled,1)=1');
        $q->execute([hash('sha256', $m[1])]);
        $user=$q->fetch(PDO::FETCH_ASSOC);
    } else {
        if (!preg_match('/^[a-f0-9]{64}$/D', $cookie)) fail(401, 'Authentication required');
        if ($method !== 'GET' && !BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid request origin');
        [, $idle] = BrowserSession::limits(require Climate\Environment::configFile());
        $parameters=[hash('sha256', $cookie),time(),time()-$idle];
        $q = $db->prepare('SELECT k.id AS key_id,u.id AS user_id,u.tenant_id,u.role FROM browser_sessions s JOIN api_keys k ON k.id=s.api_key_id JOIN users u ON u.id=k.user_id LEFT JOIN user_account_state a ON a.user_id=u.id WHERE s.token_hash=? AND s.expires_at>? AND s.last_seen>? AND COALESCE(a.enabled,1)=1');
        $q->execute($parameters);
        $user=$q->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            $q=$db->prepare('SELECT NULL AS key_id,u.id AS user_id,u.tenant_id,u.role FROM account_sessions s JOIN users u ON u.id=s.user_id LEFT JOIN user_account_state a ON a.user_id=u.id WHERE s.token_hash=? AND s.expires_at>? AND s.last_seen>? AND COALESCE(a.enabled,1)=1');
            $q->execute($parameters);
            $user=$q->fetch(PDO::FETCH_ASSOC);
            $accountSession=(bool)$user;
        }
    }
    if (!$user) fail(401, 'Invalid or expired credentials');
    if ($bearer === '') {
        $sessionTable=$accountSession?'account_sessions':'browser_sessions';
        $db->prepare('UPDATE '.$sessionTable.' SET last_seen=? WHERE token_hash=? AND last_seen<?')->execute([time(), hash('sha256', $cookie), time()-60]);
    }
    if ($sessionPath) {
        if ($method === 'POST') {
            if ($bearer === '' || !BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid session request');
            $remember=BrowserSession::remember(accountBody(8192,true));
            [$lifetime, $idle] = BrowserSession::limits(require Climate\Environment::configFile());
            $token = Core::token();
            $expires = time() + $lifetime;
            BrowserSession::revoke($db, $cookie);
            $db->prepare('DELETE FROM browser_sessions WHERE expires_at<=? OR last_seen<=?')->execute([time(), time()-$idle]);
            $db->prepare('INSERT INTO browser_sessions(token_hash,api_key_id,expires_at,last_seen) VALUES (?,?,?,?)')->execute([hash('sha256', $token), $user['key_id'], $expires, time()]);
            BrowserSession::cookie($token, BrowserSession::cookieExpiry($expires, $remember));
        } elseif ($method !== 'GET') fail(405, 'Method not allowed');
        reply(['status' => 'connected']);
    }
    $tenant = $user['tenant_id'];
    if ($path==='/api/v1/topology') {
        if ($user['role']!=='admin' || $bearer!=='') fail(403,'Administrator browser session required');
        $tenant=(string)$tenant;
        $channels=Climate\Measurements::channels($db,$tenant);
        if ($method==='GET') {
            $inventory=Climate\Accounts::inventory($db,$tenant);
            $hap=Climate\HapConnections::scope($inventory['homes'],Climate\HapInventory::snapshots(Climate\Accounts::rows($db,$tenant),$tenant));
            $inventory=Climate\HapInventory::merge($inventory,$hap,time(),true);
            $doc=Climate\Topology::read($db,$tenant);
            if(isset($_GET['entity'])) { if(!is_string($_GET['entity'])) fail(422,'Invalid entity'); reply(['sources'=>Climate\Topology::sources($doc,$_GET['entity'],$channels,time()),'observations'=>Climate\Topology::observations($doc,$_GET['entity'],$inventory['homes'],$hap,time())]); }
            $discovery=array_merge(Climate\Topology::discovery($inventory['homes'],$hap),Climate\LocalProviders::devices($db,$tenant));
            if(($_GET['layout']??'')==='physical')reply(Climate\TopologyLayout::view($doc,$discovery,$channels)+['device_tile_preferences'=>Climate\DeviceTiles::read($db,$tenant),'provider_homes'=>array_values(array_map(static fn($h)=>['id'=>(string)$h['id'],'name'=>$h['name']],array_filter($inventory['homes'],static fn($h)=>($h['provider_enabled']??true)&&!empty($h['zones']))))]);
            reply($doc+['channels'=>$channels,'discovery'=>$discovery]);
        }
        if ($method!=='POST') fail(405,'Method not allowed');
        $body=accountBody();$homes=[];$hap=[];
        if (($body['op']??null)==='import' || (is_string($body['op']??null)&&str_starts_with($body['op'],'physical_'))) {
            $homes=Climate\Accounts::inventory($db,$tenant)['homes'];
            $hap=Climate\HapConnections::scope($homes,Climate\HapInventory::snapshots(Climate\Accounts::rows($db,$tenant),$tenant));
            if (($body['history']??false)===true) $homes=array_merge($homes,Climate\Topology::historicalHomes($db,$tenant));
        }
        $lock=Climate\Rooms::lockName($tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)fail(409,'Room settings busy; retry');
        try{$result=Climate\Topology::mutate($db,$tenant,$body,Climate\Audit::context($user,true,$_SERVER),array_column($channels,'quantity','id'),$homes,$hap);}
        finally{$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
        reply($result);
    }
    if ($path==='/api/v1/user/profile') {
        if ($method!=='GET') fail(405,'Method not allowed');
        reply(UserAccounts::profile($db,(string)$user['user_id'])+['passkeys_available'=>Passkeys::available(require Climate\Environment::configFile(),$_SERVER)]);
    }
    if ($path==='/api/v1/user/password') {
        if ($method!=='PUT') fail(405,'Method not allowed');
        // Account credentials are managed only in authenticated same-origin browser sessions.
        if ($bearer!=='' || !BrowserSession::sameOrigin($_SERVER)) fail(403,'Browser session required');
        UserAccounts::changePassword($db,(string)$user['user_id'],accountBody(),$ip);
        BrowserSession::cookie('',time()-3600);
        reply(['status'=>'password_changed']);
    }
    if ($path==='/api/v1/user/passkeys' || $path==='/api/v1/user/passkeys/options' || $path==='/api/v1/user/passkeys/finish' || preg_match('~^/api/v1/user/passkeys/([a-f0-9]{64})$~D',$path,$passkeyMatch)) {
        if($bearer!=='')fail(403,'Browser session required');
        $id=(string)$user['user_id'];
        if($path==='/api/v1/user/passkeys'&&$method==='GET')reply(Passkeys::list($db,$id));
        if(!BrowserSession::sameOrigin($_SERVER))fail(403,'Invalid request origin');
        $config=require Climate\Environment::configFile();
        if($path==='/api/v1/user/passkeys/options'&&$method==='POST')reply(Passkeys::createOptions($db,$id,$cookie,accountBody(),$config,$_SERVER,$ip));
        if($path==='/api/v1/user/passkeys/finish'&&$method==='POST'){
            Passkeys::createFinish($db,$id,$cookie,accountBody(131072),$config,$_SERVER);
            reply(['status'=>'registered'],201);
        }
        if(isset($passkeyMatch[1])&&$method==='DELETE'){
            Passkeys::remove($db,$id,$passkeyMatch[1],accountBody(),$ip);
            BrowserSession::cookie('',time()-3600);
            reply(['status'=>'removed']);
        }
        fail(405,'Method not allowed');
    }
    if ($path==='/api/v1/admin/users' || preg_match('~^/api/v1/admin/users/([1-9][0-9]{0,19})$~D',$path,$userMatch)) {
        if ($user['role']!=='admin' || $bearer!=='') fail(403,'Administrator browser session required');
        if ($path==='/api/v1/admin/users' && $method==='GET') reply(UserAccounts::list($db,(string)$tenant));
        if (!BrowserSession::sameOrigin($_SERVER)) fail(403,'Invalid request origin');
        if ($path==='/api/v1/admin/users' && $method==='POST') reply(UserAccounts::manage($db,(string)$tenant,(string)$user['user_id'],null,accountBody(),$ip),201);
        if (isset($userMatch[1]) && $method==='PUT') reply(UserAccounts::manage($db,(string)$tenant,(string)$user['user_id'],$userMatch[1],accountBody(),$ip));
        fail(405,'Method not allowed');
    }
    $auditContext = Climate\Audit::context($user, $bearer === '', $_SERVER);
    if ($path === '/api/v1/audit') {
        if (!Climate\Audit::canRead($user['role'])) fail(403, 'Forbidden');
        if ($method !== 'GET') fail(405, 'Method not allowed');
        $home = $_GET['home'] ?? null;
        $scope = $_GET['scope'] ?? null;
        $entity = $_GET['id'] ?? null;
        $cursor = $_GET['cursor'] ?? null;
        if ($scope !== null || $entity !== null) {
            if (!is_string($home) || !is_string($scope) || !is_string($entity) || !in_array($scope,['zone','device'],true)) fail(422,'Invalid audit scope');
            Climate\Audit::validateScope($db,(string)$tenant,$scope,$home,$entity);
        }
        if ($cursor !== null && (!is_string($cursor) || !ctype_digit($cursor) || strlen($cursor)>20)) fail(422,'Invalid audit cursor');
        if ($home !== null && (!is_string($home) || !ctype_digit($home) || strlen($home)>32)) fail(422,'Invalid home');
        $filters=Climate\Audit::filters($_GET);
        if (($_GET['visible_only'] ?? '') === '1') $filters['hidden_homes']=Climate\Accounts::hidden($db,(string)$user['user_id']);
        reply(Climate\Audit::read($db,(string)$tenant,$home,$scope,$entity,$cursor,$filters));
    }
    if ($path==='/api/v1/floors' || preg_match('~^/api/v1/floors/([a-f0-9]{32})$~D',$path,$floorMatch)) {
        if($method!=='GET')fail(405,'Method not allowed');
        $now=time();$floors=Climate\Rooms::floorAverages(Climate\Rooms::list($db,(string)$tenant,$now),$now,Climate\TopologyLayout::normalize(Climate\Topology::read($db,(string)$tenant))['nodes']);
        if(isset($floorMatch[1])){foreach($floors as $floor)if($floor['id']===$floorMatch[1])reply($floor);fail(404,'Floor not found');}
        reply(['floors'=>$floors,'calculated_at'=>$now]);
    }
    if ($path==='/api/v1/rooms' || preg_match('~^/api/v1/rooms/([a-f0-9]{32})(?:/(demand|history|configuration|setpoint|mode))?$~D',$path,$roomMatch)) {
        $tenant=(string)$tenant;$now=time();$id=$roomMatch[1]??null;$action=$roomMatch[2]??null;
        $config=require Climate\Environment::configFile();$physical=Climate\Rooms::physicalAllowed($config);
        if($method==='GET'){
            if($action==='configuration')reply(Climate\Rooms::configuration($db,$tenant,$id,$now)+['thermostat_sync_enabled'=>Climate\Control::roomSetpointsEnabled($config)]);
            if($action==='history'){
                $minutes=$_GET['minutes']??'1440';if(!in_array($minutes,['15','30','60','360','720','1440','10080','43200'],true))fail(422,'Invalid reporting period');
                $start=$now-(int)$minutes*60;$report=Climate\Rooms::history($db,$tenant,$id,$start,$now);
                if(Climate\Audit::canRead($user['role']))$report['audit']=Climate\Audit::read($db,$tenant,'','room',$id,null,['from'=>$start,'to'=>$now]);
                reply($report);
            }
            if(!in_array($action,[null,'demand'],true))fail(405,'Method not allowed');
            $rooms=Climate\Rooms::list($db,$tenant,$now,$id);
            foreach($rooms as &$room){$room['physical_control_enabled']=$physical;$room['actuation_allowed']=$physical&&$room['demand_valid']&&in_array($room['sync']['status']??'',['not_required','verified'],true);$room['control_enabled']=in_array($user['role'],['admin','operator'],true);$room['thermostat_sync_enabled']=Climate\Control::roomSetpointsEnabled($config);}unset($room);
            if($id===null)reply(['rooms'=>Climate\Rooms::listResponse($rooms,($_GET['verbose']??null)==='yes'),'calculated_at'=>$now,'environment'=>$environment,'physical_control_enabled'=>$physical,'thermostat_sync_enabled'=>Climate\Control::roomSetpointsEnabled($config)]);
            if(!$rooms)fail(404,'Room not found');
            if($action==='demand')reply(array_intersect_key($rooms[0],array_flip(['id','mode','power','enabled','demand_strategy','device_demand','calculated_demand','uncorrected_temperature','temperature_correction','temperature','heating_demand','heating_demand_source','heating_demand_at','thermostat_output','power_demand','predicted_power_demand','power_demand_details','demand_valid','demand_reason','observed_at','observed_at_unix','valid_until','valid_until_unix','calculated_at','physical_control_enabled','thermostat_sync_enabled','actuation_allowed','sync'])));
            reply($rooms[0]);
        }
        if($method!=='PUT'||!in_array($action,['configuration','setpoint','mode'],true))fail(405,'Method not allowed');
        if($action==='configuration'&&$user['role']!=='admin')fail(403,'Administrator credentials required');
        if(!in_array($user['role'],['admin','operator'],true))fail(403,'Forbidden');
        reply(Climate\Rooms::update($db,$tenant,$id,$action,accountBody(65536),$user,$auditContext,$config));
    }
    $zoneCommand = preg_match('~^/api/v1/zones/([^/]+)/(setpoint|mode)$~D', $path, $commandMatch);
    if (($path === '/api/v1/control' || $zoneCommand) && $method === 'PUT') {
        if (!in_array($user['role'], ['admin','operator'], true)) fail(403, 'Forbidden');
        $config = require Climate\Environment::configFile();
        if (!Climate\Control::enabled($config)) fail(403, 'Physical control disabled');
        $raw = file_get_contents('php://input', false, null, 0, 4097);
        if (strlen($raw) > 4096) fail(413, 'Request too large');
        $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($body)) fail(422, 'Invalid command');
        if ($zoneCommand) {
            $body = Climate\Control::zoneCommand(rawurldecode($commandMatch[1]), $commandMatch[2], $body);
        }
        if (!is_string($body['zone_id'] ?? null)) fail(422, 'Invalid command');
        reply((new Climate\Tado($db, (string)$tenant,Climate\Accounts::route($db,(string)$tenant,$body['zone_id'])))->control($body['zone_id'], (string)$user['user_id'], $body, $auditContext));
    }
    // Display preferences never modify authorization roles.
    if ($path === '/api/v1/user/preferences') {
        if ($method === 'PUT') {
            $raw = file_get_contents('php://input', false, null, 0, 4097);
            if (strlen($raw) > 4096) fail(413, 'Request too large');
            $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $mode = $body['interface_mode'] ?? null;
            if (!in_array($mode, ['user', 'advanced'], true)) fail(422, 'Invalid interface mode');
            if ($mode==='advanced' && $user['role']!=='admin') fail(403, 'Administrator credentials required');
            $q = $db->prepare('INSERT INTO user_preferences (user_id, interface_mode) VALUES (?, ?) ON DUPLICATE KEY UPDATE interface_mode=VALUES(interface_mode)');
            $q->execute([$user['user_id'], $mode]);
        } elseif ($method !== 'GET') {
            fail(405, 'Method not allowed');
        }
        $q = $db->prepare('SELECT interface_mode FROM user_preferences WHERE user_id=?');
        $q->execute([$user['user_id']]);
        reply(['interface_mode' => UserAccounts::interfaceMode($user['role'],$q->fetchColumn()), 'role' => $user['role'], 'user_id' => (string)$user['user_id']]);
    }

    if ($path === '/api/v1/user/homes') {
        if ($method === 'PUT') {
            $raw=file_get_contents('php://input',false,null,0,65537);
            if (strlen($raw)>65536) fail(413,'Request too large');
            $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (isset($body['home_id']) && is_string($body['home_id']) && is_bool($body['visible'] ?? null)) {
                Climate\Accounts::setVisible($db,(string)$tenant,(string)$user['user_id'],$body['home_id'],$body['visible']);
            } else {
                if (!is_array($body['hidden_homes'] ?? null) || !array_is_list($body['hidden_homes'])) fail(422,'Invalid home preferences');
                Climate\Accounts::saveHidden($db,(string)$tenant,(string)$user['user_id'],$body['hidden_homes']);
            }
        } elseif ($method !== 'GET') fail(405,'Method not allowed');
        reply(['hidden_homes'=>Climate\Accounts::hidden($db,(string)$user['user_id']), 'providers'=>Climate\Accounts::summaries(Climate\Accounts::rows($db,(string)$tenant),Climate\ProviderConfig::load(require Climate\Environment::configFile()))]);
    }
    if($path==='/api/v1/devices/tile'){
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method!=='PUT')fail(405,'Method not allowed');
        reply(Climate\DeviceTiles::save($db,(string)$tenant,accountBody(16384)));
    }
    if($path==='/api/v1/devices/history'){
        if($method!=='GET')fail(405,'Method not allowed');$serial=$_GET['serial']??'';$home=$_GET['home_id']??null;$account=$_GET['account_id']??null;$minutes=$_GET['minutes']??'1440';
        if(!is_string($serial)||$serial===''||strlen($serial)>128||($home!==null&&(!is_string($home)||!ctype_digit($home)))||($account!==null&&(!is_string($account)||!ctype_digit($account)))||!in_array($minutes,['15','30','60','360','720','1440','10080','43200'],true))fail(422,'Invalid device history request');
        $now=time();reply(Climate\DeviceHistory::history($db,(string)$tenant,$serial,$home,$account,$now-(int)$minutes*60,$now));
    }
    if($path==='/api/v1/devices/raw'){
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method!=='GET')fail(405,'Method not allowed');$serial=$_GET['serial']??'';$homeId=$_GET['home_id']??'';
        if(!is_string($serial)||$serial===''||strlen($serial)>128||!is_string($homeId)||strlen($homeId)>128)fail(422,'Invalid device identity');$sources=[];
        if(isset($_GET['account_id'])){if(!is_string($_GET['account_id'])||!preg_match('/^[0-9]{1,20}$/D',$_GET['account_id']))fail(422,'Invalid provider identity');reply(Climate\LocalProviders::rawForDevice($db,(string)$tenant,$_GET['account_id'],$serial));}
        $homes=Climate\Accounts::homes($db,(string)$tenant);
        foreach($homes as $h){if($homeId!==''&&(string)$h['id']!==$homeId)continue;foreach($h['devices']??[] as $d)if(($d['serialNo']??null)===$serial)$sources[]=['source'=>'Tado Cloud · '.$h['name'],'observed_at'=>$h['cache_at'],'payload'=>Climate\HttpProvider::redact($d)];}
        $projected=Climate\Inventory::project(['homes'=>$homes],0);
        $snapshots=Climate\HapConnections::scope($projected['homes'],Climate\HapInventory::snapshots(Climate\Accounts::rows($db,(string)$tenant),(string)$tenant,true));
        foreach($snapshots as $a)if(($a['serial']??null)===$serial&&!empty($a['raw_accessory']))$sources[]=['source'=>'Local HAP · '.($a['provider_name']??$a['bridge_id']),'observed_at'=>$a['observed_at']??null,'payload'=>Climate\HttpProvider::redact($a['raw_accessory'])];
        $q=$db->prepare('SELECT r.observed_at,r.payload,a.name FROM provider_raw_snapshots r JOIN local_provider_settings l USING(tenant_id,account_id) JOIN provider_accounts a USING(tenant_id,account_id) WHERE l.tenant_id=? AND l.device_key=?');$q->execute([(string)$tenant,$serial]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$sources[]=['source'=>$r['name'],'observed_at'=>(int)$r['observed_at'],'payload'=>json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR)];
        reply(['sources'=>$sources]);
    }
    if ($path === '/api/v1/providers/local') {
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method!=='POST')fail(405,'Method not allowed');$body=accountBody(131072);
        if(($body['test']??false)===true){$result=Climate\LocalProviders::collect(Climate\LocalProviders::settings($body));reply($result);}
        reply(Climate\LocalProviders::register($db,(string)$tenant,$body,$auditContext),201);
    }
    if(preg_match('~^/api/v1/providers/([0-9]{1,20})/local$~D',$path,$lm)){
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method==='GET')reply(Climate\LocalProviders::httpConfiguration($db,(string)$tenant,$lm[1]));
        if($method!=='POST')fail(405,'Method not allowed');$body=accountBody(131072);
        if(($body['action']??'')==='refresh'){reply(['refreshed'=>Climate\LocalProviders::refresh($db,(string)$tenant,$lm[1],true)]);}
        if(($body['action']??'')==='mappings')reply(Climate\LocalProviders::saveMappings($db,(string)$tenant,$lm[1],$body,$auditContext));
        if(in_array($body['action']??'',['test','configure'],true))reply(Climate\LocalProviders::testConfiguration($db,(string)$tenant,$lm[1],$body,$body['action']==='configure',$auditContext));
        fail(422,'Invalid local provider action');
    }
    if ($path === '/api/v1/providers/hap/link') {
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method!=='POST')fail(405,'Method not allowed');$body=accountBody();
        foreach(['account','cloud_account','serial'] as $field)if(!is_string($body[$field]??null)||$body[$field]===''||strlen($body[$field])>128)fail(422,'Invalid connection association');
        if(!ctype_digit($body['account'])||!ctype_digit($body['cloud_account']))fail(422,'Invalid account');
        reply(Climate\HapConnections::attach($db,(string)$tenant,$body['account'],$body['cloud_account'],$body['serial'],$auditContext));
    }
    if ($path === '/api/v1/providers/hap/status') {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method !== 'GET') fail(405,'Method not allowed');
        reply(Climate\Hap::call((string)$tenant,'0',['action'=>'accounts']));
    }
    if ($path === '/api/v1/providers/hap/reconcile') {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method !== 'POST') fail(405,'Method not allowed');
        reply(Climate\HapProviders::reconcile($db,(string)$tenant));
    }
    if ($path === '/api/v1/providers/hap/enrollment') {
        if($user['role']!=='admin'||$bearer!=='')fail(403,'Administrator browser session required');
        if($method!=='POST')fail(405,'Method not allowed');$body=accountBody();
        $bridge=$body['id']??null;if(!is_string($bridge)||!preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/iD',$bridge))fail(422,'Invalid bridge ID');$bridge=strtolower($bridge);
        if(($body['action']??'')==='prepare')reply(Climate\Hap::call((string)$tenant,'0',['action'=>'prepare_enrollment','id'=>$bridge]));
        if(($body['action']??'')!=='complete'||!is_array($body['approval']??null)||!is_string($body['name']??null))fail(422,'Invalid enrollment');
        $id=Climate\Accounts::create($db,(string)$tenant,$body['name'],static function(string $account)use($db,$tenant,$body,$bridge){
            $db->prepare("UPDATE provider_accounts SET connection_type='hap',hap_bridge_id=? WHERE tenant_id=? AND account_id=?")->execute([$bridge,(string)$tenant,$account]);
            Climate\Hap::call((string)$tenant,$account,['action'=>'complete_enrollment','id'=>$bridge,'approval'=>$body['approval']]);
        });
        Climate\Audit::record($db,(string)$tenant,'','provider',$id,'hap_enrollment','applied',$auditContext,null,['bridge'=>$bridge]);reply(['id'=>$id,'paired'=>true],201);
    }
    // Discovery does not allocate a provider. Commit the new account only after successful pairing.
    if ($path === '/api/v1/providers/hap') {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method === 'GET') reply(Climate\Hap::call((string)$tenant,'0',['action'=>'discover']));
        if ($method !== 'POST') fail(405,'Method not allowed');
        $raw=file_get_contents('php://input',false,null,0,4097);
        if (strlen($raw)>4096) fail(413,'Request too large');
        $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if (!is_string($body['name']??null) || trim($body['name'])==='' || strlen($body['name'])>150) fail(422,'Invalid account name');
        if (!is_string($body['id']??null) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/iD',$body['id'])) fail(422,'Invalid bridge ID');
        if (!is_string($body['pin']??null) || !preg_match('/^\d{3}-\d{2}-\d{3}$/D',$body['pin'])) fail(422,'Invalid HomeKit code');
        $id=Climate\Accounts::create($db,(string)$tenant,$body['name'],static function(string $account) use ($tenant,$body,$db): void {
            $db->prepare("UPDATE provider_accounts SET connection_type='hap',hap_bridge_id=? WHERE tenant_id=? AND account_id=?")->execute([strtolower($body['id']),(string)$tenant,$account]);
            Climate\Hap::call((string)$tenant,$account,['action'=>'pair','id'=>$body['id'],'pin'=>$body['pin']]);
        });
        reply(['id'=>$id,'paired'=>true],201);
    }
    if (preg_match('~^/api/v1/providers/([0-9]{1,20})/hap$~D',$path,$hm)) {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method !== 'POST') fail(405,'Method not allowed');
        $account = null;
        foreach (Climate\Accounts::rows($db,(string)$tenant) as $row) if ((string)$row['account_id']===$hm[1]) $account=$row;
        if (!$account) fail(404,'Provider account not found');
        $raw=file_get_contents('php://input',false,null,0,4097);
        if (strlen($raw)>4096) fail(413,'Request too large');
        $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($body) || !in_array($body['action']??null,['discover','list','read','snapshot','pairing_status','authorize_controller','unpair'],true)) fail(422,'Invalid HAP action');
        if ($body['action']==='read' && !Climate\Accounts::enabled($account)) fail(403,'Provider disabled');
        if (in_array($body['action'],['read','snapshot'],true) && (!is_string($body['id']??null) || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/iD',$body['id']))) fail(422,'Invalid bridge ID');
        if(in_array($body['action'],['pairing_status','authorize_controller','unpair'],true)){
            if($bearer!=='')fail(403,'Administrator browser session required');
            if(($account['connection_type']??'')!=='hap'||!is_string($body['id']??null)||strtolower($body['id'])!==($account['hap_bridge_id']??null))fail(422,'Provider bridge mismatch');
            if($body['action']==='unpair'&&($body['acknowledged']??false)!==true)fail(422,'Explicit pairing risk acknowledgement required');
            if($body['action']==='authorize_controller'&&(($body['acknowledged']??false)!==true||!is_array($body['request']??null)))fail(422,'Explicit controller authorization required');
            if($body['action']==='pairing_status')reply(Climate\Hap::call((string)$tenant,$hm[1],$body));
            $lock=Climate\Environment::lockName((string)$tenant);$q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);if(!$q->fetchColumn())fail(409,'Provider busy');
            try{
                $result=Climate\Hap::call((string)$tenant,$hm[1],$body);
                if($body['action']==='unpair')$db->prepare('UPDATE provider_accounts SET enabled=0,hap_bridge_id=NULL WHERE tenant_id=? AND account_id=?')->execute([(string)$tenant,$hm[1]]);
                Climate\Audit::record($db,(string)$tenant,'','provider',$hm[1],'hap_'.$body['action'],'applied',$auditContext,null,['bridge'=>$body['id']]);
            }catch(Throwable $e){Climate\Audit::record($db,(string)$tenant,'','provider',$hm[1],'hap_'.$body['action'],'failed',$auditContext,null,['bridge'=>$body['id']]);throw $e;}
            finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
            reply($result);
        }
        $result=Climate\Hap::call((string)$tenant,$hm[1],$body);
        if (in_array($body['action'],['read','snapshot'],true) && !empty($account['cloud_bridge_serial'])) {
            $inventory=Climate\Accounts::inventory($db,(string)$tenant);
            $matches=[];
            foreach ($inventory['homes'] ?? [] as $home) foreach ($home['devices'] ?? [] as $device) {
                if ((string)($home['account_id']??'')===(string)$account['cloud_account_id']&&!empty($device['serial'])) $matches[$device['serial']][]=['home'=>$home['name']??'', 'zones'=>$device['zones']??[]];
            }
            foreach ($result['accessories'] ?? [] as $i=>$accessory) $result['accessories'][$i]['cloud_matches']=$matches[$accessory['serial']??'']??[];
        }
        reply($result);
    }
    if (preg_match('~^/api/v1/providers/([0-9]{1,20})$~D',$path,$pm)) {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method === 'DELETE') { Climate\HapProviders::remove($db,(string)$tenant,$pm[1]); reply(['removed'=>true]); }
        if ($method !== 'PUT') fail(405,'Method not allowed');
        $raw=file_get_contents('php://input',false,null,0,4097);
        if (strlen($raw)>4096) fail(413,'Request too large');
        $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(is_array($body)&&isset($body['daily_request_limit'],$body['minimum_refresh_interval'])&&count($body)===2){
            if($bearer!=='')fail(403,'Administrator browser session required');
            reply(Climate\ProviderSync::save($db,(string)$tenant,$pm[1],$body,$auditContext));
        }
        if (!is_array($body) || (array_keys($body)!==['name'] && array_keys($body)!==['enabled'])) fail(422,'Specify name, enabled or synchronization settings');
        if (array_key_exists('enabled',$body)) {
            if (!is_bool($body['enabled'])) fail(422,'Invalid enabled value');
            Climate\Accounts::setEnabled($db,(string)$tenant,$pm[1],$body['enabled']);
            reply(['id'=>$pm[1],'enabled'=>$body['enabled']]);
        }
        if (!is_string($body['name'])) fail(422,'Invalid account name');
        Climate\Accounts::rename($db,(string)$tenant,$pm[1],$body['name']);
        reply(['id'=>$pm[1],'name'=>trim($body['name'])]);
    }
    if ($path === '/api/v1/providers') {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method === 'POST') {
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (strlen($raw)>4096) fail(413,'Request too large');
            $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (!is_string($body['name'] ?? null)) fail(422,'Invalid account name');
            reply(['id'=>Climate\Accounts::create($db,(string)$tenant,$body['name'])],201);
        }
        if ($method !== 'GET') fail(405,'Method not allowed');
        reply(Climate\Accounts::summaries(Climate\Accounts::rows($db,(string)$tenant),Climate\ProviderConfig::load(require Climate\Environment::configFile())));
    }
    if (preg_match('~^/api/v1/tado/(status|start|poll|disconnect|discover|refresh)$~D', $path, $tm)) {
        if ($user['role'] !== 'admin') fail(403,'Forbidden');
        if ($method !== (in_array($tm[1],['status','discover'],true)?'GET':'POST')) fail(405,'Method not allowed');
        $account=$_GET['account_id'] ?? '1';
        if (!is_string($account) || !ctype_digit($account) || strlen($account)>20) fail(422,'Invalid account');
        $found=false;
        foreach (Climate\Accounts::rows($db,(string)$tenant) as $row) if ((string)$row['account_id']===$account) { $found=true; if (($row['connection_type']??'cloud')!=='cloud' && $tm[1]!=='status') fail(422,'Local HAP provider does not use Cloud authorization'); }
        if (!$found && $account==='1' && $tm[1]==='start' && !Climate\Accounts::rows($db,(string)$tenant)) {
            $account=Climate\Accounts::create($db,(string)$tenant,'Tado'); $found=true;
        }
        if (!$found) fail(404,'Provider account not found');
        reply((new Climate\Tado($db,(string)$tenant,$account))->run($tm[1],$tm[1]==='refresh' && ($_GET['force']??'')==='true'));
    }
    if ($path === '/api/v1/prediction/settings') {
        $home=$_GET['home']??''; $id=$_GET['id']??'';
        if (!is_string($home)||!is_string($id)||strlen($id)>128) fail(422,'Invalid identifiers');
        Climate\Tolerances::validateScope($db,(string)$tenant,'zone',$home,$id);
        if ($method==='PUT') {
            if ($user['role']!=='admin') fail(403,'Forbidden');
            $raw=file_get_contents('php://input',false,null,0,4097);
            if (strlen($raw)>4096) fail(413,'Request too large');
            $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (!is_array($body)) fail(400,'Invalid settings');
            reply(Climate\PredictionSettings::save($db,(string)$tenant,$id,$body));
        }
        if ($method!=='GET') fail(405,'Method not allowed');
        reply(Climate\PredictionSettings::read($db,(string)$tenant)[$id]??Climate\PredictionSettings::DEFAULTS);
    }
    if ($path === '/api/v1/performance/settings') {
        $scope = $_GET['scope'] ?? '';
        $home = $_GET['home'] ?? '';
        $id = $_GET['id'] ?? '';
        if (!is_string($scope) || !is_string($home) || !is_string($id) || strlen($id) > 128) {
            fail(422, 'Invalid settings identifiers');
        }
        if ($method === 'PUT' && $scope === 'device') fail(403, 'Device configuration is read-only');
        Climate\Tolerances::validateScope($db, (string) $tenant, $scope, $home, $id);
        if ($method === 'PUT') {
            if ($user['role'] !== 'admin') fail(403, 'Forbidden');
            $raw = file_get_contents('php://input', false, null, 0, 4097);
            if (strlen($raw) > 4096) fail(413, 'Request too large');
            $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($body)) fail(400, 'Invalid body');
            Climate\Tolerances::save($db, (string) $tenant, (string) $user['user_id'], $scope, $home, $id, $body, $auditContext);
        } elseif ($method !== 'GET') {
            fail(405, 'Method not allowed');
        }
        reply(Climate\Tolerances::resolve(Climate\Tolerances::read($db, (string) $tenant), $scope, $home, $id));
    }
    if ($path === '/api/v1/performance' && $method === 'GET') {
        $kind = $_GET['kind'] ?? '';
        $home = $_GET['home'] ?? '';
        $id = $_GET['id'] ?? '';
        $days = $_GET['days'] ?? '1';
        $minutes = $_GET['minutes'] ?? null;
        if ($minutes !== null && !in_array($minutes, ['15', '30', '60', '360', '720', '1440', '10080', '43200'], true)) fail(422, 'Invalid reporting period');
        $comfortMinimum = filter_var($_GET['comfort_minimum'] ?? 10, FILTER_VALIDATE_FLOAT);
        if ($comfortMinimum === false || $comfortMinimum < 0 || $comfortMinimum > 30) fail(422, 'Invalid comfort minimum');
        if (!is_string($kind) || !is_string($home) || !is_string($id)) fail(422, 'Invalid identifiers');
        $settings = Climate\Tolerances::resolve(Climate\Tolerances::read($db, (string) $tenant), $kind, $home, $id);
        $lower = filter_var($_GET['lower'] ?? $settings['lower'], FILTER_VALIDATE_FLOAT);
        $upper = filter_var($_GET['upper'] ?? $settings['upper'], FILTER_VALIDATE_FLOAT);
        if (!in_array($kind, ['zone', 'device'], true) || !is_string($home) || !ctype_digit($home)
            || !is_string($id) || strlen($id) > 128 || $id === '' || !in_array($days, ['1', '7', '30'], true)
            || $lower === false || $upper === false || $lower < 0 || $upper < 0 || $lower > 5 || $upper > 5) {
            fail(422, 'Invalid performance parameters');
        }
        $settling = filter_var($_GET['settling'] ?? 1800, FILTER_VALIDATE_INT);
        if ($settling === false || $settling < 0 || $settling > 86400) fail(422, 'Invalid settling exclusion');
        $end = time();
        $start = $end - ($minutes === null ? (int) $days * 86400 : (int) $minutes * 60);
        $rows = Climate\Performance::read($db, (string) $tenant, $start, $end,$home);
        $report = Climate\Performance::report($rows, $home, $id, $kind, $start, $end, $lower, $upper, $settling, $comfortMinimum);
        if ($kind === 'zone') {
            [$demandSamples,$forecastHistory]=Climate\PredictionHistory::history($db,(string)$tenant,$id,$start,$end);
            foreach ($report['points'] as &$point) $point['trend_power_demand']=$demandSamples[$point['at']]??null;
            unset($point);
            $report['forecast_history']=$forecastHistory;
            $report['temperature_forecast'] = null;
            foreach (Climate\Accounts::inventory($db,(string)$tenant)['homes'] as $building) {
                if ($building['id'] !== $home) continue;
                $building['zones'] = array_values(array_filter($building['zones'],static fn($z)=>$z['id']===$id));
                if ($building['zones']) {
                    $f=Climate\Forecast::forHome($db,(string)$tenant,$building,$end)[$id];
                    $s=Climate\PredictionSettings::read($db,(string)$tenant)[$id]??Climate\PredictionSettings::DEFAULTS;
                    $report['temperature_forecast']=Climate\PredictionHistory::enrich($building['zones'][0],$f,$s,(float)$settings['lower'],(int)($building['cache_at']??0),$end)['temperature_forecast'];
                }
                break;
            }
        }
        reply($report);
    }
    if ($path==='/api/v1/measurement-channels') {
        if ($method==='GET') reply(['channels'=>Climate\LocalProviders::channelMetadata($db,(string)$tenant,Climate\Measurements::channels($db,(string)$tenant)),'quantities'=>Climate\Measurements::QUANTITIES,'roles'=>Climate\Measurements::ROLES]);
        if ($method!=='POST') fail(405,'Method not allowed');
        if ($user['role']!=='admin') fail(403,'Administrator credentials required');
        reply(Climate\Measurements::create($db,(string)$tenant,accountBody()),201);
    }
    if (preg_match('~^/api/v1/measurement-channels/([1-9][0-9]{0,19})/(assignment|samples)$~D',$path,$measurementMatch)) {
        $id=$measurementMatch[1];
        if ($measurementMatch[2]==='samples' && $method==='GET') reply(Climate\Measurements::history($db,(string)$tenant,$id,time()-86400));
        if ($user['role']!=='admin') fail(403,'Administrator credentials required');
        if ($measurementMatch[2]==='assignment' && $method==='PUT') {
            $known=Climate\Inventory::entities(Climate\Accounts::inventory($db,(string)$tenant),'zones');
            reply(Climate\Measurements::assign($db,(string)$tenant,$id,accountBody(),array_column($known,'id')));
        }
        if ($measurementMatch[2]==='samples' && $method==='POST') reply(Climate\Measurements::ingest($db,(string)$tenant,$id,accountBody(),time()));
        fail(405,'Method not allowed');
    }
    if ($method === 'GET' && ($path === '/api/v1/inventory' || preg_match('~^/api/v1/(homes|zones|devices)(?:/([^/]+))?$~D', $path, $entityMatch))) {
        $inventory = Climate\Accounts::inventory($db,(string)$tenant);
        $config = require Climate\Environment::configFile();
        $hapSnapshots=Climate\HapConnections::scope($inventory['homes'],Climate\HapInventory::snapshots(Climate\Accounts::rows($db,(string)$tenant),(string)$tenant));
        $inventory=Climate\HapInventory::merge($inventory,$hapSnapshots,time(),($_GET['hap']??'')!=='false');
        // Frequent dashboard polling stays cheap; zone endpoints include forecasts by default.
        $includeForecast = ($entityMatch[1] ?? '') === 'zones' || ($_GET['forecast'] ?? '') === 'true';
        $measurementChannels=[];
        foreach(Climate\Measurements::channels($db,(string)$tenant) as $channel) if($channel['zone_id']!==null) $measurementChannels[$channel['zone_id']][]=$channel;
        $predictionSettings=Climate\PredictionSettings::read($db,(string)$tenant);
        $predictionTolerances=Climate\Tolerances::read($db,(string)$tenant);
        foreach ($inventory['homes'] as &$home) {
            $forecasts = [];
            if ($includeForecast && ($entityMatch[1] ?? '') !== 'devices'
                && (!isset($_GET['home_id']) || $_GET['home_id'] === $home['id'])) {
                $forecasts = Climate\Forecast::forHome($db,(string)$tenant,$home,time());
            }
            foreach ($home['zones'] as &$zone) {
                $zone['measurements']=Climate\Measurements::zone($zone,$measurementChannels[$zone['id']]??[],time());
                $zone['control_enabled'] = ($home['provider_enabled'] ?? true) && Climate\Control::allowed($config, $user['role'], $zone['type']);
                if (($zone['type']??'')==='HEATING') {
                    $s=$predictionSettings[$zone['id']]??Climate\PredictionSettings::DEFAULTS;
                    $t=Climate\Tolerances::resolve($predictionTolerances,'zone',(string)$home['id'],$zone['id'])['lower'];
                    $now=time(); $at=(int)($home['cache_at']??0);
                    $f=$forecasts[$zone['id']]??[];
                    if ($f) $zone+=Climate\PredictionHistory::enrich($zone,$f,$s,$t,$at,$now);
                    else { $d=Climate\PredictionSettings::demand($zone,[],$s,$t,$at,$now); $zone['power_demand']=$d['power_demand']; $zone['power_demand_details']=$d; }
                } elseif (isset($forecasts[$zone['id']])) $zone['temperature_forecast']=$forecasts[$zone['id']];
            }
        }
        unset($home,$zone);
        if ($path === '/api/v1/inventory') {
            // Local discovery is an administrator browser view; existing CoCoS entity routes stay unchanged.
            if($bearer===''&&$user['role']==='admin'){
                $discovery=array_merge(Climate\Topology::discovery($inventory['homes'],$hapSnapshots),Climate\LocalProviders::devices($db,(string)$tenant));
                $layout=Climate\TopologyLayout::view(Climate\Topology::read($db,(string)$tenant),$discovery,[]);
                $bySerial=array_column($layout['devices'],null,'serial');$names=array_column($layout['nodes'],'name','id');
                foreach($inventory['homes'] as &$h)foreach($h['devices'] as &$d)if(isset($bySerial[$d['serial']])){foreach(['name','provider_paths','device_type_label'] as $field)if(isset($bySerial[$d['serial']][$field]))$d[$field]=$bySerial[$d['serial']][$field];}unset($h,$d);
                $local=array_values(array_filter($layout['devices'],static fn($d)=>(!empty($d['hap'])||!empty($d['local_provider']))&&empty($d['cloud'])));
                foreach($local as &$d)$d['location']=array_map(static fn($id)=>$names[$id]??$id,$d['assignments']);unset($d);
                $inventory['local_devices']=$local;
                $inventory['device_tile_preferences']=Climate\DeviceTiles::read($db,(string)$tenant);
            }
            reply($inventory);
        }
        if ($entityMatch[1]==='homes') {
            if (!isset($entityMatch[2])) reply($inventory['homes']);
            foreach ($inventory['homes'] as $home) if ($home['id']===rawurldecode($entityMatch[2])) reply($home);
            fail(404,'Home not found');
        }
        if (isset($_GET['home_id'])) {
            if (!is_string($_GET['home_id']) || !ctype_digit($_GET['home_id'])) fail(422,'Invalid home');
            $inventory['homes']=array_values(array_filter($inventory['homes'],static fn($h)=>$h['id']===$_GET['home_id']));
        }
        $entities = Climate\Inventory::entities($inventory, $entityMatch[1]);
        if (!isset($entityMatch[2])) reply($entities);
        $id = rawurldecode($entityMatch[2]);
        foreach ($entities as $entity) if ($entity['id'] === $id) reply($entity);
        fail(404, 'Entity not found');
    }
    if ($path === '/api/v1/system/health' && $method === 'GET') {
        reply(['status' => 'healthy', 'simulation_only' => false, 'environment' => Climate\Environment::name(), 'physical_control_enabled' => Climate\Control::enabled(require Climate\Environment::configFile()), 'application_version' => '0.5.49-dev']);
    }
    fail(404, 'Not found');
} catch (Climate\AccountException $e) {
    fail($e->status,$e->getMessage());
} catch (Climate\ProviderDisabled $e) {
    fail(403, 'Provider account disabled');
} catch (DomainException $e) {
    fail(502, $e->getMessage());
} catch (JsonException $e) {
    fail(400, 'Invalid JSON');
} catch (InvalidArgumentException $e) {
    fail(422, $e->getMessage());
} catch (Throwable $e) {
    error_log('Climate Gateway request failed: ' . get_class($e));
    fail(500, 'Internal error');
}
