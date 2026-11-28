<?php

declare(strict_types=1);

namespace Climate;

/** Tenant-scoped Tado cloud integration. */
final class Tado
{
    /** @var string Binary secretbox encryption key. */
    private string $secret;
    /** @var array<string, mixed> Validated provider settings. */
    private array $config;

    /**
     * Load tenant provider settings and encryption key.
     *
     * @param \PDO $db
     * @param string $tenant
     */
    public function __construct(private \PDO $db, private string $tenant)
    {
        $this->config = ProviderConfig::load(require(getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php'));
        if (!$this->config['enabled']) {
            throw new \DomainException('Tado provider disabled');
        }
        $hex = trim((string) file_get_contents($this->config['encryption_key_file']));
        if (!preg_match('/^[a-fA-F0-9]{64}$/D', $hex)) {
            throw new \RuntimeException('Invalid encryption key');
        }
        $this->secret = hex2bin($hex);
    }

    /**
     * Encrypt an OAuth payload with a fresh nonce.
     *
     * @param array<mixed> $v
     * @return string
     */
    private function seal(array $v): string
    {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($n . sodium_crypto_secretbox(json_encode($v, JSON_THROW_ON_ERROR), $n, $this->secret));
    }

    /**
     * Decrypt a stored OAuth payload.
     *
     * @param string $v
     * @return array<mixed>
     */
    private function open(string $v): array
    {
        $b = base64_decode($v, true);
        return json_decode(sodium_crypto_secretbox_open(substr($b, 24), substr($b, 0, 24), $this->secret), true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * Execute a parameterized database statement.
     *
     * @param string $s
     * @param array<mixed> $p
     * @return \PDOStatement
     */
    private function sql(string $s, array $p = []): \PDOStatement
    {
        $q = $this->db->prepare($s);
        $q->execute($p);
        return $q;
    }

    /**
     * Retrieve the current tenant account record.
     *
     * @return array<mixed>
     */
    private function row(): array
    {
        return $this->sql('SELECT * FROM tado_accounts WHERE tenant_id=?', [$this->tenant])->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Send a TLS-verified upstream request and return status and decoded payload.
     *
     * @param string $url
     * @param array|null $form
     * @param string|null $token
     * @param string $method
     * @param array|null $json
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    private function http(string $url, ?array $form = null, ?string $token = null, string $method = 'GET', ?array $json = null): array
    {
        $c = curl_init($url);
        $h = ['Accept: application/json', 'Cache-Control: no-cache'];
        if ($token !== null) {
            $h[] = 'Authorization: Bearer ' . $token;
        }
        if ($form !== null) {
            $h[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($form));
            $method = 'POST';
        }
        if ($json !== null) {
            $h[] = 'Content-Type: application/json';
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($json));
        }
        curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->config['request_timeout'], CURLOPT_CONNECTTIMEOUT => $this->config['connect_timeout'], CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        $raw = curl_exec($c);
        $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        if ($raw === false) {
            throw new \DomainException('Tado network request failed');
        }
        $data = $raw === '' ? []: json_decode($raw, true);
        return [$status, is_array($data) ? $data: []];
    }

    /**
     * Persist encrypted tokens and clear pending authorization.
     *
     * @param array<mixed> $v
     * @return void
     * @throws \DomainException On provider or authorization failure.
     */
    private function save(array $v): void
    {
        if (empty($v['access_token']) || empty($v['refresh_token'])) {
            throw new \DomainException('Tado token response incomplete');
        }
        $this->sql('UPDATE tado_accounts SET token_box=?,expires_at=?,pending_box=NULL,pending_until=0 WHERE tenant_id=?', [$this->seal($v), time() + (int)($v['expires_in'] ?? 300), $this->tenant]);
    }

    /**
     * Start OAuth device authorization without exposing the device secret.
     *
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    public function start(): array
    {
        [$s, $v] = $this->http($this->config['auth_url'] . 'device_authorize', ['client_id' => $this->config['client_id'], 'scope' => $this->config['scope']]);
        if ($s !== 200 || empty($v['device_code'])) {
            throw new \DomainException('Tado device authorization failed');
        }
        $interval = max(5, (int)($v['interval'] ?? 5));
        $this->sql('INSERT IGNORE INTO tado_accounts(tenant_id) VALUES (?)', [$this->tenant]);
        $this->sql('UPDATE tado_accounts SET pending_box=?,pending_until=?,next_poll=?,poll_interval=? WHERE tenant_id=?', [$this->seal($v), time() + (int)($v['expires_in'] ?? 300), time() + $interval, $interval, $this->tenant]);
        return array_intersect_key($v, array_flip(['user_code', 'verification_uri', 'verification_uri_complete', 'expires_in', 'interval']));
    }

    /**
     * Check authorization while respecting the upstream polling interval.
     *
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    public function poll(): array
    {
        $r = $this->row();
        if (empty($r['pending_box']) && !empty($r['token_box'])) {
            return ['status' => 'connected'];
        }
        if (empty($r['pending_box']) || time() > $r['pending_until']) {
            throw new \DomainException('Authorization expired; start again');
        }
        if (time() < $r['next_poll']) {
            return ['status' => 'pending'];
        }
        $this->sql('UPDATE tado_accounts SET next_poll=? WHERE tenant_id=?', [time() + $r['poll_interval'], $this->tenant]);
        $v = $this->open($r['pending_box']);
        [$s, $t] = $this->http($this->config['auth_url'] . 'token', ['client_id' => $this->config['client_id'], 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => $v['device_code']]);
        if ($s === 200) {
            $this->save($t);
            return ['status' => 'connected'];
        }
        if (in_array($t['error'] ?? '', ['authorization_pending', 'slow_down'], true)) {
            if ($t['error'] === 'slow_down') {
                $this->sql('UPDATE tado_accounts SET poll_interval=poll_interval+5,next_poll=next_poll+5 WHERE tenant_id=?', [$this->tenant]);
            }
            return ['status' => 'pending'];
        }
        throw new \DomainException('Tado authorization failed or expired');
    }

    /**
     * Return an access token, renewing it when necessary.
     *
     * @return string
     * @throws \DomainException On provider or authorization failure.
     */
    private function access(): string
    {
        $r = $this->row();
        if (empty($r['token_box'])) {
            throw new \DomainException('Connect a Tado account first');
        }
        $v = $this->open($r['token_box']);
        if (time() + $this->config['token_refresh_margin'] >= $r['expires_at']) {
            [$s, $t] = $this->http($this->config['auth_url'] . 'token', ['client_id' => $this->config['client_id'], 'grant_type' => 'refresh_token', 'refresh_token' => $v['refresh_token']]);
            if ($s !== 200) {
                throw new \DomainException('Tado token renewal failed; reconnect if necessary');
            }
            $t['refresh_token'] ??= $v['refresh_token'];
            $this->save($t);
            $v = $t;
        }
        return $v['access_token'];
    }

    /**
     * Reserve local quota and execute a cloud API request.
     *
     * @param string $path
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    private function api(string $path, string $method = 'GET', ?array $json = null): array
    {
        $token = $this->access();
        $this->sql('UPDATE tado_accounts SET quota_used=IF(quota_day=UTC_DATE(),quota_used+1,1),quota_day=UTC_DATE() WHERE tenant_id=? AND (quota_day IS NULL OR quota_day<>UTC_DATE() OR quota_used<?)', [$this->tenant, $this->config['daily_request_limit']]);
        if ($this->sql('SELECT ROW_COUNT()')->fetchColumn() == 0) {
            throw new \DomainException('Local daily request budget exhausted');
        }
        [$s, $v] = $this->http($this->config['api_url'] . $path, null, $token, $method, $json);
        if ($s < 200 || $s >= 300) {
            throw new \DomainException('Tado API returned HTTP ' . $s);
        }
        return $v;
    }

    /**
     * Return connection, quota and cache metadata without cloud access.
     *
     * @return array<mixed>
     */
    public function status(): array
    {
        $r = $this->row();
        return ['connected' => !empty($r['token_box']), 'quota_used' => ($r['quota_day'] ?? '') === gmdate('Y-m-d') ? (int) $r['quota_used']: 0, 'quota_limit' => $this->config['daily_request_limit'], 'minimum_refresh_interval' => $this->config['minimum_refresh_interval'], 'allow_force_discovery' => $this->config['allow_force_discovery'], 'authorization_pending' => !empty($r['pending_box']) && time() < (int) $r['pending_until'], 'cache_at' => (int)($r['cache_at'] ?? 0)];
    }

    /**
     * Remove locally stored authorization and discovery cache.
     *
     * @return array<mixed>
     */
    public function disconnect(): array
    {
        $this->db->beginTransaction();
        try {
            $this->sql('UPDATE tado_accounts SET token_box=NULL,pending_box=NULL,cache_json=NULL,cache_at=0 WHERE tenant_id=?', [$this->tenant]);
            $this->sql('DELETE FROM audit_zone_baselines WHERE tenant_id=?', [$this->tenant]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return ['status' => 'disconnected'];
    }

    /**
     * Return cached inventory or retrieve fresh homes, zones and devices.
     *
     * @param bool $refresh
     * @param bool $force
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    public function discover(bool $refresh, bool $force = false): array
    {
        $r = $this->row();
        if ($force && !$this->config['allow_force_discovery']) {
            throw new \DomainException('Forced discovery disabled');
        }
        if (!$refresh || (!$force && time() - (int)($r['cache_at'] ?? 0) < $this->config['minimum_refresh_interval'])) {
            return ['homes' => json_decode($r['cache_json'] ?? '[]', true), 'cached' => true];
        }
        $me = $this->api('me');
        $homes = [];
        foreach ($me['homes'] ?? [] as $h) {
            $id = (int) $h['id'];
            $zones = $this->api("homes/$id/zones");
            $states = $this->api("homes/$id/zoneStates");
            $devices = $this->api("homes/$id/devices");
            $homes[] = ['id' => $id, 'name' => $h['name'] ?? '', 'zones' => $zones, 'zone_states' => $states['zoneStates'] ?? [], 'devices' => $devices];
        }
        $at = time();
        $this->db->beginTransaction();
        try {
            $this->sql('UPDATE tado_accounts SET cache_json=?,cache_at=? WHERE tenant_id=?', [json_encode($homes, JSON_THROW_ON_ERROR), $at, $this->tenant]);
            require_once __DIR__ . '/Inventory.php';
            require_once __DIR__ . '/Monitoring.php';
            Monitoring::record($this->db, $this->tenant, Inventory::project(['homes' => $homes], $at));
            require_once __DIR__ . '/Audit.php';
            Audit::observe($this->db, $this->tenant, $homes, $at);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return ['homes' => $homes, 'cached' => false];
    }

    /** Execute one explicitly enabled heating zone command under the provider lock. */
    public function control(string $zone, string $user, array $body, array $context): array
    {
        require_once __DIR__ . '/Control.php';
        require_once __DIR__ . '/Audit.php';
        $overlay = Control::overlay($body);
        $config = require getenv('CLIMATE_CONFIG') ?: '/etc/climate-gateway/config.php';
        if (!in_array($zone, $config['physical_control']['allowed_zones'][$this->tenant] ?? [], true)) {
            throw new \InvalidArgumentException('Physical control not enabled for this zone');
        }
        if (!preg_match('/^tado_gen1:([0-9]+):([0-9]+)$/D', $zone, $m)) throw new \InvalidArgumentException('Invalid zone');
        $lock = 'cg-tado-' . $this->tenant;
        if (!$this->sql('SELECT GET_LOCK(?,5)', [$lock])->fetchColumn()) throw new \DomainException('Tado account busy');
        try {
            $row = $this->row();
            $homes = json_decode($row['cache_json'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $found = false;
            foreach ($homes as $home) {
                if ((string)$home['id'] !== $m[1]) continue;
                foreach ($home['zones'] as $z) {
                    if ((string)$z['id'] === $m[2] && ($z['type'] ?? null) === 'HEATING') $found = true;
                }
            }
            if (!$found) throw new \InvalidArgumentException('Unknown heating zone');
            $base = "homes/{$m[1]}/zones/{$m[2]}";
            $state = $this->api($base . '/state');
            if (($state['link']['state'] ?? null) !== 'ONLINE') throw new \DomainException('Zone not online');
            $before = Audit::settings($state);
            $requested = ['zone_id'=>$zone,'mode'=>$body['mode']];
            if ($body['mode'] === 'manual') {
                $requested['temperature'] = $body['temperature'];
                $requested['override'] = $body['override'];
                if ($body['override'] === 'timer') $requested['minutes'] = $body['minutes'];
            }
            $this->db->beginTransaction();
            try {
                $this->sql('INSERT INTO control_commands(tenant_id,user_id,zone_id,requested_at,command_json,status) VALUES (?,?,?,?,?,?)', [$this->tenant,$user,$zone,time(),json_encode($requested, JSON_THROW_ON_ERROR),'requested']);
                $id = $this->db->lastInsertId();
                Audit::record($this->db,$this->tenant,$m[1],'zone',$zone,'command_intent','requested',$context,$before,$requested,$id);
                $this->db->commit();
            } catch (\Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
            $after = null;
            $status = 'unconfirmed';
            try {
                $this->api($base . '/overlay', $overlay === null ? 'DELETE' : 'PUT', $overlay);
                $state = $this->api($base . '/state');
                $after = Audit::settings($state);
                if ($after !== null && Control::verified($overlay, $state)) $status = 'verified';
                foreach ($homes as &$home) {
                    if ((string)$home['id'] === $m[1]) $home['zone_states'][$m[2]] = $state;
                }
                unset($home);
                $this->sql('UPDATE tado_accounts SET cache_json=? WHERE tenant_id=?', [json_encode($homes, JSON_THROW_ON_ERROR),$this->tenant]);
            } finally {
                $this->db->beginTransaction();
                try {
                    $this->sql('UPDATE control_commands SET status=? WHERE id=? AND tenant_id=?', [$status,$id,$this->tenant]);
                    Audit::record($this->db,$this->tenant,$m[1],'zone',$zone,'command_result',$status,$context,$before,$after,$id);
                    $this->db->commit();
                } catch (\Throwable $error) {
                    $this->db->rollBack();
                    throw $error;
                }
            }
            return ['status'=>$status,'command_id'=>$id,'state'=>$state];
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Dispatch a provider action under a tenant-specific database lock.
     *
     * @param string $action
     * @param bool $force
     * @return array<mixed>
     * @throws \DomainException On provider or authorization failure.
     */
    public function run(string $action, bool $force = false): array
    {
        $lock = 'cg-tado-' . $this->tenant;
        if (!$this->sql('SELECT GET_LOCK(?,5)', [$lock])->fetchColumn()) {
            throw new \DomainException('Tado account busy');
        }
        try {
            return match ($action) {
                'start' => $this->start(), 'poll' => $this->poll(), 'status' => $this->status(), 'disconnect' => $this->disconnect(), 'discover' => $this->discover(false), 'refresh' => $this->discover(true, $force)
            };
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
