import { cn } from '@geocodio/console-ui';
import { Check, ChevronLeft, ChevronRight, ExternalLink, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Prose } from '@/components/Prose';
import { SEVERITY_DOT, severityLabel } from '@/components/threads/reviews/reviewWords';
import type { ReviewFindingDetail } from '@/types/reviews';

type TabId = 'proof' | 'change' | 'discussion';

const TAB_LABEL: Record<TabId, string> = { proof: 'Proof', change: 'Proposed change', discussion: 'Discussion' };

/** The tabs a finding has: Proof when a deep review candidate backs it, Proposed change when it carries one, and always Discussion. */
export function tabsOf(finding: ReviewFindingDetail): TabId[] {
    return [...(finding.proofRun !== null || finding.evidence !== null ? (['proof'] as const) : []), ...(finding.change !== null ? (['change'] as const) : []), 'discussion'];
}

/** A small diff of the proposed change: the lines to replace, then the lines to write. */
function ChangeDiff({ change }: { change: NonNullable<ReviewFindingDetail['change']> }) {
    return (
        <div className="overflow-x-auto rounded-control border border-hair bg-app font-mono text-[12px] leading-5" data-testid="finding-change-diff">
            {change.original.map((line, index) => (
                <div key={`o${index}`} className="flex w-max min-w-full bg-fail/10">
                    <span aria-hidden className="w-5 shrink-0 select-none text-center text-fail">−</span>
                    <span className="whitespace-pre pr-2">{line}</span>
                </div>
            ))}
            {change.replacement.map((line, index) => (
                <div key={`r${index}`} className="flex w-max min-w-full bg-ok/10">
                    <span aria-hidden className="w-5 shrink-0 select-none text-center text-ok">+</span>
                    <span className="whitespace-pre pr-2">{line}</span>
                </div>
            ))}
            {change.original.length === 0 && change.replacement.length === 0 && <p className="m-0 px-2 py-1 text-muted">Delete the lines this finding points at.</p>}
        </div>
    );
}

function ProofPanel({ finding }: { finding: ReviewFindingDetail }) {
    const run = finding.proofRun;

    return (
        <div className="flex flex-col gap-2" data-testid="finding-proof">
            {finding.evidence !== null && <p className="m-0 text-[13px] leading-snug text-body">{finding.evidence}</p>}
            {run?.command != null && (
                <div>
                    <p className="m-0 mb-1 text-[11.5px] font-medium text-muted">Command</p>
                    <pre className="m-0 overflow-x-auto rounded-control border border-hair bg-app px-2 py-1 font-mono text-[12px]">{run.command}</pre>
                </div>
            )}
            {run?.output != null && (
                <div>
                    <p className="m-0 mb-1 text-[11.5px] font-medium text-muted">Output</p>
                    <pre className="m-0 max-h-48 overflow-auto rounded-control border border-hair bg-app px-2 py-1 font-mono text-[12px]">{run.output}</pre>
                </div>
            )}
            {run?.scriptPath != null && (
                <p className="m-0 text-[12px] text-muted">
                    Test script: <code className="font-mono text-body">{run.scriptPath}</code>
                </p>
            )}
        </div>
    );
}

function DiscussionPanel({ finding }: { finding: ReviewFindingDetail }) {
    const { discussion } = finding;
    const reactions = (discussion.thumbsUp ?? 0) + (discussion.thumbsDown ?? 0);

    return (
        <div className="flex flex-col gap-2 text-[13px]" data-testid="finding-discussion">
            <p className="m-0 text-muted">
                {finding.placement === 'capped'
                    ? "Not posted: this finding was past the review's limit, so it is only here."
                    : finding.placement === 'inline'
                      ? "Posted on GitHub as an inline comment. Replies to Yak's comments are on GitHub."
                      : 'Part of the review text on GitHub.'}
                {reactions > 0 && ` 👍 ${discussion.thumbsUp ?? 0} 👎 ${discussion.thumbsDown ?? 0}`}
            </p>
            {discussion.threads.map((thread, index) => (
                <div key={index} className="rounded-control border border-hair" data-testid="finding-thread">
                    <p className="m-0 border-b border-hair px-2 py-1 text-[12px] text-muted">
                        {thread.login} commented on this line{thread.isResolved ? ' · resolved' : ''}
                    </p>
                    {thread.comments.map((comment, position) => (
                        <div key={position} className="px-2 py-1.5">
                            <p className="m-0 text-[12px] font-medium text-body">{comment.author}</p>
                            <Prose html={comment.bodyHtml} />
                        </div>
                    ))}
                </div>
            ))}
        </div>
    );
}

type Props = {
    finding: ReviewFindingDetail;
    /** 1-based place among the open findings of the pull request. */
    position: number;
    total: number;
    onStep: (delta: -1 | 1) => void;
    onClose: () => void;
    /** A sentence about where the finding sits when it is not under its own line, such as "not in this thread's changes". */
    note?: string | null;
};

/**
 * One finding under the line it points at: its severity, source and proof, the words, three tabs, and a link to GitHub.
 * It only reads; layer 4 adds the actions.
 */
export function FindingBox({ finding, position, total, onStep, onClose, note = null }: Props) {
    const tabs = tabsOf(finding);
    const [tab, setTab] = useState<TabId>(tabs[0]);
    const box = useRef<HTMLElement>(null);

    // A box opens where it was asked for: scroll it into view when it appears.
    useEffect(() => {
        box.current?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }, []);

    return (
        <section ref={box} className="flex flex-col gap-2 border-l-2 border-warn bg-panel px-3 py-2.5" aria-label={`Review finding ${position} of ${total}`} data-testid="review-finding-box" data-finding-id={finding.id} data-severity={finding.severity}>
            <header className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px]">
                <span className="inline-flex items-center gap-1.5 font-medium text-body" data-testid="finding-severity">
                    <span aria-hidden className={cn('size-2 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : SEVERITY_DOT[finding.severity])} />
                    {severityLabel(finding)}
                </span>
                <span className="text-muted" data-testid="finding-source">· {finding.source === 'deep' ? 'Deep review' : 'Yak'}</span>
                {finding.proof !== null && (
                    <span className="inline-flex items-center gap-1 text-muted" data-testid="finding-proof-mark">
                        <Check size={11} aria-hidden />
                        {finding.proof}
                    </span>
                )}
                <span className="grow" />
                <span className="inline-flex items-center gap-0.5 text-muted" data-testid="finding-nav">
                    <button type="button" onClick={() => onStep(-1)} disabled={total < 2} aria-label="Previous finding" className="inline-flex size-6 cursor-pointer items-center justify-center rounded-[6px] hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:opacity-40" data-testid="finding-prev">
                        <ChevronLeft size={14} aria-hidden />
                    </button>
                    <span className="tnum min-w-[5.5rem] text-center" data-testid="finding-position">
                        Finding {position} of {total}
                    </span>
                    <button type="button" onClick={() => onStep(1)} disabled={total < 2} aria-label="Next finding" className="inline-flex size-6 cursor-pointer items-center justify-center rounded-[6px] hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:opacity-40" data-testid="finding-next">
                        <ChevronRight size={14} aria-hidden />
                    </button>
                    <button type="button" onClick={onClose} aria-label="Close finding" className="ml-1 inline-flex size-6 cursor-pointer items-center justify-center rounded-[6px] hover:bg-panel-2 hover:text-body" data-testid="finding-close">
                        <X size={13} aria-hidden />
                    </button>
                </span>
            </header>
            <p className="m-0 font-mono text-[12px] text-muted" data-testid="finding-location">
                {finding.file}:{finding.line}
            </p>
            {note !== null && (
                <p className="m-0 text-[12px] text-muted" data-testid="finding-note">
                    {note}
                </p>
            )}
            <Prose html={finding.bodyHtml} />
            <div role="tablist" aria-label="Finding details" className="flex gap-1 border-b border-hair">
                {tabs.map((id) => (
                    <button key={id} type="button" role="tab" id={`finding-tab-${finding.id}-${id}`} aria-selected={tab === id} aria-controls={`finding-panel-${finding.id}`} onClick={() => setTab(id)} className={cn('-mb-px cursor-pointer border-b-2 px-2 py-1 text-[12.5px]', tab === id ? 'border-accent font-medium text-body' : 'border-transparent text-muted hover:text-body')} data-testid={`finding-tab-${id}`}>
                        {TAB_LABEL[id]}
                    </button>
                ))}
            </div>
            <div role="tabpanel" id={`finding-panel-${finding.id}`} aria-labelledby={`finding-tab-${finding.id}-${tab}`}>
                {tab === 'proof' && <ProofPanel finding={finding} />}
                {tab === 'change' && finding.change !== null && <ChangeDiff change={finding.change} />}
                {tab === 'discussion' && <DiscussionPanel finding={finding} />}
            </div>
            {finding.githubUrl !== null && (
                <footer className="flex justify-end">
                    <a href={finding.githubUrl} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-[12.5px] text-muted hover:text-body hover:underline" data-testid="finding-github-link">
                        View on GitHub
                        <ExternalLink size={12} aria-hidden />
                    </a>
                </footer>
            )}
        </section>
    );
}

function plainText(html: string): string {
    return (new DOMParser().parseFromString(html, 'text/html').body.textContent ?? '').replace(/\s+/g, ' ').trim();
}

/** A finding that is not the one in focus: a dot and its first words, which open it. */
export function FindingMarker({ finding, touch, onOpen }: { finding: ReviewFindingDetail; touch?: string; onOpen: () => void }) {
    return (
        <button type="button" onClick={onOpen} className="flex w-full cursor-pointer items-center gap-2 border-l-2 border-hair px-3 py-1 text-left text-[12.5px] text-muted hover:bg-panel-2" data-testid="review-finding-marker" data-finding-id={finding.id}>
            <span aria-hidden className={cn('size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : SEVERITY_DOT[finding.severity])} />
            <span className="shrink-0 font-medium text-body">{severityLabel(finding)}</span>
            <span className="min-w-0 flex-1 truncate">{plainText(finding.bodyHtml)}</span>
            {touch !== undefined && <span className="shrink-0 text-[11.5px]">{touch}</span>}
        </button>
    );
}
