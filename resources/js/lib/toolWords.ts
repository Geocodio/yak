/** The name of a tool as a person reads it: `comment_on_issue` and `commentOnIssue` are both "Comment on issue". */
export function toolWords(name: string): string {
    const words = name.replace(/([a-z\d])([A-Z])/g, '$1 $2').replace(/[_\-.\s]+/g, ' ').trim().toLowerCase();

    return words === '' ? name : words[0].toUpperCase() + words.slice(1);
}
