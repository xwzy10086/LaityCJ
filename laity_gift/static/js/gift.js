(function () {
	'use strict';
	// 礼物打赏：礼物中心送礼 + 五种全屏特效 + 礼物中心/后台无刷新。
	// 核心 XN.confirm 回调式；核心 message() code 为字符串 "0"，必须 parseInt 判断。
	var CONTAINER_SEL = '.laity-gift-page, .laity-gift-admin';
	var cfg = window.LaityGiftConfig || {};
	// 礼物插画目录：由本脚本自身 URL 推导（.../static/js/gift.js -> .../static/art/）
	var artBase = (function () {
		var src = (document.currentScript && document.currentScript.src) || '';
		if (!src) { var tags = document.querySelectorAll('script[src*="laity_gift/static/js/gift.js"]'); if (tags.length) src = tags[tags.length - 1].src; }
		return src ? src.replace(/\/js\/gift\.js.*$/, '/art/') : 'plugin/laity_gift/static/art/';
	})();
	var ART_EFFECTS = { flower: 1, candy: 1, car: 1, plane: 1, carnival: 1 };
	var artEl = function (effect, icon, cls) {
		if (ART_EFFECTS[effect]) {
			var img = document.createElement('img');
			img.className = cls; img.alt = ''; img.decoding = 'async'; img.src = artBase + effect + '.svg?v=1.0.15';
			return img;
		}
		var span = document.createElement('span'); span.className = cls + ' lg-gift-art-text';
		span.textContent = icon || ''; return span;
	};
	var iconEl = function (cls, style) {
		var i = document.createElement('i');
		i.className = cls;
		if (style) i.style.cssText = style;
		return i;
	};
	var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	// 预加载五张礼物插画（小 SVG），避免首次打开弹窗/播特效时解码卡顿
	var artPreloaded = false;
	var preloadArt = function () {
		if (artPreloaded) return; artPreloaded = true;
		Object.keys(ART_EFFECTS).forEach(function (e) { var i = new Image(); i.decoding = 'async'; i.src = artBase + e + '.svg?v=1.0.15'; });
	};
	if (window.requestIdleCallback) requestIdleCallback(preloadArt, { timeout: 2500 });
	else setTimeout(preloadArt, 1200);
	document.addEventListener('touchstart', preloadArt, { passive: true, once: true });

	var toast = function (msg, type) {
		var ok = type === 'success';
		var el = document.createElement('div');
		el.setAttribute('role', 'status');
		el.style.cssText = 'position:fixed;top:18px;left:50%;transform:translateX(-50%);z-index:2200;'
			+ 'max-width:min(92vw,480px);padding:.65rem 1.1rem;border-radius:999px;color:#fff;'
			+ 'font-size:.92rem;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.25);'
			+ 'background:' + (ok ? '#198754' : '#dc3545') + ';';
		el.appendChild(iconEl('ti ' + (ok ? 'ti-circle-check' : 'ti-alert-triangle'), 'margin-right:.4rem'));
		el.appendChild(document.createTextNode(msg));
		document.body.appendChild(el);
		setTimeout(function () {
			el.style.transition = 'opacity .3s'; el.style.opacity = '0';
			setTimeout(function () { el.remove(); }, 320);
		}, 2600);
	};

	/* ================= 全屏特效引擎（canvas 粒子 + DOM 主视觉） ================= */
	var fxCleanup = null;
	var playEffect = function (effect, opts) {
		opts = opts || {};
		var qty = Math.max(1, parseInt(opts.qty, 10) || 1);
		var icon = opts.icon || '';
		var name = opts.name || '礼物';
		if (fxCleanup) fxCleanup();
		var overlay = document.createElement('div');
		overlay.className = 'laity-gift-fx';
		overlay.setAttribute('aria-hidden', 'true');
		var canvas = document.createElement('canvas');
		overlay.appendChild(canvas);
		var banner = document.createElement('div');
		banner.className = 'lg-fx-banner';
		var main = document.createElement('span');
		main.className = 'lg-fx-banner-main';
		main.appendChild(artEl(effect, icon, 'lg-fx-banner-art'));
		main.appendChild(document.createTextNode(name + (qty > 1 ? ' x' + qty : '')));
		banner.appendChild(main);
		if (opts.sub) {
			var sub = document.createElement('div');
			sub.className = 'lg-fx-banner-sub';
			sub.textContent = opts.sub;
			banner.appendChild(sub);
		}
		overlay.appendChild(banner);
		var skip = document.createElement('button');
		skip.type = 'button';
		skip.className = 'lg-fx-skip';
		skip.textContent = '跳过特效';
		overlay.appendChild(skip);
		document.body.appendChild(overlay);

		var raf = 0, timer = 0, stopped = false;
		var cleanup = function () {
			if (stopped) return;
			stopped = true;
			if (raf) cancelAnimationFrame(raf);
			if (timer) clearTimeout(timer);
			document.removeEventListener('keydown', onKey);
			overlay.style.transition = 'opacity .35s';
			overlay.style.opacity = '0';
			setTimeout(function () { overlay.remove(); }, 360);
			if (fxCleanup === cleanup) fxCleanup = null;
		};
		var onKey = function (e) { if (e.key === 'Escape') cleanup(); };
		skip.addEventListener('click', cleanup);
		document.addEventListener('keydown', onKey);
		fxCleanup = cleanup;

		if (reducedMotion || effect === 'none' || !effect) {
			timer = setTimeout(cleanup, 1800);
			return cleanup;
		}

		var dpr = Math.min(window.devicePixelRatio || 1, 1.5); // 限制画布分辨率，防手机填充率卡顿
		var W = window.innerWidth, H = window.innerHeight;
		canvas.width = W * dpr; canvas.height = H * dpr;
		var ctx = canvas.getContext('2d');
		ctx.scale(dpr, dpr);
		var rand = function (a, b) { return a + Math.random() * (b - a); };
		var pick = function (arr) { return arr[Math.floor(Math.random() * arr.length)]; };
		var boost = Math.min(2.2, 1 + Math.log10(qty) * 0.55); // 数量越多粒子越密
		var MAX_PARTICLES = W < 576 ? 130 : 240; // 粒子上限，防低端机掉帧
		var particles = [];
		var vehicle = null;
		var duration = 3400;
		var start = performance.now();

		if (effect === 'flower' || effect === 'candy') {
			var hero = document.createElement('div');
			hero.className = 'lg-fx-hero lg-fx-hero-' + effect;
			hero.appendChild(artEl(effect, icon, 'lg-fx-hero-art'));
			overlay.appendChild(hero);
		}
		if (effect === 'car' || effect === 'plane') {
			vehicle = document.createElement('div');
			vehicle.className = 'lg-fx-vehicle lg-fx-vehicle-' + effect;
			vehicle.appendChild(artEl(effect, icon, 'lg-fx-vehicle-art'));
			overlay.appendChild(vehicle);
			duration = 3000;
		}
		if (effect === 'carnival') {
			var wheel = document.createElement('div');
			wheel.className = 'lg-fx-wheel';
			wheel.appendChild(artEl('carnival', icon, 'lg-fx-wheel-art'));
			overlay.appendChild(wheel);
			duration = 4600;
		}

		var vehiclePos = function (elapsed) {
			var p = Math.min(1, elapsed / (duration - 500));
			var ease = p < .5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2;
			if (effect === 'car') return { x: -460 + (W + 920) * ease, y: H * 0.62 };
			return { x: -460 + (W + 920) * ease, y: H * 0.72 - (H * 0.58) * ease };
		};
		var spawn = function (t) {
			if (particles.length >= MAX_PARTICLES) return;
			var i, n;
			if (effect === 'flower') {
				n = Math.max(1, Math.round(1.4 * boost));
				for (i = 0; i < n; i++) particles.push({
					kind: 'petal', x: rand(0, W), y: rand(-40, -10), vx: rand(-.5, .5), vy: rand(1.4, 3.2),
					size: rand(7, 16), rot: rand(0, 6.28), vr: rand(-.06, .06), sway: rand(0, 6.28),
					color: pick(['#ffb7d5', '#ff8fab', '#ffc2d4', '#ff5d8f', '#ffe5ec', '#f9a8d4'])
				});
			} else if (effect === 'candy') {
				n = Math.max(1, Math.round(2 * boost));
				for (i = 0; i < n; i++) particles.push({
					kind: 'bubble', x: rand(0, W), y: H + rand(10, 50), vx: rand(-.4, .4), vy: rand(-2.6, -1.2),
					size: rand(6, 22), sway: rand(0, 6.28),
					color: pick(['255,107,171', '116,192,252', '255,209,102', '177,151,252', '99,230,190'])
				});
				if (Math.random() < .5) particles.push({
					kind: 'star', x: rand(0, W), y: rand(-40, -16), vy: rand(1.6, 3),
					size: rand(7, 15), rot: rand(0, 6.28), vr: rand(-.08, .08), sway: rand(0, 6.28),
					color: pick(['#ffd166', '#ff6bab', '#4dabf7', '#69db7c'])
				});
			} else if (effect === 'car' && vehicle) {
				var vp = vehiclePos(t);
				for (i = 0; i < 1; i++) particles.push({
					kind: 'puff', x: vp.x + 14, y: vp.y + rand(52, 72),
					vx: rand(-3.4, -1.6), vy: rand(-.5, .2), size: rand(8, 20), life: 1
				});
				particles.push({
					kind: 'line', x: W + 40, y: rand(H * .45, H * .92), vx: rand(-26, -16),
					len: rand(50, 140), color: pick(['#ffd166', '#74c0fc', '#ffffff'])
				});
			} else if (effect === 'plane' && vehicle) {
				var vp2 = vehiclePos(t);
				for (i = 0; i < 1; i++) particles.push({
					kind: 'cloud', x: vp2.x + rand(0, 30), y: vp2.y + rand(38, 62),
					vx: rand(-1.6, -.6), vy: rand(.1, .5), size: rand(14, 34), life: 1
				});
			} else if (effect === 'carnival') {
				if (Math.random() < .16 * boost) {
					var cx = rand(W * .12, W * .88), cy = rand(H * .1, H * .45);
					var hue = Math.floor(rand(0, 360));
					for (i = 0; i < 34; i++) {
						var ang = (i / 34) * Math.PI * 2, sp = rand(2.2, 6.4);
						particles.push({
							kind: 'spark', x: cx, y: cy, vx: Math.cos(ang) * sp, vy: Math.sin(ang) * sp,
							size: rand(1.8, 3.4), life: 1, color: 'hsl(' + (hue + rand(-24, 24)) + ',95%,64%)'
						});
					}
				}
				n = Math.max(1, Math.round(3 * boost));
				for (i = 0; i < n; i++) particles.push({
					kind: 'confetti', x: rand(0, W), y: rand(-30, -8), vx: rand(-1, 1), vy: rand(2, 4.2),
					w: rand(5, 10), h: rand(8, 15), rot: rand(0, 6.28), vr: rand(-.16, .16),
					color: pick(['#ff6bab', '#ffd166', '#4dabf7', '#69db7c', '#b197fc', '#ffa94d'])
				});
			}
		};

		var frame = function (now) {
			if (stopped) return;
			if (document.hidden) { raf = requestAnimationFrame(frame); return; }
			var elapsed = now - start;
			ctx.clearRect(0, 0, W, H);
			if (elapsed < duration - 700) spawn(elapsed);
			if (vehicle) {
				var pos = vehiclePos(elapsed);
				vehicle.style.left = '0';
				vehicle.style.top = '0';
				if (effect === 'car') {
					var bounce = Math.abs(Math.sin(elapsed / 90)) * 5;
					vehicle.style.transform = 'translate3d(' + pos.x + 'px,' + (pos.y - bounce) + 'px,0)';
				} else {
					var y2 = pos.y + Math.sin(elapsed / 240) * 12;
					vehicle.style.transform = 'translate3d(' + pos.x + 'px,' + y2 + 'px,0) rotate(-14deg)';
				}
			}
			particles = particles.filter(function (pt) {
				pt.sway = (pt.sway || 0) + 0.03;
				if (pt.kind === 'petal') {
					pt.x += pt.vx + Math.sin(pt.sway) * 1.1; pt.y += pt.vy; pt.rot += pt.vr;
					ctx.save(); ctx.translate(pt.x, pt.y); ctx.rotate(pt.rot);
					ctx.fillStyle = pt.color; ctx.globalAlpha = .92;
					ctx.beginPath(); ctx.ellipse(0, 0, pt.size, pt.size * .55, 0, 0, Math.PI * 2); ctx.fill();
					ctx.restore();
					return pt.y < H + 30;
				}
				if (pt.kind === 'bubble') {
					pt.x += pt.vx + Math.sin(pt.sway) * .7; pt.y += pt.vy;
					ctx.beginPath(); ctx.arc(pt.x, pt.y, pt.size, 0, Math.PI * 2);
					ctx.fillStyle = 'rgba(' + pt.color + ',.22)'; ctx.fill();
					ctx.strokeStyle = 'rgba(' + pt.color + ',.75)'; ctx.lineWidth = 1.6; ctx.stroke();
					ctx.beginPath(); ctx.arc(pt.x - pt.size * .35, pt.y - pt.size * .35, pt.size * .22, 0, Math.PI * 2);
					ctx.fillStyle = 'rgba(255,255,255,.75)'; ctx.fill();
					return pt.y > -40;
				}
				if (pt.kind === 'star') {
					pt.x += Math.sin(pt.sway) * 1.2; pt.y += pt.vy; pt.rot += pt.vr;
					ctx.save(); ctx.translate(pt.x, pt.y); ctx.rotate(pt.rot);
					ctx.fillStyle = pt.color; ctx.beginPath();
					for (var si = 0; si < 10; si++) {
						var sr = si % 2 ? pt.size * .45 : pt.size, sa = si * Math.PI / 5 - Math.PI / 2;
						if (si === 0) ctx.moveTo(Math.cos(sa) * sr, Math.sin(sa) * sr);
						else ctx.lineTo(Math.cos(sa) * sr, Math.sin(sa) * sr);
					}
					ctx.closePath(); ctx.fill(); ctx.restore();
					return pt.y < H + 50;
				}
				if (pt.kind === 'puff' || pt.kind === 'cloud') {
					pt.x += pt.vx; pt.y += pt.vy; pt.size += .55; pt.life -= .022;
					if (pt.life <= 0) return false;
					ctx.beginPath(); ctx.arc(pt.x, pt.y, pt.size, 0, Math.PI * 2);
					ctx.fillStyle = pt.kind === 'cloud'
						? 'rgba(255,255,255,' + (pt.life * .225) + ')'
						: 'rgba(160,160,175,' + (pt.life * .22) + ')';
					ctx.fill();
					return true;
				}
				if (pt.kind === 'line') {
					pt.x += pt.vx;
					ctx.strokeStyle = pt.color; ctx.globalAlpha = .65; ctx.lineWidth = 3; ctx.lineCap = 'round';
					ctx.beginPath(); ctx.moveTo(pt.x, pt.y); ctx.lineTo(pt.x + pt.len, pt.y); ctx.stroke();
					ctx.globalAlpha = 1;
					return pt.x + pt.len > -20;
				}
				if (pt.kind === 'spark') {
					pt.x += pt.vx; pt.y += pt.vy; pt.vy += .055; pt.vx *= .985; pt.life -= .016;
					if (pt.life <= 0) return false;
					ctx.globalAlpha = Math.max(0, pt.life);
					ctx.fillStyle = pt.color;
					ctx.beginPath(); ctx.arc(pt.x, pt.y, pt.size, 0, Math.PI * 2); ctx.fill();
					ctx.globalAlpha = 1;
					return true;
				}
				if (pt.kind === 'confetti') {
					pt.x += pt.vx + Math.sin(pt.sway * 2) * .8; pt.y += pt.vy; pt.rot += pt.vr;
					ctx.save(); ctx.translate(pt.x, pt.y); ctx.rotate(pt.rot);
					ctx.fillStyle = pt.color; ctx.fillRect(-pt.w / 2, -pt.h / 2, pt.w, pt.h);
					ctx.restore();
					return pt.y < H + 30;
				}
				return false;
			});
			if (elapsed < duration) raf = requestAnimationFrame(frame);
			else cleanup();
		};
		raf = requestAnimationFrame(frame);
		timer = setTimeout(cleanup, duration + 400);
		return cleanup;
	};
	window.LaityGiftPlayEffect = playEffect;

	/* ================= 礼物中心送礼（搜用户名/UID选人） ================= */
	var sendState = { receiverUid: 0, receiverName: '', sending: false, idem: '' };
	var panelOf = function (el) { return el && el.closest ? el.closest('[data-lg-send-panel]') : null; };
	var refreshSendTotal = function (panel) {
		if (!panel) return;
		var gift = panel.querySelector('[data-lg-gift].selected');
		var custom = panel.querySelector('[data-lg-qty-custom]');
		var qty = custom ? parseInt(custom.value, 10) : 0;
		var balance = parseInt(panel.getAttribute('data-balance'), 10) || 0;
		var fee = panel.getAttribute('data-fee-label') || '金币';
		var maxQty = parseInt(panel.getAttribute('data-max-qty'), 10) || 1314;
		var total = gift ? (parseInt(gift.getAttribute('data-price'), 10) || 0) * (qty || 0) : 0;
		var box = panel.querySelector('[data-lg-total]');
		var submit = panel.querySelector('[data-lg-submit]');
		box.replaceChildren();
		var line = document.createElement('div');
		line.appendChild(document.createTextNode('总价 '));
		var b = document.createElement('b'); b.textContent = total.toLocaleString() + ' ' + fee;
		line.appendChild(b);
		line.appendChild(document.createTextNode(' · 余额 ' + balance.toLocaleString()));
		box.appendChild(line);
		var warn = '';
		if (!sendState.receiverUid) warn = '先搜索并选择收礼人';
		else if (!gift) warn = '暂无可送的礼物';
		else if (!qty || qty < 1 || qty > maxQty) warn = '数量需在 1 到 ' + maxQty + ' 之间';
		else if (total > balance) warn = fee + '不足，还差 ' + (total - balance).toLocaleString();
		if (warn) {
			var w = document.createElement('div'); w.className = 'lg-insufficient'; w.textContent = warn;
			box.appendChild(w);
		}
		submit.disabled = !!warn || sendState.sending;
	};
	var initSendPanels = function () {
		document.querySelectorAll('[data-lg-send-panel]').forEach(function (panel) {
			if (!panel.dataset.lgInit) { panel.dataset.lgInit = '1'; refreshSendTotal(panel); }
		});
	};
	var searchTimer = null, searchSeq = 0;
	var searchUrlOf = function (panel) {
		return (panel && panel.getAttribute('data-search-url')) || cfg.searchUrl || '';
	};
	var renderSearchRows = function (panel, users, emptyText) {
		var results = panel.querySelector('[data-lg-results]');
		results.replaceChildren();
		if (!users.length) {
			var empty = document.createElement('div');
			empty.className = 'lg-search-empty'; empty.textContent = emptyText;
			results.appendChild(empty);
		}
		users.forEach(function (u) {
			var disabled = parseInt(u.is_self, 10) === 1 || parseInt(u.banned, 10) === 1;
			var row = document.createElement('button');
			row.type = 'button'; row.className = 'lg-search-row' + (disabled ? ' lg-search-row-off' : '');
			if (disabled) row.disabled = true;
			else {
				row.setAttribute('data-lg-user', u.uid);
				row.setAttribute('data-lg-user-name', u.name || u.username || '');
			}
			var img = document.createElement('img');
			img.className = 'laity-gift-avatar lg-search-avatar'; img.alt = ''; img.src = u.avatar_url || '';
			var mid = document.createElement('span'); mid.className = 'lg-search-mid';
			var nm = document.createElement('span'); nm.className = 'lg-search-name';
			nm.textContent = u.name || u.username || '';
			var meta = document.createElement('span'); meta.className = 'lg-search-meta';
			meta.textContent = '@' + (u.username || '') + ' · UID ' + u.uid;
			mid.appendChild(nm); mid.appendChild(meta);
			row.appendChild(img); row.appendChild(mid);
			if (disabled) {
				var tag = document.createElement('span'); tag.className = 'lg-search-tag';
				tag.textContent = parseInt(u.is_self, 10) === 1 ? '这是你自己' : '已封禁';
				row.appendChild(tag);
			}
			results.appendChild(row);
		});
		results.hidden = false;
	};
	var doSearch = function (panel, keyword) {
		var results = panel.querySelector('[data-lg-results]');
		var seq = ++searchSeq;
		var base = searchUrlOf(panel);
		if (!base) { renderSearchRows(panel, [], '搜索地址缺失，请刷新页面重试'); return; }
		var url = base + (base.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(keyword);
		fetch(url, { credentials: 'same-origin', cache: 'no-store',
			headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (seq !== searchSeq) return;
				var users = (res && parseInt(res.code, 10) === 0 && (res.users || (res.data && res.data.users))) || null;
				if (!users) {
					renderSearchRows(panel, [], (res && res.message) || '搜索失败，请重试');
					return;
				}
				renderSearchRows(panel, users, keyword
					? '没找到「' + keyword + '」，换个用户名 / 昵称 / UID 试试'
					: '还没有最近收礼人，输入用户名或 UID 搜索');
				if (keyword === '' && users.length) {
					var head = document.createElement('div');
					head.className = 'lg-search-head'; head.textContent = '最近送过';
					results.insertBefore(head, results.firstChild);
				}
			})
			.catch(function () {
				if (seq === searchSeq) renderSearchRows(panel, [], '搜索失败：网络异常，请重试');
			});
	};
	document.addEventListener('input', function (e) {
		var q = e.target && e.target.closest ? e.target.closest('[data-lg-receiver-q]') : null;
		if (q) {
			var panel = panelOf(q);
			var keyword = q.value.trim();
			sendState.receiverUid = 0; sendState.receiverName = '';
			var sel = panel.querySelector('[data-lg-selected]');
			sel.hidden = true; sel.replaceChildren();
			var clearBtn = panel.querySelector('[data-lg-search-clear]');
			if (clearBtn) clearBtn.hidden = !q.value;
			refreshSendTotal(panel);
			clearTimeout(searchTimer);
			if (!keyword) { doSearch(panel, ''); return; }
			// 输入即搜：先给「搜索中」反馈，180ms 防抖
			renderSearchRows(panel, [], '搜索中…');
			searchTimer = setTimeout(function () { doSearch(panel, keyword); }, 180);
			return;
		}
		var custom = e.target && e.target.closest ? e.target.closest('[data-lg-qty-custom]') : null;
		if (custom) {
			var p2 = panelOf(custom);
			p2.querySelectorAll('[data-lg-qty]').forEach(function (x) {
				x.classList.toggle('selected', x.getAttribute('data-lg-qty') === custom.value);
			});
			refreshSendTotal(p2);
		}
	});
	document.addEventListener('compositionend', function (e) {
		var q = e.target && e.target.closest ? e.target.closest('[data-lg-receiver-q]') : null;
		if (q && q.value.trim()) doSearch(panelOf(q), q.value.trim());
	});
	document.addEventListener('focusin', function (e) {
		var q = e.target && e.target.closest ? e.target.closest('[data-lg-receiver-q]') : null;
		if (q && !q.value.trim() && !sendState.receiverUid) doSearch(panelOf(q), '');
	});
	document.addEventListener('keydown', function (e) {
		var q = e.target && e.target.closest ? e.target.closest('[data-lg-receiver-q]') : null;
		if (!q) return;
		var panel = panelOf(q);
		if (e.key === 'Escape') { panel.querySelector('[data-lg-results]').hidden = true; }
		if (e.key === 'Enter') {
			e.preventDefault();
			var first = panel.querySelector('[data-lg-results] [data-lg-user]');
			if (first) first.click();
			else if (q.value.trim()) doSearch(panel, q.value.trim());
		}
	});
	document.addEventListener('click', function (e) {
		var t = e.target;
		if (!t || !t.closest) return;
		if (t.closest('[data-lg-search-clear]')) {
			var pc = panelOf(t);
			var qc = pc.querySelector('[data-lg-receiver-q]');
			qc.value = ''; t.closest('[data-lg-search-clear]').hidden = true;
			sendState.receiverUid = 0; sendState.receiverName = '';
			var sc = pc.querySelector('[data-lg-selected]'); sc.hidden = true; sc.replaceChildren();
			refreshSendTotal(pc); qc.focus(); doSearch(pc, '');
			return;
		}
		var userRow = t.closest('[data-lg-user]');
		if (userRow) {
			var panel = panelOf(userRow);
			sendState.receiverUid = parseInt(userRow.getAttribute('data-lg-user'), 10) || 0;
			sendState.receiverName = userRow.getAttribute('data-lg-user-name') || '';
			var sel = panel.querySelector('[data-lg-selected]');
			sel.replaceChildren();
			var img = userRow.querySelector('img').cloneNode();
			var txt = document.createElement('span');
			txt.textContent = '送给 ' + sendState.receiverName + '（UID ' + sendState.receiverUid + '）';
			var clear = document.createElement('button');
			clear.type = 'button'; clear.className = 'lg-selected-clear'; clear.textContent = '重选';
			clear.setAttribute('data-lg-clear-user', '1');
			sel.appendChild(img); sel.appendChild(txt); sel.appendChild(clear);
			sel.hidden = false;
			panel.querySelector('[data-lg-results]').hidden = true;
			panel.querySelector('[data-lg-receiver-q]').value = sendState.receiverName;
			var cb = panel.querySelector('[data-lg-search-clear]'); if (cb) cb.hidden = false;
			refreshSendTotal(panel);
			return;
		}
		if (t.closest('[data-lg-clear-user]')) {
			var p0 = panelOf(t);
			sendState.receiverUid = 0; sendState.receiverName = '';
			var s0 = p0.querySelector('[data-lg-selected]'); s0.hidden = true; s0.replaceChildren();
			var q0 = p0.querySelector('[data-lg-receiver-q]'); q0.value = ''; q0.focus();
			refreshSendTotal(p0);
			return;
		}
		var giftCard = t.closest('[data-lg-gift]');
		if (giftCard) {
			var p1 = panelOf(giftCard);
			p1.querySelectorAll('[data-lg-gift]').forEach(function (c) { c.classList.remove('selected'); });
			giftCard.classList.add('selected');
			refreshSendTotal(p1);
			return;
		}
		var qtyBtn = t.closest('[data-lg-qty]');
		if (qtyBtn) {
			var p2 = panelOf(qtyBtn);
			p2.querySelectorAll('[data-lg-qty]').forEach(function (x) { x.classList.remove('selected'); });
			qtyBtn.classList.add('selected');
			p2.querySelector('[data-lg-qty-custom]').value = qtyBtn.getAttribute('data-lg-qty');
			refreshSendTotal(p2);
			return;
		}
		var submit = t.closest('[data-lg-submit]');
		if (submit) {
			var panel2 = panelOf(submit);
			if (sendState.sending || submit.disabled) return;
			var gift = panel2.querySelector('[data-lg-gift].selected');
			var qty = parseInt(panel2.querySelector('[data-lg-qty-custom]').value, 10) || 0;
			sendState.sending = true;
			if (!sendState.idem) sendState.idem = 'g' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);
			submit.disabled = true; submit.textContent = '送出中…';
			var fd = new FormData();
			fd.append('op', 'send'); fd.append('source', 'center');
			fd.append('csrf_token', panel2.getAttribute('data-csrf') || '');
			fd.append('receiver_uid', sendState.receiverUid);
			fd.append('gift_id', gift.getAttribute('data-gift-id'));
			fd.append('qty', qty);
			fd.append('message', panel2.querySelector('[data-lg-message]').value || '');
			fd.append('idem_key', sendState.idem);
			fetch(panel2.getAttribute('data-send-url') || cfg.sendUrl, {
				method: 'POST', body: fd, credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-Token': panel2.getAttribute('data-csrf') || '' }
			}).then(function (r) { return r.json(); }).then(function (res) {
				sendState.sending = false;
				submit.textContent = '送出礼物';
				if (!res || parseInt(res.code, 10) !== 0) {
					if (res && typeof res.balance !== 'undefined') panel2.setAttribute('data-balance', parseInt(res.balance, 10) || 0);
					refreshSendTotal(panel2);
					toast((res && res.message) || '送礼失败，请重试', 'danger');
					return;
				}
				sendState.idem = '';
				toast(res.message || '礼物已送出', 'success');
				if (parseInt(res.effect_enabled, 10) === 1) {
					playEffect(res.effect || gift.getAttribute('data-effect'), {
						icon: res.gift_icon || gift.getAttribute('data-gift-icon') || '',
						name: res.gift_name || gift.getAttribute('data-gift-name') || '礼物',
						qty: res.qty || qty,
						sub: '送给 ' + (res.receiver_name || sendState.receiverName)
					});
				}
				setTimeout(function () { partialLoad(window.location.href, false); }, 700);
			}).catch(function () {
				sendState.sending = false;
				submit.textContent = '送出礼物';
				refreshSendTotal(panel2);
				toast('送礼失败：网络异常，请重试', 'danger');
			});
			return;
		}
	});
	document.addEventListener('click', function (e) {
		if (!e.target.closest || !e.target.closest('.lg-search-wrap')) {
			document.querySelectorAll('[data-lg-results]').forEach(function (r) { r.hidden = true; });
		}
	});
	initSendPanels();
	document.addEventListener('htmx:afterSettle', initSendPanels);

	/* ================= 礼物中心/后台无刷新 ================= */
	var navSeq = 0;
	var partialLoad = function (url, push, fallbackOnError) {
		var container = document.querySelector(CONTAINER_SEL);
		if (!container) { window.location.href = url; return Promise.resolve(false); }
		var selector = container.classList.contains('laity-gift-admin') ? '.laity-gift-admin' : '.laity-gift-page';
		var seq = ++navSeq;
		var scrollY = window.scrollY || window.pageYOffset || 0;
		container.classList.add('loading');
		container.setAttribute('aria-busy', 'true');
		return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html', 'X-Laity-Partial': '1' } })
			.then(function (r) { return r.text(); }).then(function (html) {
				if (seq !== navSeq) return false;
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.querySelector(selector);
				if (!fresh) { window.location.href = url; return false; }
				if (doc.title) document.title = doc.title;
				container.replaceChildren.apply(container, Array.prototype.map.call(fresh.childNodes, function (node) {
					return document.importNode(node, true);
				}));
				container.classList.remove('loading');
				container.removeAttribute('aria-busy');
				sendState.receiverUid = 0; sendState.receiverName = ''; sendState.idem = '';
				initSendPanels();
				if (push) {
					try {
						if (new URL(url, window.location.href).href !== window.location.href) {
							window.history.pushState({ laityGift: true }, '', url);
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
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || form.tagName !== 'FORM' || !form.closest(CONTAINER_SEL)) return;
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
		if (href.indexOf('laity_gift') === -1 && !link.hasAttribute('data-laity-partial')) return;
		var url;
		try { url = new URL(href, window.location.href); } catch (err) { return; }
		if (url.origin !== window.location.origin) return;
		e.preventDefault();
		e.stopPropagation();
		var tabList = link.closest('.lg-admin-tabs, .lg-tabs');
		if (tabList && link.classList.contains('nav-link')) {
			tabList.querySelectorAll('.nav-link.active').forEach(function (a) { a.classList.remove('active'); });
			link.classList.add('active');
		}
		partialLoad(url.href, true);
	}, true);
})();
