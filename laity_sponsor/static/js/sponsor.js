(function () {
	'use strict';
	// 赞助（项目收支）：赞助我们弹窗（微信收款码 + 登记）+ 后台无刷新（含收款码上传）。
	// 核心 XN.confirm 回调式；核心 message() code 为字符串 "0"，必须 parseInt 判断。
	var cfg = window.LaitySponsorConfig || {};
	var S = cfg.strings || {};
	var CONTAINER_SEL = '.laity-sponsor-admin';

	// 安全 DOM 构建：文案只进 textContent/createTextNode，不拼 HTML 字符串
	var mk = function (tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) el.className = cls;
		if (text != null) el.appendChild(document.createTextNode(text));
		return el;
	};
	var icon = function (cls, style) {
		var el = mk('i', cls);
		if (style) el.setAttribute('style', style);
		return el;
	};
	// 按钮 loading：保存原有子节点，spinner 用 createElement 构建，恢复时原样放回
	var setBtnLoading = function (btn, text) {
		if (!btn) return function () {};
		var original = Array.prototype.slice.call(btn.childNodes);
		var spinner = mk('span', 'spinner-border spinner-border-sm me-1');
		spinner.setAttribute('role', 'status');
		spinner.setAttribute('aria-hidden', 'true');
		btn.replaceChildren(spinner, document.createTextNode(text || ''));
		var restored = false;
		return function (savedText) {
			if (restored) return;
			if (savedText) {
				btn.replaceChildren(document.createTextNode(savedText));
				setTimeout(function () {
					restored = true;
					btn.replaceChildren.apply(btn, original);
				}, 1600);
			} else {
				restored = true;
				btn.replaceChildren.apply(btn, original);
			}
		};
	};

	var toast = function (msg, type) {
		var ok = type === 'success';
		var el = document.createElement('div');
		el.setAttribute('role', 'status');
		el.style.cssText = 'position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:2300;'
			+ 'max-width:min(92vw,353px);padding:.48rem .81rem;border-radius:999px;color:#fff;'
			+ 'font-size:.67rem;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.25);'
			+ 'background:' + (ok ? '#198754' : '#dc3545') + ';';
		el.appendChild(icon('ti ' + (ok ? 'ti-circle-check' : 'ti-alert-triangle'), 'margin-right:.42rem'));
		el.appendChild(document.createTextNode(msg));
		document.body.appendChild(el);
		setTimeout(function () {
			el.style.transition = 'opacity .3s'; el.style.opacity = '0';
			setTimeout(function () { el.remove(); }, 320);
		}, 2800);
	};


	/* ================= 捐助跑马灯（始终滚动，同一条同一时刻只出现一次） =================
	   服务端只输出一份。v1.2.1 为防重复，内容宽度 <= 容器时静态不滚，
	   记录少时（常见 1-2 条）看起来就是「跑马灯不跑」——v1.3.2 改为
	   只要开启且有 >=1 条就始终滚动：单组周期宽度
	   period = max(内容宽, 容器宽 + 最宽一条 + 间距)，不足部分补尾部
	   空白，复制组只在可视区外衔接，同一条不会同时在左右两边出现。
	   局部刷新（htmx 等）换入的新节点、隐藏时测量为 0 的节点，
	   靠 MutationObserver / IntersectionObserver / htmx 事件补初始化，
	   已在滚动且尺寸未变的节点不重复重绑、不从头跳。 */
	var marqueeReduced = function () {
		return !!(window.matchMedia
			&& window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	};
	var initMarquee = function (box) {
		var track = box.querySelector('.ls-marquee-track');
		var group = box.querySelector('.ls-marquee-group:not(.ls-marquee-clone)');
		if (!track || !group) return;
		if (!group.querySelector('.ls-marquee-item')) return;
		var speed = parseFloat(box.getAttribute('data-ls-marquee-speed')) || 42;
		if (speed <= 0) speed = 42;
		if (marqueeReduced()) {
			track.querySelectorAll('.ls-marquee-clone').forEach(function (n) { n.remove(); });
			track.classList.remove('ls-marquee-anim');
			group.style.removeProperty('width');
			box.classList.add('ls-marquee-static');
			box.removeAttribute('data-ls-marquee-sig');
			return;
		}
		// 先量自然宽度：临时去掉上次补的组宽（同步执行不触发绘制）；
		// 不摘动画类，位移不影响宽度测量，摘了再加会让动画从头跳
		group.style.removeProperty('width');
		var boxW = box.clientWidth;
		var groupW = group.getBoundingClientRect().width;
		if (!boxW || !groupW) {
			// 隐藏/未布局时量到 0：恢复旧组宽先不静态定格，等可见时补初始化
			var oldPeriod = box.getAttribute('data-ls-marquee-period');
			if (oldPeriod) group.style.width = oldPeriod + 'px';
			box.removeAttribute('data-ls-marquee-sig');
			return;
		}
		var widest = 0;
		group.querySelectorAll('.ls-marquee-item').forEach(function (item) {
			widest = Math.max(widest, item.getBoundingClientRect().width);
		});
		// 周期必须 > 容器宽 + 最宽一条，复制组进入右边缘时，
		// 原组同一条已完全退出左边缘，任一时刻不双显
		var period = Math.max(groupW, boxW + widest + 48);
		var sig = Math.round(period) + '|' + Math.round(boxW) + '|' + speed;
		var clone = track.querySelector('.ls-marquee-clone');
		if (box.getAttribute('data-ls-marquee-sig') === sig && clone) {
			group.style.width = period + 'px';
			track.classList.add('ls-marquee-anim');
			return;
		}
		box.classList.remove('ls-marquee-static');
		if (clone) clone.remove();
		group.style.width = period + 'px';
		clone = group.cloneNode(true);
		clone.classList.add('ls-marquee-clone');
		clone.setAttribute('aria-hidden', 'true');
		track.appendChild(clone);
		track.style.setProperty('--ls-marquee-shift', '-' + period + 'px');
		track.style.setProperty('--ls-marquee-dur', (period / speed) + 's');
		box.setAttribute('data-ls-marquee-sig', sig);
		box.setAttribute('data-ls-marquee-period', String(Math.round(period)));
		// 强制回流后加动画类，保证重算时从头衔接
		void track.offsetWidth;
		track.classList.add('ls-marquee-anim');
	};
	var initAllMarquees = function () {
		document.querySelectorAll('[data-ls-marquee]').forEach(initMarquee);
	};
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAllMarquees);
	} else initAllMarquees();
	// 字体/图片加载完宽度可能变，补一次测量（尺寸未变时不会重启）
	window.addEventListener('load', initAllMarquees);
	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(initAllMarquees);
	}
	var marqueeResizeTimer = null;
	window.addEventListener('resize', function () {
		clearTimeout(marqueeResizeTimer);
		marqueeResizeTimer = setTimeout(initAllMarquees, 150);
	});
	// htmx 局部刷新换入的新首页卡：脚本不会重跑，靠事件补初始化
	['htmx:afterSwap', 'htmx:afterSettle', 'htmx:load'].forEach(function (ev) {
		document.addEventListener(ev, initAllMarquees);
	});
	// 其他无刷新换内容（非 htmx）：观察新增节点里有没有跑马灯
	if (window.MutationObserver && document.body) {
		var marqueeMoTimer = null;
		new MutationObserver(function (mutations) {
			for (var i = 0; i < mutations.length; i++) {
				var added = mutations[i].addedNodes;
				for (var j = 0; j < added.length; j++) {
					var n = added[j];
					if (n.nodeType !== 1) continue;
					if ((n.hasAttribute && n.hasAttribute('data-ls-marquee'))
						|| (n.querySelector && n.querySelector('[data-ls-marquee]'))) {
						clearTimeout(marqueeMoTimer);
						marqueeMoTimer = setTimeout(initAllMarquees, 30);
						return;
					}
				}
			}
		}).observe(document.body, { childList: true, subtree: true });
	}
	// 隐藏时量到 0 的，等进入可视区再补初始化；离屏暂停省电
	if (window.IntersectionObserver) {
		var marqueeIO = new IntersectionObserver(function (entries) {
			entries.forEach(function (en) {
				var track = en.target.querySelector('.ls-marquee-track');
				if (en.isIntersecting) {
					initMarquee(en.target);
					if (track) track.classList.remove('ls-marquee-paused');
				} else if (track) {
					track.classList.add('ls-marquee-paused');
				}
			});
		}, { threshold: 0.01 });
		var observeMarquees = function () {
			document.querySelectorAll('[data-ls-marquee]').forEach(function (box) {
				if (!box.getAttribute('data-ls-marquee-observed')) {
					box.setAttribute('data-ls-marquee-observed', '1');
					marqueeIO.observe(box);
				}
			});
		};
		observeMarquees();
		document.addEventListener('DOMContentLoaded', observeMarquees);
		['htmx:afterSwap', 'htmx:afterSettle'].forEach(function (ev) {
			document.addEventListener(ev, observeMarquees);
		});
		if (window.MutationObserver && document.body) {
			new MutationObserver(observeMarquees)
				.observe(document.body, { childList: true, subtree: true });
		}
	}
	// 页面切后台暂停，回前台继续（不重置进度）
	document.addEventListener('visibilitychange', function () {
		document.querySelectorAll('.ls-marquee-track').forEach(function (track) {
			track.classList.toggle('ls-marquee-hidden-paused', document.hidden);
		});
	});
	if (window.matchMedia) {
		var marqueeMq = window.matchMedia('(prefers-reduced-motion: reduce)');
		if (marqueeMq.addEventListener) marqueeMq.addEventListener('change', initAllMarquees);
	}

	/* ================= 赞助弹窗 ================= */
	var modalEl = null;
	var closeModal = function () {
		if (modalEl) { modalEl.remove(); modalEl = null; document.body.style.overflow = ''; }
	};
	var openModal = function (btn) {
		if (!cfg.panelUrl) { toast(S.loadFailed || '', 'danger'); return; }
		btn.disabled = true;
		fetch(cfg.panelUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				btn.disabled = false;
				if (!res || parseInt(res.code, 10) !== 0) {
					toast((res && res.message) || S.loadFailed || '', 'danger');
					return;
				}
				buildModal(res);
			})
			.catch(function () { btn.disabled = false; toast(S.loadFailed || '', 'danger'); });
	};
	var buildModal = function (panel) {
		closeModal();
		var overlay = mk('div', 'ls-modal-overlay');
		var modal = mk('div', 'ls-modal');
		modal.setAttribute('role', 'dialog');
		modal.setAttribute('aria-modal', 'true');
		overlay.appendChild(modal);

		var head = mk('div', 'ls-modal-head');
		var headIcon = mk('span', 'ls-modal-icon');
		headIcon.appendChild(icon('ti ti-gift'));
		head.appendChild(headIcon);
		head.appendChild(mk('strong', '', S.sponsorUs || ''));
		var closeBtn = mk('button', 'btn-close ls-modal-close');
		closeBtn.setAttribute('type', 'button');
		closeBtn.setAttribute('aria-label', 'Close');
		head.appendChild(closeBtn);
		modal.appendChild(head);

		var bodyEl = mk('div', 'ls-modal-body');
		if (panel.wechat_qr) {
			var qrBox = mk('div');
			var method = mk('div', 'ls-qr-method');
			method.appendChild(icon('ti ti-brand-wechat'));
			method.appendChild(document.createTextNode(S.wechat || ''));
			qrBox.appendChild(method);
			var qrImg = mk('img', 'ls-qr-img');
			qrImg.setAttribute('data-ls-qr', '');
			qrImg.setAttribute('src', panel.wechat_qr);
			qrImg.setAttribute('alt', '');
			qrImg.setAttribute('referrerpolicy', 'no-referrer');
			qrBox.appendChild(qrImg);
			qrBox.appendChild(mk('p', 'ls-pay-note', panel.pay_note || ''));
			bodyEl.appendChild(qrBox);
		} else {
			var noQr = mk('div', 'ls-no-qr');
			noQr.appendChild(icon('ti ti-qrcode'));
			noQr.appendChild(document.createTextNode(S.noQr || ''));
			bodyEl.appendChild(noQr);
		}
		if (panel.allow_register) {
			var proofRequired = panel.proof_mode === 'required';
			var register = mk('div', 'ls-register');
			register.appendChild(mk('div', 'ls-register-title', S.registerTitle || ''));
			register.appendChild(mk('div', 'ls-register-note', S.registerNote || ''));
			var row = mk('div', 'row g-2');
			var field = function (colCls, labelText, input) {
				var col = mk('div', colCls);
				col.appendChild(mk('label', 'form-label', labelText));
				col.appendChild(input);
				return col;
			};
			var textInput = function (dataAttr, placeholder) {
				var input = mk('input', 'form-control');
				input.setAttribute('type', 'text');
				input.setAttribute(dataAttr, '');
				input.setAttribute('placeholder', placeholder || '');
				return input;
			};
			var nicknameInput = textInput('data-ls-nickname', S.nicknamePh);
			nicknameInput.setAttribute('maxlength', '30');
			nicknameInput.setAttribute('value', '');
			row.appendChild(field('col-6', S.nickname || '', nicknameInput));
			var amountInput = textInput('data-ls-amount', S.amountPh);
			amountInput.setAttribute('inputmode', 'decimal');
			row.appendChild(field('col-6', S.amountYuan || '', amountInput));
			var messageInput = textInput('data-ls-message', S.messagePh);
			messageInput.setAttribute('maxlength', String(panel.message_max || 60));
			row.appendChild(field('col-12', S.message || '', messageInput));

			var proofCol = mk('div', 'col-12');
			proofCol.appendChild(mk('label', 'form-label',
				proofRequired ? (S.proofRequiredLabel || '') : (S.proofOptional || '')));
			var proofBox = mk('div', 'ls-proof-upload');
			proofBox.setAttribute('data-ls-proof-box', '');
			var choose = mk('label', 'ls-proof-choose');
			choose.appendChild(icon('ti ti-photo-up'));
			choose.appendChild(mk('span', '', S.proofChoose || ''));
			var proofFileInput = mk('input', 'd-none');
			proofFileInput.setAttribute('type', 'file');
			proofFileInput.setAttribute('data-ls-proof', '');
			proofFileInput.setAttribute('accept', 'image/jpeg,image/png,image/gif,image/webp');
			choose.appendChild(proofFileInput);
			proofBox.appendChild(choose);
			var preview = mk('div', 'ls-proof-preview d-none');
			preview.setAttribute('data-ls-proof-preview', '');
			var previewImg = mk('img');
			previewImg.setAttribute('data-ls-proof-img', '');
			previewImg.setAttribute('src', '');
			previewImg.setAttribute('alt', '');
			preview.appendChild(previewImg);
			var proofName = mk('span', 'ls-proof-name');
			proofName.setAttribute('data-ls-proof-name', '');
			preview.appendChild(proofName);
			var removeBtn = mk('button', 'ls-proof-remove');
			removeBtn.setAttribute('type', 'button');
			removeBtn.setAttribute('data-ls-proof-remove', '');
			removeBtn.appendChild(icon('ti ti-trash'));
			removeBtn.appendChild(document.createTextNode(S.proofRemove || ''));
			preview.appendChild(removeBtn);
			proofBox.appendChild(preview);
			proofCol.appendChild(proofBox);
			proofCol.appendChild(mk('div', 'ls-proof-hint', S.proofHint || ''));
			row.appendChild(proofCol);
			register.appendChild(row);
			bodyEl.appendChild(register);
		}
		modal.appendChild(bodyEl);

		var foot = mk('div', 'ls-modal-foot');
		var cancelBtn = mk('button', 'btn btn-outline-secondary', S.cancel || '');
		cancelBtn.setAttribute('type', 'button');
		cancelBtn.setAttribute('data-ls-cancel', '');
		foot.appendChild(cancelBtn);
		if (panel.allow_register) {
			var submit = mk('button', 'btn btn-danger flex-fill');
			submit.setAttribute('type', 'button');
			submit.setAttribute('data-ls-submit', '');
			submit.appendChild(icon('ti ti-heart me-1'));
			submit.appendChild(document.createTextNode(S.submitRegister || ''));
			foot.appendChild(submit);
		}
		modal.appendChild(foot);

		document.body.appendChild(overlay);
		document.body.style.overflow = 'hidden';
		modalEl = overlay;

		overlay.querySelector('.ls-modal-close').addEventListener('click', closeModal);
		overlay.querySelector('[data-ls-cancel]').addEventListener('click', closeModal);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(); });

		// 支付截图：选图预览 + 校验 + 可删重选
		var proofInput = overlay.querySelector('[data-ls-proof]');
		var proofPreview = overlay.querySelector('[data-ls-proof-preview]');
		var proofChoose = overlay.querySelector('.ls-proof-choose');
		if (proofInput) {
			proofInput.addEventListener('change', function () {
				var file = proofInput.files && proofInput.files[0];
				if (!file) return;
				if (file.size > 5 * 1024 * 1024) {
					toast(S.errProofSize || '', 'danger');
					proofInput.value = '';
					return;
				}
				if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) {
					toast(S.errProofType || '', 'danger');
					proofInput.value = '';
					return;
				}
				var img = overlay.querySelector('[data-ls-proof-img]');
				var nameEl = overlay.querySelector('[data-ls-proof-name]');
				if (img && window.URL && URL.createObjectURL) img.src = URL.createObjectURL(file);
				if (nameEl) nameEl.textContent = file.name;
				if (proofPreview) proofPreview.classList.remove('d-none');
				if (proofChoose) proofChoose.classList.add('d-none');
			});
			var removeProofBtn = overlay.querySelector('[data-ls-proof-remove]');
			if (removeProofBtn) removeProofBtn.addEventListener('click', function () {
				proofInput.value = '';
				if (proofPreview) proofPreview.classList.add('d-none');
				if (proofChoose) proofChoose.classList.remove('d-none');
			});
		}

		var submitBtn = overlay.querySelector('[data-ls-submit]');
		if (submitBtn) {
			submitBtn.addEventListener('click', function () {
				// 提交时从可见控件直接读值，逐字段组装请求体
				var nickname = overlay.querySelector('[data-ls-nickname]').value.trim();
				var amount = overlay.querySelector('[data-ls-amount]').value.trim();
				// 昵称默认空白，留空服务端兜底用户名/匿名，不拦截
				if (!/^\d{1,9}(\.\d{1,2})?$/.test(amount.replace(/,/g, '')) || parseFloat(amount) <= 0) {
					toast(S.errAmount || '', 'danger'); return;
				}
				var proofFile = proofInput && proofInput.files && proofInput.files[0];
				if (panel.proof_mode === 'required' && !proofFile) {
					toast(S.errProofRequired || '', 'danger'); return;
				}
				var body = new FormData();
				body.append('op', 'register');
				body.append('nickname', nickname);
				body.append('amount', amount);
				body.append('pay_method', 'wechat');
				body.append('message', overlay.querySelector('[data-ls-message]').value.trim());
				body.append('idem_key', panel.idem_key || '');
				body.append('csrf_token', panel.csrf_token || '');
				if (proofFile) body.append('proof_image', proofFile);
				submitBtn.disabled = true;
				var restoreBtn = setBtnLoading(submitBtn, S.sending || '');
				fetch(cfg.sendUrl, {
					method: 'POST', body: body, credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
				}).then(function (r) {
					return r.text().then(function (text) {
						try { return JSON.parse(text); }
						catch (err) { throw new Error(S.loadFailed || 'error'); }
					});
				}).then(function (res) {
					if (!res || parseInt(res.code, 10) !== 0) {
						toast((res && res.message) || S.loadFailed || '', 'danger');
						submitBtn.disabled = false;
						restoreBtn('');
						return;
					}
					closeModal();
					toast(res.message || '', 'success');
				}).catch(function (err) {
					toast((err && err.message) || S.loadFailed || '', 'danger');
					submitBtn.disabled = false;
					restoreBtn('');
				});
			});
		}
	};

	document.addEventListener('click', function (e) {
		var open = e.target && e.target.closest ? e.target.closest('[data-laity-sponsor-open]') : null;
		if (open) { e.preventDefault(); openModal(open); }
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { closeModal(); closeProofLightbox(); }
	});

	/* ================= 后台支付截图放大（无刷新） ================= */
	var proofLightboxEl = null;
	var closeProofLightbox = function () {
		if (proofLightboxEl) {
			proofLightboxEl.remove();
			proofLightboxEl = null;
			if (!modalEl) document.body.style.overflow = '';
		}
	};
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-ls-proof-open]') : null;
		if (!btn) return;
		e.preventDefault();
		closeProofLightbox();
		var overlay = mk('div', 'ls-proof-lightbox');
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		var card = mk('div', 'ls-proof-lightbox-card');
		var head = mk('div', 'ls-proof-lightbox-head');
		var title = mk('strong');
		title.appendChild(icon('ti ti-photo'));
		title.appendChild(document.createTextNode(S.proofView || ''));
		head.appendChild(title);
		var closeBtn = mk('button', 'btn-close');
		closeBtn.setAttribute('type', 'button');
		closeBtn.setAttribute('data-ls-proof-close', '');
		closeBtn.setAttribute('aria-label', 'Close');
		head.appendChild(closeBtn);
		card.appendChild(head);
		var img = mk('img');
		img.setAttribute('src', btn.getAttribute('data-ls-proof-open') || '');
		img.setAttribute('alt', '');
		card.appendChild(img);
		overlay.appendChild(card);
		document.body.appendChild(overlay);
		document.body.style.overflow = 'hidden';
		proofLightboxEl = overlay;
		overlay.addEventListener('click', function (ev) {
			if (ev.target === overlay || ev.target.closest('[data-ls-proof-close]')) {
				closeProofLightbox();
			}
		});
	});

	/* ================= 后台无刷新 ================= */
	var navSeq = 0;
	var partialLoad = function (url, push, fallbackOnError) {
		var container = document.querySelector(CONTAINER_SEL);
		if (!container) { window.location.href = url; return Promise.resolve(false); }
		var seq = ++navSeq;
		var scrollY = window.scrollY || window.pageYOffset || 0;
		container.classList.add('loading');
		container.setAttribute('aria-busy', 'true');
		return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html', 'X-Laity-Partial': '1' } })
			.then(function (r) { return r.text(); }).then(function (html) {
				if (seq !== navSeq) return false;
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.querySelector(CONTAINER_SEL);
				if (!fresh) { window.location.href = url; return false; }
				if (doc.title) document.title = doc.title;
				container.replaceChildren.apply(container,
					Array.prototype.map.call(fresh.childNodes, function (node) {
						return document.importNode(node, true);
					}));
				container.classList.remove('loading');
				container.removeAttribute('aria-busy');
				if (push) {
					try {
						if (new URL(url, window.location.href).href !== window.location.href) {
							window.history.pushState({ laitySponsor: true }, '', url);
						}
					} catch (err) { /* 地址栏同步失败不影响内容 */ }
				}
				window.scrollTo(0, scrollY);
				return true;
			}).catch(function () {
				if (seq !== navSeq) return false;
				container.classList.remove('loading');
				container.removeAttribute('aria-busy');
				if (fallbackOnError) { window.location.href = url; return false; }
				toast(S.loadFailed || '', 'danger');
				return false;
			});
	};
	window.addEventListener('popstate', function () {
		if (document.querySelector(CONTAINER_SEL)) partialLoad(window.location.href, false);
	});
	var applySaveResult = function (form, res) {
		if (!res.values) return;
		Object.keys(res.values).forEach(function (name) {
			form.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
				if (el.type === 'checkbox') el.checked = String(res.values[name]) === '1';
				else if (el.type !== 'hidden') el.value = res.values[name];
			});
		});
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
		var isSave = form.hasAttribute('data-laity-sponsor-ajax-save');
		var btn = submitter || form.querySelector('button[type="submit"]');
		form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
		var restoreBtn = setBtnLoading(btn, S.sending || '');
		var restore = function (savedText) {
			form.removeAttribute('data-laity-submitting');
			form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = false; });
			restoreBtn(savedText || '');
		};
		fetch(form.getAttribute('action') || window.location.href, {
			method: 'POST', body: new FormData(form), credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		}).then(function (r) {
			return r.text().then(function (text) {
				try { return JSON.parse(text); }
				catch (err) { throw new Error(S.loadFailed || 'error'); }
			});
		}).then(function (res) {
			if (!res || parseInt(res.code, 10) !== 0) {
				toast((res && res.message) || S.loadFailed || '', 'danger');
				restore('');
				return;
			}
			if (isSave) {
				applySaveResult(form, res);
				toast(res.message || '', 'success');
				restore(res.message || '');
				return;
			}
			toast(res.message || '', 'success');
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
			toast((err && err.message) || S.loadFailed || '', 'danger');
			restore('');
		});
	};
	// 收款码上传：选图即预览 + 文件名 + 大小校验（提交仍走下方无刷新表单处理）
	document.addEventListener('change', function (e) {
		var input = e.target;
		if (!input || !input.hasAttribute || !input.hasAttribute('data-ls-qr-input')) return;
		var file = input.files && input.files[0];
		var form = input.closest('form');
		var nameEl = form ? form.querySelector('[data-ls-qr-filename]') : null;
		if (!file) { if (nameEl) nameEl.textContent = ''; return; }
		if (file.size > 5 * 1024 * 1024) {
			toast(S.errQrSize || '', 'danger');
			input.value = '';
			if (nameEl) nameEl.textContent = '';
			return;
		}
		if (nameEl) nameEl.textContent = file.name;
		var box = input.closest('.ls-qr-upload');
		var img = box ? box.querySelector('[data-ls-qr-preview]') : null;
		var empty = box ? box.querySelector('[data-ls-qr-empty]') : null;
		if (img && window.URL && URL.createObjectURL) {
			img.src = URL.createObjectURL(file);
			img.classList.remove('d-none');
			if (empty) empty.classList.add('d-none');
		}
	});
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || form.tagName !== 'FORM' || !form.closest(CONTAINER_SEL)) return;
		e.preventDefault();
		e.stopPropagation();
		if (form.hasAttribute('data-ls-qr-upload-form')) {
			var qrInput = form.querySelector('[data-ls-qr-input]');
			if (!qrInput || !qrInput.files || !qrInput.files.length) {
				toast(S.errQrNoFile || '', 'danger');
				return;
			}
		}
		if (form.checkValidity && !form.checkValidity()) { form.reportValidity(); return; }
		var method = (form.getAttribute('method') || 'get').toLowerCase();
		if (method === 'get') { partialLoad(buildGetUrl(form), true); return; }
		var confirmMsg = form.getAttribute('data-laity-sponsor-confirm');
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
		if (href.indexOf('laity_sponsor') === -1 && !link.hasAttribute('data-laity-sponsor-partial')) return;
		var url;
		try { url = new URL(href, window.location.href); } catch (err) { return; }
		if (url.origin !== window.location.origin) return;
		e.preventDefault();
		e.stopPropagation();
		var tabList = link.closest('.ls-admin-tabs');
		if (tabList && link.classList.contains('nav-link')) {
			tabList.querySelectorAll('.nav-link.active').forEach(function (a) { a.classList.remove('active'); });
			link.classList.add('active');
		}
		partialLoad(url.href, true);
	}, true);
})();
