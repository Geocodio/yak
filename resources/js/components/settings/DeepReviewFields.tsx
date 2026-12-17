import { Badge, Select, TextInput, Toggle } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import type { DeepReviewLayer, DeepReviewSettingsProps, DeepReviewValues, SpecialistSettings } from '@/types/reviewSettings';

type Field = 'large_change_lines' | 'max_account_usage' | 'risk_trigger';
type SpecialistField = keyof SpecialistSettings;

const headline = (name: string) => name.charAt(0).toUpperCase() + name.slice(1);

/**
 * The deep review values. On the global page `layer` holds every value and a value that differs from the config default
 * is marked as changed; on a repository `layer` holds only what the repository overrides, the rest shows the global value.
 */
export function DeepReviewFields({ data, mode, layer, onChange }: { data: DeepReviewSettingsProps; mode: 'global' | 'repository'; layer: DeepReviewLayer; onChange: (layer: DeepReviewLayer) => void }) {
    const isRepository = mode === 'repository';
    const base: DeepReviewValues = isRepository ? data.global : data.defaults;
    const resetWord = isRepository ? 'Reset to global' : 'Reset to default';
    const markerWord = isRepository ? 'Overrides global' : 'Changed';

    const valueOf = <F extends Field>(field: F): DeepReviewValues[F] => (layer[field] ?? base[field]) as DeepReviewValues[F];
    const specialistValue = <K extends SpecialistField>(name: string, field: K): SpecialistSettings[K] => (layer.specialists?.[name]?.[field] ?? base.specialists[name][field]) as SpecialistSettings[K];
    const isSet = (field: Field) => (isRepository ? layer[field] !== undefined : valueOf(field) !== base[field]);
    const isSpecialistSet = (name: string, field: SpecialistField) => (isRepository ? layer.specialists?.[name]?.[field] !== undefined : specialistValue(name, field) !== base.specialists[name][field]);

    const setField = (field: Field, value: number | boolean) => onChange({ ...layer, [field]: value });
    const resetField = (field: Field) => {
        const { [field]: _removed, ...rest } = layer;
        onChange(isRepository ? rest : { ...rest, [field]: base[field] });
    };
    const setSpecialist = (name: string, field: SpecialistField, value: string | number | boolean) => onChange({ ...layer, specialists: { ...layer.specialists, [name]: { ...layer.specialists?.[name], [field]: value } } });
    const resetSpecialist = (name: string, field: SpecialistField) => {
        const { [field]: _removed, ...rest } = layer.specialists?.[name] ?? {};
        const specialists = { ...layer.specialists, [name]: isRepository ? rest : { ...rest, [field]: base.specialists[name][field] } };
        onChange({ ...layer, specialists });
    };

    const marker = (isChanged: boolean, onReset: () => void, testId: string): ReactNode =>
        isChanged ? (
            <span className="flex items-center gap-1.5 text-[11.5px]" data-testid={`${testId}-marker`}>
                <Badge tone="info">{markerWord}</Badge>
                <button type="button" className="cursor-pointer text-accent-text hover:underline" data-testid={`${testId}-reset`} onClick={onReset}>
                    {resetWord}
                </button>
            </span>
        ) : null;

    const row = (label: string, help: string, control: ReactNode, field: Field) => (
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0" data-testid={`deep-${field}`}>
            <div className="min-w-0">
                <div className="font-medium">{label}</div>
                <div className="text-[12px] text-muted">{help}</div>
                {marker(isSet(field), () => resetField(field), `deep-${field}`)}
            </div>
            <div className="flex items-center justify-end gap-1.5">{control}</div>
        </div>
    );

    return (
        <div className="flex flex-col divide-y divide-hair text-[13px]">
            {row(
                'Large change threshold',
                'Changed lines of code at which a change counts as large and gets a deep review. Tests, docs and generated files do not count.',
                <>
                    <TextInput value={String(valueOf('large_change_lines'))} inputMode="numeric" aria-label="Large change threshold" className="w-24 text-right tabular-nums" onChange={(event) => setField('large_change_lines', Number(event.target.value.replace(/\D/g, '')) || 0)} />
                    <span className="min-w-[34px] text-[12px] text-muted">lines</span>
                </>,
                'large_change_lines',
            )}
            {!isRepository &&
                row(
                    'Shared account usage cap',
                    'A deep review waits for the 5-hour window to reset when the shared Claude account is at or above this share. Every repository uses it.',
                    <>
                        <TextInput value={String(Math.round(valueOf('max_account_usage') * 100))} inputMode="numeric" aria-label="Shared account usage cap" className="w-20 text-right tabular-nums" onChange={(event) => setField('max_account_usage', Math.min(100, Number(event.target.value.replace(/\D/g, '')) || 0) / 100)} />
                        <span className="min-w-[34px] text-[12px] text-muted">%</span>
                    </>,
                    'max_account_usage',
                )}
            {row('Risk concerns start a deep review', 'A change that touches one of the repository’s risk concerns gets a deep review, and a critical one runs the specialists more often.', <Toggle checked={valueOf('risk_trigger')} onCheckedChange={(checked) => setField('risk_trigger', checked)} label="Risk concerns start a deep review" />, 'risk_trigger')}

            <div className="pt-3" data-testid="deep-specialists">
                <div className="mb-2 font-medium">Specialists</div>
                <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0">
                    {data.specialists.map((specialist) => {
                        const name = specialist.name;
                        const fields: SpecialistField[] = ['model', 'runs', 'repeat_on_critical', 'enabled'];
                        const changed = fields.filter((field) => isSpecialistSet(name, field));

                        return (
                            <li key={name} className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0" data-testid={`deep-specialist-${name}`}>
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span className="font-medium">{headline(name)}</span>
                                    {specialist.isOptional && <span className="text-[11.5px] text-muted">When the diff fits</span>}
                                    {changed.length > 0 && (
                                        <span className="flex items-center gap-1.5 text-[11.5px]" data-testid={`deep-specialist-${name}-marker`}>
                                            <Badge tone="info">{markerWord}</Badge>
                                            <button type="button" className="cursor-pointer text-accent-text hover:underline" data-testid={`deep-specialist-${name}-reset`} onClick={() => changed.forEach((field) => resetSpecialist(name, field))}>
                                                {resetWord}
                                            </button>
                                        </span>
                                    )}
                                </div>
                                <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-[12.5px]">
                                    <Select aria-label={`${headline(name)} model`} options={data.models} value={specialistValue(name, 'model')} onChange={(value) => value !== null && setSpecialist(name, 'model', value)} />
                                    <label className="flex items-center gap-1.5 text-muted">
                                        Runs
                                        <TextInput value={String(specialistValue(name, 'runs'))} inputMode="numeric" aria-label={`${headline(name)} runs`} className="w-14 text-right tabular-nums" onChange={(event) => setSpecialist(name, 'runs', Math.min(10, Number(event.target.value.replace(/\D/g, '')) || 1))} />
                                    </label>
                                    <span className="flex items-center gap-1.5 text-muted">
                                        More on critical
                                        <Toggle checked={specialistValue(name, 'repeat_on_critical')} onCheckedChange={(checked) => setSpecialist(name, 'repeat_on_critical', checked)} label={`${headline(name)} runs more on a critical change`} />
                                    </span>
                                    <span className="flex items-center gap-1.5 text-muted">
                                        On
                                        <Toggle checked={specialistValue(name, 'enabled')} onCheckedChange={(checked) => setSpecialist(name, 'enabled', checked)} label={`${headline(name)} on`} />
                                    </span>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}
