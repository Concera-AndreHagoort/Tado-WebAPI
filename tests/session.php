<?php
require __DIR__ . '/../src/BrowserSession.php';
use Climate\BrowserSession;
if (BrowserSession::limits([]) !== [2592000,604800]) throw new RuntimeException('Defaults');
$s = ['HTTPS'=>'on','HTTP_ORIGIN'=>'https://example.test','HTTP_HOST'=>'example.test','HTTP_X_CLIMATE_CSRF'=>'1'];
if (!BrowserSession::sameOrigin($s)) throw new RuntimeException('Origin');
foreach (['HTTPS','HTTP_ORIGIN','HTTP_X_CLIMATE_CSRF'] as $k) {
    $bad=$s; unset($bad[$k]);
    if (BrowserSession::sameOrigin($bad)) throw new RuntimeException('Missing '.$k);
}
echo "Session policy tests passed\n";
