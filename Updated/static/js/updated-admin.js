(function () {
	'use strict';
	var root = document.querySelector('[data-updated-admin]');
	if (!root || root.dataset.updatedInit) return;
	root.dataset.updatedInit = '1';
	var baseUrl = root.getAttribute('data-url') || '';
	var csrf = root.getAttribute('data-csrf') || '';
	var msgBox = root.querySelector('[data-updated-msg]');
	var listWrap = root.querySelector('[data-updated-list-wrap]');
	var msgTimer = null;

	function showMsg(ok, text) {
		if (!msgBox) return;
		msgBox.className = 'alert py-2 ' + (ok ? 'alert-success' : 'alert-danger');
		msgBox.textContent = text || '';
		if (msgTimer) clearTimeout(msgTimer);
		msgTimer = setTimeout(function () { msgBox.className = 'alert d-none py-2'; }, 3500);
	}

	function currentPage() {
		var el = listWrap ? listWrap.querySelector('[data-updated-list]') : null;
		var p = el ? parseInt(el.getAttribute('data-page'), 10) : 1;
		return p > 0 ? p : 1;
	}

	function refreshList(page) {
		var sep = baseUrl.indexOf('?') >= 0 ? '&' : '?';
		return fetch(baseUrl + sep + 'fragment=1&page=' + page, { credentials: 'same-origin' })
			.then(function (r) { return r.text(); })
			.then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.querySelector('[data-updated-list]');
				if (fresh && listWrap) listWrap.replaceChildren(document.importNode(fresh, true));
			});
	}

	function postForm(form) {
		var body = new URLSearchParams();
		var fields = form.querySelectorAll('input[name]');
		for (var i = 0; i < fields.length; i++) body.append(fields[i].name, fields[i].value);
		if (!body.get('csrf_token') && csrf) body.append('csrf_token', csrf);
		return fetch(baseUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': body.get('csrf_token') || csrf, 'X-Requested-With': 'XMLHttpRequest' },
			body: body.toString()
		}).then(function (r) { return r.json(); });
	}

	function postAction(action, eid) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('eid', String(eid));
		body.append('csrf_token', csrf);
		return fetch(baseUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest' },
			body: body.toString()
		}).then(function (r) { return r.json(); });
	}

	function handleResult(res, page) {
		var code = parseInt(res && res.code, 10);
		if (code === 0) {
			showMsg(true, res.message);
			return refreshList(page).catch(function () {});
		}
		showMsg(false, (res && res.message) || root.getAttribute('data-network'));
		return Promise.resolve();
	}

	root.addEventListener('submit', function (ev) {
		var form = ev.target;
		if (!form.matches('[data-updated-add-form],[data-updated-edit-form]')) return;
		ev.preventDefault();
		var btn = form.querySelector('button[type="submit"]');
		if (btn && btn.disabled) return;
		if (btn) btn.disabled = true;
		var isAdd = form.matches('[data-updated-add-form]');
		postForm(form).then(function (res) {
			if (parseInt(res && res.code, 10) === 0 && isAdd) {
				var input = form.querySelector('input[name="text"]');
				if (input) input.value = '';
			}
			return handleResult(res, isAdd ? 1 : currentPage());
		}).catch(function () {
			showMsg(false, root.getAttribute('data-network'));
		}).then(function () {
			if (btn) btn.disabled = false;
		});
	});

	root.addEventListener('click', function (ev) {
		var editBtn = ev.target.closest('[data-updated-edit]');
		if (editBtn) {
			var row = editBtn.closest('[data-updated-row]');
			var form = row ? row.querySelector('[data-updated-edit-form]') : null;
			if (form) {
				var opening = form.classList.contains('d-none');
				form.classList.toggle('d-none', !opening);
				if (opening) {
					var input = form.querySelector('input[name="text"]');
					if (input) { input.dataset.orig = input.value; input.focus(); }
				}
			}
			return;
		}
		var cancelBtn = ev.target.closest('[data-updated-cancel]');
		if (cancelBtn) {
			var cform = cancelBtn.closest('[data-updated-edit-form]');
			if (cform) {
				var cinput = cform.querySelector('input[name="text"]');
				if (cinput && cinput.dataset.orig !== undefined) cinput.value = cinput.dataset.orig;
				cform.classList.add('d-none');
			}
			return;
		}
		var delBtn = ev.target.closest('[data-updated-delete]');
		if (delBtn) {
			var drow = delBtn.closest('[data-updated-row]');
			var eid = drow ? drow.getAttribute('data-updated-row') : '';
			if (!eid || delBtn.disabled) return;
			if (!window.confirm(root.getAttribute('data-confirm'))) return;
			delBtn.disabled = true;
			postAction('delete', eid).then(function (res) {
				return handleResult(res, currentPage());
			}).catch(function () {
				showMsg(false, root.getAttribute('data-network'));
			}).then(function () {
				delBtn.disabled = false;
			});
			return;
		}
		var pageLink = ev.target.closest('.pagination a.page-link');
		if (pageLink && listWrap && listWrap.contains(pageLink)) {
			if (ev.ctrlKey || ev.metaKey || ev.button === 1) return;
			var m = /-(\d+)\.htm/.exec(pageLink.getAttribute('href') || '');
			if (!m) return;
			ev.preventDefault();
			refreshList(parseInt(m[1], 10)).catch(function () {
				showMsg(false, root.getAttribute('data-network'));
			});
		}
	});
})();
