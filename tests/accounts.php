<?php

declare(strict_types=1);
require __DIR__.'/../src/Accounts.php';
require __DIR__.'/../src/Inventory.php';
use Climate\Accounts;
use Climate\Inventory;
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function account(int $id,int $at,array $homes, bool $connected=true): array {
    return ['account_id'=>$id,'name'=>'Account '.$id,'cache_at'=>$at,'token_box'=>$connected?'synthetic':null,'cache_json'=>json_encode($homes)];
}
$home1=['id'=>1,'name'=>'Home 1','zones'=>[['id'=>2,'name'=>'Room']],'devices'=>[]];
$home2=['id'=>2,'name'=>'Empty home','zones'=>[],'devices'=>[]];
$rows=[account(1,100,[$home1]),account(2,120,[$home1+['_observed_at'=>90],$home2]),account(3,130,[$home1],false)];
$homes=Accounts::merge($rows);
check(count($homes)===2,'Duplicate homes must collapse, disconnected accounts ignored');
$indexed=array_column($homes,null,'id');
check($indexed[1]['account_id']==='1' && $indexed[1]['cache_at']===100,'Freshest home, not account, selected');
check($indexed[2]['zones']===[],'Empty home retained');
$homes=Accounts::merge([account(2,100,[$home1]),account(1,100,[$home1])]);
check($homes[0]['account_id']==='1','Stable tie break');
$homes=Accounts::merge([account(1,100,[$home1],false),account(2,90,[$home1])]);
check($homes[0]['account_id']==='2','Disconnected primary fallback');
$inventory=Inventory::project(['homes'=>$homes],90);
check($inventory['homes'][0]['zones'][0]['id']==='tado_gen1:1:2','Existing zone identifiers preserved');
check($inventory['homes'][0]['account_id']==='2','Routing metadata preserved');
echo "Multi-account inventory unit tests passed\n";
$summaries=Accounts::summaries($rows);
check(array_column($summaries[0]['homes'],'id')===['1'],'First account home membership');
check(array_column($summaries[1]['homes'],'id')===['1','2'],'Shared home and empty home listed under second account');
check($summaries[2]['homes']===[] && !isset($summaries[0]['token_box']),'Disconnected account and credential privacy');
echo "Provider membership tests passed\n";
