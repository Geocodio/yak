import { router, usePage } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { AlertTriangle, FileQuestion, Monitor, Trash2, Lock } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { CopyableAddress } from '@/components/CopyableAddress';
import type { SharedProps } from '@/types/shared';
import type { ThreadPreviewData, ThreadPreviewSetup, ThreadPreviewState } from '@/types/threads';
import { store as storeMessage } from '@/routes/threads/messages';
import { stepStatuses } from './previewState';
import { SandboxWait } from '@/components/terrain/SandboxWait';

type Props = {
    state: ThreadPreviewState;
    threadId: string;
    preview: ThreadPreviewData;
    canDrive: boolean;
    canRestore: boolean;
    log: string[];
    error: string | null;
    isRestoring: boolean;
    onRestore: () => void;
    onRetry: () => void;
    /** The latest Ask Yak request for this thread's preview; null for a sub-thread target. */
    setup?: ThreadPreviewSetup | null;
    onShowConversation?: () => void;
    /** A card that sits above other content, such as the requests of an API, instead of filling the panel. */
    isCompact?: boolean;
    /** Content for the top of the card: what the card means where it is shown. */
    extra?: ReactNode;
};

const SAMPLE_MANIFEST = `port: 3000
cold_start: npm run dev
health_probe_path: /`;

const ASK_FIX_MESSAGE = 'The preview did not start. Please find out why and fix it.';
const ASK_ADD_MANIFEST_MESSAGE = 'Please set up the preview: add a .yak/preview.yml and check that the app starts.';

const START_STEP = { upcoming: 'Start the dev server', current: 'Starting the dev server', done: 'Dev server started' };
const ANSWER_STEP = { upcoming: 'Open the app', current: 'Waiting for the app to answer', done: 'App answered' };

/** What the first step of a wait says: the sandbox is made, waits for a place, or wakes. */
function sandboxStep(state: ThreadPreviewState): { upcoming: string; current: string; done: string } {
    switch (state) {
        case 'not_created':
            return { upcoming: 'Create the sandbox', current: 'Creating the sandbox', done: 'Sandbox ready' };
        case 'not_started':
            return { upcoming: 'Create the sandbox', current: 'Waiting to create the sandbox', done: 'Sandbox ready' };
        case 'waiting_for_slot':
            return { upcoming: 'Wait for a free sandbox', current: 'Waiting for a free sandbox', done: 'Sandbox ready' };
        default:
            return { upcoming: 'Wake the sandbox', current: 'Waking the sandbox', done: 'Sandbox ready' };
    }
}

export function PreviewCard({ icon, title, subtitle, children, testId, isCompact = false, isWide = false }: { icon: ReactNode; title: string; subtitle?: string; children?: ReactNode; testId: string; isCompact?: boolean; isWide?: boolean }) {
    return (
        <div className={cn('flex items-center justify-center', isCompact ? 'shrink-0 p-3' : 'min-h-0 flex-1 overflow-auto p-6')} data-testid={testId}>
            <div className={cn('flex w-full min-w-0 flex-col gap-4 rounded-card border border-hair bg-panel p-5', isWide ? 'max-w-2xl' : 'max-w-md')}>
                <div className="flex items-start gap-3">
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-pill bg-panel-2 text-muted">{icon}</span>
                    <div className="min-w-0">
                        <h2 className="text-[15px] font-semibold text-body">{title}</h2>
                        {subtitle !== undefined && <p className="text-[13px] break-words text-muted">{subtitle}</p>}
                    </div>
                </div>
                {children}
            </div>
        </div>
    );
}

function LogTail({ lines, label }: { lines: string[]; label?: string }) {
    if (lines.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-1">
            {label !== undefined && <span className="text-[12px] font-medium text-muted">{label}</span>}
            <pre className="max-h-40 overflow-auto rounded-chip border border-hair bg-app p-2 font-mono text-[11.5px] leading-5 text-muted" data-testid="preview-log">
                {lines.join('\n')}
            </pre>
        </div>
    );
}

/**
 * Output that grows, scrolled to its newest line. A person who scrolls up stays there until they go back to the end.
 * `version` changes with every new line.
 */
export function DevServerOutput({ children, version, toolbar, label, className, testId = 'preview-log' }: { children: ReactNode; version: unknown; toolbar?: (isFollowing: boolean, follow: () => void) => ReactNode; label?: string; className?: string; testId?: string }) {
    const outputRef = useRef<HTMLPreElement>(null);
    const [isFollowing, setIsFollowing] = useState(true);

    useEffect(() => {
        const output = outputRef.current;

        if (output !== null && isFollowing) {
            output.scrollTop = output.scrollHeight;
        }
    }, [version, isFollowing]);

    return (
        <>
            {toolbar?.(isFollowing, () => setIsFollowing(true))}
            <pre
                ref={outputRef}
                tabIndex={0}
                role={label === undefined ? undefined : 'region'}
                aria-label={label}
                onScroll={({ currentTarget }) => setIsFollowing(currentTarget.scrollHeight - currentTarget.scrollTop - currentTarget.clientHeight < 24)}
                className={cn('mt-4 max-h-42 overflow-auto rounded-chip border border-hair bg-app px-2.5 py-2 font-mono text-[11.5px] leading-5 break-all whitespace-pre-wrap text-muted', className)}
                data-testid={testId}
            >
                {children}
            </pre>
        </>
    );
}

export function PreviewStateCard({ state, threadId, preview, canDrive, canRestore, log, error, isRestoring, onRestore, onRetry, setup = null, onShowConversation, isCompact = false, extra }: Props) {
    const docsUrl = usePage<SharedProps>().props.docs.baseUrl;
    const [waitingSince] = useState(() => Date.now());
    const askClaude = (message: string, intent: 'add_preview_manifest' | 'fix_preview') => router.post(storeMessage.url(threadId), { message, intent }, { preserveScroll: true });

    if (setup?.isRunning === true && (state === 'no_manifest' || state === 'failing')) {
        const isAdding = setup.intent === 'add_preview_manifest';

        return (
            <PreviewCard
                testId="preview-state-setup-running"
                isCompact={isCompact}
                icon={<span className="h-3.5 w-3.5 animate-spin rounded-pill border-2 border-hair border-t-info" aria-hidden="true" />}
                title={isAdding ? 'Yak is setting up the preview' : 'Yak is fixing the preview'}
                subtitle={isAdding ? 'Writing .yak/preview.yml, then starting the app to check that it answers.' : 'Looking at the dev server and checking that the app answers.'}
            >
                <div role="progressbar" aria-label="Preview setup running" className="h-1.5 overflow-hidden rounded-pill bg-panel-2">
                    <div className="h-full w-2/5 animate-pulse rounded-pill bg-info" />
                </div>
                {onShowConversation !== undefined && (
                    <div>
                        <Button variant="secondary" onClick={onShowConversation} data-testid="preview-show-conversation">
                            Jump to the conversation
                        </Button>
                    </div>
                )}
                <p className="text-[12px] text-muted">The preview opens by itself once the file is committed and the app answers. You can leave the tab.</p>
            </PreviewCard>
        );
    }

    switch (state) {
        case 'not_created':
        case 'not_started':
        case 'sandbox_asleep':
        case 'waking_sandbox':
        case 'starting_dev_server':
        case 'waiting_for_slot': {
            const statuses = stepStatuses(state);
            const steps = [sandboxStep(state), START_STEP, ANSWER_STEP].map((step, index) => {
                const status = statuses[index] === 'active' ? ('current' as const) : statuses[index] === 'done' ? ('done' as const) : ('upcoming' as const);

                return { key: String(index), label: step[status], state: status };
            });

            return (
                <SandboxWait
                    title="Getting the preview ready"
                    subtitle={state === 'waiting_for_slot' ? 'All of your sandbox slots are in use. This starts as soon as one frees up.' : state === 'not_started' ? 'Yak creates the sandbox when it starts on your message.' : 'The app opens here by itself.'}
                    steps={steps}
                    since={state === 'not_started' ? null : waitingSince}
                    isCompact={isCompact}
                    testId="preview-state-waking"
                    stepsTestId="preview-progress"
                >
                    {state === 'starting_dev_server' && (preview.coldStartCommand !== null || log.length > 0) && (
                        <DevServerOutput version={log}>
                            {preview.coldStartCommand !== null && <span className="text-body">{`$ ${preview.coldStartCommand}\n`}</span>}
                            {log.join('\n')}
                        </DevServerOutput>
                    )}
                    {extra !== undefined && <div className="mt-4 border-t border-hair pt-4">{extra}</div>}
                </SandboxWait>
            );
        }

        case 'failing':
            return (
                <PreviewCard
                    testId="preview-state-failing"
                    isCompact={isCompact}
                    icon={<AlertTriangle size={16} className="text-fail" />}
                    title={preview.port === null ? 'The app did not answer' : `The app did not answer on port ${preview.port}`}
                    subtitle={
                        preview.coldStartCommand === null ? 'The dev server started but the app is not answering.' : `Yak ran ${preview.coldStartCommand} and checked for the app.`
                    }
                >
                    {error !== null && (
                        <p className="rounded-chip bg-fail-soft px-2.5 py-2 text-[12.5px] text-fail" data-testid="preview-error">
                            {error}
                        </p>
                    )}
                    <LogTail lines={log} label="Dev server output" />
                    <div className="flex flex-wrap gap-2">
                        <Button variant="primary" onClick={onRetry} data-testid="preview-retry">
                            Try again
                        </Button>
                        {canDrive && (
                            <Button variant="secondary" onClick={() => askClaude(ASK_FIX_MESSAGE, 'fix_preview')} data-testid="preview-ask-claude">
                                Ask Yak to fix it
                            </Button>
                        )}
                        <a href="#panel=files" className="inline-flex items-center text-[13px] text-accent-text hover:underline" data-testid="preview-edit-manifest">
                            Edit .yak/preview.yml
                        </a>
                    </div>
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">
                        Preview setup
                    </a>
                </PreviewCard>
            );

        case 'no_manifest':
            if (setup?.endedWithoutManifest === true) {
                return (
                    <PreviewCard
                        testId="preview-state-setup-ended"
                        isCompact={isCompact}
                        icon={<AlertTriangle size={16} className="text-fail" />}
                        title="Yak did not finish the preview file"
                        subtitle="The turn ended and .yak/preview.yml is still missing."
                    >
                        <pre className="overflow-auto rounded-chip border border-hair bg-app p-2 font-mono text-[11.5px] leading-5 text-body" data-testid="preview-sample-manifest">
                            {SAMPLE_MANIFEST}
                        </pre>
                        <div className="flex flex-wrap items-center gap-3">
                            {canDrive && (
                                <Button variant="primary" onClick={() => askClaude(ASK_ADD_MANIFEST_MESSAGE, 'add_preview_manifest')} data-testid="preview-ask-claude-add">
                                    Ask Yak again
                                </Button>
                            )}
                            {onShowConversation !== undefined && (
                                <Button variant="secondary" onClick={onShowConversation} data-testid="preview-show-conversation">
                                    See what Yak said
                                </Button>
                            )}
                        </div>
                    </PreviewCard>
                );
            }

            return (
                <PreviewCard
                    testId="preview-state-no-manifest"
                    isCompact={isCompact}
                    icon={<FileQuestion size={16} />}
                    title="Tell Yak how to run this app"
                    subtitle="This repository has no .yak/preview.yml, so Yak does not know how to run the app."
                >
                    <pre className="overflow-auto rounded-chip border border-hair bg-app p-2 font-mono text-[11.5px] leading-5 text-body" data-testid="preview-sample-manifest">
                        {SAMPLE_MANIFEST}
                    </pre>
                    <div className="flex flex-wrap items-center gap-3">
                        {canDrive && (
                            <Button variant="primary" onClick={() => askClaude(ASK_ADD_MANIFEST_MESSAGE, 'add_preview_manifest')} data-testid="preview-ask-claude-add">
                                Ask Yak to add it
                            </Button>
                        )}
                        <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">
                            Preview docs
                        </a>
                    </div>
                </PreviewCard>
            );

        case 'invalid_manifest':
            return (
                <PreviewCard
                    testId="preview-state-invalid-manifest"
                    isCompact={isCompact}
                    icon={<AlertTriangle size={16} className="text-fail" />}
                    title="The preview file is not valid"
                    subtitle="Yak could not read .yak/preview.yml."
                >
                    {error !== null && (
                        <p className="rounded-chip bg-fail-soft px-2.5 py-2 text-[12.5px] text-fail" data-testid="preview-error">
                            {error}
                        </p>
                    )}
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">
                        Preview docs
                    </a>
                </PreviewCard>
            );

        case 'create_failed':
        case 'destroyed':
            return (
                <PreviewCard
                    testId={state === 'destroyed' ? 'preview-state-destroyed' : 'preview-state-create-failed'}
                    isCompact={isCompact}
                    icon={state === 'destroyed' ? <Trash2 size={16} /> : <AlertTriangle size={16} className="text-fail" />}
                    title={state === 'destroyed' ? 'The sandbox was removed' : 'The sandbox could not be created'}
                    subtitle={state === 'destroyed' ? 'Sandboxes are removed after a long time without use. The thread history is kept.' : 'Your message is saved. Yak starts on it as soon as a new try works.'}
                >
                    {extra}
                    {canRestore ? (
                        <div>
                            <Button variant="primary" pending={isRestoring} onClick={onRestore} data-testid="preview-restore">
                                {state === 'destroyed' ? 'Restore preview' : 'Try again'}
                            </Button>
                        </div>
                    ) : (
                        <p className="text-[12.5px] text-muted" data-testid="preview-read-only">
                            {canDrive
                                ? 'The preview cannot be restored right now.'
                                : 'You can look at this thread but not change it. Someone who can drive it can restore the preview.'}
                        </p>
                    )}
                </PreviewCard>
            );

        case 'closed':
            return (
                <PreviewCard testId="preview-state-closed" isCompact={isCompact} icon={<Lock size={16} />} title="This thread is closed" subtitle="Closed threads do not run a preview.">
                    {extra}
                </PreviewCard>
            );

        case 'local_machine':
            return (
                <PreviewCard testId="preview-state-local" isCompact={isCompact} icon={<Monitor size={16} />} title="This thread runs on your computer">
                    <p className="text-[13px] text-muted">There is no sandbox to preview, because the work and the dev server live on your computer.</p>
                    <p className="text-[13px] text-muted">Run the app there, or bring the thread back to Yak to get a preview again.</p>
                    {preview.teleportCommand !== null && (
                        <div className="flex flex-col gap-1.5">
                            <span className="text-[12px] text-muted">Bring the thread to your computer:</span>
                            <CopyableAddress address={preview.teleportCommand} />
                        </div>
                    )}
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">
                        How teleport works
                    </a>
                </PreviewCard>
            );

        case 'ready':
            return null;
    }
}
