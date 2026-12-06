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
foreach (['null','https://other.test','http://example.test',''] as $origin) {
    if (BrowserSession::sameOrigin(array_replace($s,['HTTP_ORIGIN'=>$origin]))) throw new RuntimeException('Invalid origin accepted');
}
if (BrowserSession::sameOrigin(array_replace($s,['HTTP_X_CLIMATE_CSRF'=>'0']))) throw new RuntimeException('Invalid CSRF accepted');
if (!BrowserSession::remember([]) || !BrowserSession::remember(['remember'=>true]) || BrowserSession::remember(['remember'=>false])) throw new RuntimeException('Remember preference');
foreach ([null,0,1,'false',[]] as $invalid) {
    try { BrowserSession::remember(['remember'=>$invalid]); throw new RuntimeException('Invalid remember value accepted'); }
    catch (InvalidArgumentException $expected) {}
}
if (BrowserSession::cookieExpiry(12345,true)!==12345 || BrowserSession::cookieExpiry(12345,false)!==0) throw new RuntimeException('Cookie persistence');
echo "Session policy tests passed\n";
