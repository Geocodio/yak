import { FileText, SquareCheckBig } from 'lucide-react';
import { useState } from 'react';
import { Fold } from '@/components/Fold';
import { Prose } from '@/components/Prose';
import type { WorkSummary } from '@/types/thread-events';
import { SummaryPoints, SummaryToggle } from './SummaryPoints';

/** The closing summary of work without a pull request as one card: what changed and what to check, with the rest folded. */
export function WorkSummaryCard({ summary }: { summary: WorkSummary }) {
    const [isOpen, setIsOpen] = useState(false);
    const canOpen = summary.checks.length > 0 || summary.restHtml !== '';

    return (
        <section className="mt-1.5 overflow-hidden rounded-xl border border-hair bg-panel" aria-label="Summary" data-testid="work-summary">
            <div className="flex items-center gap-2.5 border-b border-hair px-4 py-2.5">
                <FileText className="size-4 text-muted" aria-hidden />
                <span className="text-[13.5px] font-semibold text-body">Summary</span>
            </div>

            <Prose html={summary.summaryHtml} className="px-4 py-3" />

            {summary.checks.length > 0 && (
                <div className="mx-4 border-t border-hair pt-2.5 pb-3">
                    <div className="flex items-center gap-2.5 text-[13px] text-body">
                        <SquareCheckBig className="size-4 text-muted" aria-hidden />
                        <span className="font-medium">What to check</span>
                        <span className="text-muted">{summary.checks.length === 1 ? '1 point' : `${summary.checks.length} points`}</span>
                    </div>
                    <SummaryPoints points={summary.checks} isOpen={isOpen} className="mt-2" testId="work-summary-checks" />
                </div>
            )}

            <Fold isOpen={isOpen && summary.restHtml !== ''}>
                <Prose html={summary.restHtml} className="mx-4 border-t border-hair py-3" />
            </Fold>

            {canOpen && <SummaryToggle isOpen={isOpen} onToggle={() => setIsOpen(!isOpen)} testId="work-summary-toggle" />}
        </section>
    );
}
