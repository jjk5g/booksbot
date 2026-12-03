
(function(){
'use strict';
const has=x=>x!==null&&x!==undefined&&x!==''&&Number.isFinite(Number(x)),num=x=>has(x)?Number(x):null,fmt=(x,k=0)=>has(x)?Number(x).toLocaleString('en-AU',{minimumFractionDigits:k,maximumFractionDigits:k}):'—',esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),utc=x=>x?Date.parse(String(x).replace(' ','T')+(String(x).endsWith('Z')||/[+-]\d\d:\d\d$/.test(x)?'':'Z')):NaN,clock=new Intl.DateTimeFormat('en-GB',{timeZone:'Australia/Brisbane',hour:'2-digit',minute:'2-digit',hour12:false}),day=new Intl.DateTimeFormat('en-AU',{timeZone:'Australia/Brisbane',day:'2-digit',month:'short'}),hh=t=>Number.isFinite(t)?clock.format(new Date(t)):'—',clamp=(v,a,b)=>Math.max(a,Math.min(b,v)),TH=65;
function range(a,b){if(!Number.isFinite(a)||!Number.isFinite(b))return '—';return (day.format(new Date(a))===day.format(new Date(b))?hh(a)+'–'+hh(b):hh(a)+'–'+day.format(new Date(b))+' '+hh(b))+' AEST'}
function rowsFor(data,p,now){const issued=utc(p.weather?.issued);if(!Number.isFinite(issued)||issued>now+300000||now-issued>12*3600000)return [];return (data?.weather_forecast?.[p.duid]||[]).map(r=>({x:utc(r.valid),v:num(r.cloud)})).filter(r=>Number.isFinite(r.x)&&r.v!==null&&r.v>=0&&r.v<=100).sort((a,b)=>a.x-b.x)}
function model(rows,now){
 let prior=null,next=null;for(const r of rows){if(r.x<=now)prior=r;else if(!next)next=r}
 const exact=prior&&prior.x===now?prior.v:null;
 const cur=exact!==null?exact:(prior&&next&&next.x-prior.x<=3601000?prior.v+(next.v-prior.v)*(now-prior.x)/(next.x-prior.x):null);
 const ret={current:cur,next:next?.v??null,window:null,state:'unavailable',label:'No forecast',detail:'No fresh, bracketing hourly forecast'};
 if(cur===null)return ret;
 if(cur>=TH)return {...ret,state:'cloudy',label:'MODEL CLOUDY',detail:'Model currently estimates ≥'+TH+'% cloud cover (not a ground observation)'};
 let prev={x:now,v:cur},continuous=true;const end=now+6*3600000;
 for(const r of rows){if(r.x<=now)continue;if(r.x-prev.x>3601000){continuous=false;break}
  if(r.v>=TH){const lo=Math.max(now,prior&&prev.x===now?prior.x:prev.x),hi=r.x;if(lo>end||hi>end+3600000)break;return {...ret,state:'incoming',window:[lo,hi],label:'MODEL '+hh(lo)+'–'+hh(hi),detail:'First hourly bracket reaching ≥'+TH+'% cloud cover · '+range(lo,hi)};}
  prev=r;if(r.x>=end)break;
 }
 return {...ret,state:'below',label:continuous&&prev.x>=end?'NO ≥65% / 6H':'BELOW 65% / '+Math.max(0,Math.floor((prev.x-now)/60000))+'M',detail:'No ≥65% forecast in available continuous horizon; not a clear-sky guarantee'};
}
function irFor(m,p,now){const t=m?.observed_slot*1000,r=m?.sites?.[p.duid];if(!m||!r||!Number.isFinite(t)||now-t>45*60000||t>now+120000)return {state:'unavailable',label:'IR unavailable',detail:m?.reason||'Awaiting recent coherent images',speed:null};
 if(r.state==='crossing'){const lo=utc(r.window_start_utc),hi=utc(r.window_end_utc);if(Number.isFinite(hi)&&hi>=now&&Number.isFinite(lo))return {...r,window:[lo,hi],label:'IR '+hh(lo)+'–'+hh(hi),detail:'Experimental bright-feature window · '+range(lo,hi)};}
 const labels={bright_at_observation:'IR bright at image',no_crossing_detected:'IR no crossing found',motion_only:'IR motion only',low_confidence:'IR low confidence',past_window:'IR window passed',crossing:'IR window passed'};
 return {...r,label:labels[r.state]||'IR unavailable',detail:r.reason||'No reliable crossing window'};
}
const color=s=>({cloudy:'#a8c9ff',incoming:'#ffcf87',below:'#71e9bc',unavailable:'#a0b1bf'})[s]||'#a0b1bf';
function geometry(w,h){const ideal=w*35/45,mh=h>=ideal&&h-ideal<=Math.max(50,ideal*.09)?ideal:h;return {w,h,mh};}
function metrics(data,manifest,now){return (data?.map?.plants||data?.plants||[]).filter(p=>Number(p.portfolio)===1).sort((a,b)=>a.name.localeCompare(b.name)).map((p,i)=>({p,i:i+1,model:model(rowsFor(data,p,now),now),ir:irFor(manifest?.motion,p,now)}));}
function overlay(canvas,frame,items,manifest,now){
 if(!canvas||!frame||!items.length)return;const img=canvas.querySelector('img');if(!img)return;
 const w=Number(frame.width)||img.naturalWidth,h=Number(frame.height)||img.naturalHeight;if(!(w>0&&h>0))return;const g=geometry(w,h);
 let svg=canvas.querySelector('.cloud-site-overlay');if(!svg){svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('class','cloud-site-overlay');svg.setAttribute('aria-label','Approximate solar farm positions and current forecast windows');canvas.append(svg)}
 svg.setAttribute('viewBox','0 0 '+w+' '+h);svg.setAttribute('preserveAspectRatio','xMidYMid meet');const scale=w/900,fs=Math.max(10,14*scale),boxw=206*scale,boxh=36*scale,gap=5*scale,xLabel=w*.49-boxw/2;
 const pts=items.map(a=>({...a,x:(Number(a.p.lon)-110)/45*w,y:(-10-Number(a.p.lat))/35*g.mh})).sort((a,b)=>a.y-b.y);let yy=-Infinity;for(const a of pts){a.ly=Math.max(a.y-boxh/2,yy+gap);yy=a.ly+boxh;}const overflow=Math.max(0,yy-(g.mh-12*scale));if(overflow)for(const a of pts)a.ly-=overflow;
 let html='<defs><marker id="irArrow" markerWidth="7" markerHeight="7" refX="6" refY="3.5" orient="auto"><path d="M0 0L7 3.5L0 7Z" fill="#ffcb77"/></marker></defs>';
 const latest=manifest?.latest_slot_utc&&Date.parse(manifest.latest_slot_utc)===Date.parse(frame.slot_utc);
 for(const a of pts){const c=color(a.model.state),short=a.model.state==='incoming'?'Model '+hh(a.model.window[0])+'–'+hh(a.model.window[1]):a.model.state==='cloudy'?'Model ≥65% now':a.model.state==='below'?'Model below threshold':'Forecast unavailable',ir=a.ir;
  if(latest&&has(ir.dx_10m)&&has(ir.dy_10m)&&ir.state!=='unavailable'){const dx=Number(ir.dx_10m)*3,dy=Number(ir.dy_10m)*3;html+='<path d="M'+(a.x-dx)+' '+(a.y-dy)+'L'+a.x+' '+a.y+'" stroke="#ffcb77" stroke-width="'+(2.2*scale)+'" marker-end="url(#irArrow)" fill="none" opacity=".9"/>'}
  html+='<g><title>'+esc(a.p.name+' | '+a.model.detail+' | '+ir.detail)+'</title><path d="M'+(xLabel+boxw)+' '+(a.ly+boxh/2)+'L'+(a.x-8*scale)+' '+a.y+'" fill="none" stroke="'+c+'" stroke-width="'+(1.5*scale)+'" opacity=".95"/><circle cx="'+a.x+'" cy="'+a.y+'" r="'+(7.2*scale)+'" fill="#071724" stroke="'+c+'" stroke-width="'+(2.4*scale)+'"/><circle cx="'+a.x+'" cy="'+a.y+'" r="'+(3.3*scale)+'" fill="'+c+'"/><rect x="'+xLabel+'" y="'+a.ly+'" width="'+boxw+'" height="'+boxh+'" rx="'+(5*scale)+'" fill="#071724" fill-opacity=".90" stroke="'+c+'" stroke-opacity=".75"/><text x="'+(xLabel+8*scale)+'" y="'+(a.ly+fs+1*scale)+'" font-family="system-ui,sans-serif" font-weight="700" font-size="'+fs+'" fill="#f0f9ff">'+esc(a.p.name)+'</text><text x="'+(xLabel+8*scale)+'" y="'+(a.ly+boxh-5*scale)+'" font-family="system-ui,sans-serif" font-weight="600" font-size="'+(fs*.79)+'" fill="'+c+'">'+esc(short)+'</text></g>';
 }
 const label='Approx. positions · '+(latest?'latest frame · IR vectors if coherent':'historical frame · current model labels')+' · AEST';
 html+='<rect x="'+(9*scale)+'" y="'+(8*scale)+'" width="'+(Math.min(590*scale,w-18*scale))+'" height="'+(23*scale)+'" rx="'+(5*scale)+'" fill="#071724" fill-opacity=".88"/><text x="'+(17*scale)+'" y="'+(24*scale)+'" font-family="system-ui,sans-serif" font-size="'+(11*scale)+'" fill="#e8f3f8">'+esc(label)+'</text>';
 svg.innerHTML=html;
}
function render(data,manifest,frame,mode){const target=document.getElementById('skySites');if(!target||!data)return;const now=Date.now(),items=metrics(data,manifest,now),canvas=document.getElementById('skyCanvas');
 if(mode==='observed'&&frame)overlay(canvas,frame,items,manifest,now);
 const rows=[...items].sort((a,b)=>{const key=x=>x.model.state==='cloudy'?0:x.model.state==='incoming'?x.model.window[0]:x.model.state==='below'?Infinity:Infinity;return key(a)-key(b)||a.p.name.localeCompare(b.p.name)});
 target.innerHTML='<div class="arrival-title"><b>Estimated cloud arrival</b><small>Model ≥65% · hourly windows · AEST</small></div><div class="arrival-list">'+rows.map(a=>{const m=a.model,r=a.ir,latest=manifest?.latest_slot_utc?Date.parse(manifest.latest_slot_utc):NaN,mins=m.window?Math.max(0,Math.ceil((m.window[1]-now)/60000)):null,modelText=m.state==='incoming'?range(m.window[0],m.window[1]):m.state==='cloudy'?'Cloudy now (model)':m.state==='below'?m.label:'Forecast unavailable',irText=r.window?range(r.window[0],r.window[1]):r.label;return '<article class="arrival-row" title="'+esc(m.detail+' | '+r.detail)+'"><div class="arrival-site"><i style="background:'+color(m.state)+'"></i><b>'+esc(a.p.name)+'</b><span>'+fmt(a.p.mw,1)+' MW</span></div><div class="arrival-est"><span>Model '+fmt(m.current)+'% now</span><strong style="color:'+color(m.state)+'">'+esc(modelText)+'</strong></div><div class="arrival-est arrival-ir"><span>IR '+(has(r.speed_kmh)?fmt(r.speed_kmh)+' km/h':'motion')+'</span><span>'+esc(irText)+'</span></div></article>'}).join('')+'</div><div class="arrival-help">Model = hourly forecast, not observed cloud. IR = experimental bright-feature tracking from three images; withheld when motion is ambiguous. Low clouds may be invisible in infrared. No shadow or power-loss guarantee.</div>';
 const note=document.getElementById('skyNote');if(note)note.textContent='All site estimates are referenced to the current time (AEST), not the historical frame playing. Nominal satellite geolocation is approximate. IR vectors appear only on the latest frame when two image pairs agree.';
}
window.renderCloudArrival=render;
// Testable pure model logic, no network side effects.
window.cloudArrivalModel=model;
})();
