/** Control and direction characters an agent could use to hide or reorder text; plain text never shows them. */
const HIDDEN = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F​-‏‪-‮⁠-⁤⁦-⁩﻿]/g;

/** The text of a limit card as the person reads it: one block of plain text. The card never renders Markdown, HTML or links. */
export function plainLimitText(text: string): string {
    return text.replace(HIDDEN, '').trim();
}

/** Up to this many characters of what Yak asked for show at once; the rest opens with Show all. */
export const SHORT_TEXT_LENGTH = 160;

/** Whether the card cuts its text and offers Show all. */
export function isLimitTextLong(source: string, needed: string): boolean {
    return source.length > 70 || needed.length > SHORT_TEXT_LENGTH;
}
