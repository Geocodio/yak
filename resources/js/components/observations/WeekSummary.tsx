import { cn } from '@geocodio/console-ui';
import type { LucideIcon } from 'lucide-react';
import type { ObservationFilterValues, ObservationWeek } from '@/types/observations';
import { reasonIcon, THREAD_STATES } from './presentation';
import { endOfDay, weekDays } from './timeline';

const BAR_HEIGHT = 84;

function FilterLine({ icon: Icon, ink = 'text-muted', label, count, isPressed, onClick }: { icon: LucideIcon; ink?: string; label: string; count: number; isPressed: boolean; onClick: () => void }) {
    return (
        <button type="button" aria-pressed={isPressed} onClick={onClick} className={cn('-mx-2 flex w-[calc(100%+16px)] cursor-pointer items-center gap-2 rounded-control px-2 py-1 text-left text-[13px]', isPressed ? 'bg-accent-soft font-medium' : 'hover:bg-panel-2')}>
            <Icon size={13} className={cn('shrink-0', ink)} aria-hidden />
            <span className="min-w-0 flex-1">{label}</span>
            <span className="tnum text-muted">{count}</span>
        </button>
    );
}

/** The last seven days in numbers. Every part of it narrows the timeline; a second click takes that away again. */
export function WeekSummary({ week, filters, onFilter }: { week: ObservationWeek; filters: ObservationFilterValues; onFilter: (next: Partial<ObservationFilterValues>) => void }) {
    const days = weekDays(week.hours);
    const highest = Math.max(1, ...days.map((day) => day.acted + day.declined));
    const height = (count: number): number => (count === 0 ? 0 : Math.max(3, (count / highest) * BAR_HEIGHT));
    const total = week.acted + week.declined;

    return (
        <div data-testid="observation-week">
            <h2 className="text-[15px] font-semibold tracking-tight">Last 7 days</h2>
            <p className="mt-0.5 text-[13px] text-muted">
                {total === 0 ? 'Yak has recorded nothing here this week.' : `Yak opened ${week.acted === 1 ? '1 thread' : `${week.acted} threads`} and took no action ${week.declined === 1 ? 'once' : `${week.declined} times`}.`}
            </p>
            {total > 0 && (
                <>
                    <div className="mt-3 grid grid-cols-7 gap-1.5">
                        {days.map((day) => {
                            const until = endOfDay(day.date);
                            const isPressed = filters.until === until;
                            const name = day.date.toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric' });
                            const label = `${name}: ${day.acted} opened, ${day.declined} no action`;

                            return (
                                <button
                                    key={day.key}
                                    type="button"
                                    aria-pressed={isPressed}
                                    aria-label={`${label}. Show from this day back`}
                                    title={label}
                                    onClick={() => onFilter({ until: isPressed ? '' : until })}
                                    className={cn('flex h-[112px] cursor-pointer flex-col justify-end gap-0.5 rounded-control px-1 text-center @max-4xl:h-[96px]', isPressed ? 'bg-accent-soft' : 'hover:bg-panel-2')}
                                >
                                    <span className="rounded-[3px] bg-idle/35" style={{ height: height(day.declined) }} />
                                    <span className="rounded-[3px] bg-ok" style={{ height: height(day.acted) }} />
                                    <span className={cn('text-[11.5px] leading-5', isPressed ? 'font-medium text-body' : 'text-muted')}>{day.date.toLocaleDateString(undefined, { weekday: 'short' })}</span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="mt-2 flex gap-4 text-[12px] text-muted">
                        <span className="inline-flex items-center gap-1.5"><span className="size-2 rounded-[3px] bg-ok" aria-hidden />Opened a thread</span>
                        <span className="inline-flex items-center gap-1.5"><span className="size-2 rounded-[3px] bg-idle/35" aria-hidden />No action</span>
                    </div>
                </>
            )}
            {week.reasons.length > 0 && (
                <section className="mt-6 @max-4xl:hidden">
                    <h3 className="mb-1 text-[12.5px] font-semibold">Why Yak took no action</h3>
                    {week.reasons.map(({ reason, label, count }) => (
                        <FilterLine key={reason} icon={reasonIcon(reason)} label={label} count={count} isPressed={filters.reason === reason} onClick={() => onFilter({ reason: filters.reason === reason ? '' : reason, thread: '', outcome: '' })} />
                    ))}
                </section>
            )}
            {week.threads.length > 0 && (
                <section className="mt-6 @max-4xl:hidden">
                    <h3 className="mb-1 text-[12.5px] font-semibold">What came of the threads</h3>
                    {week.threads.map(({ state, count }) => (
                        <FilterLine key={state} icon={THREAD_STATES[state].icon} ink={THREAD_STATES[state].ink} label={THREAD_STATES[state].label} count={count} isPressed={filters.thread === state} onClick={() => onFilter({ thread: filters.thread === state ? '' : state, reason: '', outcome: '' })} />
                    ))}
                </section>
            )}
        </div>
    );
}
