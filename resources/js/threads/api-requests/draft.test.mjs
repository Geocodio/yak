import assert from 'node:assert/strict';
import { test } from 'node:test';
import { draftOf, isChanged, readDrafts, writeDrafts } from './draft.ts';

const sent = {
    id: 'r1',
    method: 'GET',
    path: '/v1/orders',
    parameters: [
        { name: 'q', value: '1 widget', isOn: true },
        { name: 'limit', value: '1', isOn: true },
    ],
    headers: [],
    body: '',
    keyLabel: 'test',
};

test('an untouched draft is not changed, and switching a parameter off and on again is not a change', () => {
    const draft = draftOf(sent);
    assert.equal(isChanged(draft, sent), false);
    draft.parameters[0].isOn = false;
    assert.equal(isChanged(draft, sent), true);
    draft.parameters[0].isOn = true;
    assert.equal(isChanged(draft, sent), false);
});

test('only changing the order of the rows is a change', () => {
    const draft = draftOf(sent);
    draft.parameters.reverse();
    assert.equal(isChanged(draft, sent), true);
});

test('drafts are read and written through sessionStorage, and a throwing storage is safe', () => {
    const store = new Map();
    globalThis.window = { sessionStorage: { getItem: (key) => store.get(key) ?? null, setItem: (key, value) => store.set(key, value) } };
    assert.deepEqual(readDrafts(7), {});
    writeDrafts(7, { r1: draftOf(sent) });
    assert.deepEqual(readDrafts(7), { r1: draftOf(sent) });
    assert.deepEqual(readDrafts(8), {});
    store.set('yak.apiDrafts.9', 'not json');
    assert.deepEqual(readDrafts(9), {});
    store.set('yak.apiDrafts.10', JSON.stringify({ good: draftOf(sent), bad: { ...draftOf(sent), parameters: [{ name: 'q' }] }, worse: 5, noBody: { method: 'GET', path: '/', parameters: [], headers: [] } }));
    assert.deepEqual(readDrafts(10), { good: draftOf(sent) });
    globalThis.window = {
        sessionStorage: {
            getItem: () => {
                throw new Error('blocked');
            },
            setItem: () => {
                throw new Error('full');
            },
        },
    };
    assert.deepEqual(readDrafts(7), {});
    assert.doesNotThrow(() => writeDrafts(7, {}));
    delete globalThis.window;
});

test('a row without a name is not a change', () => {
    const draft = draftOf(sent);
    draft.parameters.push({ name: '', value: '', isOn: true });
    assert.equal(isChanged(draft, sent), false);
});
