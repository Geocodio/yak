import { useForm } from '@inertiajs/react';
import { Button, Checkbox, Dialog, Field, Select, TextInput, Textarea } from '@geocodio/console-ui';
import { Trash2 } from 'lucide-react';
import { update } from '@/routes/automations';
import type { AutomationRow, AutomationsPageProps, AutomationSchedule, AutomationTrigger } from '@/types/automations';
import { toolWords } from '@/lib/toolWords';
import { teamAccount, whoChange, writeToolsOf } from './automationText';
import { homeZone } from './schedule';
import { SchedulePicker } from './SchedulePicker';
import { WhoIsItFor } from './WhoIsItFor';

const TRIGGERS: { value: AutomationTrigger; label: string }[] = [
    { value: 'time', label: 'At a time' },
    { value: 'call', label: 'When another tool calls' },
    { value: 'check', label: 'When a number looks wrong' },
];
const RULES = [
    { value: 'above', label: 'is above' },
    { value: 'below', label: 'is below' },
    { value: 'change', label: 'moves by more than (%)' },
];
const DETAILS_HINT = 'Write it as JSON, like {"report": "errors"}.';
const CHECK_EVERY = [15, 30, 60, 120, 360, 720, 1440].map((minutes) => ({ value: String(minutes), label: minutes < 60 ? `${minutes} minutes` : minutes === 60 ? '1 hour' : `${minutes / 60} hours` }));

type FormData = {
    name: string;
    prompt: string;
    isPrivate: boolean;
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
export function AutomationEditDialog({ row, page, onClose, onDelete }: { row: AutomationRow; page: Pick<AutomationsPageProps, 'connections' | 'people' | 'repositories' | 'picker' | 'teamAccountIds'>; onClose: () => void; onDelete: () => void }) {
    const form = useForm<FormData>({
        name: row.name,
        prompt: row.prompt,
        isPrivate: row.isPrivate,
        trigger: row.trigger,
        schedule: row.schedule ?? { every: 'day', at: '09:00' },
        timezone: row.timezone ?? homeZone(),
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
    const change = whoChange(row, form.data.isPrivate, teamAccount(page.picker, page.teamAccountIds, form.data.repository));
    const setCheck = (next: Partial<FormData['check']>) => form.setData('check', { ...form.data.check, ...next });
    const toggleTell = (id: number, isOn: boolean) => form.setData('tellUserIds', isOn ? [...form.data.tellUserIds, id] : form.data.tellUserIds.filter((each) => each !== id));
    const toggleWrite = (name: string, isOn: boolean) => form.setData('allowedWrites', isOn ? [...form.data.allowedWrites, name] : form.data.allowedWrites.filter((each) => each !== name));

    const save = () => {
        form.transform((data) => ({
            name: data.name.trim(),
            prompt: data.prompt.trim(),
            isPrivate: data.isPrivate,
            trigger: data.trigger,
            schedule: data.trigger === 'time' ? data.schedule : null,
            timezone: data.timezone,
            check:
                data.trigger === 'check'
                    ? { connectionId: Number(data.check.connectionId), tool: data.check.tool, arguments: JSON.parse(data.check.argumentsText || '{}') as Record<string, unknown>, path: data.check.path, everyMinutes: Number(data.check.everyMinutes), rule: { kind: data.check.kind, value: Number(data.check.value), window: row.check?.rule.window ?? 5 } }
                    : null,
            repository: data.repository === '' ? null : data.repository,
            ...(data.isPrivate ? {} : { tellUserIds: data.tellUserIds }),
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
                <div className="min-w-0" data-testid="automation-who-edit">
                    <p className="mb-1.5 text-[13px] font-medium text-muted" aria-hidden="true">Who is it for?</p>
                    <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
                        <WhoIsItFor isPrivate={form.data.isPrivate} onChange={(isPrivate) => form.setData('isPrivate', isPrivate)} canBeTeam={page.teamAccountIds[''] !== null} canBePrivate={row.canMakePrivate} />
                    </div>
                    {change !== null && <p className="mt-2 rounded-lg bg-panel-2 px-3 py-2 text-[12.5px] text-body" role="status"><strong className="font-semibold">{change.lead}</strong> {change.text}</p>}
                    {errors.isPrivate !== undefined && <p className="mt-1 text-[12.5px] text-fail" role="alert">{errors.isPrivate}</p>}
                </div>
                <Field label="When it starts">
                    <Select options={TRIGGERS} value={form.data.trigger} onChange={(value) => value !== null && form.setData('trigger', value as AutomationTrigger)} aria-label="When it starts" data-testid="automation-trigger" />
                </Field>

                {form.data.trigger === 'time' && (
                    <SchedulePicker
                        schedule={form.data.schedule}
                        timezone={form.data.timezone}
                        onChange={(schedule) => form.setData('schedule', schedule)}
                        onTimezoneChange={(timezone) => form.setData('timezone', timezone)}
                        error={errors.schedule ?? errors['schedule.every'] ?? errors['schedule.at'] ?? errors['schedule.daysOfWeek'] ?? errors['schedule.dayOfMonth'] ?? errors.timezone}
                    />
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
                    <Field label="Most runs a day" description={form.data.trigger === 'time' && form.data.schedule.every === 'hour' && Number(form.data.dailyLimit) < 24 ? '1 to 48. Every hour needs 24.' : '1 to 48'} error={errors.dailyLimit}>
                        <TextInput type="number" min={1} max={48} value={form.data.dailyLimit} onChange={(event) => form.setData('dailyLimit', event.target.value)} />
                    </Field>
                </div>

                <fieldset className="m-0 min-w-0 border-0 p-0">
                    <legend className="mb-1.5 text-[13px] font-medium text-body">Tell</legend>
                    <p className="text-[12.5px] text-muted">{form.data.isPrivate ? 'Only you get the message when it finds something.' : 'These people get the message when it finds something.'}</p>
                    {!form.data.isPrivate && (
                        <div className="mt-2 grid gap-1.5 sm:grid-cols-2">
                            {page.people.map((person) => (
                                <Checkbox key={person.id} label={person.name} checked={form.data.tellUserIds.includes(person.id)} onCheckedChange={(isOn) => toggleTell(person.id, isOn)} />
                            ))}
                        </div>
                    )}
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
