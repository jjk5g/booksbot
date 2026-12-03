<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/common.php';
require __DIR__.'/cloud-motion.php';
$dir=priv().'/satellite';$manifest=json_decode(@file_get_contents($dir.'/manifest.json')?:'{}',true);
if(!is_array($manifest))throw new RuntimeException('Manifest unavailable');
$m=cmRun($dir,$manifest,q(db(),'SELECT duid,name,lat,lon FROM plants WHERE portfolio=1 ORDER BY name'));
echo 'Cloud motion '.($m['status']??'unavailable').' '.($m['observed_slot']?gmdate('c',$m['observed_slot']):'no timestamp').'; geometry '.json_encode($m['geometry']).'; sites '.json_encode(array_map(fn($r)=>['state'=>$r['state'],'speed_kmh'=>$r['speed_kmh'],'correlation'=>$r['correlation'],'window_start_utc'=>$r['window_start_utc'],'window_end_utc'=>$r['window_end_utc']],$m['sites'])).PHP_EOL;
