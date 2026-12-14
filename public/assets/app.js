document.querySelectorAll('[data-print]').forEach(button =>
    button.addEventListener('click', () => window.print()));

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

document.querySelectorAll('[data-confirm]').forEach(form =>
    form.addEventListener('submit', event => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    }));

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
        const keyword = search.querySelector('[data-search]').value.trim().toLowerCase();
        let visible = 0;
        const sorted = collection === 'frequent'
            ? [...cards].sort((first, second) => Number(second.dataset.frequency) - Number(first.dataset.frequency))
            : cards;
        const grid = catalog.querySelector('.catalog-grid');
        for (const [index, card] of sorted.entries()) {
            const favorite = card.querySelector('[data-favorite-url]').getAttribute('aria-pressed') === 'true';
            const matchesCollection = collection === 'all'
                || (collection === 'frequent' && Number(card.dataset.frequency) > 0)
                || (collection === 'favorites' && favorite);
            card.hidden = !matchesCollection
                || (category !== '' && card.dataset.productCategory !== category)
                || !card.dataset.product.toLowerCase().includes(keyword);
            if (!card.hidden) visible++;
            if (grid.children[index] !== card) grid.insertBefore(card, grid.children[index] || null);
        }
        const empty = catalog.querySelector('[data-empty]');
        empty.hidden = cards.length === 0 || visible > 0;
        empty.textContent = keyword || category
            ? '没有找到匹配商品。'
            : ({ frequent: '本单位还没有常购商品。', favorites: '还没有收藏商品。' }[collection] || '暂无可订商品。');
        catalog.querySelector('[data-visible-count]').textContent = visible + ' 种可订';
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
                catalog.querySelector('.catalog-tabs [aria-current="page"]').focus();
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
                const qtyInput = exact.querySelector('[data-item]');
                changeQuantity(qtyInput, 1);
                searchInput.select();
                filterCards();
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
        const next = Number(input.value || 0) + delta;
        input.value = Number(Math.min(999999.99, Math.max(0, next)).toFixed(2));
        updateList();
    }

    picked.addEventListener('click', event => {
        const button = event.target.closest('[data-picked-step]');
        if (!button) return;
        const { pickedInput, pickedStep } = button.dataset;
        changeQuantity(inputs[Number(pickedInput)], Number(pickedStep));
        const next = picked.querySelector(`[data-picked-input="${pickedInput}"][data-picked-step="${pickedStep}"]`)
            || picked.querySelector('button') || catalog.querySelector('#order-basket');
        next.focus();
    });

    catalog.addEventListener('click', event => {
        const step = event.target.closest('[data-step]');
        if (!step) return;
        const input = step.parentElement.querySelector('input');
        changeQuantity(input, Number(step.dataset.step));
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
        document.getElementById(link.dataset.openDetails).open = true;
    });
}

const trendPicker = document.querySelector('[data-trend-picker]');
if (trendPicker) {
    const points = [...document.querySelectorAll('.trend-bars [data-day]')];
    const readout = document.querySelector('[data-trend-readout]');
    const detail = document.querySelector('[data-trend-detail]');
    function showPoint(index) {
        const point = points[index];
        trendPicker.value = index;
        trendPicker.setAttribute('aria-valuetext', point.dataset.day);
        readout.textContent = point.dataset.day + ' · 订购 ' + point.dataset.ordered + ' · 实送 ' + point.dataset.delivered;
        detail.href = '/admin/summary?day=' + point.dataset.day;
        for (const bar of points) bar.classList.toggle('selected-day', bar === point);
    }
    trendPicker.addEventListener('input', () => showPoint(Number(trendPicker.value)));
    points.forEach((point, index) => {
        point.addEventListener('pointerenter', () => showPoint(index));
        point.addEventListener('click', () => showPoint(index));
    });
    showPoint(Number(trendPicker.value));
}

const adminModule = document.querySelector('.admin-module');
if (adminModule) {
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
    window.addEventListener('popstate', () => loadRecent(location.href, false));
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
        target.value = modalInput.value;
        target.dispatchEvent(new Event('input', { bubbles: true }));
        closeProductModal();
        target.focus();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && productModal.dataset.open === 'true') closeProductModal();
    });
}
