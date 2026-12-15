import { Head, Link } from '@inertiajs/react';
import { Fragment } from 'react';
import { ChangelogDay } from '@/components/changelog/ChangelogDay';
import { AppLayout } from '@/layouts/AppLayout';
import type { ChangelogDayData, ChangelogPageData } from '@/types/changelog';
import type { PageProps } from '@/types/shared';

type Props = PageProps<ChangelogPageData>;

const newestOf = (day: ChangelogDayData): number => Math.max(...[...day.features, ...day.fixes].map((entry) => Date.parse(entry.releasedAt)));

/** The day the "Your last visit" line sits above: the first one older than the visit, when a newer day comes before it. */
function lastVisitIndex(days: ChangelogDayData[], lastSeenAt: string | null): number | null {
    if (lastSeenAt === null) {
        return null;
    }

    const index = days.findIndex((day) => newestOf(day) < Date.parse(lastSeenAt));

    return index > 0 ? index : null;
}

function LastVisit() {
    return (
        <div className="flex items-center gap-3.5 sm:pl-[178px]" data-testid="changelog-last-visit">
            <span aria-hidden className="h-px flex-1 border-t border-dashed border-hair-strong" />
            <span className="rounded-pill border border-hair bg-app px-3 py-1 text-[12px] font-medium text-muted">Your last visit</span>
            <span aria-hidden className="h-px flex-1 border-t border-dashed border-hair-strong" />
        </div>
    );
}

export default function Index({ days, lastSeenAt, earlierUrl }: Props) {
    const dividerAt = lastVisitIndex(days, lastSeenAt);
    let order = 0;

    return (
        <AppLayout>
            <Head title="What's new" />

            <div className="flex-1 overflow-auto" data-testid="changelog-page">
                <div className="mx-auto flex max-w-[1104px] flex-col gap-6 px-4 pb-28 pt-14 sm:gap-11 sm:px-[clamp(20px,5vw,72px)] lg:pb-20">
                    <h1 className="px-1 text-[27px] font-semibold leading-[1.2] sm:pl-[178px] sm:text-[34px] sm:leading-[1.15] sm:tracking-[-0.01em]">What's new in Yak</h1>

                    {days.length === 0 ? (
                        <p className="py-16 text-center text-[13px] text-muted sm:pl-[178px]" data-testid="changelog-empty">No changes yet.</p>
                    ) : (
                        <div className="relative flex flex-col gap-6 sm:gap-11">
                            <span aria-hidden className="absolute bottom-10 left-[144px] top-4 hidden w-0.5 bg-hair sm:block" />
                            {days.map((day, index) => {
                                const firstOrder = order;
                                order += day.features.length;

                                return (
                                    <Fragment key={day.date}>
                                        {index === dividerAt ? <LastVisit /> : null}
                                        <ChangelogDay day={day} firstOrder={firstOrder} />
                                    </Fragment>
                                );
                            })}
                        </div>
                    )}

                    {earlierUrl !== null ? (
                        <div className="sm:pl-[178px]">
                            <Link
                                href={earlierUrl}
                                className="flex h-12 items-center justify-center rounded-[10px] border border-hair-strong bg-panel px-4 text-[14px] font-medium text-body hover:bg-panel-2 sm:inline-flex sm:h-10 sm:rounded-control sm:text-[13.5px]"
                                data-testid="changelog-earlier"
                            >
                                Show earlier changes
                            </Link>
                        </div>
                    ) : null}
                </div>
            </div>
        </AppLayout>
    );
}
