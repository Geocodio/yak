import assert from 'node:assert/strict';
import { test } from 'node:test';
import { followTooltip, followingLabel, joinChipText, placeOf } from './liveWords.ts';

const places = { threadId: 'thr1', files: [{ id: 'abc', name: 'board.html' }], subThreads: [{ threadId: 'sub9', title: 'Dark mode' }] };
const person = (firstName, id) => ({ id, name: `${firstName} Nair`, firstName, initials: firstName[0], colour: 1, avatarUrl: null });

test('names the place of each target kind', () => {
    assert.equal(placeOf('file:abc', places), 'board.html');
    assert.equal(placeOf('app', places), 'the running app');
    assert.equal(placeOf('thread:thr1', places), 'the running app');
    assert.equal(placeOf('thread:sub9', places), 'the preview of Dark mode');
    assert.equal(placeOf('code:app/Components/DealCard.tsx', places), 'DealCard.tsx');
    assert.equal(placeOf('file:missing', places), 'a shared file');
});

test('writes is for one person and are for several', () => {
    assert.deepEqual(joinChipText([person('Priya', 1)]), { names: 'Priya', verb: 'is' });
    assert.deepEqual(joinChipText([person('Priya', 1), person('Jonas', 2)]), { names: 'Priya and Jonas', verb: 'are' });
    assert.equal(joinChipText([person('A', 1), person('B', 2), person('C', 3), person('D', 4)]).names, 'A, B and 2 more');
});

test('words the follow chip and its tooltip', () => {
    assert.equal(followingLabel(person('Jonas', 2)), 'Following Jonas · same page');
    assert.equal(followTooltip(person('Jonas', 2), false), 'Follow Jonas');
    assert.equal(followTooltip(person('Jonas', 2), true), 'Stop following Jonas');
});
