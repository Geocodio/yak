import { Button } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { LaptopMinimal } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    browserStorage,
    decideMacAppOffer,
    isStayingInTab,
    macAppAddress,
    readMacAppChoice,
    saveMacAppChoice,
    stayInTab,
    type MacAppOffer,
} from '@/lib/openInMacApp';
import type { SharedProps } from '@/types/shared';

/** Acted on once per page load: a later Inertia visit in the same tab is the person working, not arriving. */
let hasActedThisLoad = false;

function navigationType(): string | null {
    const entry = performance.getEntriesByType?.('navigation')[0] as PerformanceNavigationTiming | undefined;

    return entry?.type ?? null;
}

function handToMacApp(): void {
    window.location.href = macAppAddress(window.location.href);
}

/**
 * A page opened in a browser on a Mac, by a person with the Mac app, asks once whether links to Yak should open in the
 * app. After "Open in app" every page that arrives in this browser hands itself to the app and leaves a "Continue in
 * browser" page behind.
 */
export function OpenInMacApp() {
    const { props } = usePage<SharedProps>();
    const [state, setState] = useState<MacAppOffer>('none');

    useEffect(() => {
        // StrictMode runs this twice and a visit may mount the layout again; only the first run of a load acts.
        if (hasActedThisLoad) {
            return;
        }

        hasActedThisLoad = true;
        const offer = decideMacAppOffer({
            hasMacApp: props.hasMacApp === true,
            userAgent: navigator.userAgent,
            navigationType: navigationType(),
            choice: readMacAppChoice(browserStorage('localStorage')),
            isStayingInTab: isStayingInTab(browserStorage('sessionStorage')),
        });

        if (offer === 'open') {
            handToMacApp();
        }

        setState(offer);
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- acts once per page load
    }, []);

    if (state === 'ask') {
        return (
            <div role="dialog" aria-labelledby="open-in-mac-app-title" data-testid="open-in-mac-app-ask" className="fixed right-6 bottom-6 z-[60] flex w-[360px] flex-col gap-3 rounded-xl border border-hair bg-panel p-4 text-body shadow-overlay max-sm:inset-x-3 max-sm:w-auto">
                <div className="flex items-start gap-3">
                    <span aria-hidden="true" className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-text">
                        <LaptopMinimal className="size-[17px]" />
                    </span>
                    <div className="flex min-w-0 flex-col gap-[3px] pt-px">
                        <span id="open-in-mac-app-title" className="text-sm leading-[1.35] font-semibold">
                            Open links in the Yak app?
                        </span>
                        <span className="text-[13px] leading-normal text-muted">Links to Yak in this browser will open in the Mac app instead. You can change this in Settings, Devices.</span>
                    </div>
                </div>
                <div className="flex justify-end gap-2">
                    <Button
                        variant="tertiary"
                        data-testid="open-in-mac-app-stay"
                        className="h-[34px] px-3"
                        onClick={() => {
                            saveMacAppChoice(browserStorage('localStorage'), 'browser');
                            setState('none');
                        }}
                    >
                        Stay in browser
                    </Button>
                    <Button
                        variant="primary"
                        data-testid="open-in-mac-app-open"
                        className="h-[34px]"
                        onClick={() => {
                            saveMacAppChoice(browserStorage('localStorage'), 'app');
                            handToMacApp();
                            setState('open');
                        }}
                    >
                        Open in app
                    </Button>
                </div>
            </div>
        );
    }

    if (state === 'open') {
        return (
            <div data-testid="open-in-mac-app-opened" className="fixed inset-0 z-[70] flex items-center justify-center bg-app p-6">
                <div className="flex max-w-sm flex-col items-center gap-3 text-center">
                    <span aria-hidden="true" className="flex size-11 items-center justify-center rounded-xl bg-accent-soft text-accent-text">
                        <LaptopMinimal className="size-6" />
                    </span>
                    <h1 className="text-lg font-semibold text-body">Opened in the Yak app</h1>
                    <p className="text-sm text-muted">This page is open in the Mac app. You can close this tab.</p>
                    <div className="mt-2 flex gap-2">
                        <Button variant="secondary" data-testid="open-in-mac-app-again" onClick={handToMacApp}>
                            Open again
                        </Button>
                        <Button
                            variant="primary"
                            data-testid="open-in-mac-app-continue"
                            onClick={() => {
                                stayInTab(browserStorage('sessionStorage'));
                                setState('none');
                            }}
                        >
                            Continue in browser
                        </Button>
                    </div>
                    <button
                        type="button"
                        data-testid="open-in-mac-app-always-browser"
                        className="mt-1 text-xs text-muted underline-offset-[3px] hover:text-body hover:underline"
                        onClick={() => {
                            saveMacAppChoice(browserStorage('localStorage'), 'browser');
                            setState('none');
                        }}
                    >
                        Always use the browser
                    </button>
                </div>
            </div>
        );
    }

    return null;
}
