const bell = document.querySelector('[data-notifications]');

if (bell) {
    const badge = bell.querySelector('[data-unread]');
    const toast = document.querySelector('[data-toast]');
    const inbox = document.querySelector('[data-inbox]');
    const status = document.querySelector('[data-connection]');
    let revision;
    let unread;
    let controller;
    let timer;
    let hideToast;

    async function request(url, signal) {
        const response = await fetch(url, {
            signal,
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (response.redirected || response.status === 401 || response.status === 403) {
            badge.hidden = toast.hidden = true;
            if (inbox) location.reload();
            throw new DOMException('Session changed', 'AbortError');
        }
        if (!response.ok) throw new Error('Updates unavailable');
        return response;
    }

    async function refresh(signal) {
        const state = await (await request(bell.dataset.summary, signal)).json();
        if (inbox && state.revision !== revision) {
            const html = await (await request(location.href, signal)).text();
            const next = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-inbox]');
            if (!next) throw new Error('Inbox unavailable');
            inbox.replaceChildren(...next.childNodes);
        }
        badge.textContent = state.unread > 99 ? '99+' : String(state.unread);
        badge.hidden = !state.unread;
        bell.setAttribute('aria-label', 'Notifications, ' + state.unread + ' unread');
        if (state.unread > unread) {
            clearTimeout(hideToast);
            toast.textContent = 'New notification · ' + state.unread + ' unread. Open inbox →';
            toast.hidden = false;
            hideToast = setTimeout(() => { toast.hidden = true; }, 7000);
        }
        unread = state.unread;
        revision = state.revision;
    }

    async function watch(signal, sync) {
        try {
            if (sync) await refresh(signal);
            if (status) status.textContent = 'Live updates on';
            const stream = await request(bell.dataset.live + '?since=' + revision, signal);
            const event = await stream.text();
            if (event.includes('data: changed')) await refresh(signal);
            if (!signal.aborted) timer = setTimeout(() => watch(signal, false), 1000);
        } catch (error) {
            if (signal.aborted || error.name === 'AbortError') return;
            if (status) status.textContent = 'Reconnecting…';
            timer = setTimeout(() => watch(signal, true), 5000);
        }
    }

    function reconnect() {
        controller?.abort();
        clearTimeout(timer);
        if (!document.hidden) {
            controller = new AbortController();
            watch(controller.signal, true);
        }
    }

    inbox?.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.elements.idempotency_key) return;
        event.preventDefault();
        const button = form.querySelector('button');
        button.disabled = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Idempotency-Key': form.elements.idempotency_key.value,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(form),
            });
            if (response.status !== 204) throw new Error('Read receipt failed');
            reconnect();
        } catch {
            button.disabled = false;
            button.textContent = 'Try marking as read again';
        }
    });

    document.addEventListener('visibilitychange', reconnect);
    window.addEventListener('online', reconnect);
    window.addEventListener('pagehide', () => {
        controller?.abort();
        clearTimeout(timer);
    });
    window.addEventListener('pageshow', event => { if (event.persisted) reconnect(); });
    reconnect();
}
