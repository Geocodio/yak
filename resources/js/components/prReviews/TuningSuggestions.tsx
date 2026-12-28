import { Link, router, usePoll } from '@inertiajs/react';
import { Badge, Button, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, Th, Tr } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import { formatWhen } from '@/lib/format';
import { apply, applyPrompts, dismiss, openPullRequest } from '@/routes/pr-reviews/suggestions';
import { show as showPrompt } from '@/routes/prompts';
import type { ReviewTuning, ReviewTuningAppliedRow, ReviewTuningMetrics, ReviewTuningSuggestion } from '@/types/prReviews';

const KIND_LABEL: Record<ReviewTuningSuggestion['kind'], string> = { prompt: 'Prompt', deep_review: 'Deep review', path_excludes: 'Path filters', tier: 'Tier' };
const VERDICT: Record<ReviewTuningAppliedRow['verdict'], { label: string; tone: 'ok' | 'fail' | 'neutral' }> = {
    helping: { label: 'Helping', tone: 'ok' },
    worse: { label: 'Worse', tone: 'fail' },
    measuring: { label: 'Measuring', tone: 'neutral' },
};

/** Shared by the links that sit beside buttons in a card. */
const SECONDARY_LINK = 'inline-flex h-8 items-center rounded-control border border-hair-strong bg-panel px-3.5 text-[13px] font-medium text-body shadow-card hover:bg-panel-2';

const isAnswerable = (suggestion: ReviewTuningSuggestion): boolean => suggestion.kind === 'prompt' && (suggestion.repositoryRule !== null || (suggestion.scope === 'global' && suggestion.canPrefillPrompt)) && suggestion.pullRequest?.status !== 'pending';

const metrics = (value: ReviewTuningMetrics | null): string => (value === null ? '—' : `${value.downRate === null ? 'no thumbs' : `${value.downRate}% 👎`}, ${value.misses} ${value.misses === 1 ? 'miss' : 'misses'}`);

function DiffLines({ diff }: { diff: ReviewTuningSuggestion['diff'] }) {
    return (
        <div className="overflow-hidden rounded-control border border-hair font-mono text-[12px]" data-testid="suggestion-diff">
            {diff.map((line, index) => (
                <div key={index} className="border-b border-hair last:border-b-0">
                    <div className="px-2 pt-1 font-sans text-[11px] text-faint">{line.label}</div>
                    {line.before !== null && <div className="whitespace-pre-wrap break-words bg-fail-soft px-2 py-0.5 text-fail">− {line.before}</div>}
                    {line.after !== null && <div className="whitespace-pre-wrap break-words bg-ok-soft px-2 py-0.5 text-ok">+ {line.after}</div>}
                </div>
            ))}
        </div>
    );
}

function PromptNote({ suggestion }: { suggestion: ReviewTuningSuggestion }) {
    let note: string | null = null;

    if (suggestion.repositoryRule === 'remove') {
        note = `This takes the rule out of the .yak/AGENTS.md of ${suggestion.scope}.`;
    } else if (suggestion.repositoryRule === 'add') {
        note = `Every repository shares the review prompts, so this goes in the .yak/AGENTS.md of ${suggestion.scope} instead.`;
    } else if (!suggestion.canPrefillPrompt) {
        note = 'This edit does not fit the prompt as it is now, so make it by hand.';
    } else if (suggestion.scope !== 'global') {
        note = 'Every repository shares this prompt, so a change in the editor affects all their reviews.';
    }

    return note === null ? null : (
        <p className="m-0 text-[12px] text-muted">
            {note}
            {suggestion.copiesInstructions && ' The file is new and replaces the agent instructions saved in Yak, so the pull request copies them into it. Everyone who can see the repository can read them there.'}
        </p>
    );
}

function SuggestionCard({ suggestion, isApplyingAll }: { suggestion: ReviewTuningSuggestion; isApplyingAll: boolean }) {
    const [answering, setAnswering] = useState<'apply' | 'dismiss' | 'pull-request' | null>(null);
    const answer = (route: typeof apply, name: NonNullable<typeof answering>) =>
        router.post(route.url(suggestion.id), {}, { preserveScroll: true, onStart: () => setAnswering(name), onFinish: () => setAnswering(null) });
    const isOpeningPullRequest = suggestion.pullRequest?.status === 'pending' || answering === 'pull-request';
    const isBusy = isApplyingAll || isOpeningPullRequest || answering !== null;
    const isPrompt = suggestion.kind === 'prompt';
    const opensPullRequest = suggestion.repositoryRule !== null || suggestion.isLockedByFile;
    const canApply = !isPrompt || (suggestion.scope === 'global' && suggestion.canPrefillPrompt);

    return (
        <li className="flex flex-col gap-2 rounded-card border border-hair bg-panel p-4" data-testid={`suggestion-${suggestion.id}`}>
            <div className="flex flex-wrap items-center gap-2">
                <Badge tone={suggestion.scope === 'global' ? 'accent' : 'neutral'} data-testid="suggestion-scope">
                    {suggestion.scope === 'global' ? 'Global' : suggestion.scope}
                </Badge>
                <Badge tone="neutral">{KIND_LABEL[suggestion.kind]}</Badge>
                <h3 className="m-0 text-[14px] font-semibold">{suggestion.title}</h3>
            </div>
            {suggestion.undoes !== null && <p className="m-0 text-[12px] text-muted">Undoes “{suggestion.undoes}”.</p>}
            <p className="m-0 text-[13px] leading-relaxed text-body">{suggestion.why}</p>
            <ul className="m-0 flex list-none flex-wrap gap-1.5 p-0" aria-label="Evidence">
                {suggestion.evidence.map((id) => (
                    <li key={id} className="rounded-chip bg-panel-2 px-1.5 py-px font-mono text-[11px] text-muted">
                        {id}
                    </li>
                ))}
            </ul>
            <DiffLines diff={suggestion.diff} />
            {suggestion.pullRequest?.status === 'failed' && <p className="m-0 text-[12px] text-fail">{suggestion.pullRequest.message ?? 'The pull request could not be opened.'}</p>}
            {isPrompt && <PromptNote suggestion={suggestion} />}
            <div className="flex flex-wrap items-center gap-2">
                {opensPullRequest ? (
                    <Button variant="primary" pending={isOpeningPullRequest} pendingLabel="Opening the pull request…" disabled={isBusy} onClick={() => answer(openPullRequest, 'pull-request')} data-testid={`suggestion-open-pr-${suggestion.id}`}>
                        Open as PR
                    </Button>
                ) : (
                    canApply && (
                        <Button variant="primary" pending={answering === 'apply'} pendingLabel="Applying…" disabled={isBusy} onClick={() => answer(apply, 'apply')} data-testid={`suggestion-apply-${suggestion.id}`}>
                            Apply
                        </Button>
                    )
                )}
                {isPrompt && suggestion.repositoryRule === null && (
                    <Link href={`${showPrompt.url(suggestion.promptSlug ?? '')}?suggestion=${suggestion.id}`} className={SECONDARY_LINK} data-testid={`suggestion-edit-${suggestion.id}`}>
                        {canApply ? 'Edit first' : 'Open the prompt editor'}
                    </Link>
                )}
                <Button variant="tertiary" disabled={isBusy} onClick={() => answer(dismiss, 'dismiss')} data-testid={`suggestion-dismiss-${suggestion.id}`}>
                    Dismiss
                </Button>
            </div>
        </li>
    );
}

/** The weekly check's suggestions for an admin, and how the ones already applied did. */
export function TuningSuggestions({ tuning }: { tuning: ReviewTuning }) {
    const hasPendingPullRequest = tuning.suggestions.some((suggestion) => suggestion.pullRequest?.status === 'pending');
    const [isApplyingAll, setIsApplyingAll] = useState(false);
    const promptIds = tuning.suggestions.filter(isAnswerable).map((suggestion) => suggestion.id);
    const applyAll = () => router.post(applyPrompts.url(), { ids: promptIds }, { preserveScroll: true, onStart: () => setIsApplyingAll(true), onFinish: () => setIsApplyingAll(false) });
    const poll = usePoll(3000, { only: ['tuning', 'operationsPanel'] }, { autoStart: false });

    useEffect(() => {
        if (hasPendingPullRequest) {
            poll.start();
        } else {
            poll.stop();
        }

        return () => poll.stop();
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- poll is a new object on every render; only the pending state decides
    }, [hasPendingPullRequest]);

    return (
        <div className="flex flex-col gap-6 px-4 py-4 sm:px-5" data-testid="tuning-suggestions">
            <section aria-labelledby="suggestions-heading">
                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h2 id="suggestions-heading" className="m-0 text-[14px] font-semibold">
                        Suggestions
                    </h2>
                    {(promptIds.length > 1 || isApplyingAll) && (
                        <Button pending={isApplyingAll} pendingLabel="Applying…" onClick={applyAll} data-testid="suggestions-apply-all">
                            Apply all {promptIds.length} prompt changes
                        </Button>
                    )}
                </div>
                {tuning.suggestions.length === 0 ? (
                    <p className="m-0 text-[13px] text-muted" data-testid="suggestions-empty">
                        Nothing to answer. Yak checks the reviews every Monday and suggests changes when it finds a pattern. Nothing changes until an admin applies a suggestion.
                    </p>
                ) : (
                    <ul className="m-0 flex list-none flex-col gap-3 p-0">
                        {tuning.suggestions.map((suggestion) => (
                            <SuggestionCard key={suggestion.id} suggestion={suggestion} isApplyingAll={isApplyingAll} />
                        ))}
                    </ul>
                )}
            </section>

            <section aria-labelledby="applied-heading">
                <h2 id="applied-heading" className="mb-2 text-[14px] font-semibold">
                    Applied suggestions
                </h2>
                {tuning.applied.length === 0 ? (
                    <p className="m-0 text-[13px] text-muted">No suggestion has been applied yet.</p>
                ) : (
                    <StackedTable className="w-full" data-testid="applied-suggestions">
                        <StackedThead>
                            <Tr>
                                <Th>Suggestion</Th>
                                <Th>Applied</Th>
                                <Th>4 weeks before</Th>
                                <Th>4 weeks after</Th>
                                <Th>Result</Th>
                            </Tr>
                        </StackedThead>
                        <StackedTbody>
                            {tuning.applied.map((row) => (
                                <StackedTr key={row.id} data-testid={`applied-${row.id}`}>
                                    <StackedTd label="Suggestion">
                                        {row.title}
                                        <span className="block text-[11.5px] text-muted">{row.scope === 'global' ? 'Global' : row.scope}</span>
                                        {row.pullRequestUrl !== null && (
                                            <a href={row.pullRequestUrl} target="_blank" rel="noreferrer" className="text-[11.5px] text-accent-text hover:underline">
                                                Open the pull request
                                            </a>
                                        )}
                                    </StackedTd>
                                    <StackedTd label="Applied" className="text-muted">
                                        {formatWhen(row.appliedAt)}
                                        {row.appliedBy !== null && <span className="block text-[11.5px]">{row.appliedBy}</span>}
                                    </StackedTd>
                                    <StackedTd label="4 weeks before" className="tnum text-muted">
                                        {metrics(row.before)}
                                    </StackedTd>
                                    <StackedTd label="4 weeks after" className="tnum text-muted">
                                        {metrics(row.after)}
                                    </StackedTd>
                                    <StackedTd label="Result">
                                        <Badge tone={row.state === 'reverted' ? 'neutral' : VERDICT[row.verdict].tone} data-testid={`applied-verdict-${row.id}`}>
                                            {row.state === 'reverted' ? 'Reverted' : VERDICT[row.verdict].label}
                                        </Badge>
                                    </StackedTd>
                                </StackedTr>
                            ))}
                        </StackedTbody>
                    </StackedTable>
                )}
            </section>
        </div>
    );
}
