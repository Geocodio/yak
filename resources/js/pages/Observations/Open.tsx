import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { Button, EmptyState, Skeleton, cn } from '@geocodio/console-ui';
import { CircleCheck, FunnelX, WifiOff } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { ErrorOverview } from '@/components/errorFixes/ErrorOverview';
import { ErrorRow } from '@/components/errorFixes/ErrorRow';
import { QuietErrors } from '@/components/errorFixes/QuietErrors';
import { NO_ERROR_FILTERS, SECTIONS, filterErrors, reposOf, type ErrorFilters } from '@/components/errorFixes/errorFixes';
import { ObservationsHeader } from '@/components/observations/ObservationsHeader';
import { repoNamer } from '@/components/shell/repoNames';
import { AppLayout } from '@/layouts/AppLayout';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { useRetained } from '@/lib/useRetained';
import { observations } from '@/routes';
import type { ErrorFixesPageProps } from '@/types/errorFixes';
import type { PageProps } from '@/types/shared';

const reloadErrors = () => router.reload({ only: ['errorFixes'] });

function LoadingErrors() {
    return (
        <div role="status" aria-label="Loading errors" className="mt-6 flex flex-col gap-6" data-testid="errors-loading">
            {['w-[62%]', 'w-[48%]', 'w-[70%]'].map((width) => (
                <div key={width} className="flex flex-col gap-2">
                    <Skeleton className={cn('h-4', width)} />
                    <Skeleton className="h-3 w-[34%]" />
                </div>
            ))}
        </div>
    );
}

export default function Open({ errorFixes: latest, isSentryDown }: PageProps<ErrorFixesPageProps>) {
    // A visit that brings the page again, as after a claim, comes without its errors at first.
    const errors = useRetained('error-fixes', latest);
    const [hasFailed, setHasFailed] = useState(false);
    const [picked, setPicked] = useState<ErrorFilters>(NO_ERROR_FILTERS);
    const userId = usePage<PageProps>().props.auth.user?.id;
    const hasScrolled = useRef(false);
    const entrance = useContentEntrance(errors === undefined && !hasFailed);

    usePoll(15000, { only: ['errorFixes'] });
    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['isSentryDown'], isWaiting: isSentryDown });

    useEffect(() => {
        const fail = () => setHasFailed(true);
        const offs = [router.on('httpException', fail), router.on('networkError', fail)];

        return () => offs.forEach((off) => off());
    }, []);

    // The link of the thread list names a part of the page that is there only once the errors are in.
    useEffect(() => {
        if (errors !== undefined && !hasScrolled.current && window.location.hash !== '') {
            hasScrolled.current = true;
            document.getElementById(window.location.hash.slice(1))?.scrollIntoView({ block: 'start' });
        }
    }, [errors]);

    const repos = errors === undefined ? [] : reposOf(errors);
    const isCalm = errors !== undefined && !errors.rows.some(({ section }) => section !== 'done') && errors.quiet.length === 0;
    // A repository whose last error is gone filters nothing any more, and without open work the column is gone, so a pick
    // could not be taken away.
    const filters = isCalm ? NO_ERROR_FILTERS : { ...picked, repo: picked.repo !== null && repos.includes(picked.repo) ? picked.repo : null };
    const { rows, quiet, quietCount } = errors === undefined ? { rows: [], quiet: [], quietCount: 0 } : filterErrors(errors, filters);
    const hasNoMatch = !isCalm && rows.length === 0 && quiet.length === 0;

    return (
        <AppLayout>
            <Head title="Observations" />
            <ObservationsHeader current="open" />

            <div className="@container flex-1 overflow-auto">
                <div className="grid max-w-[1800px] gap-x-9 px-4 pb-12 sm:px-5 @4xl:grid-cols-[minmax(0,1fr)_272px]" data-testid="error-fixes-page">
                    <aside aria-label="Overview" className="pt-4 @4xl:order-2">
                        {/* The column can be taller than the window, so it scrolls by itself. */}
                        <div className="@4xl:sticky @4xl:top-4 @4xl:-mx-2 @4xl:max-h-[calc(100dvh-5rem)] @4xl:overflow-y-auto @4xl:px-2 @4xl:pb-2">
                            <ErrorOverview errors={errors === undefined ? (hasFailed ? null : undefined) : isCalm ? null : errors} filters={filters} onFilter={(next) => setPicked({ ...filters, ...next })} repoName={repoNamer(repos)} />
                        </div>
                    </aside>

                    <div className="min-w-0">
                        {isSentryDown ? (
                            <div role="status" className="mt-4 flex items-center gap-2 rounded-card border border-hair bg-warn-soft px-4 py-3 text-[13px] text-warn" data-testid="errors-sentry-down">
                                <WifiOff size={14} className="shrink-0" aria-hidden />
                                <span className="min-w-0 flex-1">Yak cannot reach Sentry. New errors show up here when it is back.</span>
                                <Button variant="secondary" onClick={() => router.reload({ only: ['isSentryDown'] })}>Try again</Button>
                            </div>
                        ) : null}

                        {errors === undefined ? (
                            hasFailed ? (
                                <EmptyState
                                    role="alert"
                                    className="mt-10"
                                    title="The errors did not load"
                                    body="Yak could not read the list. Your threads are safe."
                                    action={<Button variant="secondary" onClick={() => { setHasFailed(false); reloadErrors(); }}>Try again</Button>}
                                    data-testid="errors-failed"
                                />
                            ) : <LoadingErrors />
                        ) : (
                            <div className={entrance}>
                                {isCalm ? <EmptyState className="mt-10" icon={<CircleCheck size={28} className="text-ok" aria-hidden />} title="Nothing is open" body="New errors show up here when Yak starts on them. The timeline has what Yak noticed before." action={<Link href={observations.url()} className="text-[13px] text-accent-text hover:underline">Open the timeline</Link>} data-testid="errors-calm" /> : null}

                                {hasNoMatch ? <EmptyState className="mt-10" icon={<FunnelX size={20} aria-hidden />} title="Nothing matches these filters" body="Pick another section, repository or start, or clear the filters." action={<Button variant="secondary" onClick={() => setPicked(NO_ERROR_FILTERS)}>Clear filters</Button>} data-testid="errors-no-match" /> : null}

                                {SECTIONS.map(({ key, title }) => {
                                    const inSection = rows.filter((row) => row.section === key);

                                    return inSection.length === 0 ? null : (
                                        <section key={key} className="mt-7 first:mt-3" aria-labelledby={`errors-${key}-title`} data-testid={`errors-${key}`}>
                                            <h2 id={`errors-${key}-title`} className="sticky top-0 z-[2] bg-app py-1 text-[15px] font-semibold tracking-tight text-body">
                                                {title} <span className="tnum ml-1 font-normal text-muted">{inSection.length}</span>
                                            </h2>
                                            <ul className="sm:-mx-3">{inSection.map((row) => <ErrorRow key={row.id} row={row} />)}</ul>
                                        </section>
                                    );
                                })}

                                {quiet.length > 0 ? <QuietErrors quiet={quiet} count={quietCount} /> : null}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
