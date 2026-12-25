const SHORT: Record<string, string> = {
    'Checks passed · your review': 'Review',
    'Review requested': 'Review',
    'To review': 'Review',
    'Checks running': 'Checks',
    'Checks running · Yak reviewing': 'Checks',
    'Yak reviewing': 'Reviewing',
    'Checking with GitHub': 'Checking',
    'Fixing merge conflicts': 'Fixing',
    'Fixing review feedback': 'Fixing',
    'Recording walkthrough': 'Recording',
    'Changes requested': 'Changes',
    'Checks failed': 'CI failed',
    'No answer from CI': 'CI silent',
    'Review findings open': 'Findings',
    'Branch behind': 'Behind',
    'Draft · checks passed': 'Draft',
    'Needs another approval': 'Approval',
    'Asked you a question': 'Question',
    'Asks a question': 'Question',
    'Which repository?': 'Pick a repo',
    'Waiting for your co-owner decision': 'Decide',
    'Pick a co-owner or decline': 'Co-owner',
    'Plan waits for Start': 'Start plan',
    'Your token stopped working': 'Fix token',
    'Repository setup failed': 'Setup failed',
    'Waiting for repository setup': 'Setting up',
    'Waits for a free place': 'Queued',
    'Paused for update': 'Paused',
    'Pull requests closed': 'Closed',
};

const PATTERNS: [RegExp, string][] = [
    [/^You approved\b.*/, 'Approved'],
    [/^(\d+ of \d+) sub-threads · .*/, '$1'],
    [/^Checks run on (\d+) .*/, 'Checks on $1'],
    [/^Findings open on (\d+) .*/, 'Findings on $1'],
    [/^Fixing feedback on (\d+) .*/, 'Fixing $1'],
    [/^(Starting|Reviewing) (\d+) .*/, '$1 $2'],
    [/^(\d+) (?:sub-threads?|pull requests?) /, '$1 '],
    [/^Waits for a co-owner\b.*/, 'Co-owner'],
    [/^(?:Waiting on|Waits for|Review by) (?!you\b|a person\b)([^\s,]+).*/, '$1’s turn'],
];

/**
 * A line about a thread in one or two words, for a sidebar row: the icon of the state stands before it and the tooltip
 * has the whole line. A line it does not know stays as it is, and the row cuts it off.
 */
export function shortLine(line: string): string {
    const pattern = PATTERNS.find(([expression]) => expression.test(line));

    return SHORT[line] ?? (pattern === undefined ? line : line.replace(...pattern));
}
