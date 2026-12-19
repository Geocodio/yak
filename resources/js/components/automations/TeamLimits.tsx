import { useForm } from '@inertiajs/react';
import { Button, cn, TextInput } from '@geocodio/console-ui';
import { useMemo } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { Segmented } from '@/components/connections/Segmented';
import { update } from '@/routes/settings/automations';
import { ceilingHint, EVENT_BATCHES, isChanged, LIMIT_ROWS, readLimit, type LimitValues } from './limits';

export type Guardrails = { defaults: LimitValues; ceilings: Record<string, number>; shipped: { defaults: LimitValues; ceilings: Record<string, number> } };

/** The defaults that every automation starts with and the ceilings that none may pass. An admin edits them; everybody else reads them. */
export function TeamLimits({ guardrails, canEdit }: { guardrails: Guardrails; canEdit: boolean }) {
    const saved = useMemo(() => ({ defaults: guardrails.defaults, ceilings: guardrails.ceilings }), [guardrails.defaults, guardrails.ceilings]);
    const form = useForm<{ defaults: Record<string, string>; ceilings: Record<string, string> }>({
        defaults: Object.fromEntries(Object.entries(guardrails.defaults).map(([key, value]) => [key, String(value)])),
        ceilings: Object.fromEntries(Object.entries(guardrails.ceilings).map(([key, value]) => [key, String(value)])),
    });
    const errors = form.errors as Record<string, string>;
    const current = {
        defaults: Object.fromEntries(Object.entries(form.data.defaults).map(([key, text]) => [key, key === 'event_batch' ? text : (readLimit(text) ?? text)])),
        ceilings: Object.fromEntries(Object.entries(form.data.ceilings).map(([key, text]) => [key, readLimit(text) ?? 0])),
    } as { defaults: LimitValues; ceilings: Record<string, number> };
    const hasInvalid = LIMIT_ROWS.some((row) => readLimit(form.data.defaults[row.key] ?? '') === null) || Object.values(form.data.ceilings).some((text) => readLimit(text) === null);
    const isDifferent = isChanged(current, saved);
    const isShipped = !isChanged(current, { defaults: guardrails.shipped.defaults, ceilings: guardrails.shipped.ceilings });

    const setDefault = (key: string, text: string) => form.setData('defaults', { ...form.data.defaults, [key]: text });
    const setCeiling = (key: string, text: string) => form.setData('ceilings', { ...form.data.ceilings, [key]: text });

    const field = (id: string, label: string, value: string, onChange: (text: string) => void, extra?: string) => (
        <TextInput id={id} value={value} onChange={(event) => onChange(event.target.value)} inputMode="numeric" aria-label={label} aria-invalid={readLimit(value) === null || undefined} disabled={!canEdit} className={cn('w-16 text-right tabular-nums sm:w-20', extra)} />
    );

    return (
        <section aria-labelledby="limits-heading" className="flex flex-col gap-2" data-testid="team-limits">
            <h3 id="limits-heading" className="text-[14px] font-semibold">Limits</h3>
            <p className="text-[12.5px] text-muted">{canEdit ? 'What each automation starts with, and the most that any of them can be given. A person can tighten their own automation, and can ask for more only up to the ceiling.' : 'Set by your admins. An automation starts with these, and none can go past the ceiling.'}</p>
            <form onSubmit={(event) => { event.preventDefault(); form.put(update.url(), { preserveScroll: true }); }}>
                <Card className="divide-y divide-hair overflow-hidden">
                    <div className="grid grid-cols-[minmax(0,1fr)_auto_auto] gap-x-4 px-3.5 py-2 text-[11.5px] font-semibold uppercase tracking-[0.05em] text-faint">
                        <span>Limit</span>
                        <span className="w-16 text-right sm:w-20">Default</span>
                        <span className="w-16 text-right sm:w-20">Ceiling</span>
                    </div>
                    {LIMIT_ROWS.map((row) => {
                        const error = errors[`defaults.${row.key}`] ?? errors[`ceilings.${row.key}`];
                        const hint = ceilingHint(row.key, guardrails.shipped.ceilings);

                        return (
                            <div key={row.key} className="grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-4 px-3.5 py-3" data-testid={`limit-${row.key}`}>
                                <label htmlFor={`default-${row.key}`} className="min-w-0">
                                    <span className="block font-medium">{row.label}</span>
                                    <span className="block text-[12px] text-muted">{row.help}{hint !== null && canEdit ? ` ${hint}.` : ''}</span>
                                    {error !== undefined && <span role="alert" className="mt-1 block text-[12px] text-fail">{error}</span>}
                                </label>
                                {field(`default-${row.key}`, `${row.label}, default`, form.data.defaults[row.key] ?? '', (text) => setDefault(row.key, text))}
                                {row.hasCeiling ? field(`ceiling-${row.key}`, `${row.label}, ceiling`, form.data.ceilings[row.key] ?? '', (text) => setCeiling(row.key, text)) : <span className="w-16 text-right text-faint sm:w-20" aria-hidden="true">-</span>}
                            </div>
                        );
                    })}
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-3.5 py-3" data-testid="limit-event_batch">
                        <span className="min-w-0">
                            <span className="block font-medium">Event runs</span>
                            <span className="block text-[12px] text-muted">How an automation that waits for events collects them.</span>
                        </span>
                        <Segmented label="Event runs" value={(form.data.defaults.event_batch as 'each' | 'hour' | 'day' | undefined) ?? 'day'} disabled={!canEdit} options={EVENT_BATCHES} onChange={(value) => setDefault('event_batch', value)} />
                    </div>
                </Card>
                {canEdit && (
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <Button type="submit" variant="primary" pending={form.processing} disabled={!isDifferent || hasInvalid} data-testid="limits-save">Save limits</Button>
                        <Button
                            type="button"
                            variant="link"
                            disabled={isShipped}
                            onClick={() => {
                                form.setData({
                                    defaults: Object.fromEntries(Object.entries(guardrails.shipped.defaults).map(([key, value]) => [key, String(value)])),
                                    ceilings: Object.fromEntries(Object.entries(guardrails.shipped.ceilings).map(([key, value]) => [key, String(value)])),
                                });
                            }}
                        >
                            Back to what Yak ships
                        </Button>
                    </div>
                )}
            </form>
        </section>
    );
}
