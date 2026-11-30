(() => {
    'use strict';

    const slot = document.getElementById('tickloom-pb-slot');
    if (!slot || !window.crypto?.getRandomValues) return;

    const endpoint = new URL(slot.dataset.resolver, document.baseURI);
    if (endpoint.origin !== location.origin) return;

    const closedHere = new Set();
    const narrow = matchMedia('(max-width: 767px)');
    let decision = null;
    let shown = '';
    let inFlight = null;
    let nextTimer;
    let expiryTimer;
    let failures = 0;
    let suspended = false;

    function removeBar(restoreFocus = true) {
        const hadFocus = slot.contains(document.activeElement);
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
        return 'tickloom-pb:' + slot.dataset.site + ':' + winner.id + ':' + winner.displayRevision;
    }

    function isClosed(winner) {
        const id = key(winner);
        if (closedHere.has(id)) return true;
        try {
            return sessionStorage.getItem(id) === '1';
        } catch {
            return false;
        }
    }

    function validWinner(winner) {
        return winner === null || (winner && Number.isSafeInteger(winner.id) && winner.id > 0
            && Number.isSafeInteger(winner.displayRevision) && winner.displayRevision > 0
            && ['top', 'bottom'].includes(winner.position)
            && ['midnight', 'mist', 'coral'].includes(winner.preset)
            && typeof winner.hideSmall === 'boolean'
            && typeof winner.messageHtml === 'string' && winner.messageHtml.length <= 4096
            && typeof winner.ctaLabel === 'string' && winner.ctaLabel.length <= 120
            && typeof winner.ctaUrl === 'string' && winner.ctaUrl.length <= 2048
            && (!winner.ctaUrl || /^https?:\/\//i.test(winner.ctaUrl)));
    }

    function paint() {
        const winner = decision?.winner;
        if (!winner || decision.deadline <= performance.now() || document.hidden || suspended
            || (winner.hideSmall && narrow.matches) || isClosed(winner)) {
            if (shown) removeBar();
            return;
        }
        const fingerprint = JSON.stringify(winner);
        if (shown === fingerprint) return;
        if (shown) removeBar();
        const region = document.createElement('section');
        region.className = 'tickloom-pb-bar tickloom-pb-' + winner.position + ' tickloom-pb-' + winner.preset;
        region.setAttribute('aria-label', slot.dataset.label);
        const inner = document.createElement('div');
        inner.className = 'tickloom-pb-inner';
        const message = document.createElement('div');
        message.className = 'tickloom-pb-message';
        // The same-origin resolver applies the narrow HTML allowlist to this field.
        message.innerHTML = winner.messageHtml;
        inner.append(message);
        if (winner.ctaLabel && winner.ctaUrl) {
            const link = document.createElement('a');
            link.className = 'tickloom-pb-cta';
            link.href = winner.ctaUrl;
            link.textContent = winner.ctaLabel;
            inner.append(link);
        }
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'tickloom-pb-close';
        close.setAttribute('aria-label', slot.dataset.close);
        close.textContent = '×';
        close.addEventListener('click', () => {
            const id = key(winner);
            closedHere.add(id);
            try { sessionStorage.setItem(id, '1'); } catch { /* Page memory still applies. */ }
            removeBar();
        });
        inner.append(close);
        region.append(inner);
        slot.replaceChildren(region);
        shown = fingerprint;
        slot.hidden = false;
        positionBar();
    }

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
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(url, {
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                redirect: 'error', signal: controller.signal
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

            failures = 0;
            decision = { deadline, winner: data.winner };
            clearTimeout(expiryTimer);
            expiryTimer = setTimeout(() => { decision = null; removeBar(); }, Math.max(0, deadline - performance.now()));
            paint();
            const jitter = data.nextCheckAt < data.validUntil ? Math.random() * 2000 : 0;
            nextTimer = setTimeout(refresh, Math.max(0, start + data.nextCheckAt - data.serverNow + jitter - performance.now()));
        } catch {
            if (inFlight !== controller || document.hidden || suspended) return;
            clearTimeout(expiryTimer);
            decision = null;
            removeBar();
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
        inFlight?.abort();
        inFlight = null;
        decision = null;
        removeBar(false);
    }

    function resume() {
        if (document.hidden) return;
        suspended = false;
        refresh();
    }

    document.addEventListener('visibilitychange', () => document.hidden ? stop() : resume());
    addEventListener('pagehide', stop);
    addEventListener('pageshow', event => { if (event.persisted) resume(); });
    addEventListener('online', resume);
    addEventListener('scroll', positionBar, { passive: true });
    addEventListener('resize', () => { paint(); positionBar(); });
    window.visualViewport?.addEventListener('resize', positionBar);
    window.visualViewport?.addEventListener('scroll', positionBar);
    narrow.addEventListener('change', paint);
    resume();
})();
