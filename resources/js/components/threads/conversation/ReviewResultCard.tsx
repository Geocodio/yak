import { cn } from '@geocodio/console-ui';
import { Check, ChevronRight, ExternalLink, ScanSearch } from 'lucide-react';
import { useState } from 'react';
import { Prose } from '@/components/Prose';
import { clockTime, codeParts, shownFindings } from '@/components/threads/reviews/reviewWords';
import type { ReviewEvent, ReviewFindingLine } from '@/types/reviews';

const DOT_CLASS: Record<ReviewFindingLine['severity'], string> = { must_fix: 'bg-fail', should_fix: 'bg-warn', consider: 'bg-faint' };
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

export function FindingLine({ finding }: { finding: ReviewFindingLine }) {
    return (
        <li className="flex gap-2.5 px-3 py-2" data-testid={`review-finding-${finding.id}`} data-severity={finding.severity}>
            <span aria-hidden className={cn('mt-[7px] size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : DOT_CLASS[finding.severity])} />
            <div className="min-w-0 flex-1">
                <div className="truncate font-mono text-[12px] text-muted" title={`${finding.file}:${finding.line}`}>
                    {finding.file}:{finding.line}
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
export function FindingList({ findings, testId }: { findings: ReviewFindingLine[]; testId: string }) {
    const [isOpen, setIsOpen] = useState(false);
    const { shown, more } = shownFindings(findings);

    return (
        <>
            {shown.length > 0 && (
                <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0" data-testid={testId}>
                    {shown.map((finding) => (
                        <FindingLine key={finding.id} finding={finding} />
                    ))}
                    {isOpen && more.map((finding) => <FindingLine key={finding.id} finding={finding} />)}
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

/** A review with nothing to fix: the mascot, in sunglasses, says so. */
function LooksGoodToMe() {
    return (
        <div className="flex items-end gap-3 border-t border-hair bg-gradient-to-b from-ok-soft/60 to-transparent px-4 pt-3" data-testid="review-result-clean">
            <img src="/mascot-lgtm.webp" alt="" width={92} height={120} className="lgtm-mascot -mb-px h-[120px] w-auto shrink-0 select-none" draggable={false} />
            <div className="lgtm-bubble relative mb-6 rounded-[14px] border border-hair bg-panel px-4 py-2.5 shadow-card">
                <span aria-hidden className="absolute bottom-3 -left-[7px] size-3 rotate-45 border-b border-l border-hair bg-panel" />
                <p className="m-0 text-[22px] leading-none font-bold tracking-tight text-ok">LGTM</p>
                <p className="m-0 mt-1 text-[12.5px] text-muted">No findings. Nothing to fix.</p>
            </div>
        </div>
    );
}

/**
 * What happened when a review round posted: its verdict, the most severe open findings, the reviewer's notes, and a
 * link to the review on GitHub. It is history, so it holds no counts, spinners or buttons that start work.
 */
export function ReviewResultCard({ event }: { event: ReviewEvent }) {
    const [isNotesOpen, setIsNotesOpen] = useState(false);
    const hasNotes = event.summaryHtml.trim() !== '';
    const aux = [event.isFollowUp ? 'follow-up review' : 'fast review', event.sha?.slice(0, 7), clockTime(event.at)].filter((part): part is string => part !== undefined && part !== null);

    return (
        <section className="ml-9 overflow-hidden rounded-card border border-hair bg-panel" aria-label={`Yak's review of #${event.pullRequest.number}`} data-testid="review-result-card" data-pull-request={event.pullRequest.number}>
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
            {event.findings.length > 0 ? (
                <div className="border-t border-hair">
                    <FindingList findings={event.findings} testId={`review-findings-${event.key}`} />
                </div>
            ) : event.totalFindings > 0 ? (
                <p className="m-0 border-t border-hair px-3 py-2 text-[12.5px] text-muted" data-testid="review-result-clean">
                    Every finding has been settled.
                </p>
            ) : (
                <LooksGoodToMe />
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
