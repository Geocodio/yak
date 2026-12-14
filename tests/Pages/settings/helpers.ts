import type { Yak } from '../support/yak.ts';

let flashes = 0;

/** What the server flashes with its next answer: the page shows it as a toast. */
export function flash(yak: Yak, message: { success?: string; error?: string }): void {
    yak.props.flash = { success: null, error: null, link: null, ...message, id: `flash${++flashes}` };
}
