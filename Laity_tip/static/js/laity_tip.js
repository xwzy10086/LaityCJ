/**
 * 打赏插件 - 前端轻量 JS
 * 职责：
 *  1) 桌面端：把打赏按钮从 flex-column 末尾挪到收藏按钮之后
 *  2) 监听 .laity-tip-btn[data-url] 点击 → fetch() 拉取弹窗 HTML → 注入 #laity-tip-modal-mount
 *  3) ESC 关闭弹窗
 *  4) 打赏成功后由 fetch() 流程自动重载（见 route/laity_tip_open.php）
 *
 * 设计原则：完全自管，不依赖 htmx 行为
 * 关键点：暴露 window.__laityTip.open() 给 inline onclick 兜底，
 *         即使事件委托失败，按钮自身的 onclick 也能拉起弹窗
 */
(function() {
    'use strict';

    var DEBUG = false;
    function log() {
        if (!DEBUG) return;
        if (window.console && console.log) {
            console.log.apply(console, ['[laity_tip]'].concat(Array.prototype.slice.call(arguments)));
        }
    }

    /**
     * 桌面端按钮重排：把打赏按钮插入到收藏按钮之后
     */
    function reorderDesktopTipBtn() {
        try {
            var bar = document.querySelector('.thread-action-bar .d-flex.flex-column');
            if (!bar) return;
            var fav = bar.querySelector('.thread-favorite-btn');
            var tip = bar.querySelector('.laity-tip-btn');
            if (!fav || !tip) return;
            if (tip.parentNode !== bar) return;
            if (fav.nextSibling !== tip) {
                bar.insertBefore(tip, fav.nextSibling);
            }
        } catch (e) { /* noop */ }
    }

    /**
     * 拉取弹窗 HTML 并注入到 mount
     * 暴露到 window.__laityTip.open 作为 inline onclick 的兜底入口
     */
    var openSeq = 0;
    function openTipModal(openUrl, toUid, sourceBtn) {
        var seq = ++openSeq;
        var pageUrl = window.location.href;
        if (!openUrl) {
            log('openUrl is empty');
            return false;
        }
        var mount = document.getElementById('laity-tip-modal-mount');
        if (!mount) {
            log('modal mount not found, creating');
            mount = document.createElement('div');
            mount.id = 'laity-tip-modal-mount';
            document.body.appendChild(mount);
        }
        if (mount.getAttribute('data-laity-tip-loading') === '1') {
            log('already loading, ignore');
            return false;
        }
        var url = openUrl;
        if (toUid) {
            url += (url.indexOf('?') === -1 ? '?' : '&') + 'to_uid=' + encodeURIComponent(toUid);
        }
        log('fetching', url);
        mount.setAttribute('data-laity-tip-loading', '1');
        if (sourceBtn) sourceBtn.setAttribute('data-laity-tip-loading', '1');

        url += (url.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now();
        fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Cache-Control': 'no-cache' }
        })
        .then(function(r) {
            return r.text().then(function(t){ return {ok:r.ok, text:t}; });
        })
        .then(function(res) {
            mount.removeAttribute('data-laity-tip-loading');
            if (sourceBtn) sourceBtn.removeAttribute('data-laity-tip-loading');
            // 竞态守卫：只处理最后一次打开请求，且页面未跳转
            if (seq !== openSeq || window.location.href !== pageUrl) return;
            var html = res.text || '';
            if (!res.ok || html.indexOf('laityTipModal') === -1) {
                // 服务端前置校验错误文案（纯文本短消息）直接 toast，不注入整页 HTML
                var t = html.trim();
                var msg = (t && t.length < 120 && t.indexOf('<') === -1) ? t
                    : ((window.LAITY_TIP && LAITY_TIP.i18n && LAITY_TIP.i18n.modalLoadFailed) || 'Failed to load');
                if (window.XN && window.XN.toast) window.XN.toast(msg, 'danger');
                return;
            }
            injectModalSafe(mount, html);
        })
        .catch(function(err) {
            mount.removeAttribute('data-laity-tip-loading');
            if (sourceBtn) sourceBtn.removeAttribute('data-laity-tip-loading');
            if (window.console) console.error('[laity_tip] failed to load modal:', err);
            if (window.XN && window.XN.toast) {
                window.XN.toast(((window.LAITY_TIP && LAITY_TIP.i18n && LAITY_TIP.i18n.modalLoadFailed) || 'Failed to load') + ': ' + (err.message || err), 'danger');
            }
        });
        return false;
    }

    /**
     * 安全注入：DOMParser 解析 HTML 后 appendChild 注入；不执行原 <script>，而是手动
     * 重建 <script> 节点并触发执行。这样既避免 HTML 字符串注入，又保留交互能力。
     */
    function injectModalSafe(mount, html) {
        while (mount.firstChild) mount.removeChild(mount.firstChild);
        var doc;
        try {
            doc = new DOMParser().parseFromString(html, 'text/html');
        } catch (e) {
            if (window.console) console.error('[laity_tip] DOMParser failed:', e);
            return;
        }
        var body = doc.body;
        if (!body) return;
        var nodes = Array.prototype.slice.call(body.childNodes);
        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            if (node.nodeType === 1 && node.tagName === 'SCRIPT') {
                var s = document.createElement('script');
                Array.prototype.slice.call(node.attributes).forEach(function(a) {
                    s.setAttribute(a.name, a.value);
                });
                s.textContent = node.textContent || '';
                mount.appendChild(s);
            } else {
                // 必须 importNode：直接 appendChild 采纳 DOMParser（脚本禁用）文档的节点，
                // 其内联 onclick/oninput/onsubmit 永远不会触发（快捷金额/自定义输入写不进
                // 隐藏金额字段，提交恒报「打赏金额不能小于1」）。
                mount.appendChild(document.importNode(node, true));
            }
        }
    }

    /**
     * 事件委托：监听整个 document 的点击，找到 .laity-tip-btn[data-url] 触发
     * 即使按钮是后来动态插入/被 htmx 替换，也能稳定响应
     */
    var DEDUP_MS = 1000;
    function onDocClick(ev) {
        var btn = ev.target;
        // 向上找最近的 .laity-tip-btn[data-url]
        while (btn && btn !== document) {
            if (btn.nodeType === 1 &&
                btn.classList && btn.classList.contains('laity-tip-btn') &&
                btn.getAttribute('data-url')) {
                break;
            }
            btn = btn.parentNode;
        }
        if (!btn || btn === document) return;
        // 已被 inline onclick 处理过（HTML 自带 onclick 会先于委托触发）
        if (ev.__laityTipHandledInline) return;
        var now = Date.now();
        if (btn.__laityTipLast && (now - btn.__laityTipLast) < DEDUP_MS) return;
        btn.__laityTipLast = now;

        ev.preventDefault();
        ev.stopPropagation();
        if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();

        openTipModal(btn.getAttribute('data-url'), btn.getAttribute('data-to-uid') || '', btn);
    }

    /**
     * 暴露给 inline onclick 调用的入口
     * 用法：onclick="return window.__laityTip && window.__laityTip.open(this);"
     */
    function openFromBtn(btn) {
        if (!btn) return false;
        var now = Date.now();
        if (btn.__laityTipLast && (now - btn.__laityTipLast) < DEDUP_MS) return false;
        btn.__laityTipLast = now;
        // 标记已由 inline 处理，避免事件委托重复触发
        // 事件链中 inline 触发后，document 事件委托后到，所以这里用全局时间戳即可
        return openTipModal(btn.getAttribute('data-url'), btn.getAttribute('data-to-uid') || '', btn);
    }

    // 暴露全局 API
    window.__laityTip = {
        open: openFromBtn,
        reorder: reorderDesktopTipBtn
    };

    // 各种时机都试一次重排
    function runReorder() {
        reorderDesktopTipBtn();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', runReorder);
    } else {
        runReorder();
    }
    window.addEventListener('load', runReorder);
    setTimeout(runReorder, 200);
    setTimeout(runReorder, 600);

    // 一次性事件委托：捕获阶段确保比 htmx/其他更早收到
    // 只在 inline onclick 没处理过时才执行
    document.addEventListener('click', onDocClick, true);

    /**
     * ESC 关闭弹窗
     */
    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Escape') return;
        var mount = document.getElementById('laity-tip-modal-mount');
        if (mount) {
            while (mount.firstChild) mount.removeChild(mount.firstChild);
            document.body.classList.remove('modal-open');
        }
    });

    log('laity_tip.js loaded, dispatcher ready, __laityTip.open exposed');
})();

// htmx boost / 后退：清理弹窗残留、重排按钮、榜单无刷新更新
// 注意：footer 脚本在 #body 之外，boost 换页不重跑本脚本；监听一律挂 document，
// 换页后依然有效。守卫带版本号：旧版脚本先加载时，新版仍能接管渲染函数。
(function(){
    var VER = '1.0.30';
    function clearMount(){ var m=document.getElementById('laity-tip-modal-mount'); if(m){ while(m.firstChild) m.removeChild(m.firstChild); m.removeAttribute('data-laity-tip-loading'); } document.body.classList.remove('modal-open'); }
    if (window.__laityTipBoostVer !== VER) {
        window.__laityTipBoostVer = VER;
        document.addEventListener('htmx:before:swap', function(ev){
            var boosted = ev.detail && ev.detail.requestConfig && ev.detail.requestConfig.boosted;
            if (boosted) clearMount();
        });
        document.addEventListener('htmx:after:swap', function(){ if (window.__laityTip && typeof window.__laityTip.reorder==='function') window.__laityTip.reorder(); });
        window.addEventListener('popstate', clearMount);
    }

    // ===== 打赏榜无刷新更新（三重兜底，绝不静默）=====
    // 1) 打赏/撤销成功响应自带 card 数据，本地 DOM 渲染并校验新行/统计已上榜；
    // 2) 校验不过或无 card：拉 laity-tip-card 接口拿最新榜再渲染（重试一次）；
    // 3) 还不行：整页抓取榜卡片段替换（防缓存、防旧页覆盖）；
    // 4) 全失败：红色 toast 明说刷新失败请下拉刷新，不让用户以为没打赏上。
    function el(tag, cls, text){
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text != null) n.textContent = String(text);
        return n;
    }
    function fmtNum(n){ return String(parseInt(n, 10) || 0).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function buildRow(row, idx, label){
        var wrap = el('div', 'laity-tip-leaderboard-row' + (idx < 3 ? ' is-top is-top-' + (idx + 1) : ''));
        if (row.id) wrap.setAttribute('data-tip-id', String(row.id));
        var rank = el('div', 'laity-tip-col-rank');
        rank.appendChild(el('span', 'laity-tip-rank-no', idx + 1));
        wrap.appendChild(rank);
        var user = el('div', 'laity-tip-col-user');
        var link = el(row.user_url ? 'a' : 'span', 'd-inline-flex align-items-center text-decoration-none text-body laity-tip-col-user-link');
        if (row.user_url) link.setAttribute('href', row.user_url);
        var av = el('span', 'laity-tip-rank-avatar');
        if (row.from_uid) av.setAttribute('data-uid', String(row.from_uid));
        // 系统头像组件原样结构（与核心 avatar_component 一致）：
        // avatar-wrap.avatar-wrap-sm.avatar-shape-{论坛设置} > .position-relative > img.avatar-sm（32px 小一档，给用户名留宽） + 用户组角标
        var shape = ['rounded','circle','square'].indexOf(row.avatar_shape) !== -1 ? row.avatar_shape : 'rounded';
        var wrapAv = el('div', 'avatar-wrap avatar-wrap-sm avatar-shape-' + shape);
        wrapAv.setAttribute('data-size', 'sm');
        var rel = el('div', 'position-relative d-inline-block');
        var img = el('img', 'avatar-sm');
        img.setAttribute('src', row.avatar_url || row.default_avatar_url || '');
        img.setAttribute('alt', row.username || '');
        img.setAttribute('width', '32');
        img.setAttribute('height', '32');
        img.setAttribute('loading', 'lazy');
        img.setAttribute('decoding', 'async');
        img.setAttribute('fetchpriority', 'low');
        if (row.default_avatar_url) img.onerror = function(){ this.onerror = null; this.src = row.default_avatar_url; };
        rel.appendChild(img);
        var gDefaults = {0:['ti ti-user','#adb5bd'],1:['ti ti-shield','#dc3545'],2:['ti ti-star','#0d6efd'],4:['ti ti-award','#198754'],5:['ti ti-user-check','#6c757d'],6:['ti ti-user-x','#dc3545'],7:['ti ti-ban','#6c757d']};
        var gIcon = row.group_icon_class || (gDefaults[row.gid] ? gDefaults[row.gid][0] : '');
        var gBg = row.group_color || (gDefaults[row.gid] ? gDefaults[row.gid][1] : '#6c757d');
        if (gIcon) {
            var badge = el('span', 'avatar-group-icon');
            badge.style.backgroundColor = gBg;
            var gi = el('i', gIcon);
            gi.style.fontSize = '7px'; gi.style.color = '#fff';
            badge.appendChild(gi); rel.appendChild(badge);
        }
        wrapAv.appendChild(rel);
        av.appendChild(wrapAv);
        link.appendChild(av);
        link.appendChild(el('span', 'text-truncate laity-tip-username', row.username || ('UID ' + (row.from_uid || ''))));
        user.appendChild(link);
        wrap.appendChild(user);
        var msg = el('div', 'laity-tip-col-msg' + (row.message ? ' has-msg' : ' no-msg'));
        if (row.message) msg.appendChild(el('span', 'text-body-secondary laity-tip-msg-text', row.message));
        wrap.appendChild(msg);
        var amt = el('div', 'laity-tip-col-amount text-end');
        amt.appendChild(el('span', 'badge laity-tip-credits-badge', '+' + fmtNum(row.credits) + ' ' + (label || '')));
        wrap.appendChild(amt);
        return wrap;
    }
    // 榜卡不在 DOM（手机端局部替换/首次打赏前未渲染）时按数据自建一张，
    // 插到正文互动区之后；找不到锚点才放弃（走后续兜底）。
    function ensureCard(cardData){
        var card = document.getElementById('laityTipLeaderboardCard');
        if (card) return card;
        var anchor = document.querySelector('.thread-actions') || document.querySelector('article');
        if (!anchor || !anchor.parentNode) return null;
        card = el('div', 'x-card card laity-tip-section laity-tip-leaderboard-card');
        card.id = 'laityTipLeaderboardCard';
        if (cardData.tid) card.setAttribute('data-tid', String(cardData.tid));
        if (cardData.card_url) card.setAttribute('data-card-url', cardData.card_url);
        if (cardData.view_all_url) card.setAttribute('data-view-all-url', cardData.view_all_url);
        var body = el('div', 'card-body py-2 px-3');
        var head = el('div', 'd-flex align-items-center flex-wrap gap-2 mb-2 laity-tip-leaderboard-header');
        head.appendChild(el('i', 'ti ti-trophy text-warning'));
        head.appendChild(el('strong', 'small', cardData.title || ''));
        head.appendChild(el('small', 'text-body-secondary laity-tip-leaderboard-stats', ''));
        if (cardData.show_rank_link && cardData.rank_url) {
            var span = el('span', 'ms-auto d-inline-flex gap-2');
            var a = el('a', 'small text-decoration-none laity-tip-rank-link', cardData.rank_text || '');
            a.setAttribute('href', cardData.rank_url);
            span.appendChild(a);
            head.appendChild(span);
        }
        body.appendChild(head);
        card.appendChild(body);
        if (anchor.nextSibling) anchor.parentNode.insertBefore(card, anchor.nextSibling);
        else anchor.parentNode.appendChild(card);
        return card;
    }
    function applyCardData(cardData, tipId){
        if (!cardData || !Array.isArray(cardData.rows)) return false;
        var card = ensureCard(cardData);
        if (!card) return false;
        if (cardData.tid && card.getAttribute('data-tid') &&
            String(cardData.tid) !== String(card.getAttribute('data-tid'))) return false;
        // 连续打赏响应乱序时，旧数据（条数更少）不得覆盖已上榜的新数据
        var curCount = parseInt(card.getAttribute('data-tip-count'), 10);
        if (!isNaN(curCount) && typeof cardData.count === 'number' && cardData.count < curCount) return true;
        if (cardData.card_url && !card.getAttribute('data-card-url')) card.setAttribute('data-card-url', cardData.card_url);
        var body = card.querySelector('.card-body') || card;
        var stats = card.querySelector('.laity-tip-leaderboard-stats');
        if (stats) {
            if (cardData.stats_text) stats.textContent = cardData.stats_text;
            stats.setAttribute('data-count', String(cardData.count || 0));
            stats.setAttribute('data-total', String(cardData.total || 0));
            if (cardData.label) stats.setAttribute('data-label', cardData.label);
        }
        card.setAttribute('data-tip-count', String(cardData.count || 0));
        ['.laity-tip-empty', '.laity-tip-scroll', '.laity-tip-view-all'].forEach(function(sel){
            var n = body.querySelector(sel);
            if (n && n.parentNode) n.parentNode.removeChild(n);
        });
        if (!cardData.rows.length) {
            body.appendChild(el('div', 'text-body-secondary small text-center py-2 laity-tip-empty', cardData.no_records_text || ''));
            return verifyCard(card, cardData, tipId);
        }
        var scroll = el('div', 'laity-tip-scroll');
        scroll.setAttribute('style', 'max-height:188px;overflow-y:auto;overflow-x:hidden;padding-right:2px;');
        var table = el('div', 'laity-tip-leaderboard-table');
        var thead = el('div', 'laity-tip-leaderboard-thead');
        thead.appendChild(el('div', 'laity-tip-col-rank', cardData.col_rank || ''));
        thead.appendChild(el('div', 'laity-tip-col-user', cardData.col_user || ''));
        thead.appendChild(el('div', 'laity-tip-col-msg', cardData.col_message || ''));
        thead.appendChild(el('div', 'laity-tip-col-amount text-end', cardData.col_amount || ''));
        table.appendChild(thead);
        cardData.rows.slice(0, 10).forEach(function(row, idx){
            var r = buildRow(row, idx, cardData.label);
            table.appendChild(r);
        });
        scroll.appendChild(table);
        body.appendChild(scroll);
        // v1.0.29 最新打赏排在最下面：打赏成功后自动滚到底部露出最新一条
        if (tipId) {
            var toBottom = function(){ scroll.scrollTop = scroll.scrollHeight; };
            toBottom();
            if (window.requestAnimationFrame) requestAnimationFrame(toBottom);
            setTimeout(toBottom, 60);
        }
        // 查看全部：超过10条才出现，10以内卡内滚动看完不出现
        var showViewAll = parseInt(cardData.count, 10) > 10;
        if (showViewAll) {
            var va = el('div', 'text-end mt-2 laity-tip-view-all');
            var a = el('a', 'small text-body-secondary text-decoration-none', (cardData.view_all_text || '') + ' »');
            a.setAttribute('href', cardData.view_all_url || card.getAttribute('data-view-all-url') || '#');
            va.appendChild(a);
            body.appendChild(va);
        }
        return verifyCard(card, cardData, tipId);
    }
    // 渲染后校验：行数、统计次数对得上；带 tipId 时新记录行必须在榜
    // （金额太小排不进展示条数时只校验统计，不误判失败）。
    function verifyCard(card, cardData, tipId){
        try {
            var stats = card.querySelector('.laity-tip-leaderboard-stats');
            if (stats && parseInt(stats.getAttribute('data-count'), 10) !== (parseInt(cardData.count, 10) || 0)) return false;
            var rows = card.querySelectorAll('.laity-tip-leaderboard-row');
            if (rows.length !== Math.min(10, cardData.rows.length)) return false;
            var needVa = parseInt(cardData.count, 10) > 10;
            if (needVa && !card.querySelector('.laity-tip-view-all a')) return false;
            if (tipId) {
                var inData = cardData.rows.some(function(r){ return String(r.id) === String(tipId); });
                if (inData && !card.querySelector('[data-tip-id="' + String(tipId) + '"]')) return false;
            }
            return true;
        } catch (e) { return false; }
    }
    window.__laityTipApplyCard = applyCardData;

    function cardUrlFor(detail){
        var card = document.getElementById('laityTipLeaderboardCard');
        if (card && card.getAttribute('data-card-url')) return card.getAttribute('data-card-url');
        if (detail && detail.card && detail.card.card_url) return detail.card.card_url;
        if (detail && detail.card_url) return detail.card_url;
        return '';
    }
    function fetchJson(url){
        return fetch(url, {credentials:'same-origin', cache:'no-store',
            headers:{'X-Requested-With':'XMLHttpRequest','Cache-Control':'no-cache'}})
            .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
    }
    function fetchCardData(detail){
        var url = cardUrlFor(detail);
        if (!url) return Promise.reject(new Error('no card url'));
        url += (url.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now();
        return fetchJson(url).then(function(j){
            if (!j || parseInt(j.code, 10) !== 0 || !j.card) throw new Error('bad card');
            return j.card;
        });
    }
    function fetchPageCard(detail){
        var url = window.location.href.split('#')[0];
        url += (url.indexOf('?') === -1 ? '?' : '&') + '_laity_tip_refresh=' + Date.now();
        return fetch(url, {credentials:'same-origin', cache:'no-store',
            headers:{'X-Requested-With':'XMLHttpRequest','Cache-Control':'no-cache'}})
        .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
        .then(function(html){
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var fresh = doc.getElementById('laityTipLeaderboardCard');
            var cur = document.getElementById('laityTipLeaderboardCard');
            if (!fresh) throw new Error('card not found');
            var freshStats = fresh.querySelector('.laity-tip-leaderboard-stats');
            var freshCount = freshStats ? parseInt(freshStats.getAttribute('data-count'), 10) : NaN;
            if (detail && typeof detail.count === 'number' && !isNaN(freshCount) && freshCount < detail.count) {
                throw new Error('stale card');
            }
            var imported = document.importNode(fresh, true);
            if (cur && cur.parentNode) cur.parentNode.replaceChild(imported, cur);
            else {
                var anchor = document.querySelector('.thread-actions') || document.querySelector('article');
                if (!anchor || !anchor.parentNode) throw new Error('no anchor');
                if (anchor.nextSibling) anchor.parentNode.insertBefore(imported, anchor.nextSibling);
                else anchor.parentNode.appendChild(imported);
            }
            if (detail && detail.tip_id) {
                var sc = imported.querySelector('.laity-tip-scroll');
                if (sc) { var tb = function(){ sc.scrollTop = sc.scrollHeight; }; tb(); setTimeout(tb, 60); }
            }
            return true;
        });
    }
    function refreshFailedToast(){
        var msg = (window.LAITY_TIP && LAITY_TIP.i18n && LAITY_TIP.i18n.cardRefreshFailed)
            || 'Tip sent, but the leaderboard failed to refresh. Please pull to refresh.';
        if (window.XN && typeof XN.toast === 'function') XN.toast(msg, 'danger');
    }
    // 打赏/撤销成功后统一入口：detail = {card, count, tid, tip_id, card_url}
    var refreshSeq = 0;
    function refreshCard(detail){
        detail = detail || {};
        var seq = ++refreshSeq;
        var tipId = detail.tip_id || (detail.tip && detail.tip.id) || 0;
        // 1) 响应自带数据本地渲染
        try {
            if (detail.card && applyCardData(detail.card, tipId)) return Promise.resolve(true);
        } catch (e) {}
        // 2) 拉最新榜接口（失败/条数不足重试一次）
        function tryFetch(attempt){
            return fetchCardData(detail).then(function(cardData){
                if (seq !== refreshSeq) return true;
                if (typeof detail.count === 'number' && (parseInt(cardData.count, 10) || 0) < detail.count && attempt < 1) {
                    return delay(600).then(function(){ return tryFetch(attempt + 1); });
                }
                if (applyCardData(cardData, tipId)) return true;
                throw new Error('apply failed');
            }).catch(function(err){
                if (attempt < 1) return delay(600).then(function(){ return tryFetch(attempt + 1); });
                throw err;
            });
        }
        function delay(ms){ return new Promise(function(res){ setTimeout(res, ms); }); }
        return tryFetch(0)
            .catch(function(){ return fetchPageCard(detail); })       // 3) 整页片段
            .catch(function(){ return delay(700).then(function(){ return fetchPageCard(detail); }); })
            .catch(function(){ refreshFailedToast(); return false; }); // 4) 明说失败
    }
    window.__laityTipAfterTip = function(json, tid){
        json = json || {};
        return refreshCard({
            card: json.card || null,
            count: (json.card && typeof json.card.count === 'number') ? json.card.count : undefined,
            tid: tid || (json.card && json.card.tid) || 0,
            tip_id: (json.tip && json.tip.id) || 0,
            card_url: (json.card && json.card.card_url) || ''
        });
    };
    if (window.__laityTipRefreshVer !== VER) {
        window.__laityTipRefreshVer = VER;
        document.addEventListener('laityTipRefresh', function(ev){
            var d = (ev && ev.detail) || {};
            refreshCard({card: d.card || null, count: d.count, tid: d.tid, tip_id: d.tip_id || 0});
        });
        window.addEventListener('pageshow', function(e){
            if (e && e.persisted && document.getElementById('laityTipLeaderboardCard')) refreshCard({});
        });
        document.addEventListener('keydown', function(ev){
            if((ev.key==='Enter'||ev.key===' ') && ev.target && ev.target.classList && ev.target.classList.contains('laity-tip-btn') && ev.target.getAttribute('data-url')){
                ev.preventDefault(); if(!ev.repeat) ev.target.click();
            }
        });
    }
})();

// ===== 无刷新局部更新（与靓号/五子棋一致）：榜单 tab/分页、记录 tab/分页、
// 后台记录筛选/分页/重置，全部 fetch 局部替换 + pushState，滚动位置不丢；
// 后台撤销/对账重试事件委托，局部刷新后新按钮依然有效 =====
(function(){
    if (window.__laityTipPartialBound) return; window.__laityTipPartialBound = true;
    function i18n(k, fb){ return (window.LAITY_TIP && LAITY_TIP.i18n && LAITY_TIP.i18n[k]) || fb; }
    function toast(msg, ok){ if (window.XN && typeof XN.toast === 'function') XN.toast(msg, ok ? 'success' : 'danger'); }
    function csrfToken(){
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) return meta.getAttribute('content');
        var el = document.querySelector('input[name="csrf_token"]');
        if (el && el.value) return el.value;
        var m = document.cookie.match(/(?:^|;\s*)bbs_csrf=([^;]+)/);
        return m ? decodeURIComponent(m[1]) : '';
    }
    function parseJson(text){
        try { var j = JSON.parse(String(text == null ? '' : text));
            if (j && typeof j === 'object' && typeof j.code !== 'undefined') { j.code = parseInt(j.code, 10); return j; }
        } catch (e) {}
        return null;
    }

    // 按钮 loading 态：保存原有子节点，用 createElement 构建 spinner + 文本节点，
    // 恢复时原节点放回（图标/文案不变）。全程不拼 HTML 字符串，用户/语言文案
    // 只进文本节点，杜绝 DOM XSS。
    function setBtnLoading(btn, label) {
        if (!btn) return function(){};
        var saved = Array.prototype.slice.call(btn.childNodes);
        var spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm me-1';
        spinner.setAttribute('role', 'status');
        btn.replaceChildren(spinner, document.createTextNode(label));
        var restored = false;
        return function() {
            if (restored) return; restored = true;
            if (btn.isConnected) btn.replaceChildren.apply(btn, saved);
        };
    }
    var partialBusy = false;
    function loadPartial(container, url, push, btn){
        if (!container || partialBusy) return;
        partialBusy = true;
        var restoreBtn = setBtnLoading(btn, i18n('loading', 'Loading…'));
        if (btn) btn.disabled = true;
        container.setAttribute('aria-busy', 'true');
        container.style.opacity = '0.55';
        fetch(url, {credentials:'same-origin', cache:'no-store', headers:{'X-Requested-With':'XMLHttpRequest','Cache-Control':'no-cache'}})
        .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
        .then(function(html){
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var fresh = doc.querySelector('[data-laity-tip-partial]');
            if (!fresh) throw new Error('partial not found');
            var imported = document.importNode(fresh, true);
            container.replaceWith(imported);
            if (push) { try { window.history.pushState({laityTipPartial:true}, '', url); } catch (e) {} }
        })
        .catch(function(){ toast(i18n('networkError', 'Network error, please retry'), false); })
        .then(function(){
            partialBusy = false;
            if (btn && btn.isConnected) btn.disabled = false;
            restoreBtn();
            if (container.isConnected) { container.removeAttribute('aria-busy'); container.style.opacity = ''; }
        });
    }

    document.addEventListener('click', function(ev){
        var a = ev.target && ev.target.closest ? ev.target.closest('a') : null;
        if (!a) return;
        var container = a.closest('[data-laity-tip-partial]');
        if (!container) return;
        var isTab = !!a.closest('.laity-tip-page-tabs');
        var isPage = !!a.closest('.pagination');
        var isAjaxLink = a.classList.contains('laity-tip-ajax-link');
        if (!isTab && !isPage && !isAjaxLink) return;
        var href = a.getAttribute('href');
        if (!href || href.charAt(0) === '#') return;
        ev.preventDefault();
        loadPartial(container, href, true, null);
    });

    document.addEventListener('submit', function(ev){
        var form = ev.target;
        if (!form || !form.classList || !form.classList.contains('laity-tip-ajax-form')) return;
        var container = form.closest('[data-laity-tip-partial]');
        if (!container) return;
        ev.preventDefault();
        var base = form.getAttribute('action') || window.location.href;
        var qs = new URLSearchParams(new FormData(form)).toString();
        var url = base + (base.indexOf('?') === -1 ? '?' : (base.slice(-1) === '?' || base.slice(-1) === '&' ? '' : '&')) + qs;
        loadPartial(container, url, true, form.querySelector('button[type="submit"]'));
    });

    window.addEventListener('popstate', function(ev){
        if (!ev.state || !ev.state.laityTipPartial) return;
        var container = document.querySelector('[data-laity-tip-partial]');
        if (container) loadPartial(container, window.location.href, false, null);
    });

    // 后台撤销（事件委托，局部刷新后仍有效）
    document.addEventListener('click', function(ev){
        var btn = ev.target && ev.target.closest ? ev.target.closest('.laity-tip-revoke-btn') : null;
        if (!btn || btn.disabled) return;
        var url = btn.getAttribute('data-url');
        if (!url) { toast(btn.getAttribute('data-err-label') || 'Error', false); return; }
        var reason = window.prompt(btn.getAttribute('data-confirm-label') || '', '');
        if (reason === null) return;
        var body = new URLSearchParams();
        body.append('csrf_token', csrfToken());
        body.append('reason', reason);
        body.append('id', btn.getAttribute('data-id') || '');
        var restoreBtn = setBtnLoading(btn, i18n('loading', 'Loading…'));
        btn.disabled = true;
        fetch(url, {method:'POST', body:body, credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
        .then(function(r){ return r.text(); })
        .then(function(text){
            var j = parseJson(text);
            if (j && j.code === 0) {
                var tr = btn.closest('tr');
                if (tr) {
                    var cells = tr.querySelectorAll('td');
                    if (cells[7]) {
                        var badge = document.createElement('span');
                        badge.className = 'badge bg-secondary-subtle text-secondary';
                        badge.textContent = btn.getAttribute('data-revoked-label') || '';
                        cells[7].replaceChildren(badge);
                    }
                    if (cells[8]) {
                        var dash = document.createElement('span');
                        dash.className = 'text-body-secondary small';
                        dash.textContent = '—';
                        cells[8].replaceChildren(dash);
                    }
                    tr.style.transition = 'opacity 0.4s'; tr.style.opacity = '0.35';
                }
                toast(j.message || btn.getAttribute('data-ok-label') || 'OK', true);
                if (document.getElementById('laityTipLeaderboardCard') && window.__laityTipAfterTip) {
                    window.__laityTipAfterTip(j, (j.card && j.card.tid) || 0);
                }
            } else {
                toast((j && j.message) || btn.getAttribute('data-err-label') || 'Error', false);
                btn.disabled = false; restoreBtn();
            }
        })
        .catch(function(){
            toast(btn.getAttribute('data-network-label') || i18n('networkError', 'Network error'), false);
            btn.disabled = false; restoreBtn();
        });
    });

    // 后台对账重试（事件委托）
    document.addEventListener('click', function(ev){
        var btn = ev.target && ev.target.closest ? ev.target.closest('.laity-tip-pending-retry') : null;
        if (!btn || btn.disabled) return;
        var body = new URLSearchParams(); body.append('csrf_token', csrfToken());
        var restoreBtn = setBtnLoading(btn, i18n('loading', 'Loading…'));
        btn.disabled = true;
        fetch(btn.getAttribute('data-url'), {method:'POST', body:body, credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}})
        .then(function(r){ return r.text(); })
        .then(function(text){
            var j = parseJson(text);
            if (j && j.code === 0) {
                toast(j.message || 'OK', true);
                var tr = btn.closest('tr'); if (tr) tr.remove();
            } else {
                toast((j && j.message) || btn.getAttribute('data-err-label') || 'Error', false);
                btn.disabled = false; restoreBtn();
            }
        })
        .catch(function(){
            toast(btn.getAttribute('data-network-label') || i18n('networkError', 'Network error'), false);
            btn.disabled = false; restoreBtn();
        });
    });
})();

// ===== 打赏弹窗交互（事件委托，不依赖内联 handler / 内联脚本）=====
// 弹窗 HTML 经 fetch + DOMParser 注入，内联 onclick/oninput/onsubmit 在部分
// 注入方式/CSP 下不会触发，导致金额写不进隐藏字段、提交恒报金额小于1。
// 这里用 document 级委托接管：快捷金额、自定义输入、留言计数、关闭、提交。
// 金额提交时直接从 DOM 读取（自定义优先，其次选中快捷金额，再次隐藏字段）。
(function(){
    if (window.__laityTipModalBound) return; window.__laityTipModalBound = true;

    function modalOf(el){ return el && el.closest ? el.closest('#laityTipModal') : null; }
    function q(root, sel){ return root ? root.querySelector(sel) : null; }
    function showError(modal, t){
        var e = q(modal, '#laityTipErr'); if (!e) return;
        if (t) { e.textContent = t; e.classList.remove('d-none'); }
        else { e.classList.add('d-none'); e.textContent = ''; }
    }
    function closeModal(modal){
        if (modal && modal.parentNode) modal.parentNode.removeChild(modal);
        document.body.classList.remove('modal-open');
        document.querySelectorAll('.modal-backdrop').forEach(function(x){ if (x.parentNode) x.parentNode.removeChild(x); });
    }
    function syncAmount(modal, value, fromPreset){
        var a = q(modal, '#laityTipAmount');
        if (a) { a.value = value; a.setAttribute('data-from-preset', fromPreset ? '1' : '0'); }
    }
    function readAmount(modal){
        var custom = q(modal, '#laityTipCustom');
        if (custom && String(custom.value).trim() !== '') return String(custom.value).trim();
        var active = q(modal, '.laity-tip-preset.active');
        if (active) return String(active.getAttribute('data-value') || '').trim();
        var a = q(modal, '#laityTipAmount');
        return a ? String(a.value || '').trim() : '';
    }

    document.addEventListener('click', function(ev){
        var modal = modalOf(ev.target);
        if (!modal) return;
        if (ev.target === modal) { closeModal(modal); return; }
        var preset = ev.target.closest ? ev.target.closest('.laity-tip-preset') : null;
        if (preset && modal.contains(preset)) {
            modal.querySelectorAll('.laity-tip-preset').forEach(function(x){ x.classList.remove('active'); });
            preset.classList.add('active');
            syncAmount(modal, preset.getAttribute('data-value') || '', true);
            var c = q(modal, '#laityTipCustom');
            if (c) { c.value = ''; c.classList.remove('is-invalid'); }
            showError(modal, '');
            return;
        }
        var closeBtn = ev.target.closest ? ev.target.closest('.laity-tip-close-btn') : null;
        if (closeBtn && modal.contains(closeBtn)) closeModal(modal);
    });

    document.addEventListener('input', function(ev){
        var modal = modalOf(ev.target);
        if (!modal) return;
        if (ev.target.id === 'laityTipCustom') {
            syncAmount(modal, ev.target.value, false);
            modal.querySelectorAll('.laity-tip-preset').forEach(function(x){ x.classList.remove('active'); });
            showError(modal, '');
        } else if (ev.target.id === 'laityTipMessage') {
            var cnt = q(modal, '#laityTipMsgCount');
            if (cnt) cnt.textContent = String(ev.target.value.length);
        }
    });

    document.addEventListener('submit', function(ev){
        var form = ev.target;
        if (!form || form.id !== 'laityTipForm') return;
        var modal = modalOf(form);
        if (!modal) return;
        ev.preventDefault();
        // 内联 onsubmit 已处理（同步置位）则不重复提交
        if (form.__laitySubmitting) return;
        var d = form.dataset || {};
        var minAmount = parseInt(d.minAmount, 10) || 1;
        var maxAmount = parseInt(d.maxAmount, 10) || 0;
        var balance = parseInt(d.balance, 10);
        var raw = readAmount(modal);
        var custom = q(modal, '#laityTipCustom');
        if (!/^\d+$/.test(raw) || parseInt(raw, 10) < minAmount) {
            showError(modal, d.msgTooSmall || ''); if (custom) custom.focus(); return;
        }
        var v = parseInt(raw, 10);
        if (maxAmount > 0 && v > maxAmount) { showError(modal, d.msgTooLarge || ''); if (custom) custom.focus(); return; }
        if (!isNaN(balance) && v > balance) { showError(modal, d.msgInsufficient || ''); return; }
        syncAmount(modal, String(v), false);
        var idem = q(modal, '#laityTipIdem');
        if (idem && !idem.value) idem.value = 'tip_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 12);
        var submitBtn = q(modal, '#laityTipSubmit');
        function setSubmitting(on){
            if (!submitBtn) return;
            submitBtn.disabled = !!on;
            var label = submitBtn.querySelector('.laity-tip-submit-label');
            var loading = submitBtn.querySelector('.laity-tip-submit-loading');
            if (label && loading) {
                label.classList.toggle('d-none', !!on);
                loading.classList.toggle('d-none', !on);
            }
        }
        form.__laitySubmitting = true;
        setSubmitting(true);
        showError(modal, '');
        // 显式逐字段组装：注入后的 form 用 FormData 可能丢字段关联
        var body = new URLSearchParams();
        ['tid', 'to_uid', 'idem_key', 'message'].forEach(function(name){
            var el = form.querySelector('[name="' + name + '"]');
            body.append(name, el ? el.value : '');
        });
        body.append('amount', String(v));
        var csrfEl = form.querySelector('input[name="csrf_token"]');
        var csrf = (csrfEl && csrfEl.value) || '';
        if (!csrf) {
            var meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) csrf = meta.getAttribute('content') || '';
        }
        if (!csrf) {
            var m = document.cookie.match(/(?:^|;\s*)bbs_csrf=([^;]+)/);
            if (m) csrf = decodeURIComponent(m[1]);
        }
        body.append('csrf_token', csrf);
        fetch(form.getAttribute('action'), {
            method: 'POST', body: body, credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function(r){ return r.text().then(function(t){ return { ok: r.ok, text: t }; }); })
        .then(function(res){
            form.__laitySubmitting = false;
            setSubmitting(false);
            if (!res.ok) {
                var t = String(res.text || '').trim();
                showError(modal, (t && t.length < 120 && t.indexOf('<') === -1) ? t : (d.msgFailed || ''));
                return;
            }
            var json = null;
            try { json = JSON.parse(res.text); } catch (e) {}
            if (json && parseInt(json.code, 10) === 0) {
                var tid = parseInt(d.tid, 10) || 0;
                closeModal(modal);
                try { if (window.XN && XN.toast) XN.toast(json.message || d.msgSuccess || '', 'success'); } catch (te) {}
                // 三重兜底：响应 card 本地渲染→拉最新榜接口→整页片段，失败明说
                if (window.__laityTipAfterTip) window.__laityTipAfterTip(json, tid);
                else document.dispatchEvent(new CustomEvent('laityTipRefresh', { detail: { tid: tid, card: json.card || null, tip_id: (json.tip && json.tip.id) || 0, count: (json.card && typeof json.card.count === 'number') ? json.card.count : undefined } }));
            } else {
                showError(modal, (json && json.message) || d.msgFailed || '');
            }
        })
        .catch(function(){
            form.__laitySubmitting = false;
            setSubmitting(false);
            showError(modal, d.msgFailed || '');
        });
    });
})();

/**
 * 帖子列表标题打赏徽章实时更新（v1.0.27）
 * 列表页停留时约 10 秒轮询一次当前页 tid 累计（页面隐藏暂停），
 * 金额变化就地更新、新增打赏出现徽章、撤销归零移除徽章，无刷新。
 * 切回页面（visibilitychange/pageshow）与 htmx 局部刷新后立即查一次。
 * 只作用帖子列表（含置顶区）标题后，帖子页不加。
 */
(function() {
    'use strict';
    if (window.__laityTipTotalsBound) return;
    window.__laityTipTotalsBound = true;

    var INTERVAL = 10000;
    var inFlight = false;
    var pending = false;
    var lastAt = 0;
    var debounceTimer = null;

    function fmt(n) {
        return String(parseInt(n, 10) || 0).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    // 当前页列表行：普通帖 + 置顶帖都是 li[data-tid] .subject a
    function collectRows() {
        var rows = [];
        var seen = {};
        document.querySelectorAll('li[data-tid] .subject a').forEach(function(a) {
            var li = a.closest('li');
            if (!li) return;
            var tid = parseInt(li.getAttribute('data-tid'), 10) || 0;
            if (!tid) return;
            rows.push({ tid: tid, li: li, a: a });
            seen[tid] = true;
        });
        return { rows: rows, tids: Object.keys(seen) };
    }

    function makeBadge(total, title) {
        var badge = document.createElement('span');
        badge.className = 'laity-tip-title-badge';
        badge.title = title;
        badge.setAttribute('aria-label', title);
        var icon = document.createElement('i');
        icon.className = 'ti ti-coin';
        var num = document.createElement('span');
        num.textContent = fmt(total);
        badge.appendChild(icon);
        badge.appendChild(num);
        return badge;
    }

    function applyTotals(totals, titleTpl, label) {
        var data = collectRows();
        data.rows.forEach(function(row) {
            var badge = row.li.querySelector('.laity-tip-title-badge');
            var has = Object.prototype.hasOwnProperty.call(totals, row.tid)
                || Object.prototype.hasOwnProperty.call(totals, String(row.tid));
            var total = has ? (parseInt(totals[row.tid], 10) || 0) : 0;
            if (!(total > 0)) {
                if (badge) badge.remove();
                return;
            }
            var title = String(titleTpl || '').replace('{total}', fmt(total)).replace('{label}', label || '');
            if (!badge) {
                row.a.after(makeBadge(total, title));
                return;
            }
            var num = badge.querySelector('span');
            if (num && num.textContent !== fmt(total)) num.textContent = fmt(total);
            if (badge.title !== title) {
                badge.title = title;
                badge.setAttribute('aria-label', title);
            }
        });
    }

    function check() {
        if (document.hidden) return;
        var now = Date.now();
        if (now - lastAt < 1500) { schedule(1500 - (now - lastAt)); return; }
        var base = window.LAITY_TIP && window.LAITY_TIP.totalsUrl;
        if (!base) return;
        var data = collectRows();
        if (!data.tids.length) return;
        if (inFlight) { pending = true; return; }
        inFlight = true;
        lastAt = now;
        var url = base + (base.indexOf('?') === -1 ? '?' : '&')
            + 'tids=' + encodeURIComponent(data.tids.slice(0, 100).join(','))
            + '&_=' + Date.now();
        fetch(url, {
            method: 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Cache-Control': 'no-cache' }
        })
        .then(function(r) { return r.text(); })
        .then(function(t) {
            var json = null;
            try { json = JSON.parse(t); } catch (e) {}
            if (!json || parseInt(json.code, 10) !== 0) return;
            if (!json.enabled) {
                document.querySelectorAll('.laity-tip-title-badge').forEach(function(b) { b.remove(); });
                return;
            }
            applyTotals(json.totals || {}, json.title_tpl, json.label);
        })
        .catch(function() { /* 静默失败，下一轮再查，不打扰浏览 */ })
        .then(function() {
            inFlight = false;
            if (pending) { pending = false; schedule(300); }
        });
    }

    function schedule(delay) {
        if (debounceTimer) clearTimeout(debounceTimer);
        debounceTimer = setTimeout(check, delay || 0);
    }

    setInterval(check, INTERVAL);
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden) schedule(0);
    });
    window.addEventListener('pageshow', function() { schedule(0); });
    document.addEventListener('htmx:afterSwap', function() { schedule(300); });
    schedule(0);
})();
