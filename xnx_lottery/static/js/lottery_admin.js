/** xnx_lottery 后台：全部无刷新（tab/筛选/分页局部替换，保存/开奖/补发就地反馈） */
(function() {
    'use strict';
    if (window._xnx_lottery_admin_bound) return;
    window._xnx_lottery_admin_bound = true;

    function container() { return document.getElementById('xnx-lottery-admin'); }
    function networkMsg() {
        var c = container();
        return (c && c.getAttribute('data-msg-network')) || 'Network error';
    }
    function toast(msg, ok) {
        if (!msg) return;
        if (typeof XN !== 'undefined' && XN.toast) { XN.toast(msg, ok ? 'success' : 'danger'); return; }
        var el = document.createElement('div');
        el.className = 'alert position-fixed bottom-0 start-50 translate-middle-x mb-3 py-2 px-3 '
            + (ok ? 'alert-success' : 'alert-danger');
        el.style.zIndex = '3000';
        el.textContent = msg;
        document.body.appendChild(el);
        setTimeout(function() { el.remove(); }, 3000);
    }
    function activateSubTab(target) {
        var c = container();
        if (!c) return;
        c.querySelectorAll('.xnx-subtab-nav button[data-subtab-target]').forEach(function(b) {
            var on = b.getAttribute('data-subtab-target') === target;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        c.querySelectorAll('.tab-pane').forEach(function(pane) {
            if (pane.id === 'thread-activity' || pane.id === 'thread-winners') {
                var on = '#' + pane.id === target;
                pane.classList.toggle('show', on);
                pane.classList.toggle('active', on);
            }
        });
        window._xnx_lottery_subtab = target;
    }
    function syncToggle() {
        var et = document.getElementById('enabled_thread');
        var block = document.getElementById('lottery-thread-config-block');
        if (block) block.style.display = (et && et.checked) ? '' : 'none';
    }
    function syncEditForm(form) {
        if (!form) return;
        var type = form.querySelector('.xnx-edit-prize-type');
        var isCredits = type && type.value === 'credits';
        form.querySelectorAll('.xnx-edit-credits-fields').forEach(function(el) {
            el.style.display = isCredits ? '' : 'none';
        });
        var mode = form.querySelector('.xnx-edit-draw-mode');
        var wrap = form.querySelector('.xnx-edit-draw-time-wrap');
        if (wrap) wrap.style.display = (mode && mode.value === '1') ? '' : 'none';
    }
    function afterSwap() {
        syncToggle();
        var c = container();
        if (c) c.querySelectorAll('.xnx-edit-form').forEach(syncEditForm);
        var qs = new URLSearchParams(location.search);
        if (qs.get('filter_uid') || qs.get('filter_prize_type') || qs.get('winner_page')) {
            activateSubTab('#thread-winners');
        } else if (qs.get('thread_keyword') || qs.get('thread_status') || qs.get('thread_page')) {
            activateSubTab('#thread-activity');
        } else if (window._xnx_lottery_subtab) {
            activateSubTab(window._xnx_lottery_subtab);
        }
    }
    function loadPartial(url, push) {
        var c = container();
        if (!c) return Promise.resolve(false);
        var bar = document.createElement('div');
        bar.className = 'progress position-fixed top-0 start-0 w-100';
        bar.style.height = '3px'; bar.style.zIndex = '2000';
        var fill = document.createElement('div');
        fill.className = 'progress-bar progress-bar-striped progress-bar-animated w-100';
        bar.appendChild(fill); document.body.appendChild(bar);
        return fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function(r) {
                if (!r.ok) throw new Error('http ' + r.status);
                return r.text();
            })
            .then(function(html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var fresh = doc.getElementById('xnx-lottery-admin');
                if (!fresh) throw new Error('no container');
                c.replaceWith(document.importNode(fresh, true));
                if (push) history.pushState(null, '', url);
                afterSwap();
                return true;
            })
            .catch(function() {
                // 加载失败留在原页红提示，不跳走、不丢当前筛选
                toast(networkMsg(), false);
                return false;
            })
            .then(function(ok) { bar.remove(); return ok; });
    }
    window.addEventListener('popstate', function() { loadPartial(location.href, false); });

    document.addEventListener('click', function(e) {
        var c = container();
        if (!c || !c.contains(e.target)) return;
        var editBtn = e.target.closest('.xnx-edit-toggle');
        if (editBtn) {
            e.preventDefault();
            var row = c.querySelector(editBtn.getAttribute('data-edit-target'));
            var willShow = row && row.style.display === 'none';
            c.querySelectorAll('.xnx-edit-row').forEach(function(r) { r.style.display = 'none'; });
            c.querySelectorAll('.xnx-edit-toggle').forEach(function(b) { b.setAttribute('aria-expanded', 'false'); });
            if (row && willShow) {
                row.style.display = '';
                editBtn.setAttribute('aria-expanded', 'true');
                syncEditForm(row.querySelector('.xnx-edit-form'));
                var first = row.querySelector('input:not([type="hidden"]):not([disabled]),select:not([disabled])');
                if (first) first.focus();
            }
            return;
        }
        var cancelBtn = e.target.closest('.xnx-edit-cancel');
        if (cancelBtn) {
            e.preventDefault();
            var form = cancelBtn.closest('.xnx-edit-form');
            if (form) {
                form.reset();
                var urlInput = form.querySelector('.xnx-edit-img-url');
                var preview = form.querySelector('.xnx-edit-img-preview');
                var removeBtn = form.querySelector('.xnx-edit-img-remove');
                var fileInput = form.querySelector('.xnx-edit-img-file');
                var orig = urlInput ? (urlInput.getAttribute('data-original') || '') : '';
                if (urlInput) urlInput.value = orig;
                if (preview) { preview.src = orig; preview.style.display = orig ? '' : 'none'; }
                if (removeBtn) removeBtn.style.display = orig ? '' : 'none';
                if (fileInput) fileInput.value = '';
                syncEditForm(form);
                var editRow = form.closest('.xnx-edit-row');
                if (editRow) editRow.style.display = 'none';
                c.querySelectorAll('.xnx-edit-toggle').forEach(function(b) { b.setAttribute('aria-expanded', 'false'); });
            }
            return;
        }
        var upBtn = e.target.closest('.xnx-edit-img-upload');
        if (upBtn) {
            e.preventDefault();
            if (upBtn.disabled) return;
            var fInput = upBtn.closest('.xnx-edit-form').querySelector('.xnx-edit-img-file');
            if (fInput) fInput.click();
            return;
        }
        var rmBtn = e.target.closest('.xnx-edit-img-remove');
        if (rmBtn) {
            e.preventDefault();
            var rform = rmBtn.closest('.xnx-edit-form');
            var rUrl = rform.querySelector('.xnx-edit-img-url');
            var rPreview = rform.querySelector('.xnx-edit-img-preview');
            if (rUrl) rUrl.value = '';
            if (rPreview) { rPreview.removeAttribute('src'); rPreview.style.display = 'none'; }
            rmBtn.style.display = 'none';
            return;
        }
        var subBtn = e.target.closest('button[data-subtab-target]');
        if (subBtn) { e.preventDefault(); activateSubTab(subBtn.getAttribute('data-subtab-target')); return; }
        if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        var link = e.target.closest('a[href]');
        if (link && link.href.indexOf('plugin-setting-xnx_lottery') >= 0
            && !link.target && !link.hasAttribute('download')) {
            e.preventDefault();
            loadPartial(link.href, true);
        }
    });
    document.addEventListener('change', function(e) {
        if (e.target.id === 'enabled_thread') syncToggle();
        var c = container();
        if (!c || !c.contains(e.target)) return;
        if (e.target.name === 'thread_status' || e.target.name === 'filter_prize_type') {
            var filterForm = e.target.closest('form');
            if (filterForm && filterForm.requestSubmit) filterForm.requestSubmit();
            return;
        }
        if (e.target.classList.contains('xnx-edit-prize-type') || e.target.classList.contains('xnx-edit-draw-mode')) {
            syncEditForm(e.target.closest('.xnx-edit-form'));
            return;
        }
        if (e.target.classList.contains('xnx-edit-img-file')) {
            var input = e.target;
            var file = input.files && input.files[0];
            var form = input.closest('.xnx-edit-form');
            if (!file || !form) return;
            if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) {
                toast(c.getAttribute('data-msg-not-image'), false); input.value = ''; return;
            }
            if (file.size > 5 * 1024 * 1024) {
                toast(c.getAttribute('data-msg-too-large'), false); input.value = ''; return;
            }
            var upBtn = form.querySelector('.xnx-edit-img-upload');
            var fd = new FormData();
            fd.append('file', file);
            fd.append('csrf_token', c.getAttribute('data-csrf-token') || '');
            if (upBtn) upBtn.disabled = true;
            toast(c.getAttribute('data-msg-uploading'), true);
            fetch(c.getAttribute('data-upload-url'), {method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function(r) {
                    return r.text().then(function(t) {
                        var res = null;
                        try { res = JSON.parse(t); } catch (err) { res = null; }
                        if (!r.ok || !res) throw new Error('bad response');
                        return res;
                    });
                })
                .then(function(res) {
                    var url = res && res.message && typeof res.message === 'object' ? res.message.url : '';
                    if (parseInt(res.code, 10) !== 0 || !url) {
                        toast(res && typeof res.message === 'string' ? res.message : c.getAttribute('data-msg-upload-fail'), false);
                        return;
                    }
                    var urlInput = form.querySelector('.xnx-edit-img-url');
                    var preview = form.querySelector('.xnx-edit-img-preview');
                    var removeBtn = form.querySelector('.xnx-edit-img-remove');
                    if (urlInput) urlInput.value = url;
                    if (preview) { preview.src = url; preview.style.display = ''; }
                    if (removeBtn) removeBtn.style.display = '';
                    toast(c.getAttribute('data-msg-upload-ok'), true);
                })
                .catch(function() { toast(c.getAttribute('data-msg-upload-fail'), false); })
                .then(function() {
                    if (upBtn) upBtn.disabled = false;
                    input.value = '';
                });
        }
    });
    document.addEventListener('submit', function(e) {
        var c = container();
        if (!c || !c.contains(e.target)) return;
        var form = e.target;
        e.preventDefault();
        if (form.dataset.xnxSubmitting === '1') return;
        // 筛选表单（GET）：保留另一子页参数，只覆盖本表单字段
        if (form.id === 'thread-activity-filter-form' || form.id === 'thread-winners-filter-form') {
            var u = new URL(location.href);
            u.searchParams.set('tab', 'thread');
            new FormData(form).forEach(function(v, k) {
                if (String(v) === '' || String(v) === '-1') u.searchParams.delete(k);
                else u.searchParams.set(k, String(v));
            });
            loadPartial(u.toString(), true);
            return;
        }
        var submit = function() {
            if (form.dataset.xnxSubmitting === '1') return;
            form.dataset.xnxSubmitting = '1';
            var btn = form.querySelector('[type="submit"]');
            var original = btn ? Array.prototype.slice.call(btn.childNodes) : [];
            if (btn) {
                btn.disabled = true;
                var spin = document.createElement('span');
                spin.className = 'spinner-border spinner-border-sm me-1';
                btn.replaceChildren(spin, document.createTextNode('...'));
            }
            fetch(form.getAttribute('action'), {
                method: 'POST', body: new FormData(form),
                headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function(r) {
                return r.text().then(function(t) {
                    var res = null;
                    try { res = JSON.parse(t); } catch (err) { res = null; }
                    if (!res) throw new Error('bad response');
                    return res;
                });
            }).then(function(res) {
                var ok = parseInt(res.code, 10) === 0;
                toast(res.message ? String(res.message) : networkMsg(), ok);
                if (ok) return loadPartial(location.href, false);
            }).catch(function() { toast(networkMsg(), false); })
              .then(function() {
                  delete form.dataset.xnxSubmitting;
                  if (btn && document.contains(btn)) {
                      btn.disabled = false;
                      btn.replaceChildren.apply(btn, original);
                  }
              });
        };
        var confirmAction = form.getAttribute('data-confirm-action');
        if (confirmAction && typeof XN !== 'undefined' && XN.confirm) {
            var text = form.getAttribute('data-confirm-text') || confirmAction;
            XN.confirm(text, submit, {type: 'danger', cancelCallback: function() { form.reset(); }});
        } else {
            submit();
        }
    });
    afterSwap();
})();
