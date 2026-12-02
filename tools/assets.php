<?php
declare(strict_types=1);
// Download pinned public UI distributions at setup, never at runtime.
$assets=[
    'bootstrap.min.css'=>'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
    'bootstrap.bundle.min.js'=>'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js',
    'jquery.min.js'=>'https://code.jquery.com/jquery-3.7.1.min.js',
    'dataTables.min.js'=>'https://cdn.datatables.net/2.1.8/js/dataTables.min.js',
    'dataTables.bootstrap5.min.js'=>'https://cdn.datatables.net/2.1.8/js/dataTables.bootstrap5.min.js',
    'dataTables.bootstrap5.min.css'=>'https://cdn.datatables.net/2.1.8/css/dataTables.bootstrap5.min.css',
    'cytoscape.min.js'=>'https://cdn.jsdelivr.net/npm/cytoscape@3.29.2/dist/cytoscape.min.js',
    'chart.umd.js'=>'https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.js',
    'tom-select.complete.min.js'=>'https://cdn.jsdelivr.net/npm/tom-select@2.4.3/dist/js/tom-select.complete.min.js',
    'tom-select.bootstrap5.min.css'=>'https://cdn.jsdelivr.net/npm/tom-select@2.4.3/dist/css/tom-select.bootstrap5.min.css',
];
$dir=dirname(__DIR__).'/public/assets/vendor';
if(!is_dir($dir)&&!mkdir($dir,0775,true))throw new RuntimeException('Cannot create assets directory.');
foreach($assets as $name=>$url){
    $context=stream_context_create(['http'=>['timeout'=>30,'follow_location'=>0,'ignore_errors'=>false],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $content=@file_get_contents($url,false,$context);
    if($content===false||strlen($content)<100||preg_match('/^\s*<!doctype html/i',$content))throw new RuntimeException('Could not download '.$name);
    $tmp=$dir.'/'.$name.'.tmp';if(file_put_contents($tmp,$content)===false||!rename($tmp,$dir.'/'.$name))throw new RuntimeException('Could not save '.$name);
    echo "$name ".hash('sha256',$content).PHP_EOL;
}
