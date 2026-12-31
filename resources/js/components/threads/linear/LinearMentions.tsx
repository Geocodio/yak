import { PreviewCard } from '@base-ui/react/preview-card';
import { Badge, Skeleton, cn } from '@geocodio/console-ui';
import { ExternalLink } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { SmoothHeight } from '@/components/SmoothHeight';
import { LinearMentionsContext } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { formatAgoLong, formatDay } from '@/lib/format';
import { stateDotClass } from '@/lib/linearIssues';
import { preview } from '@/routes/threads/linear-issues';
import type { LinearIssuePreview, LinearMentions as Mentions } from '@/types/threads';
import { useLinearAnswer } from './useLinearAnswer';

const OPEN_DELAY_MS = 300;
const CLOSE_DELAY_MS = 200;
const POLL_MS = 700;
/** The room a card with every detail takes, with its gap to the link and to the edge of the window. */
const FULL_CARD_PX = 290;

type Target = { link: HTMLAnchorElement; identifier: string; side: 'top' | 'bottom'; anchor: { contextElement: Element; getBoundingClientRect: () => DOMRect } };

function targetOf(link: HTMLAnchorElement): Target {
    let lastRect = link.getBoundingClientRect();

    return {
        link,
        identifier: link.dataset.linearIssue ?? '',
        // Chosen for the full card, so the small loading card does not change sides when the ticket arrives.
        side: lastRect.top >= FULL_CARD_PX || lastRect.top >= window.innerHeight - lastRect.bottom ? 'top' : 'bottom',
        // Text that still streams in replaces its links; the card then stays where the link was.
        anchor: {
            contextElement: link,
            getBoundingClientRect: () => {
                if (link.isConnected) {
                    lastRect = link.getBoundingClientRect();
                }

                return lastRect;
            },
        },
    };
}

/**
 * Makes the Linear ticket names in the text of a thread links, with one card that shows the ticket on hover and on keyboard
 * focus. The links live in server-rendered HTML, so the card listens on the document instead of wrapping each of them.
 * A touch opens the ticket itself.
 */
export function LinearMentions({ mentions, threadId, children }: { mentions: Mentions | null; threadId: string; children: ReactNode }) {
    return (
        <LinearMentionsContext.Provider value={mentions}>
            {children}
            {mentions !== null && <LinearIssueCard threadId={threadId} />}
        </LinearMentionsContext.Provider>
    );
}

function LinearIssueCard({ threadId }: { threadId: string }) {
    const id = useId();
    const [target, setTarget] = useState<Target | null>(null);
    const [isOpen, setIsOpen] = useState(false);
    const popup = useRef<HTMLDivElement>(null);
    /** What the pointer or the keyboard is on: a link, the card, or nothing. */
    const wanted = useRef<HTMLAnchorElement | 'card' | null>(null);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout>;
        const want = (next: HTMLAnchorElement | 'card' | null) => {
            if (next === wanted.current) {
                return;
            }

            wanted.current = next;
            clearTimeout(timer);

            if (next === null) {
                timer = setTimeout(() => setIsOpen(false), CLOSE_DELAY_MS);
            } else if (next !== 'card') {
                timer = setTimeout(() => {
                    setTarget(targetOf(next));
                    setIsOpen(true);
                }, OPEN_DELAY_MS);
            }
        };
        const linkAt = (node: EventTarget | null) => (node instanceof Element ? node.closest<HTMLAnchorElement>('a[data-linear-issue]') : null);
        const isInCard = (node: EventTarget | null) => node instanceof Node && popup.current?.contains(node) === true;
        const onPointerOver = (event: PointerEvent) => event.pointerType !== 'touch' && want(isInCard(event.target) ? 'card' : linkAt(event.target));
        const onPointerLeave = () => want(null);
        const onFocusIn = (event: FocusEvent) => {
            const link = linkAt(event.target);

            if (link?.matches(':focus-visible')) {
                want(link);
            }
        };
        const onFocusOut = (event: FocusEvent) => linkAt(event.target) !== null && !isInCard(event.relatedTarget) && want(null);

        document.addEventListener('pointerover', onPointerOver);
        document.documentElement.addEventListener('pointerleave', onPointerLeave);
        document.addEventListener('focusin', onFocusIn);
        document.addEventListener('focusout', onFocusOut);

        return () => {
            clearTimeout(timer);
            document.removeEventListener('pointerover', onPointerOver);
            document.documentElement.removeEventListener('pointerleave', onPointerLeave);
            document.removeEventListener('focusin', onFocusIn);
            document.removeEventListener('focusout', onFocusOut);
        };
    }, []);

    useEffect(() => {
        if (!isOpen || target === null) {
            return undefined;
        }

        target.link.setAttribute('aria-describedby', id);

        return () => target.link.removeAttribute('aria-describedby');
    }, [isOpen, target, id]);

    return (
        <PreviewCard.Root open={isOpen} onOpenChange={(open, details) => !open && (details.reason === 'escape-key' || details.reason === 'outside-press') && setIsOpen(false)}>
            <PreviewCard.Portal>
                <PreviewCard.Positioner anchor={target?.anchor} side={target?.side} align="start" sideOffset={6} collisionPadding={12} className="z-50 outline-none">
                    <PreviewCard.Popup ref={popup} id={id} className="ui-floating w-[340px] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel px-3.5 py-3 text-[12.5px] leading-[19px] text-body shadow-overlay outline-none" data-testid="linear-issue-card">
                        <SmoothHeight>{target !== null && <CardContent key={target.identifier} threadId={threadId} identifier={target.identifier} href={target.link.href} />}</SmoothHeight>
                    </PreviewCard.Popup>
                </PreviewCard.Positioner>
            </PreviewCard.Portal>
        </PreviewCard.Root>
    );
}

function CardContent({ threadId, identifier, href }: { threadId: string; identifier: string; href: string }) {
    const { answer, retry } = useLinearAnswer<LinearIssuePreview>(preview.url({ thread: threadId, identifier }), { pollMs: POLL_MS });
    const issue = answer?.data ?? null;
    const isLoading = answer === null || answer.state === 'loading' || (answer.state === 'refreshing' && issue === null);

    return (
        <>
            <div className="flex flex-wrap items-center gap-1.5">
                <span className="tnum mr-0.5 font-mono text-[12px] text-muted">{issue?.identifier ?? identifier}</span>
                {issue !== null && issue.stateName !== null && (
                    <Pill>
                        <span aria-hidden className={cn('size-2 shrink-0 rounded-pill', stateDotClass(issue.stateType))} />
                        {issue.stateName}
                    </Pill>
                )}
                {issue !== null && issue.priorityLabel !== null && <Pill>{issue.priorityLabel} priority</Pill>}
            </div>
            {issue !== null ? (
                <IssueDetails issue={issue} />
            ) : isLoading ? (
                <div role="status" className="mt-2 flex flex-col gap-2" data-testid="linear-issue-card-loading">
                    <span className="sr-only">Loading the ticket</span>
                    <Skeleton className="h-3 w-[90%]" />
                    <Skeleton className="h-3 w-[60%]" />
                    <Skeleton className="h-3 w-[35%]" />
                </div>
            ) : answer.state === 'unreachable' ? (
                <p className="m-0 mt-1.5">
                    Could not reach Linear.{' '}
                    <button type="button" onClick={retry} className="cursor-pointer font-medium text-accent-text underline">
                        Try again
                    </button>
                </p>
            ) : (
                <p className="m-0 mt-1.5">Yak cannot find this ticket in Linear.</p>
            )}
            <div className="mt-2.5 flex items-start justify-between gap-3 border-t border-hair pt-2 text-[11.5px] leading-4 text-muted">
                <span>{issue !== null && `Created ${formatDay(issue.createdAt)} · updated ${formatAgoLong(issue.updatedAt)}`}</span>
                <a href={href} target="_blank" rel="noopener noreferrer" className="inline-flex shrink-0 items-center gap-1 font-medium text-accent-text hover:underline">
                    Open in Linear
                    <ExternalLink size={11} aria-hidden />
                </a>
            </div>
        </>
    );
}

function IssueDetails({ issue }: { issue: LinearIssuePreview }) {
    return (
        <>
            <p className="m-0 mt-2 text-[13.5px] leading-[19px] font-semibold wrap-break-word">{issue.title}</p>
            <div className="mt-1.5 flex flex-wrap items-center gap-2">
                {issue.assigneeName === null ? (
                    <span className="text-muted">Unassigned</span>
                ) : (
                    <span className="inline-flex items-center gap-1.5">
                        <PersonAvatar name={issue.assigneeName} size={18} />
                        {issue.assigneeName}
                    </span>
                )}
                {issue.estimate !== null && (
                    <span className="tnum text-muted">
                        {issue.estimate} {issue.estimate === 1 ? 'point' : 'points'}
                    </span>
                )}
            </div>
            {issue.labels.length > 0 && (
                <div className="mt-2 flex flex-wrap gap-1.5">
                    {issue.labels.map((label) => (
                        <Badge key={label} tone="neutral">
                            {label}
                        </Badge>
                    ))}
                </div>
            )}
            {issue.excerpt !== '' && <p className="m-0 mt-2 line-clamp-3 text-muted wrap-break-word">{issue.excerpt}</p>}
        </>
    );
}

function Pill({ children }: { children: ReactNode }) {
    return <span className="inline-flex items-center gap-1.5 rounded-pill border border-hair px-2 py-px text-[11.5px] leading-4 font-medium">{children}</span>;
}
