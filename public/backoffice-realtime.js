/*
 * The desk bell: one socket subscription per signed-in person, shared by the admin,
 * merchant, partner and suite surfaces.
 *
 * A fan-out is broadcast as a bare ping with no row attached, so the honest reaction is
 * to refetch this surface's inbox rather than guess at the content. When the socket is
 * not connected the same fetch runs on a timer instead, because a notification that
 * arrives while Reverb is down is not replayed and the desk must still catch up.
 */
(() => {
    'use strict';

    const root = document.querySelector('[data-bell]');
    if (!root) return;

    const POLL_MS = 25000;
    const MAX_BACKOFF_MS = 30000;

    const button = root.querySelector('[data-bell-button]');
    const badge = root.querySelector('[data-bell-badge]');
    const panel = root.querySelector('[data-bell-panel]');
    const list = root.querySelector('[data-bell-list]');
    const stateChip = root.querySelector('[data-bell-state]');
    const markAllButton = root.querySelector('[data-bell-mark-all]');

    const inboxUrl = root.dataset.inbox;
    const readBase = root.dataset.readBase;
    const readAllUrl = root.dataset.readAll;
    const authUrl = root.dataset.auth;
    const userId = root.dataset.user;
    const csrfToken = root.dataset.csrf;
    const socketConfig = root.dataset.socket ? JSON.parse(root.dataset.socket) : null;

    let items = [];
    let unread = 0;
    let requestId = 0;
    let socket = null;
    let socketId = null;
    let connected = false;
    let retries = 0;
    let reconnectTimer = null;
    let heartbeat = null;
    let pollTimer = null;

    /* ------------------------------------------------------------------ *
     * Rendering
     * ------------------------------------------------------------------ */

    function setBadge() {
        badge.textContent = unread > 99 ? '99+' : String(unread);
        badge.hidden = unread <= 0;
        button.title = unread > 0 ? `Notifications (${unread} unread)` : 'Notifications';
    }

    function setState(mode) {
        connected = mode === 'on';
        stateChip.textContent = mode === 'on' ? 'Live' : (mode === 'connecting' ? 'Connecting…' : 'Polling');
        stateChip.dataset.state = mode;
        if (connected) {
            stopPoll();
        } else {
            startPoll();
        }
    }

    function row(item) {
        const node = document.createElement(item.url ? 'a' : 'div');
        node.className = `bell-item${item.is_read ? '' : ' is-unread'}`;

        if (item.url) {
            node.href = item.url;
            node.addEventListener('click', () => markRead(item));
        }

        const title = document.createElement('span');
        title.className = 'bell-title';
        title.textContent = item.title;
        node.append(title);

        if (item.body) {
            const body = document.createElement('span');
            body.className = 'bell-body';
            body.textContent = item.body;
            node.append(body);
        }

        const ago = document.createElement('span');
        ago.className = 'bell-ago';
        ago.textContent = item.ago || '';
        node.append(ago);

        return node;
    }

    function render() {
        list.replaceChildren();

        if (items.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'bell-empty';
            empty.textContent = 'Nothing waiting.';
            list.append(empty);
        } else {
            list.append(...items.map(row));
        }

        markAllButton.hidden = unread === 0;
    }

    /* ------------------------------------------------------------------ *
     * Inbox
     * ------------------------------------------------------------------ */

    async function request(url, { method = 'GET' } = {}) {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method === 'GET' ? {} : { 'X-CSRF-TOKEN': csrfToken }),
            },
        });

        if (!response.ok) throw new Error(`HTTP ${response.status}`);

        return response.status === 204 ? null : response.json();
    }

    async function load() {
        const current = ++requestId;

        try {
            const data = await request(inboxUrl);
            if (current !== requestId) return;
            items = data?.data || [];
            unread = Math.max(0, Number(data?.unread_count) || 0);
            setBadge();
            render();
        } catch {
            // A failed refresh leaves the last known feed on screen; the next
            // ping or poll tick tries again.
        }
    }

    async function markRead(item) {
        if (item.is_read) return;

        item.is_read = true;
        unread = Math.max(0, unread - 1);
        setBadge();
        render();

        try {
            await request(`${readBase}${item.id}/read`, { method: 'POST' });
        } catch {}
    }

    async function markAllRead() {
        try {
            const data = await request(readAllUrl, { method: 'POST' });
            items = items.map((item) => ({ ...item, is_read: true }));
            unread = Math.max(0, Number(data?.unread_count) || 0);
            setBadge();
            render();
        } catch {}
    }

    function startPoll() {
        if (pollTimer !== null) return;
        pollTimer = setInterval(() => {
            if (document.visibilityState === 'visible') load();
        }, POLL_MS);
    }

    function stopPoll() {
        clearInterval(pollTimer);
        pollTimer = null;
    }

    /* ------------------------------------------------------------------ *
     * Socket
     * ------------------------------------------------------------------ */

    function applyEvent(name, payload) {
        if (name === 'notification.created') {
            load();
            return;
        }

        if (name !== 'notification.updated') return;

        // The read happened in another tab or on the phone; mirror it here so the
        // badge on this desk agrees with the inbox it is showing.
        const count = Number(payload.unread_count);
        if (Number.isFinite(count)) unread = Math.max(0, count);

        if (payload.action === 'read_all') {
            items = items.map((item) => ({ ...item, is_read: true }));
        } else if (payload.action === 'read' && payload.notification_id) {
            items = items.map((item) => (item.id === payload.notification_id
                ? { ...item, is_read: true }
                : item));
        } else if (payload.action === 'deleted' && payload.notification_id) {
            items = items.filter((item) => item.id !== payload.notification_id);
        }

        setBadge();
        render();
    }

    function send(payload) {
        if (socket && socket.readyState === WebSocket.OPEN) {
            socket.send(JSON.stringify(payload));
        }
    }

    async function subscribe() {
        const channel = `private-user.${userId}`;

        try {
            const response = await fetch(authUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ socket_id: socketId, channel_name: channel }),
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);

            const result = await response.json();
            if (!result || !result.auth) throw new Error('Missing channel auth');
            send({ event: 'pusher:subscribe', data: { channel, auth: result.auth } });
        } catch {
            setState('off');
            scheduleReconnect();
        }
    }

    function handleMessage(event) {
        let payload;
        try { payload = JSON.parse(event.data); } catch { return; }
        if (!payload || typeof payload.event !== 'string') return;

        if (payload.event === 'pusher:connection_established') {
            let data = payload.data;
            if (typeof data === 'string') { try { data = JSON.parse(data); } catch { data = {}; } }
            socketId = data?.socket_id || null;
            if (socketId) subscribe(); else setState('off');
            startHeartbeat();
            return;
        }

        if (payload.event === 'pusher:ping') {
            send({ event: 'pusher:pong', data: {} });
            return;
        }

        if (payload.event === 'pusher_internal:subscription_succeeded') {
            retries = 0;
            setState('on');
            load();
            return;
        }

        if (payload.event.startsWith('pusher')) return;

        let data = payload.data;
        if (typeof data === 'string') { try { data = JSON.parse(data); } catch { return; } }
        applyEvent(payload.event, data || {});
    }

    function startHeartbeat() {
        clearInterval(heartbeat);
        heartbeat = setInterval(() => {
            if (socket && socket.readyState === WebSocket.OPEN) {
                send({ event: 'pusher:ping', data: {} });
            }
        }, 25000);
    }

    function scheduleReconnect() {
        clearTimeout(reconnectTimer);
        const delay = Math.min(MAX_BACKOFF_MS, 1000 * (2 ** Math.min(retries, 5)));
        retries += 1;
        reconnectTimer = setTimeout(connect, delay);
    }

    function connect() {
        if (!socketConfig) {
            setState('off');
            return;
        }

        if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) return;

        setState('connecting');

        const scheme = location.protocol === 'https:' ? 'wss' : 'ws';
        const host = location.hostname || socketConfig.host || '127.0.0.1';
        const url = `${scheme}://${host}:${socketConfig.port}/app/${socketConfig.key}`
            + '?protocol=7&client=atutu-desk&version=1.0&flash=false';

        try {
            socket = new WebSocket(url);
        } catch {
            setState('off');
            scheduleReconnect();
            return;
        }

        socket.onmessage = handleMessage;
        socket.onclose = () => {
            socketId = null;
            clearInterval(heartbeat);
            setState('off');
            scheduleReconnect();
        };
        socket.onerror = () => {
            try { socket.close(); } catch {}
        };
    }

    /* ------------------------------------------------------------------ *
     * Panel
     * ------------------------------------------------------------------ */

    function setOpen(open) {
        panel.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
        if (open) load();
    }

    button.addEventListener('click', () => setOpen(panel.hidden));

    document.addEventListener('click', (event) => {
        if (!panel.hidden && !root.contains(event.target)) setOpen(false);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !panel.hidden) setOpen(false);
    });

    markAllButton.addEventListener('click', markAllRead);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && !connected) load();
    });

    setBadge();
    render();
    load();
    connect();
})();
