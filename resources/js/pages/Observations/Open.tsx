import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { Button, EmptyState, PageHeader, Skeleton, cn } from '@geocodio/console-ui';
import { CircleCheck, WifiOff } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { ErrorRow } from '@/components/errorFixes/ErrorRow';
import { QuietErrors } from '@/components/errorFixes/QuietErrors';
import { SECTIONS, repoCounts } from '@/components/errorFixes/errorFixes';
import { ObservationViews } from '@/components/observations/ObservationViews';
import { repoNamer } from '@/components/shell/repoNames';
import { AppLayout } from '@/layouts/AppLayout';
import { useRetained } from '@/lib/useRetained';
import { observations } from '@/routes';
import type { ErrorFixesPageProps } from '@/types/errorFixes';
import type { PageProps } from '@/types/shared';
import { useContentEntrance } from '@/lib/useContentEntrance';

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
    const [repo, setRepo] = useState<string | null>(null);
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

    const repos = errors === undefined ? [] : repoCounts(errors);
    // A repository whose last error is gone filters nothing any more.
    const picked = repos.some((entry) => entry.repo === repo) ? repo : null;
    const isPicked = (error: { repo: string }) => picked === null || error.repo === picked;
    const rows = (errors?.rows ?? []).filter(isPicked);
    const quiet = (errors?.quiet ?? []).filter(isPicked);
    const quietCount = picked === null ? (errors?.quietCount ?? 0) : quiet.length;
    const isCalm = !rows.some(({ section }) => section !== 'done') && quiet.length === 0;
    const repoName = repoNamer(repos.map((entry) => entry.repo));

    return (
        <AppLayout>
            <Head title="Observations" />
            <PageHeader crumbs={['Observations']}>
                <ObservationViews current="open" />
            </PageHeader>

            <div className="flex-1 overflow-auto p-4 sm:p-6">
                <div className="mx-auto w-full max-w-[820px] pb-10" data-testid="error-fixes-page">
                    <p className="max-w-[62ch] text-[13.5px] text-muted">Yak starts these by itself when Sentry reports an error, a check fails or a preview does not start. Everyone on the team sees them.</p>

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
                            {repos.length > 1 ? (
                                <div role="group" aria-label="Repository" className="mt-5 flex flex-wrap gap-1.5" data-testid="errors-repos">
                                    {[{ repo: null, count: repos.reduce((total, entry) => total + entry.count, 0) }, ...repos].map((entry) => (
                                        <button
                                            key={entry.repo ?? 'all'}
                                            type="button"
                                            aria-pressed={picked === entry.repo}
                                            onClick={() => setRepo(entry.repo)}
                                            className={cn('inline-flex h-8 max-w-full cursor-pointer items-center gap-1.5 rounded-pill border px-3 text-[12.5px] max-sm:h-10', picked === entry.repo ? 'border-transparent bg-brand-soft font-medium text-body' : 'border-hair text-muted hover:bg-panel-2 hover:text-body')}
                                        >
                                            <span className="truncate">{entry.repo === null ? 'All' : repoName(entry.repo)}</span>
                                            <span className="tnum text-muted">{entry.count}</span>
                                        </button>
                                    ))}
                                </div>
                            ) : null}

                            {isCalm ? <EmptyState className="mt-10" icon={<CircleCheck size={28} className="text-ok" aria-hidden />} title="Nothing is open" body="New errors show up here when Yak starts on them. The timeline has what Yak noticed before." action={<Link href={observations.url()} className="text-[13px] text-accent-text hover:underline">Open the timeline</Link>} data-testid="errors-calm" /> : null}

                            {SECTIONS.map(({ key, title }) => {
                                const inSection = rows.filter((row) => row.section === key);

                                return inSection.length === 0 ? null : (
                                    <section key={key} className="mt-7" aria-labelledby={`errors-${key}-title`} data-testid={`errors-${key}`}>
                                        <h2 id={`errors-${key}-title`} className="mb-1 text-[14px] font-semibold text-body">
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
        </AppLayout>
    );
}
