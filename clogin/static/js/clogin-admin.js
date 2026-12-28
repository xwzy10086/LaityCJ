(function(){
	var root=document.querySelector('[data-clogin-admin]');
	if(!root||root.dataset.cloginInit)return;
	root.dataset.cloginInit='1';
	var form=root.querySelector('[data-clogin-save-form]');
	var msg=root.querySelector('[data-clogin-msg]');
	function show(ok,text){
		msg.className='alert py-2 '+(ok?'alert-success':'alert-danger');
		msg.textContent=text;
	}
	form.addEventListener('submit',function(ev){
		ev.preventDefault();
		var btn=form.querySelector('button[type="submit"]');
		if(btn.disabled)return;
		btn.disabled=true;
		var data=new FormData(form);
		data.set('csrf_token',root.dataset.csrf||'');
		fetch(root.dataset.url,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
		.then(function(r){return r.json();})
		.then(function(j){
			var code=parseInt(j&&j.code,10);
			show(code===0,(j&&j.message)||'');
			if(code===0){
				var key=form.querySelector('input[name="appkey"]');
				if(key&&key.value){key.value='';key.placeholder='••••••';}
			}
		})
		.catch(function(){show(false,root.dataset.network||'');})
		.finally(function(){btn.disabled=false;});
	});
})();
