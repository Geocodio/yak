import { findTokens, stripTokens, tokenText } from '../components/attachments/attachmentTokens.ts';
import type { AttachmentData } from '@/types/tasks';
import type { AskMessage, AskPicture, AskRepository } from '@/types/ask';

/** The rules that read what a person typed. No component, so `node --test` runs them. */

const WORK = /^(please |can you |could you )?(add|fix|build|change|make|remove|update|write|create|refactor|migrate|implement|rename|delete|investigate|research)\b/i;
/** "Make a thread for that" is about the conversation, so Yak has to read it and write the thread. "Make a thread filter" is work. */
const THREAD_REQUEST = /^(please |can you |could you )?(make|create|start|open|write|add)\s+((me|us|this|that|it|into)\s+)*(a|an|another|one|its own)\s+((new|separate|private|public|shared|team|research|quick|small|second|single|different)\s+)*thread(?=\s*([.,!?:]|$)|\s+(for|about|on|in|at|of|by|as|to|from|out|with|without|using|based|that|this|these|those|it|where|when|which|who|while|if|because|since|so|and|or|but|then|now|today|here|again|too|instead|first|please)\b)/i;
const QUESTION = /\?|^(how|what|why|who|when|where|which|did|does|do|is|are|was|has|have|can|could|should|would|idea|tell|explain)\b/i;
/** Words that say nothing about what an earlier question was about. */
const SMALL_WORDS = new Set(['the', 'this', 'that', 'what', 'which', 'thread', 'does', 'did', 'how', 'our', 'and', 'for', 'with', 'you', 'can', 'are', 'long', 'have', 'was', 'why', 'who', 'when', 'where']);
const TITLE_CHARACTERS = 90;
const MAX_FACTS = 12;
const FACT_CHARACTERS = 600;

const wordsOf = (text: string): string[] => text.toLowerCase().split(/[^\p{L}\p{N}+]+/u).filter(Boolean);

export type PaletteOrder = 'thread' | 'ask' | 'results';

/**
 * What comes first in the palette. Work needs three words, so "Fix login" still searches; a command whose name starts with
 * the text always wins, because Enter on work starts a thread at once.
 */
export function paletteOrder(text: string, commandLabels: string[], hasResults: boolean): PaletteOrder {
    const typed = text.trim();
    const isCommand = commandLabels.some((label) => label.toLowerCase().startsWith(typed.toLowerCase()));

    if (isCommand) {
        return 'results';
    }

    if (isWork(typed)) {
        return 'thread';
    }

    return THREAD_REQUEST.test(typed) || QUESTION.test(typed) || !hasResults ? 'ask' : 'results';
}

export const isWork = (text: string): boolean => WORK.test(text.trim()) && !THREAD_REQUEST.test(text.trim()) && wordsOf(text).length > 2;

/** Up to three earlier questions that share a telling word with the text, newest first. */
export function askedBefore(messages: AskMessage[], text: string): AskMessage[] {
    const telling = wordsOf(text).filter((word) => word.length > 2 && !SMALL_WORDS.has(word));

    return messages
        .filter((message) => {
            const known = wordsOf(`${message.question} ${message.answer ?? ''}`);

            return telling.some((word) => known.some((other) => other.startsWith(word)));
        })
        .slice(-3)
        .reverse();
}

const POLITE = /^(please |can you |could you )/i;
const END = /[.?!\s]+$/;

/** Whether the title says all of the text, so that the text need not stand below it once more. */
export const isAllInTitle = (text: string): boolean => titleFrom(text).toLowerCase() === text.trim().replace(POLITE, '').replace(END, '').toLowerCase();

/** The label of a file, such as `[Image #1]`, wherever it stands. */
const LABEL = /\s*\[(?:Image|File) #\d+\]/g;

export const withoutLabels = (text: string): string => text.replace(LABEL, '').trim();

export function titleFrom(text: string): string {
    const line = withoutLabels(text).replace(POLITE, '').split('\n')[0].trim();
    const title = [...line].slice(0, TITLE_CHARACTERS).join('').replace(END, '');

    return title.charAt(0).toUpperCase() + title.slice(1);
}

export type ThreadKind = 'fix' | 'research';

/** Clear work changes code. A question that becomes a thread reads and reports, until the person says otherwise. */
export function kindFrom(text: string): ThreadKind {
    return isWork(text) && !/^(please |can you |could you )?(investigate|research)\b/i.test(text.trim()) ? 'fix' : 'research';
}

/** The repository the text names, else the fallback. */
export function repositoryFrom(text: string, repositories: AskRepository[], fallback: string | null): string | null {
    const words = ` ${text.toLowerCase().replace(/[^\p{L}\p{N}/_.-]+/gu, ' ').replace(/[.]+(\s|$)/g, ' ')} `;
    const named = repositories.find(({ slug }) => words.includes(` ${slug.toLowerCase()} `)) ?? repositories.find(({ slug }) => words.includes(` ${(slug.split('/').pop() ?? slug).toLowerCase()} `));

    return named?.slug ?? fallback;
}

/** Where the thread of an answer starts: what the question names, the thread that was open, what the answer names, the last pick. */
export function repositoryOfAnswer(message: Pick<AskMessage, 'question' | 'answer' | 'pageRepository'>, repositories: AskRepository[], lastPick: string | null): string | null {
    const openThread = repositories.find(({ slug }) => slug === message.pageRepository)?.slug ?? null;

    return repositoryFrom(message.question, repositories, null) ?? openThread ?? repositoryFrom(message.answer ?? '', repositories, lastPick);
}

export type Fact = { text: string; isTaken: boolean; picture?: AskPicture; /** A file of the person. Its label stays the one that their words use. */ file?: AttachmentData };

export const factOfFile = (file: AttachmentData): Fact => ({ text: file.name, isTaken: true, file });

/** A picture of this conversation, wherever Yak wrote it. */
const PICTURE = /!\[[^\]\n]*\]\(\/ask\/pictures\/(\d+)\)/g;

/** The pictures that an answer shows, in their order. One that Claude made and left out is not among them. */
export function picturesIn(answer: string | null, pictures: AskPicture[]): AskPicture[] {
    const shown = [...(answer ?? '').matchAll(PICTURE)].map((match) => Number(match[1]));

    return shown.flatMap((id, index) => (shown.indexOf(id) === index ? pictures.filter((picture) => picture.id === id) : []));
}

export type AnswerPart = { html: string } | { pictureId: number; title: string };

const PICTURE_TAG = /<img\b[^>]*\bsrc="\/ask\/pictures\/(\d+)"[^>]*>/g;
/** Tags that have no end. */
const SINGLE = new Set(['img', 'br', 'hr', 'input']);

/** The paragraphs, lists and other parts that the HTML of an answer is made of. Its tags always match, because it comes from Markdown. */
function blocksOf(html: string): string[] {
    const blocks: string[] = [];
    let depth = 0;
    let start = 0;

    for (const tag of html.matchAll(/<(\/?)([a-z][a-z0-9]*)\b[^>]*>/gi)) {
        depth += SINGLE.has(tag[2].toLowerCase()) ? 0 : tag[1] === '/' ? -1 : 1;

        if (depth === 0) {
            const end = tag.index + tag[0].length;
            blocks.push(html.slice(start, end));
            start = end;
        }
    }

    return [...blocks, html.slice(start)];
}

/**
 * The HTML of an answer, cut at its pictures. One inside a paragraph or a list comes right after it. Every other image
 * goes: a page of somebody else could learn from its address what the answer was about.
 */
export function answerParts(html: string): AnswerPart[] {
    const parts: AnswerPart[] = [];

    for (const block of blocksOf(html)) {
        const text = block.replace(/<img\b[^>]*>/gi, '');
        const last = parts.at(-1);

        // What held only an image leaves no empty paragraph.
        if (text === block ? text.trim() !== '' : /[^\s]/.test(text.replace(/<[^>]*>/g, ''))) {
            if (last !== undefined && 'html' in last) {
                last.html += text;
            } else {
                parts.push({ html: text.trimStart() });
            }
        }

        for (const picture of block.matchAll(PICTURE_TAG)) {
            const title = /\balt="([^"]*)"/.exec(picture[0])?.[1] ?? '';
            parts.push({ pictureId: Number(picture[1]), title: title.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&') });
        }
    }

    return parts;
}

/** One line of Markdown as plain text; a link keeps its address, because the thread cannot follow a word. */
const plain = (line: string): string => line
    .replace(/^\s*(#{1,6}|[-*+]|\d+[.)]|>)\s+/, '')
    .replace(/!?\[([^\]]*)\]\(([^)]*)\)/g, '$1 ($2)')
    .replace(/(\*\*|__)(.+?)\1/g, '$2')
    .trim();

/** What Yak can take along to a thread: the question and the sentences of the answer, each to be left out by itself. */
export function factsFrom(question: string, answer: string | null, pictures: AskPicture[] = [], files: AttachmentData[] = []): Fact[] {
    const sentences = (answer ?? '')
        .replace(PICTURE, '')
        .replace(/```[\s\S]*?(```|$)/g, '\n')
        .split('\n')
        .flatMap((line) => plain(line).split(/(?<=[.!?])\s+(?=\p{Lu})/u))
        .map((sentence) => sentence.trim())
        .filter((sentence) => wordsOf(sentence).length > 1);
    const asked = question.trim().replace(/\s+/g, ' ');

    const words: Fact[] = [`I asked: ${asked}`, ...sentences]
        .slice(0, MAX_FACTS)
        .map((text) => ({ text: [...text].length > FACT_CHARACTERS ? `${[...text].slice(0, FACT_CHARACTERS).join('')}…` : text, isTaken: true }));

    return [...words, ...files.map(factOfFile), ...picturesIn(answer, pictures).map((picture) => ({ text: picture.title, isTaken: true, picture }))];
}

/** The labels of the taken pictures, in their order. They count on after every file, so no label of a file that stays behind gets a new meaning. */
export function pictureLabels(facts: Fact[]): string[] {
    const last = Math.max(0, ...facts.map((fact) => Number(fact.file?.reference?.split('#')[1] ?? 0)));

    return facts.filter((fact) => fact.isTaken && fact.picture !== undefined).map((_, index) => `Image #${last + index + 1}`);
}

/** The first message of the thread. Its readers see this text and nothing else of the conversation. */
export function descriptionFrom(title: string, facts: Fact[], added = ''): string {
    const taken = facts.filter((fact) => fact.isTaken);
    const pictures = taken.filter((fact) => fact.picture !== undefined);
    const labels = pictureLabels(facts);
    const words = [title, added, ...taken.map((fact) => fact.text)].join('\n');
    const lines = taken.flatMap((fact) => {
        const label = fact.picture !== undefined ? labels[pictures.indexOf(fact)] : fact.file?.reference;

        if (label === undefined || label === null) {
            return [`- ${fact.text}`];
        }

        // The person's own words name the file already.
        return fact.file !== undefined && findTokens(words, new Set([label])).length > 0 ? [] : [`- ${tokenText(label)} ${fact.text}`];
    });
    const leftBehind = facts.flatMap((fact) => (!fact.isTaken && fact.file?.reference ? [fact.file.reference] : []));
    const text = [title, added.trim(), lines.length === 0 ? '' : `What we know:\n${lines.join('\n')}`].filter((part) => part !== '').join('\n\n');

    return stripTokens(text, leftBehind);
}

/** "Yesterday", or null for today. */
export function dayLabel(iso: string, now: number): string | null {
    const startOf = (date: Date): number => new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
    const day = new Date(iso);
    const days = Math.round((startOf(new Date(now)) - startOf(day)) / 86_400_000);

    if (days <= 0) {
        return null;
    }

    return days === 1 ? 'Yesterday' : day.toLocaleDateString('en-US', { weekday: 'long' });
}

/** The first sentence of an answer in a few words, for the line beside the yak. */
export function shortAnswer(answer: string): string {
    const first = plain(answer.replace(PICTURE, '').trim().split('\n')[0] ?? '').replace(/`/g, '').split(/(?<=[.!?])\s/)[0];

    return [...first].length > 60 ? `${[...first].slice(0, 59).join('').trimEnd()}…` : first;
}
