import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import type { Yak } from '../support/yak.ts';

export type Props = Record<string, any>;

export const address = '/reviews/acme/plants-web/41';
const copyOrigin = 'https://t-plants.yak.example.com';
const notesScript = readFileSync(join(import.meta.dirname, '../../../public/yak-notes.js'), 'utf8');
const plantPage = '<!DOCTYPE html><html><head><script src="/yak-notes.js" data-yak-parent="http://yak.test"></script></head>'
    + '<body style="font:16px sans-serif;padding:24px"><h1>Monstera</h1><p id="next">Water it tomorrow</p><button onclick="document.getElementById(\'more\').hidden = false">Settings</button><label id="more" hidden><input type="checkbox"> Remind me</label></body></html>';

export const frame = (page: Page) => page.frameLocator('[data-testid="review-app-frame"]');
export const tab = (page: Page, key: string) => page.getByTestId(`review-tab-${key}`);

/** The server of a copy, its questions and its comments. `state` is what it says about the copy. */
export function answerForApp(yak: Yak, state: Props): void {
    const asked: Props[] = [];
    yak.answer('GET', `${address}/app`, () => ({ json: state }));
    yak.answer('GET', `${address}/app/output`, () => ({ json: { lines: [], cursor: '', isCut: false } }));
    yak.answer('POST', `${address}/app`, () => ({ json: state }));
    yak.answer('POST', `${address}/app/case`, ({ body }) => {
        const row = state.cases.find(({ key }: Props) => key === body.key);
        state.copies[body.side] = {
            ...state.copies.head,
            shown: { setId: body.set, key: body.key, status: 'ready', run: `run-${body.side}-${body.key}`, error: null, page: row.page ?? '/', steps: [{ do: 'click', text: 'Settings' }], expect: ['Remind me'], ran: [{ command: row.setup, output: 'Made plant 1', ok: true }], answer: row.page === null ? { output: 'Sent 1 reminder', exitCode: 0 } : null },
        };

        return { json: state };
    });
    yak.answer('GET', `${address}/app/frame`, ({ query }) => ({ contentType: 'text/html', body: `<script>location.replace(${JSON.stringify(copyOrigin + query.path)})</script>` }));
    yak.answer('GET', new RegExp(`^${copyOrigin}/(?!yak-notes)`), { contentType: 'text/html', body: plantPage });
    yak.answer('GET', `${copyOrigin}/yak-notes.js`, { contentType: 'text/javascript', body: notesScript });
    yak.answer('GET', `${address}/questions`, () => ({ json: { questions: asked } }));
    yak.answer('POST', `${address}/questions`, ({ body }) => {
        const question = { id: 100 + asked.length, place: body.place, quote: body.quote, question: body.question, state: 'answered', activity: null, failure: null, isAccountProblem: false, retryAt: null, answer: 'From the schedule.', answerHtml: '<p>From the schedule.</p>', askedAt: '2026-03-02T09:00:00Z' };
        asked.push(question);

        return { status: 201, json: { question } };
    });
    yak.answer('PUT', new RegExp(`^${address}/comments/[^/]+$`), ({ path, body }) => {
        yak.props.draft.comments = [{ id: path.split('/').at(-1), place: body.place, startLine: null, body: body.body, quote: body.quote, state: 'kept', error: null }];

        return { json: yak.props.draft };
    });
}

/** The copy as the server keeps it. `change` edits the first answer; a test edits what this returns later. */
export async function openReview(yak: Yak, change: (state: Props) => void = () => undefined, changeProps?: (props: Props) => void): Promise<Props> {
    const state: Props = {};
    answerForApp(yak, state);
    // The saved answer is known only once the page is chosen, so it goes in just before the page opens.
    await yak.open('review-page/app', changeProps, undefined, (saved) => {
        Object.assign(state, structuredClone(saved.answers![`${address}/app`]));
        change(state);
    });

    return state;
}
