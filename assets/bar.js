(function () {
    'use strict';

    const buttonFonts = {
        system: 'system-ui, sans-serif',
        arial: 'Arial, sans-serif',
        georgia: 'Georgia, serif',
        mono: 'monospace',
    };

    function subscribedHere() {
        try {
            const marker = JSON.parse(localStorage.getItem('tickloom.subscriber'));
            return marker?.v === 1 && Array.isArray(marker.forms) && marker.forms.some(id => Number.isSafeInteger(id) && id > 0);
        } catch { return false; }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, { once: true });
    } else {
        initialize();
    }

    function styleButton(button, style, cta = false) {
        if (!style) return;
        const isColor = value => typeof value === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(value);
        if (isColor(style.color)) button.style.color = style.color;
        if (isColor(style.background)) button.style.backgroundColor = style.background;
        if (typeof style.font === 'string' && Object.prototype.hasOwnProperty.call(buttonFonts, style.font)) {
            button.style.fontFamily = buttonFonts[style.font];
        }
        if (typeof style.size === 'string' && /^(12|14|16|18|20|24|28|32)$/.test(style.size)) {
            button.style.fontSize = style.size + 'px';
        }
        if (typeof style.weight === 'string' && /^[4-9]00$/.test(style.weight)) {
            button.style.fontWeight = style.weight;
        }
        if (!cta) return;
        if (typeof style.border_width === 'string' && /^[0-8]$/.test(style.border_width)) {
            button.style.borderStyle = 'solid';
            button.style.borderWidth = style.border_width + 'px';
            if (isColor(style.border_color)) button.style.borderColor = style.border_color;
        }
        for (const [value, property, maximum] of [
            [style.padding_block, 'padding-block', 24],
            [style.padding_inline, 'padding-inline', 48],
            [style.radius, 'border-radius', 48],
        ]) {
            if (typeof value === 'string' && /^(?:0|[1-9][0-9]?)$/.test(value) && Number(value) <= maximum) {
                button.style.setProperty(property, value + 'px');
            }
        }
    }

    function initialize() {
        const slot = document.getElementById('tickloom-pb-slot');
        if (!slot) return;
        document.body.append(slot);

        const closedHere = new Map();
        const measured = new Set();
        const armMemory = new Map();
        let requestedArm = null;
        let visibilityObserver = null;
        let formObserver = null;

        function armFor(id, given) {
            const key = 'tickloom-pb-ab:' + slot.dataset.site + ':' + id;
            if (armMemory.has(id)) return armMemory.get(id);
            let arm;
            try { arm = sessionStorage.getItem(key); } catch {}
            if (arm !== 'a' && arm !== 'b') {
                arm = given;
                try { sessionStorage.setItem(key, arm); } catch {}
            }
            armMemory.set(id, arm);
            return arm;
        }

        function record(winner, event) {
            if (slot.dataset.datalayer === '1' && !slot.dataset.preview && Number.isSafeInteger(winner.id)) {
                const layer = window.dataLayer;
                if (layer === undefined || Array.isArray(layer)) {
                    window.dataLayer = layer || [];
                    window.dataLayer.push({ event: 'tickloom_bar_' + event,
                        tickloom_plugin: 'bars', tickloom_id: winner.id,
                        tickloom_variant: winner.statistics?.variant || 'a' });
                }
            }
            if (event === 'close') return;
            const updated = decision?.winner;
            const stats = updated?.id === winner.id ? updated.statistics : null;
            const url = slot.dataset.measure ? sameSite(slot.dataset.measure) : null;
            if (!url || !stats || document.hidden || !/^[ab]$/.test(stats.variant)
                || !/^[0-9]{1,10}\.[0-9a-f]{64}$/.test(stats.token)) return;
            fetch(url, { method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                redirect: 'error', keepalive: true, headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: winner.id, event, variant: stats.variant, token: stats.token }) }).catch(() => {});
        }

        function inlineTarget(winner) {
            if (winner.position === 'header') return document.querySelector('[data-tickloom-pb-header]') || document.body;
            if (winner.position === 'block') return document.querySelector('[data-tickloom-pb-inline="' + winner.id + '"]');
            return null;
        }

        const dismissalPrefix = 'tickloom-pb:' + slot.dataset.site + ':';
        const atLeastTablet = matchMedia('(min-width: 768px)');
        const desktop = matchMedia('(min-width: 1024px)');
        let decision = null;
        let shown = '';
        let inFlight = null;
        let nextTimer;
        let expiryTimer;
        let dismissalTimer;
        let checkedExpiredDismissals = false;
        let failures = 0;
        let suspended = false;
        let visitContext = null;
        let referrerContext = null;
        let cartProgress = null, cartRequest = null, cartNeedsRetry = false;
        let farthestScroll = Math.max(0, window.scrollY);
        const revealed = new Set();

        function visitAudience() {
            const key = 'tickloom-pb-audience:' + slot.dataset.site;
            try {
                const current = sessionStorage.getItem(key);
                if (current === 'new' || current === 'returning') return current;
                const audience = localStorage.getItem(key) === '1' ? 'returning' : 'new';
                localStorage.setItem(key, '1');
                sessionStorage.setItem(key, audience);
                return audience;
            } catch {
                return '';
            }
        }

        function referrerDomain() {
            try {
                const referrer = new URL(document.referrer);
                if (referrer.protocol === 'https:' || referrer.protocol === 'http:') {
                    return referrer.hostname.length <= 253 ? referrer.hostname : '';
                }
            } catch {
                // Referrers can be empty or unavailable under the source site's policy.
            }
            return '';
        }

        function removeBar(restoreFocus = true) {
            cartProgress = null;
            cartRequest?.abort();
            cartRequest = null;
            cartNeedsRetry = false;
            visibilityObserver?.disconnect();
            visibilityObserver = null;
            formObserver?.disconnect();
            formObserver = null;
            const hadFocus = slot.contains(document.activeElement);
            for (const bar of slot.children) {
                if (bar.hidePopover && bar.matches(':popover-open')) bar.hidePopover();
            }
            slot.hidden = true;
            slot.replaceChildren();
            shown = '';
            if (restoreFocus && hadFocus) {
                const body = document.body;
                const previous = body.getAttribute('tabindex');
                body.tabIndex = -1;
                body.focus({ preventScroll: true });
                if (previous === null) body.removeAttribute('tabindex');
                else body.setAttribute('tabindex', previous);
            }
        }

        function positionBar() {
            if (slot.hidden) return;
            const toolbar = document.getElementById('wpadminbar');
            const top = toolbar && toolbar.getClientRects().length
                ? Math.max(0, toolbar.getBoundingClientRect().bottom) : 0;
            const viewport = window.visualViewport;
            const bottom = viewport && viewport.scale === 1
                ? Math.max(0, innerHeight - viewport.height - viewport.offsetTop) : 0;
            slot.style.setProperty('--tickloom-pb-top', top + 'px');
            slot.style.setProperty('--tickloom-pb-bottom', bottom + 'px');
        }

        function key(winner) {
            return dismissalPrefix + winner.id + ':' + winner.displayRevision;
        }

        function storedDismissal(id, now) {
            const value = localStorage.getItem(id);
            const until = Number(value);
            if (Number.isFinite(until) && until > now) return until;
            if (value !== null && localStorage.getItem(id) === value) localStorage.removeItem(id);
            return 0;
        }

        function clearExpiredDismissals() {
            try {
                const now = Date.now();
                for (let index = localStorage.length - 1; index >= 0; index--) {
                    const id = localStorage.key(index);
                    if (id?.startsWith(dismissalPrefix)) storedDismissal(id, now);
                }
            } catch { /* Storage can be unavailable. */ }
        }

        function dismissedUntil(winner, now) {
            const id = key(winner);
            const until = closedHere.get(id) ?? 0;
            if (until <= now) closedHere.delete(id);
            if (winner.dismissOnPageOnly === true || winner.hideClose === true) return until;
            if (!checkedExpiredDismissals) {
                checkedExpiredDismissals = true;
                clearExpiredDismissals();
            }
            if (!winner.dismissHours && until === Infinity) return until;
            try {
                if (winner.dismissHours) return Math.max(until, storedDismissal(id, now));
                if (sessionStorage.getItem(id) === '1') return Infinity;
            } catch { /* Keep the in-page dismissal if storage is unavailable. */ }
            return until;
        }

        function validWinner(winner) {
            return winner === null || (winner && Number.isSafeInteger(winner.id) && winner.id > 0
                && Number.isSafeInteger(winner.displayRevision) && winner.displayRevision > 0
                && ['top', 'bottom', 'header', 'block'].includes(winner.position)
                && ['midnight', 'mist', 'coral'].includes(winner.preset)
                && (winner.scrollAfter === undefined || (Number.isInteger(winner.scrollAfter)
                    && winner.scrollAfter >= 0 && winner.scrollAfter <= 99999))
                && typeof winner.hideSmall === 'boolean'
                && (winner.devices === undefined || (Array.isArray(winner.devices) && winner.devices.length > 0
                    && winner.devices.every(device => ['mobile', 'tablet', 'desktop'].includes(device))))
                && (winner.dismissHours === undefined || (Number.isInteger(winner.dismissHours)
                    && winner.dismissHours >= 0 && winner.dismissHours <= 720))
                && (winner.dismissOnPageOnly === undefined || typeof winner.dismissOnPageOnly === 'boolean')
                && (winner.newTab === undefined || typeof winner.newTab === 'boolean')
                && typeof winner.messageHtml === 'string' && winner.messageHtml.length <= 4096
                && typeof winner.ctaLabel === 'string' && winner.ctaLabel.length <= 120
                && (winner.sharedPopupId === undefined || (Number.isSafeInteger(winner.sharedPopupId) && winner.sharedPopupId > 0))
                && typeof winner.ctaUrl === 'string' && winner.ctaUrl.length <= 2048
                && (!winner.ctaUrl || /^https?:\/\//i.test(winner.ctaUrl)));
        }

        function deviceMatches(winner) {
            if (!winner.devices) return !winner.hideSmall || atLeastTablet.matches;
            const device = desktop.matches ? 'desktop' : atLeastTablet.matches ? 'tablet' : 'mobile';
            return winner.devices.includes(device);
        }

        function paint() {
            clearTimeout(dismissalTimer);
            farthestScroll = Math.max(farthestScroll, window.scrollY);
            const winner = decision?.winner;
            if (!winner || decision.deadline <= performance.now() || document.hidden || suspended
                || !deviceMatches(winner) || (winner.scrollAfter ?? 0) > farthestScroll
                || (winner.hideForSubscribers === true && slot.firstElementChild?.dataset.tickloomSource !== 'bar:' + winner.id && subscribedHere())) {
                if (shown) removeBar();
                return;
            }
            const now = Date.now();
            const until = dismissedUntil(winner, now);
            if (until > now) {
                // The longest allowed dismissal can exceed the browser timer limit.
                if (Number.isFinite(until)) dismissalTimer = setTimeout(paint, Math.min(until - now, 2147483647));
                if (shown) removeBar();
                return;
            }
            const fingerprint = JSON.stringify({ ...winner,
                signup: winner.signup ? { ...winner.signup, token: '' } : undefined,
                statistics: winner.statistics ? [winner.statistics.group, winner.statistics.variant] : undefined, externalForm: winner.externalForm ? { ...winner.externalForm, url: '' } : undefined });
            if (shown === fingerprint) {
                slot.hidden = false;
                return;
            }
            if (shown) removeBar();
            const slide = winner.scrollAfter > 0 && !revealed.has(winner.id);
            render(winner, slide);
            if (slide) revealed.add(winner.id);
            shown = fingerprint;
        }

        function sameSite(raw) {
            if (typeof raw !== 'string' || !raw || raw.length > 2048) return null;
            try {
                const url = new URL(raw, location.href);
                return url.origin === location.origin && ['http:', 'https:'].includes(url.protocol) ? url : null;
            } catch {
                return null;
            }
        }

        function cartWidgets(inner, winner) {
            const shipping = winner.shipping;
            const settings = winner.cartBar;
            const url = sameSite(settings?.url ?? shipping?.url);
            if (!url) return;
            const automatic = shipping?.automatic === true;
            const showShipping = shipping && (automatic || Number.isSafeInteger(shipping.goal) && shipping.goal > 0)
                && Number.isInteger(shipping.decimals) && shipping.decimals >= 0 && shipping.decimals <= 6
                && /^[A-Z]{3}$/.test(shipping.currency) && typeof shipping.complete === 'string' && typeof shipping.remaining === 'string';
            const checkout = sameSite(settings?.checkout);
            const showSummary = settings?.summary === true && checkout && typeof settings.checkoutLabel === 'string'
                && typeof settings.cartText === 'string';
            const selectedProduct = Number.isSafeInteger(settings?.crossSellProduct) && settings.crossSellProduct > 0 ? settings.crossSellProduct : 0;
            const showCrossSell = (selectedProduct > 0 || settings?.crossSell === true) && typeof settings.recommendation === 'string';
            if (!showShipping && !showSummary && !showCrossSell) return;

            const append = (parent, tag, className) => {
                const node = document.createElement(tag);
                node.className = className;
                parent.append(node);
                return node;
            };
            const message = showShipping && append(inner, 'span', 'tickloom-pb-shipping');
            if (message) {
                message.hidden = true;
                message.setAttribute('role', 'status');
            }
            const cart = showSummary && append(inner, 'div', 'tickloom-pb-cart');
            let summary;
            if (cart) {
                cart.hidden = true;
                summary = append(cart, 'span', 'tickloom-pb-cart-total');
                summary.setAttribute('role', 'status');
                const button = append(cart, 'a', 'tickloom-pb-cta');
                button.href = checkout.href;
                button.textContent = settings.checkoutLabel;
                styleButton(button, winner.ctaStyle, true);
            }
            const recommendation = showCrossSell && append(inner, 'div', 'tickloom-pb-cross-sell');
            let productLink, productImage, productPrice;
            if (recommendation) {
                recommendation.hidden = true;
                append(recommendation, 'span', 'tickloom-pb-cross-sell-label').textContent = settings.recommendation;
                const product = append(recommendation, 'div', 'tickloom-pb-cross-sell-product');
                productImage = append(product, 'img', 'tickloom-pb-cross-sell-image');
                productImage.width = productImage.height = 32;
                productImage.alt = '';
                productImage.loading = 'lazy';
                productImage.decoding = 'async';
                productImage.referrerPolicy = 'no-referrer';
                productImage.hidden = true;
                productLink = append(product, 'a', 'tickloom-pb-cross-sell-link');
                productPrice = append(product, 'span', 'tickloom-pb-cross-sell-price');
            }
            const fields = ['totals.currency_code', 'totals.currency_minor_unit'];
            if (showSummary) fields.push('items_count', 'totals.total_price');
            if (showShipping) fields.push('totals.total_items', 'totals.total_discount', 'tickloom_promo_bars_shipping');
            if (showCrossSell) fields.push('items_count', 'cross_sells');
            url.searchParams.set('_fields', [...new Set(fields)].join(','));
            const money = (total, currency, decimals) => new Intl.NumberFormat(undefined, {
                style: 'currency', currency, minimumFractionDigits: decimals, maximumFractionDigits: decimals,
            }).format(total / 10 ** decimals);
            const amount = value => typeof value === 'string' && /^\d{1,15}$/.test(value);
            function update(data) {
                const totals = data?.totals;
                const currency = totals?.currency_code;
                const decimals = totals?.currency_minor_unit;
                const validMoney = typeof currency === 'string' && /^[A-Z]{3}$/.test(currency)
                    && Number.isInteger(decimals) && decimals >= 0 && decimals <= 6;
                const hasItems = Number.isSafeInteger(data?.items_count) && data.items_count > 0;
                if (message) {
                    let left;
                    if (validMoney && currency === shipping.currency && decimals === shipping.decimals) {
                        if (automatic) left = data.tickloom_promo_bars_shipping?.remaining;
                        else if (amount(totals.total_items) && amount(totals.total_discount)) {
                            left = Math.max(0, shipping.goal - Math.max(0, Number(totals.total_items) - Number(totals.total_discount)));
                        }
                    }
                    const ready = Number.isSafeInteger(left) && left >= 0 && left < 1e15;
                    if (ready) message.textContent = left ? shipping.remaining.replace('%s', money(left, currency, decimals)) : shipping.complete;
                    message.hidden = !ready;
                }
                if (cart) {
                    const ready = hasItems && validMoney && amount(totals.total_price);
                    if (ready) {
                        const value = settings.cartText.replace('%1$s', new Intl.NumberFormat().format(data.items_count))
                            .replace('%2$s', money(Number(totals.total_price), currency, decimals));
                        if (summary.textContent !== value) summary.textContent = value;
                    }
                    cart.hidden = !ready;
                }
                if (recommendation) {
                    let link;
                    if (hasItems && Array.isArray(data.cross_sells)) {
                        for (const product of data.cross_sells.slice(0, 20)) {
                            if (typeof product?.name !== 'string' || !product.name.trim() || (selectedProduct && product.id !== selectedProduct)) continue;
                            const candidate = sameSite(product.permalink);
                            if (!candidate) continue;
                            link = candidate;
                            productLink.href = link.href;
                            productLink.textContent = [...product.name.trim()].slice(0, 200).join('');
                            const thumb = sameSite(product.thumbnail);
                            if (thumb && productImage.src !== thumb.href) productImage.src = thumb.href;
                            if (!thumb) productImage.removeAttribute('src');
                            productImage.hidden = !thumb;
                            const prices = product.prices;
                            const minor = prices?.currency_minor_unit;
                            productPrice.textContent = amount(prices?.price)
                                && /^[A-Z]{3}$/.test(prices.currency_code) && Number.isInteger(minor) && minor >= 0 && minor <= 6
                                ? money(Number(prices.price), prices.currency_code, minor) : '';
                            break;
                        }
                    }
                    if (!link) productLink.removeAttribute('href');
                    recommendation.hidden = !link;
                }
            }
            cartProgress = async () => {
                if (!inner.isConnected || document.hidden) return;
                cartRequest?.abort();
                const controller = new AbortController();
                cartRequest = controller;
                const timeout = setTimeout(() => controller.abort(), 6000);
                try {
                    const headers = { 'X-Tickloom-Cart': '1' };
                    if (automatic) headers['X-Tickloom-Shipping'] = '1';
                    if (showCrossSell) headers['X-Tickloom-Cross-Sell'] = '1';
                    if (showCrossSell && selectedProduct) headers['X-Tickloom-Cross-Sell-Product'] = String(selectedProduct);
                    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                        referrerPolicy: 'no-referrer', headers, signal: controller.signal });
                    if (!response.ok) throw new Error('Cart unavailable');
                    const data = await response.json();
                    if (controller === cartRequest && inner.isConnected) {
                        update(data);
                        cartNeedsRetry = false;
                    }
                } catch {
                    if (controller === cartRequest && inner.isConnected) {
                        update(null);
                        cartNeedsRetry = true;
                    }
                } finally {
                    clearTimeout(timeout);
                    if (controller === cartRequest) cartRequest = null;
                }
            };
        }

        function signupForm(inner, winner) {
            const details = winner.signup;
            const url = sameSite(details?.url);
            if (!url || typeof details.consent !== 'string' || !details.consent) return;
            const form = document.createElement('form');
            form.className = 'tickloom-pb-signup';
            const address = document.createElement('label');
            const email = document.createElement('input');
            email.type = 'email';
            email.autocomplete = 'email';
            email.maxLength = 254;
            email.required = true;
            address.append(details.email, email);
            const terms = document.createElement('label');
            const consent = document.createElement('input');
            consent.type = 'checkbox';
            consent.required = true;
            terms.append(consent, ' ' + details.consent);
            const submit = document.createElement('button');
            submit.type = 'submit';
            submit.className = 'tickloom-pb-cta';
            submit.textContent = details.submit;
            styleButton(submit, winner.ctaStyle, true);
            form.append(address, terms);
            if (details.provider) {
                const provider = document.createElement('span');
                provider.textContent = details.provider;
                form.append(provider);
            }
            const policy = sameSite(details.privacyUrl);
            if (policy) {
                const link = document.createElement('a');
                link.href = policy.href;
                link.textContent = details.privacy;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                form.append(link);
            }
            const status = document.createElement('span');
            status.setAttribute('role', 'status');
            form.append(submit, status);
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const live = decision?.winner;
                if (!form.isConnected || live?.id !== winner.id || live.signup?.url !== details.url || submit.disabled) return;
                submit.disabled = true;
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 8000);
                try {
                    const response = await fetch(url, {
                        method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
                        headers: { 'Content-Type': 'application/json' }, signal: controller.signal,
                        body: JSON.stringify({ email: email.value, consent: consent.checked, token: live.signup.token })
                    });
                    if (!response.ok || (await response.json()).accepted !== true) throw new Error('Signup unavailable');
                    email.value = '';
                    email.disabled = true;
                    consent.disabled = true;
                    status.textContent = details.accepted;
                } catch {
                    status.textContent = details.error;
                    submit.disabled = false;
                } finally {
                    clearTimeout(timeout);
                }
            });
            inner.append(form);
        }

        function render(winner, slide = false) {
            const region = document.createElement('section');
            const inFlow = winner.position === 'header' || winner.position === 'block';
            if (inFlow) {
                const target = inlineTarget(winner);
                if (!target) return;
                if (target === document.body) target.prepend(slot);
                else target.after(slot);
            } else if (slot.parentNode !== document.body) {
                document.body.append(slot);
            } else if (!inFlow && slot.nextElementSibling) {
                document.body.append(slot);
            }
            region.className = 'tickloom-pb-bar tickloom-pb-' + winner.position + ' tickloom-pb-' + winner.preset;
            if (!slot.dataset.preview) region.dataset.tickloomSource = 'bar:' + winner.id;
            if (slide) region.classList.add('tickloom-pb-slide');
            const alignment = winner.alignment ?? winner.styles?.['text-align'];
            region.dataset.alignment = ['left', 'center', 'right', 'start', 'end'].includes(alignment) ? alignment : 'start';
            region.setAttribute('aria-label', slot.dataset.label);
        if ([winner.background, winner.foreground].every(color => typeof color === 'string' && /^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/i.test(color))) {
            region.style.setProperty('--pb-bg', winner.background);
            region.style.setProperty('--pb-fg', winner.foreground);
        }
        const barStyles = ['background-color', 'color', 'border-color', 'border-radius', 'border-width',
            'border-style', 'font-size', 'font-weight', 'letter-spacing', 'text-align', 'text-transform',
            'padding-block', 'padding-inline'];
        for (const property of barStyles) {
            const value = winner.styles?.[property];
            if (typeof value === 'string' && /^[a-z0-9# -]{1,20}$/i.test(value)) region.style.setProperty(property, value);
        }
            const inner = document.createElement('div');
            inner.className = 'tickloom-pb-inner';
            const message = document.createElement('div');
            message.className = 'tickloom-pb-message';
            // The same-origin resolver applies the narrow HTML allowlist to this field.
            message.innerHTML = winner.messageHtml;
            inner.append(message);
            if (!slot.dataset.preview) {
                if (winner.externalForm && slot.dataset.formModule) {
                    const holder = document.createElement('div');
                    holder.className = 'tickloom-form-host';
                    inner.append(holder);
                    const mount = () => {
                        const dismissForm = () => { closedHere.set(key(winner), Infinity); removeBar(); };
                        import(slot.dataset.formModule).then(module => {
                            const current = decision?.winner;
                            if (holder.isConnected && !holder.firstChild && !document.hidden && current?.id === winner.id && current.externalForm) {
                                formObserver?.disconnect();
                                formObserver = null;
                                module.mount(holder, current.externalForm, dismissForm);
                            }
                        }).catch(() => {});
                    };
                    if (window.IntersectionObserver) {
                        formObserver = new IntersectionObserver(entries => {
                            if (!entries.some(entry => entry.isIntersecting) || document.hidden || getComputedStyle(region).visibility === 'hidden') return;
                            mount();
                        });
                        formObserver.observe(region);
                    } else mount();
                }
                if (winner.shipping || winner.cartBar) cartWidgets(inner, winner);
                if (winner.signup) signupForm(inner, winner);
            }
        if (typeof winner.timerUrl === 'string' && /^https?:\/\//i.test(winner.timerUrl) && winner.timerUrl.length < 2048) {
            const url = new URL(winner.timerUrl);
            if (url.origin === location.origin) {
                const preview = Boolean(slot.dataset.preview);
                const timer = document.createElement('iframe');
                timer.className = 'tickloom-pb-timer';
                timer.src = url.href;
                timer.width = 260;
                timer.height = 160;
                const size = winner.timerSize;
                if (size && Number.isInteger(size.width) && size.width >= 1 && size.width <= 4000
                    && Number.isInteger(size.height) && size.height >= 1 && size.height <= 1000
                    && size.width * size.height <= 400000) {
                    timer.width = Math.min(size.width, 260);
                    timer.height = Math.ceil(timer.width * size.height / size.width);
                    timer.style.aspectRatio = size.width + ' / ' + size.height;
                }
                timer.referrerPolicy = 'no-referrer';
                timer.loading = preview ? 'eager' : 'lazy';
                timer.title = winner.timerLabel;
                timer.setAttribute('sandbox', 'allow-scripts');
                if (preview) document.dispatchEvent(new CustomEvent('tickloom:preview-clock', {detail: timer}));
                if (preview && !timer.hasAttribute('srcdoc')) {
                    // Older companions may only provide the static image API.
                    const image = document.createElement('img');
                    image.className = timer.className;
                    image.src = url.href;
                    image.width = timer.width;
                    image.height = timer.height;
                    image.style.aspectRatio = timer.style.aspectRatio;
                    image.referrerPolicy = 'no-referrer';
                    image.alt = winner.timerLabel;
                    inner.append(image);
                } else {
                    inner.append(timer);
                }
            }
        }
            const popupHash = !winner.ctaUrl && !slot.dataset.preview && winner.sharedPopupId
                ? '#tickloom-popup-' + winner.sharedPopupId : '';
            if (winner.ctaLabel && (winner.ctaUrl || popupHash)) {
                const link = document.createElement('a');
                link.className = 'tickloom-pb-cta';
                if (popupHash) {
                    // Preserve the browser's page and query even if another script rewrites the URL after painting.
                    const setPopupUrl = () => { link.href = new URL(popupHash, location.href).href; };
                    setPopupUrl();
                    link.addEventListener('click', event => {
                        setPopupUrl();
                        if (event.defaultPrevented || event.button !== 0 || winner.newTab || location.hash === popupHash
                            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                        // Keep the loaded document and let Popups resolve the new fragment as usual.
                        event.preventDefault();
                        location.hash = popupHash;
                    });
                    link.addEventListener('auxclick', setPopupUrl);
                } else {
                    link.href = winner.ctaUrl;
                }
                link.textContent = winner.ctaLabel;
                styleButton(link, winner.ctaStyle, true);
                if (winner.newTab) {
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                }
                inner.append(link);
            }
            const couponModule = sameSite(winner.wooCoupon?.module);
            if (couponModule && !slot.dataset.preview) {
                const holder = document.createElement('div');
                holder.className = 'tickloom-pb-coupon';
                inner.append(holder);
                import(couponModule.href).then(api => {
                    const button = api.mount(holder, winner.wooCoupon, 'tickloom-pb-cta', () => record(winner, 'click'));
                    if (button) styleButton(button, winner.ctaStyle, true);
                }).catch(() => {});
            }
            region.append(inner);
            if (winner.hideClose === true) {
                region.classList.add('tickloom-pb-no-close');
            } else {
                region.dataset.closeX = ['left', 'center', 'right'].includes(winner.closeX) ? winner.closeX : 'right';
                region.dataset.closeY = winner.closeY === 'bottom' ? 'bottom' : 'top';
                const close = document.createElement('button');
                close.type = 'button';
                close.className = 'tickloom-pb-close';
                close.setAttribute('aria-label', slot.dataset.close);
                const symbol = winner.closeSymbol;
                close.textContent = typeof symbol === 'string' && symbol.length > 0 && symbol.length <= 32 ? symbol : 'X';
                styleButton(close, winner.closeStyle);
                close.addEventListener('click', () => {
                    record(winner, 'close');
                    const id = key(winner);
                    const remember = !slot.dataset.preview && winner.dismissOnPageOnly !== true;
                    const timed = remember && winner.dismissHours;
                    const until = timed ? Date.now() + winner.dismissHours * 3600000 : Infinity;
                    closedHere.set(id, until);
                    try {
                        if (remember) {
                            if (timed) localStorage.setItem(id, String(until));
                            else sessionStorage.setItem(id, '1');
                        }
                    } catch { /* Page memory still applies. */ }
                    removeBar();
                    if (!slot.dataset.preview) paint();
                });
                region.append(close);
            }
            slot.replaceChildren(region);
            slot.hidden = false;
            cartProgress?.();
            positionBar();
            if ((winner.statistics || slot.dataset.datalayer === '1') && !slot.dataset.preview) {
                const viewKey = winner.id + ':' + (winner.statistics?.group || '') + ':' + (winner.statistics?.variant || 'a');
                if (!measured.has(viewKey) && window.IntersectionObserver) {
                    visibilityObserver = new IntersectionObserver(entries => {
                        if (!entries.some(entry => entry.isIntersecting && entry.intersectionRatio >= .1)
                            || !region.isConnected || document.hidden || getComputedStyle(region).visibility === 'hidden') return;
                        visibilityObserver?.disconnect();
                        visibilityObserver = null;
                        measured.add(viewKey);
                        record(winner, 'view');
                    }, { threshold: .1 });
                    visibilityObserver.observe(region);
                }
                function linkClicked(event) {
                    if (event.isTrusted && event.target instanceof Element && event.target.closest('a[href]')) record(winner, 'click');
                }
                inner.addEventListener('click', linkClicked);
                inner.addEventListener('auxclick', event => { if (event.button === 1) linkClicked(event); });
            }
            if (!inFlow && region.showPopover) {
                region.setAttribute('popover', 'manual');
                try { region.showPopover(); } catch { region.removeAttribute('popover'); }
            }
        }

        if (slot.dataset.preview) {
            const preview = JSON.parse(slot.dataset.preview);
            if (!preview || !validWinner(preview)) return;
            function paintPreview() {
                if (!deviceMatches(preview)) removeBar(false);
                else if (slot.hidden && !closedHere.has(key(preview))) render(preview);
            }
            atLeastTablet.addEventListener('change', paintPreview);
            desktop.addEventListener('change', paintPreview);
            paintPreview();
            return;
        }

        if (!window.crypto?.getRandomValues || !slot.dataset.resolver) return;
        let restEndpoint;
        try {
            restEndpoint = new URL(slot.dataset.resolver, location.href);
        } catch {
            return;
        }
        if (restEndpoint.protocol !== 'http:' && restEndpoint.protocol !== 'https:') return;
        // Reuse the path from cached markup while resolving on the public page's origin.
        const endpoint = new URL(location.origin);
        endpoint.pathname = restEndpoint.pathname;
        endpoint.search = restEndpoint.search;

        async function refresh() {
            if (inFlight || document.hidden || suspended) return;
            clearTimeout(nextTimer);
            const controller = new AbortController();
            inFlight = controller;
            const start = performance.now();
            const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
            const url = new URL(endpoint);
            url.searchParams.set('token', token);
            url.searchParams.set('path', location.pathname.replace(/\/{2,}/g, '/').replace(/\/$/, '') || '/');
            if (Number(slot.dataset.post) > 0) url.searchParams.set('postId', slot.dataset.post);
            if (slot.dataset.frontPage !== undefined) url.searchParams.set('frontPage', slot.dataset.frontPage);
            url.searchParams.set('deviceTargeting', '1');
            url.searchParams.set('audienceSupport', '1');
            url.searchParams.set('scrollSupport', '1');
            url.searchParams.set('pageOnlyDismissalSupport', '1');
            url.searchParams.set('headerSlot', '1');
            const inlineIds = Array.from(new Set([...document.querySelectorAll('[data-tickloom-pb-inline]')]
                .map(node => node.dataset.tickloomPbInline).filter(id => /^[1-9][0-9]{0,15}$/.test(id)))).slice(0, 16);
            if (inlineIds.length) url.searchParams.set('inlineIds', inlineIds.join(','));
            url.searchParams.set('measureSupport', '1');
            if (requestedArm) {
                url.searchParams.set('abCampaign', requestedArm.id);
                url.searchParams.set('abVariant', requestedArm.arm);
            }
            const query = new URLSearchParams(location.search);
            for (const key of ['utm_source', 'utm_medium', 'utm_campaign']) {
                const values = query.getAll(key);
                if (values.length === 1 && /^[a-z0-9][a-z0-9_.~ -]{0,99}$/i.test(values[0])) url.searchParams.set(key, values[0]);
            }
            if (visitContext) url.searchParams.set('visit', visitContext);
            if (referrerContext) url.searchParams.set('referrerHost', referrerContext);
            const popupPage = document.getElementById('tickloom-popup-root')?.dataset.page;
            if (popupPage && popupPage.length <= 3100) {
                url.searchParams.set('popupPage', popupPage);
                // Optional companion context must not make an otherwise valid bar lookup too long.
                if (url.href.length > 4096) url.searchParams.delete('popupPage');
            }
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const response = await fetch(url, {
                    credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                    priority: 'low', redirect: 'error', signal: controller.signal
                });
                if (!response.ok) throw new Error('Resolver unavailable');
                const data = await response.json();
                if (inFlight !== controller || document.hidden || suspended) return;
                if (data.schemaVersion !== 1 || data.token !== token || !validWinner(data.winner)
                    || ![data.serverNow, data.validUntil, data.nextCheckAt, data.configRevision].every(Number.isSafeInteger)
                    || data.validUntil <= data.serverNow || data.validUntil > data.serverNow + 60000
                    || data.nextCheckAt <= data.serverNow || data.nextCheckAt > data.validUntil) {
                    throw new Error('Invalid resolver response');
                }
                const deadline = start + data.validUntil - data.serverNow;
                if (deadline <= performance.now()) throw new Error('Expired resolver response');

                let contextChanged = false;
                if (data.visitorTargeting === true && visitContext === null) {
                    visitContext = visitAudience();
                    contextChanged ||= Boolean(visitContext);
                }
                if (data.referrerTargeting === true && referrerContext === null) {
                    referrerContext = referrerDomain();
                    contextChanged ||= Boolean(referrerContext);
                }
                if (contextChanged) {
                    nextTimer = setTimeout(refresh, 0);
                    return;
                }
                const test = data.winner?.statistics;
                if (test?.experiment === true && (test.variant === 'a' || test.variant === 'b')) {
                    const id = data.winner.id;
                    const arm = armFor(id, test.variant);
                    if (test.variant !== arm && requestedArm?.id !== id) {
                        requestedArm = { id, arm };
                        nextTimer = setTimeout(refresh, 0);
                        return;
                    }
                    requestedArm = { id, arm };
                }
                failures = 0;
                decision = { deadline, winner: data.winner };
                clearTimeout(expiryTimer);
                expiryTimer = setTimeout(() => { decision = null; paint(); }, Math.max(0, deadline - performance.now()));
                const previousCart = cartProgress;
                paint();
                if ((data.winner?.shipping || cartNeedsRetry) && previousCart && cartProgress === previousCart && !cartRequest) cartProgress();
                const jitter = data.nextCheckAt < data.validUntil ? Math.random() * 2000 : 0;
                nextTimer = setTimeout(refresh, Math.max(0, start + data.nextCheckAt - data.serverNow + jitter - performance.now()));
            } catch {
                if (inFlight !== controller || document.hidden || suspended) return;
                clearTimeout(expiryTimer);
                decision = null;
                paint();
                failures += 1;
                nextTimer = setTimeout(refresh, Math.min(60000, 2000 * (2 ** Math.min(5, failures - 1))));
            } finally {
                clearTimeout(timeout);
                if (inFlight === controller) inFlight = null;
            }
        }

        function stop() {
            suspended = true;
            clearTimeout(nextTimer);
            clearTimeout(expiryTimer);
            clearTimeout(dismissalTimer);
            inFlight?.abort();
            inFlight = null;
            decision = null;
            if (slot.querySelector('.tickloom-form-host')) slot.hidden = true;
            else removeBar(false);
        }

        for (const event of ['wc-blocks_added_to_cart', 'wc-blocks_removed_from_cart', 'tickloom:cart-changed']) {
            document.body.addEventListener(event, () => cartProgress?.());
        }
        if (window.jQuery) {
            window.jQuery(document.body).on('added_to_cart removed_from_cart updated_cart_totals updated_checkout applied_coupon removed_coupon', () => cartProgress?.());
        }
        let watchingCart = false, storeCart = '', cartTimer;
        function watchBlockCart() {
            const data = window.wp?.data;
            if (watchingCart || !data?.select('wc/store/cart')?.getCartData || !data.subscribe) return;
            watchingCart = true;
            data.subscribe(() => {
                if (!cartProgress || document.hidden) return;
                const cart = data.select('wc/store/cart').getCartData();
                if (!cart || !Array.isArray(cart.items) || !Array.isArray(cart.coupons)) return;
                const address = cart.shippingAddress || {};
                const fingerprint = JSON.stringify([cart.items.map(item => [item.key, item.quantity]),
                    cart.coupons.map(coupon => coupon.code), address.country, address.state, address.postcode]);
                if (fingerprint === storeCart) return;
                storeCart = fingerprint;
                clearTimeout(cartTimer);
                cartTimer = setTimeout(() => cartProgress?.(), 150);
            }, 'wc/store/cart');
        }
        watchBlockCart();
        window.addEventListener('load', watchBlockCart, { once: true });

        function resume() {
            if (document.hidden) return;
            suspended = false;
            refresh();
        }

        document.addEventListener('close', event => {
            if (!(event.target instanceof HTMLDialogElement) || (!visibilityObserver && !formObserver)) return;
            requestAnimationFrame(() => {
                const region = slot.firstElementChild;
                if (!region || slot.hidden || document.hidden) return;
                // Modal visibility can change without altering the intersection rectangle.
                for (const observer of [visibilityObserver, formObserver]) {
                    observer?.unobserve(region);
                    observer?.observe(region);
                }
            });
        }, true);
        document.addEventListener('visibilitychange', () => document.hidden ? stop() : resume());
        addEventListener('pagehide', stop);
        addEventListener('pageshow', event => { if (event.persisted) resume(); });
        addEventListener('online', resume);
        let frame = null;
        function queuePosition() {
            if (frame !== null || slot.hidden) return;
            frame = requestAnimationFrame(() => { frame = null; positionBar(); });
        }
        addEventListener('scroll', () => {
            const prior = farthestScroll;
            farthestScroll = Math.max(prior, window.scrollY);
            const threshold = decision?.winner?.scrollAfter;
            if (threshold > prior && threshold <= farthestScroll) paint();
            if (slot.firstElementChild?.classList.contains('tickloom-pb-top')) queuePosition();
        }, { passive: true });
        addEventListener('resize', () => { paint(); queuePosition(); });
        window.visualViewport?.addEventListener('resize', queuePosition);
        window.visualViewport?.addEventListener('scroll', queuePosition);
        atLeastTablet.addEventListener('change', paint);
        desktop.addEventListener('change', paint);
        resume();
    }
})();
