(function () {
	'use strict';

	/* ---------- 自有播放器（DOM 构建，文本一律 textContent） ---------- */
	var wmPlayers = [];
	function wmEl(tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) el.className = cls;
		if (text !== undefined && text !== null) el.textContent = String(text);
		return el;
	}
	function wmIcon(name) {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		svg.classList.add('wm-icon');
		var paths = {
			play: 'M8 5v14l11-7z',
			pause: 'M6 5h4v14H6zM14 5h4v14h-4z',
			prev: 'M6 6h2v12H6zM20 6v12L9 12z',
			next: 'M16 6h2v12h-2zM4 6v12l11-6z',
			volume: 'M4 9v6h4l5 4V5L8 9H4zM16 8c1.2 1 1.2 7 0 8l-1-1.2c.7-.8.7-4.8 0-5.6L16 8z',
			mute: 'M4 9v6h4l5 4V5L8 9H4zM16 9l6 6M22 9l-6 6',
			loop: 'M17 2l4 4-4 4V7H8a4 4 0 0 0-4 4v1H2v-1a6 6 0 0 1 6-6h9V2zM7 22l-4-4 4-4v3h9a4 4 0 0 0 4-4v-1h2v1a6 6 0 0 1-6 6H7v3z',
			shuffle: 'M4 5h4l10 14h4v-3h-3L9 2H4v3h3l2.2 3.1L7 11H4v3h4l2.7-3.8L13 13.4 10.8 16H4v3h4l11-14h3v3h-4L8 22H4v-3h3l2.2-3.1L7 13H4V5z',
			menu: 'M4 6h16v2H4zM4 11h16v2H4zM4 16h10v2H4z',
			lrc: 'M4 5h16v2H4zM4 10h16v2H4zM4 15h10v2H4zM17 14l5 3-5 3z'
		};
		var p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		p.setAttribute('d', paths[name] || paths.play);
		if (name === 'mute') { p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor'); p.setAttribute('stroke-width', '1.8'); }
		else p.setAttribute('fill', 'currentColor');
		svg.appendChild(p);
		return svg;
	}
	function wmFmtTime(sec) {
		if (!isFinite(sec) || sec < 0) sec = 0;
		sec = Math.floor(sec);
		var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
		var mm = (m < 10 ? '0' : '') + m, ss = (s < 10 ? '0' : '') + s;
		return h > 0 ? h + ':' + mm + ':' + ss : mm + ':' + ss;
	}
	function WmPlayer(opts) {
		var self = this;
		this.container = opts.container;
		this.tracks = opts.audio || [];
		this.theme = opts.theme || '#ad7a86';
		this.loopMode = opts.loop || 'all';
		this.orderMode = opts.order || 'list';
		this.list = { index: 0 };
		this.handlers = {};
		this.lrcType = opts.lrcType || 0;
		var box = this.container;
		box.classList.add('wm-player');
		if (this.lrcType) box.classList.add('wm-withlrc');
		if (this.tracks.length > 1) box.classList.add('wm-withlist');

		var body = wmEl('div', 'wm-body');
		this.pic = wmEl('button', 'wm-pic');
		this.pic.type = 'button';
		this.pic.setAttribute('aria-label', 'Play / Pause');
		this.picImg = wmEl('img', 'wm-pic-img');
		this.picImg.alt = '';
		this.picImg.draggable = false;
		this.picImg.style.display = 'none';
		var selfPic = this;
		this.picImg.addEventListener('error', function () { selfPic.picImg.style.display = 'none'; });
		this.picBtn = wmEl('span', 'wm-pic-btn');
		this.picBtn.appendChild(wmIcon('play'));
		this.pic.appendChild(this.picImg);
		this.pic.appendChild(this.picBtn);

		var info = wmEl('div', 'wm-info');
		var music = wmEl('div', 'wm-music');
		this.titleEl = wmEl('span', 'wm-title');
		this.artistEl = wmEl('span', 'wm-artist');
		music.appendChild(this.titleEl);
		music.appendChild(this.artistEl);

		this.lrcWrap = wmEl('div', 'wm-lrc');
		this.lrcContents = wmEl('div', 'wm-lrc-contents');
		this.lrcWrap.appendChild(this.lrcContents);
		if (!this.lrcType) this.lrcWrap.style.display = 'none';

		var controller = wmEl('div', 'wm-controller');
		this.barWrap = wmEl('div', 'wm-bar-wrap');
		this.bar = wmEl('div', 'wm-bar');
		this.loadedBar = wmEl('div', 'wm-loaded');
		this.playedBar = wmEl('div', 'wm-played');
		this.playedBar.style.background = this.theme;
		this.thumb = wmEl('span', 'wm-thumb');
		this.thumb.style.background = this.theme;
		this.playedBar.appendChild(this.thumb);
		this.bar.appendChild(this.loadedBar);
		this.bar.appendChild(this.playedBar);
		this.barWrap.appendChild(this.bar);

		var timeRow = wmEl('div', 'wm-time-row');
		var time = wmEl('span', 'wm-time');
		this.curTimeEl = wmEl('span', '', '00:00');
		this.durTimeEl = wmEl('span', '', '00:00');
		time.appendChild(this.curTimeEl);
		time.appendChild(document.createTextNode(' / '));
		time.appendChild(this.durTimeEl);
		var btns = wmEl('span', 'wm-btns');
		function mkBtn(icon, label) {
			var b = wmEl('button', 'wm-ctl-btn');
			b.type = 'button';
			b.title = label;
			b.setAttribute('aria-label', label);
			b.appendChild(wmIcon(icon));
			btns.appendChild(b);
			return b;
		}
		this.prevBtn = mkBtn('prev', 'Previous');
		this.playBtn = mkBtn('play', 'Play / Pause');
		this.nextBtn = mkBtn('next', 'Next');
		this.volBtn = mkBtn('volume', 'Volume');
		this.volBar = wmEl('span', 'wm-vol-bar');
		this.volFill = wmEl('span', 'wm-vol-fill');
		this.volFill.style.background = this.theme;
		this.volBar.appendChild(this.volFill);
		btns.appendChild(this.volBar);
		this.loopBtn = mkBtn('loop', 'Loop');
		this.orderBtn = mkBtn('menu', 'Order');
		this.lrcBtn = mkBtn('lrc', 'Lyrics');
		this.menuBtn = mkBtn('menu', 'Playlist');
		if (!this.lrcType) this.lrcBtn.style.display = 'none';
		if (this.tracks.length < 2) {
			this.prevBtn.style.display = 'none';
			this.nextBtn.style.display = 'none';
			this.menuBtn.style.display = 'none';
			this.orderBtn.style.display = 'none';
		}
		timeRow.appendChild(time);
		timeRow.appendChild(btns);
		controller.appendChild(this.barWrap);
		controller.appendChild(timeRow);
		info.appendChild(music);
		info.appendChild(this.lrcWrap);
		info.appendChild(controller);
		body.appendChild(this.pic);
		body.appendChild(info);
		box.appendChild(body);

		this.listWrap = wmEl('div', 'wm-list');
		this.listOl = wmEl('ol');
		this.listWrap.appendChild(this.listOl);
		if (opts.listMaxHeight) this.listWrap.style.maxHeight = opts.listMaxHeight + 'px';
		if (opts.listFolded || this.tracks.length < 2) this.listWrap.classList.add('wm-list-hide');
		box.appendChild(this.listWrap);
		this.renderList();

		this.audio = document.createElement('audio');
		this.audio.preload = opts.preload || 'metadata';
		this.audio.volume = typeof opts.volume === 'number' ? opts.volume : 0.8;
		box.appendChild(this.audio);
		this.mutex = !!opts.mutex;
		wmPlayers.push(this);

		this.lrc = {
			update: function () {},
			switch: function () { self.renderLrc(); }
		};

		this.pic.addEventListener('click', function () { self.toggle(); });
		this.playBtn.addEventListener('click', function () { self.toggle(); });
		this.prevBtn.addEventListener('click', function () { self.prev(); });
		this.nextBtn.addEventListener('click', function () { self.next(true); });
		this.menuBtn.addEventListener('click', function () { self.listWrap.classList.toggle('wm-list-hide'); });
		this.lrcBtn.addEventListener('click', function () {
			var hide = self.lrcWrap.style.display !== 'none';
			self.lrcWrap.style.display = hide ? 'none' : '';
			self.lrcBtn.classList.toggle('wm-btn-off', hide);
		});
		this.loopBtn.addEventListener('click', function () {
			self.loopMode = self.loopMode === 'all' ? 'one' : (self.loopMode === 'one' ? 'none' : 'all');
			self.loopBtn.classList.toggle('wm-btn-off', self.loopMode === 'none');
			self.loopBtn.classList.toggle('wm-btn-one', self.loopMode === 'one');
			self.loopBtn.title = 'Loop: ' + self.loopMode;
		});
		this.orderBtn.addEventListener('click', function () {
			self.orderMode = self.orderMode === 'list' ? 'random' : 'list';
			self.orderBtn.replaceChildren(wmIcon(self.orderMode === 'random' ? 'shuffle' : 'menu'));
			self.orderBtn.title = 'Order: ' + self.orderMode;
		});
		this.volBtn.addEventListener('click', function () {
			self.audio.muted = !self.audio.muted;
			self.syncVolume();
		});
		this.bindBar(this.barWrap, function (ratio) {
			if (self.audio.duration) {
				self.audio.currentTime = ratio * self.audio.duration;
				self.syncProgress();
			}
		});
		this.bindBar(this.volBar, function (ratio) {
			self.audio.muted = false;
			self.audio.volume = Math.max(0, Math.min(1, ratio));
			self.syncVolume();
		});

		['play', 'pause', 'ended', 'timeupdate', 'loadedmetadata', 'durationchange', 'progress', 'seeked', 'error'].forEach(function (ev) {
			self.audio.addEventListener(ev, function () {
				if (ev === 'play') {
					if (self.mutex) wmPlayers.forEach(function (p) { if (p !== self) p.pause(); });
					self.syncPlayIcon(true);
					self.emit('play');
				} else if (ev === 'pause') {
					self.syncPlayIcon(false);
					self.emit('pause');
				} else if (ev === 'ended') {
					self.onEnded();
				} else if (ev === 'error') {
					box.classList.add('wm-player-error');
				}
				self.syncProgress();
			});
		});

		this.switchTrack(0, false);
		this.syncVolume();
		if (opts.autoplay) this.play();
	}
	WmPlayer.prototype.on = function (ev, fn) {
		(this.handlers[ev] = this.handlers[ev] || []).push(fn);
	};
	WmPlayer.prototype.emit = function (ev) {
		(this.handlers[ev] || []).forEach(function (fn) { try { fn(); } catch (e) {} });
	};
	WmPlayer.prototype.bindBar = function (el, fn) {
		var dragging = false;
		function ratio(e) {
			var r = el.getBoundingClientRect();
			var x = (e.touches && e.touches[0]) ? e.touches[0].clientX : e.clientX;
			return Math.max(0, Math.min(1, (x - r.left) / (r.width || 1)));
		}
		el.addEventListener('pointerdown', function (e) {
			dragging = true;
			try { el.setPointerCapture(e.pointerId); } catch (err) {}
			fn(ratio(e));
			e.preventDefault();
		});
		el.addEventListener('pointermove', function (e) { if (dragging) fn(ratio(e)); });
		['pointerup', 'pointercancel'].forEach(function (ev) {
			el.addEventListener(ev, function () { dragging = false; });
		});
	};
	WmPlayer.prototype.renderList = function () {
		var self = this;
		this.listOl.replaceChildren();
		this.tracks.forEach(function (t, i) {
			var li = wmEl('li', i === self.list.index ? 'wm-list-current' : '');
			var cur = wmEl('span', 'wm-list-cur');
			cur.style.background = t.theme || self.theme;
			li.appendChild(cur);
			li.appendChild(wmEl('span', 'wm-list-index', i + 1));
			li.appendChild(wmEl('span', 'wm-list-title', t.name || ''));
			li.appendChild(wmEl('span', 'wm-list-author', t.artist || ''));
			li.addEventListener('click', function () {
				if (i === self.list.index) self.toggle();
				else { self.switchTrack(i, true); }
			});
			self.listOl.appendChild(li);
		});
	};
	WmPlayer.prototype.renderLrc = function () {
		var t = this.tracks[this.list.index] || {};
		var lines = wmParseLrc(t.lrc || '');
		var frag = document.createDocumentFragment();
		if (!lines.length && this.lrcType) {
			frag.appendChild(wmEl('p', '', ''));
		}
		lines.forEach(function (l) { frag.appendChild(wmEl('p', '', l.text)); });
		this.lrcContents.replaceChildren(frag);
		this.lrcContents.style.transform = 'translateY(0px)';
	};
	WmPlayer.prototype.switchTrack = function (index, autoplay) {
		if (!this.tracks.length) return;
		index = ((index % this.tracks.length) + this.tracks.length) % this.tracks.length;
		this.list.index = index;
		var t = this.tracks[index];
		this.titleEl.textContent = t.name || '';
		this.artistEl.textContent = t.artist ? ' - ' + t.artist : '';
		// 封面用 img + contain 完整原比例展示，不裁切不拉伸
		if (t.cover) {
			this.picImg.style.display = '';
			if (this.picImg.getAttribute('src') !== String(t.cover)) this.picImg.src = String(t.cover);
		} else {
			this.picImg.removeAttribute('src');
			this.picImg.style.display = 'none';
		}
		this.container.classList.remove('wm-player-error');
		this.audio.src = t.url || '';
		this.curTimeEl.textContent = '00:00';
		this.durTimeEl.textContent = '00:00';
		this.playedBar.style.width = '0%';
		this.loadedBar.style.width = '0%';
		this.renderList();
		this.renderLrc();
		this.emit('listswitch');
		if (autoplay) this.play();
	};
	WmPlayer.prototype.play = function () {
		var p = this.audio.play();
		if (p && p.catch) p.catch(function () {});
	};
	WmPlayer.prototype.pause = function () { this.audio.pause(); };
	WmPlayer.prototype.toggle = function () {
		if (this.audio.paused) this.play(); else this.pause();
	};
	WmPlayer.prototype.randomIndex = function () {
		if (this.tracks.length < 2) return 0;
		var n = this.list.index;
		while (n === this.list.index) n = Math.floor(Math.random() * this.tracks.length);
		return n;
	};
	WmPlayer.prototype.next = function (manual) {
		if (this.orderMode === 'random') { this.switchTrack(this.randomIndex(), true); return; }
		if (this.list.index >= this.tracks.length - 1) {
			if (this.loopMode === 'all' || manual) this.switchTrack(0, true);
			else this.pause();
			return;
		}
		this.switchTrack(this.list.index + 1, true);
	};
	WmPlayer.prototype.prev = function () {
		if (this.audio.currentTime > 3) { this.audio.currentTime = 0; return; }
		this.switchTrack(this.list.index - 1, true);
	};
	WmPlayer.prototype.onEnded = function () {
		if (this.loopMode === 'one') {
			this.audio.currentTime = 0;
			this.play();
			return;
		}
		if (this.tracks.length < 2) {
			if (this.loopMode === 'all') { this.audio.currentTime = 0; this.play(); }
			return;
		}
		this.next(false);
	};
	WmPlayer.prototype.syncPlayIcon = function (playing) {
		this.picBtn.replaceChildren(wmIcon(playing ? 'pause' : 'play'));
		this.playBtn.replaceChildren(wmIcon(playing ? 'pause' : 'play'));
		this.container.classList.toggle('wm-playing', !!playing);
	};
	WmPlayer.prototype.syncVolume = function () {
		var v = this.audio.muted ? 0 : this.audio.volume;
		this.volFill.style.width = Math.round(v * 100) + '%';
		this.volBtn.replaceChildren(wmIcon(v === 0 ? 'mute' : 'volume'));
	};
	WmPlayer.prototype.syncProgress = function () {
		var d = this.audio.duration || 0, c = this.audio.currentTime || 0;
		this.curTimeEl.textContent = wmFmtTime(c);
		this.durTimeEl.textContent = wmFmtTime(d);
		this.playedBar.style.width = (d ? Math.min(100, c / d * 100) : 0) + '%';
		try {
			if (d && this.audio.buffered.length) {
				this.loadedBar.style.width = Math.min(100, this.audio.buffered.end(this.audio.buffered.length - 1) / d * 100) + '%';
			}
		} catch (e) {}
	};

	/* ---------- 帖子内播放器 ---------- */
	function initPlayer(box) {
		if (!box || box.dataset.wikiMusicInit) return;
		box.dataset.wikiMusicInit = '1';
		var state = box.querySelector('.wiki-music-state');
		function fail(text) {
			if (state) {
				state.textContent = text || box.dataset.fail || '';
				state.classList.add('wiki-music-state-fail');
			}
		}
		var data = new FormData();
		data.set('type', box.dataset.type || '');
		data.set('value', box.dataset.value || '');
		data.set('csrf_token', box.dataset.csrf || '');
		fetch(box.dataset.url, {
			method: 'POST', body: data, credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }
		}).then(function (r) { return r.json(); }).then(function (j) {
			if (parseInt(j && j.code, 10) !== 0 || !j.tracks || !j.tracks.length) {
				fail((j && j.message) || box.dataset.fail);
				return;
			}
			
			var hasLrc = false;
			var parsedList = [];
			var trackIds = [];
			// 歌单曲目不预下全部歌词（上百首逐首抓太慢），切到哪首懒加载哪首；
			// 服务端带 id 且歌词开关开着时，先把歌词区建起来
			var lazyLrc = !!parseInt(j.lyric, 10) && j.tracks.some(function (t) { return t && t.id; });
			var audio = j.tracks.map(function (t) {
				// 先解析（含 offset 偏移）再喂播放器，原始 LRC 直喂会错位/丢行
				var lines = wmParseLrc(t.lrc || '');
				parsedList.push(lines.length ? lines : null);
				trackIds.push(t.id ? String(t.id) : '');
				if (lines.length) hasLrc = true;
				return {
					name: t.name || box.dataset.title || '',
					artist: t.artist || '',
					url: t.url || '',
					cover: t.cover || '',
					lrc: lines.length ? wmFormatLrc(lines) : ''
				};
			});
			if (lazyLrc) hasLrc = true;
			box.replaceChildren();
			var ap = new WmPlayer({
				container: box,
				autoplay: !!parseInt(j.autoplay, 10),
				theme: '#ad7a86',
				loop: 'all',
				order: 'list',
				preload: 'metadata',
				volume: 0.8,
				mutex: true,
				lrcType: hasLrc ? 1 : 0,
				listFolded: audio.length > 8,
				listMaxHeight: 320,
				audio: audio
			});
			if (hasLrc) setupLyricSync(ap, box, parsedList, trackIds);
		}).catch(function () { fail(box.dataset.fail); });
	}

	function initPlayers() {
		var boxes = document.querySelectorAll('[data-wiki-music]');
		for (var i = 0; i < boxes.length; i++) initPlayer(boxes[i]);
	}



	/* ---------- 歌词同步：插件独占同步，每 100ms 按 currentTime
	 * 重算高亮+居中位置并无条件落位。offset 正值表示歌词提前
	 * 显示，实际时间 = 时间戳 - offset。 */
	function wmParseLrc(text) {
		var offset = 0, lines = [];
		var rawLines = String(text || '').split(/\r?\n/);
		// offset 标签可能出现在歌词行之后，先整篇扫一遍再解析，
		// 否则标签之前的行不带偏移、整首歌词前后错位不一致
		rawLines.forEach(function (raw) {
			var om = raw.match(/\[offset:\s*([+-]?\d+(?:\.\d+)?)\s*\]/i);
			if (om) offset = parseFloat(om[1]) / 1000;
		});
		rawLines.forEach(function (raw) {
			if (/\[offset:\s*[+-]?\d+(?:\.\d+)?\s*\]/i.test(raw) && !/\[\d{1,3}:\d{1,2}/.test(raw)) return;
			var stamps = [], m, re = /\[(\d{1,3}):(\d{1,2})(?:[.:](\d{1,3}))?\]/g;
			while ((m = re.exec(raw)) !== null) {
				var frac = m[3] ? parseInt(m[3], 10) / Math.pow(10, m[3].length) : 0;
				stamps.push(parseInt(m[1], 10) * 60 + parseInt(m[2], 10) + frac);
			}
			if (!stamps.length) return;
			var txt = raw.replace(/\[[^\]]*\]/g, '').replace(/<\d{1,3}:\d{1,2}(?:[.:]\d{1,3})?>/g, '').trim();
			if (!txt) return;
			stamps.forEach(function (t) { lines.push({ t: Math.max(0, t - offset), text: txt }); });
		});
		lines.sort(function (a, b) { return a.t - b.t; });
		return lines;
	}
	function wmFormatLrc(lines) {
		return lines.map(function (l) {
			// 保留毫秒精度且分钟不封顶，避免回格式化时每行被挪动
			var totalMs = Math.max(0, Math.round(l.t * 1000));
			var min = Math.floor(totalMs / 60000);
			var sec = Math.floor((totalMs % 60000) / 1000);
			var ms = totalMs % 1000;
			var mm = (min < 10 ? '0' : '') + min;
			var ss = (sec < 10 ? '0' : '') + sec;
			var mss = (ms < 100 ? '0' : '') + (ms < 10 ? '0' : '') + ms;
			return '[' + mm + ':' + ss + '.' + mss + ']' + l.text;
		}).join('\n');
	}
	function setupLyricSync(ap, box, parsedList, trackIds) {
		if (!ap || !ap.audio) return;
		var loading = {};
		var retryAt = {};
		var retryCount = {};
		function currentTrack() {
			return (ap.list && typeof ap.list.index === 'number') ? ap.list.index : 0;
		}
		function renderLines(lines) {
			var contents = box.querySelector('.wm-lrc-contents');
			if (!contents) return;
			var frag = document.createDocumentFragment();
			lines.forEach(function (l) {
				var p = document.createElement('p');
				p.textContent = l.text;
				frag.appendChild(p);
			});
			contents.replaceChildren(frag);
		}
		// 歌单懒加载：切到哪首抓哪首歌词，抓到后若还在这一首就重渲染并对齐
		function ensureLyric(track) {
			if (parsedList[track] !== null || loading[track]) return;
			if (retryAt[track] && Date.now() < retryAt[track]) return;
			var id = trackIds && trackIds[track];
			if (!id) { parsedList[track] = []; return; }
			loading[track] = true;
			var data = new FormData();
			data.set('id', id);
			data.set('csrf_token', box.dataset.csrf || '');
			var url = box.dataset.lyricUrl || String(box.dataset.url || '').replace(/music-resolve/, 'music-lyric');
			var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
			var abortTimer = ctrl ? setTimeout(function () { try { ctrl.abort(); } catch (e) {} }, 10000) : null;
			fetch(url, {
				method: 'POST', body: data, credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' },
				signal: ctrl ? ctrl.signal : undefined
			}).then(function (r) { return r.json(); }).then(function (j) {
				if (parseInt(j && j.code, 10) === 0 && j.lrc) {
					parsedList[track] = wmParseLrc(j.lrc);
					if (currentTrack() === track && parsedList[track].length) {
						renderLines(parsedList[track]);
						sync();
					}
				} else {
					// 抓取失败/空歌词不写死为空：5 秒后允许重试，
					// 防一次网络抖动整首歌都没歌词；但纯音乐等确实无歌词时
					// 服务端也回空，无上限重试会每 5 秒无限发请求，故封顶 6 次后放弃
					retryCount[track] = (retryCount[track] || 0) + 1;
					if (retryCount[track] >= 6) parsedList[track] = [];
					else retryAt[track] = Date.now() + 5000;
				}
			}).catch(function () {
				retryCount[track] = (retryCount[track] || 0) + 1;
				if (retryCount[track] >= 6) parsedList[track] = [];
				else retryAt[track] = Date.now() + 5000;
			})
				.then(function () {
					loading[track] = false;
					if (abortTimer) clearTimeout(abortTimer);
				});
		}
		var syncTimer = null;
		function sync() {
			// htmx 换页后播放器 DOM 已脱离页面：停播并清定时器，防残留播放累积
			if (!document.contains(box)) {
				if (syncTimer) { clearInterval(syncTimer); syncTimer = null; }
				try { ap.pause(); } catch (e) {}
				return;
			}
			try {
				var track = currentTrack();
				ensureLyric(track);
				var lines = parsedList[track];
				var wrap = box.querySelector('.wm-lrc');
				var contents = box.querySelector('.wm-lrc-contents');
				if (!wrap || !contents) return;
				if (!lines || !lines.length) {
					contents.style.transform = 'translateY(0px)';
					contents.style.webkitTransform = 'translateY(0px)';
					return;
				}
				var ps = contents.getElementsByTagName('p');
				// 切歌渲染行数与解析不一致时（懒加载/空行差异），
				// 按解析结果重渲染，保证高亮行号与时间轴一一对应；
				// 懒加载曲目切回时 renderLrc 只留一个空行占位，歌词恰好只有
				// 一行时行数相等会漏重渲染、歌词一直空白，故首行文本也比对
				if (ps.length !== lines.length || (ps[0] && ps[0].textContent !== lines[0].text)) {
					renderLines(lines);
					ps = contents.getElementsByTagName('p');
				}
				var now = ap.audio.currentTime || 0;
				// 二分找当前行：最后一个时间 <= 进度的行；首行未到时停在首行
				var lo = 0, hi = lines.length - 1, idx = 0;
				while (lo <= hi) {
					var mid = (lo + hi) >> 1;
					if (lines[mid].t <= now) { idx = mid; lo = mid + 1; } else hi = mid - 1;
				}
				// 无条件落位：不做同行提前返回，避免位置被别处改掉后长期不纠正
				for (var i = 0; i < ps.length; i++) {
					ps[i].classList.toggle('wm-lrc-current', i === idx);
				}
				// 按当前行在容器内的真实位置居中，不按固定行高推算：
				// 真站论坛/主题 CSS 若给 p 加了 margin，固定行高推算会
				// 逐行累积漂移，越往后当前行离中心越远，看着像不同步
				var cur = ps[idx];
				var lineH = (cur && cur.offsetHeight) || 16;
				// 容器已定位，offsetTop 即当前行在歌词列表内的真实偏移
				// （含外部 CSS 可能撑开的行距），不按固定行高推算
				var top = cur ? cur.offsetTop : idx * lineH;
				var y = Math.round(wrap.clientHeight / 2 - lineH / 2 - top);
				contents.style.transform = 'translateY(' + y + 'px)';
				contents.style.webkitTransform = 'translateY(' + y + 'px)';
			} catch (e) {}
		}
		['timeupdate', 'seeked', 'seeking', 'play', 'pause', 'loadedmetadata', 'ended', 'ratechange']
			.forEach(function (ev) { ap.audio.addEventListener(ev, sync); });
		if (typeof ap.on === 'function') {
			ap.on('listswitch', function () { setTimeout(sync, 30); });
			ap.on('play', sync);
			ap.on('pause', sync);
		}
		// timeupdate 频率低（约 4 次/秒），50ms 定时器保证换行不滞后
		syncTimer = setInterval(sync, 50);
		sync();
	}
	/* ---------- 输入识别（与服务端 WikiMusicService::normalizeInput 同口径） ---------- */
	function wmClean(raw) {
		var t = String(raw || '').replace(/[\u200B-\u200D\uFEFF]/g, '');
		var fw = {'０':'0','１':'1','２':'2','３':'3','４':'4','５':'5','６':'6','７':'7','８':'8','９':'9',
			'：':':','／':'/','？':'?','＝':'=','＆':'&','＃':'#','．':'.','－':'-','＿':'_','％':'%'};
		t = t.replace(/[０-９：／？＝＆＃．－＿％]/g, function (c) { return fw[c] || c; });
		t = t.trim().replace(/^[\s"'“”‘’《》「」【】<>]+|[\s"'“”‘’《》「」【】<>]+$/g, '');
		return t.trim();
	}
	function wmOk(type, value) { return { ok: true, type: type, value: value, error: '' }; }
	function wmFail(type, error) { return { ok: false, type: type, value: '', error: error }; }
	function wmIdList(text) {
		if (!/^(?:MUSIC_)?\d{1,20}(?:[\s,，、;；|]+(?:MUSIC_)?\d{1,20})*[\s,，、;；|]*$/i.test(text)) return null;
		var ids = [], mm = text.match(/\d{1,20}/g) || [];
		mm.forEach(function (id) { if (ids.indexOf(id) < 0) ids.push(id); });
		return ids;
	}
	function wmDirectError(url) {
		var host = '';
		try { host = new URL(url).hostname.toLowerCase(); } catch (e) { return 'badDirect'; }
		if (host === 'localhost' || /\.local$/.test(host) || /\.internal$/.test(host) || /\.invalid$/.test(host)
			|| /^127\./.test(host) || /^10\./.test(host) || /^192\.168\./.test(host)
			|| /^172\.(1[6-9]|2\d|3[01])\./.test(host) || host === '::1') return 'privateDirect';
		return 'badDirect';
	}
	function wmValidDirect(url) {
		url = String(url || '').trim();
		if (!url || url.length > 2000 || !/^https?:\/\//i.test(url)) return '';
		var u;
		try { u = new URL(url); } catch (e) {
			// 含中文/空格文件名时 URL 可能仍可解析；失败则手动编码后再试
			try { u = new URL(url.replace(/ /g, '%20')); } catch (e2) { return ''; }
		}
		if (u.username || u.password) return '';
		var host = u.hostname.toLowerCase();
		if (!host || wmDirectError(url) === 'privateDirect') return '';
		if (!/^\d+\.\d+\.\d+\.\d+$/.test(host) && host.indexOf('.') < 0) return '';
		var path = u.pathname.split('/').map(function (seg) {
			if (!seg) return seg;
			try { return encodeURIComponent(decodeURIComponent(seg)); } catch (e) { return encodeURIComponent(seg); }
		}).join('/');
		return u.protocol + '//' + host + (u.port ? ':' + u.port : '') + path + (u.search || '');
	}
	function wmExtractDirect(text, force) {
		if (/^https?:\/\//i.test(text)) {
			var url = text.trim(), m;
			if ((m = url.match(/^(https?:\/\/\S+\.(?:mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:\?\S*)?)\s+\S/i))) url = m[1];
			if (force || /\.(mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:[?#]|$)/i.test(url)
				|| /[?&][^=\s]+=[^&\s]*\.(mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:&|$)/i.test(url)) {
				return url.replace(/[。；：！？）】》"']+$/, '');
			}
			return '';
		}
		var m2 = text.match(/https?:\/\/[^\s<>"']+\.(?:mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:\?[^\s<>"']*)?/i);
		return m2 ? m2[0].replace(/[。；：！？）】》"']+$/, '') : '';
	}
	function wmNormalize(type, raw) {
		if (['song', 'playlist', 'kuwo', 'mp3'].indexOf(type) < 0) type = 'song';
		var text = wmClean(raw);
		if (!text) return wmFail(type, 'empty');
		if (text.length > 4000) return wmFail(type, 'tooLong');
		// 纯数字 ID 最高优先级，直接通过，绝不进直链校验
		var ids = wmIdList(text);
		if (ids !== null) {
			// MUSIC_ 前缀是酷我 ID，强制归酷我（与所选类型无关）
			if (/MUSIC_/i.test(text)) {
				if (ids.length > 1) return wmFail('kuwo', 'multipleSingle');
				return wmOk('kuwo', ids[0]);
			}
			if (type === 'mp3') return wmFail(type, 'needDirect');
			if (type === 'song') {
				if (ids.length > 20) return wmFail(type, 'tooMany');
				return wmOk('song', ids.join(','));
			}
			if (ids.length > 1) return wmFail(type, 'multipleSingle');
			return wmOk(type, ids[0]);
		}
		var m;
		if ((m = text.match(/(?:https?:\/\/)?163cn\.tv\/([A-Za-z0-9]{4,32})/i))) {
			return wmOk(type === 'playlist' ? 'playlist' : 'song', 'https://163cn.tv/' + m[1]);
		}
		var host = '(?:music\\.163\\.com|y\\.music\\.163\\.com)';
		if ((m = text.match(new RegExp(host + '(?:/m)?(?:/#)?/playlist(?:/(\\d{1,20})|[/?#][^\\s]*?[?&#]id=(\\d{1,20}))', 'i')))
			|| (m = text.match(new RegExp(host + '[^\\s]*?[#/]playlist\\?id=(\\d{1,20})', 'i')))) {
			return wmOk('playlist', m[1] || m[2]);
		}
		var sids = [], re = new RegExp(host + '(?:/m)?(?:/#)?/song(?:/(\\d{1,20})|[/?#][^\\s]*?[?&#]id=(\\d{1,20}))', 'gi'), sm;
		while ((sm = re.exec(text)) !== null) {
			var sid = sm[1] || sm[2];
			if (sid && sids.indexOf(sid) < 0) sids.push(sid);
		}
		re = new RegExp(host + '[^\\s]*?[#/]song\\?id=(\\d{1,20})', 'gi');
		while ((sm = re.exec(text)) !== null) if (sids.indexOf(sm[1]) < 0) sids.push(sm[1]);
		if (sids.length) {
			if (sids.length > 20) return wmFail('song', 'tooMany');
			return wmOk('song', sids.join(','));
		}
		if ((m = text.match(/kuwo\.cn[^\s]*?\/play_detail\/(\d{1,20})/i))
			|| (m = text.match(/kuwo\.cn[^\s]*?[?&#](?:musicId|rid|sourceId)=(?:MUSIC_)?(\d{1,20})/i))
			|| (m = text.match(/\bMUSIC_(\d{1,20})\b/i))
			|| (m = text.match(/(?:^|[?&#\s])(?:musicId|rid)=(?:MUSIC_)?(\d{1,20})/i))) {
			return wmOk('kuwo', m[1]);
		}
		var url = wmExtractDirect(text, type === 'mp3');
		if (url) {
			var valid = wmValidDirect(url);
			if (valid) return wmOk('mp3', valid);
			return wmFail('mp3', wmDirectError(url));
		}
		if (type === 'mp3') {
			return wmFail('mp3', /^https?:\/\//i.test(text) ? wmDirectError(text) : 'needDirect');
		}
		// 专辑/歌手/节目等网易云链接不是歌曲/歌单，不能落入 id= 兜底误判
		if (new RegExp(host + '[^\\s]*?/(?:album|artist|program|mv|djradio|radio)(?:/|\\?|#)', 'i').test(text)) {
			return wmFail(type, 'noId');
		}
		var found = [], fre = /(?:^|[?&#\s])id=(\d{1,20})/gi, fm;
		while ((fm = fre.exec(text)) !== null) if (found.indexOf(fm[1]) < 0) found.push(fm[1]);
		if (found.length) {
			if (type === 'song') return wmOk('song', found.slice(0, 20).join(','));
			if (found.length > 1) return wmFail(type, 'multipleSingle');
			return wmOk(type, found[0]);
		}
		return wmFail(type, 'noId');
	}

	/* ---------- 发帖插入 ---------- */
	function initInsert() {
		var modalEl = document.querySelector('[data-wiki-music-modal]');
		var openBtn = document.querySelector('[data-wiki-music-open]');
		if (!modalEl || !openBtn || modalEl.dataset.wikiMusicInit) return;
		modalEl.dataset.wikiMusicInit = '1';
		modalEl.dataset.wikiMusicJsVersion = '1.4.7';
		// 后台来源开关以模板下发的清单为准：即使页面里混入旧弹窗节点，
		// 也剔除未开启来源（例如只开网易云+歌单时绝不显示酷我/直链）。
		var enabledTypes = String(modalEl.dataset.enabledTypes || '').split(',').filter(Boolean);
		if (enabledTypes.length) {
			Array.prototype.forEach.call(modalEl.querySelectorAll('input[name="wiki_music_type"]'), function (radio) {
				if (enabledTypes.indexOf(radio.value) < 0) {
					var item = radio.closest ? radio.closest('.wiki-music-type-item') : radio.parentNode;
					if (item && item.parentNode) item.parentNode.removeChild(item);
				}
			});
		}
		var valueInput = modalEl.querySelector('[data-wiki-music-value]');
		var errorBox = modalEl.querySelector('[data-wiki-music-error]');
		var inserted = document.querySelector('[data-wiki-music-inserted]');
		var modal = null;
		function getModal() {
			if (!modal && window.bootstrap && window.bootstrap.Modal) {
				modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
			}
			return modal;
		}
		function showError(text) {
			if (!errorBox) return;
			errorBox.textContent = text || '';
			errorBox.classList.toggle('d-none', !text);
		}
		openBtn.addEventListener('click', function () {
			currentType();
			showError('');
			var m = getModal();
			if (m) m.show();
		});
		modalEl.addEventListener('change', function (ev) {
			var radio = ev.target.closest ? ev.target.closest('input[name="wiki_music_type"]') : null;
			if (radio && valueInput) {
				valueInput.placeholder = radio.dataset.placeholder || '';
				showError('');
			}
		});
		function enabledRadios() {
			return Array.prototype.slice.call(modalEl.querySelectorAll('input[name="wiki_music_type"]'));
		}
		function currentType() {
			// 只认弹窗内实际渲染（后台已开启）的类型；无选中/选中值不在开启列表时
			// 自动回到已开启的第一种，绝不串到未开启的 mp3 等分支
			var radios = enabledRadios();
			if (!radios.length) return '';
			var checked = modalEl.querySelector('input[name="wiki_music_type"]:checked');
			var valid = checked && radios.indexOf(checked) >= 0;
			if (!valid) {
				checked = radios[0];
				checked.checked = true;
				if (valueInput) valueInput.placeholder = checked.dataset.placeholder || '';
			}
			return checked.value;
		}
		function errorText(n) {
			var d = modalEl.dataset;
			if (n.error === 'noId') return d['errNo' + n.type.charAt(0).toUpperCase() + n.type.slice(1) + 'Id'] || d.bad || '';
			var map = { empty: d.empty, needDirect: d.errNeedDirect, badDirect: d.errBadDirect,
				privateDirect: d.errPrivateDirect, multipleSingle: d.errMultipleSingle,
				tooMany: d.errTooMany, tooLong: d.errTooLong };
			return map[n.error] || d.bad || '';
		}
		var confirmBtn = modalEl.querySelector('[data-wiki-music-confirm]');
		if (confirmBtn) confirmBtn.addEventListener('click', function () {
			var type = currentType();
			if (!type) { showError(modalEl.dataset.bad || ''); return; }
			var value = valueInput ? valueInput.value : '';
			var n = wmNormalize(type, value);
			if (!n.ok) { showError(errorText(n)); return; }
			// 链接实际来源与所选不一致：已开启则自动切换，未开启给具体提示
			var radios = enabledRadios();
			var target = null;
			radios.forEach(function (r) { if (r.value === n.type) target = r; });
			if (!target) {
				var name = modalEl.dataset['name' + n.type.charAt(0).toUpperCase() + n.type.slice(1)] || n.type;
				showError((modalEl.dataset.errSourceClosed || '').replace('{source}', name));
				return;
			}
			if (!target.checked) {
				target.checked = true;
				if (valueInput) valueInput.placeholder = target.dataset.placeholder || '';
			}
			var code = '[' + n.type + ']' + n.value + '[/' + n.type + ']';
			var insertedOk = false;
			// 核心发帖编辑器是 AIEditor：它把 textarea 改名 _message_old 并隐藏，
			// name=message 变成 hidden input。只找 tinymce/textarea 必然插入失败，
			// 之前还误报成「没识别到 ID」。按核心 post.htm 的口径走 aiEditorInstance。
			var aiEd = window.aiEditorInstance;
			if (aiEd && typeof aiEd.insert === 'function') {
				try {
					if (typeof aiEd.focus === 'function') aiEd.focus();
					aiEd.insert(code);
					var hidden = document.querySelector('input[name="message"]');
					if (hidden && typeof aiEd.getHtml === 'function') hidden.value = aiEd.getHtml();
					insertedOk = true;
				} catch (e) { insertedOk = false; }
			}
			if (!insertedOk && aiEd && typeof aiEd.setContent === 'function' && typeof aiEd.getHtml === 'function') {
				try {
					aiEd.setContent((aiEd.getHtml() || '') + code);
					var hidden2 = document.querySelector('input[name="message"]');
					if (hidden2) hidden2.value = aiEd.getHtml();
					insertedOk = true;
				} catch (e2) { insertedOk = false; }
			}
			if (!insertedOk && window.tinymce && window.tinymce.activeEditor) {
				window.tinymce.activeEditor.insertContent(code);
				insertedOk = true;
			}
			if (!insertedOk) {
				var ta = document.querySelector('textarea[name="message"]');
				if (ta) {
					var start = typeof ta.selectionStart === 'number' ? ta.selectionStart : ta.value.length;
					var end = typeof ta.selectionEnd === 'number' ? ta.selectionEnd : ta.value.length;
					ta.value = ta.value.slice(0, start) + code + ta.value.slice(end);
					ta.focus();
					var pos = start + code.length;
					try { ta.setSelectionRange(pos, pos); } catch (e3) {}
					ta.dispatchEvent(new Event('input', { bubbles: true }));
					insertedOk = true;
				}
			}
			if (!insertedOk) {
				// 编辑器还没初始化完时的兜底：直接写 hidden input，提交时短代码不丢
				var hidden3 = document.querySelector('input[name="message"]');
				if (hidden3) {
					hidden3.value = (hidden3.value || '') + code;
					hidden3.dispatchEvent(new Event('input', { bubbles: true }));
					insertedOk = true;
				}
			}
			if (!insertedOk) { showError(modalEl.dataset.errInsertFail || modalEl.dataset.bad || ''); return; }
			if (valueInput) valueInput.value = '';
			showError('');
			var m2 = getModal();
			if (m2) m2.hide();
			if (inserted) {
				inserted.classList.remove('d-none');
				setTimeout(function () { inserted.classList.add('d-none'); }, 4000);
			}
		});
		if (valueInput) valueInput.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter') {
				ev.preventDefault();
				if (confirmBtn) confirmBtn.click();
			}
		});
	}

	function init() { initPlayers(); initInsert(); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
	// 无刷新换页后新帖子/发帖页也要初始化
	document.addEventListener('htmx:after:swap', init);
})();
