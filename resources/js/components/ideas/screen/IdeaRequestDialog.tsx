import { Button, Dialog, cn, toast } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { Copy, ExternalLink, Loader2, RotateCcw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Elapsed } from '@/components/activity/Elapsed';
import { useFileText } from '@/lib/useFileText';
import { stateDotClass } from '@/lib/linearIssues';
import { raw } from '@/routes/shared-files';
import { create } from '@/routes/threads/linear-issues';
import { outbox, useUnsentMessages } from '@/threads/outbox/useOutbox';
import { currentVersion } from '@/threads/output/outputTargets';
import type { PageProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';
import { pageName, requestsOf, requestState, unbuiltRequests, WRITE_REQUEST, writeAgain } from './ideaScreen';
import { IdeaBuildList } from './IdeaBuilds';
import { openBuildForm } from './useBuildIdea';

function Note({ tone = 'info', children, testId }: { tone?: 'info' | 'warn'; children: ReactNode; testId: string }) {
    return <div role="status" className={`flex flex-wrap items-center gap-2 rounded-control px-3 py-2 text-[13px] text-body ${tone === 'warn' ? 'bg-warn-soft' : 'bg-info-soft'}`} data-testid={testId}>{children}</div>;
}

/**
 * The text of an idea, which a person reads before a ticket is made or a build starts from it. Without the text it
 * offers to have it written; Yak writes it in the conversation, so the dialog may be closed meanwhile.
 */
export function IdeaRequestDialog({ goal, onClose }: { goal: 'ticket' | 'build'; onClose: () => void }) {
    const { thread, sharedFiles, messages, composer, familyLinearIssues, idea } = usePage<PageProps<ThreadPageData>>().props;
    const unsent = useUnsentMessages(thread.id);
    const [isPosting, setIsPosting] = useState(false);
    const isTicket = goal === 'ticket';
    const builds = idea?.builds ?? [];
    const all = requestsOf(sharedFiles);
    const unbuilt = unbuiltRequests(all, builds);
    // With nothing left to build, the dialog is there to build one again.
    const isAgain = !isTicket && all.length > 0 && unbuilt.length === 0;
    const requests = isTicket || isAgain ? all : unbuilt;
    const [pickedName, setPickedName] = useState<string | null>(null);
    const file = requests.find(({ name }) => name === pickedName) ?? requests[0] ?? null;
    const version = file === null ? 0 : currentVersion(file);
    const { state: textState, text, reload } = useFileText(file === null ? null : raw.url({ publicId: file.id }, { query: { source: 1, version } }));
    const isWorking = composer.state === 'working';
    const progress = requestState({ file, messages, isWorking, unsent });
    const isWriting = progress.state === 'writing';
    const canWrite = isWorking || composer.state === 'idle' || composer.state === 'stopped';
    const tickets = idea?.tickets ?? {};
    const ticket = file === null ? undefined : tickets[file.name];
    const isCreating = isPosting || ticket === 'running';
    const blocked = !isTicket ? null
        : idea?.isLimited === true ? 'This idea works with a public repository, so Yak cannot create tickets from it.'
        : !familyLinearIssues.canCreate ? (familyLinearIssues.canEdit ? 'Linear is not connected to Yak.' : 'You cannot create tickets from this idea.')
        : null;

    const write = (): void => outbox.enqueue(thread.id, file === null ? WRITE_REQUEST : writeAgain(file), null, null);
    const createTicket = (): void => {
        setIsPosting(true);
        // The file and its version say which text this person has read; the server refuses any other one.
        router.post(create.url(thread.id), { file: file?.id, version }, { preserveScroll: true, preserveState: true, onFinish: () => setIsPosting(false) });
    };
    const copy = (): void => {
        navigator.clipboard.writeText(text).then(
            () => toast.success('Copied the text'),
            () => toast.error('Could not copy the text.'),
        );
    };
    const startBuild = (): void => {
        if (file !== null) {
            openBuildForm(text, file, { thread, sharedFiles });
            onClose();
        }
    };
    const writeButton = canWrite && !isWriting && (
        <Button variant={file === null ? 'primary' : 'tertiary'} onClick={write} disabled={isCreating} className="max-lg:h-11" data-testid="idea-write-text">{file === null ? 'Write the text' : 'Write it again'}</Button>
    );
    const isReady = file !== null && textState === 'ready';

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={isTicket ? 'Linear ticket' : isAgain ? 'Build again' : 'Build it'}
            description={isTicket ? 'Read the text first. Yak creates the ticket from exactly this text.' : 'A build starts from this text, in a thread of its own.'}
            width="w-[min(680px,100vw)]"
            data-testid="idea-request-dialog"
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    {writeButton}
                    {isReady && (blocked !== null ? (
                        <Button variant="primary" icon={<Copy size={13} />} onClick={copy} className="max-lg:h-11" data-testid="idea-copy-text">Copy the text</Button>
                    ) : isTicket ? ticket !== 'linked' && (
                        <Button variant="primary" onClick={createTicket} pending={isCreating} pendingLabel="Creating the ticket" disabled={isCreating || isWriting || composer.state !== 'idle'} className="max-lg:h-11" data-testid="idea-create-ticket">{ticket === 'missing' ? 'Try again' : 'Create ticket'}</Button>
                    ) : (
                        <Button variant="primary" onClick={startBuild} disabled={isWriting} className="max-lg:h-11" data-testid="idea-open-form">Open the start form</Button>
                    ))}
                </div>
            }
        >
            <div className="flex min-h-0 flex-col gap-3">
                {requests.length > 1 && (
                    <div role="group" aria-label="Builds of this idea" className="flex flex-wrap gap-1.5" data-testid="idea-requests">
                        {requests.map((request) => {
                            const state = isTicket ? tickets[request.name] : undefined;

                            return (
                                <button key={request.id} type="button" aria-pressed={request === file} disabled={isPosting} onClick={() => setPickedName(request.name)} className={cn('max-w-full cursor-pointer truncate rounded-control border px-3 py-1.5 text-[13px] max-lg:min-h-11', request === file ? 'border-accent bg-panel font-medium text-body' : 'border-hair text-muted hover:bg-panel-2 hover:text-body')}>
                                    {pageName(request)}{state !== undefined && <span className="text-muted">, {state === 'linked' ? 'has a ticket' : state === 'running' ? 'ticket is being made' : 'no ticket came back'}</span>}{isAgain && <span className="text-muted">, has a build</span>}
                                </button>
                            );
                        })}
                    </div>
                )}
                {isTicket && familyLinearIssues.issues.length > 0 && (
                    <ul className="m-0 flex list-none flex-col gap-1 p-0" aria-label="Linked tickets" data-testid="idea-tickets">
                        {familyLinearIssues.issues.map((issue) => (
                            <li key={issue.rowId}>
                                <a href={issue.url} target="_blank" rel="noopener noreferrer" className="flex min-h-9 items-center gap-2 rounded-control border border-hair px-3 py-1.5 text-[13px] text-body hover:bg-panel-2">
                                    <span aria-hidden className={`size-2 shrink-0 rounded-pill ${stateDotClass(issue.stateType)}`} />
                                    <span className="tnum shrink-0 font-mono text-[12.5px]">{issue.identifier}</span>
                                    <span className="min-w-0 flex-1 truncate">{issue.title}</span>
                                    <ExternalLink size={13} className="shrink-0 text-muted" aria-hidden />
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
                {isTicket && ticket === 'running' && <Note testId="idea-ticket-running"><Loader2 size={14} className="animate-spin motion-reduce:animate-none" aria-hidden />Yak creates the ticket. You can close this.</Note>}
                {isTicket && ticket === 'missing' && !isPosting && <Note tone="warn" testId="idea-ticket-missing">No ticket came back from Linear. The text is kept. A new try first looks for a ticket that the last one made.</Note>}
                {blocked !== null && <Note tone="warn" testId="idea-ticket-blocked">{blocked}{file !== null && ' You can copy the text and create the ticket yourself.'}</Note>}
                {isWriting && <Note testId="idea-text-writing"><Loader2 size={14} className="animate-spin motion-reduce:animate-none" aria-hidden /><span className="flex-1">Yak writes the text. You can close this.</span><Elapsed since={progress.since} className="tnum text-muted" /></Note>}
                {progress.state === 'nothing' && <Note tone="warn" testId="idea-text-nothing">Yak stopped and the text is not there. Read the last reply, or ask for it again.</Note>}
                {progress.state === 'unsent' && <Note tone="warn" testId="idea-text-unsent">Yak did not get the request for the text. It waits in the conversation, where you can send it again.</Note>}
                {file === null ? (
                    !isWriting && progress.state === 'none' && <p className="m-0 text-[13.5px] leading-normal text-body" data-testid="idea-text-missing">{canWrite ? 'The text is not written yet. Yak can write it now: the goal, what you decided, what was tested and what is still open. You read it before anything is made from it.' : 'The text is not written yet, and this idea takes no messages now.'}</p>
                ) : textState === 'loading' ? (
                    <p role="status" className="m-0 text-[13px] text-muted">Loading the text…</p>
                ) : textState === 'failed' ? (
                    <Note tone="warn" testId="idea-text-failed"><span className="flex-1">Could not load the text.</span><Button variant="secondary" icon={<RotateCcw size={13} />} onClick={reload}>Try again</Button></Note>
                ) : (
                    <pre tabIndex={0} aria-label="The text" className="m-0 max-h-[min(52vh,520px)] overflow-y-auto rounded-control border border-hair bg-app p-3 font-sans text-[13px] leading-relaxed whitespace-pre-wrap text-body [overflow-wrap:anywhere]" data-testid="idea-text">{text}</pre>
                )}
                {!isTicket && builds.length > 0 && (
                    <section aria-labelledby="idea-started">
                        <h3 id="idea-started" className="m-0 pb-1 text-[12.5px] font-semibold text-body">Already started</h3>
                        <IdeaBuildList builds={builds} onOpen={onClose} />
                    </section>
                )}
            </div>
        </Dialog>
    );
}
