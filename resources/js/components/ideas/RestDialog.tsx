import { Button, Dialog, TextInput, toast } from '@geocodio/console-ui';
import { useState } from 'react';
import type { IdeaRest } from '@/types/ideas';
import { changeIdea } from './changeIdea';
import { dayWords, restDays, restWords } from './ideaWords';

/** "Let it rest": next week, next month, a day the person picks, or until they open it. */
export function RestDialog({ idea, onClose, onRested }: { idea: { id: string; title: string; rest: IdeaRest | null }; onClose: () => void; onRested?: () => void }) {
    const [days] = useState(() => restDays());
    const [day, setDay] = useState('');
    const [pending, setPending] = useState<string | null>(null);
    const isResting = idea.rest !== null && (idea.rest.until === null || idea.rest.until >= days.tomorrow);
    // Plain text order works for days written as YYYY-MM-DD.
    const isTooEarly = day !== '' && day < days.tomorrow;

    const rest = (key: string, until: string | null) =>
        changeIdea(idea.id, { action: 'rest', until }, {
            onStart: () => setPending(key),
            onSuccess: () => {
                toast.success(restWords({ until, isMine: true, byName: null }), { description: idea.title });
                onClose();
                onRested?.();
            },
            onFinish: () => setPending(null),
        });
    const choices = [
        { key: 'week', label: 'Next week', until: days.nextWeek, detail: dayWords(days.nextWeek) },
        { key: 'month', label: 'Next month', until: days.nextMonth, detail: dayWords(days.nextMonth) },
        { key: 'open', label: 'Until I open it', until: null, detail: 'No day' },
    ];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()} title="Let it rest" description="It leaves the thread list and comes back on the Ideas page. Writing in it ends the rest." width="w-[min(400px,100vw)]" data-testid="idea-rest-dialog">
            {isResting && idea.rest !== null && <p className="mb-2 text-[13px] text-muted" data-testid="idea-rest-now">{restWords(idea.rest)}.</p>}
            <div className="flex flex-col gap-1.5">
                {choices.map(({ key, label, until, detail }) => (
                    <button
                        key={key}
                        type="button"
                        disabled={pending !== null}
                        aria-busy={pending === key || undefined}
                        onClick={() => rest(key, until)}
                        className="flex min-h-11 items-center justify-between gap-3 rounded-control border border-hair bg-panel px-3 text-left text-[13.5px] font-medium text-body hover:bg-panel-2 disabled:opacity-60"
                        data-testid={`idea-rest-${key}`}
                    >
                        {label}
                        <span className="text-[12.5px] font-normal text-muted">{detail}</span>
                    </button>
                ))}
                <form
                    className="flex flex-wrap items-end gap-2 rounded-control border border-hair px-3 py-2.5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (day !== '' && !isTooEarly) {
                            rest('day', day);
                        }
                    }}
                >
                    <label className="flex min-w-0 flex-1 flex-col gap-1 text-[13.5px] font-medium text-body">
                        A day you pick
                        <TextInput type="date" min={days.tomorrow} value={day} onChange={(event) => setDay(event.target.value)} aria-invalid={isTooEarly || undefined} aria-describedby={isTooEarly ? 'idea-rest-early' : undefined} data-testid="idea-rest-date" />
                    </label>
                    <Button type="submit" pending={pending === 'day'} disabled={day === '' || isTooEarly || pending !== null} data-testid="idea-rest-day">Let it rest</Button>
                    {isTooEarly && <p id="idea-rest-early" role="alert" className="w-full text-[12.5px] text-fail">Pick a day after today.</p>}
                </form>
            </div>
        </Dialog>
    );
}
