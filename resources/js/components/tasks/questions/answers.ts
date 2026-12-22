/** What a person filled in for one question. The text of a closed box stays, but does not count. `noteOn` is the picked option the person opened the note on. */
export type QuestionAnswer = { choices: string[]; other: string | null; otherOpen: boolean; note: string; noteOpen: boolean; noteOn?: string };

export const emptyAnswer = (): QuestionAnswer => ({ choices: [], other: null, otherOpen: false, note: '', noteOpen: false });

export const isAnswered = (answer: QuestionAnswer): boolean => answer.choices.length > 0 || (answer.otherOpen && (answer.other ?? '').trim() !== '');

export function toggleOption(answer: QuestionAnswer, label: string, multiSelect: boolean): QuestionAnswer {
    const has = answer.choices.includes(label);
    const choices = multiSelect ? (has ? answer.choices.filter((choice) => choice !== label) : [...answer.choices, label]) : has ? [] : [label];

    return { ...answer, choices, otherOpen: multiSelect ? answer.otherOpen : false };
}

export function toggleOther(answer: QuestionAnswer, multiSelect: boolean): QuestionAnswer {
    const otherOpen = !answer.otherOpen;

    return { ...answer, otherOpen, choices: multiSelect || !otherOpen ? answer.choices : [] };
}

/** Whether Yak attached something to look at, to a question or to one of its options. Such a card needs room beside the answers. */
export function hasPictures(questions: { context: unknown[]; options: { attachments: unknown[] }[] }[]): boolean {
    return questions.some((question) => question.context.length > 0 || question.options.some((option) => option.attachments.length > 0));
}

/** An option's label as the card shows it: Claude marks its own advice with "(Recommended)" at the end, which the card shows as a badge. */
export function optionName(label: string): { name: string; isRecommended: boolean } {
    const name = label.replace(/\s*\(recommended\)\s*$/i, '');

    return name === '' ? { name: label, isRecommended: false } : { name, isRecommended: name !== label };
}

/** The option the note sits on: the one the person opened it on while it stays picked, else the last picked option. */
export function noteAnchor(options: { label: string }[], answer: QuestionAnswer): string | null {
    if (answer.noteOn !== undefined && answer.choices.includes(answer.noteOn)) {
        return answer.noteOn;
    }

    return [...options].reverse().find((option) => answer.choices.includes(option.label))?.label ?? null;
}

/** The written part of an answer: the Other text and the note, the note only while an option is picked. */
export function answerNote(options: { label: string }[], answer: QuestionAnswer): string | null {
    const parts = [answer.otherOpen ? answer.other : null, answer.noteOpen && noteAnchor(options, answer) !== null ? answer.note : null].filter((part): part is string => part !== null && part.trim() !== '');

    return parts.length > 0 ? parts.join('\n\n') : null;
}

/** A stored answer as the form shows it: the written part stands under Other, or is the note on the picked option. */
export function answerOf(stored: { choices: string[]; other: string | null } | null): QuestionAnswer {
    const text = stored?.other ?? '';
    const hasChoice = (stored?.choices.length ?? 0) > 0;

    return { choices: stored?.choices ?? [], other: hasChoice ? null : text, otherOpen: !hasChoice && text !== '', note: hasChoice ? text : '', noteOpen: hasChoice && text !== '' };
}
