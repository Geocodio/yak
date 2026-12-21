import { Select, cn } from '@geocodio/console-ui';
import { useMemo, useState, type ReactNode } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import type { AutomationSchedule } from '@/types/automations';
import { EVERY_DAY, WEEKDAYS, cityOf, clockText, daysOf, halfNames, homeZone, hourMark, isElsewhere, isTwelveHour, nextRuns, parseTime, runText, scheduleText, toAt, toMinutes, typedTime } from './schedule';

const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const DATES = Array.from({ length: 28 }, (_, index) => index + 1);
const DAY_END = 1440;
const LAST_STEP = DAY_END - 15;
const TOGGLE = 'cursor-pointer rounded-lg border border-hair bg-panel p-0 text-[13px] text-body transition-colors duration-150 hover:border-hair-strong aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:font-medium aria-pressed:text-accent-ink motion-reduce:transition-none';
const LINK = 'cursor-pointer text-[12.5px] text-accent-text hover:underline aria-pressed:cursor-default aria-pressed:text-muted aria-pressed:no-underline';

type Props = {
    schedule: AutomationSchedule;
    timezone: string;
    onChange: (schedule: AutomationSchedule) => void;
    onTimezoneChange: (timezone: string) => void;
    error?: string;
};

function timeZones(...first: string[]): { value: string; label: string }[] {
    const known = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf?.('timeZone') ?? [];

    return [...new Set([...first, 'UTC', ...known])].map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }));
}

/** When an automation runs: the days, the time, and what comes of it. Times show in the clock of the browser, and the time zone stays out of the way. */
export function SchedulePicker({ schedule, timezone, onChange, onTimezoneChange, error }: Props) {
    const viewer = useMemo(() => ({ zone: homeZone() }), []);
    const zones = useMemo(() => timeZones(viewer.zone, timezone), [viewer.zone, timezone]);
    const [isPickingZone, setIsPickingZone] = useState(false);
    const now = Date.now();
    const kind = schedule.every === 'hour' || schedule.every === 'month' ? schedule.every : 'week';
    const days = daysOf(schedule);
    const minutes = toMinutes(schedule.at);
    const isAway = isElsewhere(schedule, timezone, viewer, now);
    const set = (next: Partial<AutomationSchedule>) => onChange({ ...schedule, ...next });
    const setDays = (next: number[]) => set({ every: 'week', daysOfWeek: next });
    const setMinutes = (next: number) => set({ at: toAt(next) });

    return (
        <div className="grid gap-4 rounded-xl border border-hair p-3.5" data-testid="automation-schedule">
            <Segmented
                label="How often"
                isWide
                value={kind}
                options={[{ value: 'hour', label: 'Hourly' }, { value: 'week', label: 'Weekly' }, { value: 'month', label: 'Monthly' }]}
                onChange={(next) => (next === 'week' ? setDays(schedule.daysOfWeek ?? EVERY_DAY) : set({ every: next, daysOfWeek: kind === 'week' ? days : schedule.daysOfWeek }))}
            />

            {kind === 'week' && (
                <Part
                    label="On"
                    extra={
                        <span className="flex gap-4">
                            <button type="button" className={LINK} aria-pressed={days.length === 7} onClick={() => setDays(EVERY_DAY)}>Every day</button>
                            <button type="button" className={LINK} aria-pressed={days.join() === WEEKDAYS.join()} onClick={() => setDays(WEEKDAYS)}>Weekdays</button>
                        </span>
                    }
                >
                    <div className="grid grid-cols-7 gap-1.5">
                        {DAYS.map((name, index) => {
                            const day = index + 1;
                            const isOn = days.includes(day);

                            return (
                                <button
                                    key={name}
                                    type="button"
                                    aria-label={name}
                                    aria-pressed={isOn}
                                    onClick={() => (!isOn || days.length > 1) && setDays(isOn ? days.filter((each) => each !== day) : [...days, day].sort())}
                                    className={cn(TOGGLE, 'h-11')}
                                >
                                    {name.slice(0, 3)}
                                </button>
                            );
                        })}
                    </div>
                </Part>
            )}

            {kind === 'month' && (
                <Part label="On day">
                    <div className="grid grid-cols-7 gap-1.5">
                        {DATES.map((date) => (
                            <button key={date} type="button" aria-pressed={(schedule.dayOfMonth ?? 1) === date} onClick={() => set({ dayOfMonth: date })} className={cn(TOGGLE, 'h-9 tabular-nums max-sm:h-10')}>{date}</button>
                        ))}
                    </div>
                </Part>
            )}

            {kind === 'hour' ? (
                <Part label="Minutes past the hour">
                    <Strip label="Minutes past the hour" max={55} step={5} value={minutes % 60} valueText={`${minutes % 60} minutes past`} marks={[0, 15, 30, 45, 55].map((value) => ({ value, label: `:${String(value).padStart(2, '0')}` }))} onChange={(next) => setMinutes(minutes - (minutes % 60) + next)} />
                </Part>
            ) : (
                <Part label="At">
                    <div className="grid items-center gap-x-5 gap-y-3.5 sm:grid-cols-[auto_minmax(0,1fr)]">
                        <TimeField minutes={minutes} onChange={setMinutes} />
                        <Strip isDay label="Time of day" max={LAST_STEP} step={15} value={minutes} valueText={clockText(minutes)} marks={[0, 360, 720, 1080, LAST_STEP].map((value) => ({ value, label: hourMark(value === LAST_STEP ? DAY_END : value) }))} onChange={setMinutes} />
                    </div>
                </Part>
            )}

            <div className="rounded-lg bg-panel-2 px-3.5 py-3" aria-live="polite" data-testid="schedule-summary">
                <p className="text-[14px] font-semibold text-body">{scheduleText(schedule)}{isAway && ` in ${cityOf(timezone)}`}</p>
                <ol className="mt-1.5 flex flex-wrap gap-x-5 gap-y-0.5 text-[12.5px] tabular-nums text-muted" aria-label="Next runs">
                    {nextRuns(schedule, timezone, now).map((run) => <li key={run.getTime()}>{runText(run, viewer, now)}</li>)}
                </ol>
            </div>

            {error !== undefined && <p className="text-[12.5px] text-fail" role="alert">{error}</p>}

            {(kind !== 'hour' || isAway) && (
                <div className="-mt-1.5 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[12px] text-muted" data-testid="schedule-zone">
                    {isPickingZone ? (
                        <div className="w-full sm:w-72">
                            <Select options={zones} value={timezone} onChange={(zone) => { if (zone !== null) { onTimezoneChange(zone); } setIsPickingZone(false); }} aria-label="Time zone" popupClassName="max-h-72" />
                        </div>
                    ) : (
                        <>
                            <span>{isAway ? `Set in ${cityOf(timezone)} time. The runs above are in your time.` : 'In your local time.'}</span>
                            <button type="button" className="cursor-pointer underline underline-offset-2 hover:text-body" onClick={() => (isAway ? onTimezoneChange(viewer.zone) : setIsPickingZone(true))}>{isAway ? 'Use my time zone' : 'Use another'}</button>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

function Part({ label, extra, children }: { label: string; extra?: ReactNode; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <div className="mb-1.5 flex items-baseline justify-between gap-3">
                <span className="text-[12.5px] font-medium text-muted">{label}</span>
                {extra}
            </div>
            {children}
        </div>
    );
}

/** The time as text. What cannot be read goes back to the last time; the arrow keys move it by a quarter of an hour. */
function TimeField({ minutes, onChange }: { minutes: number; onChange: (minutes: number) => void }) {
    const hasHalves = isTwelveHour();
    // Null while nobody types, so the strip and the halves show in the field at once.
    const [typed, setTyped] = useState<string | null>(null);
    const read = () => (typed === null ? minutes : (parseTime(typed, minutes, hasHalves) ?? minutes));
    const commit = () => {
        if (typed !== null) {
            onChange(read());
            setTyped(null);
        }
    };

    return (
        <div className="flex items-stretch gap-2">
            <input
                type="text"
                aria-label="Time"
                autoComplete="off"
                spellCheck={false}
                maxLength={10}
                value={typed ?? typedTime(minutes, hasHalves)}
                onFocus={(event) => event.target.select()}
                onChange={(event) => setTyped(event.target.value)}
                onBlur={commit}
                onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        commit();
                    } else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
                        event.preventDefault();
                        onChange((read() + (event.key === 'ArrowUp' ? 15 : -15) + DAY_END) % DAY_END);
                        setTyped(null);
                    }
                }}
                className="h-13 w-24 min-w-0 rounded-control border border-hair-strong bg-panel px-2 text-center text-[23px] font-medium tabular-nums text-body max-sm:flex-1"
                data-testid="schedule-time"
            />
            {hasHalves && (
                <Segmented label="Half of the day" isStacked value={minutes < 720 ? 'am' : 'pm'} options={halfNames().map((label, index) => ({ value: index === 0 ? 'am' : 'pm', label }))} onChange={(half) => onChange((minutes % 720) + (half === 'pm' ? 720 : 0))} />
            )}
        </div>
    );
}

function Strip({ label, max, step, value, valueText, marks, onChange, isDay = false }: { label: string; max: number; step: number; value: number; valueText: string; marks: { value: number; label: string }[]; onChange: (value: number) => void; isDay?: boolean }) {
    return (
        <div className="@container min-w-0">
            <input type="range" aria-label={label} aria-valuetext={valueText} min={0} max={max} step={step} value={value} onChange={(event) => onChange(Number(event.target.value))} className={cn('time-strip', isDay && 'time-strip-day')} />
            <div className="relative mx-[7px] mt-1 h-4 text-[12px] leading-4 tabular-nums text-muted" aria-hidden="true">
                {marks.map((mark, index) => (
                    // A narrow strip keeps every other mark, so the labels never run into each other.
                    <span key={mark.value} className={cn('absolute whitespace-nowrap', index % 2 === 1 && 'hidden @[17rem]:inline', mark.value === 0 ? '-ml-[7px]' : mark.value === max ? 'ml-[7px] -translate-x-full' : '-translate-x-1/2')} style={{ left: `${(mark.value / max) * 100}%` }}>{mark.label}</span>
                ))}
            </div>
        </div>
    );
}
