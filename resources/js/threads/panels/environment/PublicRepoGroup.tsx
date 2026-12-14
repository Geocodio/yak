import { usePage } from '@inertiajs/react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import type { ThreadPageData } from '@/types/threads';
import { OverviewGroup } from './OverviewRow';
import { PublicRepoLimits } from './PublicRepoLimits';

/** What Yak can use and what is off in a thread that works in a public repo; nothing for any other thread. */
export function PublicRepoGroup() {
    const { publicRepoLimits } = usePage<ThreadPageData & Record<string, unknown>>().props;

    if (publicRepoLimits === undefined) {
        return null;
    }

    return (
        <OverviewGroup testId="overview-public-repo">
            <PublicRepoBadge className="mb-3" />
            <PublicRepoLimits limits={publicRepoLimits} />
        </OverviewGroup>
    );
}
