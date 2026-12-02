<?php
declare(strict_types=1);
const NEM='https://nemweb.com.au/Reports/Current/';
const REGIONS=['QLD1','NSW1','VIC1','SA1','TAS1'];
function priv():string {
  $d=dirname(__DIR__,2).'/solar-monitor-private';
  if(!is_dir($d)&&!mkdir($d,0700,true)&&!is_dir($d))throw new RuntimeException('Private directory unavailable');
  return $d;
}
function db():PDO {
  static $d;if($d)return $d;
  $d=new PDO('sqlite:'.priv().'/portfolio.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $d->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=12000');
  $d->exec("
  CREATE TABLE IF NOT EXISTS plants(duid TEXT PRIMARY KEY,name TEXT NOT NULL,region TEXT NOT NULL,capacity REAL,lat REAL,lon REAL,portfolio INTEGER NOT NULL);
  CREATE TABLE IF NOT EXISTS scada(duid TEXT,ts TEXT,mw REAL,PRIMARY KEY(duid,ts));
  CREATE INDEX IF NOT EXISTS scada_time ON scada(ts);
  CREATE TABLE IF NOT EXISTS market(region TEXT,ts TEXT,rrp REAL,demand REAL,PRIMARY KEY(region,ts));
  CREATE TABLE IF NOT EXISTS dispatch(duid TEXT,ts TEXT,target REAL,availability REAL,initial REAL,cap INTEGER,PRIMARY KEY(duid,ts));
  CREATE TABLE IF NOT EXISTS forecasts(region TEXT,run TEXT,ts TEXT,rrp REAL,PRIMARY KEY(region,run,ts));
  CREATE TABLE IF NOT EXISTS regional_solar(region TEXT,run TEXT,ts TEXT,uigf REAL,PRIMARY KEY(region,run,ts));
  CREATE TABLE IF NOT EXISTS regional_solar_availability(region TEXT,run TEXT,ts TEXT,availability REAL,PRIMARY KEY(region,run,ts));
  CREATE TABLE IF NOT EXISTS bids(duid TEXT,market_day TEXT,offer_ts TEXT,period_from INTEGER,period_to INTEGER,kind TEXT,prices TEXT,volumes TEXT,maxavail REAL,reason TEXT,raw TEXT,PRIMARY KEY(duid,market_day,offer_ts,period_from,kind));
  CREATE TABLE IF NOT EXISTS weather(duid TEXT,issued TEXT,valid TEXT,cloud REAL,temp REAL,wind REAL,humidity REAL,rain REAL,PRIMARY KEY(duid,issued,valid));
  CREATE TABLE IF NOT EXISTS weather_cache(duid TEXT PRIMARY KEY,expires INTEGER,modified TEXT);
  CREATE TABLE IF NOT EXISTS imports(file TEXT PRIMARY KEY,source TEXT,at TEXT,rows INTEGER);
  CREATE TABLE IF NOT EXISTS status(source TEXT PRIMARY KEY,checked TEXT,success TEXT,message TEXT);
  ");
  $seed=[
    ['CRWASF1','Corowa','NSW1',30,-35.995,146.370,1],['WAGGNSF1','Wagga North','NSW1',48,-35.0752,147.4351,1],
    ['JUNEESF1','Junee','NSW1',30,-34.8144,147.5722,1],['KINGASF1','Kingaroy','QLD1',40,-26.5384,151.8814,1],
    ['MOUSF1','Moura','QLD1',82,-24.5143,150.0866,1],['WYASF1','Wyalong','NSW1',53,-33.8870,147.3150,1],
    ['MUCRKSF1','Munna Creek','QLD1',120,-25.8778,152.4357,1],
    ['BOMENSF1','Bomen','NSW1',121,-35.0510,147.4408,0],['SEBSF1','Sebastopol','NSW1',90,-34.5460,147.6880,0],
    ['FINLYSF1','Finley','NSW1',162,-35.6498,145.5067,0],['WSTWYSF1','West Wyalong','NSW1',105,-33.8107,147.3245,0],
    ['WINTSF1','Winton','VIC1',85,-36.5041,146.1281,0],['GLENSF1','Glenrowan','VIC1',126,-36.4380,146.3090,0],
    ['NUMURSF1','Numurkah','VIC1',101,-36.2440,145.4520,0],['DDSF1','Darling Downs','QLD1',121,-27.1120,150.8819,0],
    ['YARANSF1','Yarranlea','QLD1',121,-27.5530,151.6030,0],['SRSF1','Susan River','QLD1',85,-25.2840,152.8680,0],
    ['LILYSF1','Lilyvale','QLD1',118,-23.8890,148.6190,0],['CLERMSF1','Clermont','QLD1',93,-22.8240,148.4710,0]
  ];
  $s=$d->prepare('INSERT OR IGNORE INTO plants VALUES(?,?,?,?,?,?,?)');foreach($seed as $p)$s->execute($p);
  return $d;
}
function q(PDO $d,string $sql,array $v=[]):array{$s=$d->prepare($sql);$s->execute($v);return $s->fetchAll();}
function first(PDO $d,string $sql,array $v=[]):array{return q($d,$sql,$v)[0]??[];}
function n($x):?float{return is_numeric($x)?(float)$x:null;}
function t($x):?string{if(!$x)return null;$x=str_replace(['/','T'],['-',' '],trim((string)$x));return preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/',$x)?substr($x,0,19):(preg_match('/^\d{4}-\d\d-\d\d$/',$x)?$x.' 00:00:00':null);}
function utc():string{return gmdate('Y-m-d H:i:s');}
function nemtime():string{return gmdate('Y-m-d H:i:s',time()+36000);}
function age(?string $ts):?int{if(!$ts)return null;$u=strtotime($ts.' +1000');return $u===false?null:(int)floor((time()-$u)/60);}
function dist($a,$b,$c,$d):float{$v=sin(deg2rad($c-$a)/2)**2+cos(deg2rad($a))*cos(deg2rad($c))*sin(deg2rad($d-$b)/2)**2;return 6371*2*asin(min(1,sqrt($v)));}
function put(PDO $d,string $table,array $vals):void{static $stm=[];$key=$table.'|'.implode(',',array_keys($vals));if(!isset($stm[$key]))$stm[$key]=$d->prepare('INSERT OR REPLACE INTO '.$table.'('.implode(',',array_keys($vals)).') VALUES('.implode(',',array_fill(0,count($vals),'?')).')');$stm[$key]->execute(array_values($vals));}
function status(PDO $d,string $source,string $msg,bool $ok):void{$old=first($d,'SELECT success FROM status WHERE source=?',[$source]);put($d,'status',['source'=>$source,'checked'=>utc(),'success'=>$ok?utc():($old['success']??null),'message'=>substr($msg,0,1000)]);echo $source.': '.$msg.PHP_EOL;}
function http(string $url,int $max=50000000,array $headers=[]):array{
  if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL missing');
  $c=curl_init($url);$body='';$h=[];
  curl_setopt_array($c,[CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>65,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_USERAGENT=>'SolarPortfolioMonitor/1.0 https://awake-goldenrod-duck-53.hostingersite.com/',CURLOPT_HTTPHEADER=>$headers,CURLOPT_ENCODING=>'',CURLOPT_WRITEFUNCTION=>function($c,$b)use(&$body,$max){if(strlen($body)+strlen($b)>$max)return 0;$body.=$b;return strlen($b);},CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$h){if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$h[strtolower(trim($k))]=trim($v);}return strlen($line);}]);
  $ok=curl_exec($c);$code=curl_getinfo($c,CURLINFO_HTTP_CODE);$err=curl_error($c);curl_close($c);
  if($ok===false||!in_array($code,[200,304],true))throw new RuntimeException('HTTP '.$code.' '.$err.' '.parse_url($url,PHP_URL_HOST));
  return ['body'=>$body,'headers'=>$h,'code'=>$code];
}
function jsonout($v):never{header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');echo json_encode($v,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);exit;}
