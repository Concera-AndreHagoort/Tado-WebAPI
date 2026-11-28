<?php

require __DIR__ . '/../src/Core.php';
$p = new Climate\Simulator();
if ($p->setpoint(21.5)['target_temperature'] !== 21.5) {
    exit(1);
}
foreach ([4, 31, INF, NAN] as $v) {
    try {
        $p->setpoint($v);
        exit(1);
    } catch (InvalidArgumentException $e) {
    }
}
echo"Simulator tests passed\n";
