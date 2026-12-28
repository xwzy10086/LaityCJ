(function () {
	'use strict';
	// 事件委托在 document 上，容器按每次事件从点击目标向上解析（与靓号/礼物一致）。
	// 不能在脚本加载时把容器节点存死：后台无刷新切 tab、核心局部换页都会换掉
	// 容器节点，存死的引用指向已脱离文档的旧节点，之后所有按钮点击都会被
	// contains 检查挡掉，看起来就是「宝箱设置/新增档位无反应」。
	// 脚本只在任务中心/任务后台路由加载；无任务容器时每个事件一次 closest 即返回。
	if (window.__laityTaskInit) return;
	window.__laityTaskInit = true;
	var container = document.querySelector('[data-task-container]');
	function rootOf(el) {
		var c = el && el.closest ? el.closest('[data-task-container]') : null;
		if (c) container = c;
		return c;
	}

	function toast(msg, ok) {
		var el = document.createElement('div');
		el.className = 'lt-toast ' + (ok ? 'lt-toast-ok' : 'lt-toast-err');
		var icon = document.createElement('i');
		icon.className = 'ti ' + (ok ? 'ti-circle-check' : 'ti-alert-triangle');
		icon.style.marginRight = '.4rem';
		el.appendChild(icon);
		el.appendChild(document.createTextNode(msg));
		document.body.appendChild(el);
		setTimeout(function () { el.remove(); }, 2600);
	}
	function csrf() {
		var m = document.querySelector('meta[name="csrf-token"]');
		if (m) return m.getAttribute('content') || '';
		var i = document.querySelector('input[name="csrf_token"]');
		return i ? i.value : '';
	}
	function setLoading(btn, on) {
		if (!btn) return;
		if (on) {
			btn.disabled = true;
			btn._ltNodes = Array.prototype.slice.call(btn.childNodes);
			var sp = document.createElement('span');
			sp.className = 'spinner-border spinner-border-sm me-1';
			btn.replaceChildren(sp, document.createTextNode('处理中'));
		} else {
			btn.disabled = false;
			if (btn._ltNodes) btn.replaceChildren.apply(btn, btn._ltNodes);
		}
	}
	function badge(text, cls) {
		var s = document.createElement('span');
		s.className = 'badge ' + cls;
		s.textContent = text;
		return s;
	}
	// 领取/签到后就地更新余额、今日活跃、宝箱状态，不再整页拉取刷新
	function applyState(data) {
		if (!data) return;
		if (typeof data.balance !== 'undefined') {
			var b = container.querySelector('[data-task-balance]');
			if (b) b.textContent = data.balance;
		}
		if (typeof data.activity === 'undefined') return;
		var act = parseInt(data.activity, 10) || 0;
		container.querySelectorAll('[data-task-activity]').forEach(function (el) { el.textContent = act; });
		var bar = container.querySelector('[data-task-activity-bar]');
		if (bar && typeof data.activity_pct !== 'undefined') bar.style.width = (parseInt(data.activity_pct, 10) || 0) + '%';
		container.querySelectorAll('[data-task-tick]').forEach(function (tick) {
			tick.classList.toggle('is-on', act >= (parseInt(tick.getAttribute('data-task-tick'), 10) || 0));
		});
		var next = container.querySelector('[data-task-next]');
		if (next) {
			var diff = parseInt(data.next_diff, 10) || 0;
			next.textContent = diff > 0 ? '还差 ' + diff + ' 活跃开下一宝箱' : '今日活跃已达标，宝箱可开启';
		}
		container.querySelectorAll('[data-task-chest]').forEach(function (chest) {
			var th = parseInt(chest.getAttribute('data-threshold'), 10) || 0;
			if (act >= th) {
				chest.classList.add('is-ready');
				var diffEl = chest.querySelector('[data-task-chest-diff]');
				if (diffEl) {
					var btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'btn btn-sm btn-warning';
					btn.setAttribute('data-task-op', 'claim_chest');
					btn.setAttribute('data-id', chest.getAttribute('data-task-chest'));
					btn.textContent = '开宝箱';
					diffEl.replaceWith(btn);
				}
			} else {
				var d = chest.querySelector('[data-task-chest-diff]');
				if (d) d.textContent = '还差 ' + (th - act);
			}
		});
	}
	function markClaimed(btn) {
		var item = btn.closest('[data-task-item]');
		if (item) item.classList.remove('is-ready'), item.classList.add('is-claimed');
		var chest = btn.closest('[data-task-chest]');
		if (chest) chest.classList.remove('is-ready'), chest.classList.add('is-claimed');
		btn.replaceWith(badge('已领取', 'text-bg-secondary'));
	}
	var tabCache = {};
	function clearTabCache() { tabCache = {}; }
	function post(url, data, btn, done) {
		setLoading(btn, true);
		var body = new URLSearchParams();
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		body.append('csrf_token', csrf());
		fetch(url, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				var ok = parseInt(j.code, 10) === 0;
				toast(j.message || (ok ? '成功' : '失败'), ok);
				if (ok) applyState(j.data);
				setLoading(btn, false);
				if (done) done(ok, j);
			})
			.catch(function () { setLoading(btn, false); toast('网络异常，请重试', false); });
	}
	// 后台操作仍局部替换容器（专属选择器，不碰其他插件的容器）。
	// 拉取失败不再静默吞掉：有兜底地址就整页跳转，没有就红字提示，
	// 避免点 tab「无反应」。
	function refreshContainer(url, fallbackUrl) {
		var target = url || location.href;
		fetch(target, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
			.then(function (r) { return r.text(); })
			.then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.querySelector('[data-task-container]');
				var cur = document.querySelector('[data-task-container]');
				if (fresh && cur) {
					container = cur;
					cur.replaceChildren.apply(cur, Array.prototype.map.call(fresh.childNodes, function (n) { return document.importNode(n, true); }));
				} else if (fallbackUrl) location.href = fallbackUrl;
				else toast('页面加载失败，请刷新重试', false);
			})
			.catch(function () {
				if (fallbackUrl) location.href = fallbackUrl;
				else toast('网络异常，请重试', false);
			});
	}
	// 前台 tab：只拉任务列表片段，已访问过的 tab 走缓存零请求
	function switchTab(link) {
		var tab = link.getAttribute('data-task-tab');
		var wrap = container.querySelector('[data-task-list-wrap]');
		if (!wrap || !tab) return;
		container.querySelectorAll('[data-task-tab]').forEach(function (a) { a.classList.toggle('active', a === link); });
		if (wrap.getAttribute('data-task-current-tab') === tab) return;
		history.pushState(null, '', link.getAttribute('href'));
		var apply = function (html) {
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var list = doc.querySelector('.lt-list');
			if (list) wrap.replaceChildren(document.importNode(list, true));
			wrap.setAttribute('data-task-current-tab', tab);
		};
		if (tabCache[tab]) { apply(tabCache[tab]); return; }
		wrap.setAttribute('aria-busy', 'true');
		fetch(link.getAttribute('href'), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Task-Partial': '1' }, credentials: 'same-origin' })
			.then(function (r) { return r.text(); })
			.then(function (html) { tabCache[tab] = html; apply(html); })
			.catch(function () { toast('网络异常，请重试', false); })
			.then(function () { wrap.removeAttribute('aria-busy'); });
	}

	// 后台任务管理：子tab/搜索筛选/勾选批量
	function taskFilter() {
		var list = container.querySelector('[data-task-list]');
		if (!list) return;
		var period = 'all';
		var active = container.querySelector('[data-task-subtabs] .nav-link.active');
		if (active) period = active.getAttribute('data-task-period');
		var kw = (container.querySelector('[data-task-search]') || {}).value || '';
		kw = kw.trim().toLowerCase();
		var act = (container.querySelector('[data-task-filter-action]') || {}).value || '';
		var en = (container.querySelector('[data-task-filter-enabled]') || {}).value || '';
		var visible = 0;
		list.querySelectorAll('[data-task-row]').forEach(function (row) {
			var show = (period === 'all' || row.getAttribute('data-period') === period)
				&& (!act || row.getAttribute('data-action') === act)
				&& (en === '' || row.getAttribute('data-enabled') === en)
				&& (!kw || (row.getAttribute('data-search') || '').indexOf(kw) !== -1);
			row.classList.toggle('d-none', !show);
			if (!show) {
				var edit = list.querySelector('[data-task-edit-row="' + (row.querySelector('[data-task-check]') || {}).value + '"]');
				if (edit) edit.classList.add('d-none');
			} else visible++;
		});
		var empty = list.querySelector('[data-task-empty]');
		if (empty) empty.classList.toggle('d-none', visible > 0);
	}
	function batchBar() {
		var bar = container.querySelector('[data-task-batchbar]');
		if (!bar) return;
		var n = container.querySelectorAll('[data-task-check]:checked').length;
		bar.classList.toggle('d-none', n === 0);
		var c = bar.querySelector('[data-task-batch-count]');
		if (c) c.textContent = n;
		var all = container.querySelector('[data-task-check-all]');
		if (all) {
			var boxes = Array.prototype.filter.call(container.querySelectorAll('[data-task-check]'), function (b) {
				var row = b.closest('[data-task-row]');
				return row && !row.classList.contains('d-none');
			});
			var checked = boxes.filter(function (b) { return b.checked; }).length;
			all.checked = boxes.length > 0 && checked === boxes.length;
			all.indeterminate = checked > 0 && checked < boxes.length;
		}
	}

	// 全页只绑一个 click 监听
	document.addEventListener('click', function (e) {
		if (!rootOf(e.target)) return;
		var tabLink = e.target.closest('a[data-task-tab]');
		if (tabLink) { e.preventDefault(); switchTab(tabLink); return; }
		var partial = e.target.closest('a[data-task-partial]');
		if (partial) {
			e.preventDefault();
			var href = partial.getAttribute('href');
			history.pushState(null, '', href);
			refreshContainer(href, href);
			return;
		}
		var btn = e.target.closest('[data-task-op]');
		if (btn) {
			var op = btn.getAttribute('data-task-op');
			var front = op === 'signin' || op === 'claim_task' || op === 'claim_chest' || op === 'claim_all';
			var run = function () {
				var data = { op: op };
				if (op === 'claim_task' || op === 'delete_task') data.task_id = btn.getAttribute('data-id') || '';
				if (op === 'claim_chest' || op === 'delete_chest') data.chest_id = btn.getAttribute('data-id') || '';
				if (op === 'delete_task' || op === 'toggle_task' || op === 'delete_chest') data.id = btn.getAttribute('data-id') || '';
				post(location.pathname + location.search, data, btn, function (ok) {
					if (!ok) return;
					clearTabCache();
					if (!front) { refreshContainer(); return; }
					if (op === 'claim_task' || op === 'claim_chest') markClaimed(btn);
					else if (op === 'claim_all') {
						container.querySelectorAll('[data-task-op="claim_task"],[data-task-op="claim_chest"]').forEach(markClaimed);
					} else if (op === 'signin') {
						btn.disabled = true;
						btn.classList.remove('btn-primary');
						btn.classList.add('btn-outline-secondary');
						var label = btn.querySelector('[data-task-signin-label]');
						if (label) label.textContent = '今日已签到';
						var item = container.querySelector('[data-task-item][data-task-action="signin"]');
						if (item) {
							var target = parseInt(item.getAttribute('data-task-target'), 10) || 1;
							var count = item.querySelector('[data-task-count]');
							if (count) count.textContent = target + '/' + target;
							var barEl = item.querySelector('[data-task-bar]');
							if (barEl) barEl.style.width = '100%';
							var side = item.querySelector('.lt-item-side');
							var st = side ? side.querySelector('.badge') : null;
							if (st) {
								var claimBtn = document.createElement('button');
								claimBtn.type = 'button';
								claimBtn.className = 'btn btn-sm btn-primary lt-claim-btn';
								claimBtn.setAttribute('data-task-op', 'claim_task');
								claimBtn.setAttribute('data-id', item.getAttribute('data-task-item'));
								claimBtn.textContent = '领取';
								st.replaceWith(claimBtn);
								item.classList.add('is-ready');
							}
						}
					}
				});
			};
			var confirmMsg = btn.getAttribute('data-confirm');
			if (confirmMsg && window.XN && XN.confirm) XN.confirm(confirmMsg, run);
			else run();
			return;
		}
		var periodTab = e.target.closest('[data-task-period]');
		if (periodTab) {
			container.querySelectorAll('[data-task-period]').forEach(function (b) { b.classList.toggle('active', b === periodTab); });
			taskFilter();
			return;
		}
		if (e.target.closest('[data-task-add-toggle]')) {
			var card = container.querySelector('[data-task-add-card]');
			if (card) {
				card.classList.toggle('d-none');
				var active = container.querySelector('[data-task-subtabs] .nav-link.active');
				var period = active ? active.getAttribute('data-task-period') : 'all';
				var sel = card.querySelector('[name="period"]');
				if (sel && period !== 'all') sel.value = period;
				if (!card.classList.contains('d-none')) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
			}
			return;
		}
		var formCancel = e.target.closest('[data-task-form-cancel]');
		if (formCancel) {
			var form = formCancel.closest('form');
			if (form) form.reset();
			var addCard = formCancel.closest('[data-task-add-card],[data-chest-add-card]');
			if (addCard) { addCard.classList.add('d-none'); return; }
			var editRow = formCancel.closest('[data-task-edit-row],[data-chest-edit-row]');
			if (editRow) editRow.classList.add('d-none');
			return;
		}
		var editToggle = e.target.closest('[data-task-edit-toggle]');
		if (editToggle) {
			var row = container.querySelector('[data-task-edit-row="' + editToggle.getAttribute('data-task-edit-toggle') + '"]');
			if (row) row.classList.toggle('d-none');
			return;
		}
		var editBtn = e.target.closest('[data-task-edit]');
		if (editBtn) {
			try {
				var data = JSON.parse(editBtn.getAttribute('data-task-edit'));
				var editCard = container.querySelector('[data-task-edit-card]');
				if (editCard) {
					editCard.classList.remove('d-none');
					Object.keys(data).forEach(function (k) {
						var f = editCard.querySelector('[name="' + k + '"]');
						if (f) f.value = data[k];
					});
					editCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
				}
			} catch (err) {}
			return;
		}
		if (e.target.closest('[data-task-batch-clear]')) {
			container.querySelectorAll('[data-task-check]').forEach(function (b) { b.checked = false; });
			batchBar();
			return;
		}
		var batchBtn = e.target.closest('[data-task-batch]');
		if (batchBtn) {
			var mode = batchBtn.getAttribute('data-task-batch');
			var ids = Array.prototype.map.call(container.querySelectorAll('[data-task-check]:checked'), function (b) { return b.value; });
			if (!ids.length) return;
			var runBatch = function () {
				post(location.pathname + location.search, { op: 'batch_tasks', mode: mode, ids: ids.join(',') }, batchBtn, function (ok) { if (ok) refreshContainer(); });
			};
			if (mode === 'delete' && window.XN && XN.confirm) XN.confirm('确定删除已选的 ' + ids.length + ' 个任务？', runBatch);
			else runBatch();
			return;
		}
		if (e.target.closest('[data-chest-add]')) {
			var chestCard = container.querySelector('[data-chest-add-card]');
			if (chestCard) {
				chestCard.classList.toggle('d-none');
				if (!chestCard.classList.contains('d-none')) {
					chestCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
					var first = chestCard.querySelector('[name="threshold"]');
					if (first) first.focus();
				}
			}
			return;
		}
		var chestEditToggle = e.target.closest('[data-chest-edit-toggle]');
		if (chestEditToggle) {
			var chestRow = container.querySelector('[data-chest-edit-row="' + chestEditToggle.getAttribute('data-chest-edit-toggle') + '"]');
			if (chestRow) chestRow.classList.toggle('d-none');
			return;
		}
	});
	document.addEventListener('submit', function (e) {
		if (!rootOf(e.target)) return;
		var form = e.target.closest('[data-task-form]');
		if (form) {
			e.preventDefault();
			var data = {};
			form.querySelectorAll('input,select,textarea').forEach(function (f) { if (f.name) data[f.name] = f.value; });
			post(location.pathname + location.search, data, form.querySelector('[type="submit"]'), function (ok) { if (ok) refreshContainer(); });
			return;
		}
		var partialForm = e.target.closest('[data-task-partial-form]');
		if (partialForm) {
			e.preventDefault();
			var qs = new URLSearchParams(new FormData(partialForm)).toString();
			var action = partialForm.getAttribute('action') || location.pathname;
			var url = action + (qs ? (action.indexOf('?') === -1 ? '?' : '&') + qs : '');
			history.pushState(null, '', url);
			refreshContainer(url);
		}
	});
	// 搜索/勾选监听无条件绑（委托+closest 判断）：此前按首屏是否存在元素决定绑不绑，
	// 从概览页无刷新切到任务管理后搜索/勾选就没监听，点了没反应
	document.addEventListener('input', function (e) {
		if (rootOf(e.target) && e.target.closest('[data-task-search]')) taskFilter();
	});
	document.addEventListener('change', function (e) {
		if (!rootOf(e.target)) return;
		if (e.target.closest('[data-task-filter-action],[data-task-filter-enabled]')) taskFilter();
		if (e.target.closest('[data-task-check]')) batchBar();
		if (e.target.closest('[data-task-check-all]')) {
			var on = e.target.checked;
			container.querySelectorAll('[data-task-check]').forEach(function (b) {
				var row = b.closest('[data-task-row]');
				if (row && !row.classList.contains('d-none')) b.checked = on;
			});
			batchBar();
		}
	});
	// 后退恢复只在任务页处理，不再全站 popstate 整页刷新
	window.addEventListener('popstate', function () {
		var cur = document.querySelector('[data-task-container]');
		if (!cur) return;
		container = cur;
		var m = /tab[-=](daily|weekly|achieve)/.exec(location.href);
		var link = cur.querySelector('[data-task-tab="' + (m ? m[1] : 'daily') + '"]');
		if (link) switchTab(link);
	});
})();
