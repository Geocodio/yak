export type ObservationCheck = { label: string; state: 'passed' | 'stopped' | 'acted' };

export type ObservationFact = { label: string; values: string[]; isCode: boolean; url: string | null };

export type ObservationThreadState = 'merged' | 'review' | 'declined' | 'closed' | 'answer' | 'approval' | 'ci' | 'working' | 'finished' | 'failed' | 'stopped';

export type ObservationThread = {
    url: string | null;
    state: ObservationThreadState;
    pullRequest: { number: number | null; url: string } | null;
    finding: string | null;
    openedAt: string | null;
    pullRequestOpenedAt: string | null;
    mergedAt: string | null;
    finishedAt: string | null;
};

/** The short line under the row that opened a thread, for each time Yak found the same thing again and took no action. */
export type ObservationFollowUp = {
    id: number;
    kindLabel: string;
    why: string;
    createdAt: string;
    createdTooltip: string;
    referenceUrl: string | null;
    sourceGroup: string;
    sourceLabel: string;
};

export type ObservationRow = {
    id: number;
    repo: string | null;
    source: string;
    sourceLabel: string;
    sourceGroup: string;
    /** `github_actions`, `drone` or `none` for a CI row, else null. */
    ciSystem: string | null;
    followUps: ObservationFollowUp[];
    /** All the follow-ups of this row; `followUps` holds only the newest of them. */
    followUpTotal: number;
    kind: string;
    kindLabel: string;
    outcome: 'acted' | 'declined' | string;
    summary: string;
    subject: string | null;
    referenceUrl: string | null;
    taskId: number | null;
    title: string;
    reason: string;
    why: string;
    checks: ObservationCheck[];
    facts: ObservationFact[];
    error: string | null;
    thread: ObservationThread | null;
    createdAgo: string;
    createdAt: string;
    createdTooltip: string;
};

export type ObservationPage = {
    data: ObservationRow[];
    current_page: number;
    last_page: number;
};

/** The last seven days in numbers, for the repository and source that the page is filtered to. */
export type ObservationWeek = {
    hours: { at: string; acted: number; declined: number }[];
    acted: number;
    declined: number;
    reasons: { reason: string; label: string; count: number }[];
    threads: { state: ObservationThreadState; count: number }[];
};

export type ObservationFilterValues = {
    repo: string;
    outcome: string;
    source: string;
    reason: string;
    thread: string;
    /** ISO time in UTC: only what happened before it. */
    until: string;
    search: string;
};

export type ObservationFilters = ObservationFilterValues & {
    options: { repos: string[]; sources: { value: string; label: string }[] };
};
