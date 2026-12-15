import type { ApiRequestsCardLine } from '../../types/thread-events.ts';

type Line = Pick<ApiRequestsCardLine, 'expectedStatus' | 'status'>;

/** True when the request gave the status that Claude expected. A request without an answer did not. */
export function gaveExpectedStatus(line: Line): boolean {
    return line.status !== null && line.status === line.expectedStatus;
}

export function cardTitle(count: number): string {
    return count === 1 ? '1 API request' : `${count} API requests`;
}

/** The sentence on the right of the title; a code change after the sends wins over the statuses. */
export function cardSummary(lines: Line[], isStale: boolean): string {
    const missed = lines.filter((line) => !gaveExpectedStatus(line)).length;

    if (isStale) {
        return 'Sent before the last code change';
    }

    return missed === 0 ? 'All gave the expected status' : `${missed} did not give the expected status`;
}

/** "Expected 422, got 200" under a line that missed its status; null when it did not. */
export function differenceOf(line: Line): string | null {
    if (gaveExpectedStatus(line)) {
        return null;
    }

    return `Expected ${line.expectedStatus ?? 'a status'}, got ${line.status ?? 'no answer'}`;
}

export function comparisonText(comparison: 'same' | 'changed'): string {
    return comparison === 'same' ? 'Same response as before the change' : 'The response changed';
}

/** "status: shipped", with the last part of the path as the name; a path that is not in the response says so, and a value that cannot be read says why. */
export function shownText(show: { path: string; value: string | null; isUnknown: boolean }): string {
    if (show.isUnknown) {
        return `${show.path.split('.').at(-1)}: not shown, the body was cut or is not JSON`;
    }

    return show.value === null ? `${show.path} is not in the response` : `${show.path.split('.').at(-1)}: ${show.value}`;
}
