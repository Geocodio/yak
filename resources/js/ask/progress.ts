import type { AskMessage, AskProgress } from '@/types/ask';

/** The rules of the live conversation. No component, so `node --test` runs them. */

export const isOpen = (message: Pick<AskMessage, 'state'>): boolean => message.state === 'waiting' || message.state === 'running';

/** Applies an `ask.changed` event. `needsRead` says that the event told less than the page has to show. */
export function withProgress<Message extends Pick<AskMessage, 'id' | 'state' | 'activity'>>(messages: Message[], progress: AskProgress): { messages: Message[]; needsRead: boolean } {
    const known = messages.find((message) => message.id === progress.id);

    // A finished answer, a line about a thread or what another window saw comes with a read.
    if (known === undefined || !isOpen(progress)) {
        return { messages: known === undefined ? messages : messages.map((message) => (message.id === progress.id && isOpen(message) ? { ...message, activity: progress.activity } : message)), needsRead: true };
    }

    // An event that comes late never opens a finished question again.
    if (!isOpen(known)) {
        return { messages, needsRead: false };
    }

    return { messages: messages.map((message) => (message.id === progress.id ? { ...message, ...progress } : message)), needsRead: false };
}

/** Applies an `ask.grew` event: the text up to `offset` stays. The server counts whole characters, so an emoji is one. */
export function withGrowth<Message extends Pick<AskMessage, 'id' | 'state' | 'answer'>>(messages: Message[], growth: { id: number; offset: number; text: string }): { messages: Message[]; needsRead: boolean } {
    const known = messages.find((message) => message.id === growth.id);
    const characters = [...(known?.answer ?? '')];

    if (known === undefined || growth.offset > characters.length) {
        return { messages, needsRead: true };
    }

    if (!isOpen(known)) {
        return { messages, needsRead: false };
    }

    const answer = characters.slice(0, growth.offset).join('') + growth.text;

    return { messages: messages.map((message) => (message.id === growth.id ? { ...message, state: 'running', answer } : message)), needsRead: false };
}

/** Takes a fresh read. Text that arrived live while the read was on its way is newer than the text of the read. */
export function withRead<Message extends Pick<AskMessage, 'id' | 'state' | 'answer'>>(current: Message[], read: Message[]): Message[] {
    return read.map((message) => {
        const shown = current.find((other) => other.id === message.id);

        return shown?.state === 'running' && message.state === 'running' && (shown.answer?.length ?? 0) > (message.answer?.length ?? 0) && shown.answer?.startsWith(message.answer ?? '')
            ? { ...message, answer: shown.answer }
            : message;
    });
}

export type Mood = { working: boolean; /** How many ended questions wait to be seen. */ news: number; bad: boolean };

/** Trouble shows until the person saw it; a problem that is sent again stops being one. */
export function moodOf(messages: AskMessage[], unsent: { status: string }[]): Mood {
    const news = messages.filter((message) => message.isNew);

    return {
        working: messages.some(isOpen) || unsent.some((entry) => entry.status === 'sending'),
        news: news.filter((message) => message.state === 'answered').length,
        bad: news.some((message) => message.state === 'failed') || unsent.some((entry) => entry.status === 'failed'),
    };
}

export function yakLabel(mood: Mood, isOnline: boolean): string {
    const parts = [
        mood.news === 0 ? null : mood.news === 1 ? '1 new answer' : `${mood.news} new answers`,
        mood.bad ? 'A question needs a look' : null,
        mood.working ? 'Yak is working on your question' : null,
        isOnline ? null : 'You are offline',
    ].filter((part) => part !== null);

    return ['Ask Yak', ...parts].join('. ');
}
