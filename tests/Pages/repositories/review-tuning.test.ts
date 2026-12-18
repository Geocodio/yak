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

test.describe('the suggestions of the weekly check', () => {
    test('shows each suggestion with its scope, kind, evidence and the change as a diff', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.filters.tab = 'suggestions';
            props.tuning = { suggestions, applied: [] };
        });
        const card = page.getByTestId('suggestion-11');

        await expect(page.getByTestId('tab-suggestions')).toContainText('Suggestions (3)');
        await expect(card).toContainText('Raise the large change threshold');
        await expect(card.getByTestId('suggestion-scope')).toHaveText('Global');
        await expect(card).toContainText('Tier');
        await expect(card.getByRole('list', { name: 'Evidence' })).toContainText('finding:12');
        await expect(card.getByTestId('suggestion-diff')).toContainText('− 1000');
        await expect(card.getByTestId('suggestion-diff')).toContainText('+ 1500');
        await expect(page.getByTestId('suggestion-12').getByTestId('suggestion-scope')).toHaveText('acme/api');
        await expect(page.getByTestId('pr-review-filters')).toHaveCount(0);
    });

    test('applies a settings suggestion and dismisses another, each with one request', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.filters.tab = 'suggestions';
            props.tuning = { suggestions, applied: [] };
        });

        await page.getByTestId('suggestion-apply-11').click();
        await yak.waitForSent('POST', '/pr-reviews/suggestions/11/apply');
        await page.getByTestId('suggestion-dismiss-13').click();
        await yak.waitForSent('POST', '/pr-reviews/suggestions/13/dismiss');
    });

    test('opens a prompt suggestion in the prompt editor, and a locked path filter as a pull request', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.filters.tab = 'suggestions';
            props.tuning = { suggestions, applied: [] };
        });

        await expect(page.getByTestId('suggestion-apply-12')).toHaveAttribute('href', '/prompts/tasks-review?suggestion=12');
        await expect(page.getByTestId('suggestion-apply-13')).toHaveCount(0);
        await page.getByTestId('suggestion-open-pr-13').click();
        await yak.waitForSent('POST', '/pr-reviews/suggestions/13/open-pull-request');
    });

    test('marks the applied suggestions Helping, Worse or Measuring with the numbers before and after', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.filters.tab = 'suggestions';
            props.tuning = { suggestions: [], applied };
        });

        await expect(page.getByTestId('suggestions-empty')).toContainText('Nothing to answer');
        await expect(page.getByTestId('applied-verdict-5')).toHaveText('Helping');
        await expect(page.getByTestId('applied-verdict-6')).toHaveText('Worse');
        await expect(page.getByTestId('applied-verdict-7')).toHaveText('Measuring');
        await expect(page.getByTestId('applied-5')).toContainText('40% 👎, 3 misses');
        await expect(page.getByTestId('applied-5')).toContainText('20% 👎, 1 miss');
        await expect(page.getByTestId('applied-7')).toContainText('no thumbs, 0 misses');
    });

    test('offers the tab to an admin only', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.tuning = null;
        });

        await expect(page.getByTestId('tab-by_reviewer')).toBeVisible();
        await expect(page.getByTestId('tab-suggestions')).toHaveCount(0);
    });

    test('puts the count of waiting suggestions on PR reviews in the Operations sidebar', async ({ yak, page }) => {
        await yak.open('pr-reviews/index', (props) => {
            props.operationsPanel.tuningSuggestions = 3;
        });

        await expect(page.getByTestId('pr-reviews-suggestions-badge')).toHaveText('3');
        await expect(page.getByTestId('pr-reviews-suggestions-badge')).toHaveAccessibleName('3 new review tuning suggestions');
    });

    test('shows no badge when nothing waits', async ({ yak, page }) => {
        await yak.open('pr-reviews/index');

        await expect(page.getByTestId('pr-reviews-suggestions-badge')).toHaveCount(0);
    });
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

    test('says so when the prompt changed since the suggestion was made', async ({ yak, page }) => {
        await yak.open('prompts/index', (props) => {
            props.suggestion = { id: 12, title: 'Stop flagging style nits', why: 'Noise.', content: null };
        });

        await expect(page.getByTestId('prompt-suggestion')).toContainText('apply the edit by hand');
    });

    test('shows nothing when the editor is opened on its own', async ({ yak, page }) => {
        await yak.open('prompts/index');

        await expect(page.getByTestId('prompt-suggestion')).toHaveCount(0);
    });
});
