/** Rules to start from, per file. Each one reads as a sentence, because it goes into the file as it is. */
export const SUGGESTED_RULES: Record<'team' | 'personal', string[]> = {
    personal: [
        'Show me a mockup before you write UI code.',
        'Keep replies short and start with the result.',
        'Spell variable names out in full.',
        'Ask me before you add a dependency.',
        'Fix small problems you find next to the change in the same pull request.',
        'When there are several options, ask me and say which one you recommend.',
    ],
    team: [
        'Write a failing test before you fix a bug.',
        'Ask before you add a dependency.',
        'Comments say why, not what. Leave ticket numbers out of code.',
        'Show a mockup and wait for approval before you write UI code.',
        'Use plain words in pull requests and commit messages.',
        'Follow the patterns of the code around the change.',
    ],
};

/** The suggested rules that the file does not have yet. */
export function rulesLeft(scope: 'team' | 'personal', text: string): string[] {
    return SUGGESTED_RULES[scope].filter((rule) => !text.includes(rule));
}

/** Adds the rule as the last list item: right under a list, or after an empty line under any other text. */
export function addRule(text: string, rule: string): string {
    const before = text.trimEnd();

    if (before === '') {
        return `- ${rule}`;
    }

    const isAfterList = /^\s*[-*] /.test(before.slice(before.lastIndexOf('\n') + 1));

    return `${before}${isAfterList ? '\n' : '\n\n'}- ${rule}`;
}

export function lineCount(text: string): string {
    const count = text.trim() === '' ? 0 : text.trim().split('\n').length;

    return count === 0 ? 'Not set up' : count === 1 ? '1 line' : `${count} lines`;
}
