/** Two or three options, one pressed. A group of buttons, so keyboard and screen readers get the state without extra roles. */
export function Segmented<T extends string>({ label, value, options, onChange, disabled = false }: { label: string; value: T; options: { value: T; label: string }[]; onChange: (value: T) => void; disabled?: boolean }) {
    return (
        <div role="group" aria-label={label} className="inline-flex max-w-full self-start rounded-control bg-panel-2 p-0.5">
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={option.value === value}
                    disabled={disabled}
                    onClick={() => option.value !== value && onChange(option.value)}
                    className={`min-h-8 whitespace-nowrap rounded-[6px] px-2.5 py-1 text-[12.5px] transition-colors duration-150 motion-reduce:transition-none disabled:cursor-not-allowed disabled:opacity-60 ${option.value === value ? 'bg-panel font-medium text-body shadow-card' : 'text-muted hover:text-body'}`}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}
