import type { AutomationConnection, AutomationRow, AutomationRunMark, AutomationRunState, AutomationsPageProps } from '@/types/automations';
import type { PickerAccount } from '@/types/claudeAccounts';
import { toolWords } from '../../lib/toolWords.ts';
import type { WriteTool } from './writeTools.ts';

export const RUNS_SHOWN = 24;

export type MarkKind = 'quiet' | 'found' | 'failed' | 'skipped' | 'busy';

/** How one run reads in the strip, its tooltip and the legend. Colour is never the only signal: every mark has a name. */
export const RUN_KINDS: Record<AutomationRunState, { kind: MarkKind; label: string }> = {
    quiet: { kind: 'quiet', label: 'Nothing to report' },
    result: { kind: 'found', label: 'Found something' },
    failed: { kind: 'failed', label: 'Failed' },
    skipped: { kind: 'skipped', label: 'Did not run' },
    waiting: { kind: 'busy', label: 'Waiting to start' },
    running: { kind: 'busy', label: 'Running now' },
};

export const LEGEND: { kind: MarkKind; label: string }[] = [
    { kind: 'quiet', label: 'Nothing to report' },
    { kind: 'found', label: 'Found something' },
    { kind: 'failed', label: 'Failed' },
    { kind: 'skipped', label: 'Did not run' },
];

/** The last 24 runs, oldest first, padded on the left so the strip keeps one width. `null` is a slot with no run. */
export function stripSlots(runs: AutomationRunMark[]): (AutomationRunMark | null)[] {
    const shown = runs.slice(0, RUNS_SHOWN).reverse();

    return [...Array<null>(RUNS_SHOWN - shown.length).fill(null), ...shown];
}

/** One sentence for a screen reader that says what the strip shows. */
export function stripSummary(runs: AutomationRunMark[]): string {
    if (runs.length === 0) {
        return 'No runs yet';
    }
    const counts = new Map<string, number>();
    for (const run of runs.slice(0, RUNS_SHOWN)) {
        const label = RUN_KINDS[run.state].label;
        counts.set(label, (counts.get(label) ?? 0) + 1);
    }

    return `Last ${Math.min(runs.length, RUNS_SHOWN)} runs: ${[...counts].map(([label, count]) => `${count} ${label.toLowerCase()}`).join(', ')}`;
}

/** `Read Analytics` style lines for what the automation may do without asking, and what it asks first. */
export function mayLines(row: AutomationRow, connections: AutomationConnection[]): { allowed: string[]; asksFirst: string[] } {
    const allowed: string[] = [];
    const asksFirst: string[] = [];

    if (row.check?.connectionName) {
        allowed.push(`Read ${row.check.connectionName}`);
    } else if (connections.length > 0) {
        allowed.push('Read your connections');
    }
    if (row.repository !== null) {
        allowed.push('Open pull requests');
    }
    if (row.tell.length > 0) {
        allowed.push(`Message ${row.tell.map((person) => person.name).join(', ')}`);
    }
    for (const connection of connections) {
        const writes = connection.tools.filter((tool) => !tool.isRead);
        const allowedHere = writes.filter((tool) => row.allowedWrites.includes(`${connection.slug}.${tool.name}`));

        for (const tool of allowedHere) {
            allowed.push(`${toolWords(tool.name)} in ${connection.name}`);
        }
        if (writes.length > allowedHere.length) {
            asksFirst.push(`Change things in ${connection.name}`);
        }
    }

    return { allowed, asksFirst };
}

/** The account, model and effort a new automation of this person gets, as long as they pick none. */
export function runsOnDefaults(picker: AutomationsPageProps['picker'], teamAccountIds: AutomationsPageProps['teamAccountIds'], picked: { isPrivate: boolean; repository: string; accountId: string; model: string | null; effort: string | null }): { defaultAccount?: PickerAccount; defaultLabel: string; model: string | null; effort: string | null } {
    // The defaults of a person count only for what runs as that person.
    const defaults = picked.isPrivate ? picker.defaultsByRepo[picked.repository] : undefined;
    const defaultAccount = picked.isPrivate
        ? (picker.accounts.find((account) => account.id === defaults?.accountId) ?? picker.accounts.find((account) => account.isDefault && !account.isSystem) ?? picker.accounts.find((account) => account.isDefault))
        : teamAccount(picker, teamAccountIds, picked.repository);
    const chosen = picker.accounts.find((account) => String(account.id) === picked.accountId);

    return {
        defaultAccount,
        defaultLabel: defaultAccount ? `${defaultAccount.name} (default)` : 'Default account',
        model: picked.model ?? chosen?.defaultModel ?? defaults?.model ?? defaultAccount?.defaultModel ?? null,
        effort: picked.effort ?? chosen?.defaultEffort ?? defaults?.effort ?? defaultAccount?.defaultEffort ?? null,
    };
}

/** The shared account that an automation for the team gets without a choice. */
export function teamAccount(picker: AutomationsPageProps['picker'], teamAccountIds: AutomationsPageProps['teamAccountIds'], repository: string | null): PickerAccount | undefined {
    return picker.accounts.find((account) => account.id === teamAccountIds[repository ?? '']);
}

/** An automation for the team runs only on a shared account. */
export function accountsFor(picker: AutomationsPageProps['picker'], isPrivate: boolean): PickerAccount[] {
    return isPrivate ? picker.accounts : picker.accounts.filter((account) => account.isSystem);
}

/** The line next to "Only me" and "Team". */
export function whoLine(isPrivate: boolean, canBeTeam: boolean, canBePrivate: boolean): string {
    if (isPrivate) {
        return canBeTeam ? 'Only you see it and the threads it opens.' : 'Team needs a shared account, and Yak has none yet. An admin can add one.';
    }

    return canBePrivate ? 'Everyone sees it and the threads it opens.' : 'Everyone sees it. Only the person who set it up can keep it to themselves.';
}

/** What another choice does to an automation that is already set up, null while the choice is the saved one. */
export function whoChange(row: Pick<AutomationRow, 'isDraft' | 'isPrivate' | 'runsOn'>, isPrivate: boolean, shared: Pick<PickerAccount, 'id' | 'name'> | undefined): { lead: string; text: string } | null {
    if (row.isDraft || row.isPrivate === isPrivate) {
        return null;
    }
    if (isPrivate) {
        return { lead: 'As soon as you save:', text: 'your teammates stop seeing it. An admin still sees its name and can turn it off. The threads it already opened stay open to the team.' };
    }
    const { account } = row.runsOn;
    const isMoving = shared !== undefined && account !== null && account.isSystem === false;

    return isMoving
        ? { lead: 'From the next run:', text: `it runs on ${shared.name}, the shared account, in place of ${account.name}. Threads it already opened stay private.` }
        : { lead: 'As soon as you save:', text: 'everyone sees it. Threads it already opened stay private.' };
}

/** Who an automation is for, in the open row. */
export function forLine(isPrivate: boolean): string {
    return isPrivate ? 'For you only: nobody else sees it or the threads it opens.' : 'For the team: everyone sees it and the threads it opens.';
}

export function limitLine(dailyLimit: number): string {
    return `It runs at most ${dailyLimit} ${dailyLimit === 1 ? 'time' : 'times'} a day.`;
}

/** The reason is stored as a sentence for the person. */
export function pausedLine(reason: string | null): string | null {
    return reason === null || reason === '' ? null : reason;
}

/** Whether a draft still needs words before it can be turned on. */
export function isDraftIncomplete(row: AutomationRow): boolean {
    return row.name.trim() === '' || row.prompt.trim() === '' || (row.trigger === 'check' && row.check === null);
}

/** The tools that change something, as `slug.tool`, for the allow list. */
export function writeToolsOf(connections: AutomationConnection[]): WriteTool[] {
    return connections.flatMap((connection) => connection.tools.filter((tool) => !tool.isRead).map((tool) => ({ name: `${connection.slug}.${tool.name}`, label: toolWords(tool.name), connection: connection.name })));
}

/** In how many repositories a built-in job works, for its chip. */
export function worksIn(repositories: { isExcluded: boolean }[]): { label: string; tag: string | null } {
    const total = repositories.length;
    const included = repositories.filter((repository) => !repository.isExcluded).length;
    const noun = total === 1 ? 'repository' : 'repositories';

    if (total === 0) {
        return { label: 'No repositories yet', tag: null };
    }

    return included === total ? { label: 'All', tag: `${total} ${noun}` } : { label: included === 0 ? 'None' : String(included), tag: `of ${total} ${noun}` };
}
