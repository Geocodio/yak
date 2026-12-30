import { cn } from '@geocodio/console-ui';
import { Prose } from '@/components/Prose';
import { SEVERITY_DOT, severityLabel } from '@/components/threads/reviews/reviewWords';
import type { ReviewFindingDetail } from '@/types/reviews';

/** A small diff of the proposed change: the lines to replace, then the lines to write. */
export function ChangeDiff({ change }: { change: NonNullable<ReviewFindingDetail['change']> }) {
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

export function ProofPanel({ finding }: { finding: ReviewFindingDetail }) {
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

export function DiscussionPanel({ finding }: { finding: ReviewFindingDetail }) {
    const { discussion } = finding;
    const reactions = (discussion.thumbsUp ?? 0) + (discussion.thumbsDown ?? 0);

    return (
        <div className="flex flex-col gap-2 text-[13px]" data-testid="finding-discussion">
            <p className="m-0 text-muted">
                {finding.placement === 'capped'
                    ? "Not posted: this finding was past the check's limit, so it is only here."
                    : finding.placement === 'inline'
                      ? "Posted on GitHub as an inline comment. Replies to Yak's comments are on GitHub."
                      : 'Part of what Yak posted on GitHub.'}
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

function plainText(html: string): string {
    return (new DOMParser().parseFromString(html, 'text/html').body.textContent ?? '').replace(/\s+/g, ' ').trim();
}

/** A finding on a line of the diff: a dot and its first words, which open it in the Review tab. */
export function FindingMarker({ finding, touch, onOpen }: { finding: ReviewFindingDetail; touch?: string; onOpen: () => void }) {
    return (
        <button type="button" onClick={onOpen} title="Open in Feedback" className="mx-2 my-1 flex w-[calc(100%-1rem)] cursor-pointer items-center gap-2 rounded-control border border-hair bg-panel px-3 py-1 text-left text-[12.5px] text-muted hover:bg-panel-2" data-testid="review-finding-marker" data-finding-id={finding.id}>
            <span aria-hidden className={cn('size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint bg-transparent' : SEVERITY_DOT[finding.severity])} />
            <span className="shrink-0 font-medium text-body">{severityLabel(finding)}</span>
            <span className="min-w-0 flex-1 truncate">{plainText(finding.bodyHtml)}</span>
            {touch !== undefined && <span className="shrink-0 text-[11.5px]">{touch}</span>}
        </button>
    );
}
