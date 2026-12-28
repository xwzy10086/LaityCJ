(function(){
'use strict';
if(window.__wikiVipInit)return;
window.__wikiVipInit=true;
var L=window.WikiVipLang||{};
function msg(form,text,ok){
  var m=form.querySelector('[data-wv-msg]');
  if(!m)return;
  m.hidden=false;m.className='wv-msg '+(ok?'ok':'err');m.textContent=text;
}
function postForm(form,done){
  var fd=new FormData(form);
  fetch(form.getAttribute('action'),{method:'POST',body:fd,credentials:'same-origin',
    headers:{'X-Requested-With':'XMLHttpRequest'}})
  .then(function(r){return r.json();})
  .then(function(j){done(parseInt(j.code,10)===0,j.message||'');})
  .catch(function(){done(false,L.wiki_vip_net_fail||'Network error');});
}
/* ---------- 购买页 ---------- */
function fmtDate(ts){
  var d=new Date(ts*1000);
  function p(n){return (n<10?'0':'')+n;}
  return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate());
}
function updateTotal(form){
  var sel=form.querySelector('input[name="buy_type"]:checked');
  var num=form.querySelector('[data-wv-num]');
  var total=form.querySelector('[data-wv-total]');
  if(!sel||!total)return;
  var n=Math.max(1,Math.min(99,parseInt(num&&num.value,10)||1));
  if(num&&parseInt(num.value,10)!==n)num.value=n;
  var fee=parseInt(sel.getAttribute('data-fee'),10)*n;
  var days=parseInt(sel.getAttribute('data-days'),10)*n;
  var gift=(parseInt(sel.getAttribute('data-gift'),10)||0)*n;
  var grow=parseInt(sel.getAttribute('data-grow'),10)*n;
  var cur=form.getAttribute('data-wv-currency')||'';
  total.textContent=fee+' '+cur;
  var summary=form.querySelector('[data-wv-summary]');
  if(summary){
    var now=Math.floor(Date.now()/1000);
    var curEnd=parseInt(form.getAttribute('data-wv-current-end'),10)||0;
    var end=Math.max(curEnd,now)+days*86400;
    summary.textContent=days+' '+(L.wiki_vip_days||'days')+
      (gift>0?' ('+((L.wiki_vip_incl_gift||'incl. {n} bonus').replace('{n}',gift))+')':'')+' · +'+grow+' '+
      (L.wiki_vip_grow_unit||'')+' · '+(L.wiki_vip_expire_preview||'')+' '+fmtDate(end);
  }
  var balance=parseInt(form.getAttribute('data-wv-balance'),10);
  var btn=form.querySelector('[data-wv-submit]');
  var label=form.querySelector('[data-wv-submit-label]');
  if(btn&&!isNaN(balance)){
    var poor=fee>balance;
    btn.disabled=poor;
    if(label){
      if(!label.getAttribute('data-orig'))label.setAttribute('data-orig',label.textContent);
      label.textContent=poor?(L.wiki_vip_no_balance||'Insufficient balance')
        :label.getAttribute('data-orig');
    }
  }
}
function buyChanged(e){
  var form=e.target.closest&&e.target.closest('[data-wv-buy]');
  if(!form)return;
  var idem=form.querySelector('[data-wv-idem]');
  if(idem)idem.value='';
  updateTotal(form);
}
document.addEventListener('change',buyChanged);
document.addEventListener('input',buyChanged);
/* ---------- 帖子列表会员图标（名字后，认证图标之后） ---------- */
function placeListBadges(){
  var tpls=document.querySelectorAll('template[data-wv-icon-for]');
  for(var i=0;i<tpls.length;i++){
    var uid=tpls[i].getAttribute('data-wv-icon-for');
    var names=document.querySelectorAll('.thread-list-meta .username[uid="'+uid+'"]');
    for(var j=0;j<names.length;j++){
      if(names[j].querySelector('.wv-badge'))continue;
      names[j].appendChild(document.importNode(tpls[i].content,true));
    }
  }
}
placeListBadges();
document.addEventListener('htmx:after:swap',placeListBadges);
window.addEventListener('popstate',function(){setTimeout(placeListBadges,50);});
/* ---------- 排行榜进出特效（重启动画类；只动 transform/opacity） ---------- */
function wvRestartAnim(el){
  if(!el)return;
  el.classList.remove('wv-anim-in');
  void el.offsetWidth;
  el.classList.add('wv-anim-in');
}
/* ---------- 点击委托 ---------- */
document.addEventListener('click',function(e){
  var t=e.target;
  var rankOpen=t.closest&&t.closest('[data-wv-rank-open]');
  var rankBack=t.closest&&t.closest('[data-wv-rank-back]');
  if(rankOpen||rankBack){
    var page=t.closest('[data-wv-container]');
    var home=page&&page.querySelector('[data-wv-home-view]');
    var rank=page&&page.querySelector('[data-wv-rank-view]');
    if(home&&rank){
      // 切换视图保持滚动位置：分别记住两个视图的 scrollY 并原样恢复，
      // 不用 scrollIntoView（每次都会把页面往下带一点、进出累积下移）
      var y=window.scrollY||window.pageYOffset||0;
      if(rankOpen){page.__wvHomeY=y;}
      else{page.__wvRankY=y;}
      var target=rankOpen?(page.__wvRankY||0):(page.__wvHomeY||0);
      // 首次进入排行榜时停在当前滚动位置，不跳动
      if(rankOpen&&page.__wvRankY===undefined)target=y;
      home.hidden=!!rankOpen;
      rank.hidden=!rankOpen;
      if(rankOpen){
        wvRestartAnim(rank);
        var activePanel=rank.querySelector('[data-wv-rank-panel]:not([hidden])');
        wvRestartAnim(activePanel);
      }else{
        wvRestartAnim(home);
      }
      var restore=function(){window.scrollTo(0,target);};
      restore();
      if(window.requestAnimationFrame)requestAnimationFrame(restore);
      var focusBtn=rankOpen?rank.querySelector('[data-wv-rank-back]')
        :home.querySelector('[data-wv-rank-open]');
      if(focusBtn&&focusBtn.focus){
        try{focusBtn.focus({preventScroll:true});}catch(err){focusBtn.focus();}
        restore();
      }
    }
    return;
  }
  var rankTab=t.closest&&t.closest('[data-wv-rank-tab]');
  if(rankTab){
    var rankCard=rankTab.closest('.wv-rank-card');
    if(rankCard){
      var key=rankTab.getAttribute('data-wv-rank-tab');
      rankCard.querySelectorAll('[data-wv-rank-tab]').forEach(function(tab){
        var on=tab===rankTab;
        tab.classList.toggle('active',on);
        tab.setAttribute('aria-selected',on?'true':'false');
      });
      rankCard.querySelectorAll('[data-wv-rank-panel]').forEach(function(panel){
        var show=panel.getAttribute('data-wv-rank-panel')===key;
        panel.hidden=!show;
        if(show)wvRestartAnim(panel);
      });
    }
    return;
  }
  var setTab=t.closest&&t.closest('[data-wv-subtab]');
  if(setTab){
    var setForm=setTab.closest('form');
    if(setForm){
      var setKey=setTab.getAttribute('data-wv-subtab');
      setForm.querySelectorAll('[data-wv-subtab]').forEach(function(tab){
        var on=tab===setTab;
        tab.classList.toggle('active',on);
        tab.setAttribute('aria-selected',on?'true':'false');
      });
      setForm.querySelectorAll('[data-wv-set-pane]').forEach(function(pane){
        pane.hidden=pane.getAttribute('data-wv-set-pane')!==setKey;
      });
    }
    return;
  }
  var step=t.closest&&t.closest('[data-wv-step]');
  if(step){
    var form=step.closest('[data-wv-buy]');
    var num=form&&form.querySelector('[data-wv-num]');
    if(num){
      num.value=Math.max(1,Math.min(99,(parseInt(num.value,10)||1)+
        parseInt(step.getAttribute('data-wv-step'),10)));
      var idem=form.querySelector('[data-wv-idem]');
      if(idem)idem.value='';
      updateTotal(form);
    }
    return;
  }
  var quick=t.closest&&t.closest('[data-wv-quick]');
  if(quick){
    var qform=quick.closest('form');
    var grant=qform&&qform.querySelector('[data-wv-grant]');
    if(grant)grant.value=quick.getAttribute('data-wv-quick');
    return;
  }
  var editBtn=t.closest&&t.closest('[data-wv-edit]');
  if(editBtn){
    var row=editBtn.closest('.wv-user-row');
    if(row){
      var forms=row.querySelectorAll('.wv-edit-form,.wv-cancel-form');
      for(var i=0;i<forms.length;i++)forms[i].hidden=!forms[i].hidden;
    }
    return;
  }
  var cancelBtn=t.closest&&t.closest('[data-wv-edit-cancel]');
  if(cancelBtn){
    var crow=cancelBtn.closest('.wv-user-row');
    if(crow){
      var cforms=crow.querySelectorAll('.wv-edit-form,.wv-cancel-form');
      for(var k=0;k<cforms.length;k++)cforms[k].hidden=true;
    }
    return;
  }
  if(e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button>0)return;
  var a=t.closest&&t.closest('[data-wv-nav],[data-wv-pager] a');
  if(!a||!document.querySelector('[data-wv-admin]'))return;
  e.preventDefault();
  loadAdmin(new URL(a.getAttribute('href'),window.location.href).toString(),true,null);
});

/* ---------- 自有确认弹窗（开通/续费，不用原生 confirm） ---------- */
function el(tag,cls,text){
  var n=document.createElement(tag);
  if(cls)n.className=cls;
  if(text!==undefined)n.textContent=text;
  return n;
}
function openBuyConfirm(form){
  if(document.querySelector('.wv-modal-overlay'))return;
  var sel=form.querySelector('input[name="buy_type"]:checked');
  if(!sel)return;
  var num=form.querySelector('[data-wv-num]');
  var n=Math.max(1,Math.min(99,parseInt(num&&num.value,10)||1));
  var fee=parseInt(sel.getAttribute('data-fee'),10)*n;
  var days=parseInt(sel.getAttribute('data-days'),10)*n;
  var gift=(parseInt(sel.getAttribute('data-gift'),10)||0)*n;
  var cur=form.getAttribute('data-wv-currency')||'';
  var balance=parseInt(form.getAttribute('data-wv-balance'),10)||0;
  var now=Math.floor(Date.now()/1000);
  var curEnd=parseInt(form.getAttribute('data-wv-current-end'),10)||0;
  var end=Math.max(curEnd,now)+days*86400;
  var isVip=form.getAttribute('data-wv-is-vip')==='1';
  var title=isVip?(L.wiki_vip_confirm_renew||'Confirm renewal'):(L.wiki_vip_confirm_open||'Confirm activation');
  var pkgName=(sel.getAttribute('data-name')||'')+(n>1?' ×'+n:'');
  var daysText=days+' '+(L.wiki_vip_days||'days')+
    (gift>0?' ('+((L.wiki_vip_incl_gift||'incl. {n} bonus').replace('{n}',gift))+')':'');
  var overlay=el('div','wv-modal-overlay');
  var box=el('div','wv-modal');
  box.setAttribute('role','dialog');box.setAttribute('aria-modal','true');box.setAttribute('aria-label',title);
  var head=el('div','wv-modal-head');
  var icon=el('span','wv-modal-icon');icon.appendChild(el('i','ti ti-crown'));
  head.appendChild(icon);head.appendChild(el('strong','wv-modal-title',title));
  box.appendChild(head);
  var rows=[
    [L.wiki_vip_pkg_label||'Package',pkgName],
    [L.wiki_vip_days_label||'Days credited',daysText],
    [L.wiki_vip_pay||'Pay',fee+' '+cur],
    [L.wiki_vip_balance||'Balance',balance+' '+cur],
    [L.wiki_vip_expire_preview||'Expires',fmtDate(end)]
  ];
  var list=el('div','wv-modal-rows');
  rows.forEach(function(r,i){
    var row=el('div','wv-modal-row'+(i===2?' is-pay':''));
    row.appendChild(el('span','wv-modal-k',r[0]));
    row.appendChild(el('strong','wv-modal-v',r[1]));
    list.appendChild(row);
  });
  box.appendChild(list);
  var m=el('div','wv-msg');m.hidden=true;box.appendChild(m);
  var actions=el('div','wv-modal-actions');
  var cancel=el('button','btn btn-outline-secondary wv-modal-cancel',L.wiki_vip_btn_cancel||'Cancel');
  cancel.type='button';
  var ok=el('button','btn btn-primary wv-modal-ok',title);
  ok.type='button';
  actions.appendChild(cancel);actions.appendChild(ok);
  box.appendChild(actions);
  overlay.appendChild(box);
  document.body.appendChild(overlay);
  document.body.classList.add('wv-modal-open');
  var busy=false;
  function close(){
    if(busy)return;
    overlay.remove();
    document.body.classList.remove('wv-modal-open');
    document.removeEventListener('keydown',onKey,true);
  }
  function onKey(e){if(e.key==='Escape')close();}
  document.addEventListener('keydown',onKey,true);
  cancel.addEventListener('click',close);
  overlay.addEventListener('click',function(e){if(e.target===overlay)close();});
  ok.addEventListener('click',function(){
    if(busy)return;
    busy=true;
    cancel.disabled=true;ok.disabled=true;
    ok.textContent=L.wiki_vip_buying||'Processing…';
    m.hidden=true;
    var idem=form.querySelector('[data-wv-idem]');
    if(idem&&!idem.value)idem.value='wv-'+Date.now()+'-'+Math.random().toString(36).slice(2,10);
    var btn=form.querySelector('[data-wv-submit]');
    if(btn)btn.disabled=true;
    postForm(form,function(success,text){
      m.hidden=false;
      m.className='wv-msg '+(success?'ok':'err');
      m.textContent=text;
      msg(form,text,success);
      if(success){
        ok.textContent=title;
        setTimeout(function(){window.location.reload();},900);
      }else{
        busy=false;
        cancel.disabled=false;ok.disabled=false;
        ok.textContent=title;
        updateTotal(form);
      }
    });
  });
  ok.focus();
}
/* ---------- 通用自有确认弹窗（取消会员等，不用原生 confirm） ---------- */
function openSimpleConfirm(text,okLabel,onOk){
  if(document.querySelector('.wv-modal-overlay'))return;
  var overlay=el('div','wv-modal-overlay');
  var box=el('div','wv-modal');
  box.setAttribute('role','dialog');box.setAttribute('aria-modal','true');
  var head=el('div','wv-modal-head');
  var icon=el('span','wv-modal-icon');icon.appendChild(el('i','ti ti-crown'));
  head.appendChild(icon);head.appendChild(el('strong','wv-modal-title',text));
  box.appendChild(head);
  var actions=el('div','wv-modal-actions');
  var cancel=el('button','btn btn-outline-secondary wv-modal-cancel',L.wiki_vip_btn_cancel||'Cancel');
  cancel.type='button';
  var ok=el('button','btn btn-primary wv-modal-ok',okLabel);
  ok.type='button';
  actions.appendChild(cancel);actions.appendChild(ok);
  box.appendChild(actions);
  overlay.appendChild(box);
  document.body.appendChild(overlay);
  document.body.classList.add('wv-modal-open');
  function close(){
    overlay.remove();
    document.body.classList.remove('wv-modal-open');
    document.removeEventListener('keydown',onKey,true);
  }
  function onKey(e){if(e.key==='Escape')close();}
  document.addEventListener('keydown',onKey,true);
  cancel.addEventListener('click',close);
  overlay.addEventListener('click',function(e){if(e.target===overlay)close();});
  ok.addEventListener('click',function(){close();onOk();});
  ok.focus();
}
/* ---------- 表单提交 ---------- */
document.addEventListener('submit',function(e){
  var form=e.target;
  if(form.hasAttribute('data-wv-buy')){
    e.preventDefault();
    openBuyConfirm(form);
  }else if(form.hasAttribute('data-wv-search')){
    e.preventDefault();
    searchAdmin(form);
  }else if(form.hasAttribute('data-wv-form')){
    e.preventDefault();
    if(form.hasAttribute('data-wv-confirm-cancel')&&!form.__wvConfirmed){
      openSimpleConfirm(L.wiki_vip_cancel_confirm||'Cancel VIP?',
        L.wiki_vip_cancel_vip||'Cancel VIP',function(){
          form.__wvConfirmed=true;
          form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
        });
      return;
    }
    var btn2=form.querySelector('button[type="submit"]');
    if(btn2&&btn2.disabled)return;
    if(btn2)btn2.disabled=true;
    postForm(form,function(ok,text){
      if(btn2)btn2.disabled=false;
      msg(form,text,ok);
      if(ok&&document.querySelector('[data-wv-admin]')){
        setTimeout(function(){loadAdmin(window.location.href,false,null);},700);
      }
    });
  }
});
/* ---------- 后台无刷新搜索/切页 ----------
   路由在 action 查询串里（?plugin-setting-wiki_vip.htm&tab=users），
   只改 keyword/status/page 参数，绝不让原生 GET 冲掉路由；
   无刷新请求任何失败都回退原生 POST 提交（POST 保留 action 查询串），不落 404 页。 */
function withParams(base,params){
  var url=base;
  for(var key in params){
    var re=new RegExp('([?&])'+key+'=[^&]*','g');
    url=url.replace(re,'$1').replace(/([?&])&/g,'$1').replace(/[?&]$/,'');
    if(params[key]!==''&&params[key]!==null&&params[key]!==undefined){
      url+=(url.indexOf('?')>=0?'&':'?')+key+'='+encodeURIComponent(params[key]);
    }
  }
  return url;
}
function searchAdmin(form,kwOverride){
  var base=form.getAttribute('action');
  var kw=form.querySelector('[name="keyword"]');
  var st=form.querySelector('[name="status"]');
  var url=withParams(base,{
    keyword:kwOverride!==undefined?kwOverride:(kw?kw.value:''),
    status:st&&st.value!=='all'?st.value:'',
    page:''
  });
  loadAdmin(new URL(url,window.location.href).toString(),true,form);
}
function loadAdmin(url,push,form){
  fetch(url,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
  .then(function(r){if(!r.ok)throw new Error(r.status);return r.text();})
  .then(function(html){
    var doc=new DOMParser().parseFromString(html,'text/html');
    var fresh=doc.querySelector('[data-wv-admin]');
    var cur=document.querySelector('[data-wv-admin]');
    if(!fresh||!cur)throw new Error('no-admin');
    var nodes=[];
    for(var i=0;i<fresh.childNodes.length;i++)nodes.push(document.importNode(fresh.childNodes[i],true));
    cur.replaceChildren.apply(cur,nodes);
    if(push&&window.history&&history.pushState)history.pushState({wvAdmin:1},'',url);
  })
  .catch(function(){
    if(form){
      // 回退原生 POST：action 查询串里的后台路由完整保留，服务端直接渲染结果
      form.removeAttribute('data-wv-search');
      form.submit();
      return;
    }
    window.location.href=url;
  });
}
window.addEventListener('popstate',function(){
  if(document.querySelector('[data-wv-admin]'))loadAdmin(window.location.href,false,null);
});
/* ---------- 后台搜索输入即弹候选 ---------- */
var wvSuggestTimer=null,wvSuggestSeq=0,wvSuggestComposing=false;
function suggestBox(input){
  var wrap=input.closest('.wv-search-wrap');
  return wrap?wrap.querySelector('[data-wv-suggest]'):null;
}
function closeSuggest(input){
  var box=suggestBox(input);
  if(box){box.hidden=true;box.replaceChildren();}
  input.setAttribute('aria-expanded','false');
}
function pickSuggest(input,item){
  var form=input.closest('[data-wv-search]');
  closeSuggest(input);
  input.value=item.username||String(item.uid);
  var st=form&&form.querySelector('[name="status"]');
  if(st)st.value='all';
  if(form)searchAdmin(form,String(item.uid));
}
function renderSuggest(input,list,emptyText){
  var box=suggestBox(input);
  if(!box)return;
  box.replaceChildren();
  if(!list||!list.length){
    box.appendChild(el('div','wv-suggest-empty',emptyText));
  }else{
    list.forEach(function(item){
      var btn=el('button','wv-suggest-item');
      btn.type='button';btn.setAttribute('role','option');
      btn.setAttribute('data-wv-suggest-uid',String(item.uid));
      var img=el('img','wv-suggest-avatar');
      img.alt='';img.loading='lazy';
      if(item.avatar_url)img.src=item.avatar_url;
      btn.appendChild(img);
      var main=el('span','wv-suggest-main');
      var name=item.username||'';
      if(item.nickname&&item.nickname!==item.username)name+=' ('+item.nickname+')';
      main.appendChild(el('span','wv-suggest-name',name));
      main.appendChild(el('span','wv-suggest-sub','UID '+item.uid));
      btn.appendChild(main);
      var on=parseInt(item.vip_on,10)===1;
      btn.appendChild(el('span','wv-suggest-state'+(on?' is-on':''),
        on?('VIP'+(item.level||1)+' · '+(L.wiki_vip_status_on||'Active'))
          :(L.wiki_vip_status_off||'Inactive')));
      btn.addEventListener('mousedown',function(e){e.preventDefault();pickSuggest(input,item);});
      box.appendChild(btn);
    });
  }
  box.hidden=false;
  input.setAttribute('aria-expanded','true');
}
function fetchSuggest(input){
  var form=input.closest('[data-wv-search]');
  if(!form)return;
  var kw=input.value.trim();
  if(!kw){closeSuggest(input);return;}
  var seq=++wvSuggestSeq;
  renderSuggest(input,[],L.wiki_vip_suggest_searching||'Searching…');
  var fd=new FormData();
  fd.append('op','suggest');
  fd.append('keyword',kw);
  var token=form.querySelector('[name="csrf_token"]');
  if(token)fd.append('csrf_token',token.value);
  fetch(form.getAttribute('action'),{method:'POST',body:fd,credentials:'same-origin',
    headers:{'X-Requested-With':'XMLHttpRequest'}})
  .then(function(r){return r.json();})
  .then(function(j){
    if(seq!==wvSuggestSeq||document.activeElement!==input)return;
    if(parseInt(j.code,10)!==0)throw new Error('suggest');
    renderSuggest(input,j.list||[],L.wiki_vip_suggest_empty||'No matching user');
  })
  .catch(function(){
    if(seq!==wvSuggestSeq||document.activeElement!==input)return;
    renderSuggest(input,[],L.wiki_vip_net_fail||'Network error');
  });
}
document.addEventListener('compositionstart',function(e){
  if(e.target.hasAttribute&&e.target.hasAttribute('data-wv-suggest-input'))wvSuggestComposing=true;
});
document.addEventListener('compositionend',function(e){
  if(e.target.hasAttribute&&e.target.hasAttribute('data-wv-suggest-input')){
    wvSuggestComposing=false;
    clearTimeout(wvSuggestTimer);
    wvSuggestTimer=setTimeout(function(){fetchSuggest(e.target);},250);
  }
});
document.addEventListener('input',function(e){
  var input=e.target;
  if(!input.hasAttribute||!input.hasAttribute('data-wv-suggest-input'))return;
  if(wvSuggestComposing)return;
  clearTimeout(wvSuggestTimer);
  if(!input.value.trim()){wvSuggestSeq++;closeSuggest(input);return;}
  wvSuggestTimer=setTimeout(function(){fetchSuggest(input);},250);
});
document.addEventListener('focusin',function(e){
  var input=e.target;
  if(input.hasAttribute&&input.hasAttribute('data-wv-suggest-input')&&input.value.trim()){
    clearTimeout(wvSuggestTimer);
    wvSuggestTimer=setTimeout(function(){fetchSuggest(input);},150);
  }
});
document.addEventListener('keydown',function(e){
  var input=e.target;
  if(!input.hasAttribute||!input.hasAttribute('data-wv-suggest-input'))return;
  var box=suggestBox(input);
  if(e.key==='Escape'){closeSuggest(input);return;}
  if(!box||box.hidden)return;
  var items=box.querySelectorAll('.wv-suggest-item');
  if(!items.length)return;
  var cur=-1;
  items.forEach(function(it,i){if(it.classList.contains('is-active'))cur=i;});
  if(e.key==='ArrowDown'||e.key==='ArrowUp'){
    e.preventDefault();
    cur=e.key==='ArrowDown'?(cur+1)%items.length:(cur-1+items.length)%items.length;
    items.forEach(function(it,i){it.classList.toggle('is-active',i===cur);});
    items[cur].scrollIntoView({block:'nearest'});
  }else if(e.key==='Enter'&&cur>=0){
    e.preventDefault();
    items[cur].dispatchEvent(new MouseEvent('mousedown',{bubbles:true}));
  }
});
document.addEventListener('click',function(e){
  document.querySelectorAll('[data-wv-suggest-input]').forEach(function(input){
    var wrap=input.closest('.wv-search-wrap');
    if(wrap&&!wrap.contains(e.target))closeSuggest(input);
  });
});

var buy=document.querySelector('[data-wv-buy]');
if(buy)updateTotal(buy);
})();
