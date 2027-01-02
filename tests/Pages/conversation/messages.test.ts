import { expect, savedPage, test, type PropsOf } from '../support/yak.ts';

test.describe('the first setup of a thread', () => {
    test('names the step that runs instead of a queue', async ({ yak, page }) => {
        await yak.open('thread/conversation/queued');

        await expect(page.getByTestId('thread-setup-band-current')).toHaveText('Starting a sandbox');
        await expect(page.getByTestId('thread-message')).toContainText('Fix the login redirect');
        await expect(page.getByTestId('thread-queued')).toHaveCount(0);
        await expect(page.getByTestId('thread-message-pending')).toHaveCount(0);
    });

    test('lists the finished steps and moves on as the server reports the next one', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup');

        await expect(page.getByTestId('thread-setup-band-current')).toHaveText('Checking out main');
        await expect(page.getByTestId('thread-setup-band-done')).toHaveText(['Sandbox ready']);

        yak.append('setup', { step: 'agent', branch: 'yak/fix-login-redirect' });

        await expect(page.getByTestId('thread-setup-band-current')).toHaveText('Claude is reading your request');
        await expect(page.getByTestId('thread-setup-band-done')).toHaveText(['Sandbox ready', 'On yak/fix-login-redirect']);
    });

    test('raises a mountain for each finished step', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup');
        await expect(page.getByTestId('terrain-field')).toHaveAttribute('data-raised', '1');

        yak.append('setup', { step: 'agent', branch: 'yak/fix-login-redirect' });

        await expect(page.getByTestId('terrain-field')).toHaveAttribute('data-raised', '2');
        // It rises, and then the land stands still again.
        await expect(page.getByTestId('terrain-field')).toHaveAttribute('data-moving', 'false');
    });

    test('spreads its terrain over the whole conversation, then folds it away once Claude answers', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup');

        const field = page.getByTestId('terrain-field');
        await expect(field).toHaveAttribute('data-state', 'waiting');
        const scroller = await page.getByTestId('thread-conversation-scroller').boundingBox();
        const drawn = await field.boundingBox();
        expect(drawn !== null && scroller !== null && drawn.x <= scroller.x && drawn.x + drawn.width >= scroller.x + scroller.width).toBe(true);

        yak.append('entry', { role: 'assistant', messageId: 'm2', blocks: [{ type: 'text', text: 'Looking at the redirect.', html: '<p>Looking at the redirect.</p>' }] });

        await expect(page.getByTestId('thread-setup-ready')).toBeVisible();
        await expect(field).toHaveAttribute('data-state', 'leaving');
        await expect(field).toHaveCount(0);
    });

    test('keeps its terrain around the band when the band sits below the first screen', async ({ yak, page }) => {
        const long = Array.from({ length: 120 }, () => 'After signing in, people land on the dashboard instead of the page they asked for.').join(' ');
        await yak.open('thread/conversation/setup', (props) => {
            props.messages[0] = { ...props.messages[0], text: long, bodyHtml: `<p>${long}</p>` };
        });

        const band = page.getByTestId('thread-setup-band');
        await band.scrollIntoViewIfNeeded();
        await expect(page.getByTestId('terrain-field')).toHaveAttribute('data-state', 'waiting');

        const host = await page.getByTestId('terrain-field-host').boundingBox();
        const scroller = await page.getByTestId('thread-conversation-scroller').boundingBox();
        const drawn = await band.boundingBox();
        expect(host !== null && scroller !== null && drawn !== null).toBe(true);
        expect(Math.abs(host!.y - scroller!.y)).toBeLessThan(2);
        expect(drawn!.y).toBeGreaterThan(host!.y);
        expect(drawn!.y).toBeLessThan(host!.y + host!.height);
        // The land stays in the visible part of the pane while the words scroll over it.
        const field = await page.getByTestId('terrain-field').boundingBox();
        expect(Math.abs(field!.y - scroller!.y)).toBeLessThan(2);
        expect(Math.abs(field!.height - scroller!.height)).toBeLessThan(2);
    });

    test('draws no terrain once it is ready on arrival', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup-ready');

        await expect(page.getByTestId('thread-setup-ready')).toBeVisible();
        await expect(page.getByTestId('terrain-field')).toHaveCount(0);
    });

    test('folds into one ready line once Claude answers, which opens the steps again', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup-ready');

        const ready = page.getByTestId('thread-setup-ready');
        await expect(ready).toContainText('Ready in 8.6 s');
        await expect(ready).toContainText('Sandbox · yak/fix-login-redirect');
        await expect(page.getByTestId('thread-setup-band')).toHaveAttribute('data-state', 'ready');

        await ready.click();

        await expect(page.getByTestId('thread-setup-steps').getByRole('listitem')).toHaveText([/Sandbox ready\s*2\.4 s/, /On yak\/fix-login-redirect\s*2\.8 s/, /Claude answered\s*3\.4 s/]);
    });
});

test.describe('a reply that Claude has not read', () => {
    test('waits behind a turn that began before it', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup-ready', (props) => {
            props.messages.push({ ...props.messages[0], id: 'turn-message-2', uuid: 'reply-1', text: 'Also keep the query string.', bodyHtml: '<p>Also keep the query string.</p>', state: 'pending', readAfterSequence: null, sentAt: '2026-03-02T09:30:09+00:00' });
            props.composer.state = 'working';
        });

        await expect(page.getByTestId('thread-queued')).toContainText('Sent. Yak reads it at its next step.');
        await expect(page.getByTestId('thread-message-pending')).toContainText('Not read yet');
    });

    const toSleepingSandbox = (props: PropsOf<'thread/conversation/setup-ready'>) => {
        props.messages.push({ ...props.messages[0], id: 'turn-message-2', uuid: 'reply-1', text: 'Also keep the query string.', bodyHtml: '<p>Also keep the query string.</p>', state: 'pending', readAfterSequence: null, sentAt: savedPage('thread/conversation/setup-ready').savedAt });
        props.composer.state = 'working';
        props.thread.sandboxState = 'paused';
        props.sendRun = { id: 7, kind: 'send_message:2', status: 'pending', message: 'Waking the sandbox', result: null, startedAt: savedPage('thread/conversation/setup-ready').savedAt, finishedAt: null };
    };

    test('names the sleeping sandbox, then thinks in the same row once it is awake', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup-ready', toSleepingSandbox);

        const waking = page.getByTestId('thread-waking');
        await expect(waking).toContainText('Waking the sandbox');
        await expect(page.getByTestId('thread-queued')).toHaveCount(0);
        await expect(waking).toHaveAttribute('data-asleep', 'true');
        const place = await waking.boundingBox();

        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'none', blockedReason: null });

        const thinking = page.getByTestId('thread-thinking');
        await expect(thinking).toContainText('Thinking…');
        await expect(page.getByTestId('thread-thinking')).not.toHaveAttribute('data-asleep');
        await expect(waking).toHaveCount(0);
        expect(await thinking.boundingBox()).toEqual(place);
    });

    test('says so when the sandbox is slow to wake', async ({ yak, page }) => {
        await yak.open('thread/conversation/setup-ready', toSleepingSandbox);
        await expect(page.getByTestId('thread-waking')).toBeVisible();

        await page.clock.fastForward(21_000);

        await expect(page.getByTestId('thread-waking')).toContainText('Still waking the sandbox');
    });
});

test('a step group, a failed step and a lone command are drawn as rows of the conversation', async ({ yak, page }) => {
    await yak.open('thread/conversation/steps');

    await expect(page.getByTestId('thread-title')).toContainText('Fix the login redirect');
    await expect(page.getByTestId('thread-model-chip')).toContainText('Sonnet 5.5');

    const groups = page.getByTestId('step-group');
    await expect(groups).toHaveCount(2);
    await expect(groups.first()).toContainText('Ran 1 command, read 1 file');
    await expect(groups.first()).toContainText('1 failed');
    await expect(groups.nth(1)).toContainText('Ran 5 commands');
    await expect(page.getByText('Ran 5 commands')).toHaveCount(1);
    // The command after the reply is not folded into a group.
    await expect(page.locator('[data-testid=step-row]:not([data-testid=step-group] *)')).toHaveCount(1);

    await groups.first().locator('> summary').click();
    await groups.first().getByTestId('step-row').first().locator('> summary').click();
    await expect(page.getByTestId('step-detail').first()).toContainText('class LoginController');
});

test('the first message shows its picture, and the summary is formatted once', async ({ yak, page }) => {
    await yak.open('thread/conversation/picture');

    await expect(page.locator('[data-testid^=sent-attachment-]')).toHaveCount(1);
    await expect(page.getByTestId('thread-claude-message')).toHaveCount(1);
    await expect(page.getByTestId('thread-claude-message').getByRole('heading', { name: 'Summary' })).toBeVisible();
    await expect(page.getByTestId('thread-model-chip')).toContainText('Sonnet 5.5');
});

test('a thread of one person shows no marks of who it works for', async ({ yak, page }) => {
    await yak.open('thread/conversation/solo');

    await expect(page.getByTestId('run-footer')).toBeVisible();
    await expect(page.getByTestId('person-chip')).toHaveCount(0);
});

test.describe('a shared thread', () => {
    test('shows who Claude worked for, who steered, and marks every reply', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared');

        await expect(page.getByTestId('run-footer')).toBeVisible();
        await expect(page.getByTestId('run-footer').getByTestId('person-chip')).toHaveText([/for Sam/, /steered by Priya/]);

        const replies = page.getByTestId('thread-claude-message');
        await expect(replies).toHaveCount(2);

        for (const reply of await replies.all()) {
            await expect(reply.getByTestId('person-chip')).toContainText('for Sam');
        }
    });

    test('names the author of a message beside the picture', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared');

        await expect(page.getByTestId('thread-message').first()).toContainText('Sam Lee');
    });

    test('says in the rail who Yak is working for', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared-working');

        await expect(page.getByTestId('request-status')).toHaveText(/Working\s*·\s*for Sam/);
        await expect(page.getByTestId('request-status-person')).toContainText('for Sam');
    });

    test('says who stopped Claude, in the rail and on the run', async ({ yak, page }) => {
        await yak.open('thread/conversation/shared-stopped');

        await expect(page.getByTestId('request-status')).toHaveText(/Stopped\s*·\s*by Priya/);
        await expect(page.getByTestId('run-footer').getByTestId('person-chip').filter({ hasText: 'stopped by Priya' })).toBeVisible();
    });
});

test('the phone Chat tab shows an activity dot only while Claude is busy', async ({ yak, page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await yak.open('thread/conversation/solo', (props) => {
        props.thread.runnerState = 'busy';
    });

    await expect(page.getByTestId('thread-phone-tab-chat-dot')).toBeVisible();
});

test('the phone Chat tab has no activity dot while Claude is idle', async ({ yak, page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await yak.open('thread/conversation/solo', (props) => {
        props.thread.runnerState = 'idle';
    });

    await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    await expect(page.getByTestId('thread-phone-tab-chat-dot')).toHaveCount(0);
});

test('a request that came by email reads as a note and a forwarded message', async ({ yak, page }) => {
    await yak.open('thread/conversation/email');

    await expect(page.getByTestId('email-request')).toContainText('Please look at this.');
    await expect(page.getByTestId('email-forwarded')).toContainText('Forwarded message');
    await expect(page.getByTestId('email-forwarded')).toContainText('Jane Cooper');
    await expect(page.getByTestId('email-forwarded')).toContainText('Second paragraph');
});

test('a thread that closed says why, and opens again', async ({ yak, page }) => {
    await yak.open('thread/conversation/closed');
    yak.answer('POST', '/threads/thread01/reopen', () => {
        yak.props.thread.status = 'open';
        yak.props.closedInfo = null;
    });

    await expect(page.getByText('Nobody used it for a while.')).toBeVisible();
    await expect(page.getByTestId('thread-follow-up')).toBeVisible();
    await page.getByTestId('thread-reopen').click();

    await expect(page.getByTestId('thread-closed-card')).toHaveCount(0);
});

test('the closing summary of new work is a folded card, also before the person has read it', async ({ yak, page }) => {
    const events = savedPage('thread/conversation/solo').answers!['/threads/thread01/events'];
    const reply = events.events.findLast((event: { data: { blocks?: { type: string }[] } }) => event.data.blocks?.some((block) => block.type === 'text'));
    reply.data.blocks = [{
        type: 'text', text: '## Summary', html: '<h2>Summary</h2>',
        workSummary: {
            summaryHtml: '<p>Guests who press a sign-up link now reach the sign-up page.</p>',
            checks: ['One', 'Two', 'Three', 'Four'].map((name) => `<p><strong>${name}.</strong> Something to look at.</p>`),
            restHtml: '<h2>Verified</h2><p>Ran the tests for sign-up.</p>',
        },
    }];
    yak.answer('GET', '/threads/thread01/events', { json: events });
    await yak.open('thread/conversation/solo');
    const card = page.getByTestId('work-summary');

    await expect(card).toContainText('Guests who press a sign-up link');
    await expect(card).toContainText('4 points');
    await expect(card.getByTestId('work-summary-checks')).toContainText('and 1 more');
    await expect(card).not.toContainText('Ran the tests for sign-up.');

    await card.getByRole('button', { name: 'Show the full summary' }).click();

    await expect(card).toContainText('Four.');
    await expect(card).toContainText('Ran the tests for sign-up.');

    await card.getByRole('button', { name: 'Show less' }).click();

    await expect(card).not.toContainText('Ran the tests for sign-up.');
});
