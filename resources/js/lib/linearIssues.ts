import type { LinearMentions } from '@/types/threads';

export function ticketCountLabel(count: number): string {
    return count === 0 ? 'Linear ticket' : count === 1 ? '1 ticket' : `${count} tickets`;
}

export function stateDotClass(stateType: string | null): string {
    switch (stateType) {
        case 'started':
            return 'bg-warn';
        case 'completed':
            return 'bg-merged';
        case 'canceled':
            return 'bg-faint';
        default:
            return 'border border-idle';
    }
}

/**
 * Turns each ticket name in rendered text, such as ENG-42, into a link to Linear. Only a team key of the workspace counts,
 * so UTF-8 stays text. Code, links and tags are left as written.
 */
export function linkLinearIssues(html: string, mentions: LinearMentions | null): string {
    if (mentions === null) {
        return html;
    }

    return html.replace(/<(pre|code|a)\b[\s\S]*?<\/\1>|<[^>]*>|(?<![\w-])([A-Z][A-Z0-9]*)-[1-9]\d*(?![\w-])/g, (match, _tag: string | undefined, teamKey: string | undefined) =>
        teamKey !== undefined && mentions.teamKeys.includes(teamKey) ? `<a href="${mentions.issueUrl}${match}" target="_blank" rel="noopener noreferrer" data-linear-issue="${match}">${match}</a>` : match,
    );
}
