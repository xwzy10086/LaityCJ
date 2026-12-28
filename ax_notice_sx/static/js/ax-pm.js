(function(){
'use strict';
var root=document.querySelector('[data-ax-pm]');
if(!root||root.dataset.axBound)return;root.dataset.axBound='1';
var list=root.querySelector('[data-ax-list]');
var form=root.querySelector('[data-ax-form]');
var input=root.querySelector('[data-ax-input]');
var sendBtn=root.querySelector('[data-ax-send]');
var msgBox=root.querySelector('[data-ax-msg]');
var me=parseInt(root.dataset.me||'0',10);
var seen={};
list.querySelectorAll('[data-nid]').forEach(function(r){seen[r.dataset.nid]=1;});
function lastNid(){var rows=list.querySelectorAll('[data-nid]');return rows.length?parseInt(rows[rows.length-1].dataset.nid||'0',10):0;}
function scrollBottom(smooth){
  if(smooth&&list.scrollTo){list.scrollTo({top:list.scrollHeight,behavior:'smooth'});}
  else{list.scrollTop=list.scrollHeight;}
}
function nearBottom(){return list.scrollHeight-list.scrollTop-list.clientHeight<120;}
function showMsg(text){msgBox.textContent=text;msgBox.className='alert alert-danger py-2 mx-3 mt-2 mb-0';}
function hideMsg(){msgBox.classList.add('d-none');}
function appendMsg(m){
  if(seen[m.nid])return;
  seen[m.nid]=1;
  var empty=list.querySelector('[data-ax-empty]');if(empty)empty.remove();
  var row=document.createElement('div');
  row.className='ax-pm-row is-new'+(parseInt(m.from_uid,10)===me?' is-self':'');
  row.dataset.nid=m.nid;
  var wrap=document.createElement('div');wrap.className='ax-pm-bubble-wrap';
  var bubble=document.createElement('div');bubble.className='ax-pm-bubble';
  // 服务端已转义文本并只生成表情 img，解析后采纳节点
  var doc=new DOMParser().parseFromString(m.html||'','text/html');
  Array.prototype.slice.call(doc.body.childNodes).forEach(function(n){bubble.appendChild(document.importNode(n,true));});
  var time=document.createElement('div');time.className='ax-pm-time';time.textContent=m.time_fmt||'';
  var stick=parseInt(m.from_uid,10)===me||nearBottom();wrap.appendChild(bubble);wrap.appendChild(time);if(m.avatar_html){var adoc=new DOMParser().parseFromString(m.avatar_html,'text/html');Array.prototype.slice.call(adoc.body.childNodes).forEach(function(n){row.appendChild(document.importNode(n,true));});}row.appendChild(wrap);list.appendChild(row);if(stick)requestAnimationFrame(function(){scrollBottom(true);});
}
function post(data){
  data.append('csrf_token',root.dataset.csrf||'');
  return fetch(root.dataset.url,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
    .then(function(r){
      return r.text().then(function(t){
        var j=null;try{j=JSON.parse(t);}catch(e){}
        if(j&&typeof j.code!=='undefined')return j;
        var err=new Error('http '+r.status);err.status=r.status;throw err;
      });
    });
}
var imgBtn=root.querySelector('[data-ax-img-btn]');
var imgInput=root.querySelector('[data-ax-img-input]');
var imgPreview=root.querySelector('[data-ax-img-preview]');
var imgThumb=root.querySelector('[data-ax-img-thumb]');
var imgName=root.querySelector('[data-ax-img-name]');
var pendingImg=null,pendingUrl='',imgPreparing=false;
function clearPendingImg(){
  pendingImg=null;
  if(pendingUrl){URL.revokeObjectURL(pendingUrl);pendingUrl='';}
  if(imgInput)imgInput.value='';
  if(imgPreview)imgPreview.classList.add('is-hidden');
}
function imgMaxBytes(){return parseInt(root.dataset.imgMaxMb||'5',10)*1024*1024;}
function showPending(file,label){
  clearPendingImg();
  pendingImg=file;
  pendingUrl=URL.createObjectURL(file);
  if(imgThumb)imgThumb.src=pendingUrl;
  if(imgName)imgName.textContent=label||file.name||'';
  if(imgPreview)imgPreview.classList.remove('is-hidden');
  hideMsg();
}
// 手机原图常超服务器上传上限、格式也五花八门：先在浏览器解码压缩转 JPG 再发
function decodeImg(file){
  if(window.createImageBitmap){
    var bmpP=createImageBitmap(file).then(function(bmp){return {w:bmp.width,h:bmp.height,src:bmp};});
    var timeout=new Promise(function(resolve,reject){setTimeout(function(){reject(new Error('decode-timeout'));},8000);});
    return Promise.race([bmpP,timeout]).catch(function(){return decodeImgFallback(file);});
  }
  return decodeImgFallback(file);
}
function decodeImgFallback(file){
  return new Promise(function(resolve,reject){
    var url=URL.createObjectURL(file),im=new Image();
    im.onload=function(){resolve({w:im.naturalWidth,h:im.naturalHeight,src:im,url:url});};
    im.onerror=function(){URL.revokeObjectURL(url);reject(new Error('decode'));};
    im.src=url;
  });
}
function encodeJpeg(dec,maxDim,quality){
  var scale=Math.min(1,maxDim/Math.max(dec.w,dec.h));
  var w=Math.max(1,Math.round(dec.w*scale)),h=Math.max(1,Math.round(dec.h*scale));
  var cv=document.createElement('canvas');cv.width=w;cv.height=h;
  var ctx=cv.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,w,h);ctx.drawImage(dec.src,0,0,w,h);
  return new Promise(function(resolve){
    if(cv.toBlob)cv.toBlob(function(b){resolve(b);},'image/jpeg',quality);
    else resolve(null);
  });
}
function setPendingImg(file){
  if(!file)return;
  var maxBytes=imgMaxBytes();
  var keepTypes=['image/jpeg','image/png','image/webp','image/gif','image/bmp','image/avif'];
  // 动图/小图原样发，保留动画与透明
  if(file.size<=maxBytes&&(file.type==='image/gif'||file.type==='image/png'||file.type==='image/webp')){
    showPending(file);return;
  }
  imgPreparing=true;sendBtn.disabled=true;
  decodeImg(file).then(function(dec){
    var steps=[[1920,.85],[1600,.8],[1280,.75],[1024,.7]];
    var tryStep=function(i){
      if(i>=steps.length)return Promise.resolve(null);
      return encodeJpeg(dec,steps[i][0],steps[i][1]).then(function(blob){
        if(blob&&blob.size<=maxBytes)return blob;
        return tryStep(i+1);
      });
    };
    return tryStep(0).then(function(blob){
      if(dec.url)URL.revokeObjectURL(dec.url);
      if(blob){
        var name=(file.name||'image').replace(/\.[^.]*$/,'')+'.jpg';
        showPending(new File([blob],name,{type:'image/jpeg'}),name);
      }else if(file.size<=maxBytes&&keepTypes.indexOf(file.type)>=0){
        showPending(file);
      }else{
        showMsg(root.dataset.imgTooBig||root.dataset.sendFail);
      }
    });
  }).catch(function(){
    // 浏览器解不了（如 HEIC）：格式在白名单且不超限就原样发给服务端判，否则明确提示
    if(file.size<=maxBytes&&keepTypes.indexOf(file.type)>=0)showPending(file);
    else if(file.size>maxBytes)showMsg(root.dataset.imgTooBig||root.dataset.sendFail);
    else showMsg(root.dataset.imgBadType||root.dataset.sendFail);
  }).finally(function(){imgPreparing=false;if(!sending)sendBtn.disabled=false;});
}
if(imgBtn&&imgInput){
  imgBtn.addEventListener('click',function(){imgInput.click();});
  imgInput.addEventListener('change',function(){setPendingImg(imgInput.files&&imgInput.files[0]);});
  var imgRemove=root.querySelector('[data-ax-img-remove]');
  if(imgRemove)imgRemove.addEventListener('click',function(){clearPendingImg();});
  input.addEventListener('paste',function(e){
    var items=e.clipboardData&&e.clipboardData.items;
    if(!items)return;
    for(var i=0;i<items.length;i++){
      if(items[i].type&&items[i].type.indexOf('image/')===0){
        var f=items[i].getAsFile();
        if(f){e.preventDefault();setPendingImg(f);}
        break;
      }
    }
  });
}
var sending=false,enterSubmit=false;
var baseInputH=input.offsetHeight||38;
form.addEventListener('submit',function(e){
  e.preventDefault();
  if(sending||imgPreparing)return;
  var text=input.value.trim();
  if(!text&&!pendingImg){input.focus();return;}
  sending=true;sendBtn.disabled=true;
  var fd=new FormData();fd.append('op','send');fd.append('ax_message',text);
  if(pendingImg){fd.append('ax_has_image','1');fd.append('ax_image',pendingImg,pendingImg.name||'image.jpg');}
  post(fd).then(function(res){
    if(parseInt(res.code,10)===0&&res.message&&res.message.message){
      appendMsg(res.message.message);input.value='';input.style.height=baseInputH+'px';clearPendingImg();hideMsg();
      var freeEl=root.querySelector('[data-ax-free]'),totalEl=root.querySelector('[data-ax-total]');
      if(freeEl&&res.message.free_left!==undefined)freeEl.textContent=(root.dataset.freeTpl||'').replace('{n}',res.message.free_left);
      if(totalEl&&res.message.total_credit!==undefined)totalEl.textContent=(root.dataset.totalTpl||'').replace('{amount}',res.message.total_credit);
    }else{
      showMsg(typeof res.message==='string'?res.message:root.dataset.sendFail);
    }
  }).catch(function(err){showMsg((root.dataset.network||'')+(err&&err.status?' ('+err.status+')':''));})
  .finally(function(){sending=false;sendBtn.disabled=false;if(enterSubmit){enterSubmit=false;input.focus();}});
});
input.addEventListener('keydown',function(e){
  if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();enterSubmit=true;form.requestSubmit();}
});
input.addEventListener('input',function(){input.style.height='auto';input.style.height=Math.min(120,input.scrollHeight)+'px';});
var toggle=root.querySelector('[data-ax-emoji-toggle]');
var panel=root.querySelector('[data-ax-emoji-panel]');
if(toggle&&panel){
  toggle.addEventListener('click',function(){panel.classList.toggle('d-none');});
  panel.addEventListener('click',function(e){
    var b=e.target.closest('[data-ax-emoji]');if(!b)return;
    var code='[img='+b.dataset.axEmoji+']',st=input.selectionStart||input.value.length;input.value=input.value.slice(0,st)+code+input.value.slice(input.selectionEnd||st);panel.classList.add('d-none');input.focus();input.setSelectionRange(st+code.length,st+code.length);input.dispatchEvent(new Event('input'));
  });
  document.addEventListener('click',function(e){if(!panel.contains(e.target)&&e.target!==toggle&&!toggle.contains(e.target))panel.classList.add('d-none');});
}
function poll(){
  if(document.hidden)return;
  var fd=new FormData();fd.append('op','poll');fd.append('after_nid',String(lastNid()));
  post(fd).then(function(res){
    if(parseInt(res.code,10)===0&&res.message&&res.message.messages){
      res.message.messages.forEach(appendMsg);
    }
  }).catch(function(){});
}
var lightbox=document.querySelector('[data-ax-lightbox]');
var lightboxImg=document.querySelector('[data-ax-lightbox-img]');
function closeLightbox(){if(lightbox){lightbox.classList.add('d-none');if(lightboxImg)lightboxImg.removeAttribute('src');}}
list.addEventListener('click',function(e){
  var link=e.target.closest('.ax-pm-img-link');
  if(!link||!lightbox||!lightboxImg)return;
  e.preventDefault();
  lightboxImg.src=link.getAttribute('href');
  lightbox.classList.remove('d-none');
});
if(lightbox){
  lightbox.addEventListener('click',closeLightbox);
  document.addEventListener('keydown',function(e){if(e.key==='Escape')closeLightbox();});
}
list.addEventListener('load',function(e){
  if(e.target&&e.target.classList&&e.target.classList.contains('ax-pm-img')&&nearBottom())scrollBottom(true);
},true);
scrollBottom();
setInterval(poll,5000);
})();
