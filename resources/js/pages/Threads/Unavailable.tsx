import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Check, Lock, SearchX } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { home } from '@/routes';
import { store } from '@/routes/threads/access-requests';
import type { PageProps, SharedProps } from '@/types/shared';
import type { ThreadUnavailableData } from '@/types/thread-share';

type Props = PageProps<ThreadUnavailableData>;

const POLL_MS = 10_000;

function words({ subject, state, owner, request }: ThreadUnavailableData): { title: string; text: string } {
    if (state === 'missing') {
        return {
            title: `Yak cannot find this ${subject}`,
            text: `It may have been deleted, the link may not be complete, or ${subject === 'page' ? 'you may not have access to it' : 'you cannot open its repository on GitHub'}.`,
        };
    }

    const isFile = subject === 'file';
    const privateTitle = isFile ? 'This file is in a private thread' : 'This thread is private';

    if (owner === null) {
        return { title: privateTitle, text: `Nobody owns ${isFile ? 'the thread' : 'it'} any more, so there is no one who can let you in.` };
    }

    if (request === 'pending') {
        return { title: 'Request sent', text: `${owner.name} got your request. This page opens the ${subject} when ${owner.firstName} says yes, and you get an email too.` };
    }

    if (request === 'declined') {
        return { title: `${owner.name} declined your request`, text: `Talk to ${owner.firstName} if you still need this ${subject}. You can ask again tomorrow.` };
    }

    return { title: privateTitle, text: isFile ? `${owner.name} owns the thread. You can ask ${owner.firstName} to share it with you.` : `${owner.name} owns it. You can ask ${owner.firstName} to let you in.` };
}

export default function Unavailable(props: Props) {
    const { state, threadId, owner, request } = props;
    const email = usePage<SharedProps>().props.auth.user?.email;
    const [isSending, setIsSending] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);
    const { title, text } = words(props);
    const isPending = request === 'pending';
    const canAsk = threadId !== null && owner !== null && request === 'none';
    const Icon = state === 'missing' ? SearchX : isPending ? Check : Lock;

    // Once access is given the server answers with the thread page itself, or tells Inertia to load the file.
    const { start, stop } = usePoll(POLL_MS, { only: ['state', 'threadId', 'owner', 'request'], showProgress: false }, { autoStart: false });

    useEffect(() => {
        if (!isPending) {
            return;
        }

        start();
        // A file that downloads leaves this page open, and every further poll would download it again.
        const removeListener = router.on('location', ({ detail }) => {
            if (!detail.versionChange && detail.url.pathname === window.location.pathname) {
                stop();
            }
        });

        return () => {
            removeListener();
            stop();
        };
        // start and stop are new functions on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isPending]);

    const ask = () => {
        if (threadId !== null) {
            router.post(store.url(threadId), {}, {
                onStart: () => {
                    setIsSending(true);
                    setHasFailed(false);
                },
                onFinish: () => setIsSending(false),
                onNetworkError: () => {
                    setHasFailed(true);

                    return false;
                },
                onHttpException: ({ status, headers }) => {
                    // The page that says the request is sent is itself a 403, and an ended session reloads the page.
                    if (headers['x-inertia'] !== undefined || status === 401 || status === 419) {
                        return;
                    }

                    setHasFailed(true);

                    return false;
                },
            });
        }
    };

    return (
        <>
            <Head title={title} />
            <main className="flex min-h-0 flex-1 overflow-y-auto" data-testid="thread-unavailable" data-state={state === 'missing' ? 'missing' : request}>
                <div className="m-auto w-full max-w-[420px] px-6 py-10 text-center" aria-live="polite">
                    <span className={cn('mx-auto mb-4 grid size-11 place-items-center rounded-pill', isPending ? 'bg-ok-soft text-ok' : 'bg-brand-soft text-brand')} aria-hidden="true"><Icon size={20} /></span>
                    <h1 className="text-balance text-[18px] font-semibold tracking-tight">{title}</h1>
                    <p className="mt-1.5 text-pretty text-[13.5px] leading-relaxed text-muted">{text}</p>
                    <div className="mt-5 flex flex-wrap items-center justify-center gap-3">
                        {canAsk && <Button variant="primary" pending={isSending} disabled={isSending} onClick={ask} data-testid="request-access">Request access</Button>}
                        <Link href={home.url()} className="rounded-control px-2 py-1.5 text-[13px] font-medium text-muted hover:text-body">Go to my threads</Link>
                    </div>
                    {hasFailed && canAsk && <p className="mt-3 text-[13px] text-fail" role="alert" data-testid="request-access-failed">Yak could not send your request. Try again.</p>}
                    {state === 'private' && email !== undefined && <p className="mt-5 text-[12.5px] text-muted">Signed in as {email}</p>}
                </div>
            </main>
        </>
    );
}

Unavailable.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
