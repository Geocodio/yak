import type { AskMessage, AskRepository } from '@/types/ask';

/** The rules that read what a person typed. No component, so `node --test` runs them. */

const WORK = /^(please |can you |could you )?(add|fix|build|change|make|remove|update|write|create|refactor|migrate|implement|rename|delete|investigate|research)\b/i;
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

    return QUESTION.test(typed) || !hasResults ? 'ask' : 'results';
}

export const isWork = (text: string): boolean => WORK.test(text.trim()) && wordsOf(text).length > 2;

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

export function titleFrom(text: string): string {
    const line = text.trim().replace(/^(please |can you |could you )/i, '').split('\n')[0].trim();
    const title = [...line].slice(0, TITLE_CHARACTERS).join('').replace(/[.?!\s]+$/, '');

    return title.charAt(0).toUpperCase() + title.slice(1);
}

export type ThreadKind = 'fix' | 'research';

/** Clear work changes code. A question that becomes a thread reads and reports, until the person says otherwise. */
export function kindFrom(text: string): ThreadKind {
    return isWork(text) && !/^(please |can you |could you )?(investigate|research)\b/i.test(text.trim()) ? 'fix' : 'research';
}

/** The repository the text names, else the one where the person last started a thread. */
export function repositoryFrom(text: string, repositories: AskRepository[], fallback: string | null): string | null {
    const words = ` ${text.toLowerCase().replace(/[^\p{L}\p{N}/_.-]+/gu, ' ').replace(/[.]+(\s|$)/g, ' ')} `;
    const named = repositories.find(({ slug }) => words.includes(` ${slug.toLowerCase()} `)) ?? repositories.find(({ slug }) => words.includes(` ${(slug.split('/').pop() ?? slug).toLowerCase()} `));

    return named?.slug ?? fallback;
}

export type Fact = { text: string; isTaken: boolean };

/** One line of Markdown as plain text; a link keeps its address, because the thread cannot follow a word. */
const plain = (line: string): string => line
    .replace(/^\s*(#{1,6}|[-*+]|\d+[.)]|>)\s+/, '')
    .replace(/!?\[([^\]]*)\]\(([^)]*)\)/g, '$1 ($2)')
    .replace(/(\*\*|__)(.+?)\1/g, '$2')
    .trim();

/** What Yak can take along to a thread: the question and the sentences of the answer, each to be left out by itself. */
export function factsFrom(question: string, answer: string | null): Fact[] {
    const sentences = (answer ?? '')
        .replace(/```[\s\S]*?(```|$)/g, '\n')
        .split('\n')
        .flatMap((line) => plain(line).split(/(?<=[.!?])\s+(?=\p{Lu})/u))
        .map((sentence) => sentence.trim())
        .filter((sentence) => wordsOf(sentence).length > 1);
    const asked = question.trim().replace(/\s+/g, ' ');

    return [`I asked: ${asked}`, ...sentences]
        .slice(0, MAX_FACTS)
        .map((text) => ({ text: [...text].length > FACT_CHARACTERS ? `${[...text].slice(0, FACT_CHARACTERS).join('')}…` : text, isTaken: true }));
}

/** The first message of the thread. Its readers see this text and nothing else of the conversation. */
export function descriptionFrom(title: string, facts: Fact[]): string {
    const taken = facts.filter((fact) => fact.isTaken);

    return taken.length === 0 ? title : `${title}\n\nWhat we know:\n${taken.map((fact) => `- ${fact.text}`).join('\n')}`;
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
    const first = plain(answer.trim().split('\n')[0] ?? '').replace(/`/g, '').split(/(?<=[.!?])\s/)[0];

    return [...first].length > 60 ? `${[...first].slice(0, 59).join('').trimEnd()}…` : first;
}
