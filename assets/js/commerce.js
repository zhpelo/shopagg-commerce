(function () {
    'use strict';

    const root = document.querySelector('[data-sc-mini-cart]');
    const fab = root ? root.querySelector('[data-sc-open-drawer]') : null;
    const drawer = root ? root.querySelector('[data-sc-drawer]') : null;
    const backdrop = root ? root.querySelector('.sc-drawer-backdrop') : null;

    function openDrawer() {
        if (!drawer || !backdrop) return;
        drawer.hidden = false;
        backdrop.hidden = false;
        document.body.style.overflow = 'hidden';
    }

    function closeDrawer() {
        if (!drawer || !backdrop) return;
        drawer.hidden = true;
        backdrop.hidden = true;
        document.body.style.overflow = '';
    }

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function renderCart(cart) {
        if (!root || !cart) return;
        const count = Number(cart.count || 0);
        document.querySelectorAll('[data-sc-cart-count]').forEach(function (el) {
            el.textContent = String(count);
        });
        if (fab) {
            fab.classList.toggle('is-empty', count <= 0);
        }
        const subtotalEl = root.querySelector('[data-sc-drawer-subtotal]');
        if (subtotalEl) subtotalEl.textContent = cart.subtotal_formatted || '$0.00';

        const listEl = root.querySelector('[data-sc-drawer-items]');
        if (listEl) {
            if (!cart.items || cart.items.length === 0) {
                listEl.innerHTML = '<p class="sc-empty">Your cart is empty.</p>';
            } else {
                listEl.innerHTML = cart.items.map(function (item) {
                    const sku = item.sku_name ? '<div class="sc-drawer-item__sku">' + escapeHtml(item.sku_name) + '</div>' : '';
                    return '<div class="sc-drawer-item" data-line-id="' + escapeHtml(item.line_id) + '">' +
                        '<div class="sc-drawer-item__info">' +
                            '<div class="sc-drawer-item__title">' + escapeHtml(item.title) + '</div>' +
                            sku +
                            '<div class="sc-drawer-item__price">' + escapeHtml(item.unit_price_formatted) + ' &times; ' + item.quantity + '</div>' +
                        '</div>' +
                        '<button type="button" class="sc-link-danger" data-sc-remove-line="' + escapeHtml(item.line_id) + '">Remove</button>' +
                    '</div>';
                }).join('');
            }
        }

        document.dispatchEvent(new CustomEvent('sc:cart-updated', {
            detail: { count: count, subtotalFormatted: cart.subtotal_formatted || '$0.00' }
        }));
    }

    if (root) {
        if (fab) {
            const initCount = parseInt((fab.querySelector('[data-sc-cart-count]') || {}).textContent || '0', 10);
            fab.classList.toggle('is-empty', initCount <= 0);
        }
        root.addEventListener('click', function (e) {
            if (e.target.closest('[data-sc-open-drawer]')) {
                openDrawer();
                return;
            }
            if (e.target.closest('[data-sc-close-drawer]')) {
                closeDrawer();
                return;
            }
            const removeBtn = e.target.closest('[data-sc-remove-line]');
            if (removeBtn) {
                const lineId = removeBtn.getAttribute('data-sc-remove-line');
                fetch(root.dataset.apiRemove, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': root.dataset.csrf || ''
                    },
                    body: JSON.stringify({ line_id: lineId })
                }).then(function (r) { return r.json(); }).then(function (data) {
                    if (data && data.ok) renderCart(data.cart);
                });
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && drawer && !drawer.hidden) {
                closeDrawer();
            }
        });
        document.addEventListener('sc:open-cart', openDrawer);
    }

    document.querySelectorAll('[data-sc-buy-box]').forEach(function (box) {
        const priceEl = box.querySelector('[data-sc-price]');
        const stockPill = box.querySelector('[data-sc-stock]');
        const stockTextEl = box.querySelector('[data-sc-stock-text]');
        const selectedSkuEl = box.querySelector('[data-sc-selected-sku]');
        const feedbackEl = box.querySelector('[data-sc-feedback]');
        const form = box.querySelector('[data-sc-add-form]');
        const qtyInput = box.querySelector('[data-sc-qty-input]');
        const addBtn = box.querySelector('[data-sc-add-btn]');
        const buyNowBtn = box.querySelector('[data-sc-buy-now-btn]');
        const buyNowInput = box.querySelector('[data-sc-buy-now-input]');

        function showFeedback(msg, isError) {
            if (!feedbackEl) return;
            feedbackEl.hidden = !msg;
            feedbackEl.classList.toggle('is-error', Boolean(isError));
            feedbackEl.textContent = msg || '';
        }

        function syncStepperBounds() {
            if (!qtyInput) return;
            const min = Math.max(1, parseInt(qtyInput.min || '1', 10));
            const max = qtyInput.max ? parseInt(qtyInput.max, 10) : 0;
            let val = parseInt(qtyInput.value || String(min), 10);
            if (isNaN(val) || val < min) val = min;
            if (max > 0 && val > max) val = max;
            qtyInput.value = String(val);

            const minusBtn = box.querySelector('[data-sc-step="-1"]');
            const plusBtn = box.querySelector('[data-sc-step="1"]');
            if (minusBtn) minusBtn.disabled = val <= min;
            if (plusBtn) plusBtn.disabled = max > 0 && val >= max;
        }

        box.querySelectorAll('[data-sc-step]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!qtyInput) return;
                const delta = parseInt(btn.getAttribute('data-sc-step') || '0', 10);
                qtyInput.value = String((parseInt(qtyInput.value || '1', 10) || 1) + delta);
                syncStepperBounds();
            });
        });
        if (qtyInput) {
            qtyInput.addEventListener('change', syncStepperBounds);
            syncStepperBounds();
        }

        box.querySelectorAll('input[name="sku_id"][type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                box.querySelectorAll('.sc-sku-chip').forEach(function (lbl) {
                    lbl.classList.toggle('is-selected', lbl.contains(radio) && radio.checked);
                });
                if (priceEl && radio.dataset.price) priceEl.textContent = radio.dataset.price;
                if (selectedSkuEl && radio.dataset.skuName) selectedSkuEl.textContent = radio.dataset.skuName;

                const rawStock = radio.dataset.stock;
                const stockNum = rawStock === '' || rawStock === undefined ? null : parseInt(rawStock, 10);
                const isOut = stockNum !== null && stockNum <= 0;
                const isLow = stockNum !== null && stockNum > 0 && stockNum <= 10;

                if (stockPill && stockTextEl) {
                    stockPill.classList.toggle('is-out', isOut);
                    stockPill.classList.toggle('is-low', isLow);
                    stockPill.classList.toggle('is-in', !isOut && !isLow);
                    stockTextEl.textContent = isOut ? 'Out of Stock' : (isLow ? ('Only ' + stockNum + ' left') : 'In Stock');
                }
                if (addBtn) addBtn.disabled = isOut;
                if (buyNowBtn) buyNowBtn.disabled = isOut;

                document.dispatchEvent(new CustomEvent('sc:sku-change', {
                    detail: {
                        skuId: parseInt(radio.value, 10),
                        skuName: radio.dataset.skuName || '',
                        priceFormatted: radio.dataset.price || '',
                        stock: stockNum,
                        minQty: parseInt(radio.dataset.minQty || '1', 10)
                    }
                }));
            });
        });

        function triggerAddToCart() {
            if (!form || !root || !addBtn || addBtn.disabled) return;
            syncStepperBounds();
            const labelEl = addBtn.querySelector('[data-sc-btn-label]');
            const origText = labelEl ? labelEl.textContent : 'Add to Cart';
            addBtn.disabled = true;
            if (labelEl) labelEl.textContent = 'Adding...';
            showFeedback('', false);

            const fd = new FormData(form);
            fetch(root.dataset.apiAdd, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': box.dataset.csrf || ''
                },
                body: JSON.stringify({
                    product_id: parseInt(fd.get('product_id'), 10),
                    sku_id: parseInt(fd.get('sku_id') || '0', 10),
                    quantity: parseInt(fd.get('quantity') || '1', 10)
                })
            }).then(function (r) { return r.json(); }).then(function (data) {
                if (data && data.ok) {
                    renderCart(data.cart);
                    showFeedback('Added to cart.', false);
                    openDrawer();
                } else {
                    showFeedback((data && data.error) ? data.error : 'Unable to add item.', true);
                }
            }).catch(function () {
                showFeedback('Network error. Please try again.', true);
            }).finally(function () {
                addBtn.disabled = false;
                if (labelEl) labelEl.textContent = origText;
            });
        }

        if (addBtn) {
            addBtn.addEventListener('click', triggerAddToCart);
        }
        if (buyNowBtn && buyNowInput && form) {
            buyNowBtn.addEventListener('click', function () {
                buyNowInput.value = '1';
            });
        }

        document.addEventListener('sc:trigger-action', function (e) {
            const action = e.detail && e.detail.action;
            if (action === 'add_to_cart') {
                triggerAddToCart();
            } else if (action === 'buy_now' && buyNowBtn && !buyNowBtn.disabled) {
                buyNowBtn.click();
            }
        });
    });
})();
