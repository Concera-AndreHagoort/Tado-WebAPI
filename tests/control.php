<?php
require __DIR__.'/../src/Control.php';
use Climate\Control;
$a=Control::overlay(['mode'=>'manual','temperature'=>21.5,'override'=>'timer','minutes'=>120]);
if ($a['termination']['durationInSeconds']!==7200 || !Control::verified($a,['overlay'=>$a])) exit(1);
if (Control::verified($a,['overlay'=>null])) exit(1);
if (!Control::verified(null,['overlay'=>null])) exit(1);
try { Control::overlay(['mode'=>'manual','temperature'=>99,'override'=>'schedule']); exit(1); } catch (InvalidArgumentException $e) {}
echo "Control tests passed\n";
