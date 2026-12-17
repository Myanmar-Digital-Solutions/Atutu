/**
 * Jump anywhere in the console without hunting the sidebar.
 *
 * Open with Cmd/Ctrl+K (or "/"), type a screen name, Enter to go. Arrows move,
 * Alt+P or the star pins a screen, and the six screens you opened last sort to the
 * top of an empty search. Pins and recents live in this browser's localStorage and
 * are redrawn at the top of the sidebar, so nothing about them touches the account.
 */
(function () {
    'use strict';

    var PIN_KEY = 'atutu.admin.pins';
    var RECENT_KEY = 'atutu.admin.recent';

    // The index is the whole console, not just the sidebar, so an empty search shows
    // the head of the list and asks for a letter rather than rendering a phone book.
    var SHOWN = 80;

    var STAR = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" '
        + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        + '<path d="m12 4 2.3 4.9 5.2.7-3.9 3.7 1 5.3-4.6-2.6-4.6 2.6 1-5.3L4.5 9.6l5.2-.7L12 4Z"/></svg>';

    var shell = document.querySelector('[data-palette]');
    var source = document.querySelector('[data-admin-nav]');

    if (!shell || !source) {
        return;
    }

    var items = [];

    try {
        items = JSON.parse(source.textContent) || [];
    } catch (error) {
        items = [];
    }

    var box = shell.querySelector('.palette-box');
    var input = shell.querySelector('[data-palette-input]');
    var list = shell.querySelector('[data-palette-list]');
    var opener = null;
    var rows = [];
    var cursor = 0;

    function read(key) {
        try {
            var held = JSON.parse(localStorage.getItem(key));

            return Array.isArray(held) ? held : [];
        } catch (error) {
            return [];
        }
    }

    function save(key, value) {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch (error) {
            // Private mode or a full quota: the palette still works without memory.
        }
    }

    function pins() {
        return read(PIN_KEY);
    }

    function recents() {
        return read(RECENT_KEY);
    }

    function pathOf(href) {
        var probe = document.createElement('a');
        probe.href = href;

        return probe.pathname;
    }

    function isCurrent(href) {
        return pathOf(href) === window.location.pathname;
    }

    function noteVisit() {
        var held = recents().filter(function (path) {
            return path !== window.location.pathname;
        });

        held.unshift(window.location.pathname);

        save(RECENT_KEY, held.slice(0, 6));
    }

    function isPinned(href) {
        return pins().indexOf(pathOf(href)) !== -1;
    }

    function togglePin(href) {
        var held = pins();
        var path = pathOf(href);
        var at = held.indexOf(path);

        if (at === -1) {
            held.push(path);
        } else {
            held.splice(at, 1);
        }

        save(PIN_KEY, held);
        paintPins();
    }

    function isCurrent(href) {
        return pathOf(href) === window.location.pathname;
    }

    function paintPins() {
        var strip = document.querySelector('[data-pinned-nav]');

        if (!strip) {
            return;
        }

        strip.textContent = '';

        var held = [];

        pins().forEach(function (path) {
            items.forEach(function (item) {
                if (pathOf(item.href) === path) {
                    held.push(item);
                }
            });
        });

        strip.hidden = held.length === 0;

        if (held.length === 0) {
            return;
        }

        var label = document.createElement('span');
        label.className = 'nav-label';
        label.textContent = 'Pinned';
        strip.appendChild(label);

        held.forEach(function (item) {
            var link = document.createElement('a');
            link.href = item.href;
            link.className = 'nav-link' + (isCurrent(item.href) ? ' is-active' : '');
            link.innerHTML = STAR + '<span></span>';
            link.querySelector('span').textContent = item.label;
            strip.appendChild(link);
        });
    }

    // Tiered so a 285-screen index still puts the screen you meant on top: a label
    // you are typing beats the tail of a "Owner · Sub" label, which beats the section
    // name. Ties keep sidebar order, so results stay predictable rather than fuzzy.
    function score(item, query) {
        if (query === '') {
            return 0;
        }

        var label = item.label.toLowerCase();
        var group = item.group.toLowerCase();
        var name = label.split(' · ').pop();

        if (label.indexOf(query) === 0) {
            return 500;
        }

        if (name.indexOf(query) === 0) {
            return 400;
        }

        if (label.indexOf(query) !== -1) {
            return 300;
        }

        if (group.indexOf(query) === 0) {
            return 200;
        }

        return group.indexOf(query) !== -1 ? 100 : 0;
    }

    function visible() {
        return Math.min(rows.length, SHOWN);
    }

    function paint() {
        list.textContent = '';

        if (rows.length === 0) {
            var empty = document.createElement('li');
            empty.className = 'palette-empty';
            empty.textContent = 'No screen matches that.';
            list.appendChild(empty);
            cursor = -1;

            return;
        }

        rows.slice(0, visible()).forEach(function (row, index) {
            var option = document.createElement('li');
            option.className = 'palette-row' + (index === cursor ? ' is-active' : '');
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', index === cursor ? 'true' : 'false');

            var link = document.createElement('a');
            link.href = row.item.href;
            link.className = 'palette-link';
            link.textContent = row.item.label;

            var group = document.createElement('span');
            group.className = 'palette-group';
            group.textContent = row.item.group;

            var star = document.createElement('button');
            star.type = 'button';
            star.className = 'palette-pin' + (row.pinned ? ' is-pinned' : '');
            star.innerHTML = STAR;
            star.setAttribute('aria-label', (row.pinned ? 'Unpin ' : 'Pin ') + row.item.label);
            star.setAttribute('data-pin', pathOf(row.item.href));

            option.appendChild(link);
            option.appendChild(group);
            option.appendChild(star);
            list.appendChild(option);
        });

        if (rows.length > visible()) {
            var more = document.createElement('li');
            more.className = 'palette-more';
            more.textContent = '+' + (rows.length - visible()) + ' more — keep typing';
            list.appendChild(more);
        }
    }

    function search() {
        var query = (input.value || '').trim().toLowerCase();
        var pinned = pins();
        var recent = recents();

        rows = items
            .map(function (item, at) {
                var path = pathOf(item.href);

                return {
                    item: item,
                    order: at,
                    rank: score(item, query),
                    pinned: pinned.indexOf(path) !== -1,
                    recent: recent.indexOf(path),
                };
            })
            .filter(function (row) {
                return query === '' || row.rank > 0;
            })
            .sort(function (a, b) {
                if (a.rank !== b.rank) {
                    return b.rank - a.rank;
                }

                if (a.pinned !== b.pinned) {
                    return a.pinned ? -1 : 1;
                }

                if (a.recent !== b.recent) {
                    if (a.recent === -1) {
                        return 1;
                    }

                    if (b.recent === -1) {
                        return -1;
                    }

                    return a.recent - b.recent;
                }

                return a.order - b.order;
            });

        if (cursor >= visible()) {
            cursor = rows.length === 0 ? -1 : 0;
        }

        paint();
    }

    function focusRow(at) {
        var children = list.querySelectorAll('.palette-row');

        if (children.length === 0 || at < 0 || at >= children.length) {
            return;
        }

        var previous = children[cursor];

        if (previous) {
            previous.classList.remove('is-active');
            previous.setAttribute('aria-selected', 'false');
        }

        cursor = at;
        children[cursor].classList.add('is-active');
        children[cursor].setAttribute('aria-selected', 'true');
        children[cursor].scrollIntoView({ block: 'nearest' });
    }

    function move(step) {
        if (rows.length === 0) {
            return;
        }

        var last = visible() - 1;
        var next = cursor + step;

        if (next < 0) {
            next = last;
        }

        if (next > last) {
            next = 0;
        }

        focusRow(next);
    }

    function open(trigger) {
        opener = trigger && trigger.focus ? trigger : document.activeElement;
        shell.hidden = false;
        document.body.classList.add('has-palette');
        input.value = '';
        cursor = 0;
        search();
        input.focus();
    }

    function close() {
        shell.hidden = true;
        document.body.classList.remove('has-palette');

        if (opener && typeof opener.focus === 'function') {
            opener.focus();
        }
    }

    document.addEventListener('keydown', function (event) {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();

            if (shell.hidden) {
                open(event.target);
            } else {
                close();
            }

            return;
        }

        if (shell.hidden) {
            var field = document.activeElement || document.body;

            if (event.key === '/' && !field.closest('input, textarea, select, [contenteditable]')) {
                event.preventDefault();
                open(field);
            }

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            close();
        } else if (event.key === 'ArrowDown') {
            event.preventDefault();
            move(1);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            move(-1);
        } else if (event.key === 'Tab') {
            var held = document.activeElement || document.body;
            var inside = box.contains(held) ? held : null;

            if (!inside) {
                event.preventDefault();
                input.focus();

                return;
            }

            var focusable = box.querySelectorAll('input, a[href], button');
            var first = focusable[0];
            var last = focusable[focusable.length - 1];

            if ((event.shiftKey && held === first) || (!event.shiftKey && held === last)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        } else if (event.key === 'Enter') {
            // Enter on a focused star belongs to the star, not to the highlighted row.
            if ((document.activeElement || document.body).closest('[data-pin]')) {
                return;
            }

            var chosen = rows[cursor];

            if (chosen) {
                event.preventDefault();
                window.location.href = chosen.item.href;
            }
        } else if (event.altKey && event.key.toLowerCase() === 'p') {
            var aimed = rows[cursor];

            if (aimed) {
                event.preventDefault();
                togglePin(aimed.item.href);
                search();
            }
        }
    });

    input.addEventListener('input', function () {
        cursor = 0;
        search();
    });

    list.addEventListener('click', function (event) {
        var star = event.target.closest('[data-pin]');

        if (star) {
            event.preventDefault();
            togglePin(star.getAttribute('data-pin'));
            search();

            return;
        }

        var link = event.target.closest('.palette-link');

        if (link) {
            event.preventDefault();
            window.location.href = link.getAttribute('href');
        }
    });

    list.addEventListener('mousemove', function (event) {
        var row = event.target.closest('.palette-row');

        if (!row) {
            return;
        }

        focusRow(Array.prototype.indexOf.call(list.querySelectorAll('.palette-row'), row));
    });

    shell.addEventListener('mousedown', function (event) {
        if (event.target === shell) {
            close();
        }
    });

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-palette-open]');

        if (trigger) {
            event.preventDefault();
            open(trigger);
        }
    });

    noteVisit();
    paintPins();
})();
