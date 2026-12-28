(function () {
	'use strict';
	var box = document.querySelector('[data-uidstart-container]');
	if (!box) return;
	var L = {};
	try { L = JSON.parse(box.getAttribute('data-i18n') || '{}'); } catch (e) { L = {}; }
	function fmt(s, vars) {
		var out = String(s || '');
		Object.keys(vars || {}).forEach(function (k) { out = out.split('{' + k + '}').join(String(vars[k])); });
		return out;
	}
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text !== undefined) n.textContent = text;
		return n;
	}
	function post(body) {
		return fetch(window.location.href, {
			method: 'POST',
			headers: { 'X-Requested-With': 'XMLHttpRequest' },
			body: body,
			credentials: 'same-origin'
		}).then(function (resp) {
			return resp.text().then(function (text) {
				var data = null;
				try { data = JSON.parse(text); } catch (err) { data = null; }
				if (!data || typeof data.code === 'undefined') throw new Error(L.network || '');
				return data;
			});
		});
	}
	function csrfOf(form) {
		var c = form.querySelector('[name="csrf_token"]');
		return c ? c.value : '';
	}
	function showMsg(msg, ok, text) {
		if (!msg) return;
		msg.className = 'alert mt-3 mb-0 py-2 ' + (ok ? 'alert-success' : 'alert-danger');
		msg.textContent = text;
	}
	function updateStats(data) {
		if (typeof data.max_uid !== 'undefined') {
			var m = box.querySelector('[data-uidstart-max]');
			if (m) m.textContent = String(data.max_uid);
		}
		if (typeof data.next_uid !== 'undefined') {
			var n = box.querySelector('[data-uidstart-next]');
			if (n) n.textContent = String(data.next_uid);
		}
	}

	// ---- 自有白色确认弹窗 ----
	var mask = document.querySelector('[data-lus-modal]');
	var mTitle = mask.querySelector('[data-lus-modal-title]');
	var mBody = mask.querySelector('[data-lus-modal-body]');
	var mMsg = mask.querySelector('[data-lus-modal-msg]');
	var mCancel = mask.querySelector('[data-lus-modal-cancel]');
	var mConfirm = mask.querySelector('[data-lus-modal-confirm]');
	var modalState = null;
	function closeModal() {
		if (modalState && modalState.busy) return;
		mask.classList.add('d-none');
		modalState = null;
	}
	function openModal(opts) {
		modalState = { busy: false, onConfirm: opts.onConfirm, requireText: opts.requireText || '' };
		mTitle.textContent = opts.title || '';
		mBody.replaceChildren.apply(mBody, opts.nodes || []);
		mMsg.className = 'alert d-none mt-3 mb-0 py-2';
		mMsg.textContent = '';
		mCancel.textContent = L.cancel || '';
		mCancel.disabled = false;
		mConfirm.textContent = opts.confirmText || '';
		mConfirm.className = 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary');
		mConfirm.disabled = !!opts.requireText;
		if (opts.requireText) {
			var input = el('input', 'form-control mt-2');
			input.type = 'number'; input.inputMode = 'numeric';
			input.placeholder = fmt(L.confirm_type, { new: opts.requireText });
			input.setAttribute('data-lus-modal-type', '');
			input.addEventListener('input', function () {
				var typed = input.value.trim().replace(/^0+(?=\d)/, '');
				mConfirm.disabled = typed !== String(opts.requireText);
			});
			mBody.appendChild(input);
			setTimeout(function () { input.focus(); }, 50);
		}
		mask.classList.remove('d-none');
	}
	mCancel.addEventListener('click', closeModal);
	mask.addEventListener('click', function (e) { if (e.target === mask) closeModal(); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
	mConfirm.addEventListener('click', function () {
		if (!modalState || modalState.busy) return;
		modalState.busy = true;
		mConfirm.disabled = true;
		mCancel.disabled = true;
		var savedText = mConfirm.textContent;
		mConfirm.textContent = modalState.busyText || savedText;
		var done = function (ok, text) {
			if (!modalState) return;
			modalState.busy = false;
			mCancel.disabled = false;
			mConfirm.textContent = savedText;
			if (ok) { modalState = null; mask.classList.add('d-none'); }
			else {
				mConfirm.disabled = false;
				mMsg.className = 'alert alert-danger mt-3 mb-0 py-2';
				mMsg.textContent = text || '';
			}
		};
		modalState.done = done;
		modalState.onConfirm(done);
	});

	// ---- 起始号 ----
	document.addEventListener('submit', function (e) {
		var form = e.target.closest ? e.target.closest('[data-uidstart-form]') : null;
		if (!form) return;
		e.preventDefault();
		var input = form.querySelector('[name="target_uid"]');
		var btn = form.querySelector('[data-uidstart-submit]');
		var msg = form.querySelector('[data-uidstart-msg]');
		var target = input ? input.value.trim() : '';
		openModal({
			title: L.apply_title,
			nodes: [el('div', '', fmt(L.confirm, { n: target }))],
			confirmText: L.apply_btn,
			onConfirm: function (done) {
				if (modalState) modalState.busyText = L.applying;
				mConfirm.textContent = L.applying || '';
				var body = new URLSearchParams();
				body.set('target_uid', target);
				body.set('csrf_token', csrfOf(form));
				post(body).then(function (data) {
					var ok = parseInt(data.code, 10) === 0;
					updateStats(data);
					if (ok) { showMsg(msg, true, data.message || ''); done(true); }
					else done(false, data.message || '');
				}).catch(function (err) { done(false, err.message || L.network || ''); });
			}
		});
	});

	// ---- 修改已有用户 UID ----
	var cform = box.querySelector('[data-uidchange-form]');
	if (!cform) return;
	var search = cform.querySelector('[data-uidchange-search]');
	var suggest = cform.querySelector('[data-uidchange-suggest]');
	var selectedBox = cform.querySelector('[data-uidchange-selected]');
	var oldInput = cform.querySelector('[data-uidchange-old]');
	var newInput = cform.querySelector('[name="new_uid"]');
	var cmsg = cform.querySelector('[data-uidchange-msg]');
	var selected = null;
	var timer = null, composing = false, seq = 0;

	function clearSelected() {
		selected = null;
		oldInput.value = '';
		selectedBox.className = 'lus-selected d-none mt-2';
		selectedBox.replaceChildren();
	}
	function pickUser(u) {
		selected = u;
		oldInput.value = String(u.uid);
		suggest.classList.add('d-none');
		search.value = u.username;
		selectedBox.className = 'lus-selected mt-2';
		var nodes = [];
		if (u.avatar_url) {
			var img = el('img', 'lus-avatar');
			img.src = u.avatar_url; img.alt = '';
			nodes.push(img);
		}
		var label = (L.selected || '') + '：' + u.username
			+ (u.nickname && u.nickname !== u.username ? '（' + u.nickname + '）' : '')
			+ ' · UID ' + u.uid;
		nodes.push(el('span', 'fw-bold', label));
		var clear = el('button', 'btn btn-sm btn-outline-secondary ms-2', L.clear || '');
		clear.type = 'button';
		clear.addEventListener('click', function () { clearSelected(); search.value = ''; search.focus(); });
		nodes.push(clear);
		selectedBox.replaceChildren.apply(selectedBox, nodes);
		if (newInput) newInput.focus();
	}
	function renderSuggest(list) {
		suggest.replaceChildren();
		if (!list.length) {
			suggest.appendChild(el('div', 'lus-suggest-empty', L.suggest_empty || ''));
		}
		list.forEach(function (u) {
			var row = el('button', 'lus-suggest-row');
			row.type = 'button';
			row.disabled = !!u.disabled;
			if (u.avatar_url) {
				var img = el('img', 'lus-avatar');
				img.src = u.avatar_url; img.alt = '';
				row.appendChild(img);
			}
			var main = el('span', 'lus-suggest-main');
			main.appendChild(el('span', 'fw-bold', u.username));
			if (u.nickname && u.nickname !== u.username) main.appendChild(el('span', 'text-body-secondary', ' ' + u.nickname));
			row.appendChild(main);
			row.appendChild(el('span', 'badge text-bg-light border', 'UID ' + u.uid));
			row.addEventListener('click', function () { pickUser(u); });
			suggest.appendChild(row);
		});
		suggest.classList.remove('d-none');
	}
	function doSearch() {
		var kw = search.value.trim();
		if (!kw) { suggest.classList.add('d-none'); return; }
		var mySeq = ++seq;
		suggest.replaceChildren(el('div', 'lus-suggest-empty', L.searching || ''));
		suggest.classList.remove('d-none');
		var body = new URLSearchParams();
		body.set('op', 'suggest');
		body.set('keyword', kw);
		body.set('csrf_token', csrfOf(cform));
		post(body).then(function (data) {
			if (mySeq !== seq) return;
			renderSuggest(Array.isArray(data.list) ? data.list : []);
		}).catch(function () {
			if (mySeq !== seq) return;
			suggest.replaceChildren(el('div', 'lus-suggest-empty', L.network || ''));
		});
	}
	search.addEventListener('compositionstart', function () { composing = true; });
	search.addEventListener('compositionend', function () { composing = false; doSearch(); });
	search.addEventListener('input', function () {
		if (selected && search.value.trim() !== selected.username) clearSelected();
		if (composing) return;
		clearTimeout(timer);
		timer = setTimeout(doSearch, 250);
	});
	search.addEventListener('focus', function () { if (search.value.trim() && !selected) doSearch(); });
	document.addEventListener('click', function (e) {
		if (!e.target.closest || !e.target.closest('.lus-search-wrap')) suggest.classList.add('d-none');
	});
	search.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') suggest.classList.add('d-none');
		if (e.key === 'Enter') e.preventDefault();
	});

	cform.addEventListener('submit', function (e) {
		e.preventDefault();
		var btn = cform.querySelector('[data-uidchange-submit]');
		var newUid = newInput.value.trim();
		if (!selected || !oldInput.value) { showMsg(cmsg, false, L.suggest_empty || ''); search.focus(); return; }
		var saved = btn.textContent;
		btn.disabled = true;
		btn.textContent = L.checking || '';
		var body = new URLSearchParams();
		body.set('op', 'preview_change');
		body.set('old_uid', oldInput.value);
		body.set('new_uid', newUid);
		body.set('csrf_token', csrfOf(cform));
		post(body).then(function (data) {
			btn.disabled = false;
			btn.textContent = saved;
			if (parseInt(data.code, 10) !== 0) { showMsg(cmsg, false, data.message || ''); return; }
			var nodes = [
				el('div', 'fw-bold', fmt(L.confirm_body, { username: data.username, old: data.old_uid, new: data.new_uid })),
				el('div', 'small text-body-secondary mt-2', fmt(L.confirm_impact, { tables: data.impact_tables, rows: data.impact_rows })),
				el('div', 'small text-danger mt-1', L.confirm_relogin || '')
			];
			openModal({
				title: L.confirm_title,
				nodes: nodes,
				confirmText: L.confirm_btn,
				danger: true,
				requireText: String(data.new_uid),
				onConfirm: function (done) {
					mConfirm.textContent = L.changing || '';
					var b2 = new URLSearchParams();
					b2.set('op', 'change_uid');
					b2.set('old_uid', String(data.old_uid));
					b2.set('new_uid', String(data.new_uid));
					var typedInput = mask.querySelector('[data-lus-modal-type]');
					b2.set('confirm_new_uid', typedInput ? typedInput.value.trim() : '');
					b2.set('csrf_token', csrfOf(cform));
					post(b2).then(function (res) {
						if (parseInt(res.code, 10) === 0) {
							updateStats(res);
							showMsg(cmsg, true, res.message || '');
							clearSelected();
							search.value = '';
							newInput.value = '';
							done(true);
						} else done(false, res.message || '');
					}).catch(function (err) { done(false, err.message || L.network || ''); });
				}
			});
		}).catch(function (err) {
			btn.disabled = false;
			btn.textContent = saved;
			showMsg(cmsg, false, err.message || L.network || '');
		});
	});
})();
