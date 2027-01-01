import { Popover } from '@base-ui/react/popover';
import { Button, Sheet, TextInput, cn } from '@geocodio/console-ui';
import { AlarmClock, ChevronRight, Loader2 } from 'lucide-react';
import { useId, useState, type ReactNode, type RefObject } from 'react';
import { OUT_OF_RANGE, isAtWakeHour, isSnoozable, parseDay, snoozeChoices, snoozeDay, snoozeTime } from '@/lib/snoozeDays';
import { snoozeThread, wakeThread } from '@/lib/threadSnooze';
import { useKeyboardOffset } from '@/lib/useKeyboardOffset';

type Target = { threadId: string; snoozedUntil?: string | null };

const LINE = 'flex h-8 w-full cursor-pointer items-center justify-between gap-3 rounded-control px-2.5 text-left text-[13px] text-body hover:bg-panel-2 disabled:cursor-default disabled:opacity-60 max-lg:h-11 max-lg:text-[15px]';

/** The days to snooze until: typed in words, one of the usual ones, or picked on a calendar. It stays open when the save fails, so the person can try again. */
function SnoozeDays({ threadId, snoozedUntil = null, onDone }: Target & { onDone: () => void }) {
    const [text, setText] = useState('');
    const [highlighted, setHighlighted] = useState(0);
    const [pending, setPending] = useState<string | null>(null);
    const [isPicking, setIsPicking] = useState(false);
    const [day, setDay] = useState('');
    const listId = useId();
    const { choices, problem } = snoozeChoices(text);
    const picked = parseDay(day);
    const isOutOfRange = picked !== null && !isSnoozable(picked);

    const snooze = (key: string, until: Date) => {
        if (pending === null) {
            setPending(key);
            snoozeThread(threadId, until, snoozedUntil, { onSuccess: onDone, onFinish: () => setPending(null) });
        }
    };

    return (
        <div data-testid="snooze-days">
            <label className="flex items-center gap-2 border-b border-hair px-2.5 pb-1.5">
                <AlarmClock size={14} aria-hidden className="shrink-0 text-muted" />
                <input
                    role="combobox"
                    aria-label="Snooze until"
                    aria-expanded={choices.length > 0}
                    aria-controls={listId}
                    aria-activedescendant={choices[highlighted] && `${listId}-${choices[highlighted].key}`}
                    aria-invalid={problem !== null || undefined}
                    autoComplete="off"
                    placeholder="1 hour, 3 days, next tuesday"
                    value={text}
                    onChange={(event) => {
                        setText(event.target.value);
                        setHighlighted(0);
                    }}
                    onKeyDown={(event) => {
                        const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
                        if (step !== undefined && choices.length > 0) {
                            event.preventDefault();
                            setHighlighted((highlighted + step + choices.length) % choices.length);
                        } else if (event.key === 'Enter' && !event.nativeEvent.isComposing && choices[highlighted] !== undefined) {
                            event.preventDefault();
                            snooze(choices[highlighted].key, choices[highlighted].until);
                        }
                    }}
                    className="h-8 min-w-0 flex-1 bg-transparent text-[13px] text-body outline-none placeholder:text-muted max-lg:h-11 max-lg:text-[16px]"
                    data-testid="snooze-text"
                />
            </label>
            {problem !== null && <p role="status" className="m-0 px-2.5 pt-2.5 pb-1.5 text-[12.5px] text-muted" data-testid="snooze-problem">{problem}</p>}
            <div id={listId} role="listbox" aria-label="Days" className="pt-1" hidden={choices.length === 0}>
                {choices.map(({ key, label, until }, index) => (
                    <button
                        key={key}
                        id={`${listId}-${key}`}
                        type="button"
                        role="option"
                        aria-selected={index === highlighted}
                        tabIndex={-1}
                        disabled={pending !== null}
                        onMouseEnter={() => setHighlighted(index)}
                        onClick={() => snooze(key, until)}
                        className={cn(LINE, index === highlighted && 'bg-panel-2')}
                        data-testid={`snooze-${key}`}
                    >
                        {label}
                        {pending === key ? <Loader2 size={13} role="img" aria-label="Saving" className="animate-spin text-muted motion-reduce:animate-none" /> : <span className="text-[12px] text-muted">{snoozeDay(until)}</span>}
                    </button>
                ))}
            </div>
            {text.trim() === '' && (
                <div className="mt-1 border-t border-hair pt-1">
                    {isPicking ? (
                        <form
                            className="flex flex-wrap items-center gap-2 px-2.5 py-1"
                            onSubmit={(event) => {
                                event.preventDefault();
                                if (picked !== null && !isOutOfRange) {
                                    snooze('day', picked);
                                }
                            }}
                        >
                            <TextInput type="date" aria-label="Day" autoFocus value={day} onChange={(event) => setDay(event.target.value)} aria-invalid={isOutOfRange || undefined} className="min-w-0 flex-1" data-testid="snooze-date" />
                            <Button type="submit" pending={pending === 'day'} disabled={picked === null || isOutOfRange || pending !== null} data-testid="snooze-day">Snooze</Button>
                            {isOutOfRange && <p role="alert" className="m-0 w-full text-[12.5px] text-fail">{OUT_OF_RANGE}</p>}
                        </form>
                    ) : (
                        <button type="button" disabled={pending !== null} onClick={() => setIsPicking(true)} className={LINE} data-testid="snooze-pick-day">
                            Pick a day
                            <ChevronRight size={13} aria-hidden className="text-muted" />
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

type PopupProps = Target & { align: 'start' | 'end'; /** What the days stand under; the button that opens them without it. */ anchor?: RefObject<HTMLElement | null>; onDone: () => void };

function SnoozePopup({ align, anchor, ...days }: PopupProps) {
    return (
        <Popover.Portal>
            <Popover.Positioner side="bottom" align={align} anchor={anchor} sideOffset={6} collisionPadding={8} className="z-50 outline-none">
                <Popover.Popup aria-label="Snooze until" className="ui-floating w-[18.5rem] max-w-[calc(100vw-16px)] rounded-[12px] border border-hair-strong bg-panel p-1.5 shadow-overlay outline-none" data-testid="snooze-popup">
                    <SnoozeDays {...days} />
                </Popover.Popup>
            </Popover.Positioner>
        </Popover.Portal>
    );
}

/** A button that opens the days under it. */
export function SnoozeButton({ label, className, testId, children, ...target }: Target & { label?: string; className?: string; testId: string; children: ReactNode }) {
    const [isOpen, setIsOpen] = useState(false);

    return (
        <Popover.Root open={isOpen} onOpenChange={setIsOpen}>
            <Popover.Trigger aria-label={label} title={label} className={className} data-testid={testId}>
                {children}
            </Popover.Trigger>
            <SnoozePopup {...target} align="start" onDone={() => setIsOpen(false)} />
        </Popover.Root>
    );
}

/** The days under the thread's menu, which closes as it opens them. */
export function SnoozePopover({ open, onOpenChange, anchor, ...target }: Target & { open: boolean; onOpenChange: (open: boolean) => void; anchor: RefObject<HTMLElement | null> }) {
    return (
        <Popover.Root open={open} onOpenChange={onOpenChange}>
            <SnoozePopup {...target} align="end" anchor={anchor} onDone={() => onOpenChange(false)} />
        </Popover.Root>
    );
}

/** The same below `lg`, opened from the thread's menu. */
export function SnoozeSheet({ open, onOpenChange, ...target }: Target & { open: boolean; onOpenChange: (open: boolean) => void }) {
    const keyboardOffset = useKeyboardOffset();

    return (
        <Sheet open={open} onOpenChange={onOpenChange} side="bottom" title="Snooze until" hideTitle className="rounded-t-[18px] px-0 pt-2 sm:max-w-[32rem] sm:border-x" style={{ marginBottom: keyboardOffset }} data-testid="snooze-sheet">
            <h2 className="m-0 px-4 pb-2.5 text-[16px] font-semibold text-body">Snooze until</h2>
            <div className="min-h-0 overflow-y-auto overscroll-contain px-1.5 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                <SnoozeDays {...target} onDone={() => onOpenChange(false)} />
            </div>
        </Sheet>
    );
}

/** The line in a snoozed thread: until when, with the ways to change that. */
export function SnoozedLine({ threadId, snoozedUntil }: { threadId: string; snoozedUntil: string }) {
    const until = new Date(snoozedUntil);
    const action = 'inline-flex h-6 shrink-0 cursor-pointer items-center rounded-control px-1.5 font-medium text-accent-text hover:bg-panel max-lg:h-10 max-lg:px-2';

    return (
        <div className="mt-2 flex items-center gap-1 rounded-control bg-panel-2 py-1 pr-1 pl-2.5 text-[12.5px] text-body" data-testid="thread-snoozed">
            <AlarmClock size={13} aria-hidden className="mr-1 shrink-0 text-muted" />
            <span className="min-w-0 flex-1">Snoozed until {snoozeDay(until)}{isAtWakeHour(until) && <span className="max-sm:hidden">, {snoozeTime(until)}</span>}</span>
            <SnoozeButton threadId={threadId} snoozedUntil={snoozedUntil} className={action} testId="thread-snooze-change">Change</SnoozeButton>
            <button type="button" onClick={() => wakeThread(threadId, snoozedUntil)} className={action} data-testid="thread-wake">Wake now</button>
        </div>
    );
}
