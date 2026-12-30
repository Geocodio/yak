/** Rules about the places of questions. No component, so `node --test` runs them. The grammar is in `../place.ts`. */
import { parsePatch } from 'diff';
import { parsePlace } from '../place.ts';
import type { Range } from '../ranges.ts';

export const WHOLE_QUESTIONS = ['What does this change do?', 'What breaks if this is wrong?', 'Is this done?'];

export const readyQuestions = (place: string): string[] => (place === 'all' ? WHOLE_QUESTIONS : ['Why is this needed?', 'What breaks if this is wrong?', 'Is this done?']);

/** A link to a place. A path can hold parentheses, such as `app/(auth)/page.tsx`. */
const SOURCE_LINK = /\[((?:[^[\]]|\[[^\]]*\])*)\]\(#(?:code|pr|issue):(?:[^()]|\([^()]*\))*\)/g;

/**
 * Takes away what loads or links something on GitHub. An answer can repeat text of the pull request, and an image in a
 * comment would send what its address holds to another server.
 */
function withoutLinks(text: string): string {
    let rest = text;
    let before: string;

    // What stands around a tag or link can form another one when it goes, so this runs until nothing is left to take.
    do {
        before = rest;
        rest = rest.replace(/<\/?(?:img|a|picture|source|video|audio)\b[^>]*>/gi, '').replace(/!?\[((?:[^[\]]|\[[^\]]*\])*)\]\((?:[^()]|\([^()]*\))*\)/g, '$1');
    } while (rest !== before);

    return (
        rest
            // What is left of a link or image in any other shape, such as one by reference, stops being one.
            .replace(/!\[/g, '[')
            .replace(/\](?=[(:[])/g, '] ')
            .replaceAll('://', ':/\u200B/')
            // An entity can stand for any character of an address.
            .replaceAll('&#', '&\u200B#')
            .replace(/\bwww\./gi, 'www\u200B.')
    );
}

/** A comment from an answer: without its last line when that line holds only its sources, and without links. */
export function commentFrom(answer: string): string {
    const lines = answer.trim().split('\n');
    const last = lines[lines.length - 1];
    const rest = last.replace(SOURCE_LINK, '').replace(/^\W*(sources?|from)\b/i, '').replace(/\band\b|[\s,;:.()*_|-]/gi, '');

    if (lines.length > 1 && rest === '' && last.search(SOURCE_LINK) !== -1) {
        lines.pop();
    }

    return withoutLinks(lines.join('\n').replace(SOURCE_LINK, '$1')).trim();
}

/**
 * Where the words of a question are now. `there`: still at their line. `moved`: somewhere else. `gone`: nowhere.
 * `outside`: the file is not in the changes. `unknown`: what is on screen cannot tell.
 */
export type Standing = 'there' | 'moved' | 'gone' | 'outside' | 'unknown';

/** The server takes no longer quote. */
const QUOTE_LENGTH = 2000;

/** The end of a long quote, in whole lines where it can: the place of a question is the last line of its quote. */
export function cutQuote(quote: string): string {
    if (quote.length <= QUOTE_LENGTH) {
        return quote;
    }

    const lines = quote.split('\n');
    let text = lines.pop() ?? '';

    while (lines.length > 0 && text.length + 1 + lines[lines.length - 1].length <= QUOTE_LENGTH) {
        text = `${lines.pop()}\n${text}`;
    }

    return text.length <= QUOTE_LENGTH ? text : [...text].slice(-QUOTE_LENGTH).join('');
}

/** The lines of one side of a diff by their number. */
function sideOf(patch: string, side: 'old' | 'new'): Map<number, string> {
    const lines = new Map<number, string>();

    for (const hunk of parsePatch(patch).flatMap((parsed) => parsed.hunks)) {
        let number = side === 'old' ? hunk.oldStart : hunk.newStart;

        for (const raw of hunk.lines) {
            if (raw[0] === ' ' || raw[0] === (side === 'old' ? '-' : '+')) {
                lines.set(number++, raw.slice(1));
            }
        }
    }

    return lines;
}

/**
 * The words of a question about code against the diff on screen. `quote` holds the lines that end at `line`. A line
 * that the diff does not show is `unknown`, and so is one that is missing while only a part of the change shows.
 */
export function codeStanding(patch: string | null, side: 'old' | 'new', line: number, quote: string | null, isWholeChange: boolean): Standing {
    const lines = sideOf(patch ?? '', side);

    if (quote === null) {
        return lines.has(line) ? 'there' : 'unknown';
    }

    const wanted = quote.split('\n');
    const shown = wanted.map((_, index) => lines.get(line - wanted.length + 1 + index));
    // The first line of a quote that was cut can miss its start.
    const isSame = (text: string, index: number): boolean => shown[index] === text || (index === 0 && quote.length >= QUOTE_LENGTH && shown[index]?.endsWith(text) === true);

    if (wanted.every(isSame)) {
        return 'there';
    }

    // The diff hides some of the lines, and the ones it shows are the same. The words elsewhere can be other code.
    if (!isWholeChange || wanted.every((text, index) => shown[index] === undefined || isSame(text, index))) {
        return 'unknown';
    }

    if ([...lines.values()].join('\n').includes(quote)) {
        return 'moved';
    }

    return lines.has(line) ? 'gone' : 'unknown';
}

/**
 * The commit that GitHub counts the line of a place in, for a comment on it. Null when GitHub cannot take the line: the
 * words are not there now, or the old side belongs to another commit than the base branch.
 */
export function commitOfLine(place: string, standing: Standing, range: Range, headSha: string): string | null {
    const parsed = parsePlace(place);

    if (parsed.kind !== 'code' || standing !== 'there' || (parsed.side === 'old' && range.kind !== 'all')) {
        return null;
    }

    return range.kind === 'commit' ? range.commit.sha : headSha;
}

/** The words of a question about a text: `block` is the text at its line now, `whole` the whole text. */
export function textStanding(block: string | null, whole: string, quote: string | null): Standing {
    if (block !== null && (quote === null || block.includes(quote))) {
        return 'there';
    }

    return quote !== null && whole.includes(quote) ? 'moved' : 'gone';
}

/** The first line of the words that a place names, when they are more than one line of code. */
export function startLineOf(place: string, quote: string | null): number | null {
    const parsed = parsePlace(place);
    const count = quote?.split('\n').length ?? 1;

    return parsed.kind === 'code' && count > 1 && count <= parsed.line ? parsed.line - count + 1 : null;
}

/**
 * Whether a live event calls for a read of the questions. The events of a person cover every pull request, so a question
 * that is not in this list is read for once: it was asked in another tab, or it belongs to another pull request.
 */
export function isWorthReading(id: number, known: { id: number }[], asked: Set<number>): boolean {
    if (known.some((question) => question.id === id)) {
        return true;
    }

    const isFirst = !asked.has(id);
    asked.add(id);

    return isFirst;
}
