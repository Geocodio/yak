import { Button, Checkbox, Combobox, Select, Textarea, TextInput, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { ChevronRight, X } from 'lucide-react';
import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import { index as automationsIndex } from '@/routes/automations';
import type { AutomationSchedule } from '@/types/automations';
import type { AutomationBoardProps, GuardrailValue, OutcomeMode, RepositoryMode, StartMode } from '@/types/automationBoard';
import { SchedulePicker } from '../SchedulePicker';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { SCRIPT_TEMPLATE, STEP_LABELS, connectionName, humanize, stepLabel, writeGroups, type InspectorKey } from './boardModel.ts';
import { GUARDRAIL_ROWS, boxRequest, changesOf, clampLimit, guardrailValue, isRowCustomized, resetRows, withGuardrail, withRepositoryLimit, type CardDraft, type GuardrailRow } from './cardEdit.ts';
import { EventPicker } from './EventPicker';
import { Alert, Chip, NumberField } from './parts';

export type SaveState = { status: 'idle' } | { status: 'saving' } | { status: 'failed'; message: string; isNetwork: boolean };

type Props = Pick<AutomationBoardProps, 'automation' | 'guardrails' | 'options'> & {
    boxKey: InspectorKey | null;
    isAdmin: boolean;
    isStacked: boolean;
    save: SaveState;
    /** Sends the changes of the card. The page owns the request, so a failed save keeps what was typed. */
    onSave: (changes: CardDraft) => void;
    onClose: () => void;
    /** Asks the page to show a box again, when a person keeps editing instead of switching. */
    onOpen?: (key: InspectorKey | null) => void;
    onEditMemory: () => void;
    /** The thread of the run that is waiting for an answer, if one is. */
    questionThreadUrl: string | null;
};

const TITLES: Record<string, [string, string]> = {
    when: ['When', 'What starts a run.'],
    where: ['Where', 'One run per repository, each with its own memory.'],
    reads: ['Reads', 'What the check and the run may look at.'],
    gate: ['Check first, in code', 'Runs before Claude and costs nothing.'],
    prompt: ['Does', 'What Claude does on each run, in plain words.'],
    mem: ['Memory', 'Read at the start of every run, updated at the end. Kept in Yak, never in the repository.'],
    threads: ['Fix threads', 'What it may start when it finds work.'],
    tell: ['Who is told', 'Who hears what, and when.'],
    ask: ['Asks in its thread', 'When it needs a decision it asks there and waits.'],
    outcomes: ['Other things it may do', 'Each one by itself, after you say so, or never.'],
};

const ROWS_OF: Record<string, string[]> = {
    threads: ['open_at_once', 'same_work_days', 'merge_rate'],
    prompt: ['failure_pause', 'attention_days'],
};

/** The panel that slides over the board for one box: two or three plain controls, and the fine ones folded under Advanced. */
export function Inspector({ boxKey, ...rest }: Props) {
    const panel = useRef<HTMLElement>(null);
    // The box it shows can lag the one that was asked for while there are unsaved changes and a person is asked what to do with them.
    const [shown, setShown] = useState<InspectorKey | null>(boxKey);
    const [asked, setAsked] = useState<{ to: InspectorKey | null } | null>(null);
    const [hasChanges, setHasChanges] = useState(false);
    const [requested, setRequested] = useState<InspectorKey | null>(boxKey);
    const titles = shown === null ? null : shown.startsWith('writes:') ? [connectionName(shown.slice(7)), 'Team tools it may use by itself.'] : TITLES[shown];
    const isOpen = shown !== null && titles !== null;

    if (requested !== boxKey) {
        setRequested(boxKey);

        // A close that the page did itself (a replay, the memory editor) has nothing left to ask about.
        if (boxKey === null || boxRequest(hasChanges, shown, boxKey) === 'show') {
            setShown(boxKey);
            setAsked(null);
            setHasChanges(false);
        } else {
            setAsked({ to: boxKey });
        }
    }

    const requestClose = () => (boxRequest(hasChanges, shown, null) === 'ask' ? setAsked({ to: null }) : rest.onClose());
    const latest = useRef(requestClose);
    latest.current = requestClose;
    const keepEditing = () => {
        if (asked?.to !== null && asked !== null) {
            rest.onOpen?.(shown);
        }

        setAsked(null);
    };
    const discard = () => {
        if (asked?.to === null || asked === null) {
            rest.onClose();
        } else {
            setShown(asked.to);
        }

        setAsked(null);
        setHasChanges(false);
    };
    const isAsking = asked !== null;
    const askingRef = useRef(isAsking);
    askingRef.current = isAsking;
    const keepEditingRef = useRef(keepEditing);
    keepEditingRef.current = keepEditing;

    // Escape closes it, and what was open gets the focus back. On a phone the panel covers the page, so Tab stays inside it.
    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        panel.current?.querySelector<HTMLElement>('[data-inspector-close]')?.focus({ preventScroll: true });
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                // Escape belongs to an open list first.
                if (!(event.target instanceof Element && event.target.closest('[role="combobox"][aria-expanded="true"]'))) {
                    (askingRef.current ? keepEditingRef : latest).current();
                }
            } else if (event.key === 'Tab' && rest.isStacked && panel.current !== null) {
                const stops = [...panel.current.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])')].filter((stop) => !stop.matches(':disabled') && stop.closest('[inert]') === null);
                const first = stops[0];
                const last = stops[stops.length - 1];

                if (first !== undefined && last !== undefined && !panel.current.contains(document.activeElement)) {
                    event.preventDefault();
                    first.focus();
                } else if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        };
        window.addEventListener('keydown', onKey);

        return () => {
            window.removeEventListener('keydown', onKey);
            opener?.focus({ preventScroll: true });
        };
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- opening again is what moves the focus; the handlers are read through refs
    }, [isOpen, shown, rest.isStacked]);

    return (
        <>
            <div className={cn('ab-scrim z-[9] bg-app/40', rest.isStacked ? 'fixed inset-0 z-40' : 'absolute inset-0')} data-open={isOpen} onClick={requestClose} aria-hidden="true" />
            <aside ref={panel} role={rest.isStacked ? 'dialog' : undefined} aria-modal={rest.isStacked ? true : undefined} aria-label="Change this box" data-open={isOpen} data-testid="inspector" className={cn('ab-inspector flex flex-col border-l border-hair-strong bg-panel shadow-overlay', rest.isStacked ? 'fixed inset-y-0 right-0 z-50 w-[min(420px,100%)]' : 'absolute inset-y-0 right-0 z-10 w-[min(380px,92%)]')}>
                {isOpen && titles !== null && <InspectorBody key={shown} boxKey={shown} title={titles[0]} subtitle={titles[1]} {...rest} onClose={requestClose} onChangesChange={setHasChanges} isAsking={isAsking} onDiscard={discard} onKeepEditing={keepEditing} />}
            </aside>
        </>
    );
}

function InspectorBody({ boxKey, title, subtitle, automation, guardrails, options, isAdmin, save, onSave, onClose, onEditMemory, questionThreadUrl, onChangesChange, isAsking, onDiscard, onKeepEditing }: Props & { boxKey: InspectorKey; title: string; subtitle: string; onChangesChange: (hasChanges: boolean) => void; isAsking: boolean; onDiscard: () => void; onKeepEditing: () => void }) {
    const [draft, setDraft] = useState<CardDraft>({});
    const canEdit = automation.canEdit;
    const changes = useMemo(() => changesOf(automation, guardrails, draft), [automation, guardrails, draft]);
    const hasChanges = Object.keys(changes).length > 0;
    useEffect(() => onChangesChange(hasChanges), [hasChanges, onChangesChange]);
    const change = (next: CardDraft) => setDraft((current) => ({ ...current, ...next }));
    const hasSave = canEdit && boxKey !== 'mem' && boxKey !== 'ask';
    const isSaving = save.status === 'saving';
    const nextVersion = (automation.version?.number ?? 0) + 1;
    const loosens = !automation.isMine && automation.isActive;

    return (
        <>
            <div className="flex items-start gap-2.5 border-b border-hair px-4 pb-3 pt-4">
                <div className="min-w-0 flex-1">
                    <h3 className="text-[15px] font-semibold tracking-[-0.01em]" data-testid="inspector-title">{boxKey === 'tell' && automation.tell.length > 0 ? `Tells ${automation.tell.map((person) => person.name).join(', ')}` : title}</h3>
                    <p className="mt-0.5 text-[12.5px] text-muted">{subtitle}</p>
                </div>
                <Button variant="tertiary" aria-label="Close" onClick={onClose} data-inspector-close icon={<X size={14} />} />
            </div>

            <fieldset disabled={!canEdit || isSaving} className="flex min-h-0 min-w-0 flex-1 flex-col gap-4 overflow-auto border-0 p-4">
                {!canEdit && <Alert tone="info" title="You can look, not change">Only {automation.createdBy ?? 'the person it acts for'} or an admin can change this automation.</Alert>}
                <Editor boxKey={boxKey} automation={automation} guardrails={guardrails} options={options} isAdmin={isAdmin} draft={draft} change={change} onEditMemory={onEditMemory} questionThreadUrl={questionThreadUrl} />
                {save.status === 'failed' && (
                    <Alert tone="fail" role="alert" title={save.isNetwork ? 'Could not reach Yak' : 'It was not saved'} testId="save-error" actions={<Button onClick={() => onSave(changes)}>Try again</Button>}>
                        {save.message}
                        {save.isNetwork ? ' What you changed is still here.' : ''}
                    </Alert>
                )}
            </fieldset>

            {hasSave && (
                <div className="flex items-center gap-2 border-t border-hair bg-panel-2/50 px-4 py-3">
                    {isAsking ? (
                        <>
                            <span className="min-w-0 flex-1 text-[13px] font-medium" role="alert" data-testid="inspector-discard-ask">Discard your changes?</span>
                            <Button variant="tertiary" onClick={onKeepEditing} data-testid="inspector-keep">Keep editing</Button>
                            <Button variant="primary" onClick={onDiscard} data-testid="inspector-discard">Discard</Button>
                        </>
                    ) : (
                        <>
                            <span className="min-w-0 flex-1 text-[12px] text-muted" data-testid="inspector-note">
                                {loosens ? `Saving makes version ${nextVersion}. A change that gives it more room switches it off until ${automation.createdBy ?? 'the person who turned it on'} agrees.` : `Saving makes version ${nextVersion}. This change keeps it on.`}
                            </span>
                            <Button variant="tertiary" onClick={onClose}>Cancel</Button>
                            <Button variant="primary" disabled={!hasChanges} pending={isSaving} onClick={() => onSave(changes)} data-testid="inspector-save">Save</Button>
                        </>
                    )}
                </div>
            )}
        </>
    );
}

type EditorProps = Pick<Props, 'automation' | 'guardrails' | 'options' | 'isAdmin' | 'onEditMemory' | 'questionThreadUrl'> & { boxKey: InspectorKey; draft: CardDraft; change: (next: CardDraft) => void };

function Editor({ boxKey, automation, guardrails, options, isAdmin, draft, change, onEditMemory, questionThreadUrl }: EditorProps) {
    const overrides = draft.guardrails ?? guardrails.overrides;
    const setOverride = (key: string, value: GuardrailValue) => change({ guardrails: withGuardrail(guardrails, overrides, key, value) });
    const value = (key: string): GuardrailValue => guardrailValue(guardrails, overrides, key);
    const advanced = (rows: string[], extra?: { customized: boolean; node: ReactNode; onReset?: () => void }) => (
        <Advanced
            rows={rows.map((name) => GUARDRAIL_ROWS[name])}
            extra={extra}
            guardrails={guardrails}
            overrides={overrides}
            onChange={setOverride}
            onReset={(selected) => change({ guardrails: resetRows(overrides, selected) })}
        />
    );

    switch (boxKey) {
        case 'when': {
            const trigger = draft.trigger ?? (automation.trigger === 'event' ? 'event' : automation.trigger === 'time' ? 'time' : null);

            if (trigger === null) {
                return <p className="text-[13px] text-muted">{automation.trigger === 'call' ? 'Another tool starts it by calling its secret address.' : 'It starts when a number from a connection matches its rule.'} Change that on the Automations list.</p>;
            }

            const schedule: AutomationSchedule = draft.schedule ?? automation.schedule ?? { every: 'weekday', at: '09:00' };
            const event = draft.eventTrigger ?? automation.eventTrigger ?? { kinds: [], batch: 'day', filters: {} };

            return (
                <>
                    <Field label="Start on">
                        <Segmented label="Start on" value={trigger} options={[{ value: 'time', label: 'A schedule' }, { value: 'event', label: 'Something happening' }]} onChange={(next) => change({ trigger: next, ...(next === 'event' ? { eventTrigger: event } : { schedule }) })} />
                    </Field>
                    {trigger === 'time' ? (
                        <SchedulePicker schedule={schedule} timezone={draft.timezone ?? automation.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone} onChange={(next) => change({ schedule: next })} onTimezoneChange={(zone) => change({ timezone: zone })} />
                    ) : (
                        <>
                            <EventPicker trigger={event} onChange={(next) => change({ eventTrigger: next })} />
                            <Field label="Runs">
                                <Segmented label="Runs" value={event.batch as 'each' | 'hour' | 'day'} options={[{ value: 'each', label: 'Each time' }, { value: 'hour', label: 'Hourly' }, { value: 'day', label: 'Daily' }]} onChange={(batch) => change({ eventTrigger: { ...event, batch } })} />
                                <p className="mt-1.5 text-[12px] text-muted">Events that come close together become one run, with up to 50 of them in its prompt.</p>
                            </Field>
                        </>
                    )}
                </>
            );
        }
        case 'where': {
            const mode = draft.repositoryMode ?? automation.repositoryMode;
            const slugs = draft.repositories ?? automation.repositories;
            const choices = options.repositories.filter((slug) => !slugs.includes(slug)).map((slug) => ({ value: slug, label: slug }));
            const limits = draft.repositoryLimits ?? { ...guardrails.repositoryLimits };
            const setMode = (next: RepositoryMode) => change({ repositoryMode: next, repositories: next === 'all' ? [] : next === 'one' ? slugs.slice(0, 1) : slugs });

            return (
                <>
                    <Field label="Runs in">
                        <Segmented label="Runs in" value={mode} options={[{ value: 'one', label: 'One' }, { value: 'list', label: 'Some' }, { value: 'all', label: 'All', disabled: !isAdmin && automation.repositoryMode !== 'all' }]} onChange={setMode} />
                    </Field>
                    {mode === 'all' ? (
                        <p className="text-[13px] text-muted">Every active repository gets its own run. Only an admin can set this.</p>
                    ) : (
                        <Field label={mode === 'one' ? 'Repository' : 'Repositories'}>
                            <div className="mb-2 flex flex-wrap gap-1.5">
                                {slugs.map((slug) => (
                                    <span key={slug} className="inline-flex h-6 items-center gap-1 rounded-chip bg-brand-soft pl-2 pr-1 text-[12px] font-medium text-brand">
                                        {slug}
                                        {mode === 'list' && <button type="button" aria-label={`Remove ${slug}`} className="grid size-4 place-items-center rounded-[4px] hover:bg-brand/15" onClick={() => change({ repositories: slugs.filter((one) => one !== slug) })}><X size={11} aria-hidden /></button>}
                                    </span>
                                ))}
                            </div>
                            <Combobox options={choices} value={null} placeholder={mode === 'one' ? 'Search for a repository' : 'Search to add a repository'} onChange={(next) => next !== null && change({ repositories: mode === 'one' ? [next] : [...slugs, next] })} aria-label="Add a repository" />
                        </Field>
                    )}
                    <p className="text-[12px] text-muted">Adding a repository is more access. Someone other than the person who turned it on switches it off by doing that.</p>
                    {advanced([], {
                        customized: Object.keys(limits).length > 0,
                        onReset: () => change({ repositoryLimits: {} }),
                        node: <RepositoryLimitRows repositories={mode === 'all' ? options.repositories : slugs} limits={limits} dailyLimit={draft.dailyLimit ?? automation.dailyLimit} openAtOnce={Number(value('open_at_once'))} ceilings={guardrails.ceilings} onChange={(repository, key, next) => change({ repositoryLimits: withRepositoryLimit(limits, repository, key, next) })} />,
                    })}
                </>
            );
        }
        case 'reads':
        case 'gate': {
            const steps = draft.steps ?? automation.steps;
            // A built-in starts its work from its own engine, which never runs a script of the card.
            const left = Object.keys(STEP_LABELS).filter((step) => !steps.some((one) => one.step === step) && (step !== 'script' || automation.builtIn === null));
            const withSetting = (index: number, name: string, next: unknown) => steps.map((one, at) => (at === index ? { ...one, settings: { ...one.settings, [name]: next } } : one));

            return (
                <>
                    {automation.check !== null && <p className="text-[13px] text-muted">It also reads a number from {automation.check.connectionName ?? 'a connection'}, every {automation.check.everyMinutes} minutes.</p>}
                    {steps.length === 0 && <p className="text-[13px] text-muted">No check in code. Every run starts Claude.</p>}
                    {steps.map((step, index) => (
                        <div key={step.step} className="rounded-card border border-hair p-3">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[13px] font-semibold">{stepLabel(step.step)}</span>
                                <Button variant="tertiary" onClick={() => change({ steps: steps.filter((_, at) => at !== index) })}>Remove</Button>
                            </div>
                            {step.step === 'script' && (
                                <>
                                    <div className="mt-2 h-56 overflow-hidden rounded-control border border-hair">
                                        <CodeEditor value={String(step.settings.script ?? '')} onChange={(next) => change({ steps: withSetting(index, 'script', next) })} languageExtensions={[]} ariaLabel="Script" data-testid="step-script" />
                                    </div>
                                    <p className="mt-1.5 text-[12px] text-muted">Runs in a fresh copy of the repository's sandbox, for up to 2 minutes and without a GitHub token. An exit other than 0 or 78 fails the run. A change asks for consent again.</p>
                                </>
                            )}
                            {Object.entries(step.settings).filter(([name]) => step.step !== 'script' || name !== 'script').map(([name, setting]) => (
                                <label key={name} className="mt-2 flex items-center justify-between gap-3 text-[13px]">
                                    <span className="text-muted">{humanize(name)}</span>
                                    {typeof setting === 'number' ? (
                                        <NumberField label={humanize(name)} value={setting} min={0} onChange={(next) => change({ steps: steps.map((one, at) => (at === index ? { ...one, settings: { ...one.settings, [name]: next } } : one)) })} />
                                    ) : typeof setting === 'boolean' ? (
                                        <Checkbox label={humanize(name)} hideLabel checked={setting} onCheckedChange={(next) => change({ steps: steps.map((one, at) => (at === index ? { ...one, settings: { ...one.settings, [name]: next } } : one)) })} />
                                    ) : (
                                        <TextInput className="w-40" aria-label={humanize(name)} value={String(setting ?? '')} onChange={(event) => change({ steps: steps.map((one, at) => (at === index ? { ...one, settings: { ...one.settings, [name]: event.target.value } } : one)) })} />
                                    )}
                                </label>
                            ))}
                        </div>
                    ))}
                    {left.length > 0 && <Select options={left.map((step) => ({ value: step, label: stepLabel(step) }))} value={null} placeholder="Add a check" onChange={(next) => next !== null && change({ steps: [...steps, { step: next, settings: next === 'script' ? { script: SCRIPT_TEMPLATE } : {} }] })} aria-label="Add a check" />}
                    <p className="text-[12px] text-muted">Checks only read. When they find nothing to do, Claude does not start and the run costs nothing.</p>
                </>
            );
        }
        case 'prompt': {
            const notes = draft.repositoryNotes ?? automation.repositoryNotes;

            return (
                <>
                    <Field label="Prompt" htmlFor="board-prompt">
                        <Textarea id="board-prompt" rows={10} maxLength={20000} value={draft.prompt ?? automation.prompt} onChange={(event) => change({ prompt: event.target.value })} className="min-h-56 text-[13.5px] leading-[1.55] [field-sizing:content]" />
                        <p className="mt-1 text-[12px] text-muted">Its memory and what the check found are added for it on each run.</p>
                    </Field>
                    <RepositoryInstructions repositories={automation.repositories} notes={notes} onChange={(next) => change({ repositoryNotes: next })} />
                    {advanced(ROWS_OF.prompt, {
                        customized: (draft.dailyLimit ?? automation.dailyLimit) !== guardrails.defaults.runs_per_day,
                        node: (
                            <Row label="Runs per day" isCustomized={(draft.dailyLimit ?? automation.dailyLimit) !== guardrails.defaults.runs_per_day} help={`Most runs it starts in a day. Default ${guardrails.defaults.runs_per_day}${guardrails.ceilings.runs_per_day === undefined ? '' : `, the team allows up to ${guardrails.ceilings.runs_per_day}`}.`}>
                                <NumberField label="Runs per day" value={draft.dailyLimit ?? automation.dailyLimit} max={guardrails.ceilings.runs_per_day} onChange={(next) => change({ dailyLimit: next })} />
                            </Row>
                        ),
                    })}
                    <p className="border-t border-hair pt-3 text-[12px] text-muted">{automation.model === null ? 'Runs on the default model' : `Runs on ${automation.model}${automation.effort === null ? '' : `, ${automation.effort} effort`}`}{automation.isPrivate ? '.' : ", on the team's shared Claude account."}</p>
                </>
            );
        }
        case 'mem':
            return (
                <>
                    <p className="text-[13px] text-muted">One markdown file per repository, up to 8,000 characters. Every version is kept. Write in it too: what to avoid, what to try next.</p>
                    <Button variant="primary" onClick={onEditMemory} className="self-start">Edit the memory</Button>
                </>
            );
        case 'threads': {
            const mode = draft.startMode ?? automation.startMode;

            return (
                <>
                    <Field label="Start them">
                        <Segmented label="Start them" value={mode} options={[{ value: 'by_itself', label: 'By itself' }, { value: 'draft', label: 'After you say so' }, { value: 'never', label: 'Never' }]} onChange={(next: StartMode) => change({ startMode: next })} />
                        <p className="mt-1.5 text-[12px] text-muted">{mode === 'draft' ? 'It drafts each thread with a reason. You start it from here, the thread or the digest.' : mode === 'by_itself' ? 'Each thread starts at once, as a thread of its own that opens its PR or reports back.' : 'It starts no threads. What it finds goes in its report and memory.'}</p>
                    </Field>
                    {mode !== 'never' && (
                        <Field label="At most" htmlFor="board-threads-per-run">
                            <span className="flex items-center gap-2 text-[13px]">
                                <NumberField label="Threads a run" value={Number(value('threads_per_run'))} max={guardrails.ceilings.threads_per_run} onChange={(next) => setOverride('threads_per_run', next)} />
                                threads a run
                                {isRowCustomized(guardrails, overrides, { keys: ['threads_per_run'], label: '', help: '', kind: 'number' }) && <span className="text-[11px] font-semibold text-accent-text">Changed</span>}
                            </span>
                        </Field>
                    )}
                    {advanced(ROWS_OF.threads, {
                        customized: false,
                        node: (
                            <Row label="Pull requests it may have open" help="Pull requests all automations together may have open in a repository. Its admins set it.">
                                <span className="text-right text-[12.5px] tabular-nums text-muted">{Object.keys(guardrails.prBudgets).length === 0 ? 'Not set' : Object.entries(guardrails.prBudgets).map(([slug, budget]) => `${slug.split('/').pop()} ${budget}`).join(', ')}</span>
                            </Row>
                        ),
                    })}
                </>
            );
        }
        case 'tell': {
            const ids = draft.tellUserIds ?? automation.tell.map((person) => person.id);

            return (
                <>
                    {automation.isPrivate ? (
                        <p className="text-[13px] text-muted">Only you see what it does, so only you are told.</p>
                    ) : (
                        <Field label="Tell these people">
                            <div className="grid max-h-56 gap-1.5 overflow-auto" role="group" aria-label="Tell these people">
                                {options.people.map((person) => (
                                    <Checkbox key={person.id} label={person.name} checked={ids.includes(person.id)} onCheckedChange={(checked) => change({ tellUserIds: checked ? [...ids, person.id] : ids.filter((id) => id !== person.id) })} />
                                ))}
                            </div>
                            {ids.length === 0 && <p className="mt-1.5 text-[12px] text-warn">A team automation needs at least one person to tell.</p>}
                        </Field>
                    )}
                    <p className="text-[12px] text-muted">Questions, drafts, suggestions, pauses and failures reach them right away. The rest comes in the daily digest.</p>
                </>
            );
        }
        case 'ask':
            return (
                <>
                    <p className="text-[13px] text-muted">The next run waits until you answer. After 7 days it takes the safe choice and writes it in memory.</p>
                    {questionThreadUrl !== null ? <Link href={questionThreadUrl} className="inline-flex h-8 items-center self-start rounded-control bg-accent px-3 text-[13px] font-medium text-accent-ink hover:opacity-90">Answer the question</Link> : <p className="text-[12.5px] text-faint">Nothing is waiting for you.</p>}
                </>
            );
        case 'outcomes': {
            const outcomes = draft.outcomes ?? automation.outcomes;

            return (
                <div className="grid gap-3">
                    {Object.entries(outcomes).map(([kind, mode]) => (
                        <div key={kind} className="grid gap-1.5">
                            <span className="text-[13px] font-medium">{humanize(kind)}</span>
                            <Segmented label={humanize(kind)} value={mode} options={[{ value: 'by_itself', label: 'By itself' }, { value: 'draft', label: 'Asks first' }, { value: 'never', label: 'Never' }]} onChange={(next: OutcomeMode) => change({ outcomes: { ...outcomes, [kind]: next } })} />
                        </div>
                    ))}
                </div>
            );
        }
        default: {
            const slug = boxKey.slice(7);
            const all = automation.allowedWrites;
            const kept = draft.allowedWrites ?? all;
            const group = writeGroups(all).find((one) => one.slug === slug);

            return (
                <>
                    <Field label="Allowed by name">
                        <div className="grid gap-1.5">
                            {(group?.tools ?? []).map((tool) => (
                                <Checkbox key={tool} label={humanize(tool)} checked={kept.includes(`${slug}.${tool}`)} onCheckedChange={(checked) => change({ allowedWrites: checked ? [...kept, `${slug}.${tool}`] : kept.filter((name) => name !== `${slug}.${tool}`) })} />
                            ))}
                        </div>
                    </Field>
                    <p className="text-[12px] text-muted">Each one is a named permission. Taking one away needs nobody's agreement. To allow another, use Change on the <Link href={automationsIndex.url()} className="text-accent-text hover:underline">Automations list</Link>.</p>
                </>
            );
        }
    }
}

function Field({ label, htmlFor, children }: { label: string; htmlFor?: string; children: ReactNode }) {
    return (
        <div className="grid gap-1.5">
            <label htmlFor={htmlFor} className="text-[12.5px] font-semibold">{label}</label>
            {children}
        </div>
    );
}

/** Extra words for the prompt that apply in one repository only. Hidden for an automation that runs in one place. */
function RepositoryInstructions({ repositories, notes, onChange }: { repositories: string[]; notes: Record<string, string>; onChange: (notes: Record<string, string>) => void }) {
    const slugs = repositories.filter((slug) => slug !== 'workspace').slice(0, 8);
    const [isOpen, setIsOpen] = useState(() => slugs.some((slug) => (notes[slug] ?? '') !== ''));

    if (slugs.length < 2) {
        return null;
    }

    return (
        <Field label="Instructions for one repository">
            <p className="-mt-1 mb-2 text-[12px] text-muted">Added to the prompt only when it runs there, for example "Tests here run with make test".</p>
            {isOpen ? (
                <div className="grid gap-2" data-testid="repository-instructions">
                    {slugs.map((slug) => (
                        <label key={slug} className="grid gap-1 text-[12px] text-muted">
                            {slug}
                            <TextInput placeholder={`Only for runs in ${slug.split('/').pop()}`} value={notes[slug] ?? ''} maxLength={500} onChange={(event) => onChange({ ...notes, [slug]: event.target.value })} />
                        </label>
                    ))}
                </div>
            ) : (
                <button type="button" onClick={() => setIsOpen(true)} className="text-left text-[12.5px] font-medium text-accent-text hover:underline" data-testid="repository-instructions-add">
                    + Add instructions for one repository
                </button>
            )}
        </Field>
    );
}

function Row({ label, isCustomized = false, help, children }: { label: string; isCustomized?: boolean; help?: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-[1fr_auto] items-center gap-x-2.5 gap-y-1 border-t border-hair px-3 py-2.5 text-[13px]">
            <span className="flex items-center gap-1.5">
                {label}
                {isCustomized && <span className="text-[11px] font-semibold text-accent-text">Changed</span>}
            </span>
            <span className="flex items-center gap-2">{children}</span>
            {help !== undefined && <small className="col-span-2 text-[11.5px] text-faint">{help}</small>}
        </div>
    );
}

/** The fine limits of a box, folded away. The header says how many differ from the team defaults, and each row says which. */
function Advanced({ rows, extra, guardrails, overrides, onChange, onReset }: { rows: GuardrailRow[]; extra?: { customized: boolean; node: ReactNode; onReset?: () => void }; guardrails: AutomationBoardProps['guardrails']; overrides: Record<string, GuardrailValue>; onChange: (key: string, value: GuardrailValue) => void; onReset: (rows: GuardrailRow[]) => void }) {
    const [isOpen, setIsOpen] = useState(false);
    const customized = rows.filter((row) => isRowCustomized(guardrails, overrides, row)).length + (extra?.customized === true ? 1 : 0);
    const id = useRef(`advanced-${Math.random().toString(36).slice(2, 8)}`).current;

    return (
        <div className="overflow-hidden rounded-card border border-hair" data-testid="advanced">
            <button type="button" aria-expanded={isOpen} aria-controls={id} onClick={() => setIsOpen((open) => !open)} className="flex w-full cursor-pointer items-center gap-2 bg-panel-2/50 px-3 py-2.5 text-left text-[13px] font-semibold">
                <ChevronRight size={13} aria-hidden className={cn('transition-transform duration-200 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                Advanced
                <span className="ml-auto">{customized > 0 ? <Chip tone="accent">{customized} changed</Chip> : <span className="text-[12px] font-normal text-faint">Defaults</span>}</span>
            </button>
            <div id={id} className="ab-disclosure" data-open={isOpen} inert={!isOpen}>
                <div>
                    {rows.map((row) => <GuardrailInput key={row.label} row={row} guardrails={guardrails} overrides={overrides} onChange={onChange} />)}
                    {extra?.node}
                    <div className="flex justify-end border-t border-hair px-3 py-2">
                        <Button variant="tertiary" disabled={customized === 0} onClick={() => { onReset(rows); extra?.onReset?.(); }}>Reset to defaults</Button>
                    </div>
                </div>
            </div>
        </div>
    );
}

function GuardrailInput({ row, guardrails, overrides, onChange }: { row: GuardrailRow; guardrails: AutomationBoardProps['guardrails']; overrides: Record<string, GuardrailValue>; onChange: (key: string, value: GuardrailValue) => void }) {
    const isCustomized = isRowCustomized(guardrails, overrides, row);
    const first = row.keys[0];
    const defaults = row.keys.map((key) => guardrails.defaults[key]);
    const help = row.kind === 'pair' ? `Default ${defaults[0]} of ${defaults[1]}.` : row.kind === 'batch' ? row.help : `Default ${defaults[0]}${guardrails.ceilings[first] === undefined ? '' : `, the team allows up to ${guardrails.ceilings[first]}`}. ${row.help}`;

    return (
        <Row label={row.label} isCustomized={isCustomized} help={help}>
            {row.kind === 'batch' ? (
                <Segmented label={row.label} value={String(guardrailValue(guardrails, overrides, first))} options={[{ value: 'each', label: 'Each' }, { value: 'hour', label: 'Hourly' }, { value: 'day', label: 'Daily' }]} onChange={(next) => onChange(first, next)} />
            ) : row.kind === 'pair' ? (
                <>
                    <NumberField label="Closed" value={Number(guardrailValue(guardrails, overrides, row.keys[0]))} onChange={(next) => onChange(row.keys[0], next)} />
                    of last
                    <NumberField label="Of the last" value={Number(guardrailValue(guardrails, overrides, row.keys[1]))} onChange={(next) => onChange(row.keys[1], next)} />
                </>
            ) : (
                <>
                    <NumberField label={row.label} value={Number(guardrailValue(guardrails, overrides, first))} max={guardrails.ceilings[first]} onChange={(next) => onChange(first, next)} />
                    {row.unit !== undefined && <span className="text-muted">{row.unit}</span>}
                </>
            )}
        </Row>
    );
}

type LimitKey = 'runs_per_day' | 'open_at_once';

/** A repository may have fewer runs a day or fewer open threads than the automation. An empty field follows the automation. */
function RepositoryLimitRows({ repositories, limits, dailyLimit, openAtOnce, ceilings, onChange }: { repositories: string[]; limits: AutomationBoardProps['guardrails']['repositoryLimits']; dailyLimit: number; openAtOnce: number; ceilings: Record<string, number>; onChange: (repository: string, key: LimitKey, value: number | null) => void }) {
    if (repositories.length === 0) {
        return null;
    }

    return (
        <div className="border-t border-hair px-3 py-2.5 text-[13px]" data-testid="repository-limits">
            <p className="font-medium">Per repository</p>
            <div className="mt-2 grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-3 gap-y-1.5">
                <span aria-hidden="true" />
                <span className="text-[11.5px] text-faint">Runs a day</span>
                <span className="text-[11.5px] text-faint">Open at once</span>
                {repositories.map((repository) => (
                    <Fragment key={repository}>
                        <span className="truncate" title={repository}>{repository.split('/').pop()}</span>
                        <OptionalNumberField label={`Runs a day in ${repository}`} value={limits[repository]?.runs_per_day} placeholder={dailyLimit} max={ceilings.runs_per_day} onChange={(next) => onChange(repository, 'runs_per_day', next)} />
                        <OptionalNumberField label={`Open at once in ${repository}`} value={limits[repository]?.open_at_once} placeholder={openAtOnce} max={ceilings.open_at_once} onChange={(next) => onChange(repository, 'open_at_once', next)} />
                    </Fragment>
                ))}
            </div>
            <small className="mt-2 block text-[11.5px] text-faint">A repository may get fewer runs or open threads than the rest. Empty follows the automation{ceilings.runs_per_day === undefined ? '' : `, the team allows up to ${ceilings.runs_per_day} runs a day`}.</small>
        </div>
    );
}

function OptionalNumberField({ label, value, placeholder, max, onChange }: { label: string; value: number | undefined; placeholder: number; max: number | undefined; onChange: (value: number | null) => void }) {
    return (
        <input
            type="number"
            inputMode="numeric"
            aria-label={label}
            min={1}
            max={max}
            value={value ?? ''}
            placeholder={String(placeholder)}
            onChange={(event) => onChange(clampLimit(event.target.value, max))}
            className="h-7 w-14 rounded-control border border-hair-strong bg-panel text-center text-[13px] tabular-nums text-body transition-[border-color,box-shadow] duration-150 placeholder:text-faint focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft motion-reduce:transition-none"
        />
    );
}
