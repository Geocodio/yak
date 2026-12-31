import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { keepHeldRows, withoutHiddenRows } from '@/components/shell/heldRows';
import { unclaimed } from '@/components/errorFixes/errorFixes';
import { asListTab, followOpenThread } from '@/components/shell/listTab';
import { NO_FILTERS, readFilters, type ThreadFilters } from '@/components/shell/threadFilters';
import { badgeCount } from '@/components/shell/threadStates';
import { heldThreadRows, hiddenThreadRows } from '@/lib/threadLifecycle';
import { THREAD_LIST_REFRESH_EVENT } from '@/lib/threadStar';
import { list } from '@/routes/threads';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { SharedProps } from '@/types/shared';
import type { ThreadListData, ThreadListFilter } from '@/types/shell';

/** The safety net under the live channel, which tells the list when it changed. */
const REFRESH_INTERVAL_MS = 60000;
const LIST_CHANGED_EVENT = '.thread-list.changed';
const REQUEST_TIMEOUT_MS = 20000;
const FILTERS_STORAGE_KEY = 'yak.threadList.filters';

/** The counts of the list on screen, so the badges change in the same frame as the groups. */
let liveAttentionCount: number | undefined;
let liveUnclaimedErrorCount: number | undefined;
const badgeListeners = new Set<() => void>();

function publishBadgeCounts(attentionCount: number | undefined, unclaimedErrorCount: number | undefined): void {
    liveAttentionCount = attentionCount;
    liveUnclaimedErrorCount = unclaimedErrorCount;
    badgeListeners.forEach((listener) => listener());
}

function listenToBadges(listener: () => void): () => void {
    badgeListeners.add(listener);

    return () => badgeListeners.delete(listener);
}

/** The number on the Threads badge: the open list's live count, else the one the page brought. */
export function useBadgeCount(props: Pick<SharedProps, 'nav' | 'threadList'>): number | undefined {
    const live = useSyncExternalStore(listenToBadges, () => liveAttentionCount);

    return live ?? badgeCount(props.nav, props.threadList);
}

/**
 * How many errors in Observations wait for somebody to claim them.
 * shortcut: only the unfiltered Mine list has the errors, so beside another list the count is that of the last visit; send the count with every list once that is too old.
 */
export function useUnclaimedErrorCount({ threadList }: Pick<SharedProps, 'threadList'>): number {
    const live = useSyncExternalStore(listenToBadges, () => liveUnclaimedErrorCount);

    return live ?? unclaimed(threadList?.errorFixes ?? []).length;
}

/** The list last on screen, for the title of a thread that is still on its way. */
let shownList: ThreadListData | null = null;

export function shownThreadList(): ThreadListData | null {
    return shownList;
}

/** The filters and the saved view the person last had on this device. */
function readStored(): { filters: ThreadFilters; viewId: number | null } {
    try {
        const stored = JSON.parse(window.localStorage.getItem(FILTERS_STORAGE_KEY) ?? '{}');

        return { filters: readFilters(stored), viewId: typeof stored?.viewId === 'number' ? stored.viewId : null };
    } catch {
        return { filters: NO_FILTERS, viewId: null };
    }
}

/** The filters the server applies. The page applies the others to the rows it has. */
const hasServerFilters = ({ sources, starters, repos }: ThreadFilters): boolean => sources.length > 0 || starters.length > 0 || repos.length > 0;

/**
 * The sidebar thread list: starts from the shared first-paint data, then
 * refetches on filter change, when the server says on the person's channel that
 * the list changed, and every minute while the tab is visible. A filter change
 * aborts the request in flight; a background refresh waits for it, so a link
 * slower than the interval still gets answers.
 */
export function useThreadList(initial: ThreadListData | null, openThread: { threadId: string | null; listTab: unknown } = { threadId: null, listTab: null }) {
    const [stored] = useState(readStored);
    // A saved view comes back with its own tab, as its filters belong to that list.
    const [homeTab] = useState<ThreadListFilter>(() => asListTab(initial?.views.find((view) => view.id === stored.viewId && !view.isHidden)?.filter) ?? 'mine');
    const [initialFilter] = useState<ThreadListFilter>(() => (openThread.threadId === null ? null : asListTab(openThread.listTab)) ?? homeTab);
    const hasStoredFilters = hasServerFilters(stored.filters);
    const [data, setData] = useState<ThreadListData | null>(hasStoredFilters || initialFilter !== 'mine' ? null : initial);
    const [filter, setFilter] = useState<ThreadListFilter>(initialFilter);
    const [returnTo, setReturnTo] = useState<ThreadListFilter | null>(initialFilter === homeTab ? null : homeTab);
    const followedThreadId = useRef(openThread.threadId);
    const [filters, setFilters] = useState<ThreadFilters>(stored.filters);
    const [viewId, setViewId] = useState<number | null>(stored.viewId);
    const { sources, starters, repos } = filters;
    const hasPicks = hasServerFilters(filters);
    const [isLoading, setIsLoading] = useState(false);
    /** The list for a newly picked tab or filter did not arrive, so the rows on screen are of another list. */
    const [hasFailed, setHasFailed] = useState(false);
    /** Grows with each answer for a newly picked tab or filter, so the list knows those rows did not just arrive. */
    const [listGeneration, setListGeneration] = useState(0);
    const isNewListPending = useRef(false);
    const sharedListFor = useRef({ filter, hasPicks });
    const controllerRef = useRef<AbortController | null>(null);
    const isFetching = useRef(false);
    const pendingRefresh = useRef(false);
    const isFirstRun = useRef(true);
    const userId = usePage<SharedProps>().props.auth.user?.id;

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

    useEffect(() => {
        publishBadgeCounts(data?.attentionCount, data === null || filter !== 'mine' || hasPicks ? undefined : unclaimed(data.errorFixes ?? []).length);
        shownList = data ?? shownList;
    }, [data, filter, hasPicks]);
    useEffect(() => () => publishBadgeCounts(undefined, undefined), []);

    const selectTab = (tab: ThreadListFilter) => {
        setReturnTo(null);
        setFilter(tab);
    };

    useEffect(() => {
        // Shared props refresh on every Inertia visit; follow them while the
        // default Mine list is showing.
        if (filter === 'mine' && !hasPicks && initial) {
            setData((current) => withoutHiddenRows(keepHeldRows(current, initial, heldThreadRows()), hiddenThreadRows()));
            if (sharedListFor.current.filter !== filter || sharedListFor.current.hasPicks !== hasPicks) {
                setListGeneration((generation) => generation + 1);
            }
        }
        sharedListFor.current = { filter, hasPicks };
    }, [initial, filter, hasPicks]);

    useEffect(() => {
        try {
            window.localStorage.setItem(FILTERS_STORAGE_KEY, JSON.stringify({ ...filters, viewId }));
        } catch {
            // Storage is unavailable: the picks last for this page view only.
        }
    }, [filters, viewId]);

    /** Shows a saved view: its tab and exactly its filters. */
    const applyView = (id: number, tab: ThreadListFilter, next: ThreadFilters) => {
        selectTab(tab);
        setFilters(next);
        setViewId(id);
    };

    useEffect(() => {
        const fetchList = async (showLoading: boolean) => {
            controllerRef.current?.abort();
            const controller = new AbortController();
            controllerRef.current = controller;
            if (showLoading) {
                setIsLoading(true);
                setHasFailed(false);
                // Whatever answers next for this tab or filter, this fetch or a later refresh if it fails, is that
                // list, not rows arriving on it.
                isNewListPending.current = true;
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
                    // Grows with the rows it describes: a draw between the start and the answer cannot use it up.
                    if (isNewListPending.current) {
                        isNewListPending.current = false;
                        setListGeneration((generation) => generation + 1);
                    }
                    setData((current) => withoutHiddenRows(keepHeldRows(current, next, heldThreadRows()), hiddenThreadRows()));
                    setHasFailed(false);
                } else if (showLoading) {
                    setHasFailed(true);
                }
            } catch {
                // Aborted or offline: keep the rows already on screen. A quiet refresh tries again by itself, so only a
                // list the person asked for says that it did not load.
                if (showLoading && !controller.signal.aborted) {
                    setHasFailed(true);
                }
            } finally {
                if (controllerRef.current === controller) {
                    isFetching.current = false;
                    setIsLoading(false);
                    // A change that arrived mid-flight was not in this answer, so read once more.
                    if (pendingRefresh.current) {
                        pendingRefresh.current = false;
                        void fetchList(false);
                    }
                }
            }
        };

        const isInitialState = isFirstRun.current && !hasStoredFilters && initialFilter === 'mine';
        isFirstRun.current = false;
        const timeout = isInitialState ? null : window.setTimeout(() => void fetchList(true), 0);
        const refreshQuietly = () => !isFetching.current && void fetchList(false);
        const stopPolling = pollWhileVisible(refreshQuietly, { intervalMs: REFRESH_INTERVAL_MS });
        const echo = userId === undefined ? null : getEcho();
        const refreshOnChange = () => {
            if (isFetching.current) {
                pendingRefresh.current = true;
            } else {
                void fetchList(false);
            }
        };
        const channel = echo?.private(`user.${userId}`).listen(LIST_CHANGED_EVENT, refreshOnChange);

        const onRefresh = () => void fetchList(false);
        window.addEventListener(THREAD_LIST_REFRESH_EVENT, onRefresh);
        // A load of the whole page brings the default Mine list with it. Another list is read again then, so a row never
        // says something else than the page beside it.
        const isSharedList = filter === 'mine' && !hasPicks;
        const stopFollowing = isSharedList ? () => {} : router.on('finish', ({ detail: { visit } }) => {
            if (visit.completed && visit.method === 'get' && visit.only.length === 0 && visit.headers.Purpose !== 'prefetch') {
                onRefresh();
            }
        });

        return () => {
            stopFollowing();
            window.removeEventListener(THREAD_LIST_REFRESH_EVENT, onRefresh);
            if (timeout !== null) {
                window.clearTimeout(timeout);
            }
            stopPolling();
            // Other parts of the page listen on the same channel, so only this listener goes.
            channel?.stopListening(LIST_CHANGED_EVENT, refreshOnChange);
            controllerRef.current?.abort();
        };
    }, [filter, sources, starters, repos, userId, initialFilter, hasStoredFilters, hasPicks]);

    return { data, filter, setFilter: selectTab, returnTo, filters, setFilters, viewId, setViewId, applyView, isLoading, hasFailed, listGeneration };
}
