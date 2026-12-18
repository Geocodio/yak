import { router } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Check, ChevronRight, ExternalLink, ScanSearch } from 'lucide-react';
import { useState } from 'react';
import { Prose } from '@/components/Prose';
import { FindingRating } from '@/components/prReviews/FindingRating';
import { initiallyTicked } from '@/components/threads/reviews/reviewAddress';
import { clockTime, codeParts, SEVERITY_DOT, shownFindings } from '@/components/threads/reviews/reviewWords';
import { apply as applyFixes } from '@/routes/threads/reviews';
import { useReviewCodeActions, type ReviewPullRequestRef } from '@/threads/panels/review/reviewFocus';
import type { ReviewEvent, ReviewFindingLine } from '@/types/reviews';

const TONE_TEXT = { fail: 'text-fail', warn: 'text-warn', ok: 'text-ok' } as const;
const PROOF_WORDS = { reproduced: 'reproduced', traced: 'traced' } as const;

/** The words of a finding, with its inline code in the monospace font. */
function Sentence({ text }: { text: string }) {
    return (
        <>
            {codeParts(text).map((part, index) =>
                part.isCode ? (
                    <code key={index} className="rounded bg-panel-2 px-1 font-mono text-[12px]">
                        {part.text}
                    </code>
                ) : (
                    <span key={index}>{part.text}</span>
                ),
            )}
        </>
    );
}

/** A tick box beside a finding, on a quick card that offers Apply. */
type FindingTick = { ticked: number[]; onToggle: (id: number) => void };

export function FindingLine({ finding, pullRequest, tick }: { finding: ReviewFindingLine; pullRequest: ReviewPullRequestRef; tick?: FindingTick }) {
    const actions = useReviewCodeActions();
    const place = `${finding.file}:${finding.line}`;

    return (
        <li className="flex gap-2.5 px-3 py-2" data-testid={`review-finding-${finding.id}`} data-severity={finding.severity}>
            {tick !== undefined && (
                <input type="checkbox" checked={tick.ticked.includes(finding.id)} onChange={() => tick.onToggle(finding.id)} aria-label={`Apply the fix at ${place}`} className="mt-[3px] size-4 shrink-0 cursor-pointer accent-[var(--color-accent)]" data-testid={`review-apply-tick-${finding.id}`} />
            )}
            <span aria-hidden className={cn('mt-[7px] size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : SEVERITY_DOT[finding.severity])} />
            <div className="min-w-0 flex-1">
                <div className="flex items-center gap-2">
                    {actions === null ? (
                        <div className="min-w-0 flex-1 truncate font-mono text-[12px] text-muted" title={place}>
                            {place}
                        </div>
                    ) : (
                        <button type="button" onClick={() => actions.openFinding(pullRequest, finding.id)} className="block min-w-0 flex-1 cursor-pointer truncate text-left font-mono text-[12px] text-muted hover:text-accent-text hover:underline" title={`Show ${place} in the code`} data-testid={`review-finding-open-${finding.id}`}>
                            {place}
                        </button>
                    )}
                    <FindingRating findingId={finding.id} rating={finding.rating} />
                </div>
                <p className="m-0 mt-0.5 text-[13px] leading-snug text-body">
                    <span className="sr-only">{finding.isQuestion ? 'Question: ' : finding.severity === 'must_fix' ? 'Must fix: ' : finding.severity === 'should_fix' ? 'Should fix: ' : 'Nit: '}</span>
                    <Sentence text={finding.body} />
                </p>
                {finding.proof !== null && (
                    <p className="m-0 mt-0.5 inline-flex items-center gap-1 text-[11.5px] text-muted" data-testid={`review-proof-${finding.id}`}>
                        <Check size={11} aria-hidden />
                        {PROOF_WORDS[finding.proof]}
                    </p>
                )}
            </div>
        </li>
    );
}

/** A list of findings with its first few shown and the rest behind "N more findings". */
export function FindingList({ findings, testId, pullRequest, tick }: { findings: ReviewFindingLine[]; testId: string; pullRequest: ReviewPullRequestRef; tick?: FindingTick }) {
    const [isOpen, setIsOpen] = useState(false);
    const { shown, more } = shownFindings(findings);

    return (
        <>
            {shown.length > 0 && (
                <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0" data-testid={testId}>
                    {shown.map((finding) => (
                        <FindingLine key={finding.id} finding={finding} pullRequest={pullRequest} tick={tick} />
                    ))}
                    {isOpen && more.map((finding) => <FindingLine key={finding.id} finding={finding} pullRequest={pullRequest} tick={tick} />)}
                </ul>
            )}
            {more.length > 0 && (
                <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen((open) => !open)} className="flex w-full cursor-pointer items-center gap-1.5 border-t border-hair px-3 py-2 text-left text-[12.5px] text-muted hover:bg-panel-2" data-testid={`${testId}-more`}>
                    <ChevronRight size={13} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isOpen && 'rotate-90')} />
                    {isOpen ? 'Fewer findings' : `${more.length} more ${more.length === 1 ? 'finding' : 'findings'}`}
                </button>
            )}
        </>
    );
}

/** A clean review's header: the mascot stands in front of the card's corner and an LGTM stamp lands on the right. */
function LooksGoodToMe({ event, aux }: { event: ReviewEvent; aux: string[] }) {
    return (
        <header className="flex min-h-14 items-center gap-3 py-3 pr-3 pl-[104px]" data-testid="review-result-clean">
            <img src="/mascot-lgtm.webp" alt="" width={70} height={91} className="lgtm-mascot pointer-events-none absolute -top-10 left-4 z-[1] h-[91px] w-auto select-none" draggable={false} />
            <div className="min-w-0 flex-1">
                <p className="m-0 text-[13.5px]">
                    <strong className="font-semibold text-body">Yak reviewed #{event.pullRequest.number}</strong>
                    {event.verdict !== null && (
                        <span className="font-semibold text-ok" data-testid="review-result-verdict">
                            {' '}
                            · {event.verdict}
                        </span>
                    )}
                </p>
                <p className="tnum m-0 mt-0.5 text-[12px] text-muted">{['Nothing to fix', ...aux].join(' · ')}</p>
            </div>
            <span aria-hidden className="lgtm-stamp" data-testid="review-lgtm-stamp">
                <span className="lgtm-stamp-ring">{event.verdict === 'Approved' ? 'Approved' : 'Yak'}</span>
                <span className="lgtm-stamp-word">LGTM</span>
                <span className="lgtm-stamp-ring">#{event.pullRequest.number}</span>
            </span>
        </header>
    );
}

/**
 * What happened when a review round posted: its verdict, the most severe open findings, the reviewer's notes, and a
 * link to the review on GitHub. It is history, so it holds no counts, spinners or buttons that start work, except on a
 * quick review: there the choice lives on the card, with a tick per finding and Apply.
 */
export function ReviewResultCard({ event, threadId, canApply = false }: { event: ReviewEvent; threadId?: string; canApply?: boolean }) {
    const [isNotesOpen, setIsNotesOpen] = useState(false);
    const [ticked, setTicked] = useState(() => initiallyTicked(event.findings));
    const [isApplying, setIsApplying] = useState(false);
    const tick = canApply && threadId !== undefined ? { ticked, onToggle: (id: number) => setTicked((ids) => (ids.includes(id) ? ids.filter((other) => other !== id) : [...ids, id])) } : undefined;
    const hasNotes = event.summaryHtml.trim() !== '';
    const isClean = event.findings.length === 0 && event.totalFindings === 0;
    const aux = [event.isFollowUp ? 'follow-up review' : 'fast review', event.sha?.slice(0, 7), clockTime(event.at)].filter((part): part is string => part !== undefined && part !== null);

    return (
        <section className={cn('ml-9 rounded-card border border-hair bg-panel', isClean ? 'relative mt-12' : 'overflow-hidden')} aria-label={`Yak's review of #${event.pullRequest.number}`} data-testid="review-result-card" data-pull-request={event.pullRequest.number}>
            {isClean ? (
                <LooksGoodToMe event={event} aux={aux} />
            ) : (
                <header className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 px-3 py-2.5 text-[13px]">
                    <ScanSearch size={14} aria-hidden className="self-center text-muted" />
                    <strong className="font-semibold text-body">Yak reviewed #{event.pullRequest.number}</strong>
                    {event.verdict !== null && (
                        <span className={cn('font-medium', event.verdictTone === null ? 'text-body' : TONE_TEXT[event.verdictTone])} data-testid="review-result-verdict">
                            · {event.verdict}
                        </span>
                    )}
                    <span className="tnum ml-auto text-[12px] text-muted">{aux.join(' · ')}</span>
                </header>
            )}
            {event.findings.length > 0 ? (
                <div className="border-t border-hair">
                    <FindingList findings={event.findings} testId={`review-findings-${event.key}`} pullRequest={event.pullRequest} tick={tick} />
                </div>
            ) : isClean ? null : (
                <p className="m-0 border-t border-hair px-3 py-2 text-[12.5px] text-muted" data-testid="review-result-clean">
                    Every finding has been settled.
                </p>
            )}
            {hasNotes && (
                <div className="border-t border-hair">
                    <button type="button" aria-expanded={isNotesOpen} onClick={() => setIsNotesOpen((open) => !open)} className="flex w-full cursor-pointer items-center gap-1.5 px-3 py-2 text-left text-[12.5px] text-muted hover:bg-panel-2" data-testid="review-notes-toggle">
                        <ChevronRight size={13} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isNotesOpen && 'rotate-90')} />
                        For the reviewer
                    </button>
                    {isNotesOpen && (
                        <div className="px-3 pb-3" data-testid="review-notes">
                            <Prose html={event.summaryHtml} />
                        </div>
                    )}
                </div>
            )}
            {tick !== undefined && threadId !== undefined && (
                <div className="flex items-center justify-end gap-2 border-t border-hair px-3 py-2" data-testid="review-apply">
                    <span className="mr-auto text-[12px] text-muted">Quick review: Yak applies the ticked fixes in a short turn.</span>
                    <Button
                        variant="primary"
                        disabled={ticked.length === 0}
                        pending={isApplying}
                        onClick={() => {
                            setIsApplying(true);
                            router.post(applyFixes.url([threadId, event.pullRequest.number]), { findings: ticked, repo: event.pullRequest.repo }, { preserveScroll: true, onFinish: () => setIsApplying(false) });
                        }}
                        data-testid="review-apply-button"
                    >
                        Apply {ticked.length} {ticked.length === 1 ? 'fix' : 'fixes'}
                    </Button>
                </div>
            )}
            {event.githubUrl !== null && (
                <footer className="flex justify-end border-t border-hair px-3 py-2">
                    <a href={event.githubUrl} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-[12.5px] text-muted hover:text-body hover:underline" data-testid="review-github-link">
                        GitHub
                        <ExternalLink size={12} aria-hidden />
                    </a>
                </footer>
            )}
        </section>
    );
}
