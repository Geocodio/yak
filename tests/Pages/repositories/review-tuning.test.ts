import { expect, test } from '../support/yak.ts';

const suggestions = [
    {
        id: 11,
        scope: 'global',
        kind: 'tier',
        title: 'Raise the large change threshold',
        why: 'Four large changes got a deep review that found nothing (finding:12, finding:15).',
        evidence: ['finding:12', 'finding:15', 'pr:acme/api#42'],
        diff: [{ label: 'Large change threshold', before: '1000', after: '1500' }],
        promptSlug: null,
        canPrefillPrompt: false,
        isLockedByFile: false,
        undoes: null,
        pullRequest: null,
    },
    {
        id: 12,
        scope: 'acme/api',
        kind: 'prompt',
        title: 'Stop flagging style nits',
        why: 'Eleven 👎 said noise (finding:3).',
        evidence: ['finding:3'],
        diff: [{ label: 'Prompt text', before: 'Be thorough.', after: 'Be thorough, and skip style nits.' }],
        promptSlug: 'tasks-review',
        canPrefillPrompt: true,
        isLockedByFile: false,
        undoes: null,
        pullRequest: null,
    },
    {
        id: 13,
        scope: 'acme/web',
        kind: 'path_excludes',
        title: 'Skip generated clients',
        why: 'Teammates never comment on them (miss:2).',
        evidence: ['miss:2'],
        diff: [{ label: 'Skip paths', before: null, after: 'clients/generated/**' }],
        promptSlug: null,
        canPrefillPrompt: false,
        isLockedByFile: true,
        undoes: null,
        pullRequest: null,
    },
];

const applied = [
    { id: 5, scope: 'global', kind: 'tier', title: 'Lower the threshold', appliedAt: '2026-12-01T09:00:00+00:00', appliedBy: 'Jane Cooper', state: 'applied', before: { downRate: 40, votes: 10, misses: 3 }, after: { downRate: 20, votes: 12, misses: 1 }, verdict: 'helping' },
    { id: 6, scope: 'acme/api', kind: 'deep_review', title: 'Drop the tests specialist', appliedAt: '2026-12-10T09:00:00+00:00', appliedBy: 'Jane Cooper', state: 'applied', before: { downRate: 10, votes: 10, misses: 0 }, after: { downRate: 30, votes: 6, misses: 1 }, verdict: 'worse' },
    { id: 7, scope: 'global', kind: 'prompt', title: 'Tighten the review prompt', appliedAt: '2026-12-15T09:00:00+00:00', appliedBy: null, state: 'applied', before: { downRate: null, votes: 0, misses: 0 }, after: null, verdict: 'measuring' },
];

/* Who sees the tab and the badge, and who may apply, dismiss or open a pull request, is checked in tests/Feature/ReviewTuning. */
test('shows the suggestions with their evidence and diff, applies, dismisses and opens them, and marks the applied ones by how they did', async ({ yak, page }) => {
    await yak.open('pr-reviews/index', (props) => {
        props.filters.tab = 'suggestions';
        props.tuning = { suggestions, applied };
        props.operationsPanel.tuningSuggestions = 3;
    });
    const card = page.getByTestId('suggestion-11');

    await expect(page.getByTestId('pr-reviews-suggestions-badge')).toHaveAccessibleName('3 new review tuning suggestions');
    await expect(page.getByTestId('tab-suggestions')).toContainText('Suggestions (3)');
    await expect(page.getByTestId('pr-review-filters')).toHaveCount(0);
    await expect(card.getByTestId('suggestion-scope')).toHaveText('Global');
    await expect(card).toContainText('Tier');
    await expect(card.getByRole('list', { name: 'Evidence' })).toContainText('finding:12');
    await expect(card.getByTestId('suggestion-diff')).toContainText('− 1000');
    await expect(card.getByTestId('suggestion-diff')).toContainText('+ 1500');
    await expect(page.getByTestId('suggestion-apply-12')).toHaveAttribute('href', '/prompts/tasks-review?suggestion=12');
    await expect(page.getByTestId('suggestion-apply-13')).toHaveCount(0);

    await expect(page.getByTestId('applied-verdict-5')).toHaveText('Helping');
    await expect(page.getByTestId('applied-verdict-6')).toHaveText('Worse');
    await expect(page.getByTestId('applied-verdict-7')).toHaveText('Measuring');
    await expect(page.getByTestId('applied-5')).toContainText('40% 👎, 3 misses');
    await expect(page.getByTestId('applied-5')).toContainText('20% 👎, 1 miss');
    await expect(page.getByTestId('applied-7')).toContainText('no thumbs, 0 misses');

    await page.getByTestId('suggestion-apply-11').click();
    await yak.waitForSent('POST', '/pr-reviews/suggestions/11/apply');
    await page.getByTestId('suggestion-open-pr-13').click();
    await yak.waitForSent('POST', '/pr-reviews/suggestions/13/open-pull-request');
    await page.getByTestId('suggestion-dismiss-13').click();
    await yak.waitForSent('POST', '/pr-reviews/suggestions/13/dismiss');
});

test.describe('the prompt editor opened from a suggestion', () => {
    test.beforeEach(({ yak }) => {
        yak.answer('POST', '/prompts/*/preview', () => ({ json: yak.props.preview }));
    });

    test('holds the prompt with the suggested change, says why, and sends the suggestion with the save', async ({ yak, page }) => {
        await yak.open('prompts/index', (props) => {
            props.suggestion = { id: 12, title: 'Stop flagging style nits', why: 'Eleven 👎 said noise (finding:3).', content: `${props.prompt.content}\nSuggested line.` };
        });

        await expect(page.getByTestId('prompt-suggestion')).toContainText('Stop flagging style nits');
        await expect(page.getByTestId('prompt-suggestion')).toContainText('Check it, then save.');
        await page.getByTestId('save-button').click();

        const sent = await yak.waitForSent('PUT', '/prompts/tasks-risk-profile');
        expect(sent.body).toMatchObject({ suggestion: 12 });
        expect(sent.body.content).toContain('Suggested line.');
    });
});
