(function(){
'use strict';
var box=document.querySelector('[data-liquidbar-admin]');if(!box)return;
var form=box.querySelector('[data-liquidbar-form]'),msg=box.querySelector('[data-liquidbar-msg]'),btn=box.querySelector('[data-liquidbar-submit]');
function show(ok,text){msg.className='alert mt-3 mb-0 py-2 '+(ok?'alert-success':'alert-danger');msg.textContent=text;}
function preview(){
 var op=form.querySelector('[name="opacity"]').value,bl=form.querySelector('[name="blur"]').value;
 box.querySelector('[data-llb-opacity-val]').textContent=op+'%';
 box.querySelector('[data-llb-blur-val]').textContent=bl+'px';
 var nav=box.querySelector('[data-llb-preview]');
 if(nav){nav.style.setProperty('--llb-alpha',(Math.max(20,Math.min(80,op))*0.0075).toFixed(3));nav.style.setProperty('--llb-blur',bl+'px');nav.style.opacity=form.querySelector('[name="enabled"]').checked?'1':'.35';}
}
form.addEventListener('input',preview);form.addEventListener('change',preview);preview();
var saving=false;
form.addEventListener('submit',function(e){
 e.preventDefault();if(saving)return;saving=true;btn.disabled=true;
 var body=new URLSearchParams();
 body.set('csrf_token',form.querySelector('[name="csrf_token"]').value);
 body.set('enabled',form.querySelector('[name="enabled"]').checked?'1':'0');
 body.set('scope',form.querySelector('[name="scope"]').value);
 body.set('opacity',form.querySelector('[name="opacity"]').value);
 body.set('blur',form.querySelector('[name="blur"]').value);
 fetch(form.getAttribute('action')||location.href,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body:body.toString()})
 .then(function(r){return r.json();}).then(function(j){
  saving=false;btn.disabled=false;
  if(j&&parseInt(j.code,10)===0)show(true,j.message||'OK');else show(false,(j&&j.message)||box.dataset.network);
 }).catch(function(){saving=false;btn.disabled=false;show(false,box.dataset.network);});
});
})();
