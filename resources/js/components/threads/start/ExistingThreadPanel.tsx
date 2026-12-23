import { router } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Lock, MessageSquare } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { formatAgoLong } from '@/lib/format';
import { show } from '@/routes/threads';
import { store as requestAccess } from '@/routes/threads/access-requests';
import { update as updateDraft } from '@/routes/threads/draft';
import type { ExistingWorkThread, PickedWork } from '@/types/existing-work';

async function send(url: string, method: 'POST' | 'PUT', body: object): Promise<Response> {
    const response = await fetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', body: JSON.stringify(body) });

    if (!response.ok) {
        throw new Error(`Request failed (${response.status})`);
    }

    return response;
}

/**
 * Takes the place of the start button when the picked work has a thread already. A thread the person can see is opened
 * with their text in its reply box; for a teammate's private thread they can ask for access. They can always start
 * their own.
 */
export function ExistingThreadPanel({ work, thread, text, hasFiles, onStartAnyway, onOpened }: {
    work: PickedWork;
    thread: ExistingWorkThread;
    text: string;
    hasFiles: boolean;
    onStartAnyway: () => void;
    onOpened?: () => void;
}) {
    const [request, setRequest] = useState(thread.request);
    const [isBusy, setIsBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    // It replaces the start button, so on a small screen it must not open out of sight.
    // Newer browsers return a promise from scrollIntoView, which React would take for a cleanup function.
    useEffect(() => {
        panelRef.current?.scrollIntoView({ block: 'nearest' });
    }, []);
    const target = work.pullRequest === null ? 'branch' : 'pull request';
    const { owner } = thread;
    const hasText = text.trim() !== '';

    const open = async () => {
        setIsBusy(true);
        setProblem(null);
        try {
            if (hasText) {
                await send(updateDraft.url(thread.id), 'PUT', { body: text, append: true });
            }
            router.visit(show.url(thread.id), { onSuccess: () => onOpened?.(), onFinish: () => setIsBusy(false) });
        } catch {
            setProblem('Your text could not be saved in that thread. Try again.');
            setIsBusy(false);
        }
    };

    const ask = async () => {
        setIsBusy(true);
        setProblem(null);
        try {
            const answer = (await (await send(requestAccess.url(thread.id), 'POST', {})).json()) as { request: ExistingWorkThread['request'] };
            setRequest(answer.request);
        } catch {
            setProblem('Your request was not sent. Try again.');
        } finally {
            setIsBusy(false);
        }
    };

    const title = thread.isVisible ? `This ${target} already has a thread` : owner === null ? `A private thread already works on this ${target}` : `${owner.name} has a private thread on this ${target}`;
    const detail = thread.isVisible
        ? [
              `"${thread.title ?? 'Untitled'}"${thread.lastActiveAt === null ? '' : `, active ${formatAgoLong(thread.lastActiveAt)}`}.`,
              hasText && 'Your text comes along.',
              hasFiles && 'Your files do not.',
          ].filter(Boolean).join(' ')
        : [
              owner !== null && request === 'pending' && `${owner.firstName} got your request. You get an email when they say yes.`,
              owner !== null && request === 'declined' && `${owner.firstName} declined your request. You can ask again tomorrow.`,
              'If you start your own, both threads push to the same branch.',
          ].filter(Boolean).join(' ');
    const Icon = thread.isVisible ? MessageSquare : Lock;

    return (
        <div ref={panelRef} className={cn('flex flex-wrap items-center gap-3 border-t border-hair px-4 py-3.5', thread.isVisible ? 'bg-[var(--accent-tint)]' : 'bg-brand-soft')} data-testid="existing-thread" data-kind={thread.isVisible ? 'visible' : 'private'}>
            <Icon size={18} className={cn('shrink-0', thread.isVisible ? 'text-accent-text' : 'text-brand')} aria-hidden="true" />
            <div className="min-w-0 flex-[1_1_240px] text-[13px] leading-normal" role="status">
                <p className="font-semibold text-body">{title}</p>
                <p className="text-muted">{detail}</p>
                {problem !== null && <p className="mt-1 text-fail" role="alert">{problem}</p>}
            </div>
            <div className="flex flex-wrap gap-2">
                {thread.isVisible && <Button variant="primary" pending={isBusy} disabled={isBusy} onClick={() => void open()} data-testid="existing-thread-open">Open thread</Button>}
                {!thread.isVisible && owner !== null && request === 'none' && <Button variant="primary" pending={isBusy} disabled={isBusy} onClick={() => void ask()} data-testid="existing-thread-request">Request access</Button>}
                <Button variant="secondary" disabled={isBusy} onClick={onStartAnyway} data-testid="existing-thread-start-anyway">{thread.isVisible ? 'Start a new one' : 'Start my own'}</Button>
            </div>
        </div>
    );
}
