document.querySelectorAll('[data-print]').forEach(button =>
    button.addEventListener('click', () => window.print()));

/* 注册 PWA Service Worker（仅在 HTTPS 或 localhost 下生效） */
if ('serviceWorker' in navigator && (window.isSecureContext || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}

/* 微信文本智能识单 */
document.addEventListener('click', async event => {
    const btn = event.target.closest('[data-parse-btn]');
    if (!btn) return;
    const box = btn.closest('[data-text-parser]');
    const input = box?.querySelector('[data-parse-input]');
    const result = box?.querySelector('[data-parse-result]');
    const endpoint = box?.dataset.endpoint || '/admin/orders/parse-text';
    const text = (input?.value || '').trim();
    if (!text) {
        showToast('请先粘贴采购文本', true);
        return;
    }
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('input[name="_token"]')?.value || '';
    try {
        btn.disabled = true;
        const resp = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ text }),
        });
        if (!resp.ok) throw new Error('识别请求失败');
        const data = await resp.json();
        let filled = 0;
        for (const item of (data.matched || [])) {
            const field = document.querySelector(`input[name="items[${item.product_id}]"]`);
            if (field) {
                field.value = String(item.quantity);
                field.dispatchEvent(new Event('input', { bubbles: true }));
                filled++;
            }
        }
        const miss = (data.unmatched || []).map(u => `${u.raw}（${u.reason}）`).join('；');
        if (result) {
            result.hidden = false;
            result.textContent = `已自动填入 ${filled} 种商品` + (miss ? `。未识别：${miss}` : '，全部匹配成功！');
        }
        showToast(`已识别并填入 ${filled} 种商品`);
    } catch {
        showToast('文本识单失败，请检查网络或重试', true);
    } finally {
        btn.disabled = false;
    }
});

/* 深浅色模式切换（本地持久化） */
const themeColorMeta = document.querySelector('meta[name="theme-color"]');
const lightThemeColor = themeColorMeta?.content || '';
function syncThemeColorMeta(isDark) {
    if (!themeColorMeta) return;
    themeColorMeta.setAttribute('content', isDark ? '#0f1714' : lightThemeColor);
}
if (document.documentElement.dataset.colorScheme === 'dark') {
    syncThemeColorMeta(true);
}
document.addEventListener('click', event => {
    const toggle = event.target.closest('[data-dark-toggle]');
    if (!toggle) return;
    const isDark = document.documentElement.dataset.colorScheme === 'dark';
    const next = isDark ? 'light' : 'dark';
    if (next === 'dark') {
        document.documentElement.dataset.colorScheme = 'dark';
    } else {
        delete document.documentElement.dataset.colorScheme;
    }
    syncThemeColorMeta(next === 'dark');
    try { localStorage.setItem('erp_color_scheme', next); } catch {}
});

/* 侧边栏分组折叠 */
for (const toggle of document.querySelectorAll('[data-nav-toggle]')) {
    toggle.addEventListener('click', () => {
        const group = toggle.closest('[data-nav-group]');
        const open = group.dataset.open === 'true';
        group.dataset.open = open ? 'false' : 'true';
        toggle.setAttribute('aria-expanded', open ? 'false' : 'true');
    });
}

/* 顶栏浮层：同一时间只展开一个，展开时点击外部收起 */
const toolPops = [...document.querySelectorAll('.tool-pop')];
for (const pop of toolPops) {
    pop.addEventListener('toggle', () => {
        if (!pop.open) return;
        for (const other of toolPops) {
            if (other !== pop) other.removeAttribute('open');
        }
    });
}
document.addEventListener('click', event => {
    for (const pop of toolPops) {
        if (pop.open && !pop.contains(event.target)) pop.removeAttribute('open');
    }
});
document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    for (const pop of toolPops) pop.removeAttribute('open');
});

/* 悬浮 Toast 提示：自动淡出 + 手动关闭 + 通用动态弹出 */
function dismissToast(toast) {
    if (!toast || toast.dataset.closing === 'true') return;
    toast.dataset.closing = 'true';
    toast.classList.add('is-leaving');
    window.setTimeout(() => toast.remove(), 220);
}
function showToast(message, isError = false) {
    let stack = document.querySelector('[data-toast-stack]');
    if (!stack) {
        stack = document.createElement('div');
        stack.className = 'toast-stack no-print';
        stack.setAttribute('data-toast-stack', '');
        stack.setAttribute('aria-live', 'polite');
        document.body.append(stack);
    }
    const toast = document.createElement('div');
    toast.className = 'toast ' + (isError ? 'toast-error' : 'toast-success');
    toast.setAttribute('role', isError ? 'alert' : 'status');
    toast.setAttribute('data-toast', '');
    toast.innerHTML = isError
        ? '<span class="toast-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v4.5M12 16h.01"/></svg></span><div class="toast-body"></div><button type="button" class="toast-close" data-toast-close aria-label="关闭提示">×</button>'
        : '<span class="toast-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.4 2.4 4.8-5.2"/></svg></span><div class="toast-body"></div><button type="button" class="toast-close" data-toast-close aria-label="关闭提示">×</button>';
    toast.querySelector('.toast-body').textContent = message;
    stack.append(toast);
    window.setTimeout(() => dismissToast(toast), isError ? 4500 : 3200);
}
for (const toast of document.querySelectorAll('[data-toast]')) {
    const ms = Number(toast.dataset.autohide || 0);
    if (ms > 0) window.setTimeout(() => dismissToast(toast), ms);
}
document.addEventListener('click', event => {
    const closeBtn = event.target.closest('[data-toast-close]');
    if (closeBtn) dismissToast(closeBtn.closest('[data-toast]'));
});

/* 一键复制纯文本（微信采购单 / 微信对账单） */
document.addEventListener('click', async event => {
    const btn = event.target.closest('[data-copy-text]');
    if (!btn) return;
    const text = btn.dataset.copyText || '';
    const label = btn.dataset.copyLabel || '内容';
    if (!text) return;
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            const area = document.createElement('textarea');
            area.value = text;
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.append(area);
            area.select();
            document.execCommand('copy');
            area.remove();
        }
        showToast(`已复制${label}，可直接粘贴到微信发送`);
    } catch {
        showToast(`复制${label}失败，请检查浏览器剪贴板权限`, true);
    }
});

/* 订单详情：一键按订购量填满实送数量 */
document.addEventListener('click', event => {
    const btn = event.target.closest('[data-fill-requested]');
    if (!btn) return;
    const inputs = [...document.querySelectorAll('[data-actual-input]')];
    if (!inputs.length) return;
    for (const input of inputs) {
        input.value = input.dataset.requested || '0';
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    showToast(`已按订购数量填满全部 ${inputs.length} 行实送数量`);
});

/* 基础设置：主题配色点击实时预览 */
document.addEventListener('change', event => {
    const radio = event.target.closest('[data-theme-preview]');
    if (!radio) return;
    document.documentElement.dataset.theme = radio.dataset.themePreview || 'emerald';
});

/* 现代确认弹窗（替代原生 window.confirm） */
const confirmModal = document.querySelector('[data-ui-confirm]');
let pendingConfirmForm = null;
function closeConfirmModal() {
    if (!confirmModal) return;
    confirmModal.dataset.open = 'false';
    confirmModal.setAttribute('hidden', 'hidden');
    pendingConfirmForm = null;
}
if (confirmModal) {
    confirmModal.querySelector('[data-ui-confirm-cancel]')?.addEventListener('click', closeConfirmModal);
    confirmModal.addEventListener('click', event => {
        if (event.target === confirmModal) closeConfirmModal();
    });
    confirmModal.querySelector('[data-ui-confirm-ok]')?.addEventListener('click', () => {
        const form = pendingConfirmForm;
        closeConfirmModal();
        if (!form) return;
        form.dataset.confirmed = 'true';
        form.requestSubmit ? form.requestSubmit() : form.submit();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && confirmModal.dataset.open === 'true') closeConfirmModal();
    });
}
document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) return;
    if (form.dataset.confirmed === 'true') {
        delete form.dataset.confirmed;
        return;
    }
    event.preventDefault();
    if (!confirmModal) {
        if (window.confirm(form.dataset.confirm)) {
            form.dataset.confirmed = 'true';
            form.submit();
        }
        return;
    }
    pendingConfirmForm = form;
    const msgEl = confirmModal.querySelector('[data-ui-confirm-msg]');
    if (msgEl) msgEl.textContent = form.dataset.confirm;
    confirmModal.removeAttribute('hidden');
    requestAnimationFrame(() => { confirmModal.dataset.open = 'true'; });
    confirmModal.querySelector('[data-ui-confirm-ok]')?.focus();
});

/* 右侧滑出抽屉引擎（支持新增重置、行内数据回填、动态 Action、图片预览与密码必填切换） */
function openDrawer(drawer, trigger) {
    if (!drawer) return;
    if (trigger?.dataset.drawerTitle) {
        const heading = drawer.querySelector('.ui-drawer-head h3');
        if (heading) heading.textContent = trigger.dataset.drawerTitle;
    }
    const form = drawer.querySelector('form');
    if (form) {
        if (trigger?.dataset.drawerAction) {
            form.action = trigger.dataset.drawerAction;
        } else if (trigger?.hasAttribute('data-drawer-reset') && form.dataset.defaultAction) {
            form.action = form.dataset.defaultAction;
        }
        if (trigger?.hasAttribute('data-drawer-reset')) {
            form.reset();
            const idInput = form.querySelector('input[name="id"]');
            if (idInput) idInput.value = '';
            const editIdInput = form.querySelector('input[name="edit_id"]');
            if (editIdInput) editIdInput.value = '';
        }
        if (trigger?.dataset.drawerFill) {
            try {
                const data = JSON.parse(trigger.dataset.drawerFill);
                for (const [key, val] of Object.entries(data)) {
                    const field = form.elements.namedItem(key);
                    if (!field) continue;
                    if (field instanceof RadioNodeList || field instanceof NodeList) {
                        const list = [...field];
                        if (list.every(el => el.type === 'radio' || el.type === 'checkbox')) {
                            for (const el of list) el.checked = String(el.value) === String(val ?? '');
                        } else if (list.length) {
                            list[0].value = val ?? '';
                        }
                    } else if (field.type === 'checkbox') {
                        field.checked = val === true || val === 1 || val === '1' || val === 'true';
                    } else if ('value' in field) {
                        field.value = val ?? '';
                        if (field.tagName === 'SELECT') {
                            field.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }
                }
            } catch {}
        }
        if (trigger?.dataset.drawerPwdRequired !== undefined) {
            const pwdInput = form.querySelector('input[name="account_password"]');
            const pwdLabel = form.querySelector('[data-pwd-label]');
            const req = trigger.dataset.drawerPwdRequired === '1';
            if (pwdInput) {
                pwdInput.required = req;
                pwdInput.value = '';
            }
            if (pwdLabel) pwdLabel.textContent = req ? '初始密码' : '重设密码（选填，留空则不修改）';
        }
        if (trigger?.dataset.drawerLockRole !== undefined) {
            const lock = trigger.dataset.drawerLockRole === '1';
            for (const name of ['role', 'unit_id']) {
                const sel = form.querySelector(`select[name="${name}"]`);
                if (sel) sel.closest('label')?.toggleAttribute('hidden', lock);
                if (sel) sel.disabled = lock;
                const hid = form.querySelector(`input[type="hidden"][data-shadow="${name}"]`);
                if (hid) {
                    hid.disabled = !lock;
                    if (lock && sel) hid.value = sel.value;
                }
            }
        }
        if (trigger?.dataset.drawerImage !== undefined) {
            const imgBox = form.querySelector('[data-image-field]');
            if (imgBox) {
                const preview = imgBox.querySelector('[data-image-preview]');
                const editBtn = imgBox.querySelector('[data-image-edit]');
                const removeBtn = imgBox.querySelector('[data-image-remove]');
                const removeInput = imgBox.querySelector('[data-image-remove-input]');
                const fileInput = imgBox.querySelector('[data-image-input]');
                const status = imgBox.querySelector('[data-image-status]');
                const src = trigger.dataset.drawerImage || '';
                if (fileInput) fileInput.value = '';
                if (removeInput) removeInput.value = '0';
                if (preview) {
                    if (src) { preview.src = src; preview.hidden = false; }
                    else { preview.removeAttribute('src'); preview.hidden = true; }
                }
                if (editBtn) editBtn.hidden = !src;
                if (removeBtn) removeBtn.hidden = !src;
                if (status) status.textContent = src ? '支持点击「裁剪 / 旋转」调整现有图片，或重新上传。' : 'JPG、PNG 或 WebP，选图后可在线裁剪、旋转并自动压缩。';
            }
        }
    }
    if (trigger?.dataset.drawerMeta !== undefined) {
        const metaTarget = drawer.querySelector('[data-drawer-meta-target]');
        if (metaTarget) metaTarget.textContent = trigger.dataset.drawerMeta;
    }
    if (trigger?.dataset.drawerJson !== undefined) {
        const jsonTarget = drawer.querySelector('[data-drawer-json-target]');
        if (jsonTarget) jsonTarget.textContent = trigger.dataset.drawerJson;
    }
    drawer.removeAttribute('hidden');
    requestAnimationFrame(() => {
        drawer.dataset.open = 'true';
        const firstInput = drawer.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
        firstInput?.focus({ preventScroll: true });
    });
}
function closeDrawer(drawer) {
    if (!drawer) return;
    drawer.dataset.open = 'false';
    window.setTimeout(() => {
        if (drawer.dataset.open === 'false') drawer.setAttribute('hidden', 'hidden');
    }, 220);
}
document.addEventListener('click', event => {
    const opener = event.target.closest('[data-drawer-open]');
    if (opener) {
        event.preventDefault();
        openDrawer(document.getElementById(opener.dataset.drawerOpen), opener);
        return;
    }
    const closer = event.target.closest('[data-drawer-close]');
    if (closer) {
        closeDrawer(closer.closest('.ui-drawer'));
    }
});
document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    for (const drawer of document.querySelectorAll('.ui-drawer[data-open="true"]')) {
        closeDrawer(drawer);
    }
});

/* 平滑无刷新局部切换（PJAX Zone：Tab / 分页 / GET 筛选） */
let pjaxController = null;
async function swapPjaxZone(zoneName, url, pushHistory) {
    const zone = document.querySelector(`[data-pjax-zone="${zoneName}"]`);
    if (!zone) { window.location.href = url; return; }
    pjaxController?.abort();
    const controller = new AbortController();
    pjaxController = controller;
    zone.classList.add('is-loading');
    try {
        const response = await fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        });
        if (!response.ok) throw new Error('PJAX failed');
        const html = await response.text();
        if (controller.signal.aborted) return;
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const nextZone = doc.querySelector(`[data-pjax-zone="${zoneName}"]`);
        if (!nextZone) { window.location.href = url; return; }
        zone.replaceWith(nextZone);
        if (doc.title) document.title = doc.title;
        if (pushHistory) history.pushState({ pjaxZone: zoneName }, '', url);
        if (typeof syncPrintSelection === 'function') syncPrintSelection();
    } catch (error) {
        if (error.name !== 'AbortError') window.location.href = url;
    } finally {
        if (pjaxController === controller) pjaxController = null;
    }
}
document.addEventListener('click', event => {
    const link = event.target.closest('[data-pjax-zone] a[data-pjax], [data-pjax-zone] .pagination a');
    if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const zone = link.closest('[data-pjax-zone]');
    if (!zone) return;
    event.preventDefault();
    swapPjaxZone(zone.dataset.pjaxZone, link.href, true);
});
document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-pjax-form')) return;
    const zone = form.closest('[data-pjax-zone]');
    if (!zone) return;
    event.preventDefault();
    const targetUrl = new URL(form.action, window.location.href);
    const params = new URLSearchParams(new FormData(form, event.submitter || undefined));
    targetUrl.search = params.toString();
    swapPjaxZone(zone.dataset.pjaxZone, targetUrl.href, true);
});
window.addEventListener('popstate', event => {
    const zoneName = event.state?.pjaxZone || document.querySelector('[data-pjax-zone]')?.dataset.pjaxZone;
    if (zoneName && document.querySelector(`[data-pjax-zone="${zoneName}"]`)) {
        swapPjaxZone(zoneName, window.location.href, false);
    }
});

/* 全局 POST 表单防连点（带超时自解锁，避免弱网中断后永久锁死） */
document.addEventListener('submit', event => {
    if (event.defaultPrevented) return;
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const method = (event.submitter?.getAttribute('formmethod') || form.method || 'get').toLowerCase();
    if (method !== 'post') return;
    if (form.dataset.submitting === 'true') {
        event.preventDefault();
        return;
    }
    form.dataset.submitting = 'true';
    window.setTimeout(() => { delete form.dataset.submitting; }, 15000);
});
window.addEventListener('pageshow', () => {
    for (const form of document.querySelectorAll('form[data-submitting]')) {
        delete form.dataset.submitting;
    }
});

const catalog = document.querySelector('[data-catalog]');
if (catalog) {
    const inputs = [...catalog.querySelectorAll('[data-item]')];
    const cards = [...catalog.querySelectorAll('[data-product]')];
    const picked = catalog.querySelector('[data-picked]');
    const clear = catalog.querySelector('[data-clear]');
    const search = document.querySelector('[data-catalog-search]');
    const categories = [...catalog.querySelectorAll('[data-category]')];
    const collections = [...document.querySelectorAll('[data-collection]')];
    const favoriteError = catalog.querySelector('[data-favorite-error]');
    let collection = catalog.dataset.collectionCurrent;
    let category = '';

    const basketTotal = catalog.querySelector('[data-basket-total]');
    const totalAmountEl = catalog.querySelector('[data-total-amount]');

    function formatYen(cents) {
        const whole = Math.floor(cents / 100).toLocaleString('en-US');
        const frac = String(cents % 100).padStart(2, '0');
        return '¥' + whole + '.' + frac;
    }

    function updateList() {
        const selected = inputs.filter(input => Number(input.value) > 0);
        for (const count of catalog.querySelectorAll('[data-count]')) {
            count.textContent = selected.length + ' 种';
        }
        catalog.querySelector('[data-selection-status]').textContent = '已选 ' + selected.length + ' 种商品';
        clear.disabled = selected.length === 0;
        picked.replaceChildren();
        if (!selected.length) {
            picked.textContent = '请在商品目录填写订购数量。';
            if (basketTotal) basketTotal.hidden = true;
            return;
        }
        let sumCents = 0;
        for (const input of selected) {
            const entry = document.createElement('div');
            entry.className = 'picked-row';
            if (input.dataset.image) {
                const thumbnail = document.createElement('img');
                thumbnail.src = input.dataset.image;
                thumbnail.alt = '';
                entry.append(thumbnail);
            }
            const name = document.createElement('span');
            const qty = document.createElement('strong');
            name.textContent = input.dataset.item;
            qty.textContent = input.value + ' ' + input.dataset.measure;
            if (input.dataset.priceCents !== undefined && input.dataset.priceCents !== '') {
                const hundredths = Math.round(Number(input.value) * 100);
                sumCents += Math.floor((Number(input.dataset.priceCents) * hundredths + 50) / 100);
            }
            const adjust = document.createElement('div');
            adjust.className = 'picked-adjust';
            for (const [value, label] of [[-1, '减少'], [1, '增加']]) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = value < 0 ? '−' : '+';
                button.setAttribute('aria-label', label + '清单中的 ' + input.dataset.item);
                button.dataset.pickedInput = String(inputs.indexOf(input));
                button.dataset.pickedStep = String(value);
                if (value > 0) adjust.append(qty);
                adjust.append(button);
            }
            entry.append(name, adjust);
            picked.append(entry);
        }
        if (basketTotal && totalAmountEl) {
            totalAmountEl.textContent = formatYen(sumCents);
            basketTotal.hidden = false;
        }
    }

    function filterCards() {
        const keyword = (search?.querySelector('[data-search]')?.value || '').trim().toLowerCase();
        let visible = 0;
        const sorted = collection === 'frequent'
            ? [...cards].sort((first, second) => Number(second.dataset.frequency) - Number(first.dataset.frequency))
            : cards;
        const grid = catalog.querySelector('.catalog-grid');
        for (const [index, card] of sorted.entries()) {
            const favorite = card.querySelector('[data-favorite-url]')?.getAttribute('aria-pressed') === 'true';
            const matchesCollection = collection === 'all'
                || (collection === 'frequent' && Number(card.dataset.frequency) > 0)
                || (collection === 'favorites' && favorite);
            card.hidden = !matchesCollection
                || (category !== '' && card.dataset.productCategory !== category)
                || !card.dataset.product.toLowerCase().includes(keyword);
            if (!card.hidden) visible++;
            if (grid && grid.children[index] !== card) grid.insertBefore(card, grid.children[index] || null);
        }
        const empty = catalog.querySelector('[data-empty]');
        if (empty) {
            empty.hidden = cards.length === 0 || visible > 0;
            empty.textContent = keyword || category
                ? '没有找到匹配商品。'
                : ({ frequent: '本单位还没有常购商品。', favorites: '还没有收藏商品。' }[collection] || '暂无可订商品。');
        }
        const visibleCountEl = catalog.querySelector('[data-visible-count]');
        if (visibleCountEl) visibleCountEl.textContent = visible + ' 种可订';
    }

    function chooseCollection(value) {
        collection = value;
        for (const link of collections) {
            if (link.dataset.collection === value) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
        filterCards();
    }

    for (const link of collections) {
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            chooseCollection(link.dataset.collection);
            const currentUrl = new URL(window.location.href);
            if (collection === 'all') currentUrl.searchParams.delete('view');
            else currentUrl.searchParams.set('view', collection);
            history.replaceState(null, '', currentUrl);
        });
    }

    catalog.addEventListener('click', async event => {
        const button = event.target.closest('[data-favorite-url]');
        if (!button) return;
        const desired = button.getAttribute('aria-pressed') !== 'true';
        button.disabled = true;
        favoriteError.hidden = true;
        try {
            const response = await fetch(button.dataset.favoriteUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': catalog.querySelector('[name="_token"]').value,
                },
                body: JSON.stringify({ favorite: desired }),
            });
            if (!response.ok) throw new Error('Favorite could not be saved');
            const { favorite } = await response.json();
            button.setAttribute('aria-pressed', String(favorite));
            button.firstElementChild.textContent = favorite ? '★' : '☆';
            if (collection === 'favorites' && !favorite) {
                catalog.querySelector('.catalog-tabs [aria-current="page"]')?.focus();
            }
            filterCards();
        } catch {
            favoriteError.hidden = false;
        } finally {
            button.disabled = false;
        }
    });

    search.addEventListener('input', filterCards);
    search.addEventListener('submit', event => {
        event.preventDefault();
        const searchInput = search.querySelector('[data-search]');
        const code = searchInput.value.trim();
        if (code !== '') {
            const exact = cards.find(c =>
                (c.dataset.productBarcode && c.dataset.productBarcode.toLowerCase() === code.toLowerCase())
                || (c.dataset.productSku && c.dataset.productSku.toLowerCase() === code.toLowerCase())
            );
            if (exact) {
                if (collection !== 'all') chooseCollection('all');
                if (category !== '') {
                    category = '';
                    for (const option of categories) option.setAttribute('aria-pressed', String(option.dataset.category === ''));
                }
                const qtyInput = exact.querySelector('[data-item]');
                changeQuantity(qtyInput, 1);
                searchInput.select();
                filterCards();
                catalog.querySelector('[data-selection-status]').textContent =
                    `已扫码加购：${qtyInput.dataset.item}（当前 ${qtyInput.value} ${qtyInput.dataset.measure}）`;
                return;
            }
        }
        filterCards();
    });
    for (const button of categories) {
        button.addEventListener('click', () => {
            category = button.dataset.category;
            for (const option of categories) option.setAttribute('aria-pressed', String(option === button));
            filterCards();
        });
    }
    clear.addEventListener('click', () => {
        for (const input of inputs) input.value = '';
        updateList();
    });
    catalog.addEventListener('input', event => {
        if (event.target.matches('[data-item]')) updateList();
    });
    function changeQuantity(input, delta) {
        const next = Math.min(999999.99, Math.max(0, Number((Number(input.value || 0) + delta).toFixed(2))));
        input.value = next > 0 ? String(next) : '';
        updateList();
    }

    picked.addEventListener('click', event => {
        const button = event.target.closest('[data-picked-step]');
        if (!button) return;
        const { pickedInput, pickedStep } = button.dataset;
        const targetInput = inputs[Number(pickedInput)];
        if (!targetInput) return;
        changeQuantity(targetInput, Number(pickedStep));
        const next = picked.querySelector(`[data-picked-input="${pickedInput}"][data-picked-step="${pickedStep}"]`)
            || picked.querySelector('button') || catalog.querySelector('#order-basket');
        next?.focus();
    });

    catalog.addEventListener('click', event => {
        const step = event.target.closest('[data-step]');
        if (!step) return;
        const input = step.parentElement?.querySelector('input');
        if (input) changeQuantity(input, Number(step.dataset.step));
    });
    filterCards();
    updateList();
}

/* 商品图片上传预览、原生 Canvas 裁剪/旋转/压缩 与移除图片 */
const imageEditorModal = document.querySelector('[data-image-editor]');
const imageEditor = (() => {
    if (!imageEditorModal) return null;
    const canvas = imageEditorModal.querySelector('[data-editor-canvas]');
    const ctx = canvas.getContext('2d');
    const zoomInput = imageEditorModal.querySelector('[data-editor-zoom]');
    const zoomLabel = imageEditorModal.querySelector('[data-editor-zoom-label]');
    const ratioButtons = [...imageEditorModal.querySelectorAll('[data-editor-ratio]')];
    const applyButton = imageEditorModal.querySelector('[data-editor-apply]');

    let img = null;
    let activeField = null;
    let ratio = '4:3';
    let rotation = 0;
    let zoom = 1;
    let offsetX = 0;
    let offsetY = 0;
    let dragging = false;
    let dragStartX = 0;
    let dragStartY = 0;
    let dragOriginX = 0;
    let dragOriginY = 0;

    function getDimensions() {
        return ratio === '1:1'
            ? { stageW: 360, stageH: 360, outW: 800, outH: 800 }
            : { stageW: 480, stageH: 360, outW: 800, outH: 600 };
    }

    function computeBaseScale(targetW, targetH) {
        if (!img) return 1;
        const swapped = Math.abs(rotation) % 180 === 90;
        const iw = swapped ? img.naturalHeight : img.naturalWidth;
        const ih = swapped ? img.naturalWidth : img.naturalHeight;
        return Math.max(targetW / iw, targetH / ih);
    }

    function clampOffsets() {
        if (!img) return;
        const { stageW, stageH } = getDimensions();
        const baseScale = computeBaseScale(stageW, stageH);
        const swapped = Math.abs(rotation) % 180 === 90;
        const drawW = (swapped ? img.naturalHeight : img.naturalWidth) * baseScale * zoom;
        const drawH = (swapped ? img.naturalWidth : img.naturalHeight) * baseScale * zoom;
        const maxX = Math.max(0, (drawW - stageW) / 2);
        const maxY = Math.max(0, (drawH - stageH) / 2);
        offsetX = Math.min(maxX, Math.max(-maxX, offsetX));
        offsetY = Math.min(maxY, Math.max(-maxY, offsetY));
    }

    function drawTo(targetCtx, targetW, targetH, ox, oy) {
        targetCtx.save();
        targetCtx.fillStyle = '#ffffff';
        targetCtx.fillRect(0, 0, targetW, targetH);
        if (img) {
            const scale = computeBaseScale(targetW, targetH) * zoom;
            targetCtx.translate(targetW / 2 + ox, targetH / 2 + oy);
            targetCtx.rotate((rotation * Math.PI) / 180);
            targetCtx.scale(scale, scale);
            targetCtx.drawImage(img, -img.naturalWidth / 2, -img.naturalHeight / 2);
        }
        targetCtx.restore();
    }

    function render() {
        const { stageW, stageH } = getDimensions();
        if (canvas.width !== stageW || canvas.height !== stageH) {
            canvas.width = stageW;
            canvas.height = stageH;
        }
        clampOffsets();
        drawTo(ctx, stageW, stageH, offsetX, offsetY);
        // 绘制淡色三分辅助线
        ctx.save();
        ctx.strokeStyle = 'rgba(255,255,255,0.55)';
        ctx.lineWidth = 1;
        for (let i = 1; i <= 2; i++) {
            const x = Math.round((stageW * i) / 3) + 0.5;
            const y = Math.round((stageH * i) / 3) + 0.5;
            ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, stageH); ctx.stroke();
            ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(stageW, y); ctx.stroke();
        }
        ctx.restore();
        zoomInput.value = String(zoom);
        zoomLabel.textContent = Math.round(zoom * 100) + '%';
    }

    function resetTransform() {
        rotation = 0;
        zoom = 1;
        offsetX = 0;
        offsetY = 0;
        render();
    }

    function open(field, src) {
        activeField = field;
        const nextImg = new Image();
        nextImg.onload = () => {
            img = nextImg;
            ratio = '4:3';
            for (const btn of ratioButtons) btn.setAttribute('aria-pressed', String(btn.dataset.editorRatio === ratio));
            resetTransform();
            imageEditorModal.dataset.open = 'true';
            imageEditorModal.removeAttribute('hidden');
            applyButton.focus();
        };
        nextImg.src = src;
    }

    function close() {
        imageEditorModal.dataset.open = 'false';
        imageEditorModal.setAttribute('hidden', 'hidden');
        activeField = null;
        img = null;
    }

    canvas.addEventListener('pointerdown', event => {
        if (!img) return;
        dragging = true;
        dragStartX = event.clientX;
        dragStartY = event.clientY;
        dragOriginX = offsetX;
        dragOriginY = offsetY;
        canvas.setPointerCapture(event.pointerId);
    });
    canvas.addEventListener('pointermove', event => {
        if (!dragging) return;
        const rect = canvas.getBoundingClientRect();
        const scaleX = canvas.width / rect.width;
        const scaleY = canvas.height / rect.height;
        offsetX = dragOriginX + (event.clientX - dragStartX) * scaleX;
        offsetY = dragOriginY + (event.clientY - dragStartY) * scaleY;
        render();
    });
    const endDrag = () => { dragging = false; };
    canvas.addEventListener('pointerup', endDrag);
    canvas.addEventListener('pointercancel', endDrag);
    canvas.addEventListener('wheel', event => {
        if (!img) return;
        event.preventDefault();
        zoom = Math.min(3, Math.max(1, Number((zoom + (event.deltaY < 0 ? 0.1 : -0.1)).toFixed(2))));
        render();
    }, { passive: false });

    zoomInput.addEventListener('input', () => {
        zoom = Number(zoomInput.value);
        render();
    });
    for (const btn of ratioButtons) {
        btn.addEventListener('click', () => {
            ratio = btn.dataset.editorRatio;
            for (const other of ratioButtons) other.setAttribute('aria-pressed', String(other === btn));
            offsetX = 0;
            offsetY = 0;
            render();
        });
    }
    for (const btn of imageEditorModal.querySelectorAll('[data-editor-rotate]')) {
        btn.addEventListener('click', () => {
            rotation = (rotation + Number(btn.dataset.editorRotate) + 360) % 360;
            offsetX = 0;
            offsetY = 0;
            render();
        });
    }
    imageEditorModal.querySelector('[data-editor-reset]').addEventListener('click', resetTransform);
    for (const btn of imageEditorModal.querySelectorAll('[data-editor-close]')) {
        btn.addEventListener('click', close);
    }
    imageEditorModal.addEventListener('click', event => {
        if (event.target === imageEditorModal) close();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && imageEditorModal.dataset.open === 'true') close();
    });

    applyButton.addEventListener('click', () => {
        if (!img || !activeField) return;
        const { stageW, stageH, outW, outH } = getDimensions();
        const outCanvas = document.createElement('canvas');
        outCanvas.width = outW;
        outCanvas.height = outH;
        const outCtx = outCanvas.getContext('2d');
        drawTo(outCtx, outW, outH, offsetX * (outW / stageW), offsetY * (outH / stageH));

        const finalize = (blob, ext) => {
            if (!blob || !activeField) return;
            const file = new File([blob], 'product-image.' + ext, { type: blob.type });
            const dt = new DataTransfer();
            dt.items.add(file);
            activeField.applyEditedFile(dt.files, outW, outH, blob.size);
            close();
        };
        outCanvas.toBlob(blob => {
            if (blob && blob.type === 'image/webp') {
                finalize(blob, 'webp');
            } else {
                outCanvas.toBlob(jpg => finalize(jpg, 'jpg'), 'image/jpeg', 0.86);
            }
        }, 'image/webp', 0.85);
    });

    return { open };
})();

document.querySelectorAll('[data-image-field]').forEach(container => {
    const input = container.querySelector('[data-image-input]');
    const preview = container.querySelector('[data-image-preview]');
    const editBtn = container.querySelector('[data-image-edit]');
    const removeBtn = container.querySelector('[data-image-remove]');
    const removeInput = container.querySelector('[data-image-remove-input]');
    const status = container.querySelector('[data-image-status]');
    const defaultStatus = status.textContent;
    const originalSrc = preview.getAttribute('src') || '';
    let previewUrl = null;

    function setPreview(src, showControls) {
        if (src) {
            preview.src = src;
            preview.hidden = false;
        } else {
            preview.removeAttribute('src');
            preview.hidden = true;
        }
        editBtn.hidden = !showControls;
        removeBtn.hidden = !showControls;
    }

    const fieldApi = {
        applyEditedFile(fileList, width, height, bytes) {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            input.files = fileList;
            previewUrl = URL.createObjectURL(fileList[0]);
            removeInput.value = '0';
            setPreview(previewUrl, true);
            status.textContent = `已裁剪并压缩（${width}×${height} · ${Math.max(1, Math.round(bytes / 1024))} KB），点击「保存商品」后生效。`;
        },
    };

    input.addEventListener('change', () => {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        const file = input.files[0];
        if (!file) {
            previewUrl = null;
            if (removeInput.value === '1') {
                setPreview('', false);
            } else {
                setPreview(originalSrc, Boolean(originalSrc));
                status.textContent = defaultStatus;
            }
            return;
        }
        removeInput.value = '0';
        previewUrl = URL.createObjectURL(file);
        setPreview(previewUrl, true);
        status.textContent = `已选择 ${file.name}（${Math.max(1, Math.round(file.size / 1024))} KB），可点击「裁剪 / 旋转」继续调整。`;
        imageEditor?.open(fieldApi, previewUrl);
    });

    editBtn.addEventListener('click', () => {
        const src = previewUrl || preview.getAttribute('src');
        if (src) imageEditor?.open(fieldApi, src);
    });

    removeBtn.addEventListener('click', () => {
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
        input.value = '';
        removeInput.value = '1';
        setPreview('', false);
        status.textContent = '已标记移除图片，点击「保存商品」后生效。';
    });
});

for (const link of document.querySelectorAll('[data-open-details]')) {
    link.addEventListener('click', () => {
        const target = document.getElementById(link.dataset.openDetails);
        if (target) target.open = true;
    });
}

const trendPicker = document.querySelector('[data-trend-picker]');
if (trendPicker) {
    const chartWrap = document.querySelector('.trend-bars');
    const points = [...document.querySelectorAll('.trend-bars [data-day]')];
    const readout = document.querySelector('[data-trend-readout]');
    const detail = document.querySelector('[data-trend-detail]');
    let tooltip = null;
    if (chartWrap) {
        tooltip = document.createElement('div');
        tooltip.className = 'trend-tooltip';
        tooltip.setAttribute('aria-hidden', 'true');
        chartWrap.append(tooltip);
    }
    function positionTooltip(point, visible) {
        if (!tooltip || !chartWrap || !point) return;
        const wrapRect = chartWrap.getBoundingClientRect();
        const barRect = point.getBoundingClientRect();
        const center = barRect.left - wrapRect.left + barRect.width / 2;
        const clamped = Math.max(66, Math.min(Math.max(66, wrapRect.width - 66), center));
        tooltip.style.left = clamped + 'px';
        tooltip.textContent = '';
        const titleEl = document.createElement('strong');
        titleEl.textContent = point.dataset.day || '';
        const ordRow = document.createElement('div');
        ordRow.className = 'tt-row';
        const ordDot = document.createElement('i');
        ordDot.className = 'tt-dot ordered';
        ordRow.append(ordDot, '订购 ' + (point.dataset.ordered || '¥0.00'));
        const delRow = document.createElement('div');
        delRow.className = 'tt-row';
        const delDot = document.createElement('i');
        delDot.className = 'tt-dot delivered';
        delRow.append(delDot, '实送 ' + (point.dataset.delivered || '¥0.00'));
        tooltip.append(titleEl, ordRow, delRow);
        tooltip.classList.toggle('is-visible', visible);
    }
    function showPoint(index, withTooltip = false) {
        const point = points[index];
        if (!point) return;
        trendPicker.value = index;
        trendPicker.setAttribute('aria-valuetext', point.dataset.day);
        if (readout) readout.textContent = point.dataset.day + ' · 订购 ' + point.dataset.ordered + ' · 实送 ' + point.dataset.delivered;
        if (detail) detail.href = '/admin/summary?day=' + point.dataset.day;
        for (const bar of points) bar.classList.toggle('selected-day', bar === point);
        positionTooltip(point, withTooltip);
    }
    trendPicker.addEventListener('input', () => showPoint(Number(trendPicker.value), true));
    if (chartWrap) {
        chartWrap.addEventListener('pointerleave', () => tooltip?.classList.remove('is-visible'));
    }
    points.forEach((point, index) => {
        point.addEventListener('pointerenter', () => showPoint(index, true));
        point.addEventListener('click', () => showPoint(index, true));
    });
    showPoint(Number(trendPicker.value), false);
}

/* 代客下单：实时汇总已选款数与预计含税金额 + Enter 跳下一行 */
const adminOrderForm = document.querySelector('[data-admin-order-form]');
if (adminOrderForm) {
    const qtyInputs = [...adminOrderForm.querySelectorAll('[data-order-qty]')];
    const countEl = adminOrderForm.querySelector('[data-order-count]');
    const totalEl = adminOrderForm.querySelector('[data-order-total]');
    function recalcAdminOrder() {
        let count = 0;
        let totalCents = 0;
        for (const input of qtyInputs) {
            const qty = Number(input.value || 0);
            if (!Number.isFinite(qty) || qty <= 0) continue;
            count++;
            const priceCents = Number(input.dataset.priceCents || 0);
            totalCents += Math.round(priceCents * qty);
        }
        if (countEl) countEl.textContent = String(count);
        if (totalEl) totalEl.textContent = '¥' + (totalCents / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    qtyInputs.forEach((input, idx) => {
        input.addEventListener('input', recalcAdminOrder);
        input.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const next = qtyInputs[idx + 1];
                if (next) {
                    next.focus();
                    next.select();
                }
            }
        });
    });
    recalcAdminOrder();
}

/* 库存批量盘点：实时差额高亮 + Enter 跳下一行（事件委托，兼容 PJAX 局部刷新） */
function recalcStocktake(form) {
    if (!form) return;
    const inputs = [...form.querySelectorAll('[data-stocktake-input]')];
    const summaryEl = form.querySelector('[data-stocktake-summary]');
    let filled = 0, gain = 0, shortCount = 0;
    for (const input of inputs) {
        const badge = input.parentElement?.querySelector('[data-stocktake-diff]');
        const raw = input.value.trim();
        if (raw === '') {
            if (badge) { badge.hidden = true; badge.textContent = ''; badge.className = 'stocktake-diff'; }
            continue;
        }
        const counted = Math.round(Number(raw) * 100);
        const book = Number(input.dataset.book || 0);
        if (!Number.isFinite(counted) || counted < 0) {
            if (badge) { badge.hidden = true; badge.textContent = ''; badge.className = 'stocktake-diff'; }
            continue;
        }
        filled++;
        const diff = counted - book;
        if (!badge) continue;
        badge.hidden = false;
        if (diff > 0) {
            gain++;
            badge.className = 'stocktake-diff is-gain';
            badge.textContent = '盘盈 +' + (diff / 100).toFixed(2).replace(/\.?0+$/, '');
        } else if (diff < 0) {
            shortCount++;
            badge.className = 'stocktake-diff is-short';
            badge.textContent = '盘亏 ' + (diff / 100).toFixed(2).replace(/\.?0+$/, '');
        } else {
            badge.className = 'stocktake-diff is-even';
            badge.textContent = '账实一致';
        }
    }
    if (summaryEl) {
        summaryEl.textContent = filled > 0
            ? `已填 ${filled} 项：盘盈 ${gain} · 盘亏 ${shortCount}`
            : '留空表示不调整';
    }
}
document.addEventListener('input', event => {
    const input = event.target.closest?.('[data-stocktake-input]');
    if (!input) return;
    recalcStocktake(input.closest('[data-stocktake-form]'));
});
document.addEventListener('keydown', event => {
    if (event.key !== 'Enter') return;
    const input = event.target.closest?.('[data-stocktake-input]');
    if (!input) return;
    const form = input.closest('[data-stocktake-form]');
    if (!form) return;
    event.preventDefault();
    const inputs = [...form.querySelectorAll('[data-stocktake-input]')];
    const next = inputs[inputs.indexOf(input) + 1];
    if (next) {
        next.focus();
        next.select();
    }
});
document.querySelectorAll('[data-stocktake-form]').forEach(recalcStocktake);

const adminModule = document.querySelector('.admin-module');
if (adminModule && !adminModule.querySelector('.supplier-tabs, .settings-shortcuts, [data-pjax-zone]')) {
    const sections = [...adminModule.querySelectorAll(':scope > section')].filter(section => section.querySelector('h2'));
    if (sections.length >= 2) {
        const navigation = document.createElement('nav');
        navigation.className = 'module-sections no-print';
        navigation.setAttribute('aria-label', '本页导航');
        for (const [index, section] of sections.entries()) {
            if (!section.id) section.id = 'section-' + (index + 1);
            const link = document.createElement('a');
            link.href = '#' + section.id;
            link.textContent = section.querySelector('h2').textContent;
            navigation.append(link);
        }
        const heading = adminModule.querySelector('.page-head');
        if (heading) heading.after(navigation);
    }
}

const recentOrders = document.querySelector('#recent [data-recent-content]');if (recentOrders) {
    const message = recentOrders.parentElement.querySelector('[data-recent-message]');
    let pending;
    let lastQuery = location.search;

    async function loadRecent(url, pushHistory) {
        pending?.abort();
        const request = new AbortController();
        pending = request;
        message.hidden = true;
        recentOrders.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {
                headers: { 'X-Dashboard-Fragment': 'recent-orders' },
                signal: request.signal,
            });
            if (!response.ok || response.redirected) throw new Error('Order filter failed');
            const html = await response.text();
            if (request.signal.aborted) return;
            const restoreFocus = recentOrders.contains(document.activeElement);
            recentOrders.innerHTML = html;
            lastQuery = new URL(url, location.origin).search;
            if (pushHistory) history.pushState(null, '', url);
            if (restoreFocus) recentOrders.querySelector('[aria-current="page"]')?.focus({ preventScroll: true });
        } catch (error) {
            if (error.name === 'AbortError') return;
            message.textContent = '近期订单加载失败，请重试。';
            message.hidden = false;
        } finally {
            if (pending === request) {
                pending = null;
                recentOrders.removeAttribute('aria-busy');
            }
        }
    }

    recentOrders.addEventListener('click', event => {
        const tab = event.target.closest('.order-tabs a');
        if (!tab || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loadRecent(tab.href, true);
    });
    window.addEventListener('popstate', () => {
        if (location.search === lastQuery) return;
        loadRecent(location.href, false);
    });
}

/* 商品详情弹层：查看规格、常购次数，并直接写入订购数量 */
const productModal = document.querySelector('[data-product-modal]');
if (productModal) {
    const modalInput = productModal.querySelector('[data-modal-input]');
    const modalQuantity = productModal.querySelector('[data-modal-quantity]');
    const modalImage = productModal.querySelector('[data-modal-image]');
    const modalPlaceholder = productModal.querySelector('[data-modal-placeholder]');
    let activeCard = null;

    function syncModalQuantity() {
        const measure = modalInput.dataset.measure || '';
        modalQuantity.textContent = (modalInput.value || '0') + (measure ? ' ' + measure : '');
    }

    function openProductModal(card) {
        activeCard = card;
        const input = card.querySelector('[data-item]');
        const measure = input.dataset.measure || '';
        const title = input.dataset.item || '';
        productModal.querySelector('[data-modal-title]').textContent = title;
        productModal.querySelector('[data-modal-subtitle]').textContent = (card.dataset.productCategory || '') + ' · ' + (card.dataset.productSpec || '');
        if (input.dataset.image) {
            modalImage.src = input.dataset.image;
            modalImage.hidden = false;
            modalPlaceholder.hidden = true;
        } else {
            modalImage.removeAttribute('src');
            modalImage.hidden = true;
            modalPlaceholder.textContent = title.slice(0, 1) || '商';
            modalPlaceholder.hidden = false;
        }
        productModal.querySelector('[data-modal-measure]').textContent = measure || '—';
        productModal.querySelector('[data-modal-category]').textContent = card.dataset.productCategory || '—';
        const skuEl = productModal.querySelector('[data-modal-sku]');
        if (skuEl) skuEl.textContent = card.dataset.productSku || '—';
        const freqEl = productModal.querySelector('[data-modal-frequency]');
        if (freqEl) freqEl.textContent = (Number(card.dataset.frequency) || 0) + ' 次';
        modalInput.value = input.value || '0';
        modalInput.dataset.measure = measure;
        syncModalQuantity();
        productModal.dataset.open = 'true';
        productModal.removeAttribute('hidden');
        modalInput.focus();
    }

    function closeProductModal() {
        productModal.dataset.open = 'false';
        productModal.setAttribute('hidden', 'hidden');
        activeCard = null;
    }

    for (const trigger of document.querySelectorAll('[data-product-detail]')) {
        trigger.addEventListener('click', event => {
            if (event.target.closest('[data-favorite-url]')) return;
            event.preventDefault();
            event.stopPropagation();
            openProductModal(trigger.closest('.produce'));
        });
    }
    modalInput.addEventListener('input', syncModalQuantity);
    productModal.querySelector('[data-product-modal-close]').addEventListener('click', closeProductModal);
    productModal.addEventListener('click', event => {
        if (event.target === productModal) closeProductModal();
        const step = event.target.closest('[data-step]');
        if (!step) return;
        const next = Number(modalInput.value || 0) + Number(step.dataset.step);
        modalInput.value = String(Math.min(999999.99, Math.max(0, Number(next.toFixed(2)))));
        syncModalQuantity();
    });
    productModal.querySelector('[data-product-modal-add]').addEventListener('click', () => {
        if (!activeCard) return;
        const target = activeCard.querySelector('[data-item]');
        const num = Number(modalInput.value || 0);
        target.value = num > 0 ? String(num) : '';
        target.dispatchEvent(new Event('input', { bubbles: true }));
        closeProductModal();
        target.focus();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && productModal.dataset.open === 'true') closeProductModal();
    });
}

/* 配送列表：全选本页可打印送货单 + 空选拦截（事件委托，兼容 PJAX 局部刷新） */
function syncPrintSelection() {
    const printForm = document.getElementById('delivery-print-selection');
    if (!printForm) return;
    const selectAll = document.querySelector('[data-select-all-print]');
    const boxes = [...document.querySelectorAll('input[type="checkbox"][form="delivery-print-selection"]')];
    const printBtn = printForm.querySelector('[data-print-submit]');
    if (selectAll) selectAll.disabled = boxes.length === 0;
    const checkedCount = boxes.filter(b => b.checked).length;
    if (printBtn) {
        printBtn.textContent = checkedCount > 0 ? `批量打印所选送货单（${checkedCount}）` : '批量打印所选送货单';
    }
    if (selectAll && boxes.length > 0) {
        selectAll.checked = checkedCount === boxes.length;
        selectAll.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
    }
}
document.addEventListener('change', event => {
    const target = event.target;
    if (target.matches('[data-select-all-print]')) {
        for (const box of document.querySelectorAll('input[type="checkbox"][form="delivery-print-selection"]')) {
            box.checked = target.checked;
        }
        syncPrintSelection();
    } else if (target.matches('input[type="checkbox"][form="delivery-print-selection"]')) {
        syncPrintSelection();
    }
});
document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.id !== 'delivery-print-selection') return;
    const boxes = [...document.querySelectorAll('input[type="checkbox"][form="delivery-print-selection"]')];
    if (!boxes.some(b => b.checked)) {
        event.preventDefault();
        delete form.dataset.submitting;
        showToast('请先勾选至少一张需要操作的订单。');
        return;
    }
    const submitter = event.submitter;
    const method = (submitter?.getAttribute('formmethod') || form.method || 'get').toLowerCase();
    const csrfInput = form.querySelector('input[name="_token"]');
    const driverSelect = form.querySelector('select[name="driver_id"]');
    if (csrfInput) csrfInput.disabled = method === 'get';
    if (driverSelect) driverSelect.disabled = method === 'get';
    setTimeout(() => {
        if (csrfInput) csrfInput.disabled = false;
        if (driverSelect) driverSelect.disabled = false;
    }, 0);
});
syncPrintSelection();

/* 订单详情：实送数量小于订购数量时联动少送处理必填与高亮 */
for (const actualInput of document.querySelectorAll('[data-actual-input]')) {
    const shortageSelect = document.querySelector(`[data-shortage-select="${actualInput.dataset.actualInput}"]`);
    if (!shortageSelect) continue;
    const emptyOption = shortageSelect.querySelector('option[value=""]');

    function syncShortage() {
        const reqRaw = Number(actualInput.dataset.requested || 0);
        const req = Number.isFinite(reqRaw) ? Math.round(reqRaw * 100) : 0;
        const rawVal = actualInput.value.trim();
        const actRaw = rawVal === '' ? reqRaw : Number(rawVal);
        const isShort = Number.isFinite(actRaw) && Math.round(actRaw * 100) < req;
        shortageSelect.required = isShort;
        if (emptyOption) emptyOption.disabled = isShort;
        if (!isShort) {
            shortageSelect.value = '';
            shortageSelect.classList.remove('needs-choice');
        } else {
            shortageSelect.classList.toggle('needs-choice', shortageSelect.value === '');
        }
    }

    actualInput.addEventListener('input', syncShortage);
    shortageSelect.addEventListener('change', () => {
        if (shortageSelect.required) {
            shortageSelect.classList.toggle('needs-choice', shortageSelect.value === '');
        }
    });
    syncShortage();
}

/* 全站新版本静默检测：发现服务器发版后弹出「立即刷新」卡片（支持发版前本地预览） */
(() => {
    const initialBuild = document.body.dataset.appBuild;
    let lastCheckedAt = Date.now();
    let dismissedBuild = '';
    let activePrompt = null;

    function showUpdatePrompt(info, isPreview = false) {
        if (!isPreview && (activePrompt || dismissedBuild === info.build)) return;
        if (isPreview && activePrompt) {
            activePrompt.remove();
            activePrompt = null;
        }
        const card = document.createElement('div');
        card.className = 'update-prompt no-print';
        card.setAttribute('role', 'status');
        card.setAttribute('aria-live', 'polite');

        const title = document.createElement('strong');
        title.textContent = (isPreview ? '【预览】' : '') + `发现系统新版本 V${info.notice_version || info.version}`;
        const desc = document.createElement('p');
        desc.textContent = info.notes ? info.notes : '服务器已完成更新，刷新页面即可使用最新功能与界面。';

        const actions = document.createElement('div');
        actions.className = 'update-prompt-actions';

        const laterBtn = document.createElement('button');
        laterBtn.type = 'button';
        laterBtn.className = 'button';
        laterBtn.textContent = isPreview ? '关闭预览' : '稍后提醒';
        laterBtn.addEventListener('click', () => {
            if (!isPreview) dismissedBuild = info.build;
            card.remove();
            activePrompt = null;
        });

        const refreshBtn = document.createElement('button');
        refreshBtn.type = 'button';
        refreshBtn.className = 'primary';
        refreshBtn.textContent = '立即刷新';
        refreshBtn.addEventListener('click', () => {
            if (isPreview) {
                card.remove();
                activePrompt = null;
                showToast('预览完成：实际推送后用户点击此按钮将立即刷新页面');
                return;
            }
            refreshBtn.disabled = true;
            refreshBtn.textContent = '正在刷新…';
            window.location.reload();
        });

        actions.append(laterBtn, refreshBtn);
        card.append(title, desc, actions);
        document.body.append(card);
        activePrompt = card;
    }

    document.addEventListener('click', event => {
        const previewBtn = event.target.closest('[data-preview-update]');
        if (!previewBtn) return;
        const drawer = previewBtn.closest('.ui-drawer');
        const form = previewBtn.closest('form');
        const ver = form?.querySelector('input[name="version"]')?.value.trim() || document.body.dataset.appVersion || '1.4.3';
        const notes = form?.querySelector('textarea[name="notes"]')?.value.trim() || '';
        if (drawer) closeDrawer(drawer);
        showUpdatePrompt({ version: ver, notice_version: ver, notes, build: '__preview__' }, true);
    });

    if (!initialBuild) return;

    async function checkAppVersion() {
        lastCheckedAt = Date.now();
        try {
            const res = await fetch('/app-version?_=' + lastCheckedAt, {
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) return;
            const info = await res.json();
            if (info && info.build && info.build !== initialBuild) {
                showUpdatePrompt(info);
            }
        } catch {}
    }

    window.setInterval(checkAppVersion, 60000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && Date.now() - lastCheckedAt > 30000) {
            checkAppVersion();
        }
    });
})();
