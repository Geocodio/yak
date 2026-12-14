import { cn } from '@geocodio/console-ui';
import type { ReactNode } from 'react';

type Props<T extends string> = {
    label: string;
    value: T;
    options: { value: T; label: string; icon?: ReactNode; disabled?: boolean }[];
    onChange: (value: T) => void;
    disabled?: boolean;
    /** As wide as its place, with options of one width. */
    isWide?: boolean;
    /** One option above the other from the `sm` width on. */
    isStacked?: boolean;
};

/** Two or three options, one pressed. A group of buttons, so keyboard and screen readers get the state without extra roles. */
export function Segmented<T extends string>({ label, value, options, onChange, disabled = false, isWide = false, isStacked = false }: Props<T>) {
    return (
        <div role="group" aria-label={label} className={cn('max-w-full self-start rounded-control bg-panel-2 p-0.5', isWide ? 'flex w-full' : 'inline-flex', isStacked && 'self-stretch sm:flex-col')}>
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={option.value === value}
                    disabled={disabled || option.disabled}
                    onClick={() => option.value !== value && onChange(option.value)}
                    className={cn(
                        'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-[6px] px-2.5 py-1 text-[12.5px] transition-colors duration-150 motion-reduce:transition-none disabled:cursor-not-allowed disabled:opacity-60',
                        isStacked ? 'min-h-6 flex-1 py-0 max-sm:min-w-13' : 'min-h-8',
                        isWide && 'flex-1',
                        option.value === value ? 'bg-panel font-medium text-body shadow-card' : 'text-muted hover:text-body',
                    )}
                >
                    {option.icon}
                    {option.label}
                </button>
            ))}
        </div>
    );
}
