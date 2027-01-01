import { useCallback, useEffect, useRef, useState } from 'react';
import { DIFF_UPDATED_EVENT } from '../changes/useThreadDiff';
import type { FileEntryData, FileScope, FileState, FileTreeResponse } from '@/types/thread-files';

/** Reads a JSON answer, keeping the body of 409 state answers (waking, destroyed, on_device). */
export async function fetchJson<T>(url: string, signal?: AbortSignal): Promise<{ status: number; body: T }> {
    const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
    const body = (await response.json().catch(() => ({}))) as T;

    return { status: response.status, body };
}

export type FileTree = {
    entriesByDirectory: Record<string, FileEntryData[]>;
    root: string;
    changedPaths: string[];
    addedPaths: string[];
    state: FileState;
    detail: FileTreeResponse | null;
    isLoading: boolean;
    error: string | null;
    /** A folder the browser never opens, with the reason Yak gives. */
    locked: { title: string; message: string } | null;
    expand: (path: string) => void;
};

/** Loads one directory per expansion. The scope root is the empty path. */
/** `repo` names another repository of the thread; null reads the primary one. A new `situation` of the thread reads the root again while no files could be shown. */
export function useFileTree(threadId: string, scope: FileScope, repo: string | null = null, situation = ''): FileTree {
    const [entriesByDirectory, setEntriesByDirectory] = useState<Record<string, FileEntryData[]>>({});
    const [root, setRoot] = useState('');
    const [changedPaths, setChangedPaths] = useState<string[]>([]);
    const [addedPaths, setAddedPaths] = useState<string[]>([]);
    const [state, setState] = useState<FileState>('ready');
    const [detail, setDetail] = useState<FileTreeResponse | null>(null);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [locked, setLocked] = useState<{ title: string; message: string } | null>(null);

    const load = useCallback(
        (path: string) => {
            setIsLoading(true);
            const query = new URLSearchParams({ scope, path, ...(repo === null ? {} : { repo }) });
            fetchJson<FileTreeResponse>(`/threads/${threadId}/files?${query}`)
                .then(({ status, body }) => {
                    if (status === 200 && body.entries) {
                        setEntriesByDirectory((current) => ({ ...current, [path]: body.entries ?? [] }));
                        if (path === '') {
                            setRoot(body.root ?? '');
                            setChangedPaths(body.changedPaths ?? []);
                            setAddedPaths(body.addedPaths ?? []);
                        }
                        setState('ready');
                        setError(null);
                        setLocked(null);
                    } else if (status === 403 && body.state === 'locked') {
                        setLocked({ title: body.title ?? "This folder can't be opened", message: body.message ?? '' });
                    } else if (status === 409 && body.state && body.state !== 'locked') {
                        setState(body.state);
                        setDetail(body);
                    } else {
                        setState('ready');
                        setError(body.message || `Request failed (${status})`);
                    }
                })
                .catch(() => setError('Request failed'))
                .finally(() => setIsLoading(false));
        },
        [threadId, scope, repo],
    );

    useEffect(() => {
        setEntriesByDirectory({});
        setState('ready');
        load('');
    }, [load]);

    const isUnavailable = state !== 'ready' || error !== null;
    const readFor = useRef(situation);
    useEffect(() => {
        if (readFor.current !== situation && isUnavailable) {
            load('');
        }
        readFor.current = situation;
    }, [situation, isUnavailable, load]);

    // The changed-file marks come with the root listing, so a fresh diff reads the root again.
    useEffect(() => {
        const onUpdated = (event: Event) => {
            if ((event as CustomEvent<string>).detail === threadId) {
                load('');
            }
        };
        window.addEventListener(DIFF_UPDATED_EVENT, onUpdated);
        return () => window.removeEventListener(DIFF_UPDATED_EVENT, onUpdated);
    }, [threadId, load]);

    const expand = useCallback(
        (path: string) => {
            if (entriesByDirectory[path] === undefined) {
                load(path);
            }
        },
        [entriesByDirectory, load],
    );

    return { entriesByDirectory, root, changedPaths, addedPaths, state, detail, isLoading, error, locked, expand };
}
