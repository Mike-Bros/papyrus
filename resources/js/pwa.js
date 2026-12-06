/**
 * PWA install affordance and service worker registration.
 *
 * The service worker caches public static assets and the offline page only. It
 * never caches an authenticated page, so a shared browser profile cannot show
 * one reader's library to the next.
 */

const INSTALL_SECTION = '[data-pwa-install-section]';
const INSTALL_BUTTON = '[data-pwa-install]';
const INSTALL_STATUS = '[data-pwa-install-status]';

let deferredPrompt = null;

function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true;
}

function isIos() {
    return /iPad|iPhone|iPod/.test(window.navigator.userAgent)
        || (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1);
}

function statusFor(section) {
    if (isStandalone()) {
        return section.dataset.messageInstalled || '';
    }

    if (deferredPrompt) {
        return '';
    }

    return isIos()
        ? (section.dataset.messageIos || '')
        : (section.dataset.messageUnavailable || '');
}

function syncInstallSections() {
    document.querySelectorAll(INSTALL_SECTION).forEach((section) => {
        const button = section.querySelector(INSTALL_BUTTON);
        const status = section.querySelector(INSTALL_STATUS);

        if (!button) {
            return;
        }

        const canPrompt = deferredPrompt !== null && !isStandalone();

        button.hidden = !canPrompt;

        if (status) {
            status.textContent = statusFor(section);
        }

        if (canPrompt) {
            button.onclick = async () => {
                if (!deferredPrompt) {
                    return;
                }

                const prompt = deferredPrompt;
                deferredPrompt = null;

                try {
                    prompt.prompt();
                    await prompt.userChoice;
                } finally {
                    syncInstallSections();
                }
            };
        } else {
            button.onclick = null;
        }
    });
}

function registerServiceWorker() {
    if (!('serviceWorker' in navigator) || !window.isSecureContext) {
        return;
    }

    const version = document.querySelector('meta[name="app-version"]')?.content || 'dev';
    const build = document.querySelector('meta[name="app-build"]')?.content || 'dev';

    window.addEventListener('load', () => {
        navigator.serviceWorker.register(
            `/sw.js?v=${encodeURIComponent(version)}-${encodeURIComponent(build)}`,
            { scope: '/' },
        ).catch(() => {
            // A browser that refuses the worker still has the full app. The
            // install section explains the browser's own install command.
        });
    });
}

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferredPrompt = event;
    syncInstallSections();
});

window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    syncInstallSections();
});

document.addEventListener('DOMContentLoaded', syncInstallSections);
document.addEventListener('livewire:navigated', syncInstallSections);

registerServiceWorker();
syncInstallSections();
