import { Button } from '@geocodio/console-ui';
import { AlertTriangle } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { askWhyMessage, isChanging, isKeyFailure, isTimeout, stateWords, threadClosedWords } from '@/threads/api-requests/responseWords';
import { newMethod as newThread } from '@/routes/threads';
import type { ApiResponseItem } from '@/types/api-requests';
import type { ThreadData, ThreadPreviewState } from '@/types/threads';
import { PreviewCard, PreviewStateCard } from '../PreviewStateCard';
import { isTransitional } from '../previewState';
import { usePreviewStatus } from '../usePreviewStatus';

type Target = { thread: ThreadData; targetThreadId: string; canDrive: boolean };

const askYakToFixKey = 'The test key for the request panel could not be made. Find out why the key command in .yak/preview.yml fails and fix it.';

/** The current time, once a second while `isActive`. */
function useNow(isActive: boolean): number {
    const [nowMs, setNowMs] = useState(() => Date.now());

    useEffect(() => {
        if (!isActive) {
            return;
        }

        setNowMs(Date.now());
        const timer = setInterval(() => setNowMs(Date.now()), 1000);

        return () => clearInterval(timer);
    }, [isActive]);

    return nowMs;
}

const noticeStates: ThreadPreviewState[] = ['not_created', 'not_started', 'create_failed', 'destroyed', 'closed', 'local_machine', 'failing', 'no_manifest', 'invalid_manifest'];

/** The existing card of the preview's state; its status is read from the server only while the card is shown. */
function NoticeCard({ thread, target, canDrive }: { thread: ThreadData; target: ThreadData['preview']['targets'][number]; canDrive: boolean }) {
    const [isSettled, setIsSettled] = useState(false);
    // The hook takes a new object as a new state of the page, so the same state keeps its object.
    const initial = useMemo(() => ({ state: target.state as ThreadPreviewState, url: target.url }), [target.state, target.url]);
    const { status, restoring, requestRestore, requestRetry } = usePreviewStatus(target.threadId, initial, !isSettled);

    // A preview that is ready again needs no card, and nothing here keeps it awake.
    useEffect(() => {
        if (status.state === 'ready') {
            setIsSettled(true);
        }
    }, [status.state]);

    const extra =
        status.state === 'destroyed' ? (
            <p className="text-[12.5px] text-muted">Restoring starts with fresh data, so old ids may not work.</p>
        ) : status.state === 'closed' ? (
            <div className="flex flex-col gap-2">
                <p className="text-[12.5px] text-muted">{threadClosedWords}</p>
                <div>
                    <a href={newThread.url()} className="inline-flex text-[13px] text-accent-text hover:underline">
                        Start a new thread
                    </a>
                </div>
            </div>
        ) : undefined;

    return (
        <PreviewStateCard
            state={status.state}
            threadId={target.threadId}
            preview={thread.preview}
            canDrive={canDrive}
            canRestore={target.canRestore}
            log={status.log}
            error={status.error}
            isRestoring={restoring}
            onRestore={requestRestore}
            onRetry={requestRetry}
            setup={target.threadId === thread.id ? thread.preview.setup : null}
            isCompact
            extra={extra}
        />
    );
}

/** The thread's own state card, for the states where the app cannot answer a request. */
export function ThreadNotice({ thread, targetThreadId, canDrive }: Target) {
    const target = thread.preview.targets.find((candidate) => candidate.threadId === targetThreadId) ?? thread.preview.targets[0];

    return noticeStates.includes(target.state as ThreadPreviewState) ? <NoticeCard key={target.state} thread={thread} target={target} canDrive={canDrive} /> : null;
}

type Props = Target & {
    response: ApiResponseItem;
    /** False where a send cannot go out: a closed thread, a removed sandbox or a person's computer. */
    canSend: boolean;
    onCancel: () => void;
    /** Null while the request this response was sent with is not known. */
    onSendAgain: (() => void) | null;
    onAskYak?: (message: string) => void;
};

/** Waits for the app: the wake card, with what the request is waiting for and a way out. */
function WaitingCard({ thread, targetThreadId, canDrive, onCancel }: Pick<Props, 'thread' | 'targetThreadId' | 'canDrive' | 'onCancel'>) {
    const target = thread.preview.targets.find((candidate) => candidate.threadId === targetThreadId) ?? thread.preview.targets[0];
    const { status, requestRestore, requestRetry, restoring } = usePreviewStatus(target.threadId, { state: 'waking_sandbox', url: target.url }, true);
    const state = isTransitional(status.state) ? status.state : 'waking_sandbox';

    return (
        <PreviewStateCard
            state={state}
            threadId={target.threadId}
            preview={thread.preview}
            canDrive={canDrive}
            canRestore={false}
            log={status.log}
            error={status.error}
            isRestoring={restoring}
            onRestore={requestRestore}
            onRetry={requestRetry}
            isCompact
            extra={
                <div className="flex flex-col gap-2">
                    <p className="text-[12.5px] text-muted" data-testid="api-waiting">
                        Waking your preview. Your request is sent when the app answers.
                    </p>
                    <div>
                        <Button variant="secondary" onClick={onCancel}>
                            Cancel request
                        </Button>
                    </div>
                </div>
            }
        />
    );
}

/** The state of a response that has no answer: waiting for the app, sending, or failed, with what a person can do next. */
export function SendingState({ thread, targetThreadId, canDrive, response, canSend, onCancel, onSendAgain, onAskYak }: Props) {
    const nowMs = useNow(response.state === 'sending');

    // The app is ready: the request waits behind the others the thread sent, so there is nothing to wake.
    if (response.state === 'queued') {
        return (
            <div className="flex items-center gap-3 text-[12.5px] text-muted" data-testid="api-waiting">
                {stateWords(response, { threadFingerprint: null, isTurnRunning: false }).text}
                <Button variant="secondary" onClick={onCancel}>
                    Cancel request
                </Button>
            </div>
        );
    }

    if (response.state === 'waiting') {
        return <WaitingCard thread={thread} targetThreadId={targetThreadId} canDrive={canDrive} onCancel={onCancel} />;
    }

    if (response.state === 'sending') {
        return (
            <div className="flex items-center gap-3 text-[12.5px] text-muted" data-testid="api-sending">
                <span className="size-3 shrink-0 animate-spin rounded-pill border-2 border-hair border-t-info" aria-hidden="true" />
                {stateWords(response, { threadFingerprint: null, isTurnRunning: false, nowMs }).text}
                <Button variant="secondary" onClick={onCancel}>
                    Cancel
                </Button>
            </div>
        );
    }

    if (response.state !== 'failed') {
        return null;
    }

    const sendAgain: ReactNode =
        canSend && onSendAgain !== null ? (
            <Button key="again" variant="secondary" onClick={onSendAgain}>
                Send again
            </Button>
        ) : null;
    const askWhy: ReactNode =
        onAskYak === undefined ? null : (
            <Button key="why" variant="secondary" onClick={() => onAskYak(askWhyMessage(response))}>
                Ask Yak why
            </Button>
        );
    // A request that only reads goes out again first; one that changes data is looked at first, because the app may have done the work.
    const timeoutActions = isChanging(response) ? [askWhy, sendAgain] : [sendAgain, askWhy];
    const actions = isTimeout(response)
        ? timeoutActions
        : isKeyFailure(response)
          ? [
                onAskYak === undefined ? null : (
                    <Button key="fix" variant="secondary" onClick={() => onAskYak(askYakToFixKey)}>
                        Ask Yak to fix it
                    </Button>
                ),
            ]
          : [sendAgain];

    return (
        <PreviewCard
            testId="api-response-failed"
            isCompact
            icon={<AlertTriangle size={16} className="text-fail" aria-hidden="true" />}
            title={isTimeout(response) ? 'No answer' : isKeyFailure(response) ? 'No test key' : 'The request failed'}
            subtitle={response.error ?? 'The request failed.'}
        >
            <div className="flex flex-wrap gap-2">{actions}</div>
        </PreviewCard>
    );
}
