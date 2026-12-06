<?php
/** Verify deployed CLI configuration fails before configuration or database access. */
declare(strict_types=1);
$root=sys_get_temp_dir().'/climate-receipt-'.bin2hex(random_bytes(6));
mkdir($root,0700);mkdir($root.'/src',0700);
copy(__DIR__.'/../src/Environment.php',$root.'/src/Environment.php');
copy(__DIR__.'/../src/Core.php',$root.'/src/Core.php');
$marker=$root.'/loaded';$config=$root.'/config.php';
file_put_contents($config,'<?php file_put_contents('.var_export($marker,true).',"loaded");throw new RuntimeException("fixture configuration loaded");');
$base=getenv();foreach(array_keys($base) as $key)if(str_starts_with($key,'CLIMATE_'))unset($base[$key]);
$run=static function(array $values,string $expected,bool $loaded=false,string $action='database')use($root,$base,$marker):void{
    if(is_file($marker))unlink($marker);
    $code='require '.var_export($root.'/src/Core.php',true).';try{'.($action==='lock'?'Climate\\Environment::lockName("1");':($action==='name'?'Climate\\Environment::name();':'Climate\\Core::db();')).'echo "unexpected success";exit(0);}catch(Throwable $e){echo $e->getMessage();exit(3);}';
    $process=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,array_replace($base,$values));
    if(!is_resource($process))throw new RuntimeException('Could not start receipt fixture');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);
    if($status!==3||$output!==$expected||$errors!=='')throw new RuntimeException('Receipt guard returned an unexpected result: '.$output);
    if(is_file($marker)!==$loaded)throw new RuntimeException('Configuration was loaded before the receipt guard');
};
try{
    $run(['CLIMATE_ENVIRONMENT'=>'production'],'CLIMATE_CONFIG is required for an explicit deployment environment');
    $run(['CLIMATE_ENVIRONMENT'=>'beta','CLIMATE_CONFIG'=>'relative.php'],'CLIMATE_CONFIG must be an absolute file path');
    $run(['CLIMATE_ENVIRONMENT'=>'beta'],'CLIMATE_CONFIG is required for an explicit deployment environment',false,'lock');
    $run(['CLIMATE_CONFIG'=>$config],'fixture configuration loaded',true);
    file_put_contents($root.'/DEPLOYMENT.json',json_encode(['environment'=>'production','version'=>'0.5.22-dev']));
    $run(['CLIMATE_CONFIG'=>$config],'CLIMATE_ENVIRONMENT is required for an installed release');
    $run(['CLIMATE_ENVIRONMENT'=>'beta','CLIMATE_CONFIG'=>$config],'Runtime environment does not match the installed release');
    $run(['CLIMATE_ENVIRONMENT'=>'production'],'CLIMATE_CONFIG is required for an explicit deployment environment');
    $run(['CLIMATE_ENVIRONMENT'=>'production'],'CLIMATE_CONFIG is required for an explicit deployment environment',false,'name');
    $run(['CLIMATE_ENVIRONMENT'=>'production','CLIMATE_CONFIG'=>'relative.php'],'CLIMATE_CONFIG must be an absolute file path');
    $run(['CLIMATE_ENVIRONMENT'=>'production','CLIMATE_CONFIG'=>$config],'fixture configuration loaded',true);
    file_put_contents($root.'/DEPLOYMENT.json','{broken');
    $run(['CLIMATE_ENVIRONMENT'=>'production','CLIMATE_CONFIG'=>$config],'Invalid deployment receipt');
    file_put_contents($root.'/DEPLOYMENT.json',json_encode(['environment'=>'unexpected']));
    $run(['CLIMATE_ENVIRONMENT'=>'production','CLIMATE_CONFIG'=>$config],'Invalid deployment receipt');
} finally {
    foreach(glob($root.'/src/*') as $path)unlink($path);rmdir($root.'/src');
    foreach(glob($root.'/*') as $path)unlink($path);rmdir($root);
}
echo "Installed-release receipt and explicit configuration guards passed\n";
