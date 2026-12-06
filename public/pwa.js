'use strict';
(() => {
    const basePath = /^\/beta(?:\/|$)/.test(window.location?.pathname || '') ? '/beta' : '';
    const button = document.getElementById('install-app');
    const dialog = document.getElementById('install-dialog');
    const message = document.getElementById('install-message');
    const standalone = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    let pending = null;
    let workerStatus = window.isSecureContext ? 'Not supported by this browser' : 'Blocked: HTTPS is not trusted';
    const diagnostic = document.getElementById('install-diagnostics');
    function updateDiagnostics() {
        if (diagnostic) diagnostic.textContent = [
            'Secure context: ' + (window.isSecureContext ? 'yes' : 'no'),
            'Service worker: ' + workerStatus,
            'Browser install prompt: ' + (pending ? 'available' : 'not currently available'),
            'Standalone display: ' + (standalone() ? 'yes' : 'no')
        ].join('\n');
    }
    button.hidden = standalone();
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        pending = event;
        updateDiagnostics();
        button.hidden = standalone();
    });
    window.addEventListener('appinstalled', () => { pending = null; button.hidden = true; if (dialog.open) dialog.close(); });
    button.addEventListener('click', async () => {
        if (pending) {
            const event = pending;
            pending = null;
            try {
                await event.prompt();
                const choice = await event.userChoice;
                if (choice.outcome === 'accepted') button.hidden = true;
                return;
            } catch (_) { /* Show browser instructions instead. */ }
        }
        message.textContent = !window.isSecureContext
            ? 'Installation requires a trusted HTTPS connection. Open Climate Gateway using its HTTPS address and resolve any certificate warnings.'
            : /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
                ? 'Open the Share menu in Safari and select Add to Home Screen.'
                : 'Open your browser menu and select Install app or Add to Home screen. If only a shortcut is offered, check HTTPS certificate trust and browser support.';
        updateDiagnostics();
        if (!dialog.open) dialog.showModal();
    });
    if (window.isSecureContext && 'serviceWorker' in navigator) {
        workerStatus = 'Registering';
        navigator.serviceWorker.register(basePath + '/sw.js', {scope: basePath + '/', updateViaCache: 'none'}).then(registration => {
            workerStatus = registration?.active ? 'Active' : 'Registered; activation pending';
            updateDiagnostics();
            navigator.serviceWorker.ready?.then(() => { workerStatus = 'Active'; updateDiagnostics(); });
        }).catch(error => {
            workerStatus = 'Registration failed (' + (error?.name || 'unknown error') + ')';
            updateDiagnostics();
        });
    }
})();
