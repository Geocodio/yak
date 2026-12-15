import { router, usePage } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { AlertTriangle, Check, ChevronRight, FileQuestion, Moon, Monitor, Trash2, Lock } from 'lucide-react';
import { useEffect, useRef, type ReactNode } from 'react';
import { CopyableAddress } from '@/components/CopyableAddress';
import type { SharedProps } from '@/types/shared';
import type { ThreadPreviewData, ThreadPreviewSetup, ThreadPreviewState } from '@/types/threads';
import { store as storeMessage } from '@/routes/threads/messages';
import { progressPercent, stepDetails, stepStatuses, type StepStatus } from './previewState';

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

const STEPS = ['Wake the sandbox', 'Start the dev server', 'Wait for the app to answer'];

export function PreviewCard({ icon, title, subtitle, children, testId, isCompact = false }: { icon: ReactNode; title: string; subtitle?: string; children?: ReactNode; testId: string; isCompact?: boolean }) {
    return (
        <div className={cn('flex items-center justify-center', isCompact ? 'shrink-0 p-3' : 'min-h-0 flex-1 overflow-auto p-6')} data-testid={testId}>
            <div className="flex w-full max-w-md flex-col gap-4 rounded-card border border-hair bg-panel p-5">
                <div className="flex items-start gap-3">
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-pill bg-panel-2 text-muted">{icon}</span>
                    <div className="min-w-0">
                        <h2 className="text-[15px] font-semibold text-body">{title}</h2>
                        {subtitle !== undefined && <p className="text-[13px] text-muted">{subtitle}</p>}
                    </div>
                </div>
                {children}
            </div>
        </div>
    );
}

function StepRow({ label, status, detail }: { label: string; status: StepStatus; detail?: string | null }) {
    return (
        <li className="flex items-center gap-2 text-[13px]" data-testid="preview-step" data-status={status}>
            <span className="flex h-4 w-4 shrink-0 items-center justify-center">
                {status === 'done' && <Check size={13} className="text-ok" />}
                {status === 'active' && <span className="h-3 w-3 animate-spin rounded-pill border-2 border-hair border-t-info" aria-hidden="true" />}
                {status === 'pending' && <span className="h-1.5 w-1.5 rounded-pill bg-idle" aria-hidden="true" />}
            </span>
            <span className="flex min-w-0 flex-col">
                <span className={cn(status === 'active' ? 'font-medium text-body' : status === 'done' ? 'text-muted' : 'text-faint')}>{label}</span>
                {detail != null && (
                    <span className="truncate font-mono text-[11.5px] text-muted" data-testid="preview-step-detail">
                        {detail}
                    </span>
                )}
            </span>
        </li>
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

/** A collapsible, open-by-default view of the command Yak runs and its newest output, scrolled to the latest line. */
function ActivityPanel({ state, command, lines }: { state: ThreadPreviewState; command: string | null; lines: string[] }) {
    const outputRef = useRef<HTMLPreElement>(null);

    useEffect(() => {
        const output = outputRef.current;

        if (output !== null) {
            output.scrollTop = output.scrollHeight;
        }
    }, [lines]);

    const isStarting = state === 'starting_dev_server';
    const placeholder =
        state === 'waiting_for_slot' ? 'Waiting for a free sandbox.' : isStarting ? 'Waiting for the first output.' : 'Resuming the sandbox. Output starts once the dev server runs.';

    return (
        <details open className="group rounded-chip border border-hair bg-app" data-testid="preview-activity">
            <summary className="flex cursor-pointer list-none items-center gap-2 px-2.5 py-2 text-[12.5px] text-muted [&::-webkit-details-marker]:hidden">
                <ChevronRight size={12} className="transition-transform group-open:rotate-90" aria-hidden="true" />
                <span className="h-1.5 w-1.5 animate-pulse rounded-pill bg-ok" aria-hidden="true" />
                <span className="font-medium text-body">What's running</span>
            </summary>
            <pre
                ref={outputRef}
                className="max-h-42 overflow-auto border-t border-hair px-2.5 py-2 font-mono text-[11.5px] leading-5 break-all whitespace-pre-wrap text-muted"
                data-testid="preview-log"
            >
                {isStarting && command !== null && <span className="text-body">{`$ ${command}\n`}</span>}
                {isStarting && lines.length > 0 ? lines.join('\n') : placeholder}
            </pre>
        </details>
    );
}

export function PreviewStateCard({ state, threadId, preview, canDrive, canRestore, log, error, isRestoring, onRestore, onRetry, setup = null, onShowConversation, isCompact = false, extra }: Props) {
    const docsUrl = usePage<SharedProps>().props.docs.baseUrl;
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
        case 'sandbox_asleep':
        case 'waking_sandbox':
        case 'starting_dev_server':
        case 'waiting_for_slot': {
            const statuses = stepStatuses(state);
            const details = stepDetails(preview);
            const isWaiting = state === 'waiting_for_slot';

            return (
                <PreviewCard
                    testId="preview-state-waking"
                    isCompact={isCompact}
                    icon={<Moon size={16} />}
                    title={isWaiting ? 'Waiting for a free sandbox' : state === 'starting_dev_server' ? 'Starting the dev server' : 'Waking your preview'}
                    subtitle={
                        isWaiting
                            ? 'All of your awake sandbox slots are in use. This starts as soon as one frees up.'
                            : state === 'starting_dev_server'
                              ? "Running the repo's cold_start command"
                              : 'The sandbox was paused to save capacity.'
                    }
                >
                    {extra}
                    <div
                        role="progressbar"
                        aria-label="Preview wake progress"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={progressPercent(statuses)}
                        className="h-1.5 overflow-hidden rounded-pill bg-panel-2"
                        data-testid="preview-progress"
                    >
                        <div className="h-full rounded-pill bg-info transition-[width]" style={{ width: `${progressPercent(statuses)}%` }} />
                    </div>
                    <ol className="flex flex-col gap-2">
                        {STEPS.map((label, index) => (
                            <StepRow key={label} label={label} status={statuses[index]} detail={details[index]} />
                        ))}
                    </ol>
                    <ActivityPanel state={state} command={preview.coldStartCommand} lines={log} />
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">
                        How previews wake up
                    </a>
                </PreviewCard>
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

        case 'destroyed':
            return (
                <PreviewCard
                    testId="preview-state-destroyed"
                    isCompact={isCompact}
                    icon={<Trash2 size={16} />}
                    title="The sandbox was removed"
                    subtitle="Sandboxes are removed after a long time without use. The thread history is kept."
                >
                    {extra}
                    {canRestore ? (
                        <div>
                            <Button variant="primary" pending={isRestoring} onClick={onRestore} data-testid="preview-restore">
                                Restore preview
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
