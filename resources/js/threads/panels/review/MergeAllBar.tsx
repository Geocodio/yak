import { cn } from '@geocodio/console-ui';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { ActionButton, Spinner } from '@/components/threads/header/merge/ui';
import { namesOf } from '@/threads/reviewStatus';
import type { ThreadReviews } from '@/types/reviews';

/** The review bar when several pull requests can merge together: how many, how far their merge is, or where it stopped. */
export function MergeAllBar({ ready, canDrive, menuId }: { ready: ThreadReviews['mergeAll'] | null; canDrive: boolean; menuId: string }) {
    const { mergeAllProgress: progress, stoppedMerge: stopped, showStoppedMerge, setOpenMenu } = usePullRequestFlow();
    const numbers = ready?.numbers ?? [];
    const isAll = numbers.length === ready?.openCount;
    const names = (list: number[]): string => namesOf(list.map((number) => `#${number}`));
    const [title, detail] = progress !== null
        ? [progress.text, `${progress.merged} of ${progress.total} merged`]
        : stopped !== null
          ? [`Stopped at #${stopped.number}`, `${stopped.merged.length === 0 ? '' : `${names(stopped.merged)} merged. `}${stopped.reason}`]
          : [`${numbers.length}${isAll ? '' : ` of ${ready?.openCount}`} ready to merge`, names(numbers)];

    return (
        <section className={cn('mb-2 flex min-h-12 items-center gap-3 rounded-card border border-hair-strong py-2.5 pr-2.5 pl-3 last:mb-0 max-sm:min-h-14', progress === null && stopped !== null ? 'bg-fail-soft' : 'bg-ok-soft')} aria-label="Merge all" data-testid="merge-all-bar">
            <div className="min-w-0 flex-1 text-[13.5px] leading-5 text-body" role="status">
                <p className="m-0 font-semibold" data-testid="merge-all-bar-title">{title}</p>
                <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="merge-all-bar-detail">{detail}</p>
            </div>
            {progress === null && stopped !== null && <ActionButton onClick={showStoppedMerge} data-testid="merge-all-bar-why">See why</ActionButton>}
            {canDrive && (progress !== null || ready !== null) && (
                <ActionButton variant="go" disabled={progress !== null} className={cn(progress !== null && 'opacity-85')} aria-haspopup="dialog" onClick={() => setOpenMenu(menuId)} data-testid="merge-all-bar-button">
                    {progress !== null && <Spinner />}
                    {progress !== null ? 'Merging…' : isAll ? `Merge all ${numbers.length}` : `Merge ${numbers.length} ready`}
                </ActionButton>
            )}
        </section>
    );
}
