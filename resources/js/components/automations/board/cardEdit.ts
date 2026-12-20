import type { AutomationSchedule } from '@/types/automations';
import type { BoardCard, BoardGuardrails, GuardrailValue, OutcomeMode, RepositoryLimits, RepositoryMode, StartMode } from '@/types/automationBoard';

/** Editing the card from the board: what changed, what is sent, and how two versions differ. Pure, so it is tested without a browser. */

export type CardDraft = {
    prompt?: string;
    trigger?: 'time' | 'event';
    schedule?: AutomationSchedule;
    timezone?: string | null;
    eventTrigger?: { kinds: string[]; batch: string; filters: Record<string, unknown> };
    repositoryMode?: RepositoryMode;
    repositories?: string[];
    repositoryNotes?: Record<string, string>;
    startMode?: StartMode;
    outcomes?: Record<string, OutcomeMode>;
    steps?: { step: string; settings: Record<string, unknown> }[];
    tellUserIds?: number[];
    allowedWrites?: string[];
    dailyLimit?: number;
    /** The overrides of the team defaults that the card should keep. A key that is missing follows the team. */
    guardrails?: Record<string, GuardrailValue>;
    /** The limits each repository has of its own. Saved inside the guardrails, so the two always travel together. */
    repositoryLimits?: Record<string, RepositoryLimits>;
};

const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b);

/** The part of the draft that differs from the card as it is saved. */
export function changesOf(card: BoardCard, guardrails: BoardGuardrails, draft: CardDraft): CardDraft {
    const current: CardDraft = {
        prompt: card.prompt,
        trigger: card.trigger === 'event' ? 'event' : 'time',
        schedule: card.schedule ?? undefined,
        timezone: card.timezone,
        eventTrigger: card.eventTrigger ?? undefined,
        repositoryMode: card.repositoryMode,
        repositories: card.repositories,
        repositoryNotes: card.repositoryNotes,
        startMode: card.startMode,
        outcomes: card.outcomes,
        steps: card.steps,
        tellUserIds: card.tell.map((person) => person.id),
        allowedWrites: card.allowedWrites,
        dailyLimit: card.dailyLimit,
        guardrails: guardrails.overrides,
        repositoryLimits: { ...guardrails.repositoryLimits },
    };
    const changed: Record<string, unknown> = {};

    for (const [key, value] of Object.entries(draft)) {
        if (value !== undefined && !same(value, current[key as keyof CardDraft])) {
            changed[key] = value;
        }
    }

    // The server replaces all guardrails at once: a change to either part sends both.
    if ('guardrails' in changed || 'repositoryLimits' in changed) {
        changed.guardrails = draft.guardrails ?? guardrails.overrides;
        changed.repositoryLimits = draft.repositoryLimits ?? { ...guardrails.repositoryLimits };
    }

    return changed as CardDraft;
}

/**
 * The body of the save. The old fields of the card are camelCase, as the form request has always taken them. The fields that came with
 * memory and hand-off are also sent under their snake_case names, so the request takes whichever it validates.
 */
export function payloadOf(changes: CardDraft): Record<string, unknown> {
    const body: Record<string, unknown> = { ...changes };
    const renamed: Record<string, string> = { eventTrigger: 'event_trigger', repositoryMode: 'repository_mode', repositoryNotes: 'repository_notes', startMode: 'start_mode' };

    if (changes.repositoryLimits !== undefined) {
        const limits = Object.fromEntries(Object.entries(changes.repositoryLimits).filter(([, own]) => Object.keys(own).length > 0));
        body.guardrails = { ...changes.guardrails, ...(Object.keys(limits).length > 0 ? { repositories: limits } : {}) };
        delete body.repositoryLimits;
    }

    for (const [camel, snake] of Object.entries(renamed)) {
        if (camel in changes) {
            body[snake] = changes[camel as keyof CardDraft];
        }
    }

    return body;
}

export type GuardrailRow = {
    keys: string[];
    label: string;
    help: string;
    unit?: string;
    kind: 'number' | 'batch' | 'pair';
};

export const GUARDRAIL_ROWS: Record<string, GuardrailRow> = {
    open_at_once: { keys: ['open_at_once'], label: 'Open at once', help: 'Threads it may have open at the same time. It starts no more until one closes.', kind: 'number' },
    same_work_days: { keys: ['same_work_days'], label: 'Same work again after', unit: 'days', help: 'Days before it may try the same fix again. A merged fix frees it at once.', kind: 'number' },
    merge_rate: { keys: ['merge_rate_closed', 'merge_rate_window'], label: 'Pause when unmerged', help: 'Pauses when this many of its last pull requests were closed without merging, so it stops making work nobody wants.', kind: 'pair' },
    failure_pause: { keys: ['failure_pause'], label: 'Pause after failures', unit: 'in a row', help: 'Pauses after this many failed runs in a row. Turning it back on starts the count again.', kind: 'number' },
    attention_days: { keys: ['attention_days'], label: 'Pause when unseen', unit: 'days', help: 'Pauses when nobody opened its threads or pull requests for this many days.', kind: 'number' },
    event_batch: { keys: ['event_batch'], label: 'Event runs', help: 'One run per event, or collect the events into one run an hour or a day.', kind: 'batch' },
};

/** The value a row has: the draft's override, else what the automation has now. */
export function guardrailValue(guardrails: BoardGuardrails, overrides: Record<string, GuardrailValue>, key: string): GuardrailValue {
    return overrides[key] ?? guardrails.values[key] ?? guardrails.defaults[key];
}

/** Whether a row differs from the team default, for its "Customized" mark. */
export function isRowCustomized(guardrails: BoardGuardrails, overrides: Record<string, GuardrailValue>, row: GuardrailRow): boolean {
    return row.keys.some((key) => guardrailValue(guardrails, overrides, key) !== guardrails.defaults[key]);
}

/** The overrides after one value is set. A value equal to the team default is no override, so the card follows the team again. */
export function withGuardrail(guardrails: BoardGuardrails, overrides: Record<string, GuardrailValue>, key: string, value: GuardrailValue): Record<string, GuardrailValue> {
    const next = { ...overrides };

    if (value === guardrails.defaults[key]) {
        delete next[key];
    } else {
        next[key] = value;
    }

    return next;
}

/** The limits per repository after one value is set; an empty value follows the automation again. */
export function withRepositoryLimit(limits: Record<string, RepositoryLimits>, repository: string, key: keyof RepositoryLimits, value: number | null): Record<string, RepositoryLimits> {
    const own: RepositoryLimits = { ...limits[repository] };

    if (value === null) {
        delete own[key];
    } else {
        own[key] = value;
    }

    const next = { ...limits, [repository]: own };

    if (Object.keys(own).length === 0) {
        delete next[repository];
    }

    return next;
}

/** The overrides after the keys of a row go back to the team default. */
export function resetRows(overrides: Record<string, GuardrailValue>, rows: GuardrailRow[]): Record<string, GuardrailValue> {
    const next = { ...overrides };

    for (const row of rows) {
        for (const key of row.keys) {
            delete next[key];
        }
    }

    return next;
}

/** A number held between 1 and its ceiling; null when the text is not a number. */
export function clampLimit(text: string, ceiling: number | undefined): number | null {
    const value = Math.trunc(Number(text));

    return text.trim() === '' || !Number.isFinite(value) ? null : Math.max(1, Math.min(value, ceiling ?? Number.MAX_SAFE_INTEGER));
}

export const CARD_LABELS: Record<string, string> = {
    name: 'Name',
    prompt: 'Prompt',
    trigger: 'Starts on',
    schedule: 'Schedule',
    timezone: 'Time zone',
    check: 'Check',
    eventTrigger: 'Events',
    repository: 'Repository',
    repositoryMode: 'Repositories',
    repositories: 'Repositories',
    repositoryNotes: 'Notes per repository',
    startMode: 'Starting threads',
    outcomes: 'What it may do',
    steps: 'Checks in code',
    tellUserIds: 'Who is told',
    allowedWrites: 'May change',
    dailyLimit: 'Runs per day',
    guardrails: 'Limits',
    repositoryLimits: 'Limits per repository',
    model: 'Model',
    effort: 'Effort',
    isPrivate: 'Only me',
    claudeAccountId: 'Account',
};

const camel = (key: string): string => key.replace(/_([a-z])/g, (_, letter: string) => letter.toUpperCase());

/** A value of the card as a short phrase for the list of changes. */
export function cardValueText(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return 'none';
    }

    if (typeof value === 'boolean') {
        return value ? 'yes' : 'no';
    }

    if (Array.isArray(value)) {
        return value.length === 0 ? 'none' : value.map((item) => (typeof item === 'object' && item !== null ? ((item as { step?: string; name?: string }).step ?? (item as { name?: string }).name ?? JSON.stringify(item)) : String(item))).join(', ');
    }

    if (typeof value === 'object') {
        const entries = Object.entries(value as Record<string, unknown>);

        return entries.length === 0 ? 'none' : entries.map(([key, item]) => `${key}: ${typeof item === 'object' ? JSON.stringify(item) : String(item)}`).join(', ');
    }

    return String(value);
}

export type CardChange = { key: string; label: string; before: string; after: string; isText: boolean };

/** The settings that differ between two versions of a card. The prompt comes first and is marked as text, so it is shown as a line diff. */
export function cardDiff(before: Record<string, unknown> | null, after: Record<string, unknown>): CardChange[] {
    const from = Object.fromEntries(Object.entries(before ?? {}).map(([key, value]) => [camel(key), value]));
    const to = Object.fromEntries(Object.entries(after).map(([key, value]) => [camel(key), value]));
    const keys = [...new Set([...Object.keys(from), ...Object.keys(to)])].filter((key) => key !== 'id' && !same(from[key] ?? null, to[key] ?? null));

    return keys
        .sort((a, b) => (a === 'prompt' ? -1 : b === 'prompt' ? 1 : 0))
        .map((key) => ({ key, label: CARD_LABELS[key] ?? key, before: cardValueText(from[key]), after: cardValueText(to[key]), isText: key === 'prompt' }));
}

/** A suggestion as one line: `Runs per day: 4 to 6`. The values may be a JSON list with one value, or a bare value. */
export function suggestionLine(setting: string, from: unknown, to: unknown): string {
    const one = (value: unknown): string => (Array.isArray(value) && value.length === 1 ? cardValueText(value[0]) : cardValueText(value));
    const key = camel(setting);
    const label = CARD_LABELS[key] ?? (setting.replace(/[._-]+/g, ' ').replace(/^./, (c) => c.toUpperCase()));

    return `${label}: ${one(from)} to ${one(to)}`;
}

/** What to do when the panel is asked to show another box, or none, while it may hold unsaved changes. */
export function boxRequest(hasChanges: boolean, shown: string | null, requested: string | null): 'show' | 'ask' {
    return hasChanges && requested !== shown ? 'ask' : 'show';
}
