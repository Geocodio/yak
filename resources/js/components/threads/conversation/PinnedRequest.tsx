import { useEffect, useState, type RefObject } from 'react';
import { usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import type { SharedProps } from '@/types/shared';
import type { ThreadMessage } from '@/types/threads';
import { AUTOMATION_ID, QUESTIONS_ID } from '@/components/threads/cards/questionPin';
import { plainText } from './foldConversation';
import { isPinnableRequest, pinnedRequest } from './pinnedRequestRules';
import { Timestamp } from './Timestamp';

/** How long the request a reader jumped to keeps its mark. */
const MARK_MS = 1600;

/** How long the line takes to slide away; the same as its transition. */
const LEAVE_MS = 180;

const elementId = (message: ThreadMessage) => `message-${message.uuid ?? message.id}`;

/**
 * Keeps the request that the visible replies answer in one line at the top of the conversation once it has scrolled out
 * of view, so a reader of a long thread always sees what was asked. Scrolling further up swaps in the request before.
 * `requests` may also hold messages that only end the request before (see `endsPinnedRequest`): no line shows over their replies.
 * `onLeaveBottom` stops the conversation from following new content, so a jump is not pulled back to the newest reply.
 */
export function PinnedRequest({ scroller, requests, onLeaveBottom }: { scroller: RefObject<HTMLDivElement | null>; requests: ThreadMessage[]; onLeaveBottom?: () => void }) {
    const viewerId = usePage<SharedProps>().props.auth?.user?.id ?? null;
    const [pinnedId, setPinnedId] = useState<string | null>(null);
    // A question or a proposed automation at the top of the view is what the reader reads, so no request lies over it.
    const ids = [...requests.map(elementId), QUESTIONS_ID, AUTOMATION_ID].join(' ');
    const pinnableIds = requests.filter(isPinnableRequest).map(elementId).join(' ');

    useEffect(() => {
        const box = scroller.current;

        if (box === null) {
            return;
        }

        let frame = 0;
        const measure = () => {
            frame = 0;
            const edge = box.getBoundingClientRect().top;
            const elements = ids.split(' ').map((id) => document.getElementById(id));
            const present = elements.filter((element): element is HTMLElement => element !== null);
            const index = pinnedRequest(present.map((element) => {
                const rect = element.getBoundingClientRect();

                return { top: rect.top - edge, bottom: rect.bottom - edge };
            }), box.clientHeight);

            setPinnedId(index === null || !pinnableIds.split(' ').includes(present[index].id) ? null : present[index].id);
        };
        const schedule = () => {
            if (frame === 0) {
                frame = window.requestAnimationFrame(measure);
            }
        };
        const resizes = new ResizeObserver(schedule);
        resizes.observe(box);
        Array.from(box.children).forEach((child) => resizes.observe(child));
        box.addEventListener('scroll', schedule, { passive: true });
        measure();

        return () => {
            box.removeEventListener('scroll', schedule);
            resizes.disconnect();
            window.cancelAnimationFrame(frame);
        };
    }, [scroller, ids, pinnableIds]);

    const pinned = requests.find((request) => elementId(request) === pinnedId) ?? null;
    const [leaving, setLeaving] = useState<ThreadMessage | null>(null);
    // The line keeps its words while it slides away and drops them after, so they exist only once: in the message.
    const message = pinned ?? leaving;

    useEffect(() => {
        if (pinned !== null) {
            setLeaving(pinned);

            return;
        }

        const timer = window.setTimeout(() => setLeaving(null), LEAVE_MS);

        return () => window.clearTimeout(timer);
    }, [pinned]);

    const isViewer = message !== null && viewerId !== null && message.author?.id === viewerId;

    const jump = () => {
        const target = pinnedId === null ? null : document.getElementById(pinnedId);

        if (target === null) {
            return;
        }
        onLeaveBottom?.();
        target.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        target.setAttribute('data-fragment-target', '');
        window.setTimeout(() => target.removeAttribute('data-fragment-target'), MARK_MS);
    };

    return (
        <div className="pointer-events-none sticky -top-5 z-20 -mx-4 h-0 sm:-mx-8" data-testid="thread-pinned-request-anchor">
            <div data-testid="thread-pinned-request" data-shown={pinned === null ? 'false' : 'true'} data-message-id={pinnedId ?? undefined}>
                {message !== null && (
                    <button
                        type="button"
                        onClick={jump}
                        inert={pinned === null}
                        data-testid="thread-pinned-request-jump"
                        className={cn('pointer-events-auto flex h-[37px] w-full cursor-pointer items-center border-b border-hair bg-sidebar px-4 text-left text-[13px] text-muted transition-[translate] duration-[180ms] ease-out hover:text-body focus-visible:-outline-offset-2 starting:-translate-y-full motion-reduce:transition-none sm:px-8', pinned === null && '-translate-y-full')}
                    >
                        <span className="mx-auto flex w-full max-w-[760px] min-w-0 items-center gap-2.5">
                            <span className="shrink-0 font-medium text-body">{isViewer ? 'You' : (message.author?.firstName ?? message.authorName ?? 'Someone')} asked</span>
                            {/* The whole line is a button, so links and ticket names in the request are plain words here. */}
                            <span className="min-w-0 flex-1 truncate">{plainText(message.bodyHtml)}</span>
                            <Timestamp at={message.sentAt} className="shrink-0 cursor-pointer tabular-nums" />
                            <span className="sr-only">Jump to this message</span>
                        </span>
                    </button>
                )}
            </div>
        </div>
    );
}
