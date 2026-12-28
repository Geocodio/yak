import * as Sentry from '@sentry/react';
import { useEffect, useMemo, useState } from 'react';
import { desktopBridge } from '@/lib/desktop';
import { previewTrouble, SLOW_LOAD_MS, type PreviewFrameFailure, type PreviewPageState, type PreviewTroubleData } from './previewTroubleRules';

type Input = {
    /** The app's frame is on screen. */
    isShown: boolean;
    /** Names one load of the frame: another address or a reload starts over. */
    frameKey: string;
    isLoading: boolean;
    /** The page is drawn, though its load event may still wait, as for a slow picture. */
    isPageReady: boolean;
    /** Rises each time a page starts in the frame. */
    startCount: number;
    page: PreviewPageState;
};

/** Why the frame shows no page. A frame that failed looks like a loaded one from outside, so the reasons come from the Mac app and the page itself. */
export function usePreviewTrouble({ isShown, frameKey, isLoading, isPageReady, startCount, page }: Input): { trouble: PreviewTroubleData | null; dismiss: () => void } {
    const [failed, setFailed] = useState<{ frameKey: string; failure: PreviewFrameFailure } | null>(null);
    const [slowKey, setSlowKey] = useState<string | null>(null);
    const [dismissedPage, setDismissedPage] = useState<PreviewPageState>(null);

    useEffect(() => (isShown ? desktopBridge()?.onPreviewFrameFailed?.((failure) => setFailed({ frameKey, failure })) : undefined), [isShown, frameKey]);

    // A page that starts in the frame after all, as after going back, ends the failure. The notes script counts the
    // starts, and the Mac app also sees them on a page without the script.
    useEffect(() => setFailed(null), [startCount]);
    useEffect(() => (isShown ? desktopBridge()?.onPreviewFrameLoaded?.(() => setFailed(null)) : undefined), [isShown]);

    const isWaiting = isShown && isLoading && !isPageReady;

    useEffect(() => {
        if (!isWaiting) {
            return;
        }

        const timer = window.setTimeout(() => setSlowKey(frameKey), SLOW_LOAD_MS);

        return () => window.clearTimeout(timer);
    }, [isWaiting, frameKey]);

    const failure = failed?.frameKey === frameKey ? failed.failure : null;
    const isSlow = isWaiting && slowKey === frameKey;
    const trouble = useMemo(() => (isShown ? previewTrouble({ failure, page: page === dismissedPage ? null : page, isSlow }) : null), [isShown, failure, page, dismissedPage, isSlow]);

    // Reports what people meet, so that the common causes can be fixed. Never the address: it names a private preview.
    const kind = isShown && failure === null && page?.kind === 'unreachable' ? 'unreachable' : (trouble?.kind ?? null);
    const reason = failure?.reason ?? null;

    useEffect(() => {
        if (kind !== null) {
            Sentry.captureMessage(`Preview did not show: ${kind}`, { level: 'warning', tags: { preview_trouble: kind, ...(reason === null ? {} : { preview_error: reason }) } });
        }
    }, [kind, reason, frameKey]);

    const dismiss = () => {
        setDismissedPage(page);
        setSlowKey(null);
    };

    return { trouble, dismiss };
}
