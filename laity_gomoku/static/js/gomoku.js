(function () {
	'use strict';
	// 五子棋：棋盘落子/开局/悔棋/认输/放弃全部 AJAX 无刷新；
	// 其余表单（搜索/筛选/保存/后台操作）与插件内链接（tab/分页）统一
	// AJAX + 内容区局部替换。事件委托在 document 上，局部替换后无需重绑。
	// 核心 XN.confirm 是回调式（非 Promise），确认后再提交。
	var CONTAINER_SEL = '.laity-gomoku-page, .laity-gomoku-admin';
	var SIZE = 15;

	var toast = function (msg, type) {
		if (typeof window.showToast === 'function') { window.showToast(msg, type); return; }
		if (window.XN && typeof window.XN.toast === 'function') { window.XN.toast(msg, type); return; }
		if (type === 'danger') window.alert(msg);
	};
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

	var csrfToken = function () {
		var input = document.querySelector('.laity-gomoku-page input[name="csrf_token"], .laity-gomoku-admin input[name="csrf_token"]');
		return input ? input.value : '';
	};
	var postJson = function (url, data) {
		var body = new FormData();
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		if (!data.csrf_token) body.append('csrf_token', csrfToken());
		return fetch(url, {
			method: 'POST', body: body, credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
		}).then(function (r) {
			return r.text().then(function (text) {
				try { return JSON.parse(text); }
				catch (err) { throw new Error('服务器返回异常，请刷新页面后重试'); }
			});
		});
	};

	// ---------- 安全 DOM 构建（不用 HTML 字符串赋值，防 DOM XSS 扫描误报/注入） ----------
	var makeIconLabel = function (iconClass, text) {
		var frag = document.createDocumentFragment();
		var icon = document.createElement('i');
		icon.className = iconClass;
		frag.appendChild(icon);
		frag.appendChild(document.createTextNode(text));
		return frag;
	};
	var setIconLabel = function (el, iconClass, text) {
		if (el) el.replaceChildren(makeIconLabel(iconClass, text));
	};
	var makeSpinner = function (extraClass) {
		var span = document.createElement('span');
		span.className = 'spinner-border spinner-border-sm' + (extraClass ? ' ' + extraClass : '');
		span.setAttribute('role', 'status');
		span.setAttribute('aria-hidden', 'true');
		return span;
	};

	// ---------- 棋盘渲染 ----------
	var cellPct = function (i) { return (i + 0.5) * 100 / SIZE; };
	var SVG_NS = 'http://www.w3.org/2000/svg';
	var svgEl = function (tag, attrs, text) {
		var el = document.createElementNS(SVG_NS, tag);
		Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
		if (typeof text !== 'undefined') el.textContent = text;
		return el;
	};
	var boardSvg = function () {
		var first = cellPct(0), last = cellPct(SIZE - 1);
		var svg = svgEl('svg', { viewBox: '0 0 100 100', preserveAspectRatio: 'none', 'aria-hidden': 'true' });
		for (var i = 0; i < SIZE; i++) {
			var p = cellPct(i).toFixed(3);
			svg.appendChild(svgEl('line', { x1: first, y1: p, x2: last, y2: p, stroke: '#8a6224', 'stroke-width': '0.22' }));
			svg.appendChild(svgEl('line', { x1: p, y1: first, x2: p, y2: last, stroke: '#8a6224', 'stroke-width': '0.22' }));
		}
		[3, 7, 11].forEach(function (x) {
			[3, 7, 11].forEach(function (y) {
				svg.appendChild(svgEl('circle', { cx: cellPct(x).toFixed(3), cy: cellPct(y).toFixed(3), r: '0.55', fill: '#8a6224' }));
			});
		});
		var cols = 'ABCDEFGHJKLMNO';
		for (var c = 0; c < SIZE; c++) {
			svg.appendChild(svgEl('text', { x: cellPct(c).toFixed(3), y: '2.1', 'font-size': '1.7', fill: '#7a5518', 'text-anchor': 'middle' }, cols[c]));
			svg.appendChild(svgEl('text', { x: '1.6', y: (cellPct(c) + 0.6).toFixed(3), 'font-size': '1.7', fill: '#7a5518', 'text-anchor': 'middle' }, String(SIZE - c)));
		}
		return svg;
	};
	// 在 boardEl 上渲染 moves 的前 upto 手；winLine 高亮；interactive 时点位可点
	var renderBoard = function (boardEl, moves, upto, winLine, interactive) {
		if (!boardEl) return;
		upto = typeof upto === 'number' ? upto : moves.length;
		var winSet = {};
		if (winLine) winLine.forEach(function (p) { winSet[p[0] + ',' + p[1]] = true; });
		var stoneAt = {};
		for (var i = 0; i < upto && i < moves.length; i++) {
			stoneAt[moves[i][0] + ',' + moves[i][1]] = { color: i % 2 === 0 ? 1 : 2, last: i === upto - 1 };
		}
		var frag = document.createDocumentFragment();
		frag.appendChild(boardSvg());
		if (winLine && winLine.length >= 2) {
			var wFirst = winLine[0], wLast = winLine[winLine.length - 1];
			var winSvg = svgEl('svg', { 'class': 'laity-gomoku-win-line', viewBox: '0 0 100 100', preserveAspectRatio: 'none', 'aria-hidden': 'true' });
			winSvg.appendChild(svgEl('line', {
				x1: cellPct(wFirst[0]).toFixed(3), y1: cellPct(wFirst[1]).toFixed(3),
				x2: cellPct(wLast[0]).toFixed(3), y2: cellPct(wLast[1]).toFixed(3),
				stroke: '#e03131', 'stroke-width': '0.55', 'stroke-linecap': 'round', opacity: '0.75'
			}));
			frag.appendChild(winSvg);
		}
		for (var y = 0; y < SIZE; y++) {
			for (var x = 0; x < SIZE; x++) {
				var key = x + ',' + y;
				var stone = stoneAt[key];
				var point = document.createElement('button');
				point.type = 'button';
				point.className = 'laity-gomoku-point';
				point.setAttribute('data-gomoku-point', key);
				point.style.left = cellPct(x).toFixed(3) + '%';
				point.style.top = cellPct(y).toFixed(3) + '%';
				point.setAttribute('aria-label', (x + 1) + '列' + (y + 1) + '行' + (stone ? (stone.color === 1 ? ' 黑子' : ' 白子') : ''));
				if (!(interactive && !stone)) point.tabIndex = -1;
				if (stone) {
					var stoneEl = document.createElement('span');
					stoneEl.className = 'laity-gomoku-stone laity-gomoku-stone--' + (stone.color === 1 ? 'black' : 'white')
						+ (stone.last ? ' laity-gomoku-stone--last' : '')
						+ (winSet[key] ? ' laity-gomoku-stone--win' : '');
					point.appendChild(stoneEl);
				}
				frag.appendChild(point);
			}
		}
		boardEl.replaceChildren(frag);
	};
	// ---------- 对局状态 ----------
	var game = null;       // 当前对局状态（服务端返回）
	var guestGame = null;  // 游客试玩本地状态
	var busy = false;
	var boardEl = function () { return document.querySelector('[data-gomoku-board]'); };
	var isGuest = function () {
		var b = boardEl();
		return b && b.getAttribute('data-guest') === '1';
	};
	var currentState = function () { return isGuest() ? guestGame : game; };

	var setStatus = function (text, type, thinking) {
		var el = document.querySelector('[data-gomoku-status]');
		if (!el) return;
		var textEl = document.createElement('span');
		textEl.textContent = text;
		if (thinking) el.replaceChildren(makeSpinner(''), textEl);
		else el.replaceChildren(textEl);
		el.className = 'alert lg-status alert-' + (type || 'info');
	};
	var newBetRequestId = function () {
		var input = document.querySelector('[data-gomoku-bet-request]');
		if (!input) return;
		input.value = 'g' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
	};
	var updateBetInfo = function () {
		var form = document.querySelector('form[data-gomoku-action="start"]');
		var info = document.querySelector('[data-gomoku-bet-info]');
		if (!form || !info) return;
		var label = form.getAttribute('data-credits-label') || '金币';
		var amountInput = form.querySelector('[data-gomoku-bet-amount]');
		var bet = amountInput ? parseInt(amountInput.value, 10) || 0 : 0;
		var multiplier = parseInt(form.getAttribute('data-bet-multiplier'), 10) || 300;
		var payout = Math.floor(bet * multiplier / 100);
		var balanceEl = document.querySelector('[data-gomoku-balance]');
		var balance = balanceEl ? parseInt(balanceEl.textContent, 10) || 0 : 0;
		var min = parseInt(form.getAttribute('data-bet-min'), 10) || 0;
		var max = parseInt(form.getAttribute('data-bet-max'), 10) || 0;
		var text = '当前余额 ' + balance + ' ' + label + ' · 战胜最强AI赔付 ' + (multiplier / 100) + ' 倍'
			+ ' · 获胜预计到账 ' + payout + ' ' + label + '（净赚 ' + (payout - bet) + '）'
			+ ' · 和棋退回 ' + bet + ' · 落败不退';
		if (bet < min || bet > max) text += ' · 投入需在 ' + min + ' - ' + max + ' 之间';
		else if (balance < bet) text += ' · ' + label + '不足，无法参与对局';
		info.textContent = text;
		info.className = 'lg-bet-info' + ((bet < min || bet > max || balance < bet) ? ' lg-bet-info--error' : '');
		form.querySelectorAll('[data-gomoku-bet-preset]').forEach(function (btn) {
			var active = parseInt(btn.getAttribute('data-gomoku-bet-preset'), 10) === bet;
			btn.classList.toggle('btn-primary', active);
			btn.classList.toggle('btn-outline-primary', !active);
		});
	};
	var syncControls = function () {
		var state = currentState();
		var playing = !!(state && state.result === 0);
		document.querySelectorAll('[data-gomoku-game-id]').forEach(function (input) {
			input.value = state && state.id ? state.id : 0;
		});
		['undo', 'resign', 'abandon'].forEach(function (name) {
			var btn = document.querySelector('[data-gomoku-' + name + '-btn]');
			if (btn) btn.disabled = !playing || busy;
		});
		var startBtn = document.querySelector('[data-gomoku-start-btn]');
		if (startBtn && !busy) {
			setIconLabel(startBtn, 'ti ti-player-play me-1',
				playing ? '放弃本局并重开' : (state ? '再来一局' : '开始对局'));
		}
		var abandonInput = document.querySelector('[data-gomoku-abandon-current]');
		if (abandonInput) abandonInput.value = playing ? '1' : '0';
		var meta = document.querySelector('[data-gomoku-meta]');
		if (meta) {
			meta.textContent = state
				? state.difficulty_label + ' · ' + (state.player_color === 1 ? '执黑先手' : '执白后手')
					+ ' · 已下 ' + state.move_count + ' 手'
					+ (state.undo_limit > 0 ? ' · 已悔棋 ' + state.undo_used + '/' + state.undo_limit + ' 次' : '')
					+ (state.bet_amount > 0
						? ' · 本局投入 ' + state.bet_amount + ' ' + (state.credits_label || '金币')
							+ (state.result === 0 ? ' · 获胜预计到账 ' + state.expected_payout
								: ' · 到账 ' + (state.payout_amount || 0))
						: '')
					+ (isGuest() ? ' · 游客试玩不计战绩' : '')
				: '15×15 标准棋盘，先连成五子者胜';
		}
		// 认输/放弃确认文案带上投入损失
		var betLoss = state && state.bet_amount > 0
			? '本局投入 ' + state.bet_amount + ' ' + (state.credits_label || '金币') + '将不退。' : '';
		var resignForm = document.querySelector('form[data-gomoku-action="resign"]');
		if (resignForm) resignForm.setAttribute('data-laity-confirm', '确认认输？本局将记为落败。' + betLoss);
		var abandonForm = document.querySelector('form[data-gomoku-action="abandon"]');
		if (abandonForm) abandonForm.setAttribute('data-laity-confirm', '确认放弃本局？放弃不计战绩。' + betLoss);
		// 对阵卡：执子/回合指示
		var selColor = document.querySelector('[name="player_color"]:checked');
		var playerColor = state ? state.player_color : (selColor ? parseInt(selColor.value, 10) : 1);
		var aiColor = playerColor === 1 ? 2 : 1;
		var setStone = function (sel, color) {
			var el = document.querySelector(sel);
			if (el) el.className = 'lg-stone-dot lg-stone-dot--' + (color === 1 ? 'black' : 'white');
		};
		setStone('[data-gomoku-player-stone]', playerColor);
		setStone('[data-gomoku-ai-stone]', aiColor);
		var pLabel = document.querySelector('[data-gomoku-player-color-label]');
		if (pLabel) pLabel.textContent = playerColor === 1 ? '执黑先手' : '执白后手';
		var aLabel = document.querySelector('[data-gomoku-ai-color-label]');
		if (aLabel) aLabel.textContent = aiColor === 1 ? '执黑先手' : '执白后手';
		var playingNow = !!(state && state.result === 0);
		var turnPlayer = document.querySelector('[data-gomoku-turn-player]');
		var turnAi = document.querySelector('[data-gomoku-turn-ai]');
		if (turnPlayer) turnPlayer.classList.toggle('d-none', !(playingNow && state.player_turn && !busy));
		if (turnAi) turnAi.classList.toggle('d-none', !(playingNow && (!state.player_turn || busy)));
		var sidePlayer = document.querySelector('[data-gomoku-side-player]');
		var sideAi = document.querySelector('[data-gomoku-side-ai]');
		if (sidePlayer) sidePlayer.classList.toggle('lg-turn-active', playingNow && state.player_turn && !busy);
		if (sideAi) sideAi.classList.toggle('lg-turn-active', playingNow && (!state.player_turn || busy));
		var board = boardEl();
		if (board) board.setAttribute('data-player-color', playerColor);
		updateBetInfo();
	};
	var applyState = function (state, message) {
		if (isGuest()) guestGame = state; else game = state;
		var b = boardEl();
		if (b) renderBoard(b, state ? state.moves : [], null, state ? state.win_line : null,
			!!(state && state.result === 0 && state.player_turn));
		if (message) {
			setStatus(message, state && state.result === 1 ? 'success'
				: state && state.result === 2 ? 'danger' : 'info');
		}
		syncControls();
	};
	var initBoard = function () {
		var b = boardEl();
		if (!b) { game = null; guestGame = null; return; }
		var raw = b.getAttribute('data-state');
		game = null; guestGame = null;
		if (raw) {
			try { game = JSON.parse(raw); } catch (err) { game = null; }
		}
		renderBoard(b, game ? game.moves : [], null, game ? game.win_line : null,
			!!(game && game.result === 0 && game.player_turn));
		newBetRequestId();
		syncControls();
	};

	var gameUrl = function () {
		var b = boardEl();
		return b ? b.getAttribute('data-url') : window.location.href;
	};
	var handleGameResult = function (res, fallbackMsg) {
		if (!res || parseInt(res.code, 10) !== 0) {
			toast((res && res.message) || '操作失败，请重试', 'danger');
			applyState(currentState());
			return false;
		}
		if (res.game) applyState(res.game, res.message || fallbackMsg);
		else if (res.message) setStatus(res.message);
		if (typeof res.balance !== 'undefined' && res.balance !== null) {
			document.querySelectorAll('[data-gomoku-balance]').forEach(function (bal) {
				bal.textContent = res.balance;
			});
			updateBetInfo();
		}
		if (res.stats) {
			var score = document.querySelector('[data-gomoku-my-score]');
			if (score) score.textContent = res.stats.score;
		}
		return true;
	};
	var withBusy = function (fn) {
		if (busy) return;
		busy = true;
		var b = boardEl();
		if (b) b.classList.add('laity-gomoku-board--busy');
		syncControls();
		var done = function () {
			busy = false;
			var bb = boardEl();
			if (bb) bb.classList.remove('laity-gomoku-board--busy');
			syncControls();
		};
		fn().then(done, done);
	};

	// 落子
	document.addEventListener('click', function (e) {
		var point = e.target && e.target.closest ? e.target.closest('[data-gomoku-point]') : null;
		if (!point) return;
		var b = boardEl();
		if (!b || !b.contains(point) || busy) return;
		var state = currentState();
		if (!state || state.result !== 0 || !state.player_turn) {
			if (!state) setStatus('先点击「开始对局」再落子', 'warning');
			return;
		}
		var parts = point.getAttribute('data-gomoku-point').split(',');
		var x = parseInt(parts[0], 10), y = parseInt(parts[1], 10);
		var occupied = state.moves.some(function (m) { return m[0] === x && m[1] === y; });
		if (occupied) return;
		// 先乐观落子，服务端返回后以权威状态为准
		var optimistic = JSON.parse(JSON.stringify(state));
		optimistic.moves.push([x, y]);
		optimistic.move_count = optimistic.moves.length;
		optimistic.player_turn = false;
		renderBoard(b, optimistic.moves, null, null, false);
		setStatus('AI 思考中…', 'info', true);
		withBusy(function () {
			if (isGuest()) {
				return postJson(gameUrl(), {
					op: 'guest_move', moves: JSON.stringify(optimistic.moves),
					player_color: state.player_color
				}).then(function (res) { handleGameResult(res); })
				.catch(function () { toast('落子失败：网络异常，请重试', 'danger'); applyState(currentState()); });
			}
			return postJson(gameUrl(), {
				op: 'move', game_id: state.id, x: x, y: y, seq: state.move_count
			}).then(function (res) { handleGameResult(res); })
			.catch(function () { toast('落子失败：网络异常，请重试', 'danger'); applyState(currentState()); });
		});
	});
	// 悬停提示
	document.addEventListener('mouseover', function (e) {
		var point = e.target && e.target.closest ? e.target.closest('[data-gomoku-point]') : null;
		document.querySelectorAll('.laity-gomoku-point--hover').forEach(function (el) {
			el.classList.remove('laity-gomoku-point--hover');
		});
		var state = currentState();
		if (point && state && state.result === 0 && state.player_turn && !point.querySelector('.laity-gomoku-stone')) {
			point.classList.add('laity-gomoku-point--hover');
		}
	});

	// 对局表单（开始/悔棋/认输/放弃）
	var submitGameForm = function (form) {
		var action = form.getAttribute('data-gomoku-action');
		var state = currentState();
		if (isGuest()) {
			if (action === 'start') {
				var color = (form.querySelector('[name="player_color"]:checked') || {}).value || 1;
				withBusy(function () {
					return postJson(gameUrl(), {
						op: 'guest_start', moves: '[]', player_color: color
					}).then(function (res) {
						if (handleGameResult(res, '试玩开始，轮到你落子')) toast('试玩对局开始（不计战绩）', 'success');
					}).catch(function () { toast('开局失败：网络异常，请重试', 'danger'); });
				});
			} else if (action === 'undo') {
				if (!state || state.result !== 0) return;
				if (state.undo_limit < 0) { toast('悔棋功能已关闭', 'danger'); return; }
				if (state.undo_limit > 0 && state.undo_used >= state.undo_limit) {
					toast('本局悔棋次数已用完（上限 ' + state.undo_limit + ' 次）', 'danger'); return;
				}
				var moves = state.moves.slice();
				var removedPlayer = false;
				while (moves.length) {
					var lastColor = (moves.length - 1) % 2 === 0 ? 1 : 2;
					moves.pop();
					if (lastColor === state.player_color) { removedPlayer = true; break; }
				}
				var turn = moves.length % 2 === 0 ? 1 : 2;
				if (removedPlayer && turn !== state.player_color && moves.length) moves.pop();
				if (!removedPlayer) { toast('还没有可悔的棋', 'danger'); return; }
				state.moves = moves;
				state.move_count = moves.length;
				state.undo_used += 1;
				state.player_turn = true;
				applyState(state, '已悔棋');
			} else if (action === 'resign' || action === 'abandon') {
				if (!state) return;
				state.result = action === 'resign' ? 2 : 4;
				state.player_turn = false;
				applyState(state, action === 'resign' ? '已认输，本局落败（试玩不计战绩）' : '已放弃本局');
			}
			return;
		}
		withBusy(function () {
			var data = {};
			new FormData(form).forEach(function (val, key) { data[key] = val; });
			return postJson(form.getAttribute('action') || gameUrl(), data)
				.then(function (res) {
					if (handleGameResult(res)) {
						toast(res.message || '操作成功', 'success');
						if (action === 'start') newBetRequestId();
					}
				})
				.catch(function () { toast('操作失败：网络异常，请重试', 'danger'); applyState(currentState()); });
		});
	};

	// ---------- 棋谱回放 ----------
	var replay = { moves: [], step: 0, timer: null, title: '' };
	var stopReplayPlay = function () {
		if (replay.timer) { clearInterval(replay.timer); replay.timer = null; }
		var btn = document.querySelector('[data-gomoku-replay-play]');
		setIconLabel(btn, 'ti ti-player-play me-1', '自动播放');
	};
	var renderReplay = function () {
		var panel = document.querySelector('[data-gomoku-replay-panel]');
		if (!panel) return;
		renderBoard(panel.querySelector('[data-gomoku-replay-board]'), replay.moves, replay.step, null, false);
		var status = panel.querySelector('[data-gomoku-replay-status]');
		if (status) {
			var who = replay.step === 0 ? '开局' : (replay.step % 2 === 1 ? '黑子' : '白子');
			status.textContent = '第 ' + replay.step + ' / ' + replay.moves.length + ' 手（' + who + '）';
		}
		var range = panel.querySelector('[data-gomoku-replay-range]');
		if (range) { range.max = replay.moves.length; range.value = replay.step; }
		var title = panel.querySelector('[data-gomoku-replay-title]');
		if (title) title.textContent = replay.title;
	};
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest(
			'[data-gomoku-replay],[data-gomoku-replay-close],[data-gomoku-replay-first],[data-gomoku-replay-prev],[data-gomoku-replay-next],[data-gomoku-replay-last],[data-gomoku-replay-play]') : null;
		if (!btn) return;
		var panel = document.querySelector('[data-gomoku-replay-panel]');
		if (btn.hasAttribute('data-gomoku-replay')) {
			try { replay.moves = JSON.parse(btn.getAttribute('data-moves') || '[]'); }
			catch (err) { replay.moves = []; }
			replay.title = btn.getAttribute('data-title') || '';
			replay.step = replay.moves.length;
			stopReplayPlay();
			if (panel) {
				panel.classList.remove('d-none');
				renderReplay();
				panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
			return;
		}
		if (!panel) return;
		if (btn.hasAttribute('data-gomoku-replay-close')) { stopReplayPlay(); panel.classList.add('d-none'); }
		else if (btn.hasAttribute('data-gomoku-replay-first')) { stopReplayPlay(); replay.step = 0; renderReplay(); }
		else if (btn.hasAttribute('data-gomoku-replay-prev')) { stopReplayPlay(); replay.step = Math.max(0, replay.step - 1); renderReplay(); }
		else if (btn.hasAttribute('data-gomoku-replay-next')) { stopReplayPlay(); replay.step = Math.min(replay.moves.length, replay.step + 1); renderReplay(); }
		else if (btn.hasAttribute('data-gomoku-replay-last')) { stopReplayPlay(); replay.step = replay.moves.length; renderReplay(); }
		else if (btn.hasAttribute('data-gomoku-replay-play')) {
			if (replay.timer) { stopReplayPlay(); return; }
			if (replay.step >= replay.moves.length) replay.step = 0;
			setIconLabel(btn, 'ti ti-player-pause me-1', '暂停');
			replay.timer = setInterval(function () {
				if (replay.step >= replay.moves.length) { stopReplayPlay(); return; }
				replay.step++;
				renderReplay();
			}, 700);
		}
	});
	document.addEventListener('input', function (e) {
		if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-gomoku-replay-range')) {
			stopReplayPlay();
			replay.step = parseInt(e.target.value, 10) || 0;
			renderReplay();
		}
	});

	// ---------- 内容区局部替换（tab/分页/搜索/后台操作） ----------
	var navSeq = 0;
	var partialLoad = function (url, push, fallbackOnError) {
		var container = document.querySelector(CONTAINER_SEL);
		if (!container) { window.location.href = url; return Promise.resolve(false); }
		var selector = container.classList.contains('laity-gomoku-admin') ? '.laity-gomoku-admin' : '.laity-gomoku-page';
		var seq = ++navSeq;
		var scrollY = window.scrollY || window.pageYOffset || 0;
		container.classList.add('laity-gomoku-loading');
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
			stopReplayPlay();
			container.replaceChildren.apply(container, Array.prototype.map.call(fresh.childNodes, function (node) {
				return document.importNode(node, true);
			}));
			container.classList.remove('laity-gomoku-loading');
			container.removeAttribute('aria-busy');
			initBoard();
			if (push) {
				try {
					if (new URL(url, window.location.href).href !== window.location.href) {
						window.history.pushState({ laityGomoku: true }, '', url);
					}
				} catch (err) { /* 地址栏同步失败不影响内容 */ }
			}
			window.scrollTo(0, scrollY);
			return true;
		}).catch(function () {
			if (seq !== navSeq) return false;
			container.classList.remove('laity-gomoku-loading');
			container.removeAttribute('aria-busy');
			if (fallbackOnError) { window.location.href = url; return false; }
			toast('加载失败：网络或服务器异常，请重试', 'danger');
			return false;
		});
	};
	window.addEventListener('popstate', function () {
		if (document.querySelector(CONTAINER_SEL)) partialLoad(window.location.href, false);
	});
	document.addEventListener('htmx:after:swap', initBoard);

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
	var submitGenericPost = function (form, submitter) {
		if (form.getAttribute('data-laity-submitting')) return;
		form.setAttribute('data-laity-submitting', '1');
		var isSave = form.hasAttribute('data-laity-ajax-save');
		var btn = submitter || form.querySelector('button[type="submit"]');
		var originalNodes = btn ? Array.prototype.slice.call(btn.childNodes) : [];
		var restoreOriginal = function () {
			if (btn) btn.replaceChildren.apply(btn, originalNodes);
		};
		form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
		if (btn) btn.replaceChildren(makeSpinner('me-1'), document.createTextNode(isSave ? '保存中…' : '处理中…'));
		var restore = function (savedText) {
			form.removeAttribute('data-laity-submitting');
			form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = false; });
			if (!btn) return;
			if (savedText) {
				btn.textContent = savedText;
				setTimeout(restoreOriginal, 1600);
			} else restoreOriginal();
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
				if (cur.pathname !== dst.pathname || (cur.searchParams.get('tab') || '') !== (dst.searchParams.get('tab') || '')) {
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
		var isGameForm = form.hasAttribute('data-gomoku-action');
		var confirmMsg = form.getAttribute('data-laity-confirm');
		// 重开对局时确认放弃当前局
		if (isGameForm && form.getAttribute('data-gomoku-action') === 'start') {
			var state = currentState();
			if (state && state.result === 0) {
				confirmMsg = '当前对局尚未结束，确认放弃本局并重开？放弃不计战绩。'
					+ (state.bet_amount > 0
						? '本局投入 ' + state.bet_amount + ' ' + (state.credits_label || '金币') + '将不退，新局另行扣除投入。' : '');
			}
		}
		var doSubmit = function () {
			if (isGameForm) submitGameForm(form);
			else submitGenericPost(form, e.submitter);
		};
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
		if (href.indexOf('laity_gomoku') === -1) return;
		var url;
		try { url = new URL(href, window.location.href); } catch (err) { return; }
		if (url.origin !== window.location.origin) return;
		e.preventDefault();
		e.stopPropagation();
		partialLoad(url.href, true);
	}, true);

	document.addEventListener('click', function (e) {
		var preset = e.target && e.target.closest ? e.target.closest('[data-gomoku-bet-preset]') : null;
		if (!preset) return;
		var input = document.querySelector('[data-gomoku-bet-amount]');
		if (input) {
			input.value = preset.getAttribute('data-gomoku-bet-preset');
			updateBetInfo();
		}
	});
	document.addEventListener('input', function (e) {
		if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-gomoku-bet-amount')) updateBetInfo();
	});
	document.addEventListener('change', function (e) {
		if (!e.target || !e.target.hasAttribute) return;
		if (e.target.hasAttribute('data-gomoku-color')) syncControls();
	});

	initBoard();
})();
