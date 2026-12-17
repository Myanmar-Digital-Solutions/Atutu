/*
 * Light / dark / auto for the admin console.
 *
 * It is loaded from <head> without defer on purpose: the theme attribute has
 * to exist before admin.css paints, otherwise the shell flashes light.
 */
(function () {
    'use strict';

    var KEY = 'atutu.admin.theme';
    var MODES = ['light', 'dark', 'auto'];
    var root = document.documentElement;
    var prefersDark = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function preference() {
        var saved = null;

        try {
            saved = window.localStorage.getItem(KEY);
        } catch (error) {
            saved = null;
        }

        return MODES.indexOf(saved) === -1 ? 'auto' : saved;
    }

    function resolve(mode) {
        if (mode !== 'auto') {
            return mode;
        }

        return prefersDark && prefersDark.matches ? 'dark' : 'light';
    }

    function paint() {
        var mode = preference();
        var buttons = document.querySelectorAll('[data-theme-choice]');

        root.setAttribute('data-theme', resolve(mode));
        root.setAttribute('data-theme-preference', mode);

        for (var i = 0; i < buttons.length; i += 1) {
            var active = buttons[i].getAttribute('data-theme-choice') === mode;

            buttons[i].classList.toggle('is-active', active);
            buttons[i].setAttribute('aria-pressed', active ? 'true' : 'false');
        }
    }

    function choose(mode) {
        if (MODES.indexOf(mode) === -1) {
            return;
        }

        try {
            window.localStorage.setItem(KEY, mode);
        } catch (error) {
            // Private browsing: the switch still works for this page view.
        }

        paint();
    }

    function bind() {
        var group = document.querySelector('[data-theme-switch]');

        if (group) {
            group.addEventListener('click', function (event) {
                var button = event.target.closest ? event.target.closest('[data-theme-choice]') : null;

                if (button && group.contains(button)) {
                    choose(button.getAttribute('data-theme-choice'));
                }
            });
        }

        paint();
    }

    if (prefersDark) {
        if (prefersDark.addEventListener) {
            prefersDark.addEventListener('change', paint);
        } else if (prefersDark.addListener) {
            prefersDark.addListener(paint);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }

    paint();
})();
