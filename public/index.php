<?php

declare(strict_types=1);

require __DIR__ . '/../src/Core.php';
require_once __DIR__ . '/../src/Control.php';
require __DIR__ . '/../src/ProviderConfig.php';
require __DIR__ . '/../src/Tado.php';
require __DIR__ . '/../src/Inventory.php';
require __DIR__ . '/../src/Monitoring.php';
require __DIR__ . '/../src/Performance.php';
require __DIR__ . '/../src/Tolerances.php';
require __DIR__ . '/../src/BrowserSession.php';
require __DIR__ . '/../src/Audit.php';
use Climate\BrowserSession;
use Climate\Core;
use Climate\Simulator;
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if ($path === '/') {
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
try {
    $db = Core::db();
    $cookie = $_COOKIE[BrowserSession::COOKIE] ?? '';
    $bearer = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $sessionPath = $path === '/api/v1/session';
    if ($sessionPath && $method === 'DELETE') {
        if (!BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid request origin');
        BrowserSession::revoke($db, $cookie);
        BrowserSession::cookie('', time() - 3600);
        reply(['status' => 'signed_out']);
    }
    if ($bearer !== '') {
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $bearer, $m)) fail(401, 'Invalid credentials');
        $q = $db->prepare('SELECT k.id AS key_id,u.id AS user_id,u.tenant_id,u.role FROM api_keys k JOIN users u ON u.id=k.user_id WHERE k.token_hash=?');
        $q->execute([hash('sha256', $m[1])]);
    } else {
        if (!preg_match('/^[a-f0-9]{64}$/D', $cookie)) fail(401, 'Authentication required');
        if ($method !== 'GET' && !BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid request origin');
        [, $idle] = BrowserSession::limits(require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php');
        $q = $db->prepare('SELECT k.id AS key_id,u.id AS user_id,u.tenant_id,u.role FROM browser_sessions s JOIN api_keys k ON k.id=s.api_key_id JOIN users u ON u.id=k.user_id WHERE s.token_hash=? AND s.expires_at>? AND s.last_seen>?');
        $q->execute([hash('sha256', $cookie), time(), time() - $idle]);
    }
    $user = $q->fetch(PDO::FETCH_ASSOC);
    if (!$user) fail(401, 'Invalid or expired credentials');
    if ($bearer === '') {
        $db->prepare('UPDATE browser_sessions SET last_seen=? WHERE token_hash=? AND last_seen<?')->execute([time(), hash('sha256', $cookie), time()-60]);
    }
    if ($sessionPath) {
        if ($method === 'POST') {
            if ($bearer === '' || !BrowserSession::sameOrigin($_SERVER)) fail(403, 'Invalid session request');
            [$lifetime, $idle] = BrowserSession::limits(require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php');
            $token = Core::token();
            $expires = time() + $lifetime;
            BrowserSession::revoke($db, $cookie);
            $db->prepare('DELETE FROM browser_sessions WHERE expires_at<=? OR last_seen<=?')->execute([time(), time()-$idle]);
            $db->prepare('INSERT INTO browser_sessions(token_hash,api_key_id,expires_at,last_seen) VALUES (?,?,?,?)')->execute([hash('sha256', $token), $user['key_id'], $expires, time()]);
            BrowserSession::cookie($token, $expires);
        } elseif ($method !== 'GET') fail(405, 'Method not allowed');
        reply(['status' => 'connected']);
    }
    $tenant = $user['tenant_id'];
    $auditContext = Climate\Audit::context($user, $bearer === '', $_SERVER);
    if ($path === '/api/v1/audit') {
        if (!Climate\Audit::canRead($user['role'])) fail(403, 'Forbidden');
        if ($method !== 'GET') fail(405, 'Method not allowed');
        $home = $_GET['home'] ?? null;
        $scope = $_GET['scope'] ?? null;
        $entity = $_GET['id'] ?? null;
        $cursor = $_GET['cursor'] ?? null;
        if ($home !== null || $scope !== null || $entity !== null) {
            if (!is_string($home) || !is_string($scope) || !is_string($entity) || !in_array($scope,['zone','device'],true)) fail(422,'Invalid audit scope');
            Climate\Audit::validateScope($db,(string)$tenant,$scope,$home,$entity);
        }
        if ($cursor !== null && (!is_string($cursor) || !ctype_digit($cursor) || strlen($cursor)>20)) fail(422,'Invalid audit cursor');
        reply(Climate\Audit::read($db,(string)$tenant,$home,$scope,$entity,$cursor,Climate\Audit::filters($_GET)));
    }
    if ($path === '/api/v1/control' && $method === 'PUT') {
        if (!in_array($user['role'], ['admin','operator'], true)) fail(403, 'Forbidden');
        $config = require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php';
        if (!Climate\Control::enabled($config)) fail(403, 'Physical control disabled');
        $raw = file_get_contents('php://input', false, null, 0, 4097);
        if (strlen($raw) > 4096) fail(413, 'Request too large');
        $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($body) || !is_string($body['zone_id'] ?? null)) fail(422, 'Invalid command');
        reply((new Climate\Tado($db, (string)$tenant))->control($body['zone_id'], (string)$user['user_id'], $body, $auditContext));
    }
    // Display preferences never modify authorization roles.
    if ($path === '/api/v1/user/preferences') {
        if ($method === 'PUT') {
            $raw = file_get_contents('php://input', false, null, 0, 4097);
            if (strlen($raw) > 4096) fail(413, 'Request too large');
            $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $mode = $body['interface_mode'] ?? null;
            if (!in_array($mode, ['user', 'advanced'], true)) fail(422, 'Invalid interface mode');
            $q = $db->prepare('INSERT INTO user_preferences (user_id, interface_mode) VALUES (?, ?) ON DUPLICATE KEY UPDATE interface_mode=VALUES(interface_mode)');
            $q->execute([$user['user_id'], $mode]);
        } elseif ($method !== 'GET') {
            fail(405, 'Method not allowed');
        }
        $q = $db->prepare('SELECT interface_mode FROM user_preferences WHERE user_id=?');
        $q->execute([$user['user_id']]);
        reply(['interface_mode' => $q->fetchColumn() ?: 'user', 'role' => $user['role']]);
    }

    if (preg_match('~^/api/v1/tado/(status|start|poll|disconnect|discover|refresh)$~D', $path, $tm)) {
        if ($user['role'] !== 'admin') {
            fail(403, 'Forbidden');
        }
        if ($method !== (in_array($tm[1], ['status', 'discover'], true) ? 'GET': 'POST')) {
            fail(405, 'Method not allowed');
        }
        reply((new Climate\Tado($db, (string) $tenant))->run($tm[1], $tm[1] === 'refresh' && ($_GET['force'] ?? '') === 'true'));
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
        $rows = Climate\Performance::read($db, (string) $tenant, $start, $end);
        reply(Climate\Performance::report($rows, $home, $id, $kind, $start, $end, $lower, $upper, $settling, $comfortMinimum));
    }
    if ($path === '/api/v1/inventory' && $method === 'GET') {
        $query = $db->prepare('SELECT cache_json, cache_at FROM tado_accounts WHERE tenant_id=?');
        $query->execute([$tenant]);
        $account = $query->fetch(PDO::FETCH_ASSOC) ?: [];
        $discovery = ['homes' => json_decode($account['cache_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR)];
        $inventory = Climate\Inventory::project($discovery, (int) ($account['cache_at'] ?? 0));
        $config = require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php';
        foreach ($inventory['homes'] as &$home) foreach ($home['zones'] as &$zone) {
            $zone['control_enabled'] = Climate\Control::allowed($config, $user['role'], $zone['type']);
        }
        unset($home,$zone);
        reply($inventory);
    }
    if ($path === '/api/v1/zones' && $method === 'GET') {
        $q = $db->prepare('SELECT id,name,provider,temperature,target_temperature,mode,updated_at FROM zones WHERE tenant_id=? ORDER BY id');
        $q->execute([$tenant]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (string) $r['id'];
            foreach (['temperature', 'target_temperature'] as $k) {
                $r[$k] = $r[$k] === null ? null: (float) $r[$k];
            }
            $r['capabilities'] = (new Simulator)->capabilities();
        }
        reply($rows);
    }
    if ($path === '/api/v1/system/health' && $method === 'GET') {
        reply(['status' => 'healthy', 'simulation_only' => false, 'application_version' => '0.4.4-dev']);
    }
    if (preg_match('~^/api/v1/zones/([0-9]+)/(setpoint|mode)$~D', $path, $m) && $method === 'PUT') {
        if ($user['role'] === 'viewer') {
            fail(403, 'Forbidden');
        }
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) {
            fail(413, 'Request too large');
        }
        $body = json_decode(file_get_contents('php://input', false, null, 0, 4097), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($body)) {
            fail(400, 'Invalid body');
        }
        $db->beginTransaction();
        try {
            $q = $db->prepare("SELECT target_temperature,mode FROM zones WHERE id=? AND tenant_id=? AND provider='simulator' FOR UPDATE");
            $q->execute([$m[1],$tenant]);
            $before = $q->fetch(PDO::FETCH_ASSOC);
            if (!$before) { $db->rollBack(); fail(404,'Zone not found'); }
            if ($m[2] === 'setpoint') {
                if (!isset($body['temperature']) || !(is_float($body['temperature']) || is_int($body['temperature']))) {
                    throw new InvalidArgumentException('Invalid temperature');
                }
                $v = (new Simulator)->setpoint((float) $body['temperature']);
                $q = $db->prepare("UPDATE zones SET target_temperature=?,mode='heat' WHERE id=? AND tenant_id=? AND provider='simulator'");
                $q->execute([$v['target_temperature'], $m[1], $tenant]);
            } else {
                if (!in_array($body['mode'] ?? null, ['heat', 'off', 'schedule'], true)) {
                    throw new InvalidArgumentException('Invalid mode');
                }
                $q = $db->prepare("UPDATE zones SET mode=? WHERE id=? AND tenant_id=? AND provider='simulator'");
                $q->execute([$body['mode'], $m[1], $tenant]);
            }
            $q = $db->prepare("SELECT target_temperature,mode FROM zones WHERE id=? AND tenant_id=? AND provider='simulator'");
            $q->execute([$m[1],$tenant]);
            $after = $q->fetch(PDO::FETCH_ASSOC);
            Climate\Audit::record($db,(string)$tenant,'','simulator',$m[1],'simulator_'.$m[2],'applied',$auditContext,$before,$after);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
        reply(['status' => 'applied', 'simulation_only' => true]);
    }
    fail(404, 'Not found');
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
