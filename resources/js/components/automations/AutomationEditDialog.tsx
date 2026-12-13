import { useForm } from '@inertiajs/react';
import { Button, Checkbox, Dialog, Field, Select, TextInput, Textarea } from '@geocodio/console-ui';
import { Trash2 } from 'lucide-react';
import { useMemo } from 'react';
import { update } from '@/routes/automations';
import type { AutomationRow, AutomationsPageProps, AutomationSchedule, AutomationTrigger } from '@/types/automations';
import { toolWords } from '@/lib/toolWords';
import { writeToolsOf } from './automationText';

const TRIGGERS: { value: AutomationTrigger; label: string }[] = [
    { value: 'time', label: 'At a time' },
    { value: 'call', label: 'When another tool calls' },
    { value: 'check', label: 'When a number looks wrong' },
];
const EVERY = [
    { value: 'hour', label: 'Every hour' },
    { value: 'day', label: 'Every day' },
    { value: 'weekday', label: 'Every weekday' },
    { value: 'week', label: 'Every week' },
    { value: 'month', label: 'Every month' },
];
const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'].map((label, index) => ({ value: String(index + 1), label }));
const RULES = [
    { value: 'above', label: 'is above' },
    { value: 'below', label: 'is below' },
    { value: 'change', label: 'moves by more than (%)' },
];
const DETAILS_HINT = 'Write it as JSON, like {"report": "errors"}.';
const CHECK_EVERY = [15, 30, 60, 120, 360, 720, 1440].map((minutes) => ({ value: String(minutes), label: minutes < 60 ? `${minutes} minutes` : minutes === 60 ? '1 hour' : `${minutes / 60} hours` }));

function timeZones(current: string | null): { value: string; label: string }[] {
    const known = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf?.('timeZone') ?? [];
    const all = new Set(['UTC', ...known, ...(current ? [current] : [])]);

    return [...all].map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }));
}

type FormData = {
    name: string;
    prompt: string;
    trigger: AutomationTrigger;
    schedule: AutomationSchedule;
    timezone: string;
    check: { connectionId: string; tool: string; argumentsText: string; path: string; everyMinutes: string; kind: 'above' | 'below' | 'change'; value: string };
    repository: string;
    tellUserIds: number[];
    allowedWrites: string[];
    dailyLimit: string;
};

/** Every field of an automation in one dialog. The account and model are changed on the row itself. */
export function AutomationEditDialog({ row, page, onClose, onDelete }: { row: AutomationRow; page: Pick<AutomationsPageProps, 'connections' | 'people' | 'repositories'>; onClose: () => void; onDelete: () => void }) {
    const zones = useMemo(() => timeZones(row.timezone), [row.timezone]);
    const form = useForm<FormData>({
        name: row.name,
        prompt: row.prompt,
        trigger: row.trigger,
        schedule: row.schedule ?? { every: 'day', at: '09:00' },
        timezone: row.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone,
        check: {
            connectionId: String(row.check?.connectionId ?? page.connections[0]?.id ?? ''),
            tool: row.check?.tool ?? '',
            argumentsText: JSON.stringify(row.check?.arguments ?? {}),
            path: row.check?.path ?? '',
            everyMinutes: String(row.check?.everyMinutes ?? 60),
            kind: row.check?.rule.kind ?? 'above',
            value: String(row.check?.rule.value ?? ''),
        },
        repository: row.repository ?? '',
        tellUserIds: row.tell.map((person) => person.id),
        allowedWrites: row.allowedWrites,
        dailyLimit: String(row.dailyLimit),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const connection = page.connections.find((each) => String(each.id) === form.data.check.connectionId);
    const readTools = (connection?.tools ?? []).filter((tool) => tool.isRead).map((tool) => ({ value: tool.name, label: toolWords(tool.name) }));
    const writes = writeToolsOf(page.connections);
    const argumentsError = (() => {
        try {
            const parsed: unknown = JSON.parse(form.data.check.argumentsText || '{}');

            return typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed) ? null : DETAILS_HINT;
        } catch {
            return DETAILS_HINT;
        }
    })();
    const canSave = form.data.name.trim() !== '' && form.data.prompt.trim() !== '' && (form.data.trigger !== 'check' || argumentsError === null);
    const setSchedule = (next: Partial<AutomationSchedule>) => form.setData('schedule', { ...form.data.schedule, ...next });
    const setCheck = (next: Partial<FormData['check']>) => form.setData('check', { ...form.data.check, ...next });
    const toggleTell = (id: number, isOn: boolean) => form.setData('tellUserIds', isOn ? [...form.data.tellUserIds, id] : form.data.tellUserIds.filter((each) => each !== id));
    const toggleWrite = (name: string, isOn: boolean) => form.setData('allowedWrites', isOn ? [...form.data.allowedWrites, name] : form.data.allowedWrites.filter((each) => each !== name));

    const save = () => {
        form.transform((data) => ({
            name: data.name.trim(),
            prompt: data.prompt.trim(),
            trigger: data.trigger,
            schedule: data.trigger === 'time' ? { every: data.schedule.every, at: data.schedule.at ?? '09:00', ...(data.schedule.every === 'week' ? { dayOfWeek: data.schedule.dayOfWeek ?? 1 } : {}), ...(data.schedule.every === 'month' ? { dayOfMonth: data.schedule.dayOfMonth ?? 1 } : {}) } : null,
            timezone: data.timezone,
            check:
                data.trigger === 'check'
                    ? { connectionId: Number(data.check.connectionId), tool: data.check.tool, arguments: JSON.parse(data.check.argumentsText || '{}') as Record<string, unknown>, path: data.check.path, everyMinutes: Number(data.check.everyMinutes), rule: { kind: data.check.kind, value: Number(data.check.value), window: row.check?.rule.window ?? 5 } }
                    : null,
            repository: data.repository === '' ? null : data.repository,
            tellUserIds: data.tellUserIds,
            allowedWrites: data.allowedWrites,
            dailyLimit: Number(data.dailyLimit),
        }));
        form.patch(update.url(row.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={row.isDraft ? 'Change the new automation' : `Change ${row.name || 'automation'}`}
            description={row.isDraft ? 'Nothing runs until you turn it on.' : 'A change counts from the next run.'}
            width="w-[min(640px,100vw)]"
            footer={
                <div className="flex w-full items-center gap-2">
                    {!row.isDraft && (
                        <Button variant="tertiary" icon={<Trash2 size={14} aria-hidden="true" />} disabled={form.processing} onClick={onDelete} data-testid="automation-delete">Delete</Button>
                    )}
                    <span className="ml-auto flex gap-2">
                        <Button variant="tertiary" onClick={onClose}>Cancel</Button>
                        <Button variant="primary" disabled={!canSave} pending={form.processing} onClick={save} data-testid="automation-save">Save</Button>
                    </span>
                </div>
            }
        >
            <div className="flex max-h-[min(62dvh,600px)] flex-col gap-4 overflow-y-auto pb-5 pr-1 [mask-image:linear-gradient(to_bottom,#000_calc(100%-18px),transparent)]" data-testid="automation-edit">
                <Field label="Name" error={errors.name}>
                    <TextInput value={form.data.name} maxLength={120} onChange={(event) => form.setData('name', event.target.value)} data-testid="automation-name" />
                </Field>
                <Field label="What Yak does" description="Write it as you would to a colleague." error={errors.prompt}>
                    <Textarea rows={5} value={form.data.prompt} onChange={(event) => form.setData('prompt', event.target.value)} data-testid="automation-prompt" />
                </Field>
                <Field label="When it starts">
                    <Select options={TRIGGERS} value={form.data.trigger} onChange={(value) => value !== null && form.setData('trigger', value as AutomationTrigger)} aria-label="When it starts" data-testid="automation-trigger" />
                </Field>

                {form.data.trigger === 'time' && (
                    <div className="grid gap-3 sm:grid-cols-2" data-testid="automation-schedule">
                        <Field label="How often" error={errors['schedule.every'] ?? errors.schedule}>
                            <Select options={EVERY} value={form.data.schedule.every} onChange={(value) => value !== null && setSchedule({ every: value as AutomationSchedule['every'] })} aria-label="How often" />
                        </Field>
                        <Field label={form.data.schedule.every === 'hour' ? 'At this minute of the hour' : 'At'} error={errors['schedule.at']}>
                            <TextInput type="time" value={form.data.schedule.at ?? '09:00'} onChange={(event) => setSchedule({ at: event.target.value })} />
                        </Field>
                        {form.data.schedule.every === 'week' && (
                            <Field label="On">
                                <Select options={WEEKDAYS} value={String(form.data.schedule.dayOfWeek ?? 1)} onChange={(value) => value !== null && setSchedule({ dayOfWeek: Number(value) })} aria-label="Day of the week" />
                            </Field>
                        )}
                        {form.data.schedule.every === 'month' && (
                            <Field label="On day" description="1 to 28" error={errors['schedule.dayOfMonth']}>
                                <TextInput type="number" min={1} max={28} value={String(form.data.schedule.dayOfMonth ?? 1)} onChange={(event) => setSchedule({ dayOfMonth: Number(event.target.value) })} />
                            </Field>
                        )}
                        <Field label="Time zone" error={errors.timezone}>
                            <Select options={zones} value={form.data.timezone} onChange={(value) => value !== null && form.setData('timezone', value)} aria-label="Time zone" popupClassName="max-h-72" />
                        </Field>
                    </div>
                )}

                {form.data.trigger === 'call' && (
                    <p className="rounded-lg bg-panel-2 px-3 py-2 text-[13px] text-muted">
                        When you turn it on, Yak shows a secret address once. Another tool calls it with a POST request, up to 30 times an hour. What the tool sends is shown to Yak as data from outside.
                    </p>
                )}

                {form.data.trigger === 'check' && (
                    <div className="grid gap-3 sm:grid-cols-2" data-testid="automation-check">
                        {page.connections.length === 0 ? (
                            <p className="rounded-lg bg-panel-2 px-3 py-2 text-[13px] text-muted sm:col-span-2">You have no connection to check yet. Add one under Connections first.</p>
                        ) : (
                            <>
                                <Field label="Connection" error={errors['check.connectionId'] ?? errors.check}>
                                    <Select options={page.connections.map((each) => ({ value: String(each.id), label: each.name }))} value={form.data.check.connectionId} onChange={(value) => value !== null && setCheck({ connectionId: value, tool: '' })} aria-label="Connection" />
                                </Field>
                                <Field label="What to read" error={errors['check.tool']}>
                                    <Select options={readTools} value={form.data.check.tool === '' ? null : form.data.check.tool} placeholder="Pick a tool" onChange={(value) => value !== null && setCheck({ tool: value })} aria-label="What to read" disabled={readTools.length === 0} />
                                </Field>
                                <Field label="Details for it" description="What the connection wants to know, as JSON. Leave {} when it needs nothing." error={argumentsError ?? errors['check.arguments']} className="sm:col-span-2">
                                    <TextInput className="font-mono" value={form.data.check.argumentsText} onChange={(event) => setCheck({ argumentsText: event.target.value })} />
                                </Field>
                                <Field label="Which number" description="Its name in the answer, like total or data.count." error={errors['check.path']}>
                                    <TextInput value={form.data.check.path} onChange={(event) => setCheck({ path: event.target.value })} />
                                </Field>
                                <Field label="Check every" error={errors['check.everyMinutes']}>
                                    <Select options={CHECK_EVERY} value={form.data.check.everyMinutes} onChange={(value) => value !== null && setCheck({ everyMinutes: value })} aria-label="Check every" />
                                </Field>
                                <Field label="Wake Yak when the number">
                                    <Select options={RULES} value={form.data.check.kind} onChange={(value) => value !== null && setCheck({ kind: value as FormData['check']['kind'] })} aria-label="Rule" />
                                </Field>
                                <Field label="Value" error={errors['check.rule.value']}>
                                    <TextInput type="number" value={form.data.check.value} onChange={(event) => setCheck({ value: event.target.value })} />
                                </Field>
                            </>
                        )}
                    </div>
                )}

                <div className="grid gap-3 sm:grid-cols-2">
                    <Field label="Repository" description="Where it opens pull requests." error={errors.repository}>
                        <Select options={[{ value: '', label: 'Any, when needed' }, ...page.repositories.map((slug) => ({ value: slug, label: slug }))]} value={form.data.repository} onChange={(value) => form.setData('repository', value ?? '')} aria-label="Repository" popupClassName="max-h-72" />
                    </Field>
                    <Field label="Most runs a day" description="1 to 48" error={errors.dailyLimit}>
                        <TextInput type="number" min={1} max={48} value={form.data.dailyLimit} onChange={(event) => form.setData('dailyLimit', event.target.value)} />
                    </Field>
                </div>

                <fieldset className="m-0 min-w-0 border-0 p-0">
                    <legend className="mb-1.5 text-[13px] font-medium text-body">Tell</legend>
                    <p className="mb-2 text-[12.5px] text-muted">These people get the message when it finds something.</p>
                    <div className="grid gap-1.5 sm:grid-cols-2">
                        {page.people.map((person) => (
                            <Checkbox key={person.id} label={person.name} checked={form.data.tellUserIds.includes(person.id)} onCheckedChange={(isOn) => toggleTell(person.id, isOn)} />
                        ))}
                    </div>
                </fieldset>

                {writes.length > 0 && (
                    <fieldset className="m-0 min-w-0 border-0 p-0" data-testid="automation-writes">
                        <legend className="mb-1.5 text-[13px] font-medium text-body">It may change things</legend>
                        <p className="mb-2 text-[12.5px] text-muted">Everything else in a connection is read only. A tool that is not ticked is refused.</p>
                        <div className="grid gap-1.5">
                            {writes.map((tool) => (
                                <Checkbox key={tool.name} label={tool.label} checked={form.data.allowedWrites.includes(tool.name)} onCheckedChange={(isOn) => toggleWrite(tool.name, isOn)} />
                            ))}
                        </div>
                    </fieldset>
                )}
            </div>
        </Dialog>
    );
}
