/*
 * The rail carries icons and no words, so the name of whatever is under the
 * pointer floats beside it — in a layer of its own, because the rail scrolls and
 * anything drawn inside it would be cut off at the rail's edge.
 *
 * Nothing here is needed to use the suite: every entry keeps its aria-label, and
 * this only decorates it.
 */
(function () {
    'use strict';

    var tip = null;

    function layer() {
        if (! tip) {
            tip = document.createElement('div');
            tip.className = 'suite-tip';
            document.body.appendChild(tip);
        }

        return tip;
    }

    function show(el) {
        var label = el.getAttribute('data-tip');

        if (! label) {
            return;
        }

        var box = layer();
        box.textContent = label;

        var note = el.getAttribute('data-tip-note');

        if (note) {
            var small = document.createElement('small');
            small.textContent = note;
            box.appendChild(small);
        }

        var edge = el.getBoundingClientRect();
        var size = box.getBoundingClientRect();
        var left = edge.right + 10;
        var top = edge.top + edge.height / 2 - size.height / 2;

        if (left + size.width > window.innerWidth - 8) {
            left = Math.max(8, edge.left - size.width - 10);
        }

        top = Math.max(8, Math.min(top, window.innerHeight - size.height - 8));

        box.style.transform = 'translate(' + Math.round(left) + 'px, ' + Math.round(top) + 'px)';
        box.classList.add('is-shown');
    }

    function hide() {
        if (tip) {
            tip.classList.remove('is-shown');
        }
    }

    function entry(target) {
        return target && target.closest ? target.closest('[data-tip]') : null;
    }

    document.addEventListener('pointerover', function (event) {
        var el = entry(event.target);

        if (el) {
            show(el);
        }
    });

    document.addEventListener('pointerout', function (event) {
        var el = entry(event.target);

        if (el && ! (event.relatedTarget && el.contains(event.relatedTarget))) {
            hide();
        }
    });

    document.addEventListener('focusin', function (event) {
        var el = entry(event.target);

        if (el) {
            show(el);
        }
    });

    document.addEventListener('focusout', hide);
    window.addEventListener('scroll', hide, true);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            hide();
        }
    });
})();

/*
 * Two small conveniences over links and forms that already work.
 *
 * A row carries its record's address so the whole line is the target — a desk
 * person scanning twenty invoices should not have to find the three pixels of the
 * one word that is a link. Anything genuinely inside the row (a star, a tickbox, a
 * link of its own) keeps its own click, and a text selection is left alone because
 * dragging over a row to copy from it is not a request to navigate.
 *
 * The second submits a filter the moment it changes. The Apply button stays in the
 * markup for anyone who prefers it and for a browser running without script.
 */
(function () {
    'use strict';

    function rowTarget(event) {
        if (event.target.closest('a, button, input, select, textarea, label, form')) {
            return null;
        }

        if (String(window.getSelection()) !== '') {
            return null;
        }

        return event.target.closest('tr[data-href]');
    }

    document.addEventListener('click', function (event) {
        if (event.button !== undefined && event.button !== 0) {
            return;
        }

        var row = rowTarget(event);

        if (row) {
            window.location.href = row.getAttribute('data-href');
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') {
            return;
        }

        var row = document.activeElement && document.activeElement.closest
            ? document.activeElement.closest('tr[data-href]')
            : null;

        if (row && event.target === row) {
            window.location.href = row.getAttribute('data-href');
        }
    });

    document.addEventListener('change', function (event) {
        var control = event.target;

        if (! control || ! control.matches || ! control.matches('[data-autosubmit]')) {
            return;
        }

        var form = control.form;

        if (form) {
            form.submit();
        }
    });
})();
