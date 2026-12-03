<?php
declare(strict_types=1);
// Experimental image-pattern tracking only; never a calibrated cloud mask or shadow model.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function cmGeometry(array $f):array{
 $w=(int)($f['width']??0);$h=(int)($f['height']??0);$nom=$w*35/45;
 // JMA publishes nominal 110E/10S to 155E/45S. Approximate map extent; retain footer.
 $mh=$h>=$nom&&$h-$nom<=max(50,$nom*.09)?$nom:$h;
 $usable=$w>=400&&$h>=300&&abs($mh-$nom)/max(1,$nom)<=.035;
 return ['width'=>$w,'height'=>$h,'map_height'=>round($mh,2),'west'=>110,'east'=>155,'north'=>-10,'south'=>-45,'tracking_usable'=>$usable,'registration'=>'nominal JMA extent; not surveyed/georectified'];
}
function cmPixel(array $g,float $lon,float $lat):array{return [($lon-110)/45*$g['width'],(-10-$lat)/35*$g['map_height']];}
function cmTile($im,int $x,int $y,int $r):array{
 $w=imagesx($im);$h=imagesy($im);$a=[];$size=2*$r+1;
 for($j=-$r;$j<=$r;$j++)for($i=-$r;$i<=$r;$i++){
  $xx=$x+$i;$yy=$y+$j;if($xx<0||$yy<0||$xx>=$w||$yy>=$h){$a[]=-1;continue;}
  $v=imagecolorat($im,$xx,$yy);$R=($v>>16)&255;$G=($v>>8)&255;$B=$v&255;
  // Exclude strongly coloured geographical line overlays; not a cloud classifier.
  $a[]=max($R,$G,$B)-min($R,$G,$B)>35?-1:(int)round(.299*$R+.587*$G+.114*$B);
 }
 return ['a'=>$a,'r'=>$r,'size'=>$size];
}
function cmAt(array &$a,int $x,int $y):int{
 $r=$a['r'];if(abs($x)>$r||abs($y)>$r)return -1;
 return $a['a'][($y+$r)*$a['size']+$x+$r];
}
function cmCorrelation(array &$older,array &$newer,int $dx,int $dy,int $patch):?array{
 $c=$sx=$sy=$sxx=$syy=$sxy=$err=0;
 for($y=-$patch;$y<=$patch;$y+=2)for($x=-$patch;$x<=$patch;$x+=2){
  $a=cmAt($older,$x-$dx,$y-$dy);$b=cmAt($newer,$x,$y);if($a<0||$b<0)continue;
  $c++;$sx+=$a;$sy+=$b;$sxx+=$a*$a;$syy+=$b*$b;$sxy+=$a*$b;$err+=abs($a-$b);
 }
 if($c<100)return null;$vx=$sxx-$sx*$sx/$c;$vy=$syy-$sy*$sy/$c;
 if($vx/$c<144||$vy/$c<144)return null;
 return ['r'=>($sxy-$sx*$sy/$c)/sqrt($vx*$vy),'mad'=>$err/$c,'dx'=>$dx,'dy'=>$dy,'texture'=>sqrt($vy/$c)];
}
function cmMatch(array &$a,array &$b,int $radius,int $patch):?array{
 $all=[];$zero=cmCorrelation($a,$b,0,0,$patch);
 for($dy=-$radius;$dy<=$radius;$dy++)for($dx=-$radius;$dx<=$radius;$dx++){
  if($dx*$dx+$dy*$dy>$radius*$radius)continue;$v=cmCorrelation($a,$b,$dx,$dy,$patch);if($v)$all[]=$v;
 }
 if(!$all)return null;usort($all,fn($x,$y)=>($y['r']-.0015*$y['mad'])<=>($x['r']-.0015*$x['mad']));$v=$all[0];$second=null;
 foreach($all as $p)if(hypot($p['dx']-$v['dx'],$p['dy']-$v['dy'])>=2.0){$second=$p;break;}
 if(!$second||!$zero||$v['r']<.80||$v['mad']>32||$v['r']-$zero['r']<.025||$v['r']-$second['r']<.018||hypot($v['dx'],$v['dy'])<1)return null;
 return $v;
}
function cmDisk(array &$tile,float $x,float $y,int $r=2):?float{
 $x=(int)round($x);$y=(int)round($y);$s=0;$n=0;$expected=0;
 for($dy=-$r;$dy<=$r;$dy++)for($dx=-$r;$dx<=$r;$dx++){if($dx*$dx+$dy*$dy>$r*$r)continue;$expected++;$v=cmAt($tile,$x+$dx,$y+$dy);if($v>=0){$s+=$v;$n++;}}
 return $n>=ceil($expected*.7)?$s/$n:null;
}
function cmAnalyze(array $frames,array $plants,string $dir,?int $now=null):array{
 $now=$now??time();$frames=array_values($frames);$latest=$frames?end($frames):null;$g=$latest?cmGeometry($latest):null;
 $out=['algorithm'=>'local normalized cross-correlation, bright infrared pattern advection v1','experimental'=>true,'observed_slot'=>$latest['slot']??null,'computed_utc'=>gmdate('c',$now),'geometry'=>$g,'status'=>'unavailable','reason'=>'Need three consecutive date-verified images','sites'=>[]];
 if(!$latest||count($frames)<3)return $out;
 if($now-$latest['slot']>2700||$latest['slot']>$now+120){$out['reason']='Latest image is older than 45 minutes or timestamp invalid';return $out;}
 if(!$g['tracking_usable']){$out['reason']='Raster aspect does not support nominal geographic tracking';return $out;}
 $last3=array_slice($frames,-3);$a=$last3[0];$b=$last3[1];$c=$last3[2];$dt1=($b['slot']-$a['slot'])/60;$dt2=($c['slot']-$b['slot'])/60;
 if($dt1!==10.0&&$dt1!==10||$dt2!==10.0&&$dt2!==10){$out['reason']='Missing consecutive ten-minute frames';return $out;}
 if(!function_exists('imagecreatefromjpeg')){$out['reason']='GD JPEG decoder unavailable';return $out;}
 $ims=[];try{
 foreach($last3 as $f){if((int)$f['width']!==$g['width']||(int)$f['height']!==$g['height']||!preg_match('/^\d{12}$/D',$f['id']))throw new RuntimeException('Inconsistent frame geometry');$im=@imagecreatefromjpeg($dir.'/'.$f['id'].'.jpg');if(!$im)throw new RuntimeException('Image could not be decoded');if(!imageistruecolor($im))imagepalettetotruecolor($im);$ims[]=$im;}
 $out['status']='analyzed';$out['reason']='Only coherent cold-bright image features qualify; no cloud or shade certainty';
 foreach($plants as $p){
  $id=$p['duid'];[$px,$py]=cmPixel($g,(float)$p['lon'],(float)$p['lat']);$x=(int)round($px);$y=(int)round($py);$kmX=111.2*cos(deg2rad((float)$p['lat']))*45/$g['width'];$kmY=111.2*35/$g['map_height'];$radius=max(2,min(15,(int)ceil(160/6/min($kmX,$kmY))));$patch=max(12,min(28,(int)round(110/min($kmX,$kmY))));$tileR=max($patch+$radius+4,8*$radius+5);
  $r=['state'=>'low_confidence','quality'=>'experimental / low','reason'=>'No reliable local motion match','crossing_min'=>null,'window_start_utc'=>null,'window_end_utc'=>null,'speed_kmh'=>null,'dx_10m'=>null,'dy_10m'=>null,'correlation'=>null,'x'=>$px,'y'=>$py];
  $t=[];foreach($ims as $im)$t[]=cmTile($im,$x,$y,$tileR);
  $v1=cmMatch($t[0],$t[1],$radius,$patch);$v2=cmMatch($t[1],$t[2],$radius,$patch);
  if(!$v1||!$v2){$out['sites'][$id]=$r;continue;}
  $dx=($v1['dx']+$v2['dx'])/2;$dy=($v1['dy']+$v2['dy'])/2;$speed=6*hypot($dx*$kmX,$dy*$kmY);
  if(hypot($v1['dx']-$v2['dx'],$v1['dy']-$v2['dy'])>1.5||$speed<8||$speed>160){$r['reason']='Motion pairs disagree or estimated speed outside filter';$out['sites'][$id]=$r;continue;}
  $r['speed_kmh']=round($speed,0);$r['dx_10m']=$dx;$r['dy_10m']=$dy;$r['correlation']=round(min($v1['r'],$v2['r']),2);$r['quality']='experimental / coherent texture';
  $hist=[];for($yy=-$patch;$yy<=$patch;$yy+=2)for($xx=-$patch;$xx<=$patch;$xx+=2){$v=cmAt($t[2],$xx,$yy);if($v>=0)$hist[]=$v;}sort($hist,SORT_NUMERIC);
  if(count($hist)<100){$r['reason']='Insufficient grayscale observations';$out['sites'][$id]=$r;continue;}
  $p20=$hist[(int)floor((count($hist)-1)*.2)];$p85=$hist[(int)floor((count($hist)-1)*.85)];$threshold=max(170,$p20+30,($p85+$p20)/2);
  if($p85-$p20<28||$p85<$threshold){$r['state']='motion_only';$r['reason']='Motion visible, but bright feature contrast insufficient for crossing estimate';$out['sites'][$id]=$r;continue;}
  $seq=[];for($i=0;$i<=7;$i++)$seq[]=cmDisk($t[2],-$i*$dx,-$i*$dy);
  if($seq[0]===null){$r['reason']='Site pixel area masked';$out['sites'][$id]=$r;continue;}
  if($seq[0]>=$threshold){$r['state']='bright_at_observation';$r['reason']='Bright infrared feature at approximate site on last image; not measured ground-level cloud';$out['sites'][$id]=$r;continue;}
  $found=null;for($i=1;$i<=6;$i++)if($seq[$i]!==null&&$seq[$i+1]!==null&&$seq[$i]>=$threshold&&$seq[$i+1]>=$threshold){$found=$i*10;break;}
  if($found===null){$r['state']='no_crossing_detected';$r['reason']='No persistent bright-feature crossing detected in the next 60 image-relative minutes; not a clear-sky guarantee';$out['sites'][$id]=$r;continue;}
  $center=$latest['slot']+$found*60;$lo=$center-15*60;$hi=$center+15*60;
  if($hi<$now){$r['state']='past_window';$r['reason']='Image-relative crossing window already passed; new observation needed';$out['sites'][$id]=$r;continue;}
  $r['state']='crossing';$r['crossing_min']=$found;$r['window_start_utc']=gmdate('c',$lo);$r['window_end_utc']=gmdate('c',$hi);$r['reason']='Advection of a persistent bright infrared feature, nominal image registration, ±15 min display window (not statistical confidence)';$out['sites'][$id]=$r;
 }
 }catch(Throwable $e){$out['status']='unavailable';$out['reason']='Image analysis failed: '.$e->getMessage();$out['sites']=[];}finally{foreach($ims as $im)imagedestroy($im);}
 return $out;
}
function cmRun(string $dir,array $manifest,array $plants):array{
 $f=$dir.'/motion.json';$old=json_decode(@file_get_contents($f)?:'{}',true);$slot=$manifest['newest_slot']??null;
 if($slot&&($old['observed_slot']??null)===$slot&&($old['status']??null)==='analyzed')return $old;
 $m=cmAnalyze($manifest['frames']??[],$plants,$dir);$tmp=tempnam($dir,'motion-');if(!$tmp)throw new RuntimeException('Motion cache temp unavailable');
 try{$json=json_encode($m,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)||!rename($tmp,$f))throw new RuntimeException('Motion cache write failed');}finally{if(is_file($tmp))unlink($tmp);}
 return $m;
}
