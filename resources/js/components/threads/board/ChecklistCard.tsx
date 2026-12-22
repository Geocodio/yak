import { Checkbox, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { AppWindow, Clapperboard, Files, GitPullRequest, MessageCircleQuestion, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { update } from '@/routes/threads/checklist';
import { leavePage } from '@/threads/dock/panelFrame';
import type { ChecklistItem } from '@/types/redesign';

const TARGETS: Record<ChecklistItem['target'], { icon: LucideIcon; label: string }> = {
    preview: { icon: AppWindow, label: 'Preview' },
    files: { icon: Files, label: 'Files' },
    pull_request: { icon: GitPullRequest, label: 'Pull request' },
    walkthrough: { icon: Clapperboard, label: 'Watch' },
    question: { icon: MessageCircleQuestion, label: 'Answer' },
};

const GO_BUTTON = 'inline-flex h-7 shrink-0 cursor-pointer items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-2.5 text-[12.5px] font-medium whitespace-nowrap text-body shadow-card transition-colors hover:bg-panel-2 max-sm:h-9';

type Props = {
    items: ChecklistItem[];
    threadId: string;
    canTick: boolean;
    /** Names are shown only once a second person has worked here. */
    showsNames: boolean;
    /** Opens a view on the thread that did the work. */
    onOpenPanel: (panel: 'preview' | 'files', threadId: string) => void;
    /** Unfolds the question card. */
    onOpenQuestion: () => void;
};

/** What a person still has to look at before the merge: three things at most, each with a box and the way there. */
export function ChecklistCard({ items, threadId, canTick, showsNames, onOpenPanel, onOpenQuestion }: Props) {
    const [saving, setSaving] = useState<{ position: number; done: boolean } | null>(null);

    if (items.length === 0) {
        return null;
    }

    const tick = (position: number, done: boolean) => {
        if (saving !== null) {
            return;
        }

        router.patch(update.url({ thread: threadId, position }), { done }, { only: ['checklist', 'flash', 'errors'], preserveScroll: true, preserveState: true, onStart: () => setSaving({ position, done }), onFinish: () => setSaving(null) });
    };

    const show = (item: ChecklistItem) => {
        const target = document.querySelector<HTMLElement>(item.target === 'walkthrough' ? '#walkthrough-latest' : '[data-testid="open-questions"], [data-testid="questions-form"]');

        if (target !== null) {
            target.scrollIntoView({ block: 'center' });
            target.querySelector<HTMLElement>('button, input, textarea, video, a')?.focus({ preventScroll: true });
        } else if (item.href !== null && !item.href.startsWith('#')) {
            leavePage(item.href);
        }
    };

    const go = (item: ChecklistItem) => {
        if (item.href === '#preview' || item.href === '#files') {
            onOpenPanel(item.href === '#preview' ? 'preview' : 'files', item.threadId);

            return;
        }

        if (item.target === 'question') {
            onOpenQuestion();
            // A folded card is in the page only after the next render.
            window.requestAnimationFrame(() => show(item));

            return;
        }

        show(item);
    };

    return (
        <section className="ml-9 rounded-[12px] border border-hair-strong bg-panel shadow-card @max-[34rem]:ml-0" aria-label="Before you merge" data-testid="checklist-card">
            <h3 className="px-3.5 pt-2.5 pb-1 text-[13px] font-semibold text-body">Before you merge</h3>
            <ul className="m-0 list-none p-0">
                {items.map((item, index) => {
                    const isDone = saving?.position === item.position ? saving.done : item.isDone;
                    const { icon: Icon, label } = TARGETS[item.target];

                    return (
                        <li key={item.position} className={cn('flex min-h-11 items-center gap-3 px-3.5 py-1.5', index > 0 && 'border-t border-hair')} data-testid={`checklist-item-${item.position}`} data-done={isDone ? '' : undefined}>
                            <div className="flex min-w-0 flex-1 items-center gap-3 @max-[34rem]:flex-col @max-[34rem]:items-start @max-[34rem]:gap-1">
                                <Checkbox checked={isDone} onCheckedChange={(checked) => tick(item.position, checked)} label={item.text} disabled={!canTick} className={cn('min-w-0 flex-1 text-[13.5px] @max-[34rem]:flex-none [&>span:last-child]:wrap-break-word', isDone && 'text-muted line-through')} />
                                {showsNames && isDone && item.doneBy !== null && saving?.position !== item.position && (
                                    <span className="shrink-0 rounded-pill bg-panel-2 @max-[34rem]:ml-6 px-2 py-0.5 text-[11.5px] whitespace-nowrap text-muted" data-testid="checklist-done-by">
                                        Checked by {item.doneBy.split(' ')[0]}
                                    </span>
                                )}
                            </div>
                            {item.href !== null &&
                                (item.target === 'pull_request' ? (
                                    <a href={item.href} target="_blank" rel="noreferrer" className={GO_BUTTON} aria-label={`${label}: ${item.text}`} data-testid="checklist-go">
                                        <Icon size={13} aria-hidden />
                                        {label}
                                    </a>
                                ) : (
                                    <button type="button" onClick={() => go(item)} className={GO_BUTTON} aria-label={`${label}: ${item.text}`} data-testid="checklist-go">
                                        <Icon size={13} aria-hidden />
                                        {label}
                                    </button>
                                ))}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
