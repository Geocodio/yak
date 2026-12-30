import type { ThreadMessage } from '@/types/threads';

const MAX_LENGTH = 2000;

type Message = Pick<ThreadMessage, 'text' | 'answeredQuestions' | 'author' | 'isRetry' | 'intent' | 'review' | 'noteSet' | 'sandboxMemory' | 'email' | 'startedFrom'>;

/** What a message of the viewer says as a decision, or null when it is none of theirs or says nothing to keep. An answer brings its question along. */
export function decisionTextOf(message: Message, viewerId: number | null): string | null {
    if (viewerId === null || message.author?.id !== viewerId || message.isRetry || message.intent !== null || message.review || message.noteSet || message.sandboxMemory || message.email || message.startedFrom) {
        return null;
    }

    const answered = message.answeredQuestions;

    if (!answered) {
        return message.text.trim().slice(0, MAX_LENGTH) || null;
    }

    if (answered.cancelled || answered.leftToClaude) {
        return null;
    }

    const lines = answered.questions.flatMap((question) => {
        const answer = [...question.options.filter((option) => option.chosen).map((option) => option.label.replace(/\s*\(recommended\)\s*$/i, '')), ...(question.other === null ? [] : [question.other])].join(', ');

        return question.skipped || answer === '' ? [] : [`${question.question} ${answer}`];
    });

    return lines.join('\n').slice(0, MAX_LENGTH) || null;
}
