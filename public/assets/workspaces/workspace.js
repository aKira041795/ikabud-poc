/* Kernel Workspaces — small progressive enhancements shared by the workspace screens. */
(function () {
    'use strict';

    function enhanceLogin() {
        var password = document.getElementById('ws-password');
        var toggle = document.querySelector('.ws-password-toggle');

        if (password && toggle) {
            toggle.addEventListener('click', function () {
                var showing = password.type === 'text';
                password.type = showing ? 'password' : 'text';
                toggle.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
                toggle.setAttribute('aria-pressed', showing ? 'false' : 'true');
            });
        }

        var form = document.querySelector('.ws-login-form');
        if (form) {
            form.addEventListener('submit', function () {
                var submit = form.querySelector('button[type="submit"]');
                if (submit) {
                    submit.disabled = true;
                    submit.textContent = 'Signing in…';
                }
            });
        }
    }

    enhanceLogin();

    /* Pointer-following accent spotlight on the application tiles (progressive enhancement;
       the CSS falls back to the top-right corner when no pointer has visited the tile). */
    function enhanceTiles() {
        var tiles = document.querySelectorAll('.ws-tile');
        Array.prototype.forEach.call(tiles, function (tile) {
            tile.addEventListener('pointermove', function (event) {
                var rect = tile.getBoundingClientRect();
                tile.style.setProperty('--tile-x', Math.round(event.clientX - rect.left) + 'px');
                tile.style.setProperty('--tile-y', Math.round(event.clientY - rect.top) + 'px');
            });
            tile.addEventListener('pointerleave', function () {
                tile.style.removeProperty('--tile-x');
                tile.style.removeProperty('--tile-y');
            });
        });
    }

    enhanceTiles();

    /* Colour scheme toggle: dark "Command Center" <-> light "Daylight". theme-boot.js applies
       the saved choice before first paint; this wires the header button and persists changes. */
    function enhanceThemeToggle() {
        var root = document.documentElement;
        var toggle = document.getElementById('ws-theme-toggle');
        if (!toggle) {
            return;
        }
        var text = toggle.querySelector('.ws-theme-text');

        function current() {
            return root.getAttribute('data-ws-theme') === 'light' ? 'light' : 'dark';
        }

        function sync() {
            var target = current() === 'light' ? 'dark' : 'light';
            var label = 'Switch to ' + target + ' scheme';
            if (text) {
                text.textContent = target === 'light' ? 'Light' : 'Dark';
            }
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
        }

        toggle.addEventListener('click', function () {
            var next = current() === 'light' ? 'dark' : 'light';
            root.setAttribute('data-ws-theme', next);
            try {
                localStorage.setItem('WS_THEME', next);
            } catch (e) {
                /* storage blocked: the choice lives for this page only */
            }
            sync();
        });
        sync();
    }

    enhanceThemeToggle();

    /* The pass-through worker never caches responses, preventing launcher HTML from being
       served across administrators. Registration remains best-effort on plain HTTP. */
    if ('serviceWorker' in navigator) {
        var base = (document.body && document.body.getAttribute('data-ws-base')) || '';
        var scope = base + '/workspaces';
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(scope + '/sw.js', { scope: scope }).catch(function () {
                /* Browser shortcut installation still uses the manifest and touch icon. */
            });
        });
    }
})();
