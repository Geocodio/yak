/** Mirrors `RemoteRead::read()` (PHP `FetchedData`). */
export type Fetched<T> = {
    state: 'loading' | 'ready' | 'refreshing' | 'unreachable';
    data: T | null;
    updatedAt: string | null;
    error: string | null;
};

/** Mirrors `ActionRunData::for()`. */
export type ActionRun = {
    id: number;
    kind: string;
    status: 'pending' | 'done' | 'failed';
    message: string | null;
    result: Record<string, unknown> | null;
    startedAt: string;
    finishedAt: string | null;
};
