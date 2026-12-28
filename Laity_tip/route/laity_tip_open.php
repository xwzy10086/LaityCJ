<?php

/**
 * 打赏弹窗 - 加载弹窗 HTML
 * 入参由派发器注入：$laity_tid
 * 用于 fetch() 异步加载，返回纯 HTML 片段（弹窗）
 *
 * 关键设计：
 *  - 所有交互优先用 inline onclick / onerror / onsubmit
 *  - 脚本只是锦上添花（loading 态、toast 等）
 *  - 预设金额与自定义输入互斥，不互相填值
 *  - 头像多级兜底：用户头像 → 框架默认头像 → 内联 SVG 文字头像
 *  - 冷却时间实时刷新（每3秒自动更新）
 */

!defined('DEBUG') AND exit('Access Denied.');

global $conf, $user;

$tid   = isset($laity_tid) ? intval($laity_tid) : 0;
$toUid = 0; // 收款人恒为帖子作者，忽略外部 to_uid 防显示/到账不一致

if ($tid <= 0) {
    header('HTTP/1.1 400 Bad Request');
    exit('Bad Request');
}

$thread = function_exists('thread__read') ? thread__read($tid) : thread_read($tid);
if (!$thread) {
    header('HTTP/1.1 404 Not Found');
    exit(lang('laity_tip_thread_not_found'));
}

if ($toUid <= 0) $toUid = intval($thread['uid']);

$s = LaityTipService::getSettings();
if (empty($s['enabled'])) { header('HTTP/1.1 404 Not Found'); exit(lang('laity_tip_disabled')); }
// 前置校验：不可打赏时直接返回错误文案，前端 toast 提示，不打开弹窗白填
$laity_tip_deny = function ($msg) { header('HTTP/1.1 403 Forbidden'); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };
if (empty($user['uid'])) $laity_tip_deny(lang('laity_tip_login_required'));
if (intval($thread['uid']) === intval($user['uid'])) $laity_tip_deny(lang('laity_tip_self_not_allowed'));
if (!empty($thread['is_deleted']) || !empty($thread['closed']) || (isset($thread['audit_status']) && $thread['audit_status'] != 1)) $laity_tip_deny(lang('laity_tip_thread_locked'));
if (!empty($thread['fid']) && function_exists('forum_access_user') && !forum_access_user(intval($thread['fid']), intval($user['gid'] ?? 0), 'allowread')) $laity_tip_deny(lang('laity_tip_thread_not_found'));
if (!empty($s['sender_gids']) && !in_array(intval($user['gid'] ?? 0), (array)$s['sender_gids'], true)) $laity_tip_deny(lang('laity_tip_group_not_allowed'));
// 防御：presets 必须是 array
$presetsRaw = isset($s['preset_amounts']) ? $s['preset_amounts'] : array();
$presets    = is_array($presetsRaw) ? $presetsRaw : array(1, 5, 10, 50, 100);
$messageMax     = intval($s['message_max_len']);
$messageEnabled = !empty($s['message_enabled']);

// 当前用户余额
$fromUid = isset($user['uid']) ? intval($user['uid']) : 0;
$balance = $fromUid > 0 ? LaityTipService::getUserCredits($fromUid, $s['credit_type']) : 0;

// 接收人
$receiver = user_read($toUid);
if ($receiver) {
    $receiverName = !empty($receiver['display_name'])
        ? $receiver['display_name']
        : (!empty($receiver['username']) ? $receiver['username'] : ('UID ' . intval($receiver['uid'])));
} else {
    $receiverName = 'UID ' . intval($toUid);
}

if (!empty($s['receiver_gids']) && $receiver && !in_array(intval($receiver['gid'] ?? 0), (array)$s['receiver_gids'], true)) $laity_tip_deny(lang('laity_tip_receiver_group_not_allowed'));
if (intval($s['thread_age_min_minutes']) > 0) {
    $laity_tip_created = LaityTipService::getThreadCreateTime($tid, $thread);
    if ($laity_tip_created > 0 && (time() - $laity_tip_created) < intval($s['thread_age_min_minutes']) * 60) {
        $laity_tip_deny(lang('laity_tip_thread_too_new', array('min' => intval($s['thread_age_min_minutes']))));
    }
}

// 积分名称
$creditLabel = LaityTipService::getCreditLabel($s['credit_type']);

// 头像
$receiverUid = $toUid;
if ($receiver && isset($receiver['uid'])) $receiverUid = intval($receiver['uid']);
$viewerUid = isset($user['uid']) ? intval($user['uid']) : 0;
$receiverHtml = '';
try {
    if (is_array($receiver) && !empty($receiver)) {
        $receiverHtml = LaityTipService::formatAvatarFromData($receiver, 'sm', array('fallback_uid' => 0));
    } else {
        $receiverHtml = LaityTipService::formatAvatar($receiverUid, 'sm', 0, array('fallback_uid' => 0));
    }
} catch (Throwable $e) {
    @error_log('[laity_tip] open_avatar_failed: ' . $e->getMessage());
    $receiverHtml = LaityTipService::formatAvatar($receiverUid, 'sm');
}

$tipPostUrl = url('laity-tip-' . $tid);
$minAmountJson   = json_encode(intval($s['min_amount']));
$maxAmountJson   = json_encode(intval($s['max_amount']));
$tipPostUrlJson  = json_encode($tipPostUrl);
$msgTooSmallJson = json_encode(lang('laity_tip_amount_too_small', array('min' => intval($s['min_amount']))));
$msgTooLargeJson = json_encode(lang('laity_tip_amount_too_large', array('max' => intval($s['max_amount']))));
$msgSuccessJson  = json_encode(lang('laity_tip_send_success'));
$msgFailedJson   = json_encode(lang('laity_tip_send_failed'));
$cardUrlJson     = json_encode(url('laity-tip-card-' . $tid));
$msgCardRefreshFailedJson = json_encode(lang('laity_tip_card_refresh_failed'));
$tidJson         = json_encode($tid);
$toUidJson       = json_encode($toUid);
$balanceJson     = json_encode(intval($balance));

header('Content-Type: text/html; charset=utf-8');

// 通用 inline close handler
$closeHandler = "(function(b){var m=b.closest('.laity-tip-modal');if(m&&m.parentNode){m.parentNode.removeChild(m);}document.body.classList.remove('modal-open');document.querySelectorAll('.modal-backdrop').forEach(function(x){if(x.parentNode)x.parentNode.removeChild(x);});})(this);";

// 预设按钮 inline handler
$presetHandler = "(function(b){var row=document.getElementById('laityTipPresetRow');if(row){row.querySelectorAll('.laity-tip-preset').forEach(function(x){x.classList.remove('active');});}b.classList.add('active');var a=document.getElementById('laityTipAmount');a.value=b.getAttribute('data-value');a.setAttribute('data-from-preset','1');var c=document.getElementById('laityTipCustom');if(c){c.value='';c.classList.remove('is-invalid');}var e=document.getElementById('laityTipErr');if(e){e.classList.add('d-none');e.textContent='';}})(this);";

// 自定义输入框 oninput
$customInputHandler = "(function(el){var a=document.getElementById('laityTipAmount');a.value=el.value;a.setAttribute('data-from-preset','0');var row=document.getElementById('laityTipPresetRow');if(row){row.querySelectorAll('.laity-tip-preset').forEach(function(x){x.classList.remove('active');});}})(this);";

?>
<div class="modal fade show d-block laity-tip-modal" id="laityTipModal" tabindex="-1" role="dialog" aria-modal="true" style="background:rgba(0,0,0,.5);z-index:1060">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="ti ti-coin me-2" style="color:#6b7280"></i><?php echo lang('laity_tip_title');?></h5>
                <button type="button" class="btn-close laity-tip-close-btn" aria-label="<?php echo esc_attr(lang('laity_tip_close'));?>" onclick="<?php echo $closeHandler;?>"></button>
            </div>
            <form id="laityTipForm" method="post" action="<?php echo esc_attr($tipPostUrl);?>" autocomplete="off" novalidate onsubmit="return window.__laityTipFormSubmit ? window.__laityTipFormSubmit(this, event) : false;"
                data-tid="<?php echo $tid;?>"
                data-min-amount="<?php echo intval($s['min_amount']);?>"
                data-max-amount="<?php echo intval($s['max_amount']);?>"
                data-balance="<?php echo intval($balance);?>"
                data-msg-too-small="<?php echo esc_attr(lang('laity_tip_amount_too_small', array('min' => intval($s['min_amount']))));?>"
                data-msg-too-large="<?php echo esc_attr(lang('laity_tip_amount_too_large', array('max' => intval($s['max_amount']))));?>"
                data-msg-insufficient="<?php echo esc_attr(lang('laity_tip_insufficient_balance'));?>"
                data-msg-success="<?php echo esc_attr(lang('laity_tip_send_success'));?>"
                data-msg-failed="<?php echo esc_attr(lang('laity_tip_send_failed'));?>">
                <div class="modal-body">
                    <input type="hidden" name="tid" value="<?php echo $tid;?>">
                    <input type="hidden" name="to_uid" value="<?php echo $toUid;?>">
                    <input type="hidden" name="amount" id="laityTipAmount" value="">
                    <input type="hidden" name="idem_key" id="laityTipIdem" value="">
                    <?php
                    if (class_exists('CsrfService', false)) {
                        echo CsrfService::input();
                    } elseif (isset($header['csrf_token']) && $header['csrf_token'] !== '') {
                        echo '<input type="hidden" name="csrf_token" value="' . esc_attr($header['csrf_token']) . '">';
                    } else {
                        throw new RuntimeException('CsrfService unavailable and no fallback token.');
                    }
                    ?>

                    <!-- 冷却时间实时显示 -->
                    <div id="laityTipCooldown" class="mb-3 small text-center" style="display:none;color:#dc3545;background:#fff3f3;padding:8px 12px;border-radius:6px;border:1px solid #fcc;">
                        ⏱ <?php echo lang('laity_tip_cooldown_wait', array('seconds' => '<span id="laityTipCooldownSeconds">0</span>'));?>
                    </div>

                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="laity-tip-avatar-wrap flex-shrink-0"><?php echo $receiverHtml;?></div>
                        <div class="flex-fill" style="min-width:0">
                            <div class="fw-medium text-truncate"><?php echo esc_html($receiverName);?></div>
                            <small class="text-body-secondary"><?php echo lang('laity_tip_balance', array('balance' => '<span class="laity-tip-balance">' . intval($balance) . '</span> ' . esc_html($creditLabel)));?></small>
                        </div>
                    </div>

                    <?php if(!empty($presets)): ?>
                    <div class="mb-2">
                        <label class="form-label small mb-1"><?php echo lang('laity_tip_preset_label');?></label>
                        <div class="d-flex flex-wrap gap-2 mb-2" id="laityTipPresetRow">
                            <?php foreach($presets as $v): ?>
                            <button type="button" class="btn btn-outline-warning laity-tip-preset" data-value="<?php echo intval($v);?>"
                                onclick="<?php echo $presetHandler;?>">+<?php echo intval($v);?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label small mb-1" for="laityTipCustom"><?php echo lang('laity_tip_custom');?></label>
                        <div class="input-group">
                            <input type="number" step="1" inputmode="numeric" id="laityTipCustom" name="custom_amount" class="form-control"
                                min="<?php echo intval($s['min_amount']);?>"
                                max="<?php echo intval($s['max_amount']);?>"
                                placeholder="<?php echo lang('laity_tip_custom');?>"
                                oninput="<?php echo $customInputHandler;?>">
                            <span class="input-group-text"><?php echo esc_html($creditLabel);?></span>
                        </div>
                    </div>

                    <?php if($messageEnabled): ?>
                    <div class="mb-2">
                        <label class="form-label small mb-1"><?php echo lang('laity_tip_message');?></label>
                        <textarea name="message" id="laityTipMessage" class="form-control" rows="2" maxlength="<?php echo $messageMax;?>" placeholder="<?php echo lang('laity_tip_message_ph');?>"
                            oninput="var c=document.getElementById('laityTipMsgCount');if(c)c.textContent=String(this.value.length);"></textarea>
                        <div class="form-text text-end"><span id="laityTipMsgCount">0</span>/<?php echo $messageMax;?></div>
                    </div>
                    <?php endif; ?>

                    <div class="laity-tip-err text-danger small d-none" id="laityTipErr"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary laity-tip-close-btn" onclick="<?php echo $closeHandler;?>"><?php echo lang('laity_tip_cancel');?></button>
                    <button type="submit" class="btn btn-warning" id="laityTipSubmit">
                        <span class="laity-tip-submit-label"><i class="ti ti-coin me-1" style="color:#6b7280"></i><?php echo lang('laity_tip_confirm');?></span>
                        <span class="laity-tip-submit-loading d-none"><span class="spinner-border spinner-border-sm me-1" role="status"></span><?php echo lang('laity_tip_sending');?></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(function(){
    var m = document.getElementById('laityTipModal');
    if(!m) return;
    document.body.classList.add('modal-open');
    m.addEventListener('click', function(ev){
        if (ev.target === m) {
            if (m.parentNode) m.parentNode.removeChild(m);
            document.body.classList.remove('modal-open');
        }
    });
    var form     = document.getElementById('laityTipForm');
    var amt      = document.getElementById('laityTipAmount');
    var custom   = document.getElementById('laityTipCustom');
    var msg      = document.getElementById('laityTipMessage');
    var errEl    = document.getElementById('laityTipErr');
    var submitBtn= document.getElementById('laityTipSubmit');
    var sendUrl  = <?php echo $tipPostUrlJson;?>;
    var minAmount= <?php echo $minAmountJson;?>;
    var maxAmount= <?php echo $maxAmountJson;?>;
    var msgTooSmall=<?php echo $msgTooSmallJson;?>;
    var msgTooLarge=<?php echo $msgTooLargeJson;?>;
    var msgSuccess=<?php echo $msgSuccessJson;?>;
    var msgFailed=<?php echo $msgFailedJson;?>;
    var cardUrl=<?php echo $cardUrlJson;?>;
    var msgCardRefreshFailed=<?php echo $msgCardRefreshFailedJson;?>;
    var tid      = <?php echo $tidJson;?>;
    var balance  = <?php echo $balanceJson;?>;
    // 幂等键：同一弹窗提交重试复用，成功后重新生成
    function newIdem(){ return 'tip_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 12); }
    var idemEl = document.getElementById('laityTipIdem');
    if (idemEl && !idemEl.value) idemEl.value = newIdem();
    var toUid    = <?php echo $toUidJson;?>;

    // ====== 冷却时间实时刷新 ======
    var cooldownEl = document.getElementById('laityTipCooldown');
    var cooldownSecondsEl = document.getElementById('laityTipCooldownSeconds');
    var cooldownInterval = null;

    function refreshCooldown() {
        if (!cooldownEl) return;
        fetch(<?php echo json_encode(url('laity-tip-status'));?> + '?tid=' + tid + '&_=' + Date.now(), {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function(r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(function(data) {
            if (parseInt(data.code,10) === 0) {
                var remaining = data.cooldown_remaining || 0;
                if (form && form.__laitySubmitting) return;
                if (remaining > 0) {
                    cooldownEl.style.display = 'block';
                    cooldownSecondsEl.textContent = remaining;
                    if (submitBtn) {
                        submitBtn.disabled = true;
                        submitBtn.title = <?php echo json_encode(lang('laity_tip_cooldown_title'));?>.replace('{seconds}', remaining);
                    }
                } else {
                    cooldownEl.style.display = 'none';
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.title = '';
                    }
                }
            }
        })
        .catch(function(err) {
            // 静默失败，不影响用户操作
        });
    }

    // 弹窗打开时立即检查冷却状态
    setTimeout(refreshCooldown, 100);

    // 每 3 秒刷新一次
    cooldownInterval = setInterval(refreshCooldown, 1000);

    // 弹窗关闭时清理定时器
    var modal = document.getElementById('laityTipModal');
    if (modal) {
        var observer = new MutationObserver(function() {
            if (!document.body.contains(modal)) {
                if (cooldownInterval) {
                    clearInterval(cooldownInterval);
                    cooldownInterval = null;
                }
                observer.disconnect();
            }
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    function getCsrf(){
        var f = document.getElementById('laityTipForm');
        if (f) {
            var el = f.querySelector('input[name="csrf_token"]');
            if (el && el.value) return el.value;
        }
        var el2 = document.querySelector('input[name="csrf_token"]');
        if (el2 && el2.value) return el2.value;
        if (window.csrf_token) return window.csrf_token;
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) return meta.getAttribute('content');
        try {
            var m = document.cookie.match(/(?:^|;\s*)bbs_csrf=([^;]+)/);
            if (m) return decodeURIComponent(m[1]);
        } catch(e) {}
        return '';
    }

    function showError(t){
        if(!errEl) return;
        if(t){ errEl.textContent=t; errEl.classList.remove('d-none'); }
        else  { errEl.classList.add('d-none'); errEl.textContent=''; }
    }

    function setSubmitting(on){
        if(!submitBtn) return;
        submitBtn.disabled = !!on;
        var label = submitBtn.querySelector('.laity-tip-submit-label');
        var loading = submitBtn.querySelector('.laity-tip-submit-loading');
        if (label && loading) {
            if (on) { label.classList.add('d-none'); loading.classList.remove('d-none'); }
            else    { label.classList.remove('d-none'); loading.classList.add('d-none'); }
        }
    }

    // 打赏成功后榜单无刷新更新（弹窗内联脚本自带完整兜底链，不依赖外部 JS
    // 是否加载/是否旧缓存——手机端外部 JS 失效时这里仍能把新记录刷上榜）：
    // 响应 card 本地渲染 → 拉最新榜接口 → 整页片段替换 → 失败红色 toast 明说。
    function refreshLeaderboard(json){
        var tipId = (json.tip && json.tip.id) || 0;
        var expected = (json.card && typeof json.card.count === 'number') ? json.card.count : null;
        function applied(cardData){
            try { return !!(cardData && window.__laityTipApplyCard && window.__laityTipApplyCard(cardData, tipId)); }
            catch (e) { return false; }
        }
        if (window.__laityTipAfterTip) { window.__laityTipAfterTip(json, tid); return; }
        if (applied(json.card)) return;
        function fetchCard(attempt){
            var url = cardUrl + (cardUrl.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now();
            return fetch(url, {credentials:'same-origin', cache:'no-store', headers:{'X-Requested-With':'XMLHttpRequest'}})
                .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.json(); })
                .then(function(j){
                    if (!j || parseInt(j.code,10) !== 0 || !j.card) throw new Error('bad card');
                    if (expected !== null && (parseInt(j.card.count,10)||0) < expected && attempt < 1) {
                        return new Promise(function(res){ setTimeout(res, 600); }).then(function(){ return fetchCard(attempt+1); });
                    }
                    if (applied(j.card)) return true;
                    throw new Error('apply failed');
                })
                .catch(function(err){
                    if (attempt < 1) return new Promise(function(res){ setTimeout(res, 600); }).then(function(){ return fetchCard(attempt+1); });
                    throw err;
                });
        }
        function fetchPage(){
            var url = window.location.href.split('#')[0];
            url += (url.indexOf('?') === -1 ? '?' : '&') + '_laity_tip_refresh=' + Date.now();
            return fetch(url, {credentials:'same-origin', cache:'no-store', headers:{'X-Requested-With':'XMLHttpRequest'}})
                .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.text(); })
                .then(function(html){
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var fresh = doc.getElementById('laityTipLeaderboardCard');
                    var cur = document.getElementById('laityTipLeaderboardCard');
                    if (!fresh) throw new Error('card not found');
                    var st = fresh.querySelector('.laity-tip-leaderboard-stats');
                    var fc = st ? parseInt(st.getAttribute('data-count'),10) : NaN;
                    if (expected !== null && !isNaN(fc) && fc < expected) throw new Error('stale card');
                    var imported = document.importNode(fresh, true);
                    if (cur && cur.parentNode) cur.parentNode.replaceChild(imported, cur);
                    else {
                        var anchorEl = document.querySelector('.thread-actions') || document.querySelector('article');
                        if (!anchorEl || !anchorEl.parentNode) throw new Error('no anchor');
                        if (anchorEl.nextSibling) anchorEl.parentNode.insertBefore(imported, anchorEl.nextSibling);
                        else anchorEl.parentNode.appendChild(imported);
                    }
                    return true;
                });
        }
        // 外部渲染函数不在时拉接口数据也渲染不了，直接整页片段，不白等重试
        var chain = window.__laityTipApplyCard ? fetchCard(0).catch(function(){ return fetchPage(); }) : fetchPage();
        chain
            .catch(function(){ return new Promise(function(res){ setTimeout(res, 700); }).then(fetchPage); })
            .catch(function(){
                try { if (window.XN && XN.toast) XN.toast(msgCardRefreshFailed, 'danger'); } catch (e) {}
            });
    }

    // 暴露给 inline onsubmit 调用
    window.__laityTipFormSubmit = function(f, e){
        e.preventDefault();
        e.stopPropagation();
        if (f.__laitySubmitting) return false;
        showError('');
        // 金额兜底：隐藏字段未同步时直接读自定义输入 / 选中快捷金额
        if (!/^\d+$/.test(String(amt.value || '').trim())) {
            var cv = custom ? String(custom.value || '').trim() : '';
            var act = m.querySelector('.laity-tip-preset.active');
            if (/^\d+$/.test(cv)) amt.value = cv;
            else if (act) amt.value = act.getAttribute('data-value') || '';
        }
        if (!/^\d+$/.test(String(amt.value || '').trim())) { showError(msgTooSmall); if(custom) custom.focus(); return false; }
        var v = parseInt(amt.value, 10);
        if(!v || v < minAmount){ showError(msgTooSmall); if(custom) custom.focus(); return false; }
        if(v > maxAmount){ showError(msgTooLarge); if(custom) custom.focus(); return false; }
        if(v > balance){ showError(<?php echo json_encode(lang('laity_tip_insufficient_balance'));?>); return false; }
        f.__laitySubmitting = true;
        setSubmitting(true);
        var body = new URLSearchParams();
        ['tid', 'to_uid', 'idem_key', 'message'].forEach(function(name){
            var el = f.querySelector('[name="' + name + '"]');
            body.append(name, el ? el.value : '');
        });
        body.append('amount', String(v));
        body.append('csrf_token', getCsrf());
        fetch(sendUrl, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function(r){ return r.text().then(function(t){ return { ok: r.ok, status: r.status, text: t }; }); })
        .then(function(res){
            f.__laitySubmitting = false;
            setSubmitting(false);
            if(!res.ok){
                var t = String(res.text || '').trim();
                showError(t && t.length < 120 && t.indexOf('<') === -1 ? t : msgFailed);
                return;
            }
            try {
                var json = JSON.parse(res.text);
                if(parseInt(json.code,10) === 0){
                    var m2 = document.getElementById('laityTipModal');
                    if (m2 && m2.parentNode) m2.parentNode.removeChild(m2);
                    document.body.classList.remove('modal-open');
                    try { if(window.XN && XN.toast) XN.toast(json.message || msgSuccess, 'success'); } catch (te) {}
                    refreshLeaderboard(json);
                } else {
                    showError(json.message || msgFailed);
                }
            } catch(parseErr){
                showError(msgFailed);
            }
        })
        .catch(function(err){
            f.__laitySubmitting = false;
            setSubmitting(false);
            showError(msgFailed);
        });
        return false;
    };

})();
</script>