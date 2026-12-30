import { cn } from '@geocodio/console-ui';

const SEGMENT_BUTTON = 'inline-flex h-6 cursor-pointer items-center rounded-control px-2.5 text-[12px] whitespace-nowrap max-sm:h-9 max-sm:px-3.5';

export function Switch<Value extends string>({ label, value, options, onChange, testId }: { label: string; value: Value; options: { key: Value; label: string; name?: string }[]; onChange: (value: Value) => void; testId: string }) {
    return (
        <div className="inline-flex shrink-0 items-center gap-0.5 rounded-control bg-panel-2 p-0.5" role="group" aria-label={label} data-testid={testId}>
            {options.map((option) => (
                <button
                    key={option.key}
                    type="button"
                    aria-pressed={value === option.key}
                    aria-label={option.name}
                    title={option.name}
                    onClick={() => onChange(option.key)}
                    className={cn(SEGMENT_BUTTON, value === option.key ? 'bg-panel font-medium text-body shadow-sm' : 'text-muted hover:text-body')}
                    data-testid={`${testId}-${option.key}`}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/** Whether a design is scaled to the room it has or shows at its real size. */
export function PageSizeSwitch({ isFit, onChange }: { isFit: boolean; onChange: (isFit: boolean) => void }) {
    return <Switch label="Page size" testId="page-size" value={isFit ? 'fit' : 'real'} onChange={(value) => onChange(value === 'fit')} options={[{ key: 'fit', label: 'Fit', name: 'Fit the whole width' }, { key: 'real', label: '100%', name: 'Real size' }]} />;
}
