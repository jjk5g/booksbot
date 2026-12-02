<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/common.php';
set_time_limit(0);ini_set('memory_limit','256M');
$d=db();$mode=$argv[1]??'live';$lock=fopen(priv().'/collector.lock','c');
if(!flock($lock,LOCK_EX|LOCK_NB)){echo "Collector busy\n";exit;}
$known=array_fill_keys(array_column(q($d,'SELECT duid FROM plants'),'duid'),true);
function timekey($r,$keys){foreach($keys as $k){if($x=t($r[$k]??null))return $x;}return null;}
function bands($r,$p){$a=[];for($i=1;$i<=10;$i++)$a[]=n($r[$p.$i]??null);return json_encode($a);}
function row(PDO $d,string $source,array $r,array $known):int {
  $id=strtoupper($r['DUID']??'');$reg=$r['REGIONID']??'';$ts=timekey($r,['SETTLEMENTDATE','INTERVAL_DATETIME','DATETIME']);$notIntervention=(int)($r['INTERVENTION']??0)===0;
  if($source==='scada'&&$id&&isset($known[$id])&&$ts&&n($r['SCADAVALUE']??null)!==null){put($d,'scada',['duid'=>$id,'ts'=>$ts,'mw'=>n($r['SCADAVALUE'])]);return 1;}
  if($source==='forecast'&&in_array($reg,REGIONS,true)&&$notIntervention){$run=timekey($r,['RUN_DATETIME','RUNDATETIME']);$valid=timekey($r,['INTERVAL_DATETIME']);$rrp=n($r['RRP']??null);if($run&&$valid&&n($r['SS_SOLAR_AVAILABILITY']??null)!==null){put($d,'regional_solar_availability',['region'=>$reg,'run'=>$run,'ts'=>$valid,'availability'=>n($r['SS_SOLAR_AVAILABILITY'])]);}if($run&&$valid&&$rrp!==null){put($d,'forecasts',['region'=>$reg,'run'=>$run,'ts'=>$valid,'rrp'=>$rrp]);return 1;}}
  if(in_array($source,['market','dispatch'],true)&&in_array($reg,REGIONS,true)&&$ts&&$notIntervention&&(isset($r['RRP'])||isset($r['TOTALDEMAND']))){$old=first($d,'SELECT * FROM market WHERE region=? AND ts=?',[$reg,$ts]);put($d,'market',['region'=>$reg,'ts'=>$ts,'rrp'=>n($r['RRP']??null)??($old['rrp']??null),'demand'=>n($r['TOTALDEMAND']??null)??($old['demand']??null)]);return 1;}
  if(in_array($source,['market','dispatch'],true)&&$id&&isset($known[$id])&&$ts&&$notIntervention&&isset($r['TOTALCLEARED'])){put($d,'dispatch',['duid'=>$id,'ts'=>$ts,'target'=>n($r['TOTALCLEARED']),'availability'=>n($r['AVAILABILITY']??$r['UIGF']??null),'initial'=>n($r['INITIALMW']??null),'cap'=>n($r['SEMIDISPATCHCAP']??null)]);return 1;}
  if($source==='bids'&&isset($known[$id])&&strtoupper($r['BIDTYPE']??'')==='ENERGY'&&in_array(strtoupper($r['DIRECTION']??''),['','GEN','BIDIRECTIONAL'],true)){
    $day=timekey($r,['TRADINGDATE','SETTLEMENTDATE']);$offer=timekey($r,['OFFERDATETIME','OFFERDATE']);
    if($day&&$offer&&(isset($r['PRICEBAND1'])||isset($r['BANDAVAIL1']))){$p=isset($r['BANDAVAIL1']);$start=(int)($r['PERIODID']??0);put($d,'bids',['duid'=>$id,'market_day'=>$day,'offer_ts'=>$offer,'period_from'=>$start,'period_to'=>(int)($r['PERIODIDTO']??$start),'kind'=>$p?'period':'daily','prices'=>$p?null:bands($r,'PRICEBAND'),'volumes'=>$p?bands($r,'BANDAVAIL'):null,'maxavail'=>n($r['MAXAVAIL']??null),'reason'=>$r['REBIDEXPLANATION']??$r['REBID_REASON']??null,'raw'=>json_encode($r,JSON_INVALID_UTF8_SUBSTITUTE)]);return 1;}
  }
  return 0;
}
function readzip(PDO $d,string $path,string $source,array $known,int $depth=0):int {
  if(!class_exists('ZipArchive'))throw new RuntimeException('ZipArchive missing');$z=new ZipArchive();if($z->open($path)!==true)throw new RuntimeException('Invalid ZIP');$count=0;
  try{for($i=0;$i<$z->numFiles;$i++){$st=$z->statIndex($i);$name=$st['name'];if($st['size']>800000000)throw new RuntimeException('Large ZIP member');
  if(preg_match('/\.csv$/i',$name)){
    $fp=$z->getStream($name);if(!$fp)throw new RuntimeException('CSV stream unavailable');$headers=[];
    try{while(($a=fgetcsv($fp,0,',','"',''))!==false){if(count($a)<5)continue;$type=strtoupper(trim($a[0],"\xEF\xBB\xBF "));$k=implode('|',array_slice($a,1,3));if($type==='I'){$headers[$k]=array_map(fn($x)=>strtoupper(trim($x)),array_slice($a,4));continue;}if($type!=='D'||!isset($headers[$k]))continue;$h=$headers[$k];$v=array_slice($a,4);$v=array_slice(array_pad($v,count($h),''),0,count($h));$count+=row($d,$source,array_combine($h,$v),$known);}}finally{fclose($fp);}
  }elseif($depth<1&&preg_match('/\.zip$/i',$name)){$tmp=tempnam(priv(),'nested-');$fp=$z->getStream($name);$out=fopen($tmp,'wb');stream_copy_to_stream($fp,$out);fclose($fp);fclose($out);try{$count+=readzip($d,$tmp,$source,$known,$depth+1);}finally{unlink($tmp);}}
  }}finally{$z->close();}return $count;
}
function feed(PDO $d,string $dir,string $source,int $max,array $known,bool $daily=false):void{
 try{$html=http(NEM.$dir.'/',4000000)['body'];preg_match_all('/\b(PUBLIC_[A-Z0-9_]+\.zip)\b/i',$html,$m);$files=array_values(array_unique($m[1]));sort($files,SORT_STRING);if(!$files)throw new RuntimeException('No ZIP files');$files=array_slice($files,-($daily?31:600));
 $done=array_fill_keys(array_column(q($d,'SELECT file FROM imports WHERE source=?',[$source]),'file'),true);
 $pending=array_values(array_filter($files,fn($f)=>!isset($done[$f])));if(!$pending){status($d,$source,'No new files; up to date',true);return;}
 $newest=min($daily?1:3,$max);$chosen=array_values(array_unique(array_merge(array_slice($pending,-$newest),array_slice($pending,0,max(0,$max-$newest)))));$rows=0;$errs=[];
 foreach($chosen as $f){$tmp=tempnam(priv(),'nem-');try{file_put_contents($tmp,http(NEM.$dir.'/'.rawurlencode($f))['body']);$d->beginTransaction();$count=readzip($d,$tmp,$source,$known);if($count===0)throw new RuntimeException('No matching rows; source schema needs review');put($d,'imports',['file'=>$f,'source'=>$source,'at'=>utc(),'rows'=>$count]);$d->commit();$rows+=$count;}catch(Throwable $e){if($d->inTransaction())$d->rollBack();$errs[]=$f.' '.$e->getMessage();}finally{unlink($tmp);}}
 status($d,$source,$rows.' rows; '.count($pending).' files pending before run'.($errs?'; '.implode(' | ',array_slice($errs,0,2)):''),$rows>0);
 }catch(Throwable $e){status($d,$source,$e->getMessage(),false);}
}
function weather(PDO $d):void{
 $count=0;$errors=[];foreach(q($d,'SELECT * FROM plants WHERE portfolio=1') as $p){$id=$p['duid'];$cache=first($d,'SELECT * FROM weather_cache WHERE duid=?',[$id]);if(($cache['expires']??0)>time())continue;
 try{$h=[];if(!empty($cache['modified']))$h[]='If-Modified-Since: '.$cache['modified'];
 $res=http('https://api.met.no/weatherapi/locationforecast/2.0/complete?lat='.number_format($p['lat'],4,'.','').'&lon='.number_format($p['lon'],4,'.',''),3000000,$h);
 if($res['code']===200){$j=json_decode($res['body'],true,512,JSON_THROW_ON_ERROR);$issued=t($j['properties']['meta']['updated_at']??null)??utc();$d->beginTransaction();
 foreach($j['properties']['timeseries']??[] as $f){$valid=t($f['time']??null);if(!$valid)continue;$a=$f['data']['instant']['details']??[];put($d,'weather',['duid'=>$id,'issued'=>$issued,'valid'=>$valid,'cloud'=>n($a['cloud_area_fraction']??null),'temp'=>n($a['air_temperature']??null),'wind'=>n($a['wind_speed']??null),'humidity'=>n($a['relative_humidity']??null),'rain'=>n($f['data']['next_1_hours']['details']['precipitation_amount']??null)]);$count++;}$d->commit();}
 put($d,'weather_cache',['duid'=>$id,'expires'=>max(time()+10800,strtotime($res['headers']['expires']??'')?:0)+random_int(0,120),'modified'=>$res['headers']['last-modified']??($cache['modified']??null)]);usleep(200000);
 }catch(Throwable $e){if($d->inTransaction())$d->rollBack();$errors[]=$id.' '.$e->getMessage();}}
 status($d,'weather',$count.' forecast points'.($errors?'; '.implode(' | ',$errors):'; cache respected'),!$errors);
}
if($mode==='live'){feed($d,'Dispatch_SCADA','scada',10,$known);feed($d,'DispatchIS_Reports','market',10,$known);feed($d,'P5_Reports','forecast',2,$known);}
elseif($mode==='daily'){feed($d,'Next_Day_Offer_Energy_SPARSE','bids',2,$known,true);feed($d,'Next_Day_Dispatch','dispatch',2,$known,true);}
elseif($mode==='regional'){
$html=http(NEM.'P5_Reports/',4000000)['body'];preg_match_all('/\b(PUBLIC_[A-Z0-9_]+\.zip)\b/i',$html,$m);$files=array_values(array_unique($m[1]));sort($files,SORT_STRING);if(!$files)throw new RuntimeException('No P5 report');$file=end($files);$tmp=tempnam(priv(),'p5-');try{file_put_contents($tmp,http(NEM.'P5_Reports/'.rawurlencode($file),5000000)['body']);$d->beginTransaction();$rows=readzip($d,$tmp,'forecast',$known);$d->commit();echo $file.' parsed '.$rows.' forecast rows; regional '.json_encode(q($d,'SELECT region,COUNT(*) AS samples,MAX(run) AS latest_run,MAX(ts) AS valid_until FROM regional_solar_availability GROUP BY region')).PHP_EOL;}catch(Throwable $e){if($d->inTransaction())$d->rollBack();throw $e;}finally{unlink($tmp);}
}
elseif($mode==='weather'){weather($d);}
elseif($mode==='health'){echo 'PDO '.implode(',',PDO::getAvailableDrivers()).'; ZIP '.(class_exists('ZipArchive')?'yes':'no').'; curl '.(function_exists('curl_init')?'yes':'no').PHP_EOL;echo 'DB '.count(q($d,'SELECT * FROM plants')).' plants'.PHP_EOL;}
else{throw new RuntimeException('Unknown mode');}
