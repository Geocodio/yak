import { useEffect, useMemo, useRef } from 'react';
import { reportFeedProgress } from '@/embed/feedProgress';
import { useThreadEventFeed } from '@/threads/realtime/useThreadEventFeed';
import { announceThreadChanged } from '@/threads/realtime/threadChanged';
import { livePropsSignature, useRefreshThreadProps } from '@/threads/realtime/useRefreshThreadProps';
import type { LinkState } from '@/threads/realtime/catchUpRunner';
import type { ThreadEventState } from '@/types/thread-events';
import type { StepHold, ThreadMessage } from '@/types/threads';
import type { AgentFeed } from '@/threads/panels/agents/buildAgentConversation';
import type { ThreadDecision } from '@/types/thread-decisions';
import { projectConversation } from './projectConversation';
import { liveStepCount } from '@/threads/liveSteps';
import { announceDiffUpdated } from '@/threads/panels/changes/useThreadDiff';
import { createReadTracker, mergeConversation, type ConversationEntry } from './mergeConversation';

export { mergeConversation, type ConversationEntry };

const NO_HOLDS: StepHold[] = [];

/** The latest record of every decision, the same array while none changed. */
function useDecisions(decisions: ThreadEventState['decisions']): ThreadDecision[] {
    return useMemo(() => decisions.map((decision) => decision.data), [decisions]);
}

export function useConversation(threadId: string, messages: ThreadMessage[], fallbackTurnStart = 0, holds: StepHold[] = NO_HOLDS): { entries: ConversationEntry[]; liveSteps: number; lastSequence: number; connection: string; link: LinkState; agents: ThreadEventState['agents']; children: ThreadEventState['children']; notesVersion: number; apiRequestsVersion: number; decisions: ThreadDecision[]; setup: ThreadEventState['setup']; sandboxState: string | null; transcript: ThreadEventState['entries']; agentFeed: AgentFeed } {
    const { state: events, entrySequences, entryTimes, link, retry } = useThreadEventFeed(threadId);
    useEffect(() => reportFeedProgress({ threadId, lastSequence: events.lastSequence, isSettled: events.connection === 'live' || events.connection === 'offline' }), [threadId, events.lastSequence, events.connection]);
    // Stored `diff.updated` events replay in the catch-up; only those after the feed first goes live mean a new diff.
    // A thread seen earlier in this tab opens live with the feed it had, so its baseline is that feed's.
    const diffBase = useRef<{ threadId: string; version: number | null }>({ threadId, version: null });
    if (diffBase.current.threadId !== threadId) {
        diffBase.current = { threadId, version: null };
    }
    if (events.connection === 'live' && diffBase.current.version === null) {
        diffBase.current.version = events.diffVersion;
    }
    const liveDiffVersion = diffBase.current.version === null ? 0 : Math.max(0, events.diffVersion - diffBase.current.version);
    useRefreshThreadProps(livePropsSignature(threadId, { ...events, diffVersion: liveDiffVersion }));
    useEffect(() => {
        if (liveDiffVersion > 0) {
            announceDiffUpdated(threadId);
        }
    }, [threadId, liveDiffVersion]);
    const showKey = events.thread?.showKey;
    useEffect(() => {
        if (showKey !== undefined) {
            announceThreadChanged(threadId);
        }
    }, [threadId, showKey]);
    const track = useRef(createReadTracker()).current;
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- lists the parts of events the projection reads; every event also moves lastSequence
    const { items, readSequences } = useMemo(() => projectConversation(events, entrySequences, entryTimes, holds), [holds, events.entries, entrySequences, entryTimes, events.streamingBlocks, events.children, events.childResults, events.stackMessages, events.repositories, events.apiRequestCards, events.actions, events.comments, events.decisions, events.limitCards, events.separateThreads, events.endedAllowances, events.autoModeOff, events.claudeBack, events.lastSequence]);
    const readUuids = track(Object.keys(readSequences));
    const readKey = readUuids.join(',');
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the joined read uuids, the tracker returns a new array every render
    const entries = useMemo(() => mergeConversation(messages, readUuids, items, readSequences), [messages, readKey, items, readSequences]);

    const liveSteps = useMemo(() => liveStepCount(events.entries, entrySequences, events.turnStartSequence ?? fallbackTurnStart), [events.entries, entrySequences, events.turnStartSequence, fallbackTurnStart]);

    const agentFeed = useMemo(() => ({ entries: events.agentEntries, connection: events.connection, retry }), [events.agentEntries, events.connection, retry]);

    return { entries, liveSteps, lastSequence: events.lastSequence, connection: events.connection, link, agents: events.agents, children: events.children, notesVersion: events.notesVersion, apiRequestsVersion: events.apiRequestsVersion, decisions: useDecisions(events.decisions), setup: events.setup, sandboxState: events.thread?.sandboxState ?? null, transcript: events.entries, agentFeed };
}
