import type { StackMessageData } from '@/types/thread-events';

export type StackTone = 'sent' | 'received' | 'question' | 'failure';

/** One line of the stack as its parts, so the name can stand out: `lead`, the name, and what follows it. */
export type StackLine = { tone: StackTone; lead: string; name: string; rest: string };

/** `mobile` as "Mobile"; a title stays as it is. */
export function readableName(name: string): string {
    const words = /^[a-z0-9]+(-[a-z0-9]+)*$/.test(name) ? name.replaceAll('-', ' ') : name;

    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** A line between two sub-threads starts with the one it went to, as `To docs: ...`; null for every other line. */
function betweenSubThreads({ direction, kind, text }: StackMessageData): RegExpExecArray | null {
    return direction === 'sent' || kind === 'result' || kind === 'failure' ? null : /^To ([a-z0-9-]+): ([\s\S]*)$/.exec(text);
}

/** The whole text of a message, without the name of the sub-thread it went to: the line already says that. */
export function stackText(message: StackMessageData): string {
    return betweenSubThreads(message)?.[2] ?? message.text;
}

/** The words for one message between this thread and a sub-thread, or for the briefs that were sent together. */
export function stackLine(messages: StackMessageData[]): StackLine {
    const [{ kind, direction, text, name }] = messages;

    if (messages.length > 1) {
        const names = messages.map((message) => readableName(message.name));

        return { tone: 'sent', lead: `Started ${names.length} sub-threads: `, name: `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`, rest: '' };
    }

    const who = readableName(name);

    if (direction === 'sent') {
        const lead = { brief: 'Started', question: 'Asked', answer: 'Answered' }[kind as string] ?? 'Told';

        return { tone: kind === 'question' ? 'question' : 'sent', lead: `${lead} `, name: who, rest: `: ${text}` };
    }

    const other = betweenSubThreads(messages[0]);

    if (other !== null) {
        const verb = kind === 'question' ? 'asks' : kind === 'answer' ? 'answered' : 'told';

        return { tone: kind === 'question' ? 'question' : 'sent', lead: '', name: who, rest: ` ${verb} ${readableName(other[1])}: ${other[2]}` };
    }

    const verb = { question: ' asks', answer: ' answered', result: ' reported back', failure: ' failed' }[kind as string] ?? '';

    return { tone: kind === 'question' || kind === 'failure' ? kind : 'received', lead: '', name: who, rest: `${verb}: ${text}` };
}
