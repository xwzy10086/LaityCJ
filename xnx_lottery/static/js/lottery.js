/** xnx_lottery 帖子抽奖卡片：实时倒计时/参与人数/状态，无刷新开奖 */
(function() {
    'use strict';
    if (window._xnx_lottery_bound) return;
    window._xnx_lottery_bound = true;

    function formatTime(s) {
        if (s <= 0) return '00:00:00';
        var d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600),
            m = Math.floor((s % 3600) / 60), sec = s % 60;
        var pad = function(n) { return n < 10 ? '0' + n : '' + n; };
        return (d > 0 ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(sec);
    }
    function cardOf(el) { return el ? el.closest('.xnx-lottery-card') : null; }
    function replaceCard(card, html) {
        if (!card || !html) return;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.querySelector('.xnx-lottery-card');
        if (!fresh) return;
        card.replaceWith(document.importNode(fresh, true));
    }
    function refreshCard(card) {
        if (!card || card._xnx_refreshing) return Promise.resolve();
        card._xnx_refreshing = true;
        var url = card.getAttribute('data-refresh-url');
        var tid = card.getAttribute('data-tid');
        if (!url || !tid) { card._xnx_refreshing = false; return Promise.resolve(); }
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        return fetch(url + sep + 'tid=' + encodeURIComponent(tid), {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function(r) { return r.text(); })
            .then(function(html) { replaceCard(card, html); })
            .catch(function() {})
            .then(function() { card._xnx_refreshing = false; });
    }
    function pollCard(card) {
        if (!card || !document.contains(card) || card._xnx_polling) return;
        if (card.getAttribute('data-status') !== '0') return;
        var url = card.getAttribute('data-status-url');
        var tid = card.getAttribute('data-tid');
        if (!url || !tid) return;
        card._xnx_polling = true;
        var sep = url.indexOf('?') >= 0 ? '&' : '?';
        fetch(url + sep + 'tid=' + encodeURIComponent(tid), {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (!res || parseInt(res.code, 10) !== 0) return;
                var countEl = card.querySelector('.xnx-lottery-participants');
                var oldCount = countEl ? parseInt(countEl.textContent, 10) : 0;
                if (countEl) countEl.textContent = res.participants_count;
                var joinedShown = !!card.querySelector('.badge.bg-success');
                // 状态变化（已开奖）或参与人数/我的参与状态变化：整卡无刷新更新
                if (parseInt(res.status, 10) !== 0
                    || parseInt(res.participants_count, 10) !== oldCount
                    || (parseInt(res.is_participant, 10) === 1 && !joinedShown)) {
                    refreshCard(card);
                }
            })
            .catch(function() {})
            .then(function() { card._xnx_polling = false; });
    }
    function tick() {
        if (document.hidden) return;
        document.querySelectorAll('.xnx-lottery-card').forEach(function(card) {
            var el = card.querySelector('.lottery-countdown');
            if (!el) return;
            var drawTime = parseInt(el.getAttribute('data-draw-time'), 10) || 0;
            var serverTime = parseInt(el.getAttribute('data-server-time'), 10) || 0;
            if (!drawTime || !serverTime) return;
            if (!card._xnx_offset) card._xnx_offset = serverTime * 1000 - Date.now();
            var remain = Math.round((drawTime * 1000 - (Date.now() + card._xnx_offset)) / 1000);
            el.textContent = formatTime(remain);
            if (remain <= 0 && !card._xnx_due_polled) {
                card._xnx_due_polled = true;
                pollCard(card);
                setTimeout(function() { card._xnx_due_polled = false; pollCard(card); }, 3000);
            }
        });
    }
    setInterval(tick, 1000);
    setInterval(function() {
        if (document.hidden) return;
        document.querySelectorAll('.xnx-lottery-card').forEach(pollCard);
    }, 10000);
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden) {
            tick();
            document.querySelectorAll('.xnx-lottery-card').forEach(pollCard);
        }
    });

    document.addEventListener('click', function(e) {
        var joinBtn = e.target.closest('.lottery-join-reply-btn');
        if (joinBtn) {
            var form = document.getElementById('quick_reply_form');
            if (form) {
                form.scrollIntoView({behavior: 'smooth', block: 'center'});
                var area = form.querySelector('#message') || form.querySelector('textarea[name="message"]');
                if (area) setTimeout(function() { area.focus(); }, 300);
            }
            if (typeof XN !== 'undefined' && XN.toast) {
                XN.toast(joinBtn.getAttribute('data-toast-msg') || '', 'info');
            }
            return;
        }
        var drawBtn = e.target.closest('.xnx-lottery-draw-btn');
        if (!drawBtn || drawBtn.disabled) return;
        var card = cardOf(drawBtn);
        var doDraw = function() {
            drawBtn.disabled = true;
            var fd = new FormData();
            fd.append('tid', drawBtn.getAttribute('data-tid'));
            fd.append('csrf_token', drawBtn.getAttribute('data-csrf-token') || '');
            fetch(drawBtn.getAttribute('data-draw-url'), {
                method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function(r) { return r.text(); })
              .then(function(html) { replaceCard(card, html); })
              .catch(function() {
                  drawBtn.disabled = false;
                  if (typeof XN !== 'undefined' && XN.toast) XN.toast('Network error', 'danger');
              });
        };
        if (typeof XN !== 'undefined' && XN.confirm) {
            XN.confirm(drawBtn.getAttribute('data-confirm-msg') || '', doDraw, {
                type: 'warning',
                title: drawBtn.getAttribute('data-draw-title') || '',
                okText: drawBtn.getAttribute('data-ok-text') || undefined,
                cancelText: drawBtn.getAttribute('data-cancel-text') || undefined
            });
        } else {
            doDraw();
        }
    });

    // 回帖后刷新卡片参与状态
    document.addEventListener('htmx:after:swap', function(evt) {
        var target = evt.detail && evt.detail.target ? evt.detail.target : null;
        if (!target || target.id !== 'postlist') return;
        setTimeout(function() {
            document.querySelectorAll('.xnx-lottery-card').forEach(refreshCard);
        }, 500);
    });
    tick();
})();
