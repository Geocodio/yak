import { TextInput } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import type { SentryPolicyValues } from '@/types/automations';

export const LEVEL_OPTIONS: { value: SentryPolicyValues['minimumLevel']; label: string }[] = [
    { value: 'warning', label: 'Warning' },
    { value: 'error', label: 'Error' },
    { value: 'fatal', label: 'Fatal' },
];

export const WINDOW_OPTIONS: { value: SentryPolicyValues['window']; label: string }[] = [
    { value: '1h', label: '1 hour' },
    { value: '1d', label: '1 day' },
    { value: '1w', label: '1 week' },
    { value: '30d', label: '30 days' },
];

export const labelOf = (options: { value: string; label: string }[], value: string): string => options.find((option) => option.value === value)?.label ?? value;

export const plural = (count: number, noun: string, many = `${noun}s`): string => `${count} ${count === 1 ? noun : many}`;

/** The sentence a repository shows under its own threshold, built from the defaults. */
export const describeThreshold = (values: Pick<SentryPolicyValues, 'minimumLevel' | 'eventCount' | 'window'>): string =>
    `${labelOf(LEVEL_OPTIONS, values.minimumLevel).toLowerCase()} and above, ${plural(values.eventCount, 'event')} in ${labelOf(WINDOW_OPTIONS, values.window)}`;

/** A whole number of at least 1. It saves on blur or Enter; anything else puts the old number back. */
export function CountInput({
    value,
    label,
    disabled = false,
    title,
    onCommit,
}: {
    value: number;
    label: string;
    disabled?: boolean;
    title?: string;
    onCommit: (next: number) => void;
}) {
    const [text, setText] = useState(String(value));

    useEffect(() => setText(String(value)), [value]);

    const commit = () => {
        const next = Number(text);

        if (!Number.isInteger(next) || next < 1) {
            setText(String(value));

            return;
        }

        if (next !== value) {
            onCommit(next);
        }
    };

    return (
        <TextInput
            type="number"
            min={1}
            step={1}
            aria-label={label}
            title={title}
            disabled={disabled}
            value={text}
            onChange={(event) => setText(event.target.value)}
            onBlur={commit}
            onKeyDown={(event) => {
                if (event.key === 'Enter') {
                    event.currentTarget.blur();
                }
            }}
            className="w-[72px]"
        />
    );
}
