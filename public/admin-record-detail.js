/*
 * Record rows: tr[data-href] goes to its own page, tr[data-record] opens the
 * detail drawer with a fragment fetched from the same URL. Clicks on links,
 * buttons and form controls inside a row keep working, so bulk selects and
 * inline refund forms never navigate away.
 */
(function () {
    'use strict';

    var CELL_CONTROLS = 'a, button, input, select, textarea, label, summary, [data-static]';
    var ROW_SELECTOR = 'tr[data-record], tr[data-href]';

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || (event.button !== undefined && event.button !== 0)) {
            return;
        }

        var target = event.target;

        if (! (target instanceof Element)) {
            return;
        }

        var row = target.closest(ROW_SELECTOR);

        if (row === null || target.closest(CELL_CONTROLS) !== null) {
            return;
        }

        if (row.dataset.href) {
            navigate(row.dataset.href, event);

            return;
        }

        if (row.dataset.record) {
            open(row.dataset.record, row);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') {
            return;
        }

        var row = event.target instanceof Element ? event.target.closest(ROW_SELECTOR) : null;

        if (row === null || row !== event.target) {
            return;
        }

        event.preventDefault();

        if (row.dataset.href) {
            navigate(row.dataset.href, event);
        } else if (row.dataset.record) {
            open(row.dataset.record, row);
        }
    });

    var drawer = document.getElementById('record-drawer');

    if (drawer === null) {
        return;
    }

    var panel = drawer.querySelector('.record-drawer-panel');
    var body = drawer.querySelector('[data-record-body]');
    var title = drawer.querySelector('[data-record-title]');
    var pageLink = drawer.querySelector('[data-record-page]');
    var requested = 0;
    var trigger = null;

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && drawer.classList.contains('is-open')) {
            close();
        }
    });

    drawer.addEventListener('click', function (event) {
        if (event.target instanceof Element && event.target.closest('[data-record-close]') !== null) {
            close();
        }
    });

    function navigate(href, event) {
        if (event.metaKey || event.ctrlKey) {
            window.open(href, '_blank', 'noopener');

            return;
        }

        window.location.assign(href);
    }

    function open(href, fromRow) {
        var url = new URL(href, window.location.origin);
        var pageUrl = url.origin + url.pathname;
        var token = ++requested;

        trigger = fromRow || null;
        title.textContent = 'Record detail';
        body.innerHTML = '<div class="record-drawer-empty">Loading…</div>';
        pageLink.href = pageUrl;
        pageLink.removeAttribute('hidden');
        drawer.classList.add('is-open');
        document.body.classList.add('has-record-drawer');
        panel.focus();
        remember(pageUrl);

        fetch(pageUrl + '?fragment=1', {
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        }).then(function (response) {
            if (! response.ok) {
                throw new Error('Record detail request failed.');
            }

            return response.text();
        }).then(function (html) {
            if (token !== requested) {
                return;
            }

            body.innerHTML = html;
            title.textContent = body.querySelector('.record-kind')
                ? body.querySelector('.record-kind').textContent.trim()
                : 'Record detail';
        }).catch(function () {
            if (token !== requested) {
                return;
            }

            title.textContent = 'Record detail';
            body.innerHTML = '<div class="record-drawer-empty">This record could not be loaded. '
                + '<a class="panel-link" href="' + pageUrl + '">Open the full page</a>.</div>';
        });
    }

    function close() {
        requested++;
        drawer.classList.remove('is-open');
        document.body.classList.remove('has-record-drawer');
        forget();

        if (trigger !== null) {
            trigger.focus();
            trigger = null;
        }
    }

    function remember(pageUrl) {
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search + '#record=' + encodeURIComponent(pageUrl));
        }
    }

    function forget() {
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    }

    // Rows become tab stops so the keyboard reaches the same detail a click does.
    document.querySelectorAll(ROW_SELECTOR).forEach(function (row) {
        row.setAttribute('tabindex', '0');
    });

    var shared = /^#record=(.+)$/.exec(window.location.hash);

    if (shared !== null) {
        open(decodeURIComponent(shared[1]), null);
    }
})();
