(function () {
	'use strict';
	// 身份认证：全部表单/插件内链接 AJAX 无刷新（内容区局部替换 + pushState）。
	// 核心 XN.confirm 是回调式（非 Promise），确认后再提交。
	// 核心 message() 返回 code 为字符串 "0"，必须 parseInt 判断（严格相等会误判失败）。
	var CONTAINER_SEL = '.laity-verify-page, .laity-verify-admin';

	var toast = function (msg, type) {
		var ok = type === 'success';
		var el = document.createElement('div');
		el.setAttribute('role', 'status');
		el.style.cssText = 'position:fixed;top:18px;left:50%;transform:translateX(-50%);z-index:2000;'
			+ 'max-width:min(92vw,480px);padding:.65rem 1.1rem;border-radius:999px;color:#fff;'
			+ 'font-size:.92rem;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.25);'
			+ 'background:' + (ok ? '#198754' : '#dc3545') + ';';
		var icon = document.createElement('i');
		icon.className = 'ti ' + (ok ? 'ti-circle-check' : 'ti-alert-triangle');
		icon.style.marginRight = '.4rem';
		el.appendChild(icon);
		el.appendChild(document.createTextNode(msg));
		document.body.appendChild(el);
		setTimeout(function () {
			el.style.transition = 'opacity .3s';
			el.style.opacity = '0';
			setTimeout(function () { el.remove(); }, 320);
		}, 2600);
	};

	// 帖子内认证图标紧跟用户名后面：用户名 → 认证图标 → 用户组 → 靓号徽章
	var orderVerifyIcons = function () {
		try {
			document.querySelectorAll('.laity-verify-icon').forEach(function (icon) {
				if (icon.parentElement && icon.parentElement.classList.contains('username')) return; // 列表内已在名字后
				var node = icon.parentElement, username = null;
				for (var i = 0; i < 4 && node && !username; i++, node = node.parentElement) {
					username = node.querySelector(':scope > .username')
						|| node.querySelector(':scope > a.fw-semibold');
				}
				if (username && username.nextElementSibling !== icon) username.after(icon);
			});
		} catch (e) { /* 防御：不影响页面 */ }
	};
	// 二级回复区核心无用户名 hook：把服务端下发的 template 图标插到回复作者名字后面
	var insertReplyIcons = function () {
		try {
			document.querySelectorAll('.replies-container div[data-uid]').forEach(function (row) {
				if (row.querySelector('.laity-verify-icon')) return;
				var tpl = document.querySelector('template[data-laity-verify-icon-for="' + row.getAttribute('data-uid') + '"]');
				var username = row.querySelector('.username');
				if (tpl && username) username.after(tpl.content.cloneNode(true));
			});
		} catch (e) { /* 防御：不影响页面 */ }
	};
	// 帖子列表（帖子外面）核心无用户名 hook：把服务端下发的 template 图标插到作者名字后面（只图标）
	var insertListIcons = function () {
		try {
			document.querySelectorAll('.thread-list-item .username[uid]').forEach(function (username) {
				if (username.querySelector('.laity-verify-icon')) return;
				var tpl = document.querySelector('template[data-laity-verify-icon-for="' + username.getAttribute('uid') + '"]');
				if (!tpl) return;
				var ref = username.childNodes.length > 1 ? username.childNodes[1] : null;
				username.insertBefore(tpl.content.cloneNode(true), ref);
			});
		} catch (e) { /* 防御：不影响页面 */ }
	};
	var placeVerifyIcons = function () { insertReplyIcons(); insertListIcons(); orderVerifyIcons(); };
	// 个人主页（user/my）认证标识排在靓号徽章前面：用户名 → 认证图标 → 靓号徽章。
	// 服务端已靠 hooks_rank 保证先输出，此处兜底（旧缓存/顺序被其他插件改动时就地纠正，恰好一次不复制）。
	// 只动主页标识 .laity-verify-tag--profile；帖子楼层由 orderVerifyIcons 兜底。
	var orderProfileTagBeforeVanity = function () {
		try {
			document.querySelectorAll('.laity-verify-tag--profile').forEach(function (tag) {
				var host = tag.parentElement;
				if (!host) return;
				var vanity = host.querySelector(':scope > .laity-vanity-badge');
				if (vanity && (tag.compareDocumentPosition(vanity) & Node.DOCUMENT_POSITION_PRECEDING)) {
					host.insertBefore(tag, vanity);
				}
			});
		} catch (e) { /* 防御：不影响页面 */ }
	};
	// user 个人主页 / my 个人中心（v1.0.9 微博式）：小而明显、不大不小。
	// 称号为用户名字号 0.62 倍，图标本身大小为 1.04 倍（无实心圆底、去圈后加大15%）。
	// v1.0.10 只改大小：称号封顶 8.5px、圆标封顶 12px，与靓号徽章（高 12.5px）同量级。
	// CSS em 已跟随 h5；此处再按用户名 span 的实际计算值同步，
	// 主题单独放大用户名（只改 span 不改 h5）时也保持比例。
	var syncProfileTagSize = function () {
		try {
			document.querySelectorAll('.laity-verify-tag--profile').forEach(function (tag) {
				var host = tag.parentElement;
				if (!host) return;
				var name = host.querySelector(':scope > .text-truncate')
					|| host.querySelector(':scope > span:not(.laity-verify-tag)')
					|| host;
				var cs = window.getComputedStyle(name);
				if (!cs || !cs.fontSize) return;
				tag.style.setProperty('font-size', Math.min(parseFloat(cs.fontSize) * 0.62, 8.5) + 'px', 'important');
				tag.style.setProperty('font-weight', '600', 'important');
				tag.style.setProperty('line-height', '1', 'important'); // v1.0.8 上下收紧：行高收到 1，不再跟随用户名行高
				var icon = tag.querySelector('.ti');
				if (icon) icon.style.setProperty('font-size', Math.min(parseFloat(cs.fontSize) * 1.04, 14) + 'px', 'important');
				var title = tag.querySelector('.laity-verify-tag-title');
				if (title) {
					title.style.setProperty('font-size', Math.min(parseFloat(cs.fontSize) * 0.62, 8.5) + 'px', 'important');
					title.style.setProperty('font-weight', '600', 'important');
				}
			});
		} catch (e) { /* 防御：不影响页面 */ }
	};
	var placeAll = function () { placeVerifyIcons(); orderProfileTagBeforeVanity(); syncProfileTagSize(); };
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', placeAll);
	else placeAll();
	document.addEventListener('htmx:afterSwap', placeAll);
	document.addEventListener('htmx:afterSettle', placeAll);
	window.addEventListener('pageshow', placeAll);
	var resizeTimer = null;
	window.addEventListener('resize', function () {
		clearTimeout(resizeTimer);
		resizeTimer = setTimeout(syncProfileTagSize, 150);
	});

	document.addEventListener('invalid', function (e) {
		var el = e.target;
		if (!el || !el.validity) return;
		var v = el.validity, msg = '';
		if (v.valueMissing) msg = '请填写这一项';
		else if (v.patternMismatch) msg = '格式不正确，请按提示填写';
		else if (v.rangeUnderflow) msg = '数值太小，最小为 ' + el.min;
		else if (v.rangeOverflow) msg = '数值太大，最大为 ' + el.max;
		if (msg) el.setCustomValidity(msg);
	}, true);
	document.addEventListener('input', function (e) {
		if (e.target && e.target.setCustomValidity) e.target.setCustomValidity('');
	}, true);

	// ---------- 内容区局部替换 ----------
	var navSeq = 0;
	var partialLoad = function (url, push, fallbackOnError) {
		var container = document.querySelector(CONTAINER_SEL);
		if (!container) { window.location.href = url; return Promise.resolve(false); }
		var selector = container.classList.contains('laity-verify-admin')
			? '.laity-verify-admin' : '.laity-verify-page';
		var seq = ++navSeq;
		var scrollY = window.scrollY || window.pageYOffset || 0;
		container.classList.add('laity-verify-loading');
		container.setAttribute('aria-busy', 'true');
		return fetch(url, {
			credentials: 'same-origin',
			headers: { 'Accept': 'text/html', 'X-Laity-Partial': '1' }
		}).then(function (r) { return r.text(); }).then(function (html) {
			if (seq !== navSeq) return false;
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var fresh = doc.querySelector(selector);
			if (!fresh) { window.location.href = url; return false; }
			if (doc.title) document.title = doc.title;
			container.replaceChildren.apply(container, Array.prototype.map.call(fresh.childNodes, function (node) {
				return document.importNode(node, true);
			}));
			container.classList.remove('laity-verify-loading');
			container.removeAttribute('aria-busy');
			if (push) {
				try {
					if (new URL(url, window.location.href).href !== window.location.href) {
						window.history.pushState({ laityVerify: true }, '', url);
					}
				} catch (err) { /* 地址栏同步失败不影响内容 */ }
			}
			window.scrollTo(0, scrollY);
			return true;
		}).catch(function () {
			if (seq !== navSeq) return false;
			container.classList.remove('laity-verify-loading');
			container.removeAttribute('aria-busy');
			if (fallbackOnError) { window.location.href = url; return false; }
			toast('加载失败：网络或服务器异常，请重试', 'danger');
			return false;
		});
	};
	window.addEventListener('popstate', function () {
		if (document.querySelector(CONTAINER_SEL)) partialLoad(window.location.href, false);
	});

	var applySaveResult = function (form, res) {
		if (res.values) {
			Object.keys(res.values).forEach(function (name) {
				form.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
					if (el.type === 'checkbox') el.checked = String(res.values[name]) === '1';
					else if (el.type !== 'hidden') el.value = res.values[name];
				});
			});
		}
		if (res.discover_icon) {
			var preview = form.querySelector('[data-laity-icon-preview]');
			if (preview) preview.className = 'ti ' + res.discover_icon + ' fs-4';
		}
	};
	var buildGetUrl = function (form) {
		var base = form.getAttribute('action') || window.location.pathname;
		var parts = [];
		new FormData(form).forEach(function (val, key) {
			if (val !== '') parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(val));
		});
		return parts.length ? base + (base.indexOf('?') !== -1 ? '&' : '?') + parts.join('&') : base;
	};

	var submitPost = function (form, submitter) {
		if (form.getAttribute('data-laity-submitting')) return;
		form.setAttribute('data-laity-submitting', '1');
		var isSave = form.hasAttribute('data-laity-ajax-save');
		var btn = submitter || form.querySelector('button[type="submit"]');
		var original = btn ? Array.prototype.slice.call(btn.childNodes) : [];
		form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
		if (btn) {
			var spinner = document.createElement('span');
			spinner.className = 'spinner-border spinner-border-sm me-1';
			spinner.setAttribute('role', 'status');
			spinner.setAttribute('aria-hidden', 'true');
			btn.replaceChildren(spinner, document.createTextNode(isSave ? '保存中…' : '处理中…'));
		}
		var restore = function (savedText) {
			form.removeAttribute('data-laity-submitting');
			form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = false; });
			if (!btn) return;
			if (savedText) {
				btn.textContent = savedText;
				setTimeout(function () { btn.replaceChildren.apply(btn, original); }, 1600);
			} else btn.replaceChildren.apply(btn, original);
		};
		fetch(form.getAttribute('action') || window.location.href, {
			method: 'POST', body: new FormData(form), credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		}).then(function (r) {
			return r.text().then(function (text) {
				try { return JSON.parse(text); }
				catch (err) { throw new Error('服务器返回异常，请刷新页面后重试'); }
			});
		}).then(function (res) {
			if (!res || parseInt(res.code, 10) !== 0) {
				toast((res && res.message) || '操作失败，请检查填写内容后重试', 'danger');
				restore('');
				return;
			}
			if (isSave) {
				applySaveResult(form, res);
				toast(res.message || '已保存', 'success');
				restore('已保存');
				return;
			}
			toast(res.message || '操作成功', 'success');
			var redirect = res.redirect_url || window.location.href;
			var target = window.location.href;
			try {
				var cur = new URL(window.location.href);
				var dst = new URL(redirect, window.location.href);
				if (cur.pathname !== dst.pathname
					|| (cur.searchParams.get('tab') || '') !== (dst.searchParams.get('tab') || '')) {
					target = redirect;
				}
			} catch (err) { target = redirect; }
			partialLoad(target, target !== window.location.href, true).then(function (ok) {
				if (!ok && document.contains(form)) restore('');
			});
		}).catch(function (err) {
			toast('操作失败：' + (err && err.message ? err.message : '网络或服务器异常') + '，填写内容已保留，请重试', 'danger');
			restore('');
		});
	};

	// ---------- 自主佩戴双开关：头像角标 / 主页与帖子标识独立，点击即时乐观更新，失败回滚 ----------
	var wearState = {}; // target -> {busy, pending, confirmed}
	var wearSel = {
		avatar: '.laity-verify-avatar-badge',
		name: '.laity-verify-icon, [data-lv-uid].laity-verify-tag'
	};
	var applyWearUI = function (form, target, wearing) {
		var row = form.querySelector('[data-lv-wear-row="' + target + '"]');
		if (row) {
			var preview = row.querySelector('[data-lv-wear-preview]');
			if (preview) preview.classList.toggle('lv-wear-preview--off', !wearing);
			var hint = row.querySelector('[data-lv-wear-hint]');
			if (hint) hint.textContent = wearing
				? (row.getAttribute('data-lv-hint-on') || '')
				: (row.getAttribute('data-lv-hint-off') || '');
		}
		// 状态行/页头胶囊按两开关组合更新
		var avatarOn = target === 'avatar' ? wearing
			: !!(form.querySelector('[data-lv-wear-switch="avatar"]') || {}).checked;
		var nameOn = target === 'name' ? wearing
			: !!(form.querySelector('[data-lv-wear-switch="name"]') || {}).checked;
		var state = document.querySelector('[data-lv-wear-state]');
		if (state) state.textContent = avatarOn && nameOn
			? '头像角标与主页/帖子标识均已显示'
			: (avatarOn ? '仅头像角标显示'
				: (nameOn ? '仅主页/帖子标识显示' : '已取消佩戴，头像/帖子/主页不展示标识'));
		var pill = document.querySelector('[data-lv-head-pill]');
		if (pill) {
			var textNode = null;
			Array.prototype.forEach.call(pill.childNodes, function (n) { if (n.nodeType === 3) textNode = n; });
			if (textNode) {
				textNode.textContent = textNode.textContent.replace(/ · 未佩戴$/, '')
					+ ((avatarOn || nameOn) ? '' : ' · 未佩戴');
			}
		}
		// 当前页自己对应类标识即时显隐（只动这一类，不影响另一类与他人）
		var uid = form.getAttribute('data-lv-uid') || '';
		if (uid) {
			var sels = wearSel[target].split(',').map(function (s) {
				return '[data-lv-uid="' + uid + '"]' + s.trim().replace('[data-lv-uid]', '');
			}).join(',');
			document.querySelectorAll(sels).forEach(function (el) {
				el.classList.toggle('lv-wear-hidden', !wearing);
			});
			// 进页时头像角标未佩戴则不在 DOM 里：重新佩戴就地补建（状态卡头像 + 页头自己头像）
			if (target === 'avatar' && wearing
				&& !document.querySelector('[data-lv-uid="' + uid + '"].laity-verify-avatar-badge')) {
				var hosts = [];
				var statusAvatar = document.querySelector('.lv-status-avatar .avatar-wrap .position-relative');
				if (statusAvatar) hosts.push(statusAvatar);
				document.querySelectorAll('a[href*="user-' + uid + '"] .avatar-wrap .position-relative').forEach(function (h) {
					if (hosts.indexOf(h) === -1) hosts.push(h);
				});
				hosts.forEach(function (host) {
					var badge = document.createElement('span');
					badge.className = 'avatar-badge avatar-badge-bottom-right laity-verify-avatar-badge';
					badge.setAttribute('data-lv-uid', uid);
					badge.setAttribute('title', form.getAttribute('data-lv-tip') || '');
					badge.style.setProperty('--lv-color', form.getAttribute('data-lv-color') || '#1d9bf0');
					var icon = document.createElement('i');
					icon.className = 'ti ' + (form.getAttribute('data-lv-icon') || 'ti-rosette-discount-check');
					badge.appendChild(icon);
					host.appendChild(badge);
				});
			}
		}
	};
	var sendWear = function (form, sw, target, want) {
		var st = wearState[target];
		st.busy = true;
		var body = new FormData(form);
		body.set('op', 'set_wear');
		body.set('target', target);
		body.set('wear', want ? '1' : '0');
		fetch(form.getAttribute('action') || window.location.href, {
			method: 'POST', body: body, credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		}).then(function (r) {
			return r.text().then(function (text) {
				try { return JSON.parse(text); }
				catch (err) { throw new Error('服务器返回异常，请刷新页面后重试'); }
			});
		}).then(function (res) {
			if (!res || parseInt(res.code, 10) !== 0) {
				throw new Error((res && res.message) || '佩戴状态保存失败，请重试');
			}
			st.confirmed = res.wear === null || res.wear === undefined ? want : parseInt(res.wear, 10) === 1;
			if (st.pending === null) {
				sw.checked = st.confirmed;
				applyWearUI(form, target, st.confirmed);
				toast(res.message || (st.confirmed ? '已佩戴' : '已取消佩戴'), 'success');
			}
		}).catch(function (err) {
			if (st.pending === null && st.confirmed !== null) {
				sw.checked = st.confirmed;
				applyWearUI(form, target, st.confirmed);
			}
			toast('操作失败：' + (err && err.message ? err.message : '网络或服务器异常') + '，佩戴状态未改变', 'danger');
		}).then(function () {
			st.busy = false;
			if (st.pending !== null) {
				var next = st.pending;
				st.pending = null;
				if (next !== st.confirmed) sendWear(form, sw, target, next);
			}
		});
	};
	document.addEventListener('change', function (e) {
		var sw = e.target;
		if (!sw || !sw.matches || !sw.matches('[data-lv-wear-switch]')) return;
		var form = sw.closest('form[data-lv-wear-form]');
		if (!form) return;
		var target = sw.getAttribute('data-lv-wear-switch') === 'name' ? 'name' : 'avatar';
		if (!wearState[target]) wearState[target] = { busy: false, pending: null, confirmed: null };
		var st = wearState[target];
		if (st.confirmed === null) st.confirmed = !sw.checked;
		var want = sw.checked;
		applyWearUI(form, target, want); // 乐观更新：不等请求回包
		if (st.busy) { st.pending = want; return; }
		sendWear(form, sw, target, want);
	});

	// ---------- 申请页徽章预览随类型/称号实时同步 ----------
	var syncApplyPreview = function () {
		try {
			var chip = document.getElementById('lv-preview-chip');
			if (!chip) return;
			var checked = document.querySelector('[data-lv-type-card] input[name="type_id"]:checked');
			var card = checked ? checked.closest('[data-lv-type-card]') : null;
			if (card) {
				chip.style.setProperty('--lv-color', card.getAttribute('data-lv-type-color') || '#1d9bf0');
				var icon = document.getElementById('lv-preview-icon');
				if (icon) icon.className = 'ti ' + (card.getAttribute('data-lv-type-icon') || 'ti-rosette-discount-check');
			}
			var titleInput = document.getElementById('lv-title');
			var titleEl = document.getElementById('lv-preview-title');
			if (titleInput && titleEl) {
				titleEl.textContent = titleInput.value.trim() !== '' ? titleInput.value.trim() : '你的称号';
			}
		} catch (err) { /* 防御：不影响页面 */ }
	};
	document.addEventListener('change', function (e) {
		if (e.target && e.target.name === 'type_id') syncApplyPreview();
	});
	document.addEventListener('input', function (e) {
		if (e.target && e.target.id === 'lv-title') syncApplyPreview();
	});
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', syncApplyPreview);
	else syncApplyPreview();

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || form.tagName !== 'FORM' || !form.closest(CONTAINER_SEL)) return;
		if (form.hasAttribute('data-lv-wear-form')) { e.preventDefault(); return; }
		e.preventDefault();
		e.stopPropagation();
		if (form.checkValidity && !form.checkValidity()) { form.reportValidity(); return; }
		var method = (form.getAttribute('method') || 'get').toLowerCase();
		if (method === 'get') { partialLoad(buildGetUrl(form), true); return; }
		var confirmMsg = form.getAttribute('data-laity-confirm');
		var doSubmit = function () { submitPost(form, e.submitter); };
		if (confirmMsg) {
			if (window.XN && typeof window.XN.confirm === 'function') {
				try { window.XN.confirm(confirmMsg, doSubmit); }
				catch (err) { if (window.confirm(confirmMsg)) doSubmit(); }
			} else if (window.confirm(confirmMsg)) doSubmit();
		} else doSubmit();
	}, true);

	document.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		var link = e.target && e.target.closest ? e.target.closest('a') : null;
		if (!link || !link.closest(CONTAINER_SEL)) return;
		var href = link.getAttribute('href') || '';
		if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;
		if (link.target === '_blank' || link.hasAttribute('download')) return;
		if (href.indexOf('laity_verify') === -1) return;
		if (href.indexOf('op=proof') !== -1) return;
		var url;
		try { url = new URL(href, window.location.href); } catch (err) { return; }
		if (url.origin !== window.location.origin) return;
		e.preventDefault();
		e.stopPropagation();
		partialLoad(url.href, true);
	}, true);

	// ---------- 已认证用户：点击卡片无刷新弹窗看认证信息介绍 ----------
	// 此前卡片点击直达个人主页，而主页按规则只显示图标、无称号/简介介绍，
	// 认证时间/有效期虽已查出也从未展示；现详情就地弹窗，主页入口保留在弹窗内。
	var lvDirModal = null;
	var lvDirPrevOverflow = '';
	var closeDirDetail = function () {
		if (!lvDirModal) return;
		lvDirModal.remove();
		lvDirModal = null;
		document.body.style.overflow = lvDirPrevOverflow;
		document.removeEventListener('keydown', lvDirKeydown, true);
	};
	var lvDirKeydown = function (e) {
		if (e.key === 'Escape') { e.preventDefault(); closeDirDetail(); }
	};
	var lvEl = function (tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) el.className = cls;
		if (text !== undefined && text !== null && text !== '') el.textContent = text;
		return el;
	};
	var openDirDetail = function (card) {
		closeDirDetail();
		var labelsHost = card.closest('[data-lv-dir-labels]');
		var L = function (name, fallback) {
			var v = labelsHost ? labelsHost.getAttribute('data-lv-label-' + name) : '';
			return v || fallback;
		};
		var d = function (name) { return card.getAttribute('data-lv-' + name) || ''; };
		var overlay = lvEl('div', 'lv-dir-overlay');
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', L('detail', '认证信息'));
		var box = lvEl('div', 'lv-dir-modal');
		// 头部：头像 + 名字 + 类型标签 + 关闭
		var head = lvEl('div', 'lv-dir-modal-head');
		var avatarHost = card.querySelector('.lv-dir-avatar');
		if (avatarHost) {
			var av = avatarHost.cloneNode(true);
			av.removeAttribute('href');
			av.className = 'lv-dir-modal-avatar';
			head.appendChild(av);
		}
		var headText = lvEl('div', 'lv-dir-modal-headtext');
		headText.appendChild(lvEl('div', 'lv-dir-modal-name', d('name')));
		var chip = lvEl('span', 'lv-badge-chip');
		chip.style.setProperty('--lv-color', d('type-color') || '#1d9bf0');
		var chipIcon = lvEl('i', 'ti ' + (d('type-icon') || 'ti-rosette-discount-check'));
		chip.appendChild(chipIcon);
		chip.appendChild(document.createTextNode(d('type-name')));
		headText.appendChild(chip);
		head.appendChild(headText);
		var closeBtn = lvEl('button', 'lv-dir-modal-close');
		closeBtn.type = 'button';
		closeBtn.setAttribute('aria-label', L('close', '关闭'));
		closeBtn.appendChild(lvEl('i', 'ti ti-x'));
		closeBtn.addEventListener('click', closeDirDetail);
		head.appendChild(closeBtn);
		box.appendChild(head);
		// 详情行：只展示公开认证信息（类型/称号/简介/时间），不含证明/费用/审核备注
		var rows = lvEl('div', 'lv-dir-modal-rows');
		var addRow = function (label, value, muted) {
			var row = lvEl('div', 'lv-dir-modal-row');
			row.appendChild(lvEl('span', 'lv-dir-modal-label', label));
			row.appendChild(lvEl('span', 'lv-dir-modal-value' + (muted ? ' lv-dir-modal-value--muted' : ''), value));
			rows.appendChild(row);
		};
		addRow(L('type', '认证类型'), d('type-name'));
		if (d('title')) addRow(L('title', '认证称号'), d('title'));
		addRow(L('intro', '认证简介'), d('intro') || L('intro-empty', '该用户暂未填写认证简介'), !d('intro'));
		if (d('granted')) addRow(L('granted', '认证时间'), d('granted'));
		addRow(L('expire', '有效期至'), d('expire') || L('permanent', '永久有效'));
		box.appendChild(rows);
		// 底部：关闭（左）+ 查看个人主页（右）
		var foot = lvEl('div', 'lv-dir-modal-foot');
		var cancel = lvEl('button', 'btn btn-outline-secondary btn-sm', L('close', '关闭'));
		cancel.type = 'button';
		cancel.addEventListener('click', closeDirDetail);
		foot.appendChild(cancel);
		if (d('profile')) {
			var profile = lvEl('a', 'btn btn-primary btn-sm');
			profile.href = d('profile');
			profile.appendChild(lvEl('i', 'ti ti-user me-1'));
			profile.appendChild(document.createTextNode(L('profile', '查看个人主页')));
			foot.appendChild(profile);
		}
		box.appendChild(foot);
		overlay.appendChild(box);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) closeDirDetail(); });
		document.body.appendChild(overlay);
		lvDirModal = overlay;
		lvDirPrevOverflow = document.body.style.overflow || '';
		document.body.style.overflow = 'hidden';
		document.addEventListener('keydown', lvDirKeydown, true);
		closeBtn.focus();
	};
	document.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		var card = e.target && e.target.closest ? e.target.closest('[data-lv-dir-card]') : null;
		if (!card || !card.closest(CONTAINER_SEL)) return;
		e.preventDefault();
		openDirDetail(card);
	});
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Enter' && e.key !== ' ') return;
		var card = e.target && e.target.closest ? e.target.closest('[data-lv-dir-card]') : null;
		if (!card || e.target !== card) return;
		e.preventDefault();
		openDirDetail(card);
	});
})();
