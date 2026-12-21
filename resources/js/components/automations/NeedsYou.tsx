import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { Inbox, Lightbulb, MessageCircleQuestion, PauseCircle, type LucideIcon } from 'lucide-react';
import { formatAgo } from '@/lib/format';
import { show as showAutomation } from '@/routes/automations';
import { show as showThread } from '@/routes/threads';
import type { NeedsYouItem } from '@/types/automations';

/** The outline button of the list: a link or a button next to a row of text. */
export const OUTLINE_BUTTON = 'inline-flex h-8 shrink-0 items-center rounded-control border border-hair-strong bg-panel px-3 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)] motion-reduce:transition-none';

const KINDS: Record<NeedsYouItem['kind'], { icon: LucideIcon; tile: string; action: string }> = {
    question: { icon: MessageCircleQuestion, tile: 'bg-accent-soft text-accent-text', action: 'Answer' },
    drafts: { icon: Inbox, tile: 'bg-info-soft text-info', action: 'Review' },
    suggestions: { icon: Lightbulb, tile: 'bg-ok-soft text-ok', action: 'See the change' },
    paused: { icon: PauseCircle, tile: 'bg-warn-soft text-warn', action: 'Turn on again' },
};

/** Where the action of an item goes: the thread that holds a question, otherwise the page of the automation. */
export function needsYouHref(item: Pick<NeedsYouItem, 'kind' | 'threadId' | 'automationId'>): string {
    return item.kind === 'question' && item.threadId !== null ? showThread.url(item.threadId) : showAutomation.url(item.automationId);
}

/** What waits for the viewer, before everything else on the page: a question, work to start, a suggestion, a pause. */
export function NeedsYou({ items }: { items: NeedsYouItem[] }) {
    return (
        <section aria-labelledby="needs-you-heading" className="row-enter mb-5" data-testid="automations-needs-you">
            <div className="mb-2 flex items-center gap-2 px-1">
                <h2 id="needs-you-heading" className="text-[14px] font-semibold text-body">Needs you</h2>
                <span className="tnum rounded-full bg-accent-soft px-2 py-px text-[11.5px] font-semibold text-accent-text">{items.length}</span>
            </div>
            <ul className="divide-y divide-hair overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card">
                {items.map((item, index) => {
                    const { icon: Icon, tile, action } = KINDS[item.kind];

                    return (
                        <li key={item.id} className="row-enter flex items-center gap-3 px-3.5 py-3 max-sm:flex-wrap" style={{ animationDelay: `${index * 40}ms` }} data-testid="needs-you-item" data-kind={item.kind}>
                            <span className={cn('grid size-[30px] shrink-0 place-items-center rounded-control', tile)} aria-hidden="true"><Icon size={16} /></span>
                            <div className="min-w-0 flex-1 max-sm:basis-[calc(100%-42px)]">
                                <p className="text-[13.5px] leading-snug text-body wrap-anywhere">
                                    <Link href={showAutomation.url(item.automationId)} className="font-medium hover:underline">{item.automationName}</Link>
                                    <span className="text-muted">{item.kind === 'question' ? ' asks: ' : item.kind === 'paused' ? ' is paused. ' : ' '}{item.text}</span>
                                </p>
                                {item.at !== '' && <p className="mt-0.5 text-[12px] text-faint">{formatAgo(item.at)}</p>}
                            </div>
                            <Link
                                href={needsYouHref(item)}
                                className={cn(OUTLINE_BUTTON, 'max-sm:ml-[42px] max-sm:h-9')}
                                data-testid="needs-you-action"
                            >
                                {action}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
