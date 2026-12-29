import { readableName } from '../conversation/stackLine.ts';
import type { OpenQuestion } from '@/types/redesign';
import type { QuestionData } from '@/types/tasks';
import type { RepositoryQuestion } from '@/types/threads';

export type AnswerLineWords = { title: string; detail: string; action: 'Answer' | 'Show'; hasFailed: boolean };

/** How far the person is with the question form. */
export type FormStatus = { answered: number; hasFailed: boolean };

/** What the line above the composer says while the card that waits for the person is out of view. The questions that Yak waits on come first, a proposed automation last. */
export function answerLineWords({ questions, status, repositoryQuestion, openQuestions, automation = null }: { questions: QuestionData[]; status: FormStatus; repositoryQuestion: RepositoryQuestion | null; openQuestions: OpenQuestion[]; automation?: { name: string; hasFailed: boolean } | null }): AnswerLineWords | null {
    if (questions.length > 0) {
        return {
            title: status.hasFailed ? 'Your answers were not sent' : 'Yak needs your answer',
            detail: questions.length === 1 ? questions[0].question : `${status.answered} of ${questions.length} answered`,
            action: 'Answer',
            hasFailed: status.hasFailed,
        };
    }

    if (repositoryQuestion !== null) {
        return { title: 'Yak asks', detail: repositoryQuestion.prompt, action: repositoryQuestion.canAnswer ? 'Answer' : 'Show', hasFailed: false };
    }

    const [open] = openQuestions;

    if (open !== undefined) {
        return { title: `${open.from === null ? 'Yak' : readableName(open.from)} asks`, detail: open.questions[0].text, action: open.canAnswer ? 'Answer' : 'Show', hasFailed: false };
    }

    return automation === null ? null : { title: automation.hasFailed ? 'The automation was not turned on' : 'Automation ready to check', detail: automation.name, action: 'Show', hasFailed: automation.hasFailed };
}
