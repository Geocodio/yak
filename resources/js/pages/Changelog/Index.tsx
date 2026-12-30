import { Head, Link } from '@inertiajs/react';
import { Fragment, useEffect } from 'react';
import { ChangelogDay } from '@/components/changelog/ChangelogDay';
import { lastVisitIndex } from '@/components/changelog/changelogDates';
import { markChangelogOpened } from '@/lib/changelogSeen';
import { AppLayout } from '@/layouts/AppLayout';
import type { ChangelogPageData } from '@/types/changelog';
import type { PageProps } from '@/types/shared';

type Props = PageProps<ChangelogPageData>;

function LastVisit() {
    return (
        <div className="flex items-center gap-3.5 @2xl:pl-(--date-offset)" data-testid="changelog-last-visit">
            <span aria-hidden className="h-px flex-1 border-t border-dashed border-hair-strong" />
            <span className="rounded-pill border border-hair bg-app px-3 py-1 text-[12px] font-medium text-muted">Your last visit</span>
            <span aria-hidden className="h-px flex-1 border-t border-dashed border-hair-strong" />
        </div>
    );
}

export default function Index({ days, lastSeenAt, earlierUrl }: Props) {
    useEffect(markChangelogOpened, []);

    const dividerAt = lastVisitIndex(days, lastSeenAt);
    let order = 0;

    return (
        <AppLayout>
            <Head title="What's new" />

            {/* --date-offset: the date column (150 px) and its gap (28 px), where the cards start. */}
            <div className="@container flex-1 overflow-auto [--date-offset:178px]" data-testid="changelog-page">
                <div className="mx-auto flex max-w-[1104px] flex-col gap-6 px-4 pb-28 pt-14 @2xl:gap-11 @2xl:px-[clamp(20px,5vw,72px)] lg:pb-20">
                    <h1 className="px-1 text-[27px] font-semibold leading-[1.2] @2xl:pl-(--date-offset) @2xl:text-[34px] @2xl:leading-[1.15] @2xl:tracking-[-0.01em]">What's new in Yak</h1>

                    {days.length === 0 ? (
                        <p className="py-16 text-center text-[13px] text-muted @2xl:pl-(--date-offset)" data-testid="changelog-empty">No changes yet.</p>
                    ) : (
                        <div className="relative flex flex-col gap-6 @2xl:gap-11">
                            <span aria-hidden className="absolute bottom-10 left-[144px] top-4 hidden w-0.5 bg-hair @2xl:block" />
                            {days.map((day, index) => {
                                const firstOrder = order;
                                order += day.features.length;

                                return (
                                    <Fragment key={day.date}>
                                        {index === dividerAt ? <LastVisit /> : null}
                                        <ChangelogDay day={day} firstOrder={firstOrder} lastSeenAt={lastSeenAt} />
                                    </Fragment>
                                );
                            })}
                        </div>
                    )}

                    {earlierUrl !== null ? (
                        <div className="@2xl:pl-(--date-offset)">
                            <Link
                                href={earlierUrl}
                                className="flex h-12 items-center justify-center rounded-[10px] border border-hair-strong bg-panel px-4 text-[14px] font-medium text-body hover:bg-panel-2 @2xl:inline-flex @2xl:h-10 @2xl:rounded-control @2xl:text-[13.5px]"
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
