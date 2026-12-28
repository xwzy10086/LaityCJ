(function(){
	var root=document.querySelector('[data-wiki-music-admin]');
	if(!root||root.dataset.wikiMusicInit)return;
	root.dataset.wikiMusicInit='1';
	var form=root.querySelector('[data-wiki-music-save-form]');
	var msg=root.querySelector('[data-wiki-music-msg]');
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
		// 未勾选的 checkbox 默认不提交；逐项显式写 0/1，确保关闭酷我/直链
		// 等来源真实落库，而不是靠服务端缺省值猜。
		['enabled','src_song','src_playlist','src_kuwo','src_mp3','lyric','autoplay'].forEach(function(name){
			var input=form.querySelector('input[name="'+name+'"]');
			data.set(name,input&&input.checked?'1':'0');
		});
		data.set('csrf_token',root.dataset.csrf||'');
		fetch(root.dataset.url,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
		.then(function(r){return r.json();})
		.then(function(j){show(parseInt(j&&j.code,10)===0,(j&&j.message)||'');})
		.catch(function(){show(false,root.dataset.network||'');})
		.finally(function(){btn.disabled=false;});
	});
})();
