<?php
declare(strict_types=1);
require __DIR__.'/../src/Inventory.php';
require __DIR__.'/../src/MonitorRunner.php';
use Climate\Inventory;
function reject(array $next,array $previous,string $message): void {
    try {Inventory::assertNonDestructiveDiscovery($next,$previous);}
    catch(DomainException $e){
        if(Climate\MonitorRunner::reason($e)!==$e->getMessage())throw new RuntimeException('Inventory rejection reason was hidden from provider diagnostics');
        return;
    }
    throw new RuntimeException($message);
}
// Reproduce replacement of the three populated home IDs by two different empty homes.
$previous=[];
foreach([615667,2348314,2348318] as $id)$previous[]=['id'=>$id,'name'=>'Fixture home','zones'=>[['id'=>1]],'devices'=>[['serialNo'=>'TEST'.$id]],'_observed_at'=>100];
$empty=[['id'=>2348307,'zones'=>[],'devices'=>[]],['id'=>2348308,'zones'=>[],'devices'=>[]]];
reject($empty,$previous,'Entire populated inventory replacement was accepted');
reject($empty,[],'An already-empty cache must not become a successful empty refresh');
reject(array_slice($previous,0,2),$previous,'One previously populated home disappeared');
$replacement=$previous;$replacement[2]['id']=999;
reject($replacement,$previous,'Different populated home must not silently replace a known populated home');
$noDevices=$previous;$noDevices[0]['devices']=[];
reject($noDevices,$previous,'Device loss on a known home was accepted');
reject([$previous[0],$previous[0]],[],'Duplicate home IDs were accepted');
reject([],[],'No-home discovery was accepted');
Inventory::assertNonDestructiveDiscovery($previous,$previous);
Inventory::assertNonDestructiveDiscovery(array_merge($previous,$empty),$previous);
Inventory::assertNonDestructiveDiscovery($previous,array_merge($previous,$empty));
// A distinct Cloud account is checked only against its own previous cache.
Inventory::assertNonDestructiveDiscovery([['id'=>999,'zones'=>[['id'=>1]],'devices'=>[]]],[]);
if($previous[0]['_observed_at']!==100)throw new RuntimeException('Guard mutated timestamps');
echo "Cloud discovery replacement and account isolation tests passed.\n";
