import { EVENT_LABELS } from './boardModel.ts';

export type EventService = 'github' | 'sentry' | 'linear' | 'yak';

export type EventGroup = {
    service: EventService;
    name: string;
    sections: { name: string | null; events: { kind: string; label: string }[] }[];
};

/** The events by the service they come from, so "issue" in GitHub and in Linear never read as the same thing. */
export const EVENT_GROUPS: EventGroup[] = [
    {
        service: 'github',
        name: 'GitHub',
        sections: [
            {
                name: 'Pull requests',
                events: [
                    { kind: 'pull_request.opened', label: 'Opened' },
                    { kind: 'pull_request.merged', label: 'Merged' },
                    { kind: 'pull_request.closed_unmerged', label: 'Closed without merging' },
                    { kind: 'pull_request.changes_requested', label: 'Changes requested' },
                    { kind: 'pull_request.review_submitted', label: 'Review submitted' },
                ],
            },
            {
                name: 'Issues and releases',
                events: [
                    { kind: 'issue.opened', label: 'Issue opened' },
                    { kind: 'issue.labeled', label: 'Issue labelled' },
                    { kind: 'release.published', label: 'Release published' },
                ],
            },
            {
                name: 'Default branch and CI',
                events: [
                    { kind: 'push.default_branch', label: 'Someone pushes to it' },
                    { kind: 'ci.failed_default_branch', label: 'CI fails on it' },
                    { kind: 'ci.recovered_default_branch', label: 'CI recovers on it' },
                ],
            },
        ],
    },
    {
        service: 'sentry',
        name: 'Sentry',
        sections: [{ name: null, events: [
            { kind: 'sentry.alert', label: 'An alert fires' },
            { kind: 'sentry.resolved', label: 'An issue is resolved' },
            { kind: 'sentry.regressed', label: 'An issue comes back' },
        ] }],
    },
    {
        service: 'linear',
        name: 'Linear',
        sections: [{ name: null, events: [
            { kind: 'linear.issue_created', label: 'An issue is created' },
            { kind: 'linear.issue_state_changed', label: 'An issue changes state' },
        ] }],
    },
    {
        service: 'yak',
        name: 'Yak',
        sections: [{ name: null, events: [
            { kind: 'thread.opened', label: 'A thread opens' },
            { kind: 'thread.closed', label: 'A thread closes' },
            { kind: 'thread.failed', label: 'A thread fails' },
            { kind: 'preview.failed', label: 'A preview fails' },
            { kind: 'automation.result', label: 'Another automation has a result' },
        ] }],
    },
];

/** The full name of an event, for a chip that stands outside its group. */
export function eventName(kind: string): string {
    const text = EVENT_LABELS[kind] ?? kind;

    return text.charAt(0).toUpperCase() + text.slice(1);
}

export function serviceOf(kind: string): EventService {
    return EVENT_GROUPS.find((group) => group.sections.some((section) => section.events.some((event) => event.kind === kind)))?.service ?? 'yak';
}

/** The groups with only the events whose name, section or service matches every word of the query. */
export function searchEvents(query: string): EventGroup[] {
    const words = query.toLowerCase().split(/\s+/).filter(Boolean);

    if (words.length === 0) {
        return EVENT_GROUPS;
    }

    return EVENT_GROUPS.map((group) => ({
        ...group,
        sections: group.sections
            .map((section) => ({
                ...section,
                events: section.events.filter((event) => {
                    const haystack = `${group.name} ${section.name ?? ''} ${event.label} ${EVENT_LABELS[event.kind] ?? ''}`.toLowerCase();

                    return words.every((word) => haystack.includes(word));
                }),
            }))
            .filter((section) => section.events.length > 0),
    })).filter((group) => group.sections.length > 0);
}

export type FilterField = 'labels' | 'paths' | 'authors' | 'jobs';

const PULL_REQUESTS = ['pull_request.opened', 'pull_request.merged', 'pull_request.closed_unmerged', 'pull_request.changes_requested', 'pull_request.review_submitted'];

/** What each event says about itself, which is what the server can narrow it by. */
const FIELDS_OF_EVENT: Record<FilterField, string[]> = {
    labels: [...PULL_REQUESTS, 'issue.opened', 'issue.labeled', 'linear.issue_created', 'linear.issue_state_changed'],
    paths: [...PULL_REQUESTS, 'push.default_branch'],
    authors: [...PULL_REQUESTS, 'push.default_branch', 'ci.failed_default_branch', 'issue.opened', 'issue.labeled', 'release.published', 'linear.issue_created', 'linear.issue_state_changed'],
    jobs: ['ci.failed_default_branch', 'ci.recovered_default_branch'],
};

export const FILTER_LABELS: Record<FilterField, { label: string; placeholder: string }> = {
    labels: { label: 'Labels', placeholder: 'bug, security' },
    paths: { label: 'Files', placeholder: 'src/**, *.sql' },
    authors: { label: 'Author', placeholder: 'a GitHub login or Linear name' },
    jobs: { label: 'CI job', placeholder: 'tests, lint' },
};

/**
 * The filters that every picked event can be narrowed by. The server applies the filters to every event, so a filter
 * that one picked event cannot carry would stop that event every time.
 */
export function filterFieldsFor(kinds: string[]): FilterField[] {
    if (kinds.length === 0) {
        return [];
    }

    return (Object.keys(FIELDS_OF_EVENT) as FilterField[]).filter((field) => kinds.every((kind) => FIELDS_OF_EVENT[field].includes(kind)));
}

/** The filters that still fit after the picked events change; one that no longer fits is dropped. */
export function keptFilters(filters: Record<string, unknown>, kinds: string[]): Record<string, string[]> {
    const fields = filterFieldsFor(kinds);
    const kept: Record<string, string[]> = {};

    for (const field of fields) {
        const values = filters[field];

        if (Array.isArray(values) && values.length > 0) {
            kept[field] = values.map(String);
        }
    }

    return kept;
}

export function parseFilterValues(text: string): string[] {
    return text.split(',').map((value) => value.trim()).filter(Boolean);
}
