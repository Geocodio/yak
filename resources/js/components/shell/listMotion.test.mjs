import assert from 'node:assert/strict';
import { test } from 'node:test';
import { drawWithTransition } from './listMotion.ts';

const skipped = () => Promise.reject(new DOMException('Transition was aborted because of invalid state. Document hidden', 'InvalidStateError'));

function fakeDocument(visibilityState, transition = () => ({ ready: Promise.resolve(), finished: Promise.resolve() })) {
    const doc = {
        visibilityState,
        transitions: 0,
        startViewTransition(update) {
            doc.transitions++;
            update();

            return transition();
        },
    };

    return doc;
}

test('a visible page slides the rows with a view transition', () => {
    const doc = fakeDocument('visible');
    let drawn = 0;
    drawWithTransition(doc, false, () => drawn++);

    assert.equal(doc.transitions, 1);
    assert.equal(drawn, 1);
});

test('a hidden tab draws at once without a transition', () => {
    const doc = fakeDocument('hidden');
    let drawn = 0;
    drawWithTransition(doc, false, () => drawn++);

    assert.equal(doc.transitions, 0);
    assert.equal(drawn, 1);
});

test('reduced motion or no support draws at once', () => {
    const doc = fakeDocument('visible');
    let drawn = 0;
    drawWithTransition(doc, true, () => drawn++);
    drawWithTransition({ visibilityState: 'visible' }, false, () => drawn++);

    assert.equal(doc.transitions, 0);
    assert.equal(drawn, 2);
});

test('a transition skipped mid-way leaves no unhandled rejection', async () => {
    const unhandled = [];
    const onRejection = (reason) => unhandled.push(reason);
    process.on('unhandledRejection', onRejection);

    const doc = fakeDocument('visible', () => ({ ready: skipped(), finished: skipped() }));
    let drawn = 0;
    drawWithTransition(doc, false, () => drawn++);
    await new Promise((resolve) => setImmediate(resolve));

    process.off('unhandledRejection', onRejection);
    assert.equal(drawn, 1);
    assert.deepEqual(unhandled, []);
});
