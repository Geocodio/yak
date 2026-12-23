import assert from 'node:assert/strict';
import { test } from 'node:test';
import { linkLinearIssues, stateDotClass, ticketCountLabel } from './linearIssues.ts';

test('the count label names the noun only for none', () => {
    assert.equal(ticketCountLabel(0), 'Linear ticket');
    assert.equal(ticketCountLabel(1), '1 ticket');
    assert.equal(ticketCountLabel(3), '3 tickets');
});

test('the dot follows the state type', () => {
    assert.equal(stateDotClass('started'), 'bg-warn');
    assert.equal(stateDotClass('completed'), 'bg-merged');
    assert.equal(stateDotClass('canceled'), 'bg-faint');
    assert.equal(stateDotClass('unstarted'), 'border border-idle');
    assert.equal(stateDotClass(null), 'border border-idle');
});

const mentions = { issueUrl: 'https://linear.app/acme/issue/', teamKeys: ['ENG', 'INF2'] };
const link = (name) => `<a href="https://linear.app/acme/issue/${name}" target="_blank" rel="noopener noreferrer" data-linear-issue="${name}">${name}</a>`;

test('a ticket name of a known team becomes a link', () => {
    assert.equal(linkLinearIssues('<p>Read ENG-1256, ENG-1317 (and INF2-7).</p>', mentions), `<p>Read ${link('ENG-1256')}, ${link('ENG-1317')} (and ${link('INF2-7')}).</p>`);
    assert.equal(linkLinearIssues('<strong>ENG-1</strong>', mentions), `<strong>${link('ENG-1')}</strong>`);
});

test('text that only looks like a ticket name stays text', () => {
    for (const html of ['<p>UTF-8, SHA-256 and GPT-5</p>', '<p>eng-12, ENG-0, ENG-, MYENG-12, X-ENG-12 and ENG-12-fix-login</p>']) {
        assert.equal(linkLinearIssues(html, mentions), html);
    }
});

test('code, links and attributes are left as written', () => {
    for (const html of ['<code>ENG-1</code>', '<pre><code class="language-sh">git checkout ENG-1\n</code></pre>', '<a href="https://linear.app/acme/issue/ENG-1/title">See ENG-1</a>', '<img src="/a.png" alt="ENG-1" />']) {
        assert.equal(linkLinearIssues(html, mentions), html);
    }
    assert.equal(linkLinearIssues('<code>ENG-1</code> ENG-1', mentions), `<code>ENG-1</code> ${link('ENG-1')}`);
});

test('nothing is linked while the team keys are not known', () => {
    assert.equal(linkLinearIssues('<p>ENG-1</p>', null), '<p>ENG-1</p>');
});
