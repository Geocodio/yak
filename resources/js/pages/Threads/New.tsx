import { Head, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { StartScreen } from '@/components/start/StartScreen';
import { StartThreadPanel } from '@/components/threads/start/StartThreadPanel';
import { home } from '@/routes';
import { AppLayout } from '@/layouts/AppLayout';
import type { StartScreenPageData } from '@/types/home';
import type { PageProps } from '@/types/shared';
import type { NewThreadPageData } from '@/types/threads';

export default function New({ repos, picker, defaultRepo, defaultVisibility, lastPicks, myPullRequests, linearTickets, addressStart }: PageProps<NewThreadPageData & StartScreenPageData>) {
    const dismiss = () => (window.history.length > 1 ? window.history.back() : router.visit(home.url()));
    const canStart = picker.accounts.some((account) => account.usable !== false);

    // The Linear ticket button of the phone sheet leads to the tickets; the keyboard would cover them.
    const isForTickets = window.location.hash === '#linear-tickets';

    return (
        <>
            <Head title="New thread" />
            {canStart ? (
                <StartScreen testId="new-thread-page" myPullRequests={myPullRequests} linearTickets={linearTickets} addressStart={addressStart} repos={repos} picker={picker} defaultRepo={defaultRepo} defaultVisibility={defaultVisibility} lastPicks={lastPicks} reloadOnly={['repos', 'picker', 'defaultRepo']} autoFocus={!isForTickets} onDismiss={dismiss} />
            ) : (
                <div className="mx-auto w-full max-w-[660px] px-4 py-12 sm:px-8" data-testid="new-thread-page">
                    <StartThreadPanel repos={repos} picker={picker} defaultRepo={defaultRepo} defaultVisibility={defaultVisibility} lastPicks={lastPicks} reloadOnly={['repos', 'picker', 'defaultRepo']} autoFocus onDismiss={dismiss} />
                </div>
            )}
        </>
    );
}

New.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
