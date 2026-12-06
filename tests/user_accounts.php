<?php

declare(strict_types=1);
require __DIR__.'/../src/UserAccounts.php';
require __DIR__.'/../src/BrowserSession.php';
require __DIR__.'/../src/Passkeys.php';
use Climate\UserAccounts;
use Climate\Passkeys;
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
function reject(callable $fn,string $label): void {try{$fn();}catch(InvalidArgumentException|Climate\AccountException|JsonException){return;}throw new RuntimeException('Unexpected acceptance: '.$label);}
foreach(['admin','operator','viewer','unknown'] as $role){check(UserAccounts::interfaceMode($role,'user')==='user','User mode for all');check(UserAccounts::interfaceMode($role,'advanced')===($role==='admin'?'advanced':'user'),'Admin-only advanced mode');}
check(UserAccounts::email(' Admin@EXAMPLE.test ')==='admin@example.test','Normalized email');reject(fn()=>UserAccounts::email('invalid'),'Invalid email');reject(fn()=>UserAccounts::role('root'),'Unknown role');reject(fn()=>UserAccounts::password('short',true),'Short password');reject(fn()=>UserAccounts::password("long-password\0value",true),'NUL password');reject(fn()=>UserAccounts::password(str_repeat('a',1025),true),'Long password');check(UserAccounts::password('correct horse battery staple',true)==='correct horse battery staple','Valid password');
check(Passkeys::origin('https://climate.example.test')===['origin'=>'https://climate.example.test','rp_id'=>'climate.example.test'],'Canonical origin');check(Passkeys::origin('https://climate.example.test:8443')['rp_id']==='climate.example.test','Nondefault port');
foreach(['http://climate.example.test','https://192.168.3.6','https://climate.example.test/','https://user@climate.example.test','https://climate.example.test:443','https://climate.example.test?query=x','https://localhost','https://climate.example.test#foo'] as $url)check(Passkeys::origin($url)===null,'Reject origin '.$url);
check(!Passkeys::available([],['HTTPS'=>'on','HTTP_HOST'=>'climate.example.test']),'Disabled by default');check(!Passkeys::available(['passkeys'=>['enabled'=>true,'origin'=>'https://climate.example.test']],['HTTPS'=>'on','HTTP_HOST'=>'other.example.test']),'Wrong host');
$challenge=random_bytes(32);check(Passkeys::decode(Passkeys::encode($challenge),32,32)===$challenge,'Binary round trip');foreach(['','abc=','a','!!!!','AB'] as $value)reject(fn()=>Passkeys::decode($value,32),'Noncanonical data');
$origin='https://climate.example.test';$client=['type'=>'webauthn.get','origin'=>$origin,'challenge'=>Passkeys::encode($challenge),'crossOrigin'=>false];Passkeys::clientData(json_encode($client),$origin,'webauthn.get',$challenge);
foreach([['origin'=>'https://evilclimate.example.test'],['origin'=>'https://climate.example.test:8443'],['crossOrigin'=>true],['type'=>'webauthn.create'],['challenge'=>Passkeys::encode(random_bytes(32))],['topOrigin'=>$origin],['tokenBinding'=>['status'=>'present']]] as $bad)reject(fn()=>Passkeys::clientData(json_encode(array_replace($client,$bad)),$origin,'webauthn.get',$challenge),'Invalid client data');
$auth=fn(int $flags)=>str_repeat("\0",32).chr($flags).str_repeat("\0",4);
Passkeys::flags($auth(0x05),false);Passkeys::flags($auth(0x1d),false);Passkeys::flags($auth(0x45),true);
foreach([0,1,4,0x15,0x45] as $flags)reject(fn()=>Passkeys::flags($auth($flags),false),'Invalid assertion flags');reject(fn()=>Passkeys::flags($auth(0x05),true),'Registration missing attested data');
echo "User-account and passkey policy tests passed (no database or authenticator dependency)\n";
