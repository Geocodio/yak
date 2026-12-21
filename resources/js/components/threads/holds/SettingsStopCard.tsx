import { Link, router, usePage } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Check, ExternalLink, LoaderCircle, RotateCcw, ShieldAlert } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { useRouterAction } from '@/lib/useRouterAction';
import ThreadSettingsAcceptController from '@/actions/App/Http/Controllers/Threads/ThreadSettingsAcceptController';
import { reset } from '@/routes/threads/settings';
import type { ActionRun } from '@/types/async';
import type { TranscriptEntry } from '@/types/thread-events';
import type { SettingsStop, StepHold, ThreadAllowance } from '@/types/threads';
import { RUN_KIND, useThreadRun } from '../actions/threadActionRuns';
import { Timestamp } from '../conversation/Timestamp';
import { PersonAvatar } from '../environment/PersonAvatar';
import { resetStepsDone, stepLabel } from './settingsStop';

const linkButton = 'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-3 text-[13px] font-medium text-body transition-colors hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

const titles: Record<SettingsStop['variant'], (branch: string, isChangedInSession: boolean) => string> = {
    self: (branch, isChangedInSession) => (isChangedInSession ? 'Turn stopped: Claude changed its own settings' : `Turn stopped: Claude’s settings differ from ${branch}`),
    branch: () => 'Turn stopped: this branch changes Claude’s settings',
    main: (branch) => `Turn stopped: Claude’s settings changed on ${branch}`,
};

/** A run of this stop only: a failure from an earlier stop of the thread says nothing about this one. */
function ofThisStop(run: ActionRun | null, stop: SettingsStop): ActionRun | null {
    return run !== null && (stop.at === null || run.startedAt === null || new Date(run.startedAt) >= new Date(stop.at)) ? run : null;
}

function Mono({ children }: { children: ReactNode }) {
    return <span className="font-mono text-[12.5px] wrap-anywhere">{children}</span>;
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <>
            <dt className="text-muted">{label}</dt>
            <dd className="m-0 min-w-0 @max-[34rem]:mb-1">{children}</dd>
        </>
    );
}

const lineStyles = {
    add: { sign: '+', className: 'bg-ok-soft text-ok' },
    remove: { sign: '-', className: 'bg-fail-soft text-fail' },
    context: { sign: ' ', className: 'text-muted' },
    gap: { sign: '⋯', className: 'border-y border-hair text-faint' },
} as const;

function Diff({ lines }: { lines: NonNullable<SettingsStop['diff']> }) {
    return (
        <div className="max-h-64 overflow-auto rounded-control border border-hair font-mono text-[12.5px] leading-5" tabIndex={0} role="region" aria-label="Change" data-testid="settings-stop-diff">
            {lines.map((line, index) => (
                <div key={index} className={cn('px-2.5 whitespace-pre', index === 0 && 'pt-1', index === lines.length - 1 && 'pb-1', lineStyles[line.type].className)} data-type={line.type}>
                    {lineStyles[line.type].sign} {line.text}
                </div>
            ))}
        </div>
    );
}

function why(stop: SettingsStop): ReactNode {
    if (stop.ownerThread !== null) {
        return <>This thread shares its sandbox with “{stop.ownerThread.title}”.</>;
    }

    if (stop.variant === 'branch') {
        return (
            <>
                Yak only runs with the settings on <Mono>{stop.defaultBranch}</Mono>. A reset can’t undo a commit.
            </>
        );
    }

    if (stop.variant === 'main') {
        return 'This session started with the old settings.';
    }

    if (stop.acceptBlockedReason === 'put_back') {
        return 'The file was changed and put back. Claude may still use the changed version until a fresh session starts.';
    }

    if (stop.acceptBlockedReason === 'turns_hooks_off') {
        return 'This change turns hooks off, so it can’t be accepted.';
    }

    if (stop.acceptBlockedReason === 'turns_auto_mode_off') {
        return 'This change turns auto mode off, so it can’t be accepted.';
    }

    if (stop.acceptBlockedReason === 'too_large') {
        return 'The changed file is too large to show, so it can’t be accepted.';
    }

    if (stop.acceptBlockedReason === 'unreadable') {
        return 'The settings file can’t be read, so the change can’t be accepted.';
    }

    if (stop.acceptBlockedReason === 'baseline_unknown') {
        return 'Yak can’t show what changed, so it can’t be accepted.';
    }

    if (stop.acceptBlockedReason === 'other_file') {
        return (
            <>
                Only a change to <Mono>.claude/settings.json</Mono> can be accepted.
            </>
        );
    }

    if (!stop.isChangedInSession) {
        return (
            <>
                Yak only runs with the settings on <Mono>{stop.defaultBranch}</Mono>.
            </>
        );
    }

    return (
        <>
            Claude may not widen its own permissions. Until the settings match <Mono>{stop.defaultBranch}</Mono>, Yak runs nothing in this thread.
        </>
    );
}

function Facts({ stop, entries, onShowStep, failure }: { stop: SettingsStop; entries: TranscriptEntry[]; onShowStep: (toolUseId: string) => void; failure: { label: 'Reset' | 'Accept'; message: string } | null }) {
    const step = stop.changedByStep;
    const label = step === null || step.isInOtherThread ? null : stepLabel(entries, step.toolUseId);
    const isPlain = stop.variant === 'self' && failure === null;
    // A person who cannot decide here reads who can, not the change.
    const showsDiff = (isPlain || failure?.label === 'Accept') && stop.canReset && stop.diff !== null && stop.diff.length > 0;
    const at = stop.at !== null && (
        <>
            {' · '}
            <Timestamp at={stop.at} />
        </>
    );

    return (
        <dl className="m-0 grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 px-4 pt-3.5 pb-3.5 text-[13px] leading-5 @min-[34rem]:grid-cols-[96px_minmax(0,1fr)] @min-[34rem]:gap-y-2">
            <Row label="File">
                <Mono>{stop.file}</Mono>
            </Row>
            {isPlain && step !== null && stop.acceptBlockedReason !== 'turns_auto_mode_off' && (
                <Row label="Changed by">
                    {step.isInOtherThread ? (
                        <>{step.label === null ? 'A step' : `Step “${step.label}”`} in {stop.ownerThread === null ? 'a sub-thread' : 'the parent thread'}{at}</>
                    ) : label === null ? (
                        <>A step{at}</>
                    ) : (
                        <>
                            Step “{label}”{at}
                            {' · '}
                            <button type="button" className="cursor-pointer text-accent-text underline underline-offset-2 hover:text-body focus-visible:outline-2 focus-visible:outline-accent" onClick={() => onShowStep(step.toolUseId)} data-testid="settings-stop-show-step">
                                Show step
                            </button>
                        </>
                    )}
                </Row>
            )}
            {stop.variant === 'branch' && stop.changedInCommit !== null && (
                <Row label="Changed in">
                    Commit <Mono>{stop.changedInCommit.sha.slice(0, 7)}</Mono> “{stop.changedInCommit.message}” on <Mono>{stop.changedInCommit.branch}</Mono>
                </Row>
            )}
            {stop.variant === 'main' && stop.mainChangedIn !== null && (
                <Row label="Changed in">
                    {stop.mainChangedIn.prNumber === null ? 'A commit' : `Pull request #${stop.mainChangedIn.prNumber}`} “{stop.mainChangedIn.title}”, merged to <Mono>{stop.defaultBranch}</Mono>
                    {stop.mainChangedIn.mergedAt !== null && (
                        <>
                            {' at '}
                            <Timestamp at={stop.mainChangedIn.mergedAt} />
                        </>
                    )}
                </Row>
            )}
            {showsDiff && stop.diff !== null && (
                <Row label="Change">
                    <Diff lines={stop.diff} />
                </Row>
            )}
            {failure !== null ? (
                <Row label={failure.label}>
                    <span className="text-fail" role="alert" data-testid="settings-stop-failure">
                        {failure.message}
                    </span>
                </Row>
            ) : (
                <Row label="Why">{why(stop)}</Row>
            )}
        </dl>
    );
}

function Panel({ id, label, children }: { id: string; label: string; children: ReactNode }) {
    const panel = useRef<HTMLDivElement>(null);

    useEffect(() => {
        panel.current?.focus({ preventScroll: true });
        panel.current?.scrollIntoView({ block: 'nearest' });
    }, []);

    return (
        <div ref={panel} id={id} role="region" aria-label={label} tabIndex={-1} className="row-enter flex scroll-mb-4 flex-col gap-3 border-t border-hair bg-app px-4 py-3.5 text-[13px] leading-5 focus:outline-none" data-testid={id.includes('accept') ? 'settings-accept-panel' : 'settings-reset-panel'}>
            {children}
        </div>
    );
}

function Mark({ state, number }: { state: 'todo' | 'working' | 'done'; number: number }) {
    return (
        <span className="grid h-5 w-[18px] shrink-0 place-items-center" data-state={state}>
            {state === 'done' ? (
                <Check size={16} strokeWidth={2.4} className="check-pop text-ok" aria-label="Done" />
            ) : state === 'working' ? (
                <LoaderCircle size={14} strokeWidth={2.4} className="animate-spin text-muted motion-reduce:animate-none" aria-label="Working" />
            ) : (
                <span className="text-[12px] text-muted">{number}</span>
            )}
        </span>
    );
}

function holdsSentence(holds: StepHold[]): string {
    return holds.length === 1 ? `the held step “${holds[0].title}”` : `${holds.length} held steps`;
}

function ResetPanel({ id, stop, openHolds, allowanceCount, run, isSending, onReset, onCancel }: { id: string; stop: SettingsStop; openHolds: StepHold[]; allowanceCount: number; run: ActionRun | null; isSending: boolean; onReset: () => void; onCancel: () => void }) {
    const isPending = run?.status === 'pending' || isSending;
    const done = run?.status === 'done' ? 3 : isPending ? resetStepsDone(run?.message ?? null) : 0;
    const steps: { title: ReactNode; detail: string }[] = [
        { title: stop.file === '.claude/settings.json' ? <>Restore <Mono>{stop.file}</Mono> from <Mono>{stop.defaultBranch}</Mono></> : <>Remove <Mono>{stop.file}</Mono></>, detail: `${stop.isChangedInSession ? 'Claude’s edit' : 'The file in the sandbox'} is discarded. Nothing is committed or pushed.` },
        { title: openHolds.length === 0 ? 'End held steps' : <>End {holdsSentence(openHolds)}</>, detail: openHolds.length === 0 ? 'None is open.' : openHolds.length === 1 ? 'It is not allowed. Yak asks again if it still needs it.' : 'They are not allowed. Yak asks again if it still needs them.' },
        { title: 'Start a fresh Claude session', detail: `The thread, its messages and commits stay. Claude’s working memory${allowanceCount === 0 ? '' : ` and ${allowanceCount} allowed ${allowanceCount === 1 ? 'statement' : 'statements'}`} end.` },
    ];

    return (
        <Panel id={id} label="Reset settings">
            <p className="m-0 font-semibold">Reset settings will:</p>
            <ol className="m-0 flex list-none flex-col gap-2.5 p-0" aria-live="polite" data-testid="settings-reset-steps">
                {steps.map((step, index) => (
                    <li key={index} className="flex gap-2.5">
                        <Mark state={index < done ? 'done' : isPending && index === done ? 'working' : 'todo'} number={index + 1} />
                        <span className="min-w-0">
                            <span className="block">{step.title}</span>
                            <span className="text-[12px] text-muted">{step.detail}</span>
                        </span>
                    </li>
                ))}
            </ol>
            <div className="flex flex-wrap items-center gap-2">
                <Button variant="primary" pending={isPending} pendingLabel="Resetting…" disabled={isPending} onClick={onReset} data-testid="settings-reset-confirm">
                    Reset settings
                </Button>
                {!isPending && (
                    <Button variant="secondary" onClick={onCancel}>
                        Cancel
                    </Button>
                )}
            </div>
        </Panel>
    );
}

function AcceptPanel({ id, stop, openHolds, isPending, onAccept, onCancel }: { id: string; stop: SettingsStop; openHolds: StepHold[]; isPending: boolean; onAccept: () => void; onCancel: () => void }) {
    return (
        <Panel id={id} label="Accept change">
            <p className="m-0 font-semibold">Accept this change for this thread?</p>
            <ul className="m-0 flex list-disc flex-col gap-1.5 pl-[18px]">
                <li>
                    {stop.addedAllowRules.length > 0 ? (
                        <>
                            Claude may run {stop.addedAllowRules.map((rule, index) => (
                                <span key={rule}>
                                    {index > 0 && (index === stop.addedAllowRules.length - 1 ? ' and ' : ', ')}
                                    <Mono>{rule}</Mono>
                                </span>
                            ))} without asking.
                        </>
                    ) : (
                        'This session runs with the changed settings.'
                    )}
                </li>
                {stop.addedAllowRules.length > 0 && stop.changesMoreThanAllowRules && <li>The other changed settings apply too.</li>}
                <li>
                    The session goes on.
                    {openHolds.length > 0 && ` ${holdsSentence(openHolds).replace(/^the/, 'The')} ${openHolds.length === 1 ? 'stays' : 'stay'} open.`}
                </li>
                <li>
                    Nothing is committed. Other threads keep the settings on <Mono>{stop.defaultBranch}</Mono>.
                </li>
                <li>If Claude changes the file again, Yak stops again.</li>
            </ul>
            <div className="flex flex-wrap items-center gap-2">
                <Button variant="primary" pending={isPending} pendingLabel="Accepting…" disabled={isPending} onClick={onAccept} data-testid="settings-accept-confirm">
                    Accept change
                </Button>
                {!isPending && (
                    <Button variant="secondary" onClick={onCancel}>
                        Cancel
                    </Button>
                )}
            </div>
        </Panel>
    );
}

/**
 * A thread its settings check stopped: what changed Claude's settings, where the change came from, and the two ways on
 * for the people who may answer its held steps. A sub-thread in its parent's sandbox points to the parent instead.
 */
export function SettingsStopCard({ stop, threadId, holds, entries, onShowStep }: { stop: SettingsStop; threadId: string; holds: StepHold[]; entries: TranscriptEntry[]; onShowStep: (toolUseId: string) => void }) {
    const { allowances = [] } = usePage<{ allowances?: ThreadAllowance[] } & Record<string, unknown>>().props;
    const [panel, setPanel] = useState<'accept' | 'reset' | null>(null);
    const [isAccepting, setIsAccepting] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const resetRun = ofThisStop(useThreadRun(RUN_KIND.resetSettings), stop);
    const acceptRun = ofThisStop(useThreadRun(RUN_KIND.acceptSettings), stop);
    const action = useRouterAction();
    const baseId = useId();
    const acceptButton = useRef<HTMLButtonElement>(null);
    const resetButton = useRef<HTMLButtonElement>(null);
    const retryButton = useRef<HTMLButtonElement>(null);
    const lastPanel = useRef<'accept' | 'reset' | null>(null);
    const openHolds = holds.filter((hold) => hold.answer === null);
    const isResetPending = resetRun?.status === 'pending';
    const isAcceptPending = isAccepting || acceptRun?.status === 'pending';
    const isShared = stop.ownerThread !== null;

    // A run in progress keeps its panel open, also for a person who opened the page while it runs.
    const shown = isResetPending ? 'reset' : isAcceptPending ? 'accept' : panel;

    // A run that fails closes the open panel, so why it failed and Try again show.
    const failedResetId = resetRun?.status === 'failed' ? resetRun.id : null;
    const failedAcceptId = acceptRun?.status === 'failed' ? acceptRun.id : null;
    useEffect(() => setPanel(null), [failedResetId, failedAcceptId]);

    useEffect(() => {
        if (shown === null && lastPanel.current !== null) {
            // After a failure the button of its panel is Try again.
            ((lastPanel.current === 'accept' ? acceptButton : resetButton).current ?? retryButton.current)?.focus();
        }

        lastPanel.current = shown;
    }, [shown]);

    const sendReset = () => {
        setPanel('reset');
        action.run('reset', 'post', reset.url(threadId));
    };

    const accept = async () => {
        if (stop.contentHash === null) {
            return;
        }

        setIsAccepting(true);
        setNotice(null);

        try {
            const response = await fetch(ThreadSettingsAcceptController.url(threadId), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ hash: stop.contentHash }),
            });

            if (response.status === 409) {
                setPanel(null);
                setNotice('The settings changed again. Check the new change.');
            } else if (response.status === 422) {
                // The reloaded card says why it can’t be accepted.
                setPanel(null);
            } else if (!response.ok) {
                setNotice('Couldn’t send. Try again.');
            }
        } catch {
            setNotice('Couldn’t send. Try again.');
        }

        // The run and the change as it is now come with the page.
        router.reload({ onFinish: () => setIsAccepting(false) });
    };

    const failedReset = stop.canReset && !isResetPending && resetRun?.status === 'failed' ? resetRun : null;
    const failedAccept = stop.canAccept && !isAcceptPending && acceptRun?.status === 'failed' ? acceptRun : null;
    const isResetNewest = failedReset !== null && (failedAccept === null || failedReset.startedAt >= failedAccept.startedAt);
    const failure: { label: 'Reset' | 'Accept'; message: string } | null = shown !== null ? null : isResetNewest ? { label: 'Reset', message: failedReset.message ?? 'Not reset.' } : failedAccept !== null ? { label: 'Accept', message: failedAccept.message ?? 'Not accepted.' } : null;

    const acceptAction = (
        <Button ref={acceptButton} variant="secondary" icon={<Check size={14} />} onClick={() => setPanel('accept')} data-testid="settings-accept">
            Accept change…
        </Button>
    );
    const resetAction = (
        <Button ref={resetButton} variant="secondary" icon={<RotateCcw size={14} />} onClick={() => setPanel('reset')} data-testid="settings-reset">
            Reset settings…
        </Button>
    );

    return (
        <section className="row-enter overflow-hidden rounded-card border border-hair-strong bg-panel @min-[34rem]:ml-9" aria-labelledby={`${baseId}-title`} data-testid="settings-stop-card" data-variant={isShared ? 'shared' : stop.variant}>
            <div className="flex items-center gap-2 bg-fail-soft px-4 py-3">
                <ShieldAlert size={16} className="shrink-0 text-fail" aria-hidden />
                <h3 id={`${baseId}-title`} className="m-0 min-w-0 flex-1 text-[14px] leading-5 font-semibold text-body">
                    {titles[stop.variant](stop.defaultBranch, stop.isChangedInSession)}
                </h3>
                {stop.at !== null && <Timestamp at={stop.at} className="shrink-0 text-[12px] text-muted" />}
            </div>
            <Facts stop={stop} entries={entries} onShowStep={onShowStep} failure={failure} />
            {notice !== null && shown !== 'reset' && (
                <p className="m-0 px-4 pb-3 text-[13px] text-fail" role="alert">
                    {notice}
                </p>
            )}
            {shown === null && (
                <div className="flex flex-wrap items-center gap-2 px-4 pb-3.5 text-[12px] text-muted">
                    {failure !== null ? (
                        <>
                            <Button ref={retryButton} variant="secondary" icon={<RotateCcw size={14} />} onClick={isResetNewest ? sendReset : () => setPanel('accept')} data-testid="settings-stop-retry">
                                Try again
                            </Button>
                            {isResetNewest ? stop.canAccept && acceptAction : resetAction}
                        </>
                    ) : isShared && stop.ownerThread !== null ? (
                        <>
                            <Link href={stop.ownerThread.url} className={linkButton} data-testid="settings-stop-open-owner">
                                Open “{stop.ownerThread.title}”
                            </Link>
                            <span>Reset it there. This thread resumes too.</span>
                        </>
                    ) : stop.variant === 'branch' ? (
                        <>
                            {stop.changedInCommit !== null && (
                                <a className={linkButton} href={stop.changedInCommit.url} target="_blank" rel="noreferrer" data-testid="settings-stop-view-commit">
                                    <ExternalLink size={13} aria-hidden />
                                    View commit
                                </a>
                            )}
                            <span>
                                Revert the commit, or merge the change to <Mono>{stop.defaultBranch}</Mono> first. Then reset.
                            </span>
                        </>
                    ) : stop.canReset ? (
                        <>
                            {stop.canAccept && acceptAction}
                            {resetAction}
                            {stop.variant === 'main' && (
                                <span>
                                    Starts a fresh session with the settings on <Mono>{stop.defaultBranch}</Mono>.
                                </span>
                            )}
                        </>
                    ) : stop.answerers.length === 0 ? (
                        <span data-testid="settings-stop-answerers">{stop.isCheckingAccess ? 'Checking access' : 'Someone with write access can reset'}</span>
                    ) : (
                            <span className="inline-flex items-center gap-2" data-testid="settings-stop-answerers">
                                <span className="inline-flex gap-1">
                                    {stop.answerers.map((person) => (
                                        <PersonAvatar key={person.id ?? person.name} name={person.name} avatarUrl={person.avatarUrl} size={20} colour={person.colour} initials={person.initials} />
                                    ))}
                                </span>
                                {stop.answerers.map((person) => person.firstName).join(', ')} can reset
                            </span>
                    )}
                </div>
            )}
            {shown === 'accept' && <AcceptPanel id={`${baseId}-accept`} stop={stop} openHolds={openHolds} isPending={isAcceptPending} onAccept={() => void accept()} onCancel={() => setPanel(null)} />}
            {shown === 'reset' && <ResetPanel id={`${baseId}-reset`} stop={stop} openHolds={openHolds} allowanceCount={allowances.length} run={isResetPending ? resetRun : null} isSending={action.isPending('reset')} onReset={sendReset} onCancel={() => setPanel(null)} />}
        </section>
    );
}
