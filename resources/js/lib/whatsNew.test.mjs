import assert from 'node:assert/strict';
import { test } from 'node:test';
import { shouldShowWhatsNew } from './whatsNew.ts';

const shown = { hasPopout: true, hasWaited: true, isDismissed: false, isChangelogPage: false, newVersionState: 'none' };

test('shows once it has waited and nothing else is in the way', () => {
    assert.equal(shouldShowWhatsNew(shown), true);
});

test('stays hidden for each reason alone', () => {
    for (const change of [{ hasPopout: false }, { hasWaited: false }, { isDismissed: true }, { isChangelogPage: true }, { newVersionState: 'card' }, { newVersionState: 'pill' }, { newVersionState: 'reloading' }]) {
        assert.equal(shouldShowWhatsNew({ ...shown, ...change }), false, JSON.stringify(change));
    }
});
