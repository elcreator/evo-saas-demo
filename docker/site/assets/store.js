// Frame & Light store: talks to sCommerce's JSON routes (/scommerce/*), no framework. Loaded only by the
// store pages, which are uncached and carry the session's CSRF token.
(() => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const toastEl = document.querySelector('[data-toast]');

    const toast = (text) => {
        if (!toastEl) return;
        toastEl.textContent = text;
        toastEl.hidden = false;
    };

    const post = async (url, data) => {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(data),
        });
        let body = {};
        try { body = await response.json(); } catch (e) { body = { success: false, message: `HTTP ${response.status}` }; }
        return { status: response.status, body };
    };

    const updateCount = (miniCart) => {
        const count = (miniCart?.items || []).reduce((n, item) => n + Number(item.quantity || 0), 0);
        document.querySelectorAll('[data-cart-count]').forEach((el) => { el.textContent = String(count); });
    };

    // Nested form names (user[first_name]) into an object, as sCommerce's validation expects.
    const formObject = (form) => {
        const out = {};
        for (const [name, value] of new FormData(form).entries()) {
            const keys = name.replace(/\]/g, '').split('[');
            let node = out;
            keys.forEach((key, i) => {
                if (i === keys.length - 1) node[key] = value;
                else node = node[key] = node[key] || {};
            });
        }
        return out;
    };

    const firstMessage = (body) => {
        if (body.messages) return Object.values(body.messages).flat().join(' ');
        return body.message || 'Something went wrong.';
    };

    // Product page: add to cart.
    document.querySelectorAll('[data-add]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(form).entries());
            const { body } = await post('/scommerce/add-to-cart', { ...data, trigger: 'buy' });
            if (body.success) updateCount(body.miniCart);
            toast(body.success ? 'Added to your cart.' : firstMessage(body));
        });
    });

    // Cart page: quantity and removal reload the page so totals come from the server.
    document.querySelectorAll('[data-qty]').forEach((input) => {
        input.addEventListener('change', async () => {
            await post('/scommerce/add-to-cart', { productId: input.dataset.productId, optionId: 0, quantity: input.value, trigger: 'quantity' });
            location.reload();
        });
    });
    document.querySelectorAll('[data-remove]').forEach((button) => {
        button.addEventListener('click', async () => {
            await post('/scommerce/remove-from-cart', { productId: button.dataset.remove });
            location.reload();
        });
    });

    // Checkout: store the form in the checkout session, then place the order. The order is saved
    // before the payment starts, so a refused payment still lands on the thank-you page with it.
    const checkout = document.querySelector('[data-checkout]');
    if (checkout) {
        const error = checkout.querySelector('[data-error]');
        checkout.addEventListener('submit', async (event) => {
            event.preventDefault();
            error.hidden = true;
            const button = checkout.querySelector('button[type="submit"]');
            button.disabled = true;
            try {
                const saved = await post('/scommerce/set-order-data', formObject(checkout));
                if (!saved.body.success) throw new Error(firstMessage(saved.body));
                const placed = await post('/scommerce/process-order', {});
                if (placed.body.redirectTo) { location.href = placed.body.redirectTo; return; }
                if (placed.body.order) { location.href = checkout.dataset.thanks; return; }
                throw new Error(firstMessage(placed.body));
            } catch (e) {
                error.textContent = e.message;
                error.hidden = false;
                button.disabled = false;
            }
        });
    }

    // A payment on its way (thank-you and pay pages): look again shortly; the server stops asking once it settles.
    const refresh = document.querySelector('[data-refresh]');
    if (refresh) setTimeout(() => location.reload(), Number(refresh.dataset.refresh || 3) * 1000);

    // Pay page: pay what is still due (sCommerce computes the amount).
    const pay = document.querySelector('[data-pay]');
    if (pay) {
        const error = document.querySelector('[data-error]');
        pay.querySelectorAll('[data-pay-method]').forEach((button) => {
            button.addEventListener('click', async () => {
                error.hidden = true;
                const { body } = await post(`/scommerce/pay-order/${encodeURIComponent(button.dataset.payMethod)}`, { order: pay.dataset.order });
                if (body.redirectTo) { location.href = body.redirectTo; return; }
                if (body.success) { location.href = pay.dataset.thanks; return; }
                error.textContent = firstMessage(body) + (body.error_code ? ` (${body.error_code})` : '');
                error.hidden = false;
            });
        });
    }
})();
