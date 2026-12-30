/* Kernel Workspaces theme boot: resolve before first paint, never throw. */
(function () {
    var root = document.documentElement;
    var theme = '';
    try {
        var saved = localStorage.getItem('WS_THEME');
        if (saved === 'light' || saved === 'dark') theme = saved;
    } catch (e) {}
    if (!theme) {
        var mode = root.getAttribute('data-ws-scheme-mode');
        if (mode === 'light' || mode === 'dark') theme = mode;
        else if (mode === 'system') {
            try { theme = window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'; }
            catch (e) {}
        }
    }
    if (!theme) {
        var server = root.getAttribute('data-ws-theme');
        theme = server === 'light' ? 'light' : 'dark';
    }
    root.setAttribute('data-ws-theme', theme);
    root.classList.add('ws-js');
})();
