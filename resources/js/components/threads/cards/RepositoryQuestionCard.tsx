import { router } from '@inertiajs/react';
import { Button, ConfirmDialog, cn } from '@geocodio/console-ui';
import { Check, ChevronDown, CircleQuestionMark } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Fold } from '@/components/Fold';
import { PinButton } from '@/components/threads/cards/PinButton';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import { cancel } from '@/routes/threads';
import { store } from '@/routes/threads/repository-answer';
import type { SharedProps } from '@/types/shared';
import type { RepositoryQuestion } from '@/types/threads';

type Props = {
    threadId: string;
    question: RepositoryQuestion;
    /** The channel the request came from; a Slack request can also be answered in its Slack thread. */
    sourceKey?: string;
    canCancel?: boolean;
};

/** "Which repository is this for?": a list of the repositories Yak offers, a Start button for the chosen one, and a way to cancel the request. */
export function RepositoryQuestionCard({ threadId, question, sourceKey, canCancel = false }: Props) {
    // The order of the picks matters: the first is the main repository, the others join as changes.
    const [selected, setSelected] = useCardDraft<string[]>(cardDraftKey(threadId, 'repository_question', 'selectedList'), question.selected === null ? [] : [question.selected]);
    const syncedSelected = useRef(question.selected);
    useEffect(() => {
        if (syncedSelected.current !== question.selected) {
            syncedSelected.current = question.selected;
            setSelected(question.selected === null ? [] : [question.selected]);
        }
    }, [question.selected, setSelected]);
    const offered = [...question.options, ...question.otherOptions];
    // A repository that stopped being offered cannot stay picked.
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- offered is built from the listed options every render
    useEffect(() => setSelected((current) => (current.every((repo) => offered.includes(repo)) ? current : current.filter((repo) => offered.includes(repo)))), [question.options, question.otherOptions]);
    const hasOtherOptions = question.otherOptions.length > 0;
    const [isOtherChosen, setIsOtherOpen] = useCardDraft<boolean>(cardDraftKey(threadId, 'repository_question', 'isOtherChosen'), false);
    const isOtherOpen = hasOtherOptions && (isOtherChosen || question.options.length === 0);
    const chosen = selected;
    const extraChosen = selected.filter((repo) => !question.options.includes(repo));
    const addableOthers = question.otherOptions.filter((repo) => !selected.includes(repo));
    const toggle = (repo: string) => setSelected((current) => (current.includes(repo) ? current.filter((candidate) => candidate !== repo) : [...current, repo]));
    const [isStarting, setIsStarting] = useState(false);
    const [isCancelling, setIsCancelling] = useState(false);
    const [isConfirmingCancel, setIsConfirmingCancel] = useState(false);
    const [error, setError] = useCardDraft<string | null>(cardDraftKey(threadId, 'repository_question', 'error'), null);
    const isDisabled = !question.canAnswer || isStarting || isCancelling;

    const start = () => {
        if (chosen.length === 0) {
            return;
        }
        setError(null);
        setIsStarting(true);
        router.post(store.url(threadId), { repos: chosen }, {
            preserveScroll: true,
            onSuccess: (page) => setError((page.props as unknown as SharedProps).flash.error ?? null),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Yak could not start in that repository. Try again.'),
            onFinish: () => setIsStarting(false),
        });
    };

    const cancelRequest = () => {
        setError(null);
        setIsCancelling(true);
        router.post(cancel.url(threadId), {}, {
            preserveScroll: true,
            onSuccess: (page) => setError((page.props as unknown as SharedProps).flash.error ?? null),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Yak could not cancel this request. Try again.'),
            onFinish: () => {
                setIsCancelling(false);
                setIsConfirmingCancel(false);
            },
        });
    };

    return (
        <section className="row-enter rounded-card border border-accent/40 bg-panel" aria-labelledby="repository-question-title" data-testid="card-repository-question">
            <div className="rounded-[inherit] bg-accent-soft/40 px-3.5 pt-3 pb-3.5">
            <p className="mb-1 flex items-center gap-1.5 text-[12px] text-muted">
                <CircleQuestionMark size={14} className="shrink-0 text-accent-text" aria-hidden />
                Yak asks
                <PinButton className="-my-1 -mr-1.5 ml-auto h-[26px]" />
            </p>
            <h2 id="repository-question-title" className="text-[14px] leading-snug font-semibold">{question.prompt}</h2>
            <p className="mt-0.5 mb-3 text-[12.5px] text-muted">
                Work starts when you pick one.{sourceKey === 'slack' ? ' You can also answer in the Slack thread.' : ''}
            </p>
            <div className="flex flex-col gap-2" role="group" aria-labelledby="repository-question-title" data-testid="repository-options">
                {[...question.options, ...extraChosen].map((option) => {
                    const position = selected.indexOf(option);
                    const isSelected = position !== -1;

                    return (
                        <button
                            key={option}
                            type="button"
                            role="checkbox"
                            aria-checked={isSelected}
                            disabled={isDisabled}
                            onClick={() => toggle(option)}
                            className={cn(
                                'flex min-h-11 w-full cursor-pointer items-center gap-2.5 rounded-control border px-3 py-2.5 text-left text-[13px] transition-colors duration-150 focus-visible:outline-offset-0 disabled:cursor-not-allowed disabled:opacity-60 motion-reduce:transition-none sm:min-h-0',
                                isSelected ? 'border-accent bg-accent-soft' : 'border-hair bg-panel hover:bg-panel-2',
                            )}
                            data-testid="repository-option"
                        >
                            <span className={cn('flex size-4 shrink-0 items-center justify-center rounded-[4px] border-[1.5px]', isSelected ? 'border-accent bg-accent text-accent-ink' : 'border-muted')} aria-hidden>
                                {isSelected && <Check className="size-3" strokeWidth={3} />}
                            </span>
                            <span className="min-w-0 flex-1 truncate font-mono text-[12.5px]">{option}</span>
                            {isSelected && selected.length > 1 && (
                                <span className="shrink-0 rounded-pill bg-panel-2 px-2 py-0.5 text-[11px] text-muted" data-testid="repository-role">{position === 0 ? 'Main' : 'Also changed'}</span>
                            )}
                        </button>
                    );
                })}
                {hasOtherOptions && (
                    <div className={cn('rounded-control border', isOtherOpen ? 'border-hair bg-panel-2' : 'border-hair bg-panel')}>
                        {question.options.length > 0 && (
                            <button
                                type="button"
                                aria-expanded={isOtherOpen}
                                disabled={isDisabled}
                                onClick={() => setIsOtherOpen((current) => !current)}
                                className="flex min-h-11 w-full cursor-pointer items-center gap-2.5 px-3 py-2.5 text-left text-[13px] focus-visible:outline-offset-0 disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-0"
                                data-testid="repository-other"
                            >
                                <ChevronDown className={cn('size-4 shrink-0 text-muted transition-transform duration-150 motion-reduce:transition-none', isOtherOpen && 'rotate-180')} aria-hidden />
                                Another repository
                            </button>
                        )}
                        <Fold isOpen={isOtherOpen}>
                                <div className={cn('px-3 pb-3', question.options.length === 0 && 'pt-3')}>
                                    <label htmlFor="repository-other-select" className="sr-only">Another repository</label>
                                    <select
                                        id="repository-other-select"
                                        value=""
                                        disabled={isDisabled || addableOthers.length === 0}
                                        onChange={(event) => event.target.value !== '' && toggle(event.target.value)}
                                        className="h-11 w-full rounded-control border border-hair bg-panel px-2 font-mono text-[12.5px] text-body sm:h-9"
                                        data-testid="repository-other-select"
                                    >
                                        <option value="">{addableOthers.length === 0 ? 'No more repositories' : selected.length === 0 ? 'Choose a repository' : 'Add a repository'}</option>
                                        {addableOthers.map((repo) => (
                                            <option key={repo} value={repo}>{repo}</option>
                                        ))}
                                    </select>
                                </div>
                        </Fold>
                    </div>
                )}
            </div>
            <p className="mt-2 text-[12px] text-muted" data-testid="repository-hint">
                {selected.length > 1 ? `${selected[0]} is the main repository. The others get their own branch and pull request.` : 'Pick several if the work needs them. The first is the main one.'}
            </p>
            {error !== null && (
                <p role="alert" id="repository-question-error" className="mt-3 rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="repository-question-error">{error}</p>
            )}
            <div className="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap [&>button]:max-sm:min-h-11 [&>button]:max-sm:w-full">
                <Button variant="primary" pending={isStarting} pendingLabel="Starting…" disabled={isDisabled || chosen.length === 0} onClick={start} aria-describedby={error !== null ? 'repository-question-error' : undefined} data-testid="repository-start">
                    {chosen.length === 0 ? 'Pick a repository' : chosen.length === 1 ? `Start in ${chosen[0]}` : `Start in ${chosen[0]} and ${chosen.length - 1} more`}
                </Button>
                {canCancel && (
                    <Button variant="tertiary" disabled={isDisabled} onClick={() => setIsConfirmingCancel(true)} data-testid="repository-cancel">
                        Cancel this request
                    </Button>
                )}
            </div>
            {!question.canAnswer && <p className="mt-3 text-[12.5px] text-muted">Only the person who owns this thread can pick the repository.</p>}
            <ConfirmDialog
                open={isConfirmingCancel}
                onOpenChange={(open) => !open && setIsConfirmingCancel(false)}
                title="Cancel this request?"
                body="Yak will not start any work for it."
                confirmLabel="Cancel request"
                busy={isCancelling}
                confirmTestId="repository-cancel-confirm"
                onConfirm={cancelRequest}
            />
            </div>
        </section>
    );
}
