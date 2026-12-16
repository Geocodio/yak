import { Select } from '@geocodio/console-ui';
import type { ApiTestKeyItem } from '@/types/api-requests';

type Props = {
    keys: ApiTestKeyItem[] | null;
    keyLabel: string | null;
    onChange: (label: string | null) => void;
    /** Why the last send had no key: shown on the key row. */
    failure: string | null;
    /** Offered only where the key is not the likely cause of an answer: never next to a 401 or a 403. */
    canMakeNewKeys: boolean;
    onMakeNewKeys: () => void;
};

export function KeyChoice({ keys, keyLabel, onChange, failure, canMakeNewKeys, onMakeNewKeys }: Props) {
    const labels = keys?.map((key) => key.label) ?? [];
    // A label that the settings no longer name stays in the menu, so that the person sees what the request has.
    const shown = keyLabel !== null && !labels.includes(keyLabel) ? [...labels, keyLabel] : labels;

    return (
        <div className="flex flex-col gap-1.5 border-b border-hair p-3">
            <div className="flex flex-wrap items-center gap-2">
                <label className="flex items-center gap-2 text-[12.5px] text-muted">
                    API key
                    <Select
                        aria-label="API key"
                        className="h-7"
                        options={[...shown.map((label) => ({ value: label, label })), { value: '', label: 'No key' }]}
                        value={keyLabel ?? ''}
                        onChange={(next) => next !== null && onChange(next === '' ? null : next)}
                    />
                </label>
                {canMakeNewKeys && labels.length > 0 && (
                    <button type="button" onClick={onMakeNewKeys} className="cursor-pointer text-[12.5px] text-accent-text hover:underline">
                        Make new keys
                    </button>
                )}
            </div>
            {failure !== null && (
                <p className="text-[12px] text-fail" data-testid="api-key-failure">
                    {failure}
                </p>
            )}
            <p className="text-[12px] text-muted">{keyLabel === null ? 'Sent without a key' : "Made in this thread's sandbox, added when sent"}</p>
        </div>
    );
}
