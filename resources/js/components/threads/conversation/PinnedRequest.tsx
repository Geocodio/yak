import { useEffect, useState, type RefObject } from 'react';
import { usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowUp, X } from 'lucide-react';
import { LinearMentionsContext, Prose } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { SharedProps } from '@/types/shared';
import type { ThreadMessage } from '@/types/threads';
import { QUESTIONS_ID } from '@/components/threads/cards/questionPin';
import { isPinnableRequest, pinnedRequest } from './pinnedRequestRules';
import { Timestamp } from './Timestamp';

/** How long the request a reader jumped to keeps its mark. */
const MARK_MS = 1600;

const elementId = (message: ThreadMessage) => `message-${message.uuid ?? message.id}`;

/**
 * Keeps the request that the visible replies answer at the top of the conversation once it has scrolled out of view,
 * so a reader of a long thread always sees what was asked. Scrolling further up swaps in the request before.
 * `requests` may also hold messages that only end the request before (see `endsPinnedRequest`): no card shows over their replies.
 * `onLeaveBottom` stops the conversation from following new content, so a jump is not pulled back to the newest reply.
 */
export function PinnedRequest({ scroller, requests, onLeaveBottom }: { scroller: RefObject<HTMLDivElement | null>; requests: ThreadMessage[]; onLeaveBottom?: () => void }) {
    const viewerId = usePage<SharedProps>().props.auth?.user?.id ?? null;
    const [pinnedId, setPinnedId] = useState<string | null>(null);
    const [dismissedId, setDismissedId] = useState<string | null>(null);
    const [isExpanded, setIsExpanded] = useState(false);
    // A question at the top of the view is what the reader reads, so no request lies over it.
    const ids = [...requests.map(elementId), QUESTIONS_ID].join(' ');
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

    // A new request folds the card again; a dismissed card comes back for the next request.
    useEffect(() => setIsExpanded(false), [pinnedId]);

    const pinned = requests.find((request) => elementId(request) === pinnedId) ?? null;
    const isShown = pinned !== null && pinnedId !== dismissedId;
    // A hidden card holds no copy of the request, so its links and file chips exist only once, in the conversation.
    const message = isShown ? pinned : null;
    const name = message === null ? '' : (message.author?.name ?? message.authorName ?? 'Someone');
    const isViewer = message?.author?.id !== undefined && message.author?.id !== null && message.author.id === viewerId;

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
        <div className="pointer-events-none sticky -top-5 z-20 h-0" data-testid="thread-pinned-request-anchor">
            <div className="mx-auto max-w-[760px] pt-2">
                <div data-testid="thread-pinned-request" data-shown={isShown ? 'true' : 'false'} data-message-id={pinnedId ?? undefined}>
                    {message !== null && (
                        <div className="pointer-events-auto flex items-start gap-2.5 rounded-[12px] border border-hair bg-panel/95 py-2 pr-2 pl-3 max-lg:items-center max-lg:py-1 shadow-card backdrop-blur-sm transition-opacity duration-200 ease-out starting:opacity-0 motion-reduce:transition-none">
                            {/* Below desktop width the card is one line: who asked and the start of the request. */}
                            <span className="mt-0.5 shrink-0 max-lg:hidden">
                                <PersonAvatar name={name} avatarUrl={message.channelCard?.avatarUrl ?? message.author?.avatarUrl ?? null} size={20} colour={message.author?.colour ?? null} initials={message.author?.initials ?? message.authorInitials} />
                            </span>
                            <button type="button" onClick={() => setIsExpanded((expanded) => !expanded)} aria-expanded={isExpanded} className={cn('min-w-0 flex-1 cursor-pointer text-left', !isExpanded && 'max-lg:flex max-lg:items-baseline max-lg:gap-1.5')} data-testid="thread-pinned-request-toggle">
                                <span className="flex shrink-0 items-baseline gap-2 text-[12px]">
                                    <span className="font-medium text-body">{isViewer ? 'You' : name}</span>
                                    <Timestamp at={message.sentAt} className={cn('cursor-pointer text-faint', !isExpanded && 'max-lg:hidden')} />
                                    <span className="sr-only">{isExpanded ? 'Show less' : 'Show the whole message'}</span>
                                </span>
                                {/* The whole text is a button here, so a ticket name in it stays text: a link would open Linear and the card at once. */}
                                <LinearMentionsContext.Provider value={null}>
                                    <Prose html={message.bodyHtml} className={cn('text-[13px] [&_*]:my-0', isExpanded ? 'max-h-[40vh] overflow-y-auto' : 'line-clamp-2 max-lg:min-w-0 max-lg:line-clamp-1')} />
                                </LinearMentionsContext.Provider>
                            </button>
                            <div className="flex shrink-0 items-center gap-0.5">
                                <button type="button" onClick={jump} className="inline-flex h-7 cursor-pointer items-center gap-1 rounded-[7px] px-2 text-[12px] text-muted hover:bg-panel-2 hover:text-body" data-testid="thread-pinned-request-jump">
                                    <ArrowUp className="size-3.5" aria-hidden />
                                    Jump
                                </button>
                                <button type="button" onClick={() => setDismissedId(pinnedId)} aria-label="Hide this message" className="inline-flex size-7 cursor-pointer items-center justify-center rounded-[7px] text-faint hover:bg-panel-2 hover:text-body" data-testid="thread-pinned-request-hide">
                                    <X className="size-3.5" aria-hidden />
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
