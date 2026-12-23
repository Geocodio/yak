/** The words of the question before a private thread moves to a computer: it travels through its branch on GitHub. */
export function privatePublishCopy(isPublicRepo: boolean): { title: string; message: string; confirmLabel: string } {
    return {
        title: 'Push the branch of a private thread?',
        message: isPublicRepo
            ? 'This thread is private, and its repo is public. The thread moves through its branch on GitHub, where anyone can read the code.'
            : 'This thread is private. It moves through its branch on GitHub, where everyone with access to the repo can read the code.',
        confirmLabel: 'Push the branch',
    };
}
