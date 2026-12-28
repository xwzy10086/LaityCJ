(function () {
	'use strict';
	// v1.0.14 全按钮无刷新：插件容器内所有表单（GET 筛选 / POST 操作）与
	// 插件内链接（tab / 分页 / 管理 / 返回）统一走 AJAX + 内容区局部替换，
	// 不整页刷新；保存类表单就地回填，其余操作成功后局部刷新内容区。
	// 事件全部委托在 document 上，局部替换后的新 DOM 无需重新绑定，
	// 不会重复绑定导致双弹窗/双提交。JS 不可用时表单/链接保持原跳转兜底。
	var CONTAINER_SEL = '.laity-vanity-page, .laity-vanity-admin';

	// 帖子页：把靓号徽章移到「用户名 + 用户组标签」之后
	// （核心 hook 在用户名后、用户组前；楼层另有 CSS flex order 兜底）
	var placeVanityBadges = function () {
		document.querySelectorAll('.laity-vanity-display--post, .laity-vanity-display--thread').forEach(function (el) {
			if (el.getAttribute('data-laity-placed')) return;
			var parent = el.parentElement;
			if (!parent) return;
			var group = parent.querySelector(':scope > .badge.bg-opacity-10');
			if (group && group.nextSibling !== el) {
				parent.insertBefore(el, group.nextSibling);
			}
			el.setAttribute('data-laity-placed', '1');
		});
	};
	// 表单校验中文提示：避免 min/max/pattern/必填静默拦截时用户不知道哪里不对
	document.addEventListener('invalid', function (e) {
		var el = e.target;
		if (!el || !el.validity) return;
		var v = el.validity;
		var msg = '';
		if (v.valueMissing) msg = '请填写这一项';
		else if (v.patternMismatch) msg = '格式不正确，请按提示填写';
		else if (v.rangeUnderflow) msg = '数值太小，最小为 ' + el.min;
		else if (v.rangeOverflow) msg = '数值太大，最大为 ' + el.max;
		else if (v.stepMismatch) msg = '数值不符合步进要求';
		else if (v.tooShort) msg = '填写太短';
		else if (v.tooLong) msg = '填写太长';
		if (msg) el.setCustomValidity(msg);
	}, true);
	document.addEventListener('input', function (e) {
		if (e.target && e.target.setCustomValidity) e.target.setCustomValidity('');
		// 竞拍出价框被用户改过后，实时轮询不再覆盖其输入
		if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-laity-bid-amount')) {
			e.target.setAttribute('data-laity-edited', '1');
		}
	}, true);

	var laityToast = function (msg, type) {
		if (typeof window.showToast === 'function') { window.showToast(msg, type); return; }
		if (window.XN && typeof window.XN.toast === 'function') { window.XN.toast(msg, type); return; }
		if (type === 'danger') window.alert(msg);
	};
	var laitySetCell = function (row, name, text) {
		if (!row) return;
		var el = row.querySelector('[data-laity-cell="' + name + '"]');
		if (el) el.textContent = text;
	};
	// 保存类表单（data-laity-ajax-save）成功后就地回填实际保存值，不局部刷新
	var laityApplySaveResult = function (form, res) {
		if (res.values) {
			Object.keys(res.values).forEach(function (name) {
				form.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
					if (el.type === 'checkbox') el.checked = String(res.values[name]) === '1';
					else if (el.type !== 'hidden') el.value = res.values[name];
				});
			});
		}
		syncWeightTotal(form);
		if (res.prize_status_text) {
			var prizeStatus = form.querySelector('[data-laity-prize-status]') || document.querySelector('[data-laity-prize-status]');
			if (prizeStatus) prizeStatus.textContent = res.prize_status_text;
		}
		if (res.prize_overview) {
			Object.keys(res.prize_overview).forEach(function (key) {
				document.querySelectorAll('[data-laity-prize-overview="' + key + '"]').forEach(function (el) {
					el.textContent = res.prize_overview[key];
					el.setAttribute('title', res.prize_overview[key]);
				});
			});
		}
		if (res.discover_icon) {
			var preview = form.querySelector('[data-laity-icon-preview]');
			if (preview) preview.className = 'ti ' + res.discover_icon;
		}
		if (res.number) {
			var nrow = form.closest('tr');
			laitySetCell(nrow, 'price', String(res.number.price));
			laitySetCell(nrow, 'rarity_label', res.number.rarity_label);
			laitySetCell(nrow, 'status_label', res.number.status_label);
		}
		if (res.auction) {
			var a = res.auction;
			var arow = form.closest('[data-laity-auction-row]') ||
				document.querySelector('[data-laity-auction-row="' + a.id + '"]');
			laitySetCell(arow, 'start_price', String(a.start_price));
			laitySetCell(arow, 'step', String(a.step));
			laitySetCell(arow, 'buyout_price', a.buyout_price > 0 ? String(a.buyout_price) : '—');
			laitySetCell(arow, 'current_price', String(a.display_price));
			if (arow) {
				var endsEl = arow.querySelector('[data-laity-cell="ends_text"]');
				if (endsEl) endsEl.textContent = endsEl.getAttribute('data-laity-ends-format') === 'full' ? a.ends_full_text : a.ends_text;
				var cd = arow.querySelector('[data-laity-countdown]');
				if (cd) cd.setAttribute('data-laity-countdown', String(a.ends_date));
			}
			['start_price', 'step', 'buyout_price'].forEach(function (name) {
				var input = form.querySelector('[name="' + name + '"]');
				if (input && !input.disabled) input.value = a[name];
			});
			var endsInput = form.querySelector('[name="ends_date"]');
			if (endsInput) endsInput.value = a.ends_input;
		}
	};

	// ---------- 动态部件初始化（局部替换后重新调用，均防重复） ----------
	// 管理员自定义靓号：分配方式为「发放给指定用户」时才启用目标 UID
	var syncAssignMode = function (sel) {
		var form = sel.closest('form');
		var uid = form ? form.querySelector('input[data-laity-assign-uid]') : null;
		if (!uid) return;
		var on = sel.value === 'user';
		uid.disabled = !on;
		uid.required = on;
		if (!on) uid.value = '';
	};
	document.addEventListener('change', function (e) {
		if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-laity-assign-mode')) {
			syncAssignMode(e.target);
		}
	});
	// 竞拍倒计时：单个定时器每秒扫描当前 DOM，局部替换后自动适配新节点
	var tickCountdowns = function () {
		var now = Math.floor(Date.now() / 1000);
		document.querySelectorAll('[data-laity-countdown]').forEach(function (el) {
			var left = parseInt(el.getAttribute('data-laity-countdown'), 10) - now;
			if (left <= 0) { el.textContent = '已结束'; return; }
			var d = Math.floor(left / 86400);
			var h = Math.floor((left % 86400) / 3600);
			var m = Math.floor((left % 3600) / 60);
			var s = left % 60;
			el.textContent = '剩余 ' + (d > 0 ? d + '天' : '') + h + '时' + m + '分' + s + '秒';
		});
	};
	setInterval(tickCountdowns, 1000);
	// 竞拍实时刷新：每 4 秒轮询（当前价/最高出价人头像名字/结束时间/状态），
	// 页面不可见时暂停；局部替换后重启轮询指向新卡片，旧定时器先清掉。
	var pollState = { timer: null, cards: {}, ids: [], base: '', polling: false };
	var applyAuctionPoll = function (a) {
		var card = pollState.cards[String(a.id)];
		if (!card || !document.contains(card)) return;
		var setText = function (sel, text) {
			var el = card.querySelector(sel);
			if (el) el.textContent = text;
		};
		var pad = function (n) { return (n < 10 ? '0' : '') + n; };
		var d = new Date(a.ends_date * 1000);
		setText('[data-laity-start-price]', String(a.start_price));
		setText('[data-laity-step]', String(a.step));
		setText('[data-laity-current-price]', String(a.display_price));
		setText('[data-laity-no-bid]', a.leader_uid > 0 ? '' : '（暂无出价）');
		setText('[data-laity-seller]', a.seller ? a.seller.display_name + '（用户上架）' : '官方竞拍');
		var safeUrl = function (value, sameOriginOnly) {
			if (!value || typeof value !== 'string') return '';
			try {
				var parsed = new URL(value, window.location.href);
				if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '';
				if (sameOriginOnly && parsed.origin !== window.location.origin) return '';
				return parsed.href;
			} catch (e) { return ''; }
		};
		var leaderLink = card.querySelector('[data-laity-leader-link]');
		var leaderEmpty = card.querySelector('[data-laity-leader-empty]');
		var profileUrl = a.leader ? safeUrl(a.leader.profile_url, true) : '';
		if (leaderLink) {
			leaderLink.hidden = !a.leader;
			if (profileUrl) leaderLink.href = profileUrl;
			else leaderLink.removeAttribute('href');
		}
		if (leaderEmpty) leaderEmpty.hidden = !!a.leader;
		var avatarBox = card.querySelector('[data-laity-leader-avatar]');
		if (avatarBox) {
			avatarBox.textContent = '';
			var avatarUrl = a.leader ? safeUrl(a.leader.avatar_url, false) : '';
			if (avatarUrl) {
				var img = document.createElement('img');
				img.src = avatarUrl;
				img.alt = '';
				img.width = 24; img.height = 24;
				img.className = 'rounded-circle lv-auction-leader__avatar';
				img.loading = 'lazy';
				avatarBox.appendChild(img);
			}
		}
		setText('[data-laity-leader-name]', a.leader ? a.leader.display_name : '');
		setText('[data-laity-ends-text]', d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()));
		var cd = card.querySelector('[data-laity-countdown]');
		if (cd) cd.setAttribute('data-laity-countdown', String(a.ends_date));
		var input = card.querySelector('[data-laity-bid-amount]');
		var ended = a.status !== 1;
		if (input) {
			input.min = String(a.min_bid);
			input.step = String(a.step);
			if (!input.getAttribute('data-laity-edited') || parseInt(input.value, 10) < a.min_bid) {
				input.value = String(a.min_bid);
			}
			input.disabled = ended;
		}
		card.querySelectorAll('form button[type="submit"]').forEach(function (btn) { btn.disabled = ended; });
		setText('[data-laity-auction-status]',
			ended ? ('竞拍' + a.status_label + (a.leader && a.status === 3 ? '，成交价 ' + a.current_price + '，得主 ' + a.leader.display_name : '')) : '');
	};
	var pollAuctions = function () {
		if (pollState.polling || document.hidden || !pollState.ids.length) return;
		pollState.polling = true;
		var sep = pollState.base.indexOf('?') !== -1 ? '&' : '?';
		fetch(pollState.base + sep + 'op=auction_poll&ids=' + encodeURIComponent(pollState.ids.join(',')), {
			credentials: 'same-origin',
			headers: { 'Accept': 'application/json' }
		}).then(function (r) { return r.json(); }).then(function (res) {
			if (res && res.ok && Array.isArray(res.data)) res.data.forEach(applyAuctionPoll);
		}).catch(function () { /* 网络抖动忽略，下个周期重试 */ }).then(function () { pollState.polling = false; });
	};
	document.addEventListener('visibilitychange', function () { if (!document.hidden) pollAuctions(); });

	// ---------- 最近抽中跑马灯 ----------
	// 1 条也滚动；单组周期宽度补到 > 容器宽 + 最宽一条，复制组只在可视区外衔接，
	// 同一时刻同一条不会左右双显（赞助跑马灯教训）。无刷新换节点后 initDynamic 重初始化。
	var setupDrawTicker = function (ticker) {
		var viewport = ticker.querySelector('[data-laity-ticker-viewport]');
		var track = ticker.querySelector('[data-laity-ticker-track]');
		var group = ticker.querySelector('[data-laity-ticker-group]');
		if (!viewport || !track || !group) return;
		track.querySelectorAll('[data-laity-ticker-clone]').forEach(function (n) { n.remove(); });
		track.classList.remove('is-running');
		track.style.removeProperty('--lv-ticker-shift');
		track.style.removeProperty('animation-duration');
		group.style.removeProperty('min-width');
		var items = group.querySelectorAll('.lv-draw-ticker__item');
		if (!items.length) return;
		if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			ticker.classList.add('is-static');
			return;
		}
		ticker.classList.remove('is-static');
		var viewW = viewport.clientWidth;
		var groupW = group.scrollWidth;
		if (!viewW || !groupW) {
			// 节点隐藏时量到 0：等进入可视区再补初始化，不永久放弃
			if (window.IntersectionObserver && !ticker.getAttribute('data-laity-ticker-waiting')) {
				ticker.setAttribute('data-laity-ticker-waiting', '1');
				var io = new IntersectionObserver(function (entries) {
					if (entries.some(function (en) { return en.isIntersecting; })) {
						io.disconnect();
						ticker.removeAttribute('data-laity-ticker-waiting');
						setupDrawTicker(ticker);
					}
				});
				io.observe(ticker);
			}
			return;
		}
		var widest = 0;
		items.forEach(function (item) { widest = Math.max(widest, item.offsetWidth); });
		var cycle = Math.max(groupW, viewW + widest + 48);
		group.style.minWidth = cycle + 'px';
		var clone = group.cloneNode(true);
		clone.setAttribute('data-laity-ticker-clone', '1');
		clone.setAttribute('aria-hidden', 'true');
		clone.querySelectorAll('a').forEach(function (a) { a.setAttribute('tabindex', '-1'); });
		track.appendChild(clone);
		track.style.setProperty('--lv-ticker-shift', cycle + 'px');
		track.style.animationDuration = (cycle / 42) + 's';
		// 强制回流后启动，保证动画从 0 位移开始
		void track.offsetWidth;
		track.classList.add('is-running');
		ticker.setAttribute('data-laity-ticker-cycle', String(cycle));
	};
	var initDrawTickers = function () {
		document.querySelectorAll('[data-laity-draw-ticker]').forEach(setupDrawTicker);
	};
	var tickerResizeTimer = null;
	window.addEventListener('resize', function () {
		if (tickerResizeTimer) clearTimeout(tickerResizeTimer);
		tickerResizeTimer = setTimeout(initDrawTickers, 180);
	});
	document.addEventListener('visibilitychange', function () {
		document.querySelectorAll('[data-laity-ticker-track].is-running').forEach(function (track) {
			track.style.animationPlayState = document.hidden ? 'paused' : '';
		});
	});

	// ---------- 后台抽号概率百分比合计 ----------
	var formatPct = function (v) {
		var text = (Math.round(v * 100) / 100).toFixed(2);
		return text.replace(/\.?0+$/, '');
	};
	var syncWeightTotal = function (form) {
		var inputs = form.querySelectorAll('[data-laity-weight-pct]');
		if (!inputs.length) return;
		var total = 0;
		inputs.forEach(function (input) {
			var v = parseFloat(input.value);
			if (isFinite(v) && v > 0) total += Math.min(100, v);
		});
		var totalEl = form.querySelector('[data-laity-weight-total]');
		if (totalEl) totalEl.textContent = formatPct(total) + '%';
		var ok = Math.abs(total - 100) < 0.005;
		var hintOk = form.querySelector('[data-laity-weight-hint-ok]');
		var hintNorm = form.querySelector('[data-laity-weight-hint-normalize]');
		if (hintOk) hintOk.hidden = !ok;
		if (hintNorm) hintNorm.hidden = ok;
		if (totalEl) totalEl.className = ok ? 'text-success' : 'text-warning-emphasis';
	};
	document.addEventListener('input', function (e) {
		if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-laity-weight-pct')) {
			var form = e.target.closest('form');
			if (form) syncWeightTotal(form);
		}
	}, true);
	var initWeightTotals = function () {
		document.querySelectorAll('form').forEach(function (form) {
			if (form.querySelector('[data-laity-weight-pct]')) syncWeightTotal(form);
		});
	};

	var initDynamic = function () {
		placeVanityBadges();
		document.querySelectorAll('select[data-laity-assign-mode]').forEach(syncAssignMode);
		tickCountdowns();
		initDrawTickers();
		initWeightTotals();
		if (pollState.timer) { clearInterval(pollState.timer); pollState.timer = null; }
		pollState.cards = {};
		pollState.ids = [];
		var auctionList = document.querySelector('[data-laity-auction-list]');
		if (auctionList) {
			auctionList.querySelectorAll('[data-laity-auction-card]').forEach(function (card) {
				pollState.cards[card.getAttribute('data-laity-auction-card')] = card;
			});
			pollState.ids = Object.keys(pollState.cards);
			pollState.base = auctionList.getAttribute('data-poll-url') || window.location.pathname;
			if (pollState.ids.length) pollState.timer = setInterval(pollAuctions, 4000);
		}
	};

	// ---------- 内容区局部替换 ----------
	var navSeq = 0;
	var partialLoad = function (url, push, fallbackOnError) {
		var container = document.querySelector(CONTAINER_SEL);
		if (!container) { window.location.href = url; return Promise.resolve(false); }
		var selector = container.classList.contains('laity-vanity-admin') ? '.laity-vanity-admin' : '.laity-vanity-page';
		var seq = ++navSeq;
		var scrollY = window.scrollY || window.pageYOffset || 0;
		// 审计日志页：细进度条加载，不整区变淡闪屏；其他页保持原样
		var isLogPage = !!container.querySelector('[data-laity-log-page]') || !!container.querySelector('[data-laity-records-page]') || /[?&]tab=(logs|records)(&|$)/.test(url);
		var progressBar = null;
		if (isLogPage) {
			progressBar = document.createElement('div');
			progressBar.className = 'lv-log-progress';
			progressBar.setAttribute('aria-hidden', 'true');
			container.insertBefore(progressBar, container.firstChild);
		} else {
			container.classList.add('laity-vanity-loading');
		}
		container.setAttribute('aria-busy', 'true');
		var controller = window.AbortController ? new AbortController() : null;
		var timer = controller ? setTimeout(function () { controller.abort(); }, 30000) : null;
		return fetch(url, {
			credentials: 'same-origin',
			headers: { 'Accept': 'text/html', 'X-Laity-Partial': '1' },
			signal: controller ? controller.signal : undefined
		}).then(function (r) { if (timer) clearTimeout(timer); return r; }, function (err) {
			if (timer) clearTimeout(timer);
			throw err;
		}).then(function (r) { return r.text(); }).then(function (html) {
			if (seq !== navSeq) { if (progressBar) progressBar.remove(); return false; } // 已有更新的导航，丢弃过期响应
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var fresh = doc.querySelector(selector);
			if (!fresh) { // 登录页/错误页等无插件容器：回退整页跳转
				window.location.href = url;
				return false;
			}
			if (doc.title) document.title = doc.title;
			// 安全注入：importNode 逐个导入新节点再 replaceChildren，
			// 不走 HTML 字符串解析（DOM XSS 扫描整改），内联 handler 亦可保留
			var freshNodes = Array.prototype.slice.call(fresh.childNodes).map(function (node) {
				return document.importNode(node, true);
			});
			container.replaceChildren.apply(container, freshNodes);
			container.classList.remove('laity-vanity-loading');
			container.removeAttribute('aria-busy');
			initDynamic();
			if (push) {
				try {
					if (new URL(url, window.location.href).href !== window.location.href) {
						window.history.pushState({ laityVanity: true }, '', url);
					}
				} catch (err) { /* 地址栏同步失败不影响内容 */ }
			}
			window.scrollTo(0, scrollY);
			return true;
		}).catch(function () {
			if (progressBar) progressBar.remove();
			if (seq !== navSeq) return false;
			container.classList.remove('laity-vanity-loading');
			container.removeAttribute('aria-busy');
			// 操作已成功但局部加载失败：整页跳到目标，避免用户误以为失败而重复提交
			if (fallbackOnError) { window.location.href = url; return false; }
			laityToast('加载失败：网络或服务器异常，请重试', 'danger');
			return false;
		});
	};
	// 前进/后退：局部恢复对应地址的内容（无插件容器时不拦截）
	window.addEventListener('popstate', function () {
		if (document.querySelector(CONTAINER_SEL)) partialLoad(window.location.href, false);
	});
	// 核心 htmx 整页局部交换后（如从站内导航进入靓号中心）重新初始化动态部件
	document.addEventListener('htmx:after:swap', initDynamic);

	// 抽号结果弹窗：明确展示抽到什么号（局部刷新到「我的靓号」后列表亦可见）
	var showDrawResults = function (results, balance, creditsLabel) {
		if (!Array.isArray(results) || !results.length) return;
		var old = document.querySelector('.laity-vanity-result-mask');
		if (old) old.remove();
		var mask = document.createElement('div');
		mask.className = 'laity-vanity-result-mask';
		var box = document.createElement('div');
		box.className = 'laity-vanity-result-box card';
		var title = document.createElement('h5');
		title.className = 'fw-bold mb-3';
		title.textContent = '抽号成功';
		box.appendChild(title);
		results.forEach(function (r) {
			var line = document.createElement('div');
			line.className = 'laity-vanity-result-line';
			var num = document.createElement('strong');
			num.textContent = String(r.number);
			line.appendChild(num);
			var meta = document.createElement('span');
			meta.className = 'small text-body-secondary ms-2';
			meta.textContent = (r.pattern_label || '') + ' · 稀有度 ' + (r.rarity || '');
			line.appendChild(meta);
			box.appendChild(line);
		});
		if (typeof balance !== 'undefined' && balance !== null) {
			var bal = document.createElement('div');
			bal.className = 'small text-body-secondary mt-2';
			bal.textContent = '当前' + (creditsLabel || '积分') + '余额：' + balance;
			box.appendChild(bal);
		}
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'btn btn-primary w-100 mt-3';
		close.textContent = '知道了';
		close.addEventListener('click', function () { mask.remove(); });
		box.appendChild(close);
		mask.appendChild(box);
		mask.addEventListener('click', function (e) { if (e.target === mask) mask.remove(); });
		document.body.appendChild(mask);
		close.focus();
	};

	// 大奖中奖庆祝撒花：DOM 构建轻量纸片，reduced-motion 直接跳过
	var celebratePrizeWin = function () {
		try {
			if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
			var card = document.querySelector('[data-laity-prize-card]');
			if (!card || card.querySelector('.lv-prize-confetti')) return;
			var colors = ['#f6d365', '#e0aa2e', '#fff3cf', '#7bc47f', '#6ab0f5', '#f2a0b5'];
			var layer = document.createElement('div');
			layer.className = 'lv-prize-confetti';
			layer.setAttribute('aria-hidden', 'true');
			for (var i = 0; i < 42; i++) {
				var piece = document.createElement('span');
				piece.className = 'lv-prize-confetti__piece';
				piece.style.left = (Math.random() * 100) + '%';
				piece.style.background = colors[i % colors.length];
				piece.style.animationDelay = (Math.random() * 0.7) + 's';
				piece.style.animationDuration = (1.9 + Math.random() * 1.1) + 's';
				if (i % 3 === 0) piece.style.borderRadius = '50%';
				layer.appendChild(piece);
			}
			card.appendChild(layer);
			window.setTimeout(function () { if (layer.parentNode) layer.remove(); }, 3600);
		} catch (err) { /* 庆祝动画失败不影响抽奖结果 */ }
	};

	// ---------- 表单无刷新提交（事件委托 + 捕获阶段，避开核心 htmx boost） ----------
	var buildGetUrl = function (form) {
		var base = form.getAttribute('action') || window.location.pathname;
		var parts = [];
		new FormData(form).forEach(function (val, key) {
			if (val !== '') parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(val));
		});
		if (!parts.length) return base;
		return base + (base.indexOf('?') !== -1 ? '&' : '?') + parts.join('&');
	};
	// 操作成功后的目标与当前页同 tab/同用户详情时，局部刷新当前地址
	// （保留筛选/分页参数），否则局部切换到目标地址并同步地址栏。
	var sameTarget = function (redirectUrl) {
		try {
			var cur = new URL(window.location.href);
			var dst = new URL(redirectUrl, window.location.href);
			if (cur.pathname !== dst.pathname) return false;
			return (cur.searchParams.get('tab') || '') === (dst.searchParams.get('tab') || '') &&
				(cur.searchParams.get('user_uid') || '') === (dst.searchParams.get('user_uid') || '');
		} catch (err) { return false; }
	};
	var submitPost = function (form, submitter) {
		if (form.getAttribute('data-laity-submitting')) return;
		form.setAttribute('data-laity-submitting', '1');
		var isSave = form.hasAttribute('data-laity-ajax-save');
		var btn = submitter || form.querySelector('button[type="submit"]');
		var originalNodes = btn ? Array.prototype.slice.call(btn.childNodes) : [];
		form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
		if (btn) {
			var spinner = document.createElement('span');
			spinner.className = 'spinner-border spinner-border-sm me-1';
			spinner.setAttribute('role', 'status');
			spinner.setAttribute('aria-hidden', 'true');
			btn.replaceChildren(spinner, document.createTextNode(isSave ? '保存中…' : '处理中…'));
		}
		// 抽号滚动数字动画（纯展示，结果以服务端为准）
		var opInput = form.querySelector('input[name="op"]');
		var op = opInput ? opInput.value : '';
		var drawTimer = null;
		var prizeOriginal = null;
		if (op === 'prize_draw' || op === 'prize_extra_draw') {
			var prizeBox = document.querySelector('[data-laity-prize-number]');
			if (prizeBox) {
				prizeOriginal = prizeBox.textContent;
				prizeBox.classList.add('is-rolling');
				var pn = 0;
				drawTimer = setInterval(function () {
					var digits = Math.max(1, prizeOriginal.length);
					var text = '';
					for (var i = 0; i < digits; i++) text += String(Math.floor(Math.random() * 10));
					prizeBox.textContent = text;
					if (++pn > 200) { clearInterval(drawTimer); drawTimer = null; }
				}, 60);
			}
		}
		if (op === 'draw' || op === 'draw_multi') {
			var drawBox = document.querySelector('[data-laity-draw-result]');
			if (drawBox) {
				var n = 0;
				drawTimer = setInterval(function () {
					drawBox.textContent = String(Math.floor(100000 + Math.random() * 900000));
					if (++n > 200) { clearInterval(drawTimer); drawTimer = null; }
				}, 50);
			}
		}
		var restore = function (savedText) {
			if (drawTimer) { clearInterval(drawTimer); drawTimer = null; }
			if (prizeOriginal !== null) {
				var prizeBox2 = document.querySelector('[data-laity-prize-number]');
				if (prizeBox2) { prizeBox2.textContent = prizeOriginal; prizeBox2.classList.remove('is-rolling'); }
			}
			form.removeAttribute('data-laity-submitting');
			form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = false; });
			if (!btn) return;
			if (savedText) {
				btn.textContent = savedText;
				setTimeout(function () { btn.replaceChildren.apply(btn, originalNodes); }, 1600);
			} else {
				btn.replaceChildren.apply(btn, originalNodes);
			}
		};
		// FormData 带 submitter：快捷追加按钮的 extend_seconds 值才能提交（旧浏览器手动补）
		var formData;
		try { formData = new FormData(form, submitter || undefined); }
		catch (err) { formData = new FormData(form); }
		if (submitter && submitter.name && !formData.has(submitter.name)) formData.append(submitter.name, submitter.value);
		fetch(form.getAttribute('action') || window.location.href, {
			method: 'POST',
			body: formData,
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		}).then(function (r) {
			return r.text().then(function (text) {
				try { return JSON.parse(text); }
				catch (err) { throw new Error('服务器返回异常，请刷新页面后重试'); }
			});
		}).then(function (res) {
			if (!res || parseInt(res.code, 10) !== 0) {
				laityToast((res && res.message) || '操作失败，请检查填写内容后重试', 'danger');
				restore('');
				return;
			}
			if (isSave) {
				laityApplySaveResult(form, res);
				laityToast(res.message || '已保存', 'success');
				// 开关类保存会就地改按钮文案（如开启<->关闭），恢复时不能覆盖回旧文案
				restore('已保存');
				return;
			}
			laityToast(res.message || '操作成功', 'success');
			if (res.draw_results) showDrawResults(res.draw_results, res.balance, res.credits_label);
			if ((op === 'prize_draw' || op === 'prize_extra_draw') && parseInt(res.prize_won, 10) === 1) {
				showDrawResults([{ number: res.prize_number, pattern_label: '大奖靓号', rarity: '' }], res.balance, res.credits_label);
			}
			var redirect = res.redirect_url || window.location.href;
			// 抽号后停留在抽号页无刷新刷新本区：新记录进跑马灯、余额/保底同步，可连抽
			var target = (op === 'draw' || op === 'draw_multi' || op === 'prize_draw' || op === 'prize_extra_draw' || sameTarget(redirect)) ? window.location.href : redirect;
			// 大奖抽完回到参与人员第 1 页：自己是最新一条，立即出现在列表/中奖区
			if (op === 'prize_draw' || op === 'prize_extra_draw') {
				try {
					var prizeUrl = new URL(target, window.location.href);
					prizeUrl.searchParams.delete('prize_page');
					target = prizeUrl.href;
				} catch (err) { /* 地址解析失败不影响局部刷新 */ }
			}
			partialLoad(target, target !== window.location.href, true).then(function (ok) {
				if (!ok && document.contains(form)) restore('');
				if (ok && (op === 'prize_draw' || op === 'prize_extra_draw') && parseInt(res.prize_won, 10) === 1) celebratePrizeWin();
			});
		}).catch(function (err) {
			laityToast('操作失败：' + (err && err.message ? err.message : '网络或服务器异常') + '，填写内容已保留，请重试', 'danger');
			restore('');
		});
	};
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || form.tagName !== 'FORM' || !form.closest(CONTAINER_SEL)) return;
		// 插件容器内表单全部无刷新；捕获阶段拦截，避免核心 htmx boost 再处理一遍
		e.preventDefault();
		e.stopPropagation();
		if (form.getAttribute('data-laity-submitting')) return;
		if (form.checkValidity && !form.checkValidity()) { form.reportValidity(); return; }
		var method = (form.getAttribute('method') || 'get').toLowerCase();
		if (method === 'get') {
			partialLoad(buildGetUrl(form), true);
			return;
		}
		if (form.hasAttribute('data-laity-batch-delete')) {
			var checked = form.querySelectorAll('input[data-laity-row-check]:checked');
			// 勾选框在表格内、通过 form 属性关联本表单，querySelectorAll 查不到时查全页
			if (!checked.length) checked = document.querySelectorAll('input[data-laity-row-check][form="' + form.id + '"]:checked');
			if (!checked.length) { laityToast('请先勾选要删除的靓号', 'danger'); return; }
			var deletable = 0;
			checked.forEach(function (c) { if (c.getAttribute('data-laity-deletable') === '1') deletable++; });
			var batchMsg = '确认删除已选的 ' + checked.length + ' 个靓号？其中 ' + deletable + ' 个可删除'
				+ (checked.length > deletable ? '，其余 ' + (checked.length - deletable) + ' 个（已拥有/佩戴/竞拍/大奖锁定等）会自动跳过' : '')
				+ '。删除后不可恢复。';
			var doBatch = function () { submitPost(form, e.submitter); };
			if (window.XN && typeof window.XN.confirm === 'function') {
				try { window.XN.confirm(batchMsg, doBatch); }
				catch (err) { if (window.confirm(batchMsg)) doBatch(); }
			} else if (window.confirm(batchMsg)) doBatch();
			return;
		}
		var confirmMsg = form.getAttribute('data-laity-confirm');
		// 注意：核心 XN.confirm(message, okCallback, options) 是回调式，返回 Bootstrap
		// Modal 实例而非 Promise；旧写法 .then() 会抛错导致点「确认」无反应（v1.0.12 修复）。
		if (confirmMsg) {
			var doSubmit = function () { submitPost(form, e.submitter); };
			if (window.XN && typeof window.XN.confirm === 'function') {
				try { window.XN.confirm(confirmMsg, doSubmit); }
				catch (err) { if (window.confirm(confirmMsg)) doSubmit(); }
			} else if (window.confirm(confirmMsg)) doSubmit();
		} else {
			submitPost(form, e.submitter);
		}
	}, true);

	// 审计日志筛选下拉改完即无刷新筛选（走 GET 表单委托）
	document.addEventListener('change', function (e) {
		var el = e.target;
		if (!el || !el.hasAttribute || (!el.hasAttribute('data-laity-log-auto') && !el.hasAttribute('data-laity-auto'))) return;
		var form = el.closest ? el.closest('form') : null;
		if (!form || !form.closest(CONTAINER_SEL)) return;
		if (form.requestSubmit) form.requestSubmit();
		else form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	});

	// ---------- 插件内链接无刷新（tab / 分页 / 管理 / 返回 / 空状态入口） ----------
	document.addEventListener('click', function (e) {
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		var link = e.target && e.target.closest ? e.target.closest('a') : null;
		if (!link || !link.closest(CONTAINER_SEL)) return;
		var href = link.getAttribute('href') || '';
		if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;
		if (link.target === '_blank' || link.hasAttribute('download')) return;
		// 只接管插件自身路由链接；登录、用户主页等站内其他链接保持原跳转
		if (href.indexOf('laity_vanity') === -1) return;
		var url;
		try { url = new URL(href, window.location.href); } catch (err) { return; }
		if (url.origin !== window.location.origin) return;
		e.preventDefault();
		e.stopPropagation();
		partialLoad(url.href, true);
	}, true);

	// 后台时间快捷预设：现在/今晚20点/明天20点/+1天（基于输入框现值或现在），无刷新填入
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-laity-time-preset]') : null;
		if (!btn || !btn.closest(CONTAINER_SEL)) return;
		var wrap = btn.parentElement && btn.parentElement.parentElement;
		var input = wrap ? wrap.querySelector('input[type="datetime-local"]') : null;
		if (!input || input.disabled) return;
		var preset = btn.getAttribute('data-laity-time-preset');
		var d = new Date();
		if (preset === 'tonight20' || preset === 'tomorrow20') {
			d.setHours(20, 0, 0, 0);
			if (preset === 'tomorrow20' || d.getTime() <= Date.now()) d.setDate(d.getDate() + 1);
		} else if (preset === 'plus1d') {
			var cur = input.value ? new Date(input.value) : null;
			d = cur && !isNaN(cur.getTime()) && cur.getTime() > Date.now() ? cur : new Date();
			d.setDate(d.getDate() + 1);
		}
		var pad = function (n) { return (n < 10 ? '0' : '') + n; };
		input.value = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
			+ 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
		input.dispatchEvent(new Event('change', { bubbles: true }));
	});

	// 后台搜索工具条「更多筛选」折叠：即时展开/收起，不发请求
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-laity-more-toggle]') : null;
		if (!btn || !btn.closest(CONTAINER_SEL)) return;
		var form = btn.closest('form');
		var more = form ? form.querySelector('[data-laity-more]') : null;
		if (!more) return;
		more.hidden = !more.hidden;
		btn.setAttribute('aria-expanded', more.hidden ? 'false' : 'true');
	});

	// 后台大奖子 tab（当前轮次/历史轮次/参与记录）：即时切换不请求，地址栏同步 prize_sub，
	// 记录筛选/分页与追加/编辑提交后服务端按 prize_sub 回到同一子 tab
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-laity-prize-subtab]') : null;
		if (!btn || !btn.closest(CONTAINER_SEL)) return;
		var sub = btn.getAttribute('data-laity-prize-subtab');
		var wrap = btn.closest('[data-laity-prize-admin]');
		if (!wrap) return;
		wrap.querySelectorAll('[data-laity-prize-subtab]').forEach(function (b) {
			var on = b === btn;
			b.classList.toggle('active', on);
			b.setAttribute('aria-selected', on ? 'true' : 'false');
		});
		wrap.querySelectorAll('[data-laity-prize-pane]').forEach(function (pane) {
			pane.hidden = pane.getAttribute('data-laity-prize-pane') !== sub;
		});
		try {
			var url = new URL(window.location.href);
			url.searchParams.set('prize_sub', sub);
			window.history.pushState({ laityVanity: true }, '', url.href);
		} catch (err) { /* 地址栏同步失败不影响切换 */ }
	});


	// ---------- 后台库存勾选批量删除 ----------
	var syncBatchBar = function () {
		var bar = document.querySelector('[data-laity-batch-delete]');
		if (!bar) return;
		var checks = document.querySelectorAll('input[data-laity-row-check]');
		var checked = document.querySelectorAll('input[data-laity-row-check]:checked');
		var deletable = 0;
		checked.forEach(function (c) {
			if (c.getAttribute('data-laity-deletable') === '1') deletable++;
			var row = c.closest('tr'); if (row) row.classList.add('lv-row-checked');
		});
		checks.forEach(function (c) {
			if (!c.checked) { var row = c.closest('tr'); if (row) row.classList.remove('lv-row-checked'); }
		});
		bar.hidden = checked.length === 0;
		var text = bar.querySelector('[data-laity-batch-text]');
		if (text) text.textContent = '已选 ' + checked.length + ' 个（可删 ' + deletable + ' 个'
			+ (checked.length > deletable ? '，其余自动跳过' : '') + '）';
		var all = document.querySelector('input[data-laity-check-all]');
		if (all) {
			all.checked = checks.length > 0 && checked.length === checks.length;
			all.indeterminate = checked.length > 0 && checked.length < checks.length;
		}
	};
	document.addEventListener('change', function (e) {
		var el = e.target;
		if (!el || !el.hasAttribute || !el.closest || !el.closest(CONTAINER_SEL)) return;
		if (el.hasAttribute('data-laity-check-all')) {
			document.querySelectorAll('input[data-laity-row-check]').forEach(function (c) { c.checked = el.checked; });
			syncBatchBar();
		} else if (el.hasAttribute('data-laity-row-check')) {
			syncBatchBar();
		}
	});
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-laity-batch-clear]') : null;
		if (!btn || !btn.closest(CONTAINER_SEL)) return;
		document.querySelectorAll('input[data-laity-row-check]:checked').forEach(function (c) { c.checked = false; });
		syncBatchBar();
	});

	initDynamic();
})();
