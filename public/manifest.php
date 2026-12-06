<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Environment.php';

// One release serves both environments; each installed app keeps its own identity.
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $environment = Climate\Environment::name();
    $base = Climate\Environment::basePath();
    $path = parse_url($_SERVER['REQUEST_URI'] ?? $base . '/manifest.php', PHP_URL_PATH);
    if (Climate\Environment::routePath(is_string($path) ? $path : null) !== '/manifest.php') {
        http_response_code(404);
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $manifest = json_decode((string)file_get_contents(__DIR__ . '/manifest.webmanifest'), true, 16, JSON_THROW_ON_ERROR);
    $manifest['id'] = $base . '/';
    $manifest['name'] = $environment === 'beta' ? 'Climate Gateway Beta' : 'Climate Gateway';
    $manifest['short_name'] = $environment === 'beta' ? 'Climate Beta' : 'Climate';
    header('Content-Type: application/manifest+json; charset=utf-8');
    if ($environment !== 'legacy') header('X-Climate-Environment: ' . $environment);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    http_response_code(503);
    header('Content-Type: application/problem+json');
    echo '{"title":"Application manifest unavailable","status":503}';
}
