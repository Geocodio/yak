import type { AutomationRow, AutomationRunMark, AutomationsPageProps, BuiltInAutomationRow } from '@/types/automations';
import { RUN_KINDS } from './automationText.ts';
import { yakFor, type YakKind } from './herd.ts';
import { runText, whenText, type Viewer } from './schedule.ts';

export type RowStatus = 'failing' | 'running' | 'on' | 'paused' | 'off' | 'draft';

/** One line of the list. A custom automation, a built-in one and a built-in job without an automation of its own all come out as this. */
export type ListRow = {
    key: string;
    /** Null for a built-in job that has no page of its own yet, and for the name of somebody's private automation. */
    id: string | null;
    name: string;
    isBuiltIn: boolean;
    isPrivate: boolean;
    isNameOnly: boolean;
    /** Made by the viewer, as opposed to somebody else on the team or Yak itself. */
    isMine: boolean;
    /** Who does the work. It sleeps while the automation is paused or off. */
    yak: YakKind;
    status: RowStatus;
    statusLabel: string;
    /** How it starts, in words, and where it works. */
    when: string;
    where: string | null;
    last: { label: string; at: string; headline: string | null } | null;
    /** `Tomorrow 08:30`, or what starts it when there is no time. Null while it is off. */
    next: string | null;
    runs: AutomationRunMark[];
};

const ORDER: RowStatus[] = ['failing', 'running', 'on', 'paused', 'off', 'draft'];

export const STATUS_LABELS: Record<RowStatus, string> = {
    failing: 'Last run failed',
    running: 'Running now',
    on: 'On',
    paused: 'Paused',
    off: 'Off',
    draft: 'Not on yet',
};

/** The state of a row from what the server says, never from colour alone. */
export function rowStatus(row: { isActive: boolean; isDraft: boolean; pausedReason: string | null; runs: AutomationRunMark[] }): RowStatus {
    if (row.isDraft) {
        return 'draft';
    }
    if (!row.isActive) {
        return row.pausedReason !== null ? 'paused' : 'off';
    }
    const latest = row.runs[0]?.state;

    return latest === 'failed' ? 'failing' : latest === 'running' || latest === 'waiting' ? 'running' : 'on';
}

/** `app`, `app and api`, `3 repositories`, or null when it is not tied to one. */
export function whereText(repositories: string[], mode: AutomationRow['repositoryMode']): string | null {
    if (mode === 'all') {
        return 'every repository';
    }
    const names = repositories.map((slug) => slug.split('/').at(-1) ?? slug);

    return names.length === 0 ? null : names.length === 1 ? names[0] : names.length === 2 ? `${names[0]} and ${names[1]}` : `${names.length} repositories`;
}

function lastOf(runs: AutomationRunMark[]): ListRow['last'] {
    const run = runs[0];

    return run === undefined ? null : { label: RUN_KINDS[run.state].label, at: run.at, headline: run.headline };
}

function nextOf(row: AutomationRow, status: RowStatus, viewer: Viewer, now: number): string | null {
    if (status === 'off' || status === 'paused' || status === 'draft') {
        return null;
    }
    if (row.nextRunAt !== null) {
        return runText(new Date(row.nextRunAt), viewer, now);
    }

    return startedByText(row.trigger);
}

/** What starts a job that has no time of its own, null for one that runs on a schedule. */
function startedByText(trigger: AutomationRow['trigger']): string | null {
    return trigger === 'call' ? 'When called' : trigger === 'event' || trigger === 'check' ? 'When it happens' : null;
}

function fromAutomation(row: AutomationsPageProps['automations'][number], viewer: Viewer, now: number): ListRow {
    if (row.isNameOnly) {
        return { key: row.id, id: null, name: row.name, isBuiltIn: false, isPrivate: true, isNameOnly: true, isMine: false, yak: row.isActive ? yakFor({ name: row.name, builtIn: null }) : 'sleep', status: row.isActive ? 'on' : 'off', statusLabel: row.isActive ? 'On' : 'Off', when: `Private to ${row.createdBy ?? 'somebody else'}`, where: null, last: null, next: null, runs: [] };
    }
    const status = rowStatus(row);

    return {
        key: row.id,
        id: row.id,
        name: row.name === '' ? 'Untitled automation' : row.name,
        isBuiltIn: row.builtIn !== null,
        isPrivate: row.isPrivate,
        isNameOnly: false,
        isMine: row.isMine,
        yak: status === 'paused' || status === 'off' ? 'sleep' : yakFor(row),
        status,
        statusLabel: STATUS_LABELS[status],
        when: whenText(row, viewer, now),
        where: whereText(row.repositories, row.repositoryMode),
        last: lastOf(row.runs),
        next: nextOf(row, status, viewer, now),
        runs: row.runs,
    };
}

function fromLegacy(row: BuiltInAutomationRow): ListRow {
    const status: RowStatus = row.isActive ? (row.runs[0]?.state === 'failed' ? 'failing' : 'on') : 'off';

    return { key: `built-in-${row.id}`, id: null, name: row.name, isBuiltIn: true, isPrivate: false, isNameOnly: false, isMine: false, yak: row.isActive ? yakFor({ name: row.name, builtIn: row.id }) : 'sleep', status, statusLabel: STATUS_LABELS[status], when: row.triggerText, where: null, last: lastOf(row.runs), next: row.isActive ? startedByText(row.trigger) : null, runs: row.runs };
}

/** Every automation and built-in job as rows, the ones that need a look first and the quiet ones after, each group by name. */
export function listRows(props: Pick<AutomationsPageProps, 'automations' | 'builtIns'> & { builtInRows?: AutomationsPageProps['builtInRows'] }, viewer: Viewer, now: number = Date.now()): ListRow[] {
    return [...props.automations, ...(props.builtInRows ?? [])].map((row) => fromAutomation(row, viewer, now)).concat(props.builtIns.map(fromLegacy))
        .sort((a, b) => ORDER.indexOf(a.status) - ORDER.indexOf(b.status) || a.name.localeCompare(b.name));
}
