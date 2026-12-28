import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { AlertTriangle, Ban } from 'lucide-react';
import { useState } from 'react';
import { desktopBridge } from '@/lib/desktop';
import { store as storeMessage } from '@/routes/threads/messages';
import { PreviewCard } from './PreviewStateCard';
import { emptyPageMessage, shownPagePath, type PreviewTroubleData } from './previewTroubleRules';

type Props = {
    trouble: PreviewTroubleData;
    threadId: string;
    canDrive: boolean;
    /** The framed address, for a tab of its own. */
    address: string;
    path: string;
    onReload: () => void;
    onDismiss: () => void;
};

const spinner = <span className="h-3.5 w-3.5 animate-spin rounded-pill border-2 border-hair border-t-info motion-reduce:animate-none" aria-hidden="true" />;

/** Says why the frame shows no page. A page that is only slow may be partly drawn already, so its card leaves the frame in sight. */
export function PreviewTrouble({ trouble, threadId, canDrive, address, path, onReload, onDismiss }: Props) {
    const [isAsking, setIsAsking] = useState(false);
    const openTab = () => window.open(address, '_blank', 'noopener');
    const openLabel = desktopBridge() === null ? 'Open in a new tab' : 'Open in a Yak tab';
    const reload = (
        <Button variant="secondary" onClick={onReload} data-testid="preview-trouble-reload">
            Reload
        </Button>
    );

    if (trouble.kind === 'slow') {
        return (
            <div className="absolute inset-x-0 top-0" role="status" data-testid="preview-trouble" data-kind="slow">
                <PreviewCard testId="preview-trouble-card" isCompact icon={spinner} title="Waiting for the app to answer" subtitle="The page has not finished loading after 10 seconds. It shows here as soon as it does.">
                    <div className="flex flex-wrap gap-2">
                        {reload}
                        <Button variant="secondary" onClick={openTab} data-testid="preview-trouble-open">
                            {openLabel}
                        </Button>
                        <Button variant="secondary" onClick={onDismiss} data-testid="preview-trouble-dismiss">
                            Dismiss
                        </Button>
                    </div>
                </PreviewCard>
            </div>
        );
    }

    const askYak = () =>
        router.post(
            storeMessage.url(threadId),
            { message: emptyPageMessage(path, trouble.kind === 'empty' ? trouble.error : null) },
            { preserveScroll: true, onStart: () => setIsAsking(true), onSuccess: onDismiss, onFinish: () => setIsAsking(false) },
        );

    return (
        <div className="absolute inset-0 flex bg-app" role="alert" data-testid="preview-trouble" data-kind={trouble.kind}>
            {trouble.kind === 'refused' ? (
                <PreviewCard
                    testId="preview-trouble-card"
                    icon={<Ban size={16} />}
                    title={`${trouble.host} does not allow this`}
                    subtitle="That site refuses to be shown inside another page. If it is a sign-in page, open the preview in its own tab and sign in there. Then come back and reload."
                >
                    <div className="flex flex-wrap gap-2">
                        <Button variant="primary" onClick={openTab} data-testid="preview-trouble-open">
                            {openLabel}
                        </Button>
                        {reload}
                    </div>
                </PreviewCard>
            ) : trouble.kind === 'failed' ? (
                <PreviewCard testId="preview-trouble-card" icon={<AlertTriangle size={16} className="text-fail" />} title="The preview could not load" subtitle={`The connection to ${trouble.host} failed.`}>
                    <ErrorText text={trouble.reason} />
                    <div className="flex flex-wrap gap-2">
                        <Button variant="primary" onClick={onReload} data-testid="preview-trouble-reload">
                            Try again
                        </Button>
                        <Button variant="secondary" onClick={openTab} data-testid="preview-trouble-open">
                            {openLabel}
                        </Button>
                    </div>
                </PreviewCard>
            ) : (
                <PreviewCard
                    testId="preview-trouble-card"
                    icon={<AlertTriangle size={16} className="text-fail" />}
                    title="The app shows an empty page"
                    subtitle={`The page ${shownPagePath(path)} loaded, but nothing is on it.${trouble.error === null ? '' : ' This is the first error in it:'}`}
                >
                    {trouble.error !== null && <ErrorText text={trouble.error} />}
                    <div className="flex flex-wrap gap-2">
                        {canDrive && (
                            <Button variant="primary" pending={isAsking} onClick={askYak} data-testid="preview-trouble-ask">
                                Ask Yak to fix it
                            </Button>
                        )}
                        {reload}
                        <Button variant="secondary" onClick={onDismiss} data-testid="preview-trouble-dismiss">
                            Show the page anyway
                        </Button>
                    </div>
                </PreviewCard>
            )}
        </div>
    );
}

function ErrorText({ text }: { text: string }) {
    return (
        <pre className="max-h-40 overflow-auto rounded-chip border border-hair bg-app p-2 font-mono text-[11.5px] leading-5 break-words whitespace-pre-wrap text-body" data-testid="preview-trouble-error">
            {text}
        </pre>
    );
}
