import assert from 'node:assert/strict';
import { test } from 'node:test';
import { allowedSummary, isRemoving, labelUnder, writeSections } from './writeTools.ts';

const tools = [
    { name: 'linear.save_issue', label: 'Save issue', connection: 'Linear' },
    { name: 'linear.delete_comment', label: 'Delete comment', connection: 'Linear' },
    { name: 'linear.save_comment', label: 'Save comment', connection: 'Linear' },
    { name: 'slack.slack_send_message', label: 'Slack send message', connection: 'Slack (Mathias)' },
];

test('a label drops the name of its connection', () => {
    assert.equal(labelUnder('Slack send message', 'Slack (Mathias)'), 'Send message');
    assert.equal(labelUnder('Save issue', 'Linear'), 'Save issue');
    assert.equal(labelUnder('Slack', 'Slack'), 'Slack');
});

test('tools that take something away are marked', () => {
    assert.equal(isRemoving('Delete comment'), true);
    assert.equal(isRemoving('Unshare issue'), true);
    assert.equal(isRemoving('Save comment'), false);
});

test('sections group by connection and sort tools by what they act on', () => {
    const sections = writeSections(tools, ['linear.save_comment'], '', 'all');

    assert.deepEqual(sections.map((section) => section.connection), ['Linear', 'Slack (Mathias)']);
    assert.deepEqual(sections[0].tools.map((tool) => tool.label), ['Delete comment', 'Save comment', 'Save issue']);
    assert.equal(sections[0].allowedCount, 1);
    assert.equal(sections[0].total, 3);
    assert.equal(sections[1].tools[0].label, 'Send message');
});

test('search, a connection and the allowed filter narrow the list', () => {
    assert.deepEqual(writeSections(tools, [], 'COMMENT', 'all')[0].tools.map((tool) => tool.name), ['linear.delete_comment', 'linear.save_comment']);
    assert.deepEqual(writeSections(tools, [], '', 'Slack (Mathias)').map((section) => section.connection), ['Slack (Mathias)']);
    assert.deepEqual(writeSections(tools, ['slack.slack_send_message'], '', 'allowed').map((section) => section.tools.length), [1]);
    assert.deepEqual(writeSections(tools, [], 'nothing like this', 'all'), []);
});

test('the summary counts what is allowed per connection', () => {
    assert.equal(allowedSummary(tools, []), null);
    assert.equal(allowedSummary(tools, ['linear.save_issue', 'linear.save_comment', 'slack.slack_send_message']), 'Linear 2, Slack 1');
});
