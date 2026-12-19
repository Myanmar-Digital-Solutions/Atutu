(function () {
    'use strict';

    // Failsafe for the boot overlay. This used to announce a connection problem
    // on a flat 15 s deadline, but the shell is several megabytes of plain text,
    // so a healthy first load over a slow link tripped it while app.js was still
    // in flight and blamed the user's network. The three cases are now told
    // apart: a bundle still downloading, and a bundle that arrived yet never
    // hid the loader, which is the only one that is really a failure.

    var POLL_MS = 1000;
    var HINT_AFTER = 15000;
    var FAIL_AFTER_ARRIVAL = 20000;
    var FAIL_AFTER_CRASH = 3000;
    var GIVE_UP_AFTER = 120000;

    var armedAt = Date.now();
    var crashed = false;
    var statusEl = null;

    window.addEventListener('error', function (event) {
        // Uncaught exceptions surface here; failed subresource loads do not.
        if (event && event.target && event.target !== window) return;
        crashed = true;
    });

    function loader() {
        var el = document.getElementById('app-loader');
        if (!el || el.hidden || el.classList.contains('is-hidden')) return null;
        return el;
    }

    function elapsedSeconds() {
        return Math.round((Date.now() - armedAt) / 1000);
    }

    // Resource Timing records an entry only once a response is complete, so no
    // app.js entry while the document is still loading means the bundle is
    // genuinely on the wire rather than missing or broken. A completed document
    // always counts as arrived: if app.js had 404ed, nothing will boot.
    function shellArrived() {
        if (document.readyState === 'complete') return true;
        var entries = window.performance && performance.getEntriesByType
            ? performance.getEntriesByType('resource')
            : null;
        if (!entries) return document.readyState !== 'loading';
        for (var i = 0; i < entries.length; i += 1) {
            if (/\/app\.js(?:[?#]|$)/.test(entries[i].name)) return true;
        }
        return false;
    }

    function spinner() {
        var el = document.createElement('span');
        el.className = 'spinner';
        el.setAttribute('aria-hidden', 'true');
        return el;
    }

    function label(text) {
        var el = document.createElement('span');
        el.className = 'app-loader-label';
        el.textContent = text;
        return el;
    }

    // Keep the spinner turning and report progress instead of declaring failure.
    function showWaiting() {
        var el = loader();
        if (!el) return;
        if (!statusEl) {
            el.textContent = '';
            statusEl = label('');
            el.append(spinner(), label('Still loading Atutu — a first visit can take a moment'), statusEl);
        }
        statusEl.textContent = '(' + elapsedSeconds() + 's)';
    }

    function showFailure() {
        var el = loader();
        if (!el) return;
        el.textContent = '';

        var message = document.createElement('p');
        message.className = 'muted small';
        message.setAttribute('style', 'max-width:260px;text-align:center');
        message.textContent = 'Atutu could not finish starting up. Reload to try again.';

        var button = document.createElement('button');
        button.className = 'btn btn-primary';
        button.id = 'boot-reload';
        button.type = 'button';
        button.textContent = 'Reload';

        el.append(message, button);
        button.addEventListener('click', restart);
    }

    // A plain reload keeps a worker that is serving a stale or broken shell,
    // which turns one bad boot into a loop the user has to break by hand.
    function restart() {
        var dropCaches = window.caches && caches.keys
            ? caches.keys().then(function (keys) {
                return Promise.all(keys.map(function (key) { return caches.delete(key); }));
            }).catch(function () {})
            : Promise.resolve();

        var dropWorkers = navigator.serviceWorker && navigator.serviceWorker.getRegistrations
            ? navigator.serviceWorker.getRegistrations().then(function (registrations) {
                return Promise.all(registrations.map(function (r) { return r.unregister(); }));
            }).catch(function () {})
            : Promise.resolve();

        Promise.all([dropCaches, dropWorkers]).then(function () {
            window.location.reload();
        });
    }

    function tick() {
        if (!loader()) return;

        var waited = Date.now() - armedAt;
        var arrived = shellArrived();

        if (waited >= GIVE_UP_AFTER) return showFailure();
        if (crashed && waited >= FAIL_AFTER_CRASH) return showFailure();
        if (arrived && waited >= FAIL_AFTER_ARRIVAL) return showFailure();
        if (!arrived && waited >= HINT_AFTER) showWaiting();

        window.setTimeout(tick, POLL_MS);
    }

    // The login screen offers the Android package next to the OTP form. Until a
    // build is published alongside the shell the checked-in artifact is an empty
    // file, which the Android installer rejects with "app not installed" and
    // nothing on this page explains — so the control is dropped when there is no
    // package behind it. HEAD carries no length here (Apache sends one only on
    // GET), so a one-byte range probe is what actually reports the size.
    function guardApkDownload() {
        var link = document.getElementById('auth-download-apk');
        if (!link) return;

        fetch('atutu.apk', {
            method: 'GET',
            headers: { Range: 'bytes=0-0' },
            cache: 'no-store',
        }).then(function (response) {
            if (!apkPublished(response)) link.hidden = true;
        }).catch(function () {
            // A probe that never answered says nothing about the artifact.
        });
    }

    function apkPublished(response) {
        if (!response.ok) return false;

        var range = response.headers.get('content-range');
        if (range) return Number(range.slice(range.lastIndexOf('/') + 1)) > 0;

        // An unknown length keeps the control; only a proven zero hides it.
        return response.headers.get('content-length') !== '0';
    }

    guardApkDownload();
    window.setTimeout(tick, POLL_MS);
}());
