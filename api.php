<?php
declare(strict_types=1);
require __DIR__.'/common.php';
try{
$d=db();$action=$_GET['action']??'snapshot';$days=(int)($_GET['days']??1);if(!in_array($days,[1,7,30,90,365],true))$days=1;
$selected=(string)($_GET['plant']??'all');
$plants=q($d,'SELECT * FROM plants ORDER BY portfolio DESC,name');$portfolio=array_values(array_filter($plants,fn($p)=>$p['portfolio']));
$latest=first($d,'SELECT MAX(ts) AS ts FROM scada')['ts']??null;$age=age($latest);
$live=[];if($latest)foreach(q($d,'SELECT duid,mw FROM scada WHERE ts=?',[$latest]) as $r)$live[$r['duid']]=(float)$r['mw'];
$prices=[];foreach(REGIONS as $reg)$prices[$reg]=first($d,'SELECT ts,rrp,demand FROM market WHERE region=? AND rrp IS NOT NULL ORDER BY ts DESC LIMIT 1',[$reg]);
$weather=[];$weatherSeries=[];foreach($portfolio as $p){$id=$p['duid'];$issued=first($d,'SELECT MAX(issued) AS t FROM weather WHERE duid=?',[$id])['t']??null;if($issued){$w=q($d,'SELECT valid,cloud,temp,wind,humidity,rain FROM weather WHERE duid=? AND issued=? AND valid>=? ORDER BY valid LIMIT 48',[$id,$issued,gmdate('Y-m-d H:00:00')]);$weather[$id]=$w[0]??[];$weather[$id]['issued']=$issued;$weatherSeries[$id]=$w;}}
$rows=[];$sum=0;$count=0;foreach($portfolio as $p){$id=$p['duid'];$p['mw']=$live[$id]??null;if($p['mw']!==null){$sum+=$p['mw'];$count++;}$p['weather']=$weather[$id]??null;$p['dispatch']=first($d,'SELECT ts,target,availability,cap FROM dispatch WHERE duid=? ORDER BY ts DESC LIMIT 1',[$id]);$rows[]=$p;}
$summary=['status'=>$latest===null?'no_data':($age===null||$age>15?'stale':($count===count($portfolio)?'live':'partial')),'timestamp_aest'=>$latest,'age_min'=>$age,'portfolio_mw'=>$count?$sum:null,'coverage'=>$count,'total_plants'=>count($portfolio),'capacity_mw'=>array_sum(array_column($portfolio,'capacity')),'prices'=>$prices,'plants'=>$rows];
if($action==='display')jsonout($summary);
if($selected!=='all'&&!in_array($selected,array_column($portfolio,'duid'),true))$selected='all';
$targets=$selected==='all'?$portfolio:array_values(array_filter($portfolio,fn($p)=>$p['duid']===$selected));
$peers=[];foreach($plants as $p){if($p['portfolio'])continue;$distances=array_map(fn($a)=>dist($a['lat'],$a['lon'],$p['lat'],$p['lon']),$targets);$idx=array_search(min($distances),$distances,true);$p['distance_km']=round(min($distances),1);$p['nearest']=$targets[$idx]['name'];$p['mw']=$live[$p['duid']]??null;$peers[]=$p;}usort($peers,fn($a,$b)=>$a['distance_km']<=>$b['distance_km']);
$cut=gmdate('Y-m-d H:i:s',time()+36000-$days*86400);$where=$selected==='all'?'p.portfolio=1':'p.duid=?';$args=$selected==='all'?[$cut]:[$cut,$selected];
$stats=q($d,'SELECT p.duid,p.name,p.capacity,COUNT(s.ts) AS intervals, SUM(s.mw)/12.0 AS mwh, SUM(CASE WHEN m.rrp IS NOT NULL THEN s.mw*m.rrp/12.0 ELSE NULL END) AS spot, SUM(CASE WHEN m.rrp<0 AND s.mw>0 THEN -s.mw*m.rrp/12.0 ELSE 0 END) AS negative, SUM(CASE WHEN m.rrp IS NOT NULL THEN 1 ELSE 0 END) AS priced FROM scada s JOIN plants p ON p.duid=s.duid LEFT JOIN market m ON m.region=p.region AND m.ts=s.ts WHERE s.ts>=? AND '.$where.' GROUP BY p.duid',$args);
$bucket=$days===1?'substr(s.ts,1,16)':($days<=7?'substr(s.ts,1,13)':'substr(s.ts,1,10)');
$history=q($d,'SELECT '.$bucket.' AS ts,p.name,p.duid,AVG(s.mw) AS mw,SUM(s.mw)/12.0 AS mwh,COUNT(*) AS intervals FROM scada s JOIN plants p ON p.duid=s.duid WHERE s.ts>=? AND '.$where.' GROUP BY ts,p.duid ORDER BY ts',$args);
$market=q($d,'SELECT region,ts,rrp,demand FROM market WHERE region IN ("NSW1","QLD1") AND ts>=? AND rrp IS NOT NULL ORDER BY ts',[$cut]);if($days>7)$market=q($d,'SELECT region,substr(ts,1,10) AS ts,AVG(rrp) AS rrp,AVG(demand) AS demand FROM market WHERE region IN ("NSW1","QLD1") AND ts>=? AND rrp IS NOT NULL GROUP BY region,substr(ts,1,10) ORDER BY ts',[$cut]);
$forecast=[];foreach(['NSW1','QLD1'] as $reg){$run=first($d,'SELECT MAX(run) AS r FROM forecasts WHERE region=?',[$reg])['r']??null;if($run)$forecast[$reg]=q($d,'SELECT run,ts,rrp FROM forecasts WHERE region=? AND run=? ORDER BY ts',[$reg,$run]);}
$bp=$selected==='all'?[]:[$selected];$bids=q($d,'SELECT b.duid,p.name,b.market_day,b.offer_ts,b.period_from,b.period_to,b.kind,b.prices,b.volumes,b.maxavail,b.reason FROM bids b JOIN plants p ON p.duid=b.duid WHERE '.($selected==='all'?'p.portfolio=1':'p.duid=?').' ORDER BY b.offer_ts DESC,b.kind,b.period_from LIMIT 100',$bp);
$coverage=q($d,'SELECT source,COUNT(*) AS files,SUM(rows) AS rows,MAX(at) AS last_import FROM imports GROUP BY source');
jsonout($summary+['selected'=>$selected,'days'=>$days,'peers'=>array_slice($peers,0,10),'catalog_count'=>count($plants),'stats'=>$stats,'history'=>$history,'market'=>$market,'forecast'=>$forecast,'weather_forecast'=>$weatherSeries,'bids'=>$bids,'sources'=>q($d,'SELECT * FROM status ORDER BY source'),'imports'=>$coverage,'asof_utc'=>utc()]);
}catch(Throwable $e){error_log('Solar monitor: '.$e->getMessage());http_response_code(503);jsonout(['status'=>'error','message'=>'Database unavailable; check PHP SQLite and server logs.']);}
