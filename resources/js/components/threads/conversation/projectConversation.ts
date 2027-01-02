import type { AssistantBlock, ThreadEventState, TranscriptEntry } from '@/types/thread-events';
import type { StepImage, StepQuery, StepView } from '@/components/activity/types';
import type { StepHold } from '@/types/threads';
import { renderStreamingMarkdown } from '../../../threads/streaming/streamingMarkdown.ts';
import type { ConversationItem } from './conversationItem';

type ToolUse = Extract<AssistantBlock, { type: 'tool_use' }>;
type Source = Pick<ThreadEventState, 'entries' | 'streamingBlocks' | 'lastSequence'> & Partial<Pick<ThreadEventState, 'children' | 'repositories' | 'apiRequestCards' | 'childResults' | 'stackMessages' | 'actions' | 'comments' | 'decisions' | 'limitCards' | 'separateThreads' | 'armedMerges' | 'endedAllowances' | 'autoModeOff' | 'claudeBack'>>;

const knownActionKinds = new Set(['turn.stopped', 'queue.removed', 'queue.steered', 'queue.queued', 'queue.resumed', 'queue.reordered', 'queue.started', 'queue.run_next', 'stack.stopped', 'stack.limit', 'stack.taken_over', 'stack.split', 'stack.dropped', 'stack.rerun', 'settings.reset', 'settings.accepted']);

const planActionKinds = new Set(['plan.started', 'plan.part_changed', 'plan.part_left_out', 'plan.part_retried', 'checklist.ticked', 'checklist.cleared', 'connection.read', 'question.answered', 'question.put_away', 'thread.closed', 'thread.renamed', 'thread.owner_changed', 'account.switched', 'account.started_over', 'review.requested', 'walkthrough.requested', 'preview.requested', 'ci.fix_requested', 'conflicts.fix_requested', 'conflicts.found', 'conflicts.none_left', 'merge.continued', 'changes.lost', 'refresh.requested', 'automation.run', 'decision.chosen', 'message.sent', 'project.moved', 'project.left', 'project.made', 'project.followed', 'project.unfollowed', 'project.left-private', 'project.file-added', 'project.file-updated', 'project.file-kept-both', 'project.file-read']);

const editTools = new Set(['Edit', 'MultiEdit', 'Write']);

/** The tools that start an agent or a workflow; each draws its own card instead of a step row. */
const agentTools = new Set(['Agent', 'Task', 'Workflow']);

const toolVerbs: Record<string, [string, string, string]> = {
    Read: ['Read', 'file', 'files'],
    Bash: ['Ran', 'command', 'commands'],
    Grep: ['Searched', 'pattern', 'patterns'],
    Glob: ['Searched', 'pattern', 'patterns'],
};

const ownToolPrefix = 'mcp__yak__';

/** Yak's own tools draw a card, a line or a row of the board instead of a step; only looking up other threads is a step. */
const ownToolSteps: Record<string, string> = { find_threads: 'Looked for other threads', read_thread: 'Read another thread', send_api_request: 'Sent an API request' };

const isShownElsewhere = (name: string): boolean => name.startsWith(ownToolPrefix) && !(name.slice(ownToolPrefix.length) in ownToolSteps);

/** `mcp__linear__get_issue` as "linear: get issue"; the name of a built-in tool stays. */
function toolName(name: string): string {
    const [, server, action] = /^mcp__(.+?)__(.+)$/.exec(name) ?? [];

    return server === undefined ? name : server === 'yak' ? (ownToolSteps[action] ?? action) : `${server.replaceAll('_', ' ')}: ${action.replaceAll('_', ' ')}`;
}

const queryTool = /^mcp__(.+?)__(?:execute_sql|execute_query|run_saved_question)$/;

/** The query a call of Metabase's query tools ran, whatever name its connection has. A call without SQL names the query in its input. */
function queryOf(tool: ToolUse): StepQuery | undefined {
    if (!queryTool.test(tool.name)) {
        return undefined;
    }
    if (typeof tool.input.sql === 'string') {
        return { language: 'sql', text: tool.input.sql.trim() };
    }

    return { language: 'json', text: JSON.stringify(Object.fromEntries(Object.entries(tool.input).filter(([key, value]) => key !== 'prompt' && value !== null)), null, 2) };
}

function lineCount(value: unknown): number {
    return typeof value === 'string' && value !== '' ? value.split('\n').length : 0;
}

const toolCategories: Record<string, StepView['category']> = { Bash: 'command', Read: 'read', Grep: 'search', Glob: 'search', WebFetch: 'fetch', WebSearch: 'fetch' };

type ToolResult = { text: string; isError: boolean; images?: StepImage[] };

export function toolLabel(tool: ToolUse): string {
    const input = tool.input;
    const pick = (key: string) => (typeof input[key] === 'string' ? (input[key] as string) : '');

    return (
        (tool.name === 'Bash' ? pick('command') : tool.name === 'Grep' || tool.name === 'Glob' ? pick('pattern') : tool.name === 'WebFetch' ? pick('url') : pick('file_path')) || toolName(tool.name)
    );
}

/** One tool call as the shared step rows draw it; its result, when it has one, is the detail the row opens to. */
function toStep(tool: ToolUse, result: ToolResult | undefined): StepView {
    const query = queryOf(tool);
    const isSql = query?.language === 'sql';
    const label = isSql ? query.text.replaceAll(/\s+/g, ' ') : toolLabel(tool);

    return {
        key: `tool:${tool.id}`,
        logId: null,
        category: toolCategories[tool.name] ?? 'command',
        tool: isSql ? (queryTool.exec(tool.name)?.[1] ?? '').replaceAll('_', ' ') : tool.name.startsWith('mcp__') ? '' : tool.name,
        label,
        durationMs: null,
        exitCode: null,
        failed: result?.isError ?? false,
        running: result === undefined,
        retryPassed: false,
        retried: false,
        at: null,
        createdAt: null,
        content: { input: label, output: result?.text ?? null, ...(query ? { query } : {}), ...(result?.images ? { images: result.images } : {}) },
    };
}

function summarize(toolNames: string[]): string {
    const counts = new Map<string, number>();
    toolNames.forEach((name) => counts.set(name, (counts.get(name) ?? 0) + 1));

    return [...counts]
        .map(([name, count]) => {
            const [verb, singular, plural] = toolVerbs[name] ?? ['Used', name, name];

            return `${verb} ${count} ${count === 1 ? singular : plural}`;
        })
        .join(', ');
}

function editItem(messageId: string, sequence: number, edits: ToolUse[]): ConversationItem {
    const files = new Set<string>();
    let added = 0;
    let removed = 0;

    edits.forEach((tool) => {
        if (typeof tool.input.file_path === 'string') {
            files.add(tool.input.file_path);
        }

        if (tool.name === 'Write') {
            added += lineCount(tool.input.content);

            return;
        }

        const pairs = tool.name === 'MultiEdit' && Array.isArray(tool.input.edits) ? (tool.input.edits as Record<string, unknown>[]) : [tool.input];
        pairs.forEach((pair) => {
            added += lineCount(pair.new_string);
            removed += lineCount(pair.old_string);
        });
    });

    return { kind: 'edits', key: `edits:${messageId}`, sequence, role: 'assistant', files: [...files], added, removed, editCount: edits.length, toolUseIds: edits.map((tool) => tool.id) };
}

const blockKey = (entry: Extract<TranscriptEntry, { role: 'assistant' }>, index: number): string => `${entry.messageId}:${entry.blockIndex ?? index}`;

function projectAssistant(entry: Extract<TranscriptEntry, { role: 'assistant' }>, sequence: number, results: Map<string, ToolResult>, model: string | undefined, heldToolIds: ReadonlySet<string>): ConversationItem[] {
    const items: ConversationItem[] = [];
    const edits: ToolUse[] = [];
    let run: { firstIndex: number; tools: ToolUse[] } | null = null;

    const closeRun = () => {
        if (run) {
            const detail = run.tools.map((tool) => results.get(tool.id)?.text).filter((text): text is string => text !== undefined);
            items.push({
                kind: 'tools',
                key: `tools:${entry.messageId}:${run.firstIndex}`,
                sequence,
                role: 'assistant',
                text: summarize(run.tools.map((tool) => tool.name)),
                steps: run.tools.map((tool) => toStep(tool, results.get(tool.id))),
                ...(run.tools.some((tool) => !results.has(tool.id)) ? { running: true } : {}),
                ...(detail.length > 0 ? { detail: detail.join('\n\n') } : {}),
            });
            run = null;
        }
    };

    entry.blocks.forEach((block, index) => {
        if (block.type === 'tool_use') {
            // A held step draws its own card, so it is not a step as well.
            if (isShownElsewhere(block.name) || heldToolIds.has(block.id)) {
                return;
            }

            if (agentTools.has(block.name)) {
                closeRun();
                const described = block.input.description ?? block.input.name ?? block.input.workflow;
                items.push({ kind: 'agent', key: `agent:${block.id}`, sequence, role: 'assistant', toolUseId: block.id, text: typeof described === 'string' ? described : block.name });

                return;
            }

            if (editTools.has(block.name)) {
                edits.push(block);
            } else {
                run ??= { firstIndex: index, tools: [] };
                run.tools.push(block);
            }

            return;
        }

        closeRun();

        // A block without text draws nothing, so it neither gets an author header nor splits a run of tool calls.
        if (block.text.trim() === '' && !(block.type === 'text' && block.html)) {
            return;
        }

        items.push({ kind: block.type, key: blockKey(entry, index), sequence, ...(entry.startedAt ? { at: entry.startedAt } : {}), ...(entry.cutOff ? { cutOff: true, ...(entry.cutReason ? { cutReason: entry.cutReason } : {}) } : {}), role: 'assistant', text: block.text, ...(block.type === 'text' && block.html ? { html: block.html } : {}), ...(block.type === 'text' && block.summary ? { summary: block.summary } : {}), ...(block.type === 'text' && block.workSummary ? { workSummary: block.workSummary } : {}), ...(block.type === 'text' && model ? { model } : {}) });
    });

    closeRun();

    if (edits.length > 0) {
        items.push(editItem(entry.messageId, sequence, edits));
    }

    return items;
}

/** Joins a tool run onto the tool run just before it, so calls that no visible text separates are one group. */
function joinRuns(previous: ConversationItem, item: ConversationItem): ConversationItem {
    const steps = [...(previous.steps ?? []), ...(item.steps ?? [])];
    const detail = [previous.detail, item.detail].filter((part): part is string => part !== undefined);

    return {
        ...previous,
        text: summarize(steps.map((step) => step.tool ?? '')),
        steps,
        ...(previous.running || item.running ? { running: true } : {}),
        ...(detail.length > 0 ? { detail: detail.join('\n\n') } : {}),
    };
}

/**
 * The sequence each held step sits at: the last of Claude's entries in the turn that made its tool call, up to its result,
 * so the card ends that turn. An open step whose call is not loaded sits at the end; an answered one is left out.
 */
function holdSequences(state: Source, entrySequences: number[], holds: StepHold[]): Map<string, number> {
    const toolAt = new Map<string, number>();
    state.entries.forEach((entry, index) => {
        if (entry.role === 'assistant') {
            entry.blocks.forEach((block) => block.type === 'tool_use' && toolAt.set(block.id, index));
        }
    });
    const sequences = new Map<string, number>();

    holds.forEach((hold) => {
        const start = toolAt.get(hold.toolUseId);

        if (start === undefined) {
            if (hold.answer === null) {
                sequences.set(hold.id, state.lastSequence);
            }

            return;
        }

        let last = start;

        // The turn ends at its result, or where a person's message starts the next one.
        for (let index = start + 1; index < state.entries.length && state.entries[index].role !== 'user' && state.entries[last].role !== 'result'; index++) {
            if (state.entries[index].role !== 'system') {
                last = index;
            }
        }

        sequences.set(hold.id, entrySequences[last] ?? state.lastSequence);
    });

    return sequences;
}

/**
 * One item per answered step, and one for the newest open step that lists the other open ones: a single answer closes them all.
 */
function holdItems(state: Source, entrySequences: number[], holds: StepHold[]): ConversationItem[] {
    const open = holds.filter((hold) => hold.answer === null);
    const latest = open.at(-1);
    const sequences = holdSequences(state, entrySequences, holds);

    return holds.flatMap((hold): ConversationItem[] => {
        const sequence = sequences.get(hold.id);

        if (sequence === undefined || (hold.answer === null && hold !== latest)) {
            return [];
        }

        return [{ kind: 'hold', key: `hold:${hold.id}`, sequence, role: 'assistant', ...(hold.createdAt ? { at: hold.createdAt } : {}), hold, ...(hold === latest ? { otherHolds: open.slice(0, -1) } : {}) }];
    });
}

/** A note before a question reads as a normal reply, also when it came as a `thinking` block, which has no rendered markdown. */
function asQuestionNote(item: ConversationItem, model: string | undefined): ConversationItem {
    return { ...item, kind: 'text', html: item.html ?? renderStreamingMarkdown(item.text ?? ''), ...(model ? { model } : {}), isQuestionNote: true };
}

/**
 * The keys of the words written right before a question, in the same message. New Claude models send such a note as a
 * `thinking` block, and the question can refer to it, so the person must see it.
 */
function questionNoteKeys(entries: TranscriptEntry[]): Set<string> {
    const keys = new Set<string>();
    let note: { messageId: string; key: string } | null = null;

    entries.forEach((entry) => {
        if (entry.role !== 'assistant') {
            return;
        }

        entry.blocks.forEach((block, index) => {
            if (block.type !== 'tool_use') {
                note = block.text.trim() === '' ? note : { messageId: entry.messageId, key: blockKey(entry, index) };

                return;
            }

            if (block.name === 'AskUserQuestion' && note?.messageId === entry.messageId) {
                keys.add(note.key);
            }

            note = null;
        });
    });

    return keys;
}

/** Turns the live thread state into conversation items plus the sequence at which each user message was read. */
export function projectConversation(state: Source, entrySequences: number[], entryTimes: string[] = [], holds: StepHold[] = []): { items: ConversationItem[]; readSequences: Record<string, number> } {
    const results = new Map<string, ToolResult>();
    state.entries.forEach((entry) => {
        if (entry.role === 'tool_result') {
            results.set(entry.toolUseId, { text: entry.text, isError: entry.isError, images: entry.images });
        }
    });

    const heldToolIds = new Set(holds.map((hold) => hold.toolUseId));
    const noteKeys = questionNoteKeys(state.entries);
    let model: string | undefined;
    let lastAssistantText = '';
    let personSpoke = false;
    // A compaction runs until its boundary, or until Claude writes again when it failed.
    let compacting: ConversationItem | null = null;
    // Claude Code tries again until Claude writes, the turn ends or a new session starts.
    let apiRetry: ConversationItem | null = null;
    const items: ConversationItem[] = [];
    const readSequences: Record<string, number> = {};

    state.entries.forEach((entry, index) => {
        const sequence = entrySequences[index] ?? state.lastSequence;

        if (entry.role === 'assistant' || entry.role === 'result') {
            compacting = null;
        }

        if (entry.role !== 'system' || entry.subtype === 'init') {
            apiRetry = null;
        }

        if (entry.role === 'assistant') {
            projectAssistant(entry, sequence, results, model, heldToolIds).forEach((projected) => {
                const timed = entryTimes[index] && !projected.at ? { ...projected, at: entryTimes[index] } : projected;
                const item = noteKeys.has(timed.key) ? asQuestionNote(timed, model) : timed;
                const previous = items[items.length - 1];
                const joinsPrevious = item.kind === 'tools' && previous?.kind === 'tools' && !personSpoke;

                if (joinsPrevious) {
                    items[items.length - 1] = joinRuns(previous, item);
                } else {
                    items.push(item);
                }

                personSpoke = false;
            });
            entry.blocks.forEach((block) => {
                if (block.type === 'text') {
                    lastAssistantText = block.text;
                }
            });
        } else if (entry.role === 'system' && entry.subtype === 'api_retry') {
            const since: string | undefined = apiRetry?.at ?? entryTimes[index];
            apiRetry = { kind: 'apiRetry', key: `api-retry:${sequence}`, sequence, role: 'assistant', ...(since ? { at: since } : {}), apiRetry: { cause: entry.cause, attempt: entry.attempt, maxRetries: entry.maxRetries } };
        } else if (entry.role === 'system' && entry.subtype === 'compacting') {
            compacting = { kind: 'compacting', key: `compacting:${sequence}`, sequence, role: 'assistant', ...(entryTimes[index] ? { at: entryTimes[index] } : {}) };
        } else if (entry.role === 'system' && entry.subtype === 'compact_boundary') {
            compacting = null;
            items.push({ kind: 'compaction', key: `compaction:${sequence}`, sequence, role: 'assistant', ...(entryTimes[index] ? { at: entryTimes[index] } : {}), compaction: { trigger: entry.trigger, preTokens: entry.preTokens, postTokens: entry.postTokens } });
        } else if (entry.role === 'system' && entry.subtype === 'init' && entry.model) {
            model = entry.model;
        } else if (entry.role === 'result') {
            // The result repeats the final assistant text; it is shown only when the turn had no such text. One without text, as of a session that failed to start, says nothing.
            const resultText = entry.text?.trim() ?? '';
            const isRepeat = lastAssistantText.includes(resultText);
            lastAssistantText = '';

            if (resultText !== '' && !isRepeat) {
                items.push({ kind: 'result', key: `result:${sequence}`, sequence, role: 'assistant', text: entry.text ?? '', ...(entry.html ? { html: entry.html } : {}), ...(entry.summary ? { summary: entry.summary } : {}), ...(entry.workSummary ? { workSummary: entry.workSummary } : {}) });
            }
        } else if (entry.role === 'user') {
            // A person's message sits between the calls on either side of it, so they stay separate groups.
            personSpoke = true;

            if (entry.uuid) {
                readSequences[entry.uuid] = sequence;
            }
        }
    });

    if (compacting !== null) {
        items.push(compacting);
    }

    if (apiRetry !== null) {
        items.push(apiRetry);
    }

    Object.values(state.children ?? {}).forEach(({ sequence, data }) => {
        items.push({ kind: 'child', key: `child:${data.childThreadId}`, sequence, role: 'assistant', child: data });
    });

    (state.childResults ?? []).forEach(({ sequence, data }) => {
        items.push({ kind: 'childResult', key: `child-result:${data.id}`, sequence, role: 'assistant', at: data.at, childResult: data });
    });

    (state.stackMessages ?? []).forEach(({ sequence, data }) => {
        items.push({ kind: 'stackMessage', key: `stack:${sequence}`, sequence, role: 'assistant', at: data.at, stackMessages: [data] });
    });

    (state.actions ?? []).filter(({ data }) => knownActionKinds.has(data.kind) || planActionKinds.has(data.kind)).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'action', key: `action:${sequence}`, sequence, role: 'assistant', at, action: data });
    });

    (state.comments ?? []).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'comment', key: `comment:${data.id}`, sequence, role: 'assistant', at, comment: data });
    });

    (state.decisions ?? []).forEach(({ sequence, at, data, variantsSequence, pickSequence }) => {
        // A choice starts with its two pages; only a conflict asks first whose request goes first.
        if (data.kind !== 'choice') {
            items.push({ kind: 'decision', key: `decision:${data.id}`, sequence, role: 'assistant', at, decision: data });
        }

        if (variantsSequence !== null) {
            items.push({ kind: 'decisionVariants', key: `decision-variants:${data.id}`, sequence: variantsSequence, role: 'assistant', at, decision: data });
        }

        if (pickSequence !== null && data.pick !== null) {
            items.push({ kind: 'decisionOutcome', key: `decision-outcome:${data.id}`, sequence: pickSequence, role: 'assistant', at, decision: data });
        }
    });

    // A merge that a newer one replaced ("Merge anyway", "Ask Yak to address it") lives on in the newer card.
    (state.armedMerges ?? []).filter(({ data }) => !(data.state === 'cancelled' && data.reason === 'replaced')).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'armedMerge', key: `armed-merge:${data.id}`, sequence, role: 'assistant', at, armedMerge: data });
    });

    (state.limitCards ?? []).forEach(({ sequence, at, data }, index, cards) => {
        items.push({ kind: 'publicLimit', key: `public-limit:${sequence}`, sequence, role: 'assistant', at, publicLimit: data, isLatest: index === cards.length - 1 });
    });

    (state.separateThreads ?? []).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'separateThread', key: `separate-thread:${data.key}`, sequence, role: 'assistant', at, separateThread: data });
    });

    (state.endedAllowances ?? []).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'allowancesEnded', key: `allowances-ended:${sequence}`, sequence, role: 'assistant', at, allowancesEnded: data });
    });

    const lastStop = (state.autoModeOff ?? []).filter(({ data }) => data.blocked === true && data.settingsChanged === true).at(-1)?.sequence;
    // A person's answer to a settings stop takes the place of the lines about it.
    const lastAnswer = (state.actions ?? []).filter(({ data }) => data.kind === 'settings.reset' || data.kind === 'settings.accepted').at(-1)?.sequence ?? 0;
    (state.autoModeOff ?? []).filter(({ sequence, data }) => data.settingsChanged !== true || sequence > lastAnswer).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'autoModeOff', key: `auto-mode-off:${sequence}`, sequence, role: 'assistant', at, autoModeOff: data, isLatest: sequence === lastStop });
    });

    (state.claudeBack ?? []).forEach(({ sequence, at, data }) => {
        items.push({ kind: 'claudeBack', key: `claude-back:${sequence}`, sequence, role: 'assistant', at, claudeBack: data });
    });

    Object.values(state.repositories ?? {}).forEach(({ sequence, data }) => {
        items.push({ kind: 'repository', key: `repository:${data.repo}`, sequence, role: 'assistant', repository: data });
    });

    Object.entries(state.apiRequestCards ?? {}).forEach(([turnId, { sequence, data }]) => {
        items.push({ kind: 'apiRequests', key: `api-requests:${turnId}`, sequence, role: 'assistant', apiRequests: data });
    });

    items.push(...holdItems(state, entrySequences, holds));

    // A text block shows from its first visible words, already formatted; until then the waiting row stays.
    Object.entries(state.streamingBlocks)
        .filter(([, block]) => block.seen && (block.kind === 'text' || block.kind === 'thinking'))
        .map(([key, block]) => ({ key, block, html: block.kind === 'text' ? streamedHtmlOf(block.text) : undefined }))
        .filter(({ html }) => html === undefined || html.trim() !== '')
        .forEach(({ key, block, html }, order) => {
            items.push({ kind: block.kind as 'text' | 'thinking', key, sequence: state.lastSequence + 1 + order, role: 'assistant', text: block.text, streaming: true, at: block.startedAt, ...(html !== undefined ? { html } : {}), ...(block.kind === 'text' && model ? { model } : {}) });
        });

    return { items, readSequences };
}

let lastStreamedText: string | null = null;
let lastStreamedHtml = '';

/** The streaming render of a text block; the projection runs on every event, so the latest render is kept. */
function streamedHtmlOf(text: string): string {
    if (text !== lastStreamedText) {
        lastStreamedText = text;
        lastStreamedHtml = renderStreamingMarkdown(text);
    }

    return lastStreamedHtml;
}
