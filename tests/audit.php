<?php

declare(strict_types=1);
require __DIR__ . '/../src/Audit.php';
use Climate\Audit;
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$user = ['user_id'=>'10','key_id'=>'20'];
$browser = Audit::context($user,true,['REMOTE_ADDR'=>'192.0.2.1','HTTP_X_FORWARDED_FOR'=>'203.0.113.2']);
$api = Audit::context($user,false,['REMOTE_ADDR'=>'2001:db8::1']);
check($browser['origin']==='gateway_webapp' && $browser['ip_address']==='192.0.2.1' && $browser['actor_id']==='10','Browser attribution');
check($api['origin']==='gateway_api' && $api['ip_address']==='2001:db8::1','API attribution');
check(Audit::context($user,false,['HTTP_X_FORWARDED_FOR'=>'203.0.113.2'])['ip_address']===null,'Untrusted forwarded header');
check(Audit::context($user,false,['REMOTE_ADDR'=>'invalid'])['ip_address']===null,'Invalid peer address');
check(Audit::canRead('admin') && Audit::canRead('operator') && !Audit::canRead('viewer'),'Role enforcement');
$state = ['link'=>['state'=>'ONLINE'],'setting'=>['power'=>'ON','temperature'=>['celsius'=>20]],'overlay'=>null];
$before = Audit::settings($state);
check($before===['power'=>'ON','target'=>20.0,'termination'=>null],'Normalize schedule');
$state['sensorDataPoints'] = ['insideTemperature'=>['celsius'=>19.2]];
check(Audit::same($before,Audit::settings($state)),'Ignore measurements');
$state['setting']['temperature']['celsius'] = 21;
$state['overlay'] = ['termination'=>['type'=>'MANUAL']];
$after = Audit::settings($state);
check(!Audit::same($before,$after),'Detect setpoint/mode transition');
check(Audit::same($before,['termination'=>null,'target'=>20,'power'=>'ON']),'Normalized equality');
$offline = $state; $offline['link']['state']='OFFLINE';
check(Audit::settings($offline)===null && Audit::settings([])===null,'Missing/offline observation');
$missing=$state; unset($missing['overlay']); check(Audit::settings($missing)===null,'Missing overlay');
$off=$state; $off['setting']=['power'=>'OFF']; check(Audit::settings($off)['target']===null,'Off target');
[$context,$id]=Audit::correlate([],$before,$after,100,120);
check($context['origin']==='external_provider' && !isset($context['actor_id'],$context['ip_address']) && $id===null,'External transition');
$command=$browser+['command_id'=>'42','outcome'=>'verified','observed_at'=>110,'before_json'=>json_encode($before),'after_json'=>json_encode($after),'already_observed'=>0];
[$context,$id]=Audit::correlate([$command],$before,$after,100,120);
check($id==='42' && $context['confidence']==='correlated' && $context['actor_id']==='10','Unique command correlation');
foreach ([[$command,$command],[array_replace($command,['outcome'=>'unconfirmed'])],[array_replace($command,['already_observed'=>1])],[array_replace($command,['observed_at'=>99])],[array_replace($command,['after_json'=>'null'])]] as $commands) {
    [$context,$id]=Audit::correlate($commands,$before,$after,100,120);
    check($context['origin']==='unknown' && $id===null,'Ambiguous, failed, reused or mismatched command');
}
check(Audit::correlate([$command],$before,$after,100,1001)[0]['origin']==='unknown','Correlation time window');
check(Audit::correlate([],$before,$after,100,3700)[0]['origin']==='external_provider','External observation without command evidence across longer quota interval');
check(Audit::filters(['origin'=>'gateway_api','from'=>'100','to'=>'120'])===['origin'=>'gateway_api','from'=>100,'to'=>120],'Filter parsing');
foreach ([['origin'=>['gateway_api']],['action'=>'invalid'],['from'=>'121','to'=>'120'],['from'=>'-1']] as $invalid) {
    try { Audit::filters($invalid); } catch (InvalidArgumentException $error) { continue; }
    throw new RuntimeException('Invalid filter accepted');
}
echo "Audit unit tests passed\n";
