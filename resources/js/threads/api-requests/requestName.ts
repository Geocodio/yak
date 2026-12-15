import type { ApiDraft } from './draft.ts';

const longestValue = 30;
const longestName = 80;

/** The name of a request a person makes: its path and what is set, such as `/v2/geocode, min_accuracy 0.5`. */
export function requestName(draft: ApiDraft): string {
    const parts = draft.parameters.filter((row) => row.isOn && row.name !== '' && row.value.length <= longestValue).map((row) => (row.value === '' ? row.name : `${row.name} ${row.value}`));

    if (draft.keyLabel === null) {
        parts.push('no key');
    }

    const name = [draft.path, ...parts].join(', ');

    return name.length > longestName ? `${name.slice(0, longestName - 1)}…` : name;
}
