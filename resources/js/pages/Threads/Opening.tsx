import { Head, usePage } from '@inertiajs/react';
import { Skeleton } from '@geocodio/console-ui';
import { useEffect, useState, type ReactNode } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { findRow } from '@/components/shell/heldRows';
import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { shownThreadList } from '@/components/shell/useThreadList';
import { ConversationSkeleton } from '@/components/threads/conversation/ConversationSkeleton';
import { AppLayout } from '@/layouts/AppLayout';
import { loadOpened, watchOpening } from '@/threads/openThread';
import { WORKSPACE_SLUG } from '@/threads/workspaceRepository';
import type { SharedProps } from '@/types/shared';

/** What shows from the click on a thread until the server has answered: the title the list already knows, and room for the messages. */
export default function Opening() {
    const { props, url } = usePage<SharedProps>();
    const threadId = threadIdOfUrl(url);
    const [row] = useState(() => findRow(shownThreadList(), threadId) ?? findRow(props.threadList, threadId));
    const [hasFailed, setHasFailed] = useState(false);

    useEffect(() => watchOpening(() => setHasFailed(true)), []);

    const retry = () => {
        setHasFailed(false);
        loadOpened();
    };

    return (
        <>
            <Head title={row?.title ?? 'Thread'} />
            <header className="shrink-0 border-b border-hair bg-app px-4 py-2.5 sm:px-5" data-testid="thread-opening">
                <h1 className="m-0 truncate text-[15px] leading-6 font-semibold text-body max-sm:pl-1">
                    {row?.title ?? <Skeleton className="my-1 h-4 w-48" />}
                    {row === null ? <span className="sr-only">Thread</span> : null}
                </h1>
                <div className="mt-0.5 h-[19px] truncate font-mono text-[12.5px] text-muted max-sm:pl-1">{row === null || row.repo === WORKSPACE_SLUG ? null : row.repo}</div>
            </header>
            <main className="min-h-0 flex-1 overflow-hidden px-4 py-5 sm:px-8" aria-busy={!hasFailed}>
                {hasFailed ? (
                    <div className="mx-auto max-w-[760px] pt-2">
                        <JobFailure title="Could not open this thread" message="Check your connection and try again." onRetry={retry} />
                    </div>
                ) : (
                    <>
                        <span className="sr-only" role="status">Opening the thread…</span>
                        <ConversationSkeleton />
                    </>
                )}
            </main>
        </>
    );
}

Opening.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
