<?php
declare(strict_types=1);
require __DIR__.'/common.php';
$dir=priv().'/satellite';$m=json_decode(@file_get_contents($dir.'/manifest.json')?:'{}',true);if(!is_array($m))$m=[];
if(isset($_GET['frame'])){
 $id=(string)$_GET['frame'];if(!preg_match('/^\d{12}$/D',$id)||!in_array($id,array_column($m['frames']??[],'id'),true)||!is_file($dir.'/'.$id.'.jpg')){http_response_code(404);exit;}
 $f=$dir.'/'.$id.'.jpg';header('Content-Type: image/jpeg');header('X-Content-Type-Options: nosniff');header('Cache-Control: public,max-age=86400,immutable');header('Content-Length: '.filesize($f));readfile($f);exit;
}
$last=$m['newest_slot']??null;$frames=$last?array_values(array_filter($m['frames']??[],fn($f)=>$f['slot']>=$last-7200)):[];
$motion=json_decode(@file_get_contents($dir.'/motion.json')?:'{}',true);if(!is_array($motion)||($motion['observed_slot']??null)!==$last||!$last||time()-$last>2700)$motion=null;
$frames=array_map(fn($f)=>['width'=>(int)($f['width']??0),'height'=>(int)($f['height']??0),'id'=>$f['id'],'slot_utc'=>gmdate('c',$f['slot']),'modified_utc'=>gmdate('c',$f['modified']),'url'=>'satellite.php?frame='.$f['id']],$frames);
jsonout(['source'=>'JMA Meteorological Satellite Center / Himawari-9 B13 infrared','source_url'=>'https://www.data.jma.go.jp/mscweb/data/himawari/sat_img.php?area=aus','status'=>!$last?'unavailable':(time()-$last>5400?'stale':'available'),'latest_slot_utc'=>$last?gmdate('c',$last):null,'checked_utc'=>isset($m['checked'])?gmdate('c',$m['checked']):null,'frames'=>$frames,'motion'=>$motion,'bounds'=>['west'=>110,'east'=>155,'north'=>-10,'south'=>-45],'message'=>$m['errors'][0]??null,'time_note'=>'Nominal slots verified against HTTP modification time. Original observation timestamp is printed on image.']);
