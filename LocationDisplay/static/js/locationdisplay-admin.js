(function () {
	var root = document.querySelector('[data-ld-admin]');
	if (!root || root.dataset.ldInit) return;
	root.dataset.ldInit = '1';
	var msg = root.querySelector('[data-ld-msg]');

	function show(text, ok) {
		msg.className = 'alert py-2 ' + (ok ? 'alert-success' : 'alert-danger');
		msg.textContent = text;
		msg.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
	}

	function submit(form, btn) {
		var body = new URLSearchParams();
		form.querySelectorAll('input, select').forEach(function (el) {
			if (!el.name) return;
			if (el.type === 'checkbox') { if (el.checked) body.set(el.name, el.value); }
			else body.set(el.name, el.value);
		});
		body.set('csrf_token', root.dataset.csrf || '');
		if (btn) btn.disabled = true;
		fetch(root.dataset.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': root.dataset.csrf || '' },
			body: body.toString(),
			credentials: 'same-origin'
		}).then(function (r) { return r.json(); }).then(function (data) {
			var code = parseInt(data && data.code, 10);
			show((data && data.message) || root.dataset.network, code === 0);
		}).catch(function () {
			show(root.dataset.network, false);
		}).finally(function () {
			if (btn) btn.disabled = false;
		});
	}

	root.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form.matches('[data-ld-save-form],[data-ld-test-form],[data-ld-clear-form]')) return;
		e.preventDefault();
		if (form.matches('[data-ld-clear-form]') && !window.confirm(root.dataset.confirm)) return;
		submit(form, form.querySelector('button[type="submit"]'));
	});
})();
