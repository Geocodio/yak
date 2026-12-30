import { readFileSync } from 'node:fs';
import type { Locator } from 'playwright/test';
import type { QuestionAttachmentData, QuestionData } from '../../../resources/js/types/tasks.ts';
import { expect, test, type Yak } from '../support/yak.ts';

const LONG_QUESTION = "Who needs a second reviewer before a pull request opens? The check is off today unless a repository turns it on. A risky change is one that touches an area listed in the repository's risk profile.";
const LONG_OPTIONS = [
    ['Read access, risky changes (Recommended)', 'On for every repository. People with only read access need a reviewer for risky changes, and for every change when the repository has no risk list. Support must have read, not write, access.'],
    ['Read access, every change', 'On for every repository. People with only read access need a reviewer for each pull request, even for a small text fix.'],
    ['Some writers too', 'Choose this if support has write access. The app also needs to know who the engineers are, for example from a team, and everyone else needs a reviewer for risky changes.'],
    ['Keep it per repository', 'The check stays off until a repository turns it on in its config file. A repository that forgets this has no check.'],
].map(([label, description]) => ({ label, description, attachments: [], previewHtml: null }));

const answers = '/threads/thread01/clarification-answers';
/** Leaves the second question of the live page alone. */
const keepWidthQuestion = (props: { question: { questions: unknown[] } | null }): void => {
    props.question!.questions = [props.question!.questions[1]];
};
const form = (page: import('playwright/test').Page) => page.getByTestId('questions-form');

const context = (page: import('playwright/test').Page) => page.getByTestId('question-context');

test.describe("Yak's questions", () => {
    test('shows the form with its footer, answers some questions, skips one, uses Other and the note, and sends', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
            yak.props.card = null;
        });

        await expect(form(page)).toContainText('Your answers are sent as your next message.');
        await page.getByTestId('question-scope').getByText('Small').click();
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await page.getByTestId('questions-next').click();
        await page.getByTestId('question-data').getByText('Other').click();
        await page.getByTestId('question-data-other').fill('Use staging');
        await page.getByTestId('questions-note').fill('Thanks');
        await page.getByTestId('questions-next').click();
        await expect(form(page).getByText('2 of 3 answered')).toBeVisible();
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({
            answers: { scope: { choices: ['Small'], other: null }, data: { choices: [], other: 'Use staging' }, demo: { choices: [], other: null } },
            note: 'Thanks',
        });
        await expect(form(page)).toHaveCount(0);
    });

    test.describe('on a small phone', () => {
        test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

        test('keeps the composer on screen with the form open, and its Send button once the field is tapped', async ({ yak, page }) => {
            await yak.open('thread/questions/clarification');
            await expect(form(page)).toBeVisible();

            await page.getByTestId('thread-composer-input').click();
            await expect(page.getByTestId('thread-send')).toBeVisible();
            for (const testId of ['thread-composer', 'thread-composer-input', 'thread-send']) {
                await expect(page.getByTestId(testId)).toBeInViewport({ ratio: 1 });
            }
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1)).toBe(true);
        });
    });
});

test.describe("Claude's live question", () => {
    test('shows a stepper through the questions, keeps earlier answers and takes the keyboard focus along', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await expect(page.getByTestId('questions-live')).toContainText('Yak needs your answer');
        await expect(page.getByTestId('questions-note')).toHaveCount(0);
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await expect(page.getByTestId('questions-stepper')).toBeVisible();
        await expect(page.getByTestId('question-q2')).toBeHidden();
        await expect(page.getByTestId('questions-back')).toHaveCount(0);

        await page.getByTestId('question-q1').getByRole('checkbox').first().click();
        await page.getByTestId('questions-next').click();
        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('question-q1')).toBeHidden();
        await expect(page.getByTestId('questions-next')).toHaveCount(0);
        await expect(page.locator('#question-q2-label')).toBeFocused();

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('questions-back').click();
        await expect(page.locator('#question-q1-label')).toBeFocused();
        await page.getByTestId('questions-step-q1').click();
        await expect(page.getByTestId('question-q1').getByRole('checkbox').first()).toHaveAttribute('aria-checked', 'true');
        await page.getByTestId('questions-next').click();
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({
            answers: { q1: { choices: ['Contacts'], other: null }, q2: { choices: ['Desktop'], other: null } },
            note: '',
        });
    });

    test('draws no outline around the title it moves the keyboard focus to', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await page.getByTestId('question-q1').getByRole('checkbox').first().press('Space');
        await page.getByTestId('questions-next').press('Enter');

        const title = page.locator('#question-q2-label');
        await expect(title).toBeFocused();
        await expect(title).toHaveCSS('box-shadow', 'none');
        await expect(title).toHaveCSS('outline-style', 'none');
    });

    test('goes to the question from the checklist', async ({ yak, page }) => {
        await yak.open('thread/questions/live', (props) => {
            props.checklist = [{ position: 1, text: 'Answer the open question', target: 'question', repo: null, threadId: 'thread01', href: '#questions', isDone: false, doneBy: null }];
        });
        await page.getByTestId('checklist-go').click();

        await expect(form(page)).toBeInViewport();
        await expect.poll(() => form(page).evaluate((card) => card.contains(document.activeElement))).toBe(true);
    });

    test('keeps the reply box to one line while the question is open, until the person uses it', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await expect(page.getByTestId('thread-composer')).toHaveAttribute('data-collapsed', 'true');
        await expect(page.getByTestId('thread-stop')).toBeVisible();

        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('thread-composer')).toHaveAttribute('data-collapsed', 'false');
        await expect(page.getByTestId('thread-send')).toBeVisible();

        await page.getByTestId('questions-form').getByText('Yak needs your answer').click();
        await expect(page.getByTestId('thread-composer')).toHaveAttribute('data-collapsed', 'true');
    });

    test('keeps the answers and says why when they cannot be sent', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        yak.answer('POST', answers, { status: 500, body: 'no' });
        await page.getByTestId('question-q2').getByRole('radio').first().click();

        await page.getByTestId('questions-submit').click();

        await expect(page.getByTestId('questions-error')).toContainText('Your answers could not be sent');
        await expect(page.getByTestId('questions-submit')).toHaveText('Try again');
        await expect(page.getByTestId('question-q2').getByRole('radio').first()).toHaveAttribute('aria-checked', 'true');
    });

    test('shows a single question without a stepper or a count, and no text beside the buttons', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);

        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('questions-stepper')).toHaveCount(0);
        await expect(page.getByTestId('questions-next')).toHaveCount(0);
        await expect(form(page).getByText(/\d+ of \d+ answered/)).toHaveCount(0);
        await expect(form(page)).not.toContainText('The time limit pauses');
    });

    test('sends an optional note with the picked answer, and the note follows a changed pick', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        await expect(page.getByTestId('question-q2-add-note')).toHaveCount(0);

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('question-q2-add-note').click();
        await page.getByTestId('question-q2-note').fill('But keep it narrow on phones');
        await page.getByTestId('question-q2').getByRole('radio').nth(1).click();
        await expect(page.getByTestId('question-q2-note')).toHaveValue('But keep it narrow on phones');
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Laptop'], other: 'But keep it narrow on phones' });
    });

    test('offers the note on every picked option and keeps it on the one it was opened on', async ({ yak, page }) => {
        await yak.open('thread/questions/live', (props: { question: { questions: unknown[] } | null }) => {
            props.question!.questions = [props.question!.questions[0]];
        });
        const question = page.getByTestId('question-q1');

        await question.getByRole('checkbox', { name: 'Contacts' }).click();
        await question.getByRole('checkbox', { name: 'Deals' }).click();
        await expect(question.getByTestId('question-q1-add-note')).toHaveCount(2);

        await question.getByTestId('question-q1-add-note').first().click();
        await expect(question.getByTestId('question-q1-add-note')).toHaveCount(0);
        await expect(question.getByRole('checkbox', { name: 'Contacts' }).locator('..').getByTestId('question-q1-note')).toBeVisible();
        await page.getByTestId('question-q1-note').fill('Only active ones');
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q1).toEqual({ choices: ['Contacts', 'Deals'], other: 'Only active ones' });
    });

    test('drops a removed note from the answer', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.getByTestId('question-q2-add-note').click();
        await page.getByTestId('question-q2-note').fill('Never mind');
        await page.getByTestId('question-q2-remove-note').click();
        await expect(page.getByTestId('question-q2-note')).toHaveCount(0);
        await page.getByTestId('questions-submit').click();

        expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Desktop'], other: null });
    });

    test('leads to a question that was jumped over before the answers can be sent', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification');

        await page.getByTestId('questions-step-demo').click();
        await expect(page.getByTestId('questions-submit')).toHaveCount(0);
        await page.getByTestId('questions-next').click();
        await expect(page.getByTestId('question-data')).toBeVisible();
        await page.getByTestId('questions-next').click();

        await expect(page.getByTestId('question-demo')).toBeVisible();
        await expect(page.getByTestId('questions-submit')).toBeDisabled();
    });

    test('does not send on a double click on Next', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        await page.getByTestId('question-q1').getByRole('checkbox').first().click();

        // The mouse stays in place, as a person's does, so the second click lands on Send answers.
        await page.getByTestId('questions-next').scrollIntoViewIfNeeded();
        const box = (await page.getByTestId('questions-next').boundingBox())!;
        await page.mouse.dblclick(box.x + box.width - 20, box.y + box.height / 2);

        await expect(page.getByTestId('question-q2')).toBeVisible();
        await expect(page.getByTestId('questions-submit')).toBeEnabled();
        expect(yak.sent.filter((sent) => sent.path === answers)).toEqual([]);
    });

    for (const key of ['Meta+Enter', 'Control+Enter']) {
        test(`sends the answers with ${key}, also from the note`, async ({ yak, page }) => {
            await yak.open('thread/questions/live', keepWidthQuestion);
            await page.getByTestId('question-q2').getByRole('radio').first().click();
            await page.getByTestId('question-q2-add-note').click();
            await page.getByTestId('question-q2-note').fill('Only on wide screens');

            await page.keyboard.press(key);

            expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Desktop'], other: 'Only on wide screens' });
        });
    }

    test('goes to the next question with Cmd+Enter, and sends only from the last one with an answer', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        // A click on a part of the card that takes no focus itself.
        await page.locator('#questions-title').click();
        // A held key repeats: it moves one question, and does not run on to Send answers.
        await page.keyboard.down('Meta');
        await page.keyboard.down('Enter');
        await page.keyboard.down('Enter');
        await page.keyboard.up('Enter');
        await page.keyboard.up('Meta');
        await expect(page.getByTestId('question-q2')).toBeVisible();

        await page.keyboard.press('Meta+Enter');
        await expect(page.getByTestId('questions-submit')).toBeDisabled();
        expect(yak.sent.filter((sent) => sent.path === answers)).toEqual([]);

        await page.getByTestId('question-q2').getByRole('radio').first().click();
        await page.keyboard.press('Meta+Enter');
        expect((await yak.waitForSent('POST', answers)).body.answers.q2).toEqual({ choices: ['Desktop'], other: null });
    });

    test('does not send with Cmd+Enter from a picture at full size', async ({ yak, page }) => {
        yak.answer('GET', /^\/files\/.+/, () => ({ body: '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"/>', contentType: 'image/svg+xml' }));
        await yak.open('thread/questions/attachments', (props) => {
            props.question!.questions = [props.question!.questions[0]];
        });
        await page.getByTestId('question-q1').getByRole('radio').first().click();
        await context(page).getByTestId('question-picture-open').click();
        await expect(page.getByTestId('media-lightbox')).toBeVisible();

        await page.getByTestId('media-lightbox').press('Meta+Enter');
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);

        await expect(page.getByTestId('questions-submit')).toBeEnabled();
        expect(yak.sent.filter((sent) => sent.path === answers)).toEqual([]);
    });

    test('cancels the questions', async ({ yak, page }) => {
        await yak.open('thread/questions/live');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
        });

        await page.getByTestId('questions-cancel').click();

        expect((await yak.waitForSent('POST', answers)).body).toEqual({ cancel: true });
        await expect(form(page)).toHaveCount(0);
    });

    test('keeps the answers while offline and sends them on the next try', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        yak.answer('POST', answers, () => {
            yak.props.question = null;
        });
        await page.route(`**${answers}`, (route) => route.abort('internetdisconnected'));
        await page.getByTestId('question-q2').getByRole('radio').first().click();

        await page.getByTestId('questions-submit').click();
        await expect(page.getByTestId('questions-error')).toContainText('You are offline. Your answers are kept here.');
        await expect(page.getByTestId('questions-submit')).toHaveText('Try again');

        await page.unroute(`**${answers}`);
        await page.getByTestId('questions-submit').click();
        expect((await yak.waitForSent('POST', answers)).body.answers).toEqual({ q2: { choices: ['Desktop'], other: null } });
        await expect(form(page)).toHaveCount(0);
    });

    test('says that the cancel failed, and keeps Send for the answers', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        yak.answer('POST', answers, { status: 500, body: 'no' });
        await page.getByTestId('question-q2').getByRole('radio').first().click();

        await page.getByTestId('questions-cancel').click();

        await expect(page.getByTestId('questions-error')).toHaveText('The questions could not be cancelled. Try again.');
        await expect(page.getByTestId('questions-submit')).toHaveText('Send answers');
        await page.getByTestId('questions-cancel').click();
        expect((await yak.waitForSent('POST', answers, 2)).body).toEqual({ cancel: true });
    });

    test('shows the cancel in the conversation, with the questions as not answered', async ({ yak, page }) => {
        await yak.open('thread/questions/cancelled');

        await expect(page.getByText("cancelled Yak's questions")).toBeVisible();
        await expect(page.getByTestId('answered-question').first()).toContainText('Not answered');
        await expect(form(page)).toHaveCount(0);
    });

    test('shows the files of an answer as a queued message when Claude cannot take them now', async ({ yak, page }) => {
        await yak.open('thread/questions/live', keepWidthQuestion);
        yak.answer('POST', '/threads/thread01/messages', () => {
            yak.props.queuedMessages = [{ id: 1, text: '[Image #1]  laptop', mode: 'queue', source: 'thread', sourceLabel: null, authorName: 'Jane Cooper', sentAt: '2026-03-02T09:30:00+00:00', canSteer: false, canSwitch: false, canRemove: true, canEditText: true, canRaise: false, attachments: [{ id: 1, name: 'shot.png', reference: 'Image #1', url: '/files/1', mimeType: 'image/png', size: 100, isImage: true, previewKind: 'image', downloadUrl: '/files/1' }], author: null, position: 1 }];

            return { json: { status: 'queued', notice: 'Your files go to Yak with the next message.' } };
        });

        await page.getByTestId('attachment-input').setInputFiles({ name: 'shot.png', mimeType: 'image/png', buffer: Buffer.from('png') });
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);
        await page.getByTestId('thread-composer-input').pressSequentially(' laptop');
        await expect(page.getByTestId('thread-composer-input')).toHaveValue('[Image #1]  laptop');
        await page.getByTestId('thread-send').click();

        await expect(page.getByText('Your files go to Yak with the next message.')).toBeVisible();
        await expect(page.getByTestId('queued-message-1')).toContainText('laptop');
        await expect(page.getByTestId('queued-messages-label')).toHaveText('Queued');
        await expect(page.getByTestId('queued-message-1').locator('[aria-label="1 attached"]')).toBeVisible();
    });
});

test.describe('what Claude attaches to a question', () => {
    test.beforeEach(async ({ yak }) => {
        yak.answer('GET', /^\/files\/.+/, (sent) => (sent.path.endsWith('/raw') ? { body: '<!doctype html><p>Mockup</p>', contentType: 'text/html' } : { headers: { 'content-type': 'image/svg+xml' }, body: '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"><rect width="40" height="30"/></svg>', contentType: 'image/svg+xml' }));
    });

    test('shows the picture beside the answers and opens it at full size', async ({ yak, page }) => {
        await yak.open('thread/questions/attachments');
        await expect(page.getByTestId('question-context').locator('img[alt="Flow today"]')).toBeVisible();
        await expect(context(page).getByTestId('question-picture')).toHaveAttribute('data-state', 'shown');
        await expect(page.getByText('![Flow today]')).toHaveCount(0);

        await context(page).getByTestId('question-picture-zoom').click();
        await expect(page.getByTestId('media-lightbox').locator('img[alt="Flow today"]')).toBeVisible();
        await page.keyboard.press('Escape');

        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
        await expect(page.getByTestId('questions-form')).toBeVisible();
    });

    for (const [width, height] of [[1280, 720], [1440, 900], [1728, 1000]]) {
        test(`shows a long question with its picture without a scroll at ${width} by ${height}`, async ({ yak, page }) => {
            await page.setViewportSize({ width, height });
            const notes = readFileSync('public/yak-notes.js', 'utf8');
            yak.answer('GET', '/files/page/raw', { body: `<!doctype html><script>${notes}</script><body style="margin:0"><div style="height:1100px">Flow</div><p id="end">End</p>`, contentType: 'text/html' });
            await yak.open('thread/questions/attachments', (props) => {
                props.setup = null;
                const question = props.question!.questions[0];
                question.question = LONG_QUESTION;
                question.context = [{ id: 'page', name: 'flow.html', alt: 'Proposed flow', kind: 'report', url: '/files/page', rawUrl: '/files/page/raw' }];
                question.options = LONG_OPTIONS;
            });

            await expect(context(page).getByTestId('question-picture')).toHaveAttribute('data-state', 'shown');
            if (height > 800) {
                await page.getByTestId('question-pin').click();
            }
            for (const row of await page.getByTestId('question-q1').getByRole('radio').all()) {
                await expect(row).toBeInViewport({ ratio: 1 });
            }
            await expect(page.getByTestId('questions-submit')).toBeInViewport({ ratio: 1 });
            // The end of the page inside the frame shows too: the page is scaled to its box.
            await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#end')).toBeInViewport({ ratio: 0.99 });
        });
    }

    /** Opens a question whose picture is this shared page, and gives the height of the window that it is drawn in. `before` runs before the notes script. */
    const openWithPage = async (yak: Yak, page: import('playwright/test').Page, body: string, before = '') => {
        await page.setViewportSize({ width: 1440, height: 900 });
        yak.answer('GET', '/files/page/raw', { body: `<!doctype html>${before}<script>${readFileSync('public/yak-notes.js', 'utf8')}</script>${body}`, contentType: 'text/html' });
        await yak.open('thread/questions/attachments', (props) => {
            props.question!.questions[0].context = [{ id: 'page', name: 'flow.html', alt: 'Proposed flow', kind: 'report', url: '/files/page', rawUrl: '/files/page/raw' }];
        });
        await expect(context(page).getByTestId('question-picture')).toHaveAttribute('data-state', 'shown');
        // Pinned, the card has half of the thread; unpinned, the picture gets all the height.
        await page.getByTestId('question-pin').click();

        return () => page.frameLocator('[data-testid="question-context"] iframe').locator('body').evaluate(() => window.innerHeight);
    };

    test('opens with the picture beside the answers in view in a window as low as a phone on its side', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 440 });
        await yak.open('thread/questions/attachments');
        const picture = context(page).getByTestId('question-picture');
        await expect(picture).toHaveAttribute('data-state', 'shown');
        // The footer of the card covers the end of it until the person scrolls.
        await expect(picture).toBeInViewport({ ratio: 0.6 });

        // In a narrow card the picture stands above the answers, as wide as they are.
        await page.setViewportSize({ width: 956, height: 440 });
        const widthOf = async (element: Locator) => (await element.boundingBox())?.width ?? 0;
        await expect.poll(async () => (await widthOf(page.getByTestId('questions-form'))) - (await widthOf(picture))).toBeLessThan(40);
    });

    test('opens a shared page at full size, and downloads the page itself', async ({ yak, page }) => {
        await openWithPage(yak, page, '<h1>Proposed flow</h1>');

        await context(page).getByTestId('question-picture-open').click();

        const frame = page.getByTestId('media-lightbox-page');
        await expect(frame).toHaveAttribute('sandbox', 'allow-scripts');
        await expect(frame.contentFrame().getByRole('heading', { name: 'Proposed flow' })).toBeVisible();
        await expect(page.getByTestId('media-lightbox-download')).toHaveAttribute('href', '/files/page/raw?download=1');
    });

    test('fits a shared page when its box changes by less than a pixel while the page reports its height', async ({ yak, page }) => {
        // Such a change calls the observer with the same whole pixels. Here it comes in every task after the report, so one falls right before the new height is drawn.
        await page.addInitScript(() => {
            // A slow computer: React finds its time slice used up after every step, so other tasks run between a new state and its drawing.
            const now = performance.now.bind(performance);
            let lost = 0;
            performance.now = () => now() + (lost += 6);
            const Original = window.ResizeObserver;
            let resizeBox: (() => void) | null = null;
            window.ResizeObserver = class extends Original {
                constructor(callback: ResizeObserverCallback) {
                    super((entries, observer) => {
                        if (entries.some((entry) => entry.target.parentElement?.dataset.testid === 'question-picture')) {
                            resizeBox = () => callback(entries, observer);
                        }
                        callback(entries, observer);
                    });
                }
            };
            window.addEventListener('message', (event) => {
                if (event.data?.type !== 'yak.notes.scroll') {
                    return;
                }
                const { port1, port2 } = new MessageChannel();
                let left = 300;
                port1.onmessage = () => {
                    resizeBox?.();
                    left -= 1;
                    if (left > 0) {
                        port2.postMessage(null);
                    }
                };
                port2.postMessage(null);
            });
        });
        await openWithPage(yak, page, '<body style="margin:0"><div style="height:1100px">Flow</div><p id="end">End</p>');

        await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#end')).toBeInViewport({ ratio: 0.99 });
    });

    test('does not shrink a shared page that is as tall as its window', async ({ yak, page }) => {
        const windowHeight = await openWithPage(yak, page, '<body style="min-height: 100vh; margin: 16px"><p>Flow</p>');
        // How much taller the page is laid out than its box at desktop width: the margins of 32 px once, not once per report.
        const excess = async () => (await windowHeight()) - (await context(page).getByTestId('question-picture').evaluate((element) => (element.clientHeight * 800) / element.clientWidth));

        // The page reports on every resize; each report must leave the size alone.
        for (const width of [1441, 1440, 1442, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await expect.poll(excess).toBeGreaterThan(30);
        }

        await expect.poll(excess).toBeLessThan(36);
    });

    test('shows all of a shared page that draws its content late', async ({ yak, page }) => {
        await openWithPage(yak, page, `<body style="margin:0"><div id="late"></div><script>
            addEventListener('load', () => setTimeout(() => { late.innerHTML = '<div style="height:1100px">Flow</div><p id="end">End</p>'; }, 400));
        </script>`);

        await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#end')).toBeInViewport({ ratio: 0.99 });
    });

    test('shows all of a shared page that draws more while its frame grows', async ({ yak, page }) => {
        // This script stands before the one that reports the height, so the chart is there when the taller frame is reported.
        await openWithPage(yak, page, '<body style="margin:0"><div id="flow">Flow</div><div id="late"></div>', `<script>
            addEventListener('message', (event) => { if (event.data === 'draw') { flow.style.height = '900px'; } });
            addEventListener('resize', () => { if (flow.style.height !== '') { late.innerHTML = '<div style="height:350px">Chart</div><p id="end">End</p>'; } });
        </script>`);
        // The page draws once the card stands still, so no other resize measures it again.
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'false');
        const card = context(page).getByTestId('question-picture');
        let width = -1;
        await expect.poll(async () => width === (width = (await card.boundingBox())!.width), { intervals: [150] }).toBe(true);
        await card.locator('iframe').evaluate((frame: HTMLIFrameElement) => frame.contentWindow!.postMessage('draw', '*'));

        await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#end')).toBeInViewport({ ratio: 0.99 });
    });

    test('shows the last row of a shared page that keeps adding rows', async ({ yak, page }) => {
        await openWithPage(yak, page, `<body style="margin:0"><script>
            let count = 0;
            const timer = setInterval(() => {
                document.body.insertAdjacentHTML('beforeend', '<div style="height:60px" id="row' + (++count) + '">Row</div>');
                if (count === 22) clearInterval(timer);
            }, 30);
        </script>`);

        await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#row22')).toBeInViewport({ ratio: 0.99 });
    });

    test('shows all of a shared page whose own picture loads late', async ({ yak, page }) => {
        yak.answer('GET', '/files/tall.svg', async () => {
            await new Promise((resolve) => setTimeout(resolve, 400));

            return { headers: { 'content-type': 'image/svg+xml' }, body: '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="1100"><rect width="100" height="1100"/></svg>', contentType: 'image/svg+xml' };
        });
        await openWithPage(yak, page, '<body style="margin:0"><img src="/files/tall.svg" alt="" style="display:block"><p id="end">End</p>');

        await expect(page.frameLocator('[data-testid="question-context"] iframe').locator('#end')).toBeInViewport({ ratio: 0.99 });
    });

    test('goes through several pictures, and says when one is gone', async ({ yak, page }) => {
        await yak.open('thread/questions/attachments', (props) => {
            const context = props.question!.questions[0].context;
            context.push({ ...context[0], id: 'gone', alt: 'Flow later', missing: true });
        });

        await page.getByTestId('question-picture-2').click();
        await expect(context(page).getByTestId('question-picture')).toContainText('This picture is not available');
        await expect(context(page).getByTestId('question-picture-open')).toHaveCount(0);
        await page.getByTestId('question-picture-1').click();
        await expect(context(page).getByTestId('question-picture')).toHaveAttribute('data-state', 'shown');
    });

    test('says when a picture does not load', async ({ yak, page }) => {
        yak.answer('GET', /^\/files\/[^/]+$/, { status: 500, body: '' });
        await yak.open('thread/questions/attachments');

        await expect(context(page).getByTestId('question-picture')).toContainText('This picture is not available');
    });

    test('folds the overview while the question needs its room, and brings it back after the answer', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await yak.open('thread/questions/attachments');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
        });
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'false');

        await page.getByTestId('question-q1').getByRole('radio').first().click();
        await page.getByTestId('questions-submit').click();

        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'true');
    });

    test('keeps the overview folded when a view beside the question closes, and brings it back after the answer', async ({ yak, page }) => {
        const sidebar = page.getByTestId('thread-sidebar');
        const closeView = () => page.getByTestId('thread-dock-close').click();
        await yak.open('thread/questions/attachments', undefined, '/threads/thread01#panel=preview');
        yak.answer('POST', answers, () => {
            yak.props.question = null;
        });
        await expect(page.getByTestId('preview-panel')).toBeVisible();

        await closeView();
        await expect(page.getByTestId('preview-panel')).toBeHidden();
        await expect(sidebar).toHaveAttribute('data-open', 'false');
        await expect.poll(async () => (await form(page).boundingBox())?.width).toBeGreaterThan(800);

        // A view that opens and closes while the question waits changes nothing.
        await page.getByTestId('thread-dock-toggle-preview').click();
        await expect(page.getByTestId('preview-panel')).toBeVisible();
        await closeView();
        await expect(page.getByTestId('preview-panel')).toBeHidden();
        await expect(sidebar).toHaveAttribute('data-open', 'false');

        await page.getByTestId('question-q1').getByRole('radio').first().click();
        await page.getByTestId('questions-submit').click();
        await expect(sidebar).toHaveAttribute('data-open', 'true');
    });

    test("shows the options with a file as cards, in Claude's order", async ({ yak, page }) => {
        await yak.open('thread/questions/attachments');

        await expect(page.getByTestId('question-option-card')).toHaveCount(2);
        await expect(page.locator('[data-testid="question-option-card"] iframe[sandbox="allow-scripts"]')).toBeVisible();
        await expect(page.locator('[data-testid="question-option-card"] img[alt="Charlie chart"]')).toBeVisible();
        const labels = await page.getByTestId('question-q1').getByRole('radio').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).innerText.trim().split('\n')[0]));
        expect(labels).toEqual(['Alpha', 'Bravo', 'Charlie', 'Other']);
    });
});

test.describe('the options at full size', () => {
    const notes = readFileSync('public/yak-notes.js', 'utf8');
    const viewer = (page: import('playwright/test').Page) => page.getByTestId('option-viewer');
    const shown = (page: import('playwright/test').Page) => page.getByTestId('option-viewer-name');
    const frameOf = (page: import('playwright/test').Page, name: string) => page.frameLocator(`iframe[data-testid="option-viewer-page"][title="${name}"]`);
    const report = (id: string, alt: string) => ({ id, name: `${id}.html`, alt, kind: 'report' as QuestionAttachmentData['kind'], url: `/files/${id}`, rawUrl: `/files/${id}/raw` });
    const LABELS = ['Two columns (Recommended)', 'Columns with bars', 'Second line'];

    /** Three options with a tall page each, and one without a picture. */
    const openQuestion = async (yak: Yak, change: (question: QuestionData) => void = () => undefined) => {
        yak.answer('GET', /^\/files\/.+\/raw$/, (sent) => ({ body: `<!doctype html><meta name="viewport" content="width=device-width"><script>${notes}</script><body style="margin:0;font-family:sans-serif"><h1>${sent.path.split('/')[2]}</h1><div style="height:3000px;background:linear-gradient(#fff,#9bc)"></div>`, contentType: 'text/html' }));
        await yak.open('thread/questions/attachments', (props) => {
            const question = props.question!.questions[0];
            question.question = 'Which layout should the account menu use?';
            question.context = [];
            question.options = [...LABELS.map((label, index) => ({ label, description: `What option ${index + 1} does.`, previewHtml: null, attachments: [report(`page${index + 1}`, `Mockup ${index + 1}`)] })), { label: 'Keep it', description: 'Nothing changes.', previewHtml: null, attachments: [] }];
            change(question);
        });
    };
    const openFrom = (page: import('playwright/test').Page, position: number) => page.getByTestId('question-option-pictures').nth(position).getByTestId('question-picture-open').click();

    test('opens on the option of the picture, turns with the names and the arrow keys, and picks', async ({ yak, page }) => {
        await openQuestion(yak);
        await openFrom(page, 1);
        await expect(shown(page)).toHaveText('Columns with bars');
        await expect(frameOf(page, 'Mockup 2').getByRole('heading')).toBeInViewport();

        await viewer(page).press('ArrowLeft');
        await expect(shown(page)).toHaveText('Two columnsRecommended');
        await expect(frameOf(page, 'Mockup 1').getByRole('heading')).toBeInViewport();
        await viewer(page).press('ArrowLeft');
        await expect(shown(page)).toHaveText('Two columnsRecommended');

        await page.getByTestId('option-viewer-tab').filter({ hasText: 'Keep it' }).click();
        await page.keyboard.press('ArrowLeft');
        await expect(page.getByTestId('option-viewer-tab').and(page.locator(':focus'))).toHaveCount(0);
        await page.getByTestId('option-viewer-tab').filter({ hasText: 'Keep it' }).click();
        await expect(viewer(page).getByText('No picture for this option')).toBeInViewport();
        await expect(page.getByTestId('option-viewer-download')).toHaveCount(0);

        await page.getByTestId('option-viewer-tab').filter({ hasText: 'Second line' }).click();
        await expect(page.getByTestId('option-viewer-download')).toHaveAttribute('href', '/files/page3/raw?download=1');
        await page.getByTestId('option-viewer-pick').click();
        await expect(viewer(page)).toHaveCount(0);
        await expect(page.getByRole('radio', { name: /Second line/ })).toBeChecked();

        await page.getByTestId('questions-submit').click();
        expect((await yak.waitForSent('POST', answers)).body.answers.q1).toEqual({ choices: ['Second line'], other: null });
    });

    test('shows the same spot of the next design, also after the keys went to the page', async ({ yak, page }) => {
        await openQuestion(yak);
        await openFrom(page, 0);
        const placeOf = (name: string) => frameOf(page, name).locator('body').evaluate(() => window.scrollY);
        await frameOf(page, 'Mockup 1').locator('body').click();
        await page.mouse.wheel(0, 700);
        await expect.poll(() => placeOf('Mockup 1')).toBeGreaterThanOrEqual(700);
        const place = await placeOf('Mockup 1');

        await page.keyboard.press('ArrowRight');

        await expect(shown(page)).toHaveText('Columns with bars');
        await expect.poll(() => placeOf('Mockup 2')).toBe(place);
        await page.keyboard.press('ArrowRight');
        await expect(shown(page)).toHaveText('Second line');
        await page.keyboard.press('ArrowLeft');
        await expect(shown(page)).toHaveText('Columns with bars');
        await frameOf(page, 'Mockup 2').locator('body').click();
        await page.keyboard.press('Escape');
        await expect(viewer(page)).toHaveCount(0);
    });

    test('stays open to pick more when a question takes several answers', async ({ yak, page }) => {
        await openQuestion(yak, (question) => {
            question.multiSelect = true;
        });
        await openFrom(page, 0);
        await page.getByTestId('option-viewer-pick').click();
        await expect(page.getByTestId('option-viewer-pick')).toHaveText('Picked');
        await viewer(page).press('ArrowRight');
        await page.getByTestId('option-viewer-pick').click();
        await expect(page.getByTestId('option-viewer-tab').getByLabel('Picked')).toHaveCount(2);

        await page.keyboard.press('Escape');

        await expect(page.getByRole('checkbox', { checked: true })).toHaveCount(2);
    });

    test('says that a picture is missing or does not load, and shows a wide image at its own size on a press', async ({ yak, page }) => {
        yak.answer('GET', '/files/wide', { body: '<svg xmlns="http://www.w3.org/2000/svg" width="3000" height="1500"><rect width="3000" height="1500" fill="#9bc"/></svg>', contentType: 'image/svg+xml' });
        yak.answer('GET', '/files/broken', { status: 404, body: '' });
        const image = (id: string) => ({ ...report(id, id), kind: 'image' as const });
        await openQuestion(yak, (question) => {
            question.options[0].attachments = [image('wide')];
            question.options[1].attachments = [image('broken')];
            question.options[2].attachments = [{ ...image('gone'), missing: true }];
        });
        await openFrom(page, 0);
        const widthOf = async () => Math.round((await viewer(page).getByRole('img', { name: 'wide' }).boundingBox())!.width);
        await expect.poll(widthOf).toBe(page.viewportSize()!.width);
        await viewer(page).getByRole('button', { name: 'Show at actual size' }).click();
        await expect.poll(widthOf).toBe(3000);

        for (let turn = 0; turn < 2; turn++) {
            await viewer(page).press('ArrowRight');
            await expect(page.getByTestId('option-viewer-slide').nth(turn + 1).getByText('This picture is not available')).toBeInViewport();
        }
        await expect(page.getByTestId('option-viewer-pick')).toBeEnabled();
    });

    test('says that a page is not available in place of the error page of the server', async ({ yak, page }) => {
        await openQuestion(yak);
        yak.answer('GET', '/files/page2/raw', { status: 404, body: '<h1>Not found</h1>', contentType: 'text/html' });
        await openFrom(page, 0);
        await expect(frameOf(page, 'Mockup 1').getByRole('heading')).toBeInViewport();
        await viewer(page).press('ArrowRight');

        await expect(page.getByTestId('option-viewer-slide').nth(1).getByText('This picture is not available')).toBeInViewport();
        await expect(page.getByTestId('option-viewer-slide').first().getByText('This picture is not available')).toHaveCount(0);
    });

    test('keeps the arrow keys working after a click in an image, also when a swipe turns to the next option', async ({ yak, page }) => {
        yak.answer('GET', /^\/files\/wide\d$/, { body: '<svg xmlns="http://www.w3.org/2000/svg" width="3000" height="1500"><rect width="3000" height="1500" fill="#9bc"/></svg>', contentType: 'image/svg+xml' });
        await openQuestion(yak, (question) => {
            question.options.slice(0, 3).forEach((option, index) => {
                option.attachments = [{ ...report(`wide${index}`, `Wide ${index}`), kind: 'image' }];
            });
        });
        const clickImage = (position: number) => page.getByTestId('option-viewer-slide').nth(position).getByRole('button', { name: 'Show at actual size' }).click();
        await openFrom(page, 0);

        await clickImage(0);
        await page.keyboard.press('ArrowRight');
        await expect(shown(page)).toHaveText('Columns with bars');
        await page.keyboard.press('ArrowRight');
        await expect(shown(page)).toHaveText('Second line');

        await clickImage(2);
        // A trackpad moves the track itself.
        await page.getByTestId('option-viewer-track').evaluate((track) => track.scrollTo({ left: track.clientWidth }));
        await expect(shown(page)).toHaveText('Columns with bars');
        await page.keyboard.press('ArrowLeft');
        await expect(shown(page)).toHaveText('Two columnsRecommended');
    });

    test('lets a swipe leave the last option when the width of the screen is not a whole pixel', async ({ yak, page }) => {
        await openQuestion(yak);
        // Display scaling gives such widths. The offset of the fourth option is then more than a pixel away from three rounded widths.
        await page.addStyleTag({ content: '[data-testid="option-viewer"] { width: 1000.6px !important; }' });
        await openFrom(page, 0);
        await page.getByTestId('option-viewer-tab').filter({ hasText: 'Keep it' }).click();
        await expect(viewer(page).getByText('No picture for this option')).toBeInViewport();

        await page.getByTestId('option-viewer-track').evaluate((track) => track.scrollTo({ left: 2 * 1000.6 }));

        await expect(shown(page)).toHaveText('Second line');
        await expect(frameOf(page, 'Mockup 3').getByRole('heading')).toBeInViewport({ ratio: 0.99 });
    });

    test('lines the note up with the left edge of the picture', async ({ yak, page }) => {
        await openQuestion(yak);
        await page.getByRole('radio', { name: /Two columns/ }).click();
        const left = async (locator: Locator) => Math.round((await locator.boundingBox())!.x);
        const picture = await left(page.getByTestId('question-option-pictures').first());

        await page.getByTestId('question-q1-add-note').click();

        expect(await left(page.getByTestId('question-q1-note'))).toBe(picture);
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

        test('turns with a swipe over the page and with the buttons, and keeps the option when the phone turns', async ({ yak, page }) => {
            await openQuestion(yak);
            await openFrom(page, 0);
            await expect(frameOf(page, 'Mockup 1').getByRole('heading')).toBeInViewport();
            await expect(viewer(page).getByText('1 of 4')).toBeVisible();

            const session = await page.context().newCDPSession(page);
            const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', x: number) => session.send('Input.dispatchTouchEvent', { type, touchPoints: type === 'touchEnd' ? [] : [{ x, y: 400 }] });
            await touch('touchStart', 320);
            for (let x = 300; x >= 40; x -= 20) {
                await touch('touchMove', x);
            }
            await touch('touchEnd', 40);
            await expect(shown(page)).toHaveText('Columns with bars');

            // The swipe still settles here, and must not carry the viewer on to another option than the button does.
            await page.getByTestId('option-viewer-next').dispatchEvent('click');
            await expect(shown(page)).toHaveText('Second line');
            await expect(frameOf(page, 'Mockup 3').getByRole('heading')).toBeInViewport({ ratio: 0.99 });
            await page.getByTestId('option-viewer-previous').click();
            await expect(shown(page)).toHaveText('Columns with bars');
            await expect(frameOf(page, 'Mockup 2').getByRole('heading')).toBeInViewport({ ratio: 0.99 });
            await page.getByTestId('option-viewer-next').click();
            await expect(shown(page)).toHaveText('Second line');
            await page.setViewportSize({ width: 844, height: 390 });
            await expect(shown(page)).toHaveText('Second line');
            await expect(frameOf(page, 'Mockup 3').getByRole('heading')).toBeInViewport({ ratio: 0.99 });
            await expect(page.getByTestId('option-viewer-pick')).toBeInViewport({ ratio: 1 });
        });
    });
});
