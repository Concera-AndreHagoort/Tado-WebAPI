<?php

declare(strict_types=1);
require __DIR__ . '/../src/Tolerances.php';
use Climate\Tolerances;
$rows = [
    ['scope'=>'tenant','home_id'=>'','entity_id'=>'','lower_tolerance'=>'0.3','upper_tolerance'=>'0.4'],
    ['scope'=>'home','home_id'=>'1','entity_id'=>'','lower_tolerance'=>'0.5','upper_tolerance'=>'0.6'],
    ['scope'=>'zone','home_id'=>'1','entity_id'=>'z','lower_tolerance'=>'0.1','upper_tolerance'=>'0.2'],
    ['scope'=>'device','home_id'=>'1','entity_id'=>'d','lower_tolerance'=>'0.7','upper_tolerance'=>'0.8'],
];
foreach ([['zone','1','z',0.1],['device','1','d',0.7],['zone','1','other',0.5],['zone','2','z',0.3],['tenant','','',0.3]] as [$scope,$home,$id,$expected]) {
    if (Tolerances::resolve($rows,$scope,$home,$id)['lower'] !== $expected) throw new RuntimeException('Inheritance failed');
}
if (Tolerances::resolve([], 'zone','1','z')['upper'] !== 0.2) throw new RuntimeException('Default failed');
foreach ([-1, 6, '0.2', INF, null] as $invalid) {
    try { Tolerances::number($invalid); } catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Invalid tolerance accepted');
}
// The device write guard must run before any database interaction.
$db = new class extends PDO { public function __construct() {} };
foreach ([['lower'=>0.2,'upper'=>0.2], ['inherit'=>true]] as $body) {
    try {
        Tolerances::save($db, '1', '1', 'device', '1', 'd', $body, []);
        throw new RuntimeException('Device configuration write accepted');
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() !== 'Device configuration is read-only') throw $e;
    }
}
echo "Tolerance tests passed\n";
