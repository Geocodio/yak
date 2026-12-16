import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { keepHeldRows } from '@/components/shell/heldRows';
import { asListTab, followOpenThread } from '@/components/shell/listTab';
import { heldThreadRows } from '@/lib/threadLifecycle';
import { THREAD_LIST_REFRESH_EVENT } from '@/lib/threadStar';
import { list } from '@/routes/threads';
import type { ThreadListData, ThreadListFilter } from '@/types/shell';

const REFRESH_INTERVAL_MS = 5000;
const REQUEST_TIMEOUT_MS = 20000;
const FILTERS_STORAGE_KEY = 'yak.threadList.filters';

type StoredFilters = { sources: string[]; starters: string[]; repos: string[] };

function readStoredFilters(): StoredFilters {
    try {
        const stored = JSON.parse(window.localStorage.getItem(FILTERS_STORAGE_KEY) ?? '{}');
        const asStrings = (value: unknown): string[] =>
            Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];

        return { sources: asStrings(stored?.sources), starters: asStrings(stored?.starters), repos: asStrings(stored?.repos) };
    } catch {
        return { sources: [], starters: [], repos: [] };
    }
}

/**
 * The sidebar thread list: starts from the shared first-paint data, then
 * refetches on filter change and every five seconds. A filter change aborts
 * the request in flight; a timed refresh waits for it, so a link slower than
 * the interval still gets answers.
 */
export function useThreadList(initial: ThreadListData | null, openThread: { threadId: string | null; listTab: unknown } = { threadId: null, listTab: null }) {
    const [storedFilters] = useState(readStoredFilters);
    const [initialFilter] = useState<ThreadListFilter>(() => (openThread.threadId === null ? null : asListTab(openThread.listTab)) ?? 'mine');
    const hasStoredFilters = storedFilters.sources.length > 0 || storedFilters.starters.length > 0 || storedFilters.repos.length > 0;
    const [data, setData] = useState<ThreadListData | null>(hasStoredFilters || initialFilter !== 'mine' ? null : initial);
    const [filter, setFilter] = useState<ThreadListFilter>(initialFilter);
    const [returnTo, setReturnTo] = useState<ThreadListFilter | null>(initialFilter === 'mine' ? null : 'mine');
    const followedThreadId = useRef(openThread.threadId);
    const [sources, setSources] = useState<string[]>(storedFilters.sources);
    const [starters, setStarters] = useState<string[]>(storedFilters.starters);
    const [repos, setRepos] = useState<string[]>(storedFilters.repos);
    const hasPicks = sources.length > 0 || starters.length > 0 || repos.length > 0;
    const [isLoading, setIsLoading] = useState(false);
    const controllerRef = useRef<AbortController | null>(null);
    const isFetching = useRef(false);
    const isFirstRun = useRef(true);

    // A different thread opens: show the tab that holds it, and keep the way back to the tab the person had.
    useEffect(() => {
        if (openThread.threadId === followedThreadId.current) {
            return;
        }
        const follow = followOpenThread({ openThreadId: openThread.threadId, followedThreadId: followedThreadId.current, listTab: openThread.listTab, currentTab: filter });
        followedThreadId.current = openThread.threadId;
        if (follow !== null) {
            setReturnTo(follow.returnTo);
            setFilter(follow.tab);
        }
    }, [openThread.threadId, openThread.listTab, filter]);

    const selectTab = (tab: ThreadListFilter) => {
        setReturnTo(null);
        setFilter(tab);
    };

    useEffect(() => {
        // Shared props refresh on every Inertia visit; follow them while the
        // default Mine list is showing.
        if (filter === 'mine' && !hasPicks && initial) {
            setData((current) => keepHeldRows(current, initial, heldThreadRows()));
        }
    }, [initial, filter, hasPicks]);

    useEffect(() => {
        try {
            window.localStorage.setItem(FILTERS_STORAGE_KEY, JSON.stringify({ sources, starters, repos }));
        } catch {
            // Storage is unavailable: the picks last for this page view only.
        }
    }, [sources, starters, repos]);

    const clearFilters = () => {
        setSources([]);
        setStarters([]);
        setRepos([]);
    };

    /** Shows a saved view: its tab and exactly its filters. */
    const applyView = (view: { filter: ThreadListFilter } & StoredFilters) => {
        selectTab(view.filter);
        setSources(view.sources);
        setStarters(view.starters);
        setRepos(view.repos);
    };

    useEffect(() => {
        const fetchList = async (showLoading: boolean) => {
            controllerRef.current?.abort();
            const controller = new AbortController();
            controllerRef.current = controller;
            if (showLoading) {
                setIsLoading(true);
            }
            isFetching.current = true;
            try {
                const response = await fetch(list.url({ query: { filter, sources, starters, repos } }), {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: AbortSignal.any([controller.signal, AbortSignal.timeout(REQUEST_TIMEOUT_MS)]),
                });
                if (response.ok) {
                    const next = (await response.json()) as ThreadListData;
                    setData((current) => keepHeldRows(current, next, heldThreadRows()));
                }
            } catch {
                // Aborted or offline: keep the rows already on screen.
            } finally {
                if (controllerRef.current === controller) {
                    isFetching.current = false;
                    setIsLoading(false);
                }
            }
        };

        const isInitialState = isFirstRun.current && !hasStoredFilters && initialFilter === 'mine';
        isFirstRun.current = false;
        const timeout = isInitialState ? null : window.setTimeout(() => void fetchList(true), 0);
        const interval = window.setInterval(() => !isFetching.current && void fetchList(false), REFRESH_INTERVAL_MS);

        const onRefresh = () => void fetchList(false);
        window.addEventListener(THREAD_LIST_REFRESH_EVENT, onRefresh);
        // A load of the whole page brings the default Mine list with it. Another list is read again then, so a row never
        // says something else than the page beside it.
        const isSharedList = filter === 'mine' && !hasPicks;
        const stopFollowing = isSharedList ? () => {} : router.on('finish', ({ detail: { visit } }) => {
            if (visit.completed && visit.method === 'get' && visit.only.length === 0) {
                onRefresh();
            }
        });

        return () => {
            stopFollowing();
            window.removeEventListener(THREAD_LIST_REFRESH_EVENT, onRefresh);
            if (timeout !== null) {
                window.clearTimeout(timeout);
            }
            window.clearInterval(interval);
            controllerRef.current?.abort();
        };
    }, [filter, sources, starters, repos]);

    return { data, filter, setFilter: selectTab, returnTo, sources, setSources, starters, setStarters, repos, setRepos, clearFilters, applyView, isLoading };
}
