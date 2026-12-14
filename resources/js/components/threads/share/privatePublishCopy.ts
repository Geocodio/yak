/** The words of the confirmation before a private thread publishes. A pull request of a public repo says that it is public. */
export function privatePublishCopy(isPublicRepo: boolean): { title: string; message: string; confirmLabel: string } {
    return isPublicRepo
        ? {
              title: 'Open a public pull request from a private thread?',
              message: 'This thread is private, and the pull request is public. Opening it publishes its branch and a description written from the private conversation to a public repo on GitHub.',
              confirmLabel: 'Open public pull request anyway',
          }
        : {
              title: 'Open a pull request from a private thread?',
              message: 'This thread is private. Opening a pull request publishes its branch and a description written from the private conversation to GitHub.',
              confirmLabel: 'Open PR anyway',
          };
}
