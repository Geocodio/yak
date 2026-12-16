import assert from 'node:assert/strict';
import { test } from 'node:test';
import { guessSentryProject } from './sentryProjectGuess.ts';

test('picks the closest project', () => {
    const projects = [{ value: 'acme-api', label: 'Acme API', linkedTo: null }];

    assert.equal(guessSentryProject('acme-api-gem', projects), 'acme-api');
});

test('skips projects another repository already links', () => {
    const projects = [
        { value: 'acme', label: 'acme', linkedTo: 'acme' },
        { value: 'acme-gem-prod', label: 'acme-gem-prod', linkedTo: null },
    ];

    assert.equal(guessSentryProject('acme-gem', projects), 'acme-gem-prod');
    assert.equal(guessSentryProject('acme-gem', [projects[0]]), null);
});
