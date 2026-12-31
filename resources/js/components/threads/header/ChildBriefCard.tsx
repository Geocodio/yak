import { cn } from '@geocodio/console-ui';
import { ArrowUpRight } from 'lucide-react';
import { useId, useState } from 'react';
import { Fold } from '@/components/Fold';
import { FoldLine, LineTime } from '@/components/threads/conversation/FoldLine';
import type { ThreadPageData } from '@/types/threads';

/** What the main thread asked this sub-thread to do, as one line above the conversation; it opens to the whole brief. */
export function ChildBriefCard({ brief, parentTitle, modelLabel, isInline = false }: { brief: NonNullable<ThreadPageData['brief']>; parentTitle: string; modelLabel: string | null; /** Inside the conversation, which has the padding already. */ isInline?: boolean }) {
    const bodyId = useId();
    const [isOpen, setIsOpen] = useState(false);

    return (
        <div className={cn('text-[13px]', !isInline && 'border-b border-hair px-4 py-1.5 sm:px-8')} data-testid="child-brief" data-open={isOpen}>
            <div className="@container mx-auto max-w-[760px]">
                <FoldLine
                    isOpen={isOpen}
                    onToggle={() => setIsOpen((value) => !value)}
                    bodyId={bodyId}
                    testId="child-brief-toggle"
                    icon={
                        <span className="grid size-5 shrink-0 place-items-center rounded-[6px] bg-info-soft text-info">
                            <ArrowUpRight size={13} aria-hidden />
                        </span>
                    }
                    meta={<LineTime at={brief.startedAt} />}
                >
                    <span className="font-medium">Brief:</span> {brief.text}
                </FoldLine>
                <Fold isOpen={isOpen}>
                        <div id={bodyId} className="mb-2 ml-[30px] max-h-[40dvh] overflow-y-auto" tabIndex={0} role="region" aria-label="Brief" data-testid="child-brief-body">
                            <p className="leading-relaxed whitespace-pre-wrap wrap-break-word text-body">{brief.text}</p>
                            <p className="mt-2 text-[12px] text-muted">
                                From {parentTitle}
                                {modelLabel !== null && ` · ${modelLabel}`}
                                {brief.branch && (
                                    <>
                                        {' · Works on '}
                                        <span className="font-mono">{brief.branch}</span>
                                    </>
                                )}
                            </p>
                        </div>
                </Fold>
            </div>
        </div>
    );
}
