/**
 * xnx_lottery 发帖表单抽奖配置交互逻辑
 * 纯原生 JS，无 jQuery 依赖
 * 单奖品设计：一个抽奖活动只能设 1 个奖品
 * 支持手机端(m)和桌面端(d)双实例，通过 class 选择器在各自 card 容器内独立操作
 */
(function() {
    'use strict';

    // ponytail: Tab 方案后单实例，根容器 id=pane-lottery，class=special-topic-pane
    // 兼容旧版 .lottery-card 多实例选择器
    var cards = document.querySelectorAll('#pane-lottery, .lottery-card');
    if (!cards.length) return;

    // 初始化每个卡片实例
    cards.forEach(function(card) {
        initCard(card);
    });

    // 表单提交前序列化（htmx:config:request 是 htmx 4 发送请求前的事件）
    var form = document.getElementById('form');
    if (form) {
        // htmx 提交前：直接注入已序列化参数（此时序列化已完成，改 DOM input 无效）
        form.addEventListener('htmx:config:request', function(evt) {
            if (evt.detail && evt.detail.parameters) {
                var data = buildLotteryDataString();
                if (data === '') {
                    delete evt.detail.parameters['lottery_data'];
                } else {
                    evt.detail.parameters['lottery_data'] = data;
                }
            }
        });
        // 原生 submit capture 阶段序列化（最早的时机，确保 htmx 开始序列化之前就填好）
        form.addEventListener('submit', function(evt) {
            serializeAndFill();
        }, true);
        // htmx:confirm 事件：校验 + 异步扣费确认
        // ponytail: 不用 issueRequest（post.htm 第735行积分确认的 confirmCreditsDeduct
        // 也会调 issueRequest，两者冲突会导致抽奖弹窗未确认就发请求）。
        // 改用 dropRequest 彻底放弃当前请求，用户确认后设 lotteryConfirmed=true
        // 并重新触发 submit（htmx 再走 htmx:confirm，此时放行）。
        var lotteryConfirmed = false;
        form.addEventListener('htmx:confirm', function(evt) {
            // 提交前校验：奖品必填、中奖人数必填
            var validateErr = getValidateError();
            var confirmMsg = getConfirmMessage();
            if (validateErr) {
                evt.preventDefault();
                if (evt.detail && typeof evt.detail.dropRequest === 'function') {
                    evt.detail.dropRequest();
                }
                if (typeof XN !== 'undefined' && XN.toast) {
                    XN.toast(validateErr, 'danger');
                }
                lotteryConfirmed = false;
                // ponytail: 显式重置积分确认异步标志位 + 恢复按钮
                // 不能依赖 post.htm 的 setTimeout(0) 兜底，因为积分确认监听器可能
                // 已在本监听器之前执行并设置 _htmxConfirmAsync=true（监听器执行顺序
                // 由各 JS 文件加载顺序决定，不可假设）
                window._htmxConfirmAsync = false;
                if (typeof window.resetPostSubmit === 'function') {
                    window.resetPostSubmit();
                }
                return;
            }
            // 已确认过，放行（不 preventDefault，让 post.htm 积分确认正常工作）
            if (lotteryConfirmed) {
                lotteryConfirmed = false;
                return;
            }
            // 再次计算 confirmMsg（与前面 log 行复用避免重复）
            if (!confirmMsg) {
                return;  // 不需要确认，放行
            }
            // 需要异步确认：dropRequest 彻底放弃当前请求
            evt.preventDefault();
            if (evt.detail && typeof evt.detail.dropRequest === 'function') {
                evt.detail.dropRequest();
            }
            // 标记异步确认中，阻止核心 setTimeout(0) 恢复按钮
            window._htmxConfirmAsync = true;
            XN.confirm(confirmMsg, function() {
                // 用户确认：设标志位，重新触发提交
                window._htmxConfirmAsync = false;
                lotteryConfirmed = true;
                if (window.resetPostSubmit) window.resetPostSubmit();
                htmx.trigger(form, 'submit');
            }, {
                type: 'warning',
                title: getLang('confirm_title', '扣费确认'),
                okText: getLang('confirm_ok', '确认扣费'),
                cancelText: getLang('confirm_cancel', '取消'),
                cancelCallback: function() {
                    window._htmxConfirmAsync = false;
                    if (window.resetPostSubmit) window.resetPostSubmit();
                }
            });
        });
        // 兜底：原生 submit 事件（非 htmx 提交时）只做序列化，不弹 toast
        // ponytail: htmx 提交是主路径，校验由 htmx:confirm 负责；非 htmx 提交时
        // （极少场景）不弹 toast 避免重复，由后端 message() 兜底校验
        form.addEventListener('submit', function(evt) {
            serializeAndFill();
        }, true);
    }

    // ========== 语言兜底 ==========
    function getLang(key, fallback) {
        return (typeof LOTTERY_LANG !== 'undefined' && LOTTERY_LANG[key]) ? LOTTERY_LANG[key] : fallback;
    }

    // ========== 提交前校验 ==========
    // 返回错误消息字符串，无错误返回空字符串
    function getValidateError() {
        var activeCard = getActiveCard();
        if (!activeCard) return '';

        var winnerCountInput = activeCard.querySelector('.lottery-winner-count');
        var winnerCount = winnerCountInput ? parseInt(winnerCountInput.value, 10) || 0 : 0;
        var cfgEl = activeCard.querySelector('.lottery-config') || activeCard;
        var wcMin = parseInt(cfgEl.getAttribute('data-winner-count-min') || '1', 10);
        var wcMax = parseInt(cfgEl.getAttribute('data-winner-count-max') || '100', 10);
        if (winnerCount < wcMin || winnerCount > wcMax) {
            return getLang('winner_count_range', '中奖人数需在 {min}-{max} 之间')
                .replace('{min}', wcMin).replace('{max}', wcMax);
        }

        var typeSelect = activeCard.querySelector('.lottery-prize-type');
        var type = typeSelect ? typeSelect.value : 'custom';
        if (type === 'credits') {
            var amountInput = activeCard.querySelector('.lottery-prize-credits-amount');
            var amount = amountInput ? parseInt(amountInput.value, 10) || 0 : 0;
            var pcMin = parseInt(cfgEl.getAttribute('data-prize-credits-min') || '1', 10);
            var pcMax = parseInt(cfgEl.getAttribute('data-prize-credits-max') || '1000', 10);
            if (amount < pcMin || amount > pcMax) {
                return getLang('prize_credits_range', '奖品积分需在 {min}-{max} 之间')
                    .replace('{min}', pcMin).replace('{max}', pcMax);
            }
        } else if (type === 'custom') {
            var customNameInput = activeCard.querySelector('.lottery-prize-custom-name');
            var customName = customNameInput ? customNameInput.value.trim() : '';
            if (!customName) {
                return getLang('prize_name_required', '请填写奖品名称');
            }
        }

        return '';
    }

    // ========== 收集需要确认的弹窗消息 ==========
    // 返回合并后的确认消息，无需确认时返回空字符串
    function getConfirmMessage() {
        var activeCard = getActiveCard();
        if (!activeCard) return '';

        var msgs = [];
        // 场景：奖品是积分的扣除提醒（发起人需扣除 amount × winner_count）
        var typeSelect = activeCard.querySelector('.lottery-prize-type');
        if (typeSelect && typeSelect.value === 'credits') {
            var amountInput = activeCard.querySelector('.lottery-prize-credits-amount');
            var winnerCountInput = activeCard.querySelector('.lottery-winner-count');
            var amount = amountInput ? parseInt(amountInput.value, 10) || 0 : 0;
            var winnerCount = winnerCountInput ? parseInt(winnerCountInput.value, 10) || 0 : 0;
            if (amount > 0 && winnerCount > 0) {
                var creditsTypeSelect = activeCard.querySelector('.lottery-prize-credits-type');
                var typeLabel = '';
                if (creditsTypeSelect) {
                    var opt = creditsTypeSelect.options[creditsTypeSelect.selectedIndex];
                    typeLabel = opt ? opt.textContent : creditsTypeSelect.value;
                }
                if (!typeLabel) typeLabel = 'credits';
                var total = amount * winnerCount;
                var msg = getLang('confirm_create_cost', '发起抽奖将扣除 {n} {type}，是否继续？')
                    .replace('{n}', total).replace('{type}', typeLabel);
                msgs.push(msg);
            }
        }
        return msgs.join('\n\n');
    }

    // ========== 找到当前启用的卡片 ==========
    // ponytail: Tab 方案后单实例（suffix 固定 'd'），无 .lottery-enable 勾选框，
    // 改为检查 pane 是否可见（display !== 'none'）来判断当前是否启用抽奖。
    // 兼容旧版：若存在 .lottery-enable 仍按勾选状态判断。
    function getActiveCard() {
        for (var i = 0; i < cards.length; i++) {
            var enable = cards[i].querySelector('.lottery-enable');
            if (enable) {
                // 旧版兼容：勾选才启用
                if (enable.checked) return cards[i];
                continue;
            }
            // Tab 方案：pane 可见即启用
            if (cards[i].style.display !== 'none') {
                return cards[i];
            }
        }
        return null;
    }

    // ========== 奖品选积分类型即时提示（用 XN.toast 统一样式）==========
    // 用户在奖品选择"积分"类型时，提示对应积分将从账户扣除（amount × winner_count）
    function notifyPrizeCreditsOnChange(card) {
        var typeSelect = card.querySelector('.lottery-prize-type');
        if (!typeSelect || typeSelect.value !== 'credits') return;
        var amountInput = card.querySelector('.lottery-prize-credits-amount');
        var winnerCountInput = card.querySelector('.lottery-winner-count');
        var amount = amountInput ? (parseInt(amountInput.value, 10) || 0) : 0;
        var winnerCount = winnerCountInput ? (parseInt(winnerCountInput.value, 10) || 0) : 0;
        if (amount <= 0 || winnerCount <= 0) return;
        // 从 select 的 option 文本读取积分类型显示名（后端已注入多语言 label）
        var creditsTypeSelect = card.querySelector('.lottery-prize-credits-type');
        var typeLabel = '';
        if (creditsTypeSelect) {
            var opt = creditsTypeSelect.options[creditsTypeSelect.selectedIndex];
            typeLabel = opt ? opt.textContent : creditsTypeSelect.value;
        }
        if (!typeLabel) typeLabel = 'credits';
        var total = amount * winnerCount;
        var msg = getLang('create_cost_tip', '发起将扣除 {n} {type}')
            .replace('{n}', total).replace('{type}', typeLabel);
        if (typeof XN !== 'undefined' && XN.toast) {
            XN.toast(msg, 'warning');
        }
    }

    // ========== 实时更新发起扣费提示 ==========
    function updateCreateCostTip(card) {
        var tip = card.querySelector('.lottery-create-cost-tip');
        var tipText = card.querySelector('.lottery-create-cost-text');
        if (!tip || !tipText) return;

        var typeSelect = card.querySelector('.lottery-prize-type');
        if (!typeSelect || typeSelect.value !== 'credits') {
            tip.style.display = 'none';
            return;
        }
        var amountInput = card.querySelector('.lottery-prize-credits-amount');
        var winnerCountInput = card.querySelector('.lottery-winner-count');
        var amount = amountInput ? (parseInt(amountInput.value, 10) || 0) : 0;
        var winnerCount = winnerCountInput ? (parseInt(winnerCountInput.value, 10) || 0) : 0;
        if (amount <= 0 || winnerCount <= 0) {
            tip.style.display = 'none';
            return;
        }
        var creditsTypeSelect = card.querySelector('.lottery-prize-credits-type');
        var typeLabel = '';
        if (creditsTypeSelect) {
            var opt = creditsTypeSelect.options[creditsTypeSelect.selectedIndex];
            typeLabel = opt ? opt.textContent : creditsTypeSelect.value;
        }
        if (!typeLabel) typeLabel = 'credits';
        var total = amount * winnerCount;
        var msg = getLang('create_cost_tip', '发起将扣除 {n} {type}')
            .replace('{n}', total).replace('{type}', typeLabel);
        tipText.textContent = msg;
        tip.style.display = '';
    }

    // ========== 初始化单个卡片 ==========
    function initCard(card) {
        var config = card.querySelector('.lottery-config');
        if (!config) return;
        var enable = card.querySelector('.lottery-enable');

        // 旧版 .lottery-enable 存在时才绑定开关切换
        if (enable) {
            enable.addEventListener('change', function() {
                config.style.display = this.checked ? '' : 'none';
                if (this.checked) {
                    updatePrizeFieldsVisibility(card);
                    updateCreateCostTip(card);
                }
            });
        } else {
            // Tab 方案：默认显示配置区，初始化字段可见性
            updatePrizeFieldsVisibility(card);
        }

        // 配置区事件委托：奖品类型切换 + 图片上传 + 积分变化
        config.addEventListener('change', function(e) {
            // 奖品类型切换
            if (e.target.classList.contains('lottery-prize-type')) {
                updatePrizeFieldsVisibility(card);
                notifyPrizeCreditsOnChange(card);
                updateCreateCostTip(card);
                return;
            }
            // 积分类型/金额/中奖人数变化
            if (e.target.classList.contains('lottery-prize-credits-type')
                || e.target.classList.contains('lottery-prize-credits-amount')
                || e.target.classList.contains('lottery-winner-count')) {
                notifyPrizeCreditsOnChange(card);
                updateCreateCostTip(card);
                return;
            }
            // 图片文件选择
            if (e.target.classList.contains('lottery-prize-image-file')) {
                handleImageUpload(card, e.target);
                return;
            }
        });

        // 图片上传按钮点击
        config.addEventListener('click', function(e) {
            var removeBtn = e.target.closest('.lottery-prize-image-remove');
            if (removeBtn) {
                var urlEl = card.querySelector('.lottery-prize-image-url');
                var prevEl = card.querySelector('.lottery-prize-image-preview');
                if (urlEl) urlEl.value = '';
                if (prevEl) { prevEl.removeAttribute('src'); prevEl.style.display = 'none'; }
                removeBtn.style.display = 'none';
                return;
            }
            var uploadBtn = e.target.closest('.lottery-prize-image-upload');
            if (uploadBtn) {
                var fileInput = uploadBtn.parentElement.querySelector('.lottery-prize-image-file');
                if (fileInput) fileInput.click();
                return;
            }
        });

        // 开奖方式切换
        var drawMode = card.querySelector('.lottery-draw-mode');
        var drawHoursField = card.querySelector('.lottery-field-draw-hours');
        if (drawMode && drawHoursField) {
            drawMode.addEventListener('change', function() {
                drawHoursField.style.display = this.value === '1' ? '' : 'none';
            });
        }
    }

    // ========== 奖品字段可见性切换（单奖品）==========
    function updatePrizeFieldsVisibility(card) {
        var typeSelect = card.querySelector('.lottery-prize-type');
        if (!typeSelect) return;
        var type = typeSelect.value;

        var creditsTypeField = card.querySelector('.lottery-field-credits-type');
        var creditsAmountField = card.querySelector('.lottery-field-credits-amount');
        var customNameField = card.querySelector('.lottery-field-custom-name');
        var customImageField = card.querySelector('.lottery-field-custom-image');

        if (creditsTypeField) creditsTypeField.style.display = type === 'credits' ? '' : 'none';
        if (creditsAmountField) creditsAmountField.style.display = type === 'credits' ? '' : 'none';
        if (customNameField) customNameField.style.display = type === 'custom' ? '' : 'none';
        if (customImageField) customImageField.style.display = '';
    }

    // ========== 图片上传 ==========
    function handleImageUpload(card, fileInput) {
        var file = fileInput.files && fileInput.files[0];
        if (!file) return;

        var configEl = card.querySelector('.lottery-config') || card;
        var uploadUrl = configEl.getAttribute('data-upload-url');
        var csrfToken = configEl.getAttribute('data-csrf-token');
        if (!uploadUrl) return;
        if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type || '')) {
            if (typeof XN !== 'undefined' && XN.toast) XN.toast(getLang('upload_not_image', '请选择图片文件'), 'danger');
            fileInput.value = '';
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            if (typeof XN !== 'undefined' && XN.toast) XN.toast(getLang('upload_too_large', '图片不能超过 5MB'), 'danger');
            fileInput.value = '';
            return;
        }
        var uploadBtn = card.querySelector('.lottery-prize-image-upload');
        if (uploadBtn) uploadBtn.disabled = true;
        var urlInput = card.querySelector('.lottery-prize-image-url');
        var previewImg = card.querySelector('.lottery-prize-image-preview');

        var formData = new FormData();
        formData.append('file', file);
        formData.append('csrf_token', csrfToken || '');

        if (typeof XN !== 'undefined' && XN.toast) {
            XN.toast(getLang('upload_uploading', '上传中...'), 'info');
        }

        fetch(uploadUrl, {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrfToken
            }
        }).then(function(r) {
            return r.json();
        }).then(function(res) {
            if (parseInt(res.code, 10) === 0 && res.message && res.message.url) {
                if (urlInput) urlInput.value = res.message.url;
                if (previewImg) {
                    previewImg.src = res.message.url;
                    previewImg.style.display = '';
                }
                var rm = card.querySelector('.lottery-prize-image-remove');
                if (rm) rm.style.display = '';
                if (typeof XN !== 'undefined' && XN.toast) {
                    XN.toast(getLang('upload_success', '上传成功'), 'success');
                }
            } else {
                var errMsg = (typeof res.message === 'string') ? res.message : getLang('upload_fail', '上传失败');
                if (typeof XN !== 'undefined' && XN.toast) {
                    XN.toast(errMsg, 'danger');
                }
            }
        }).catch(function() {
            if (typeof XN !== 'undefined' && XN.toast) {
                XN.toast(getLang('upload_fail', '上传失败'), 'danger');
            }
        }).then(function() {
            if (uploadBtn) uploadBtn.disabled = false;
        });

        // 清空 file input 以便重复选择同一文件
        fileInput.value = '';
    }

    // ========== 序列化抽奖配置 ==========
    function buildLotteryDataString() {
        var activeCard = getActiveCard();
        if (!activeCard) return '';
        var data = serializeCard(activeCard);
        return data ? JSON.stringify(data) : '';
    }

    function serializeAndFill() {
        var dataInput = document.getElementById('lottery_data');
        if (!dataInput) return;
        dataInput.value = buildLotteryDataString();
    }

    // 单奖品序列化：直接从 card 读取字段，不再循环 .lottery-prize-row
    function serializeCard(card) {
        var typeSelect = card.querySelector('.lottery-prize-type');
        var type = typeSelect ? typeSelect.value : 'custom';

        var prize = { type: type };
        if (type === 'credits') {
            var creditsType = card.querySelector('.lottery-prize-credits-type');
            var creditsAmount = card.querySelector('.lottery-prize-credits-amount');
            prize.credits_type = creditsType ? creditsType.value : 'credits';
            prize.amount = creditsAmount ? parseInt(creditsAmount.value, 10) || 0 : 0;
            var creditsImage = card.querySelector('.lottery-prize-image-url');
            if (creditsImage && creditsImage.value) prize.image = creditsImage.value;
        } else if (type === 'custom') {
            var customName = card.querySelector('.lottery-prize-custom-name');
            var customImage = card.querySelector('.lottery-prize-image-url');
            prize.name = customName ? customName.value.trim() : '';
            if (customImage && customImage.value) {
                prize.image = customImage.value;
            }
        }

        var winnerCountInput = card.querySelector('.lottery-winner-count');
        var drawModeSelect = card.querySelector('.lottery-draw-mode');
        var drawHoursInput = card.querySelector('.lottery-draw-hours');
        var excludeAuthorCheckbox = card.querySelector('.lottery-exclude-author');
        var groupCheckboxes = card.querySelectorAll('.lottery-group:checked');

        var allowGroups = [];
        groupCheckboxes.forEach(function(cb) {
            var v = parseInt(cb.value, 10);
            if (!isNaN(v)) allowGroups.push(v);
        });

        var drawMode = drawModeSelect ? parseInt(drawModeSelect.value, 10) : 0;
        var drawHours = drawHoursInput ? parseInt(drawHoursInput.value, 10) || 24 : 24;
        // 自动开奖时计算开奖时间戳
        // ponytail: 编辑页未改动倒计时时沿用原开奖时间，避免重算导致开奖时间漂移
        // 原始开奖时间在 .lottery-config 的 data 属性上（不在 card 根元素）
        var drawTime = 0;
        if (drawMode === 1) {
            var configEl = card.querySelector('.lottery-config');
            var originalDrawTime = configEl ? parseInt(configEl.getAttribute('data-original-draw-time') || '0', 10) : 0;
            var originalDrawHours = configEl ? parseInt(configEl.getAttribute('data-original-draw-hours') || '0', 10) : 0;
            if (originalDrawTime > 0 && originalDrawHours > 0 && drawHours === originalDrawHours) {
                drawTime = originalDrawTime;
            } else {
                drawTime = Math.floor(Date.now() / 1000) + drawHours * 3600;
            }
        }

        return {
            prizes: [prize],  // 单奖品，仍以数组形式提交，后端取 [0]
            winner_count: winnerCountInput ? parseInt(winnerCountInput.value, 10) || 1 : 1,
            draw_mode: drawMode,
            draw_time: drawTime,
            allow_groups: allowGroups,
            exclude_author: excludeAuthorCheckbox && excludeAuthorCheckbox.checked ? 1 : 0
        };
    }
})();
