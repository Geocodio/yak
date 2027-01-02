import '@/lib/initialFragment';
import { createInertiaApp, router } from '@inertiajs/react';
import { pageAfterProxyBounce } from '@/lib/proxyBounce';
import { toast } from '@geocodio/console-ui';
import { createRoot } from 'react-dom/client';
import { ComponentType, StrictMode } from 'react';
import { healStandaloneViewport } from '@/lib/healStandaloneViewport';
import { installReceiver, isEmbedActive } from '@/embed/bridge';
import { keepOutbox } from '@/threads/outbox/useOutbox';
import type { SharedProps } from '@/types/shared';
import * as Sentry from '@sentry/react';
import { desktopBridge } from '@/lib/desktop';
import { INERTIA_NEVER_STARTS_THE_BAR_MS, startProgressBarForShownVisits } from '@/lib/progressBar';
import { installPointerFocus } from '@/lib/pointerFocus';
import { installKeyboardOffset } from '@/lib/useKeyboardOffset';
import { initSentry } from '@/lib/sentry';
import { installTabSleep } from '@/lib/tabSleep';
import { registerServiceWorker } from '@/pwa/registerServiceWorker';
import { noteNewVersion, takeReloadedForVersion } from '@/lib/useNewVersion';
import { noteYakUpdating } from '@/lib/yakUpdating';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import { installPaneWindow } from '@/threads/window/installPaneWindow';
import { startLook } from '@/look/lookStore';
import { dropLostLoadAhead, failOpening, installThreadOpening, visitOptions } from '@/threads/openThread';

const appName = 'Yak';

initSentry();

const pages = import.meta.glob<{ default: ComponentType }>('./pages/**/*.tsx');

router.on('httpException', (event) => {
    const status = event.detail.response.status;

    // An error answer that is a Yak page of its own, such as a private thread, is shown as that page.
    if (event.detail.response.headers['x-inertia'] !== undefined) {
        return;
    }

    // Caddy says that the deploy replaces Yak right now: one card tells it, not an error for every request.
    if (event.detail.response.headers['x-yak-updating'] !== undefined) {
        noteYakUpdating();
        failOpening();

        return false;
    }

    if (status === 419 && !isEmbedActive()) {
        toast.error('Your session expired. Reloading…');
        window.location.reload();

        return;
    }

    // The page of the thread that did not load says so itself, with Retry.
    if (failOpening()) {
        return false;
    }

    if (status === 403) {
        toast.error('You are not allowed to do that.');

        return false;
    }

    if (status >= 500) {
        toast.error('Something went wrong on the server.');

        return false;
    }

    // The phone's web view has no way to close Inertia's error page, so the embed never shows it. An ended session
    // (401, 419) is the bridge's to report to the app.
    if (isEmbedActive() && status !== 401 && status !== 419) {
        toast.error('That did not work. Try again.');

        return false;
    }

    return undefined;
});

// Inertia drops a reload in the background that meets a new version of Yak, so the page would stop updating live.
// The new version card asks the person to reload instead. The side panel's frame leaves it to the page around it.
takeReloadedForVersion();
// The page a person last asked for (a background reload asks for none), for a reload that a preview proxy bent to an internal endpoint.
let requestedPage: URL | null = null;
router.on('start', (event) => {
    requestedPage = event.detail.visit.async ? null : event.detail.visit.url;
});

router.on('location', (event) => {
    const bounce = pageAfterProxyBounce(event.detail.url, requestedPage, new URL(window.location.href));

    if (bounce !== 'leave') {
        event.preventDefault();

        if (bounce !== 'skip') {
            window.location.href = bounce.href;
        }

        return;
    }

    if (event.detail.versionChange && !isPanelFrameUrl(window.location.href)) {
        noteNewVersion();
    }
});

router.on('networkError', (event) => {
    if (dropLostLoadAhead(event.detail.error) || failOpening()) {
        return false;
    }

    toast.error('Could not reach the server. Check your connection and try again.');

    return false;
});

/**
 * The last GET visit that a person started. Validation errors on a form
 * submit are rendered inline by `useForm`, but a GET visit -- a filter, a
 * sort, a period switch -- has no form to render them, so without this the
 * request silently bounces back and the control looks dead. A reload in the
 * background (deferred data, a poll) repeats the errors of the last submit and
 * stays quiet.
 */
let lastGetVisitId: string | null = null;

router.on('before', (event) => {
    if (!event.detail.visit.async && event.detail.visit.method === 'get') {
        lastGetVisitId = event.detail.visit.id;
    }
});

router.on('error', (event) => {
    if (event.detail.visitId !== lastGetVisitId) {
        return;
    }

    const message = Object.values(event.detail.errors ?? {}).flat()[0];

    if (typeof message === 'string' && message !== '') {
        toast.error(message);
    }
});

installPaneWindow();
installThreadOpening();
healStandaloneViewport();
installKeyboardOffset();
installPointerFocus();
if (desktopBridge() !== null) {
    installTabSleep();
}
// The iPhone app's web view takes push natively, and the Mac app's window has no service worker to use; a service worker there would only cache nothing for nobody.
if (!/YakApp\/|YakDesktop\//.test(navigator.userAgent)) {
    if (document.readyState === 'complete') {
        void registerServiceWorker();
    } else {
        window.addEventListener('load', () => void registerServiceWorker(), { once: true });
    }
}

startProgressBarForShownVisits();

createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    resolve: (name) => pages[`./pages/${name}.tsx`]().then((module) => module.default),
    setup({ el, App, props }) {
        // Only the phone's web view has an app to hear from; other sessions get no receiver at all.
        const { embed, auth } = props.initialPage.props as Partial<SharedProps>;

        if (embed) {
            installReceiver();
        } else if (auth?.user) {
            keepOutbox(auth.user.id);
        }

        startLook(props.initialPage);

        // The code of the thread page is the largest of the app: it loads while the browser is idle, not at the first click.
        if (props.initialPage.props.threadList) {
            // Safari has no idle callback.
            (window.requestIdleCallback ?? window.setTimeout)(() => {
                void pages['./pages/Threads/Opening.tsx']();
                void pages['./pages/Threads/Show.tsx']();
            });
        }

        createRoot(el, {
            onUncaughtError: Sentry.reactErrorHandler(),
            onCaughtError: Sentry.reactErrorHandler(),
            onRecoverableError: Sentry.reactErrorHandler(),
        }).render(
            <StrictMode>
                <App {...props} />
            </StrictMode>,
        );
    },
    defaults: { visitOptions },
    // A look with another theme sets `--loading-bar` to its accent.
    progress: { color: 'var(--loading-bar, #c4643a)', delay: INERTIA_NEVER_STARTS_THE_BAR_MS },
});
