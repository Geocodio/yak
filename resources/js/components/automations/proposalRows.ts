import type { AutomationProposal, AutomationSchedule } from '@/types/automations';
import { whenText } from './schedule.ts';

/** One line of a proposal card: what Yak proposes, why, and whether it asks for more than the plain defaults. */
export type ProposalItem = { text: string; reason: string | null; tag: string | null; isAsk: boolean; preview: string | null };
export type ProposalRow = { key: string; label: string; items: ProposalItem[] };

type CardFields = {
    what: string;
    triggerText: string | null;
    schedule: AutomationSchedule | null;
    timezone: string | null;
    tellsOthers: string[];
    repositories: string[];
    proposal: AutomationProposal | null;
    currentRules: AutomationProposal | null;
};

const LEVELS: Record<string, { tag: string; isAsk: boolean }> = {
    always: { tag: 'Always', isAsk: false },
    inside_yak: { tag: 'Inside Yak', isAsk: false },
    team_tools: { tag: 'Team tools', isAsk: true },
    outside: { tag: 'Outside Yak', isAsk: true },
};

const MODE_WORDS = { by_itself: 'by itself', draft: 'drafts it for you to start', never: 'never' } as const;

const GUARDRAIL_WORDS: Record<string, (value: number | string) => string> = {
    runs_per_day: (value) => `Runs at most ${value} ${value === 1 ? 'time' : 'times'} a day`,
    threads_per_run: (value) => `Starts at most ${value} ${value === 1 ? 'thread' : 'threads'} a run`,
    open_at_once: (value) => `Keeps at most ${value} of its threads open at once`,
    merge_rate_closed: (value) => `Pauses when ${value} of its last pull requests were closed unmerged`,
    merge_rate_window: (value) => `Looks at its last ${value} pull requests for that`,
    same_work_days: (value) => `Does not repeat the same work for ${value} days`,
    failure_pause: (value) => `Pauses after ${value} failed runs in a row`,
    attention_days: (value) => `Pauses when nobody looks at its work for ${value} days`,
    event_batch: (value) => (value === 'each' ? 'Runs once for each event' : value === 'hour' ? 'Collects events into one run an hour' : 'Collects events into one run a day'),
    start_mode: (value) => (value === 'by_itself' ? 'Starts threads by itself' : value === 'never' ? 'Never starts threads' : 'Drafts threads for you to start'),
};

/** `ci_timing` is `CI timing`: a name that a run chose, said as words. */
export function humanize(name: string): string {
    const words = name.replaceAll(/[_.-]+/g, ' ').trim();

    return words === '' ? name : words.charAt(0).toUpperCase() + words.slice(1);
}

const item = (text: string, reason: string | null = null, extra: Partial<ProposalItem> = {}): ProposalItem => ({ text, reason, tag: null, isAsk: false, preview: null, ...extra });

function reposText(proposal: AutomationProposal['repos'], fallback: string[]): string | null {
    if (proposal === undefined) {
        return fallback.length === 0 ? null : fallback.join(', ');
    }

    return proposal.value.mode === 'all' ? 'Every repository' : proposal.value.slugs.join(', ');
}

/** The rows of the card, in the order a person reads them. A row appears only when it has something to say. */
export function proposalRows(card: CardFields): ProposalRow[] {
    const proposal = card.proposal ?? card.currentRules ?? {};
    const rows: ProposalRow[] = [];

    rows.push({ key: 'when', label: 'When', items: [item(whenText({ triggerText: card.triggerText, schedule: card.schedule, timezone: card.timezone }), proposal.schedule?.reason ?? proposal.trigger?.reason ?? null)] });

    const repos = reposText(proposal.repos, card.repositories);
    if (repos !== null) {
        rows.push({ key: 'in', label: 'In', items: [item(repos, proposal.repos?.reason ?? null)] });
    }

    rows.push({ key: 'does', label: 'Does', items: [item(card.what)] });

    if ((proposal.steps?.value.length ?? 0) > 0) {
        rows.push({ key: 'steps', label: 'Steps', items: (proposal.steps?.value ?? []).map((step) => item(humanize(step.step), step.reason)) });
    }

    if ((proposal.outcomes?.value.length ?? 0) > 0) {
        rows.push({
            key: 'outcomes',
            label: 'It may',
            items: (proposal.outcomes?.value ?? []).map((outcome) => {
                const level = outcome.level === null ? { tag: null, isAsk: false } : LEVELS[outcome.level] ?? { tag: humanize(outcome.level), isAsk: true };

                return item(`${humanize(outcome.kind)}: ${MODE_WORDS[outcome.mode]}`, outcome.reason, { tag: level.tag, isAsk: level.isAsk });
            }),
        });
    }

    if (proposal.guardrails !== undefined) {
        const lines = Object.entries(proposal.guardrails.value).flatMap(([key, value]) => (GUARDRAIL_WORDS[key] === undefined ? [] : [GUARDRAIL_WORDS[key](value)]));

        rows.push({ key: 'limits', label: 'Limits', items: lines.map((line, index) => item(line, index === 0 ? proposal.guardrails?.reason ?? null : null)) });
    }

    if (proposal.memory !== undefined && proposal.memory.value.trim() !== '') {
        const text = proposal.memory.value.trim();

        rows.push({ key: 'memory', label: 'Memory', items: [item(`Starts with ${text.length.toLocaleString('en-US')} characters of notes`, proposal.memory.reason, { preview: text.split('\n').slice(0, 6).join('\n') })] });
    }

    if (card.tellsOthers.length > 0 || proposal.tell?.reason) {
        rows.push({ key: 'tell', label: 'Tell', items: [item(card.tellsOthers.length > 0 ? `You and ${card.tellsOthers.join(', ')}` : 'You', proposal.tell?.reason ?? null)] });
    }

    return rows;
}

/** The tools that the run asked for, with its reason. They are only asked for: a person ticks each. */
export function wantedWrites(proposal: AutomationProposal | null, tools: { name: string; label: string; connection: string }[]): { name: string; label: string; connection: string; reason: string | null }[] {
    return (proposal?.write_tools_wanted?.value ?? []).map((wanted) => {
        const known = tools.find((tool) => tool.name === wanted.name);

        return { name: wanted.name, label: known?.label ?? humanize(wanted.name.split('.').at(-1) ?? wanted.name), connection: known?.connection ?? humanize(wanted.name.split('.')[0] ?? ''), reason: wanted.reason };
    });
}

/** Where the evidence line points, shortened to what a person recognises. */
export function evidenceRef(ref: string): string {
    return ref.replace(/^https?:\/\/(www\.)?/, '');
}
