import type { BoardCard, BoardCounts, BoardDraft, BoardGuardrails, BoardRun, BoardSuggestion, OutcomeMode, StartMode } from '@/types/automationBoard';
import type { EdgeSpec } from './edges.ts';
import { clockText, whenText } from '../schedule.ts';

/** What the board draws for an automation: its boxes, the lines between them, and the words on both. Pure, so it is tested without a browser. */

export type BoxId = string;
export type InspectorKey = 'when' | 'where' | 'reads' | 'gate' | 'prompt' | 'mem' | 'threads' | 'tell' | 'ask' | 'outcomes' | `writes:${string}`;
export type IconName = 'clock' | 'branch' | 'gauge' | 'filter' | 'spark' | 'book' | 'pr' | 'message' | 'help' | 'tag' | 'lock' | 'list';
export type Tone = 'accent' | 'mute' | 'ok' | 'merged' | 'brand' | 'warn' | 'fail';
export type Chip = { label: string; tone: Tone };

export type BoxSpec = {
    id: BoxId;
    column: 'in' | 'mid' | 'out';
    kind: 'input' | 'gate' | 'prompt' | 'memory' | 'output';
    icon: IconName;
    title: string;
    body: string;
    /** A plain line under the body. `null` while the counts it needs are still loading. */
    sub: string | null;
    level?: Chip;
    chips?: Chip[];
    isOff?: boolean;
    inspector: InspectorKey | null;
};

export const EVENT_LABELS: Record<string, string> = {
    'pull_request.merged': 'a pull request is merged',
    'pull_request.closed_unmerged': 'a pull request is closed without merging',
    'pull_request.opened': 'a pull request is opened',
    'pull_request.changes_requested': 'changes are requested on a pull request',
    'pull_request.review_submitted': 'a review is submitted',
    'push.default_branch': 'someone pushes to the default branch',
    'ci.failed_default_branch': 'CI fails on the default branch',
    'ci.recovered_default_branch': 'CI recovers on the default branch',
    'issue.opened': 'an issue is opened',
    'issue.labeled': 'an issue is labelled',
    'release.published': 'a release is published',
    'sentry.alert': 'a Sentry alert fires',
    'sentry.resolved': 'a Sentry issue is resolved',
    'sentry.regressed': 'a Sentry issue comes back',
    'preview.failed': 'a preview fails',
    'thread.opened': 'a thread opens',
    'thread.closed': 'a thread closes',
    'thread.failed': 'a thread fails',
    'automation.result': 'another automation has a result',
    'linear.issue_created': 'a Linear issue is created',
    'linear.issue_state_changed': 'a Linear issue changes state',
};

export const STEP_LABELS: Record<string, string> = {
    ci_timing: 'CI timing per job',
    flaky_tests: 'Flaky tests from CI logs',
    sentry_issues: 'Sentry issues over a threshold',
    review_feedback: 'Review feedback of the last 4 weeks',
    ci_failures: 'CI failures on the default branch',
    connection_check: 'A number from a connection',
    script: 'A script',
};

/** `pull_request.merged` and `ci-timing` as a short phrase for a person. */
export function humanize(key: string): string {
    const text = key.replace(/[._:-]+/g, ' ').trim();

    return text === '' ? key : text.charAt(0).toUpperCase() + text.slice(1);
}

/** What a new script step starts with: the rules of its exit codes, as comments. */
export const SCRIPT_TEMPLATE = '#!/usr/bin/env bash\n# Exit 0 to go on: Claude reads what this prints.\n# Exit 78 to stop: the last line printed says why.\n\n';

export const stepLabel = (step: string): string => STEP_LABELS[step] ?? humanize(step);

export function eventPhrase(kinds: string[]): string {
    const phrases = kinds.map((kind) => EVENT_LABELS[kind] ?? humanize(kind).toLowerCase());

    return phrases.length === 0 ? 'something happens' : phrases.length === 1 ? phrases[0] : `${phrases.slice(0, -1).join(', ')} or ${phrases[phrases.length - 1]}`;
}

const BATCH_WORDS: Record<string, string> = { each: 'each time', hour: 'batched every hour', day: 'batched daily' };

/** A built-in describes its schedule in words with a 24-hour time; the board writes `8:00 AM` there, as it does for a custom schedule. */
function twelveHourTimes(text: string | null, locale?: string): string | null {
    return text === null ? null : text.replace(/\b([01]\d|2[0-3]):([0-5]\d)\b/g, (_, hours: string, minutes: string) => clockText(Number(hours) * 60 + Number(minutes), locale));
}

/** What starts a run, as a short line. A schedule is written in the clock of the viewer by `whenText`. */
export function startsText(card: BoardCard, viewer?: { zone: string; locale?: string }): string {
    switch (card.trigger) {
        case 'call':
            return 'When another tool calls';
        case 'check':
            return card.check === null ? 'When a number matches a rule' : `Every ${card.check.everyMinutes >= 60 && card.check.everyMinutes % 60 === 0 ? `${card.check.everyMinutes / 60} hour${card.check.everyMinutes === 60 ? '' : 's'}` : `${card.check.everyMinutes} minutes`}, checks a number from ${card.check.connectionName ?? 'a connection'}`;
        case 'event':
            return `When ${eventPhrase(card.eventTrigger?.kinds ?? [])}${card.eventTrigger === null ? '' : `, ${BATCH_WORDS[card.eventTrigger.batch] ?? card.eventTrigger.batch}`}`;
        default:
            return whenText({ triggerText: card.schedule === null ? twelveHourTimes(card.builtIn?.when ?? null, viewer?.locale) : null, schedule: card.schedule, timezone: card.timezone }, viewer);
    }
}

/** A list of slugs as the board writes it: `app, api`, with the owner part left out when it is the same for all. */
export function repositoriesText(card: Pick<BoardCard, 'repositoryMode' | 'repositories'>): string {
    if (card.repositoryMode === 'all') {
        return 'All repositories';
    }

    const names = card.repositories.map((slug) => slug.split('/').pop() ?? slug);

    return names.length === 0 ? 'No repository yet' : names.length > 3 ? `${names.slice(0, 3).join(', ')} and ${names.length - 3} more` : names.join(', ');
}

export const startLevel = (mode: StartMode): Chip => ({ label: mode === 'by_itself' ? 'By itself' : mode === 'draft' ? 'Asks first' : 'Off', tone: mode === 'draft' ? 'accent' : 'mute' });

export const outcomeLevel = (mode: OutcomeMode): Chip => ({ label: mode === 'by_itself' ? 'By itself' : mode === 'draft' ? 'Asks first' : 'Off', tone: mode === 'draft' ? 'accent' : 'mute' });

const plural = (n: number, one: string, many = `${one}s`): string => `${n} ${n === 1 ? one : many}`;

/** "Fix threads" or "Research threads": by what the automation may start. */
function threadsBody(card: BoardCard, guardrails: BoardGuardrails): string {
    const per = Number(guardrails.values.threads_per_run ?? 3);

    return card.startMode === 'never' ? 'It starts no threads' : `Up to ${per} a run`;
}

/** The tools that change something, grouped by connection: `github.add_label` is the connection `github`. */
export function writeGroups(allowedWrites: string[]): { slug: string; tools: string[] }[] {
    const groups = new Map<string, string[]>();

    for (const name of allowedWrites) {
        const [slug, ...rest] = name.split('.');
        groups.set(slug, [...(groups.get(slug) ?? []), rest.join('.') || name]);
    }

    return [...groups].map(([slug, tools]) => ({ slug, tools }));
}

export const connectionName = (slug: string): string => (slug.toLowerCase() === 'github' ? 'GitHub' : humanize(slug));

/** The boxes of the board, left to right, with the numbers of `counts` on them. `counts` is undefined while the second request is out. */
export function buildBoxes(card: BoardCard, guardrails: BoardGuardrails, counts: BoardCounts | undefined, viewer?: { zone: string; locale?: string }): BoxSpec[] {
    const hasGate = card.steps.length > 0;
    const writeGroupsOf = writeGroups(card.allowedWrites);
    const outcomeKinds = Object.keys(card.outcomes);
    const boxes: BoxSpec[] = [
        { id: 'when', column: 'in', kind: 'input', icon: 'clock', title: 'When', body: startsText(card, viewer), sub: counts === undefined ? null : counts.runs === 0 ? '' : plural(counts.runs, 'run'), inspector: 'when' as const },
        { id: 'where', column: 'in', kind: 'input', icon: 'branch', title: 'Where', body: repositoriesText(card), sub: card.repositoryMode === 'one' ? 'One run, with its own memory' : 'One run per repository', inspector: 'where' as const },
    ];

    if (hasGate || card.check !== null) {
        boxes.push({ id: 'reads', column: 'in', kind: 'input', icon: 'gauge', title: 'Reads', body: card.steps.length > 0 ? card.steps.map((step) => stepLabel(step.step)).join(', ') : `A number from ${card.check?.connectionName ?? 'a connection'}`, sub: 'Read only', inspector: 'reads' });
    }

    if (hasGate) {
        boxes.push({ id: 'gate', column: 'mid', kind: 'gate', icon: 'filter', title: 'Check first, in code', body: 'Only go on when the check finds something to do', sub: counts === undefined ? null : counts.stopped === 0 ? 'Has not stopped a run yet' : `${counts.wentOn} of ${plural(counts.runs, 'run')} went on. Stopped ${counts.stopped} before they cost anything.`, inspector: 'gate' });
    }

    boxes.push(
        { id: 'prompt', column: 'mid', kind: 'prompt', icon: 'spark', title: 'Does', body: firstLine(card.prompt) || 'Nothing written yet', sub: '', inspector: 'prompt' },
        { id: 'mem', column: 'mid', kind: 'memory', icon: 'book', title: 'Memory', body: '', sub: counts === undefined ? null : memoryChangedText(counts), inspector: 'mem' },
        { id: 'threads', column: 'out', kind: 'output', icon: 'pr', title: 'Fix threads', body: threadsBody(card, guardrails), sub: '', level: startLevel(card.startMode), isOff: card.startMode === 'never', chips: counts === undefined ? undefined : pullRequestChips(counts), inspector: 'threads' },
        { id: 'tell', column: 'out', kind: 'output', icon: 'message', title: card.tell.length === 0 ? 'Tells nobody yet' : `Tells ${card.tell.map((person) => person.name).join(', ')}`, body: 'Everything it does is in its thread and the ledger', sub: '', inspector: 'tell' },
        { id: 'ask', column: 'out', kind: 'output', icon: 'help', title: 'Asks in its thread', body: 'When it needs a decision', sub: '', inspector: 'ask' },
    );

    for (const group of writeGroupsOf) {
        boxes.push({ id: `writes:${group.slug}`, column: 'out', kind: 'output', icon: 'tag', title: connectionName(group.slug), body: group.tools.map(humanize).join(', '), sub: '', level: { label: 'By itself', tone: 'mute' }, inspector: `writes:${group.slug}` });
    }

    if (outcomeKinds.length > 0) {
        boxes.push({ id: 'outcomes', column: 'out', kind: 'output', icon: 'list', title: 'Other things it may do', body: plural(outcomeKinds.length, 'thing'), sub: '', chips: levelCounts(card.outcomes), inspector: 'outcomes' });
    }

    return boxes;
}

function levelCounts(outcomes: Record<string, OutcomeMode>): Chip[] {
    const modes = Object.values(outcomes);
    const count = (mode: OutcomeMode): number => modes.filter((value) => value === mode).length;

    return [
        ...(count('by_itself') > 0 ? [{ label: `${count('by_itself')} by itself`, tone: 'mute' as const }] : []),
        ...(count('draft') > 0 ? [{ label: `${count('draft')} ask first`, tone: 'accent' as const }] : []),
        ...(count('never') > 0 ? [{ label: `${count('never')} off`, tone: 'mute' as const }] : []),
    ];
}

function pullRequestChips(counts: BoardCounts): Chip[] {
    return [
        ...(counts.merged > 0 ? [{ label: `${counts.merged} merged`, tone: 'merged' as const }] : []),
        ...(counts.open > 0 ? [{ label: `${counts.open} open`, tone: 'brand' as const }] : []),
        ...(counts.closed > 0 ? [{ label: `${counts.closed} closed`, tone: 'mute' as const }] : []),
    ];
}

function memoryChangedText(counts: BoardCounts): string {
    const who = [...(counts.memoryRuns > 0 ? [plural(counts.memoryRuns, 'run')] : []), ...counts.memoryPeople];

    return who.length === 0 ? 'Read first, updated after. Not changed yet.' : `Read first, updated after. Changed by ${who.length === 1 ? who[0] : `${who.slice(0, -1).join(', ')} and ${who[who.length - 1]}`}.`;
}

/** The first sentence or line of a prompt, cut at 110 characters. */
export function firstLine(prompt: string): string {
    const line = prompt.trim().split(/\n/)[0] ?? '';
    const sentence = /^(.+?[.!?])(\s|$)/.exec(line)?.[1] ?? line;

    return sentence.length > 110 ? `${sentence.slice(0, 107).trimEnd()}...` : sentence;
}

/** The lines between the boxes. A gate sits between the inputs and the prompt when the automation has steps. The counts live on the boxes, so the lines carry no numbers. */
export function buildEdges(boxes: BoxSpec[]): EdgeSpec[] {
    const has = (id: string): boolean => boxes.some((box) => box.id === id);
    const target = has('gate') ? 'gate' : 'prompt';
    const edges: EdgeSpec[] = boxes.filter((box) => box.column === 'in').map((box): EdgeSpec => ({ from: box.id, to: target, shape: 'flow', style: 'live' }));

    if (has('gate')) {
        edges.push({ from: 'gate', to: 'prompt', shape: 'down', style: 'live' });
    }

    edges.push({ from: 'prompt', to: 'mem', shape: 'pair', style: 'live' });

    for (const box of boxes.filter((one) => one.column === 'out')) {
        edges.push({ from: 'prompt', to: box.id, shape: 'flow', style: box.isOff === true ? 'off' : 'live' });
    }

    return edges;
}

/** `inspector` is the side panel of the box the phrase talks about. */
export type SentencePart = { text: string; strong?: boolean; inspector?: InspectorKey };

/** The card as one sentence: when, in what, what it does, and what it may start. */
export function sentenceParts(card: BoardCard, guardrails: BoardGuardrails, viewer?: { zone: string; locale?: string }): SentencePart[] {
    const per = Number(guardrails.values.threads_per_run ?? 3);
    const may = card.startMode === 'by_itself' ? `start up to ${plural(per, 'fix thread')}` : card.startMode === 'draft' ? `draft up to ${plural(per, 'fix thread')} for you to start` : null;
    const when = startsText(card, viewer);

    return [
        { text: card.trigger === 'time' ? "When it's " : '' },
        { text: card.trigger === 'time' ? when.charAt(0).toLowerCase() + when.slice(1) : when, strong: true, inspector: 'when' as const },
        { text: ' in ' },
        { text: repositoriesText(card), strong: true, inspector: 'where' as const },
        { text: `, ${firstLine(card.prompt).replace(/\.$/, '').replace(/^./, (c) => c.toLowerCase()) || 'it has nothing to do yet'}` },
        ...(may === null ? [{ text: '.' }] : [{ text: ', and it may ' }, { text: may, strong: true, inspector: 'threads' as const }, { text: '.' }]),
    ];
}

export type NeedsYou = { questions: BoardRun[]; drafts: BoardDraft[]; suggestions: BoardSuggestion[]; total: number; label: string; summary: string };

/** What waits for a person: a question in a run's thread, drafts to start or skip, suggestions to accept or dismiss. */
export function needsYou(runs: BoardRun[], drafts: BoardDraft[], suggestions: BoardSuggestion[]): NeedsYou {
    const questions = runs.filter((run) => run.isAsking);
    const parts = [
        ...(questions.length > 0 ? [plural(questions.length, 'question')] : []),
        ...(drafts.length > 0 ? [plural(drafts.length, 'draft')] : []),
        ...(suggestions.length > 0 ? [plural(suggestions.length, 'suggestion')] : []),
    ];
    const total = questions.length + drafts.length + suggestions.length;

    return { questions, drafts, suggestions, total, summary: parts.join(', '), label: total === 0 ? '' : `Needs you: ${parts.join(', ')}` };
}

/** The arrow between two boxes that follow each other on the stacked board: Claude and its memory read both ways, the rest runs down. */
export const stackArrow = (from: BoxId, to: BoxId): 'down' | 'both' => (from === 'mem' || to === 'mem' ? 'both' : 'down');
