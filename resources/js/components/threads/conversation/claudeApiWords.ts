import type { ClaudeApiCause, ThreadEventDataMap } from '@/types/thread-events';

const NOW: Record<ClaudeApiCause, string> = {
    overloaded: 'Claude is overloaded',
    rate_limited: 'Claude is limiting requests',
    server_error: 'Claude’s API has a problem',
    unreachable: 'Claude cannot be reached',
    yak_connection: 'Yak’s connection to Claude is down',
};

const PAST: Record<ClaudeApiCause, string> = {
    overloaded: 'Claude’s API was overloaded',
    rate_limited: 'Claude’s API was limiting requests',
    server_error: 'Claude’s API had a problem',
    unreachable: 'Claude’s API could not be reached',
    yak_connection: 'Yak’s own connection to Claude was down',
};

/** What the live row says while Claude Code tries a request again. */
export function retryingWords({ cause, attempt, maxRetries }: { cause: ClaudeApiCause; attempt: number; maxRetries: number }): string {
    return `${NOW[cause]}. Trying again (${attempt} of ${maxRetries})`;
}

/** What the row says that stays where Claude paused. */
export function claudeBackWords({ cause, seconds }: ThreadEventDataMap['claude.back']): { title: string; reason: string } {
    if (cause === 'reconnected') {
        return { title: 'Yak reconnected to Claude', reason: 'The connection of this session had ended, so Yak started it again and went on.' };
    }

    const minutes = Math.max(1, Math.round(seconds / 60));

    return { title: 'Yak went on after a wait', reason: `${PAST[cause]} for ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}.` };
}
