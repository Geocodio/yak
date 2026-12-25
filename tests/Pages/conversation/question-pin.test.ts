import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

const cards = (page: Page) => page.getByTestId('thread-questions');
const line = (page: Page) => page.getByTestId('answer-line');
const pin = (page: Page) => page.getByTestId('question-pin');
const scroller = (page: Page) => page.getByTestId('thread-conversation-scroller');

const short = { width: 951, height: 669 };
const tall = { width: 1440, height: 1000 };

/** A long thread that ends with the questions of another saved page. */
const openLong = (yak: Yak, name: 'live' | 'attachments' | 'clarification' = 'live', at?: string) => {
    const { question, card, composer } = savedPage(`thread/questions/${name}`).props;

    return yak.open('thread/conversation/long', (props) => Object.assign(props, { question, card, composer }), at);
};

const scrollUp = async (page: Page, pixels = 700) => {
    await scroller(page).hover({ position: { x: 100, y: 60 } });
    const top = () => scroller(page).evaluate((element) => element.scrollTop);
    const before = await top();
    await page.mouse.wheel(0, -pixels);
    await expect.poll(top).toBeLessThanOrEqual(before - pixels);
};

/** Clicks the line once it has moved into place: a click that retries on a moving button scrolls the thread itself. */
const followLine = async (page: Page) => {
    await expect(line(page)).not.toHaveAttribute('inert', /.*/);
    await line(page).evaluate((element) => Promise.all(element.getAnimations().map((animation) => animation.finished)));
    await page.getByTestId('answer-line-go').click();
};

test.describe('in a short window', () => {
    test.use({ viewport: short });

    test('the question scrolls away with the thread, and the line leads back to it', async ({ yak, page }) => {
        await openLong(yak);
        await expect(cards(page)).toBeInViewport();
        await expect(line(page)).toHaveAttribute('inert', '');

        await scrollUp(page);

        await expect(cards(page)).not.toBeInViewport();
        await expect(line(page)).not.toHaveAttribute('inert', /.*/);
        await expect(line(page)).toContainText('Yak needs your answer · 0 of 2 answered');

        await followLine(page);

        await expect(cards(page)).toBeInViewport({ ratio: 0.99 });
        await expect(line(page)).toHaveAttribute('inert', '');
        await expect(page.getByTestId('questions-form')).toBeFocused();
    });

    test('opens a question that is taller than the window at its first line, with its buttons in view', async ({ yak, page }) => {
        await openLong(yak, 'attachments');

        await expect(page.getByText('Which flow?').first()).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('questions-submit')).toBeInViewport({ ratio: 0.99 });
        await expect.poll(async () => (await cards(page).boundingBox())!.height).toBeGreaterThan(short.height);
    });

    test('a link to a question that is taller than the window opens its first line', async ({ yak, page }) => {
        await openLong(yak, 'attachments', '/threads/thread01#card-question');
        await expect(page.locator('#card-question[data-fragment-target]')).toBeVisible();

        // The scroll to a link repeats for a second while the thread settles.
        await page.clock.runFor(1500);

        await expect(page.getByTestId('questions-form').getByText('Yak needs your answer')).toBeInViewport({ ratio: 0.99 });
    });

    test('no request lies over a question at the top of the view', async ({ yak, page }) => {
        await openLong(yak, 'attachments');
        await cards(page).evaluate((element) => element.scrollIntoView({ block: 'start' }));
        await page.clock.runFor(200);

        await expect(page.getByTestId('thread-pinned-request')).toHaveAttribute('data-shown', 'false');
    });

    test('a scroll that the browser makes while the history loads does not leave the question', async ({ yak, page }) => {
        let showHistory = () => {};
        const isHistoryAllowed = new Promise<void>((resolve) => {
            showHistory = resolve;
        });
        yak.answer('GET', '/threads/thread01/events', async () => {
            await isHistoryAllowed;

            return undefined;
        });
        await openLong(yak, 'attachments');
        await expect(scroller(page)).toHaveAttribute('aria-busy', 'true');
        await expect.poll(() => scroller(page).evaluate((element) => element.scrollTop)).toBeGreaterThan(0);
        // WebKit goes back to the top by itself here.
        await scroller(page).evaluate((element) => new Promise((resolve) => {
            element.addEventListener('scroll', resolve, { once: true });
            element.scrollTop = 0;
        }));

        showHistory();

        await expect(scroller(page)).toHaveAttribute('aria-busy', 'false');
        await expect(page.getByTestId('questions-form').getByText('Yak needs your answer')).toBeInViewport({ ratio: 0.99 });
    });

    test('an older thread, whose history is stored text, shows its question too', async ({ yak, page }) => {
        const { question, card, composer } = savedPage('thread/questions/live').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { question, card, composer, isLegacy: true, legacyAnswers: [] }));

        await expect(page.getByTestId('legacy-conversation')).toBeVisible();
        await expect(page.getByTestId('questions-next')).toBeInViewport({ ratio: 0.99 });
        await expect(pin(page)).toHaveCount(0);
    });

    test('the checklist leads to the first line of a question that is taller than the window', async ({ yak, page }) => {
        const { question, card, composer } = savedPage('thread/questions/attachments').props;
        const checklist = [{ position: 1, text: 'Answer the open question', target: 'question', repo: null, threadId: 'thread01', href: '#questions', isDone: false, doneBy: null }];
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { question, card, composer, checklist }));

        await page.getByTestId('checklist-go').click();

        await expect(page.getByTestId('questions-form').getByText('Yak needs your answer')).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByText('Which flow?').first()).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('questions-form')).toBeFocused();
    });

    test('a pin holds the question in place, and the pick stays', async ({ yak, page }) => {
        await openLong(yak);
        const { x } = (await cards(page).boundingBox())!;
        await page.getByTestId('question-q1').getByRole('checkbox').first().click();
        // The closed details rail beside the thread does not pull it sideways.
        expect((await cards(page).boundingBox())!.x).toBe(x);
        await pin(page).click();
        await expect(pin(page)).toHaveText('Unpin');

        await scrollUp(page);

        await expect(cards(page)).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('questions-next')).toBeInViewport({ ratio: 0.99 });
        await expect(line(page)).toHaveAttribute('inert', '');
        await expect(page.getByTestId('question-q1').getByRole('checkbox').first()).toHaveAttribute('aria-checked', 'true');
    });

    test('the line says that the answers were not sent', async ({ yak, page }) => {
        await openLong(yak, 'attachments');
        yak.answer('POST', '/threads/thread01/clarification-answers', { status: 500, body: 'error' });
        await page.getByTestId('question-q1').getByRole('radio').first().click();
        await page.getByTestId('questions-submit').click();
        await expect(page.getByTestId('questions-error')).toBeVisible();

        await scrollUp(page, 1500);

        await expect(line(page)).toContainText('Your answers were not sent');
    });

    test('the other question cards scroll away and pin the same way', async ({ yak, page }) => {
        const { openQuestions } = savedPage('thread/conversation/question').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { openQuestions }));
        await scrollUp(page);
        await expect(line(page)).toContainText('Yak asks · Should I also change the export?');
        await followLine(page);
        await expect(page.getByTestId('open-question')).toBeInViewport({ ratio: 0.99 });

        await pin(page).click();
        await scrollUp(page);
        await expect(page.getByTestId('open-question')).toBeInViewport({ ratio: 0.99 });

        const { repositoryQuestion } = savedPage('thread/families/awaiting-repository').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { card: 'repository_question', repositoryQuestion }));
        await scrollUp(page);
        await expect(line(page)).toContainText(`Yak asks · ${repositoryQuestion.prompt}`);
        await expect(page.getByTestId('card-repository-question')).not.toBeInViewport();
    });
});

test.describe('in a tall window', () => {
    test.use({ viewport: tall });

    test('the question starts pinned with room for the thread, and scrolls along once it is unpinned', async ({ yak, page }) => {
        await openLong(yak, 'attachments');
        await scrollUp(page);
        await expect(cards(page)).toBeInViewport({ ratio: 0.99 });
        const [view, card] = [await scroller(page).boundingBox(), await cards(page).boundingBox()];
        expect(card!.height).toBeLessThan(view!.height * 0.6);

        await pin(page).click();

        await expect(cards(page)).not.toBeInViewport();
        await expect(line(page)).toContainText('Yak needs your answer · Which flow?');
        // The card that takes its place in the thread again is no news.
        await expect(page.getByTestId('thread-jump-to-newest')).toHaveCount(0);
    });

    test('a pinned question gives its room to the answers, and the note grows with its text', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 850 });
        await openLong(yak, 'clarification');
        const note = page.getByTestId('questions-note');

        await expect(cards(page)).toHaveAttribute('data-pinned', 'true');
        await expect(page.getByTestId('question-scope').getByText('Large')).toBeInViewport({ ratio: 0.99 });
        const { height } = (await note.boundingBox())!;
        expect(height).toBeLessThan(50);

        await note.fill('One\nTwo\nThree');

        await expect.poll(async () => (await note.boundingBox())!.height).toBeGreaterThan(height);
        await expect(page.getByTestId('questions-next')).toBeInViewport({ ratio: 0.99 });
    });

    test('a pinned form keeps a whole answer in view beside the question of a sub-thread, which is one scroll away', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 820 });
        const { question, card, composer } = savedPage('thread/questions/clarification').props;
        const { openQuestions } = savedPage('thread/conversation/question-from-sub-thread').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { question, card, composer, openQuestions }));

        await expect(cards(page)).toHaveAttribute('data-pinned', 'true');
        await expect(page.getByTestId('question-scope').getByRole('radio').first()).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('questions-next')).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('open-question-from')).toBeInViewport({ ratio: 0.99 });

        const other = page.getByTestId('open-question');
        await other.scrollIntoViewIfNeeded();
        await expect(other.getByTestId('open-question-option').first()).toBeInViewport({ ratio: 0.99 });
    });

    test('the last answer beside a picture can be reached, pinned and unpinned', async ({ yak, page }) => {
        await openLong(yak, 'attachments');
        const last = page.getByTestId('question-q1').getByRole('radio').last();

        await last.scrollIntoViewIfNeeded();
        await expect(last).toBeInViewport({ ratio: 0.99 });
        await pin(page).click();
        await last.scrollIntoViewIfNeeded();
        await expect(last).toBeInViewport({ ratio: 0.99 });
    });

    test('the next round of questions starts pinned again', async ({ yak, page }) => {
        await openLong(yak, 'attachments');
        yak.answer('POST', '/threads/thread01/clarification-answers', () => {
            yak.props.question = savedPage('thread/questions/live').props.question;
        });
        await pin(page).click();
        await expect(cards(page)).toHaveAttribute('data-pinned', 'false');

        await page.getByTestId('question-q1').getByRole('radio').first().click();
        await page.getByTestId('questions-submit').click();

        await expect(page.getByText('Which screens first?')).toBeVisible();
        await expect(cards(page)).toHaveAttribute('data-pinned', 'true');
    });

    for (const reducedMotion of ['no-preference', 'reduce'] as const) {
        test(`the card ${reducedMotion === 'reduce' ? 'does not move with reduced motion' : 'moves to its new place'}`, async ({ yak, page }) => {
            await page.emulateMedia({ reducedMotion });
            await openLong(yak);
            await scrollUp(page);
            await expect(cards(page)).toBeInViewport({ ratio: 0.99 });
            const isInViewAtFirst = await cards(page).evaluate((element) => new Promise<boolean>((resolve) => {
                element.querySelector<HTMLElement>('[data-testid="question-pin"]')!.click();
                requestAnimationFrame(() => resolve(element.getBoundingClientRect().top < element.closest('[data-testid="thread-conversation-scroller"]')!.getBoundingClientRect().bottom));
            }));

            // The first frame still has the card where it was, or it would flash at its new place.
            expect(isInViewAtFirst).toBe(reducedMotion === 'no-preference');
            await expect(cards(page)).not.toBeInViewport();
        });
    }
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the line leads back to the question, and there is no pin', async ({ yak, page }) => {
        await openLong(yak);
        await expect(cards(page)).toBeInViewport();
        await expect(pin(page)).toHaveCount(0);

        await scroller(page).evaluate((element) => element.scrollTo(0, 0));
        await expect(line(page)).not.toHaveAttribute('inert', /.*/);
        await followLine(page);

        await expect(cards(page)).toBeInViewport({ ratio: 0.99 });
    });
});
