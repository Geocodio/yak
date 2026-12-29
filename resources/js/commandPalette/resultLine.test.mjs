import assert from 'node:assert/strict';
import { test } from 'node:test';
import { snoozeDay } from '../lib/snoozeDays.ts';
import { resultLine } from './resultLine.ts';

const row = (fields) => ({ status: 'stopped', viewerState: 'your_turn', stateLine: null, needsYouReason: null, needsYouLabel: null, needsYouDetail: null, step: null, isFailed: false, isPausedForUpdate: false, lastActivityAt: null, children: [], pullRequests: [], ...fields });
const pullRequest = (state) => ({ number: 12, url: '#', state, ciStatus: 'passing', repo: 'acme/app' });
const snoozedUntil = '2030-05-06T09:00:00Z';

for (const [name, fields, state, text, tone = null] of [
    ['an open thread whose work merged is still open', { viewerState: 'merged', pullRequests: [pullRequest('merged')] }, 'merged', 'Merged, still open'],
    ['a thread that just closed after its merge', { status: 'closed', viewerState: 'merged', pullRequests: [pullRequest('merged')] }, 'merged', 'Merged and closed'],
    ['a thread that merged long ago', { status: 'closed', viewerState: 'closed', pullRequests: [pullRequest('merged')] }, 'merged', 'Merged and closed'],
    ['a thread that closed without a merge', { status: 'closed', viewerState: 'closed', pullRequests: [pullRequest('closed')] }, 'closed', 'Closed'],
    ['a step says that Yak works on it', { status: 'running', viewerState: 'working', step: 'Write the export' }, 'working', 'Working: Write the export'],
    ['work without a step', { status: 'running', viewerState: 'working' }, 'working', 'Working'],
    ['a queued thread does not work yet', { status: 'running', viewerState: 'working', stateLine: 'Queued', step: 'Write the export' }, 'working', 'Waits for a free place'],
    ['a snoozed thread', { snoozedUntil }, 'your_turn', `Snoozed until ${snoozeDay(new Date(snoozedUntil))}`],
    ['a question for the viewer', { viewerState: 'needs_you', needsYouReason: 'question', needsYouLabel: 'Asked you a question', needsYouDetail: 'Which tests may go?' }, 'needs_you', 'Which tests may go?', 'accent'],
]) {
    test(name, () => assert.deepEqual(resultLine(row(fields)), { state, text, tone }));
}
