/** What the App and Video places of a review show. Mirrors app/Http/Resources/ReviewAppData.php. */
export type CaseAnswer = { output: string; exitCode: number | null };

export type CaseStep = { do: string; selector?: string; text?: string; name?: string; value?: string };

export type ReviewCase = {
    setId: number;
    key: string;
    name: string;
    kind: 'command' | 'email' | 'page' | 'request' | 'test';
    reason: string;
    source: { place: string; quote: string } | null;
    isOwn: boolean;
    setup: string;
    command: string | null;
    page: string | null;
    runs: number;
    standIns: string[];
    before: CaseAnswer | null;
    after: CaseAnswer | null;
};

export type ShownCase = {
    setId: number;
    key: string;
    status: 'failed' | 'ready' | 'setting';
    /** Changes with every set up, so the page opens again. */
    run: string;
    error: string | null;
    page: string;
    steps: CaseStep[];
    expect: string[];
    ran: { command: string; output: string; ok: boolean }[];
    answer: CaseAnswer | null;
};

export type ReviewCopy = {
    state: 'asleep' | 'failed' | 'running' | 'starting' | 'waiting';
    step: 'copy' | 'data' | 'start' | null;
    startedAt: number | null;
    code: string | null;
    reason: string | null;
    host: string;
    sha: string | null;
    hasNewCommits: boolean;
    /** The next case that the person picks replaces the sandbox, and with it every open shell. */
    startsOver: boolean;
    /** The person opened a terminal in it, so its data can be changed. */
    hadShell: boolean;
    shown: ShownCase | null;
};

export type ReviewVideo = { state: 'failed' | 'none' | 'ready' | 'recording'; step: 'film' | 'queue' | 'render' | 'start' | null; startedAt: number | null; error: string | null; url: string | null; posterUrl: string | null };

export type ReviewAppState = {
    canRun: boolean;
    copies: { head: ReviewCopy | null; base: ReviewCopy | null };
    picking: { state: 'failed' | 'none' | 'picking' | 'ready'; error: string | null; notes: string[] };
    cases: ReviewCase[];
    ownRequests: { setId: number; request: string; state: 'failed' | 'picking'; error: string | null }[];
    video: ReviewVideo;
};

export type Side = 'base' | 'head';
