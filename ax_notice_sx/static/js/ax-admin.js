(function(){
'use strict';
var root=document.querySelector('[data-ax-admin]');
if(!root||root.dataset.axBound)return;root.dataset.axBound='1';
var msg=root.querySelector('[data-ax-msg]');
function show(ok,text){msg.className='alert py-2 '+(ok?'alert-success':'alert-danger');msg.textContent=text;}
root.addEventListener('submit',function(e){
  var form=e.target.closest('[data-ax-save-form]');if(!form)return;
  e.preventDefault();
  var btn=form.querySelector('button[type="submit"]');if(btn)btn.disabled=true;
  var body=new URLSearchParams();
  body.set('action','save');
  body.set('csrf_token',root.dataset.csrf||'');
  ['enabled','exemptnew','enable_emoji','enable_image','enable_banned'].forEach(function(n){
    var el=form.querySelector('input[name="'+n+'"]');
    if(el&&el.checked)body.set(n,'1');
  });
  ['credit','credit_number','free_times','self_bubble_color','other_bubble_color','image_max_mb','banned_words'].forEach(function(n){
    var el=form.querySelector('[name="'+n+'"]');
    if(el)body.set(n,el.value);
  });
  form.querySelectorAll('input[name="deduct_credit[]"]:checked').forEach(function(cb){body.append('deduct_credit[]',cb.value);});
  fetch(root.dataset.url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest','X-CSRF-Token':root.dataset.csrf||''},body:body.toString(),credentials:'same-origin'})
    .then(function(r){return r.json();})
    .then(function(d){show(parseInt(d.code,10)===0,typeof d.message==='string'?d.message:'');})
    .catch(function(){show(false,root.dataset.network||'');})
    .finally(function(){if(btn)btn.disabled=false;});
});
})();
