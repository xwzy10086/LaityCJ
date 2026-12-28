(function(){
'use strict';
var box=document.querySelector('[data-online-admin]');if(!box)return;
var form=box.querySelector('[data-online-form]'),msg=box.querySelector('[data-online-msg]'),btn=box.querySelector('[data-online-submit]');
function show(ok,text){msg.className='alert mt-3 mb-0 py-2 '+(ok?'alert-success':'alert-danger');msg.textContent=text;}
// 预览随设置实时变
function preview(){
 var size=box.querySelector('[name="dot_size"]').value,color=box.querySelector('[name="dot_color"]').value;
 var dot=box.querySelector('[data-online-preview-dot]');
 dot.style.width=size+'px';dot.style.height=size+'px';dot.style.background=color;
 dot.hidden=!box.querySelector('[name="enabled"]').checked;
}
form.addEventListener('input',preview);form.addEventListener('change',preview);preview();
form.addEventListener('submit',function(e){
 e.preventDefault();
 var body=new URLSearchParams();
 body.set('csrf_token',form.querySelector('[name="csrf_token"]').value);
 body.set('enabled',form.querySelector('[name="enabled"]').checked?'1':'0');
 body.set('minutes',form.querySelector('[name="minutes"]').value);
 body.set('dot_size',form.querySelector('[name="dot_size"]').value);
 body.set('dot_color',form.querySelector('[name="dot_color"]').value);
 btn.disabled=true;
 fetch(form.getAttribute('action')||location.href,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:body.toString()})
 .then(function(r){return r.json();}).then(function(j){
  btn.disabled=false;
  if(j&&parseInt(j.code,10)===0)show(true,j.message||'OK');else show(false,(j&&j.message)||box.dataset.network);
 }).catch(function(){btn.disabled=false;show(false,box.dataset.network);});
});
})();
