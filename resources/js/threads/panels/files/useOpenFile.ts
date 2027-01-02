import { useCallback, useState } from 'react';
import type { FileContentData, FileScope, FileState, OpenFileData } from '@/types/thread-files';
import { fetchJson } from './useFileTree';

type ShowResponse = FileContentData & { state: FileState; canEdit: boolean; message?: string };

const NOT_OPENED = 'The file did not open. Try again.';

export type OpenFiles = {
    openFiles: OpenFileData[];
    activePath: string | null;
    /** Why the active file did not open. */
    error: string | null;
    open: (scope: FileScope, path: string) => void;
    close: (path: string) => void;
    reload: (path: string) => void;
    setActive: (path: string) => void;
    /** Swaps in newer content for an open file and makes its sha256 the new base for the next save. */
    rebase: (path: string, file: FileContentData) => void;
};

/** Open tabs of the Files panel. Each file keeps the sha256 it was opened with as `baseSha256`. */
export function useOpenFile(threadId: string, repo: string | null = null): OpenFiles {
    const [openFiles, setOpenFiles] = useState<OpenFileData[]>([]);
    const [scopes, setScopes] = useState<Record<string, FileScope>>({});
    const [activePath, setActivePath] = useState<string | null>(null);
    const [failure, setFailure] = useState<{ path: string; message: string } | null>(null);

    const fetchFile = useCallback(
        (scope: FileScope, path: string) => {
            const query = new URLSearchParams({ scope, path, ...(repo === null ? {} : { repo }) });
            fetchJson<ShowResponse>(`/threads/${threadId}/files/content?${query}`).then(({ status, body }) => {
                if (status !== 200) {
                    setFailure({ path, message: body.message || NOT_OPENED });
                    return;
                }
                setFailure(null);
                const file: OpenFileData = { ...body, baseSha256: body.sha256 };
                setOpenFiles((current) => (current.some((entry) => entry.path === path) ? current.map((entry) => (entry.path === path ? file : entry)) : [...current, file]));
            }).catch(() => setFailure({ path, message: NOT_OPENED }));
        },
        [threadId, repo],
    );

    const open = useCallback(
        (scope: FileScope, path: string) => {
            setScopes((current) => ({ ...current, [path]: scope }));
            setActivePath(path);
            fetchFile(scope, path);
        },
        [fetchFile],
    );

    const close = useCallback((path: string) => {
        setOpenFiles((current) => current.filter((entry) => entry.path !== path));
        setActivePath((current) => (current === path ? null : current));
    }, []);

    const reload = useCallback((path: string) => fetchFile(scopes[path] ?? 'repo', path), [fetchFile, scopes]);

    const rebase = useCallback((path: string, file: FileContentData) => {
        setOpenFiles((current) => current.map((entry) => (entry.path === path ? { ...entry, ...file, headContent: file.headContent ?? entry.headContent, baseSha256: file.sha256 } : entry)));
    }, []);

    return { openFiles, activePath, error: failure !== null && failure.path === activePath ? failure.message : null, open, close, reload, setActive: setActivePath, rebase };
}
