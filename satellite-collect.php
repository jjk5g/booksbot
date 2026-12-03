<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/common.php';
const JMA='https://www.data.jma.go.jp/mscweb/data/himawari/';
$dir=priv().'/satellite';if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Satellite cache unavailable');
$lock=fopen($dir.'/collect.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){echo "Satellite collector busy\n";exit;}
function atomic(string $path,string $body):void{$tmp=tempnam(dirname($path),'tmp-');if(!$tmp)throw new RuntimeException('Temporary file unavailable');try{if(file_put_contents($tmp,$body,LOCK_EX)!==strlen($body)||!rename($tmp,$path))throw new RuntimeException('Write failed');}finally{if(is_file($tmp))unlink($tmp);}}
function imgfetch(string $url):array{
 $h=[];$body='';$c=curl_init($url);curl_setopt_array($c,[CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_USERAGENT=>'SolarPortfolioMonitor/1.1 (https://awake-goldenrod-duck-53.hostingersite.com/solar/)',CURLOPT_ENCODING=>'',CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$h){if(str_starts_with($l,'HTTP/'))$h=[];if(str_contains($l,':')){[$k,$v]=explode(':',$l,2);$h[strtolower(trim($k))]=trim($v);}return strlen($l);},CURLOPT_WRITEFUNCTION=>function($c,$s)use(&$body){if(strlen($body)+strlen($s)>2500000)return 0;$body.=$s;return strlen($s);}]);
 $ok=curl_exec($c);$code=curl_getinfo($c,CURLINFO_HTTP_CODE);$err=curl_error($c);curl_close($c);if($ok===false||$code!==200)throw new RuntimeException('HTTP '.$code.' '.$err);
 $im=@getimagesizefromstring($body);if(!$im||$im[2]!==IMAGETYPE_JPEG||$im[0]<400||$im[1]<300)throw new RuntimeException('Unexpected image response');return [$body,$h,$im];
}
$old=json_decode(@file_get_contents($dir.'/manifest.json')?:'{}',true);$frames=[];
foreach($old['frames']??[] as $f)if(isset($f['id'],$f['slot'])&&preg_match('/^\d{12}$/D',$f['id'])&&is_file($dir.'/'.$f['id'].'.jpg')&&$f['slot']>=time()-6*3600)$frames[$f['id']]=$f;
$latest=(int)(floor((time()-20*60)/600)*600);$errors=[];$downloaded=0;$requests=0;
// JMA uses rotating UTC time-of-day names. Do not assume yesterday's image is today's.
// Require a matching Last-Modified header and preserve the original footer timestamp.
for($i=0;$i<13;$i++){
 $slot=$latest-$i*600;$id=gmdate('YmdHi',$slot);if(isset($frames[$id]))continue;if($requests++>=13)break;
 try{
  [$body,$headers,$im]=imgfetch(JMA.'img/aus/aus_b13_'.gmdate('Hi',$slot).'.jpg');
  $modified=isset($headers['last-modified'])?strtotime($headers['last-modified']):false;
  if($modified===false||$modified<$slot-120||$modified>$slot+7200||$modified>time()+120)throw new RuntimeException('Rotating image date not verified');
  $hash=hash('sha256',$body);foreach($frames as $existing)if(($existing['sha256']??null)===$hash)throw new RuntimeException('Duplicate image');
  atomic($dir.'/'.$id.'.jpg',$body);$frames[$id]=['id'=>$id,'slot'=>$slot,'modified'=>$modified,'sha256'=>$hash,'width'=>$im[0],'height'=>$im[1]];$downloaded++;
 }catch(Throwable $e){$errors[]=gmdate('H:i',$slot).' '.$e->getMessage();if(count($errors)>=3&&$downloaded===0)break;}
 usleep(400000);
}
ksort($frames);$frames=array_values(array_slice($frames,-37,null,true));$last=$frames?end($frames):null;
$m=['checked'=>time(),'newest_slot'=>$last['slot']??null,'frames'=>$frames,'downloaded'=>$downloaded,'errors'=>array_slice($errors,0,5),'status'=>!$last?'unavailable':(time()-$last['slot']>5400?'stale':'available')];
atomic($dir.'/manifest.json',json_encode($m,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));$keep=array_fill_keys(array_column($frames,'id'),true);
foreach(glob($dir.'/????????????.jpg')?:[] as $p)if(!isset($keep[basename($p,'.jpg')]))@unlink($p);
try{require_once __DIR__.'/cloud-motion.php';$motion=cmRun($dir,$m,q(db(),'SELECT duid,name,lat,lon FROM plants WHERE portfolio=1 ORDER BY name'));echo 'Motion '.$motion['status'].'; '.count($motion['sites']).' sites'.PHP_EOL;}catch(Throwable $e){echo 'Motion unavailable: '.$e->getMessage().PHP_EOL;}
echo 'Satellite '.$m['status'].': '.count($frames).' frames; '.$downloaded.' new; '.implode(' | ',$m['errors']).PHP_EOL;
