import { Link, router, usePoll } from '@inertiajs/react';
import { Badge, Button, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, Th, Tr } from '@geocodio/console-ui';
import { useEffect } from 'react';
import { formatWhen } from '@/lib/format';
import { apply, dismiss, openPullRequest } from '@/routes/pr-reviews/suggestions';
import { show as showPrompt } from '@/routes/prompts';
import type { ReviewTuning, ReviewTuningAppliedRow, ReviewTuningMetrics, ReviewTuningSuggestion } from '@/types/prReviews';

const KIND_LABEL: Record<ReviewTuningSuggestion['kind'], string> = { prompt: 'Prompt', deep_review: 'Deep review', path_excludes: 'Path filters', tier: 'Tier' };
const VERDICT: Record<ReviewTuningAppliedRow['verdict'], { label: string; tone: 'ok' | 'fail' | 'neutral' }> = {
    helping: { label: 'Helping', tone: 'ok' },
    worse: { label: 'Worse', tone: 'fail' },
    measuring: { label: 'Measuring', tone: 'neutral' },
};

const metrics = (value: ReviewTuningMetrics | null): string => (value === null ? '—' : `${value.downRate === null ? 'no thumbs' : `${value.downRate}% 👎`}, ${value.misses} ${value.misses === 1 ? 'miss' : 'misses'}`);

function DiffLines({ diff }: { diff: ReviewTuningSuggestion['diff'] }) {
    return (
        <div className="overflow-hidden rounded-control border border-hair font-mono text-[12px]" data-testid="suggestion-diff">
            {diff.map((line, index) => (
                <div key={index} className="border-b border-hair last:border-b-0">
                    <div className="px-2 pt-1 font-sans text-[11px] text-faint">{line.label}</div>
                    {line.before !== null && <div className="whitespace-pre-wrap break-words bg-fail-soft px-2 py-0.5 text-fail">− {line.before}</div>}
                    <div className="whitespace-pre-wrap break-words bg-ok-soft px-2 py-0.5 text-ok">+ {line.after}</div>
                </div>
            ))}
        </div>
    );
}

function SuggestionCard({ suggestion }: { suggestion: ReviewTuningSuggestion }) {
    const answer = (route: typeof apply) => router.post(route.url(suggestion.id), {}, { preserveScroll: true });
    const isOpeningPullRequest = suggestion.pullRequest?.status === 'pending';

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
            <div className="flex flex-wrap items-center gap-2">
                {suggestion.kind === 'prompt' ? (
                    <Link href={`${showPrompt.url(suggestion.promptSlug ?? '')}?suggestion=${suggestion.id}`} className="inline-flex h-8 items-center rounded-control bg-brand px-3 text-[13px] font-medium text-accent-ink hover:opacity-90" data-testid={`suggestion-apply-${suggestion.id}`}>
                        {suggestion.canPrefillPrompt ? 'Open in the prompt editor' : 'Open the prompt editor'}
                    </Link>
                ) : suggestion.isLockedByFile ? (
                    <Button variant="primary" pending={isOpeningPullRequest} pendingLabel="Opening the pull request…" onClick={() => answer(openPullRequest)} data-testid={`suggestion-open-pr-${suggestion.id}`}>
                        Open as PR
                    </Button>
                ) : (
                    <Button variant="primary" onClick={() => answer(apply)} data-testid={`suggestion-apply-${suggestion.id}`}>
                        Apply
                    </Button>
                )}
                <Button variant="tertiary" onClick={() => answer(dismiss)} data-testid={`suggestion-dismiss-${suggestion.id}`}>
                    Dismiss
                </Button>
            </div>
        </li>
    );
}

/** The weekly check's suggestions for an admin, and how the ones already applied did. */
export function TuningSuggestions({ tuning }: { tuning: ReviewTuning }) {
    const hasPendingPullRequest = tuning.suggestions.some((suggestion) => suggestion.pullRequest?.status === 'pending');
    const poll = usePoll(3000, { only: ['tuning'] }, { autoStart: false });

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
                <h2 id="suggestions-heading" className="mb-2 text-[14px] font-semibold">
                    Suggestions
                </h2>
                {tuning.suggestions.length === 0 ? (
                    <p className="m-0 text-[13px] text-muted" data-testid="suggestions-empty">
                        Nothing to answer. Yak checks the reviews every Monday and suggests changes when it finds a pattern. Nothing changes until an admin applies a suggestion.
                    </p>
                ) : (
                    <ul className="m-0 flex list-none flex-col gap-3 p-0">
                        {tuning.suggestions.map((suggestion) => (
                            <SuggestionCard key={suggestion.id} suggestion={suggestion} />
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
