import { ChevronRight } from 'lucide-react';
import { useDocsUrl } from '@/lib/docsUrl';
import type { PanelProps } from '@/threads/panels';
import type { ThreadEnvironment } from '@/types/thread-changes';
import { AccessGroup } from './AccessGroup';
import { CapacityBlock } from './CapacityBlock';
import { OverviewGroup } from './OverviewRow';
import { RunDetailsGroup } from './RunDetailsGroup';
import { SandboxState } from './StatusGroup';

/** The details that most visits never need, folded: the sandbox, how to get into it, the limits and what the runs took. */
export function FoldGroup(props: PanelProps & { environment: ThreadEnvironment | null }) {
    const { environment } = props;
    const docsUrl = useDocsUrl('threads/');

    return (
        <details className="group border-b border-hair last:border-b-0" data-testid="overview-fold">
            <summary className="flex min-h-11 cursor-pointer list-none items-center gap-1.5 px-4 py-3 text-[13px] text-muted hover:text-body [&::-webkit-details-marker]:hidden" data-testid="overview-fold-summary">
                <ChevronRight size={14} className="shrink-0 transition-transform duration-150 group-open:rotate-90 motion-reduce:transition-none" aria-hidden />
                Sandbox and run details
            </summary>
            <div className="border-t border-hair">
                {environment !== null && (
                    <OverviewGroup testId="overview-sandbox">
                        <SandboxState composerState={props.composerState} environment={environment} />
                    </OverviewGroup>
                )}
                {environment !== null && <AccessGroup {...props} environment={environment} />}
                <CapacityBlock capacity={props.capacity ?? null} accountName={props.accountName ?? null} />
                <RunDetailsGroup {...props} />
                <p className="m-0 border-t border-hair px-4 py-3">
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-[12.5px] text-accent-text hover:underline">
                        How threads and sandboxes work
                    </a>
                </p>
            </div>
        </details>
    );
}
