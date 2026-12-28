(function(){
'use strict';
var cfg=window.LaityOnlineConfig||{};if(!cfg.url)return;
var known={},pending={},timer=null;
function post(op,extra){
 var body=new URLSearchParams();body.set('op',op);body.set('csrf_token',cfg.csrf||'');
 if(extra)Object.keys(extra).forEach(function(k){body.set(k,extra[k]);});
 return fetch(cfg.url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:body.toString()}).then(function(r){return r.json();});
}
// 绿点只在帖子列表行内显示（排行榜的同名行不算）；其他头像处一律不补点
function inThreadList(el){
 var item=el.closest('.thread-list-item[data-tid]');
 return !!item&&!item.closest('#rank-content');
}
function apply(uid,on){
 document.querySelectorAll('.laity-online-dot[data-laity-online-uid="'+uid+'"]').forEach(function(d){d.hidden=!on||!inThreadList(d);});
}
// 清掉旧版/缓存残留在列表外的绿点
function purgeStray(){
 document.querySelectorAll('.laity-online-dot[data-laity-online-uid]').forEach(function(d){
  if(!inThreadList(d))d.remove();
 });
}
function uidFromHref(a){if(!a)return 0;var h=a.getAttribute('href')||'';var m=h.match(/user[-/](\d+)(?:\.html?)?(?:[/?#&]|$)/)||h.match(/[?&]uid=(\d+)/);return m?parseInt(m[1],10):0;}
// 只给帖子列表作者头像补点：能从链接/祖先 data-uid 识别 uid 的 img
function decorateGeneric(scope){
 (scope||document).querySelectorAll('.thread-list-item[data-tid] img[class*="avatar-"],.thread-list-item[data-tid] img.rounded-circle').forEach(function(img){
  if(!inThreadList(img))return;
  if(img.dataset.laityOnlineDone)return;
  var host=img.closest('.avatar-wrap');if(host&&host.querySelector('.laity-online-dot')){img.dataset.laityOnlineDone='1';return;}
  var uid=0;var a=img.closest('a');uid=uidFromHref(a);
  if(!uid){var anc=img.closest('[data-uid]');if(anc)uid=parseInt(anc.getAttribute('data-uid'),10)||0;}
  if(!uid)return;
  img.dataset.laityOnlineDone='1';
  var wrap=document.createElement('span');wrap.className='laity-online-wrap';
  img.parentNode.insertBefore(wrap,img);wrap.appendChild(img);
  var dot=document.createElement('span');dot.className='laity-online-dot';dot.setAttribute('data-laity-online-uid',String(uid));dot.hidden=true;dot.setAttribute('aria-hidden','true');
  wrap.appendChild(dot);
 });
}
function scan(){
 purgeStray();
 decorateGeneric(document);
 var need=[];
 document.querySelectorAll('.thread-list-item[data-tid] .laity-online-dot[data-laity-online-uid]').forEach(function(d){
  if(!inThreadList(d))return;
  var uid=d.getAttribute('data-laity-online-uid');
  if(uid in known){d.hidden=!known[uid];}
  else if(!pending[uid]){pending[uid]=1;need.push(uid);}
 });
 if(!need.length)return;
 // 一页 uid 一次批量请求（上限200与服务端一致，超出分批）
 for(var i=0;i<need.length;i+=200){
  (function(batch){
   post('status',{uids:batch.join(',')}).then(function(j){
    var map=(j&&j.map)||{};
    batch.forEach(function(uid){known[uid]=!!map[uid];delete pending[uid];apply(uid,known[uid]);});
   }).catch(function(){batch.forEach(function(uid){delete pending[uid];});});
  })(need.slice(i,i+200));
 }
}
function schedule(){clearTimeout(timer);timer=setTimeout(scan,120);}
if(window.MutationObserver){new MutationObserver(function(muts){
 for(var i=0;i<muts.length;i++){if(muts[i].addedNodes.length){schedule();break;}}
}).observe(document.documentElement,{childList:true,subtree:true});}
// 动态内容（htmx 局部替换）补点 + 状态定期刷新（绿点会随离线熄灭）
document.addEventListener('htmx:afterSwap',schedule);
setInterval(function(){known={};scan();},60000);
// 心跳：登录用户每60秒一次，服务端再节流；页面隐藏暂停，回来立即补
function heartbeat(){if(cfg.uid>0&&!document.hidden)post('heartbeat').catch(function(){});}
heartbeat();setInterval(heartbeat,60000);
document.addEventListener('visibilitychange',function(){if(!document.hidden){heartbeat();known={};scan();}});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',scan);else scan();
})();
