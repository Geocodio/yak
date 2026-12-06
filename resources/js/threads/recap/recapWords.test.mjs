import assert from 'node:assert/strict';
import { test } from 'node:test';
import { recapNowLine, recapSubject, recapTitle, unreadLineText } from './recapWords.ts';

const priya = { id: 1, name: 'Priya Nair', firstName: 'Priya', initials: 'PN', avatarUrl: null, colour: 1 };
const jonas = { id: 2, name: 'Jonas Lund', firstName: 'Jonas', initials: 'JL', avatarUrl: null, colour: 2 };
const idle = { queue: null, waitingCount: 0, isWorking: false, workingFor: null, myId: 1 };

test('the unread line names the clock time only', () => {
    const text = unreadLineText('2026-12-05T14:55:00');

    assert.equal(text, 'New since you left at 2:55 PM');
});

test('the card title for a returning person and for a first visit', () => {
    const now = new Date();
    const at = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 14, 55).toISOString();

    assert.deepEqual(recapTitle({ since: at, afterSequence: 4, items: [], hasEarlier: false }, 'Elena'), { title: 'Since you left', subtitle: '2:55 PM' });
    assert.deepEqual(recapTitle({ since: null, afterSequence: null, items: [], hasEarlier: false }, 'Elena'), { title: 'Catch up, Elena', subtitle: 'Only you see this' });
});

test('the subject is You, a first name or Claude', () => {
    assert.equal(recapSubject(priya, 1), 'You');
    assert.equal(recapSubject(jonas, 1), 'Jonas');
    assert.equal(recapSubject(null, 1), 'Claude');
    assert.equal(recapSubject({ ...jonas, id: null }, 1), 'Jonas');
});

test('the live last row', () => {
    const paused = { reason: 'stopped', label: 'Paused by Priya', by: priya, at: null, canResume: true };

    assert.equal(recapNowLine({ ...idle, queue: { state: 'paused', pause: paused }, waitingCount: 1 }), 'Paused by Priya. 1 request waiting.');
    assert.equal(recapNowLine({ ...idle, isWorking: true, workingFor: jonas }), 'Working for Jonas now.');
    assert.equal(recapNowLine({ ...idle, isWorking: true, workingFor: priya }), 'Working for you now.');
    assert.equal(recapNowLine({ ...idle, isWorking: true }), 'Working now.');
    assert.equal(recapNowLine({ ...idle, isWorking: true, workingFor: jonas, waitingCount: 2 }), 'Working for Jonas now. 2 requests waiting.');
    assert.equal(recapNowLine({ ...idle, waitingCount: 2 }), '2 requests waiting.');
    assert.equal(recapNowLine(idle), 'Nothing queued. Waiting for the next request.');
});
