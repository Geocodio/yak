import assert from 'node:assert/strict';
import { test } from 'node:test';
import { EVENT_LABELS } from './boardModel.ts';
import { EVENT_GROUPS, filterFieldsFor, keptFilters, parseFilterValues, searchEvents, serviceOf } from './eventGroups.ts';

const kindsOf = (groups) => groups.flatMap((group) => group.sections.flatMap((section) => section.events.map((event) => event.kind)));

test('every event sits in exactly one group', () => {
    const kinds = kindsOf(EVENT_GROUPS);

    assert.deepEqual([...kinds].sort(), Object.keys(EVENT_LABELS).sort());
    assert.equal(new Set(kinds).size, kinds.length);
});

test('issues of GitHub and of Linear sit under their own service', () => {
    assert.equal(serviceOf('issue.opened'), 'github');
    assert.equal(serviceOf('linear.issue_created'), 'linear');
    assert.deepEqual(searchEvents('linear issue').map((group) => group.service), ['linear']);
});

test('search matches every word across group, section and event', () => {
    assert.deepEqual(kindsOf(searchEvents('pull merged')), ['pull_request.merged']);
    assert.deepEqual(kindsOf(searchEvents('sentry')), ['sentry.alert', 'sentry.resolved', 'sentry.regressed']);
    assert.deepEqual(searchEvents('nothing like this'), []);
    assert.equal(searchEvents('  ').length, EVENT_GROUPS.length);
});

test('offers only the filters every picked event can carry', () => {
    assert.deepEqual(filterFieldsFor([]), []);
    assert.deepEqual(filterFieldsFor(['issue.labeled']), ['labels', 'authors']);
    assert.deepEqual(filterFieldsFor(['pull_request.merged', 'push.default_branch']), ['paths', 'authors']);
    assert.deepEqual(filterFieldsFor(['ci.failed_default_branch', 'ci.recovered_default_branch']), ['jobs']);
    assert.deepEqual(filterFieldsFor(['pull_request.merged', 'sentry.alert']), []);
});

test('drops a filter that no longer fits the picked events', () => {
    assert.deepEqual(keptFilters({ labels: ['bug'], paths: ['src/**'] }, ['issue.labeled']), { labels: ['bug'] });
    assert.deepEqual(keptFilters({ labels: [] }, ['issue.labeled']), {});
});

test('splits values on commas', () => {
    assert.deepEqual(parseFilterValues(' bug, security ,, '), ['bug', 'security']);
});
