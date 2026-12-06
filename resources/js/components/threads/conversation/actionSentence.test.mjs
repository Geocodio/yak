import assert from 'node:assert/strict';
import { test } from 'node:test';
import { actionSentence } from './actionSentence.ts';

const person = (firstName) => ({ id: 3, name: `${firstName} Example`, firstName, initials: 'XX', avatarUrl: null, colour: null });
const actor = { id: 2, name: 'Priya Nair', firstName: 'Priya', initials: 'PN', avatarUrl: null, colour: 1 };
const line = (kind, forPerson) => `${actor.firstName} ${actionSentence({ kind, actor, forPerson, text: null })}`;

const expected = {
    'turn.stopped': ['Priya stopped Claude', 'Priya stopped Claude', 'Priya stopped Claude'],
    'queue.removed': ["Priya removed a waiting request", "Priya removed Jonas's waiting request", "Priya removed Lars's waiting request"],
    'queue.steered': ['Priya added a waiting request to the current work', "Priya added Jonas's waiting request to the current work", "Priya added Lars's waiting request to the current work"],
    'queue.resumed': ['Priya resumed the queue', 'Priya resumed the queue', 'Priya resumed the queue'],
    'queue.reordered': ['Priya moved a request up the queue', "Priya moved Jonas's request up the queue", "Priya moved Lars's request up the queue"],
    'queue.queued': ['Priya moved a request back to the queue', "Priya moved Jonas's request back to the queue", "Priya moved Lars's request back to the queue"],
};

for (const [kind, [none, jonas, lars]] of Object.entries(expected)) {
    test(`${kind} sentences`, () => {
        assert.equal(line(kind, null), none);
        assert.equal(line(kind, person('Jonas')), jonas);
        assert.equal(line(kind, person('Lars')), lars);
    });
}
