import { usePage } from "@inertiajs/react";
import { threadIdOfUrl } from "@/components/shell/threadUrl";
import {
    Button,
    IconButton,
    Skeleton,
    Tooltip,
    cn,
} from "@geocodio/console-ui";
import { useEffect, useRef, type ReactNode } from "react";
import { ArrowLeft, PanelLeftClose, Plus, Search } from "lucide-react";
import { shortcutLabel } from "@/commandPalette/shortcuts";
import { isMacPlatform } from "@/commandPalette/platform";
import { TAB_LABELS, asListTab } from "@/components/shell/listTab";
import { YOUR_PROJECTS_KEY, YourProjects } from "@/components/projects/YourProjects";
import { isSameState, stateOfView } from "@/components/shell/savedViews";
import { NO_FILTERS, narrowList } from "@/components/shell/threadFilters";
import { ThreadGroup } from "@/components/shell/ThreadGroup";
import { repoNamer } from "@/components/shell/repoNames";
import { calmCount, isFolded, legacyGroups, listGroups } from "@/components/shell/threadStates";
import { filterNames, threadViewSections } from "@/components/shell/threadViewSections";
import { useListMotion, useListPreferences } from "@/components/shell/useListLayout";
import { useThreadViewActions } from "@/components/shell/ThreadViews";
import { useKeepThreadSeen } from "@/components/shell/useMarkThreadSeen";
import { useThreadList } from "@/components/shell/useThreadList";
import { openNewThread, openPalette } from "@/components/Sidebar";
import { ShownFilters, ViewMenu } from "@/components/viewMenu/ViewMenu";
import { refreshThreadList } from "@/lib/threadStar";
import { OPENING_PAGE } from "@/threads/openThread";
import type { SharedProps } from "@/types/shared";
import type { ThreadListFilter, ThreadListView } from "@/types/shell";

/** A grouping already says these of every row, so the row leaves them out. */
const SAID_BY_GROUP = { repo: "repo", source: "source", starter: "starter" } as const;

/** How wide the title and the line of each row are while the list loads. */
const LOADING_ROWS = [["w-[78%]", "w-[52%]"], ["w-[62%]", "w-[38%]"], ["w-[88%]", "w-[60%]"], ["w-[70%]", "w-[50%]"], ["w-[84%]", "w-[44%]"]];

/** Words that stand where rows would, on the line of the row titles. */
function ListNote({ title, testId, children }: { title: string; testId: string; children?: ReactNode }) {
    return (
        <div data-list-part="note" className="flex flex-col items-start gap-0.5 px-2.5 pt-2 pb-1 text-[12px] text-muted" data-testid={testId}>
            <p className="text-[13px] font-medium text-body">{title}</p>
            {children}
        </div>
    );
}

export function ThreadListPanel({
    onCollapse,
    touch = false,
    isPage = false,
}: {
    onCollapse?: () => void;
    touch?: boolean;
    /** The list is the page itself, above the tab bar of a phone, which has New thread. */
    isPage?: boolean;
}) {
    const { props, url, component } = usePage<SharedProps>();
    const activeThreadId = threadIdOfUrl(url);
    // The row lights up at once; the tab to follow and the seen mark wait for the thread itself.
    const openThreadId = component === OPENING_PAGE ? null : activeThreadId;
    // Mine shows the threads that need an owner to everybody, so opening one does not leave Mine.
    const isInNeedsOwner = props.threadList?.needsOwner?.some((row) => row.id === activeThreadId || row.children.some((child) => child.id === activeThreadId)) ?? false;
    const {
        data: latest,
        filter,
        setFilter,
        returnTo,
        filters,
        setFilters,
        viewId,
        setViewId,
        applyView,
        isLoading,
        hasFailed,
        listGeneration,
    } = useThreadList(props.threadList, { threadId: openThreadId, listTab: isInNeedsOwner ? 'mine' : ((props as { listTab?: unknown }).listTab ?? null) });
    const views = (latest ?? props.threadList)?.views ?? [];
    // A thread that opens in another tab takes the list away from the view until the person goes back.
    const activeView = views.find((view) => view.id === viewId && !view.isHidden && (asListTab(view.filter) ?? 'mine') === filter) ?? null;
    const { hasStates, own, arrangement, arrange, resetView, collapsed, toggleGroup } = useListPreferences(latest ?? props.threadList, activeView);
    const listRef = useRef<HTMLDivElement>(null);
    const data = useListMotion(listRef, latest, listGeneration);
    const viewerStarterKey = props.auth.user
        ? `user:${props.auth.user.id}`
        : null;
    const narrowed = data === null ? null : narrowList(data, filters);
    const groups = narrowed === null ? [] : hasStates ? listGroups(narrowed, arrangement, viewerStarterKey) : legacyGroups(narrowed);
    const repoName = repoNamer(groups.flatMap((group) => [...group.rows, ...group.pullRequests].map(({ repo }) => repo)));
    const said = [arrangement.grouping, arrangement.subgroup].map((level) => (level !== null && level in SAID_BY_GROUP ? SAID_BY_GROUP[level as keyof typeof SAID_BY_GROUP] : null));
    const details = arrangement.details.filter((detail) => !said.includes(detail as (typeof said)[number]));
    const shownFilters = filterNames(filters, data, viewerStarterKey);
    const hasFilters = shownFilters.length > 0;
    const current = { tab: filter, filters, arrangement };
    const isEdited = activeView !== null && !isSameState(stateOfView(activeView, own), current);
    const clearFilters = () => setFilters(NO_FILTERS);
    const leaveView = () => {
        setViewId(null);
        clearFilters();
    };
    useKeepThreadSeen(openThreadId, data);
    const hasNoThreadsAtAll =
        data !== null && !data.hasAnyThreads;
    const isEmpty = data !== null && groups.length === 0;
    const firstAside = groups.findIndex((group) => group.isAside);
    // Only the whole of Mine in its own groups can say that nothing waits for the person.
    const busyWith = hasStates && filter === "mine" && activeView === null && !hasFilters && arrangement.grouping === "state" ? calmCount(groups) : null;
    const scrolledFor = useRef<string | null>(null);
    // The open thread scrolls into view once; a tab the person picks afterwards keeps its own scroll.
    useEffect(() => {
        if (activeThreadId === null || scrolledFor.current === activeThreadId || data === null) {
            return;
        }
        const row = listRef.current?.querySelector(`[data-testid="thread-row-${activeThreadId}"]`);
        if (row) {
            scrolledFor.current = activeThreadId;
            row.scrollIntoView({ block: "nearest" });
        }
    }, [activeThreadId, data]);
    const pickTab = (tab: ThreadListFilter) => {
        scrolledFor.current = activeThreadId;
        if (viewId !== null) {
            leaveView();
        }
        setFilter(tab);
    };
    const pickView = (view: ThreadListView) => {
        const { tab, filters: saved } = stateOfView(view, own);
        scrolledFor.current = activeThreadId;
        resetView();
        applyView(view.id, tab, saved);
    };
    const viewActions = useThreadViewActions({
        views,
        active: activeView,
        isEdited,
        current,
        onSaved: setViewId,
        onLeave: leaveView,
    });
    const title = hasNoThreadsAtAll ? (
        <span className="flex-1 px-2 text-[15px] font-semibold tracking-tight">Threads</span>
    ) : (
        <ViewMenu
            title={activeView?.name ?? TAB_LABELS[filter]}
            note={isEdited ? "edited" : undefined}
            sections={[
                ...threadViewSections({ data, tab: filter, activeView, filters, arrangement, canArrange: hasStates, viewerStarterKey, onTab: pickTab, onView: pickView, onFilters: setFilters, onArrange: arrange }),
                viewActions.section,
            ]}
            testId="thread-view-menu"
            className="flex-1"
        />
    );
    const iconButton = cn("size-[30px] text-muted hover:text-body", touch && "size-10");

    return (
        <div
            className="flex min-h-0 flex-1 flex-col"
            data-testid="thread-list-panel"
        >
            {isPage ? (
                <header className="flex h-[57px] shrink-0 items-center gap-1 border-b border-hair pr-2 pl-3 [&_[data-testid=thread-view-menu]]:text-[17px]">
                    <h1 className="sr-only">Threads</h1>
                    {title}
                    <button type="button" onClick={openPalette} aria-label="Search" className="ml-auto flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="thread-search-button">
                        <Search size={20} aria-hidden />
                    </button>
                </header>
            ) : (
                <div className="group/header flex h-[52px] shrink-0 items-center gap-1 px-2.5">
                    {title}
                    {onCollapse ? (
                        // It keeps its place while it is hidden, so that nothing moves when a pointer comes here.
                        <IconButton
                            label="Hide threads"
                            onClick={onCollapse}
                            className={cn(iconButton, "opacity-0 transition-[opacity,color,background-color] group-hover/header:opacity-100 focus-visible:opacity-100 pointer-coarse:opacity-100")}
                            data-testid="collapse-thread-list"
                        >
                            <PanelLeftClose size={16} aria-hidden />
                        </IconButton>
                    ) : null}
                    <Tooltip
                        label={`Search ${shortcutLabel("openPalette", isMacPlatform())}`}
                    >
                        <IconButton label="Search" onClick={openPalette} className={iconButton} data-testid="thread-search-button">
                            <Search size={16} aria-hidden />
                        </IconButton>
                    </Tooltip>
                    <Tooltip
                        label={`New thread ${shortcutLabel("newThread", isMacPlatform())}`}
                    >
                        <Button
                            variant="secondary"
                            icon={<Plus size={14} />}
                            onClick={() => openNewThread()}
                            aria-label="New thread"
                            className={cn("h-[30px] pr-3 pl-2", touch && "h-10")}
                            data-testid="new-thread"
                        >
                            New
                        </Button>
                    </Tooltip>
                </div>
            )}
            {viewActions.dialogs}
            <div className={cn('flex flex-col items-start gap-2 px-2.5 not-empty:pb-2', isPage && 'not-empty:pt-2')}>
                <ShownFilters filters={shownFilters} onClear={clearFilters} testId="thread-view-menu" className="max-w-full bg-panel-2 px-2 text-body max-md:h-10" />
                {!hasNoThreadsAtAll && returnTo !== null && returnTo !== filter ? (
                    <div
                        role="status"
                        className="flex w-full min-w-0 items-center justify-between gap-2 rounded-control bg-panel-2 px-2 py-1 text-[12px] text-muted"
                        data-testid="thread-list-back"
                    >
                        <span className="min-w-0 truncate">This thread is in {TAB_LABELS[filter]}</span>
                        <button
                            type="button"
                            onClick={() => setFilter(returnTo)}
                            className="inline-flex shrink-0 items-center gap-1 rounded-control font-medium text-body hover:underline"
                            data-testid="thread-list-back-button"
                        >
                            <ArrowLeft size={12} aria-hidden />
                            Back to {TAB_LABELS[returnTo]}
                        </button>
                    </div>
                ) : null}
                {!hasNoThreadsAtAll && hasFailed ? (
                    <div
                        role="alert"
                        className="flex w-full items-center justify-between gap-2 pl-2 text-[12px] text-body"
                        data-testid="thread-list-failed"
                    >
                        <span>Could not load this list.</span>
                        <Button variant="secondary" onClick={refreshThreadList}>
                            Try again
                        </Button>
                    </div>
                ) : null}
            </div>
            <div ref={listRef} className="relative min-h-0 flex-1 overflow-y-auto px-2 pb-3">
                {/* On a first visit there is nothing a project could hold. */}
                {data?.projects !== undefined && (!hasNoThreadsAtAll || data.projects.openCount > 0) ? (
                    <YourProjects projects={data.projects} activePath={url.split("?")[0].split("#")[0]} isFolded={collapsed.includes(YOUR_PROJECTS_KEY)} onToggle={() => toggleGroup(YOUR_PROJECTS_KEY)} isGroupedByProject={arrangement.grouping === "project"} />
                ) : null}
                {(data === null && !hasFailed) || (isLoading && isEmpty) ? (
                    <div
                        role="status"
                        aria-label="Loading threads"
                        className="flex flex-col gap-[22px] px-2.5 pt-3"
                        data-testid="thread-list-loading"
                    >
                        {LOADING_ROWS.map(([titleWidth, lineWidth]) => (
                            <div key={titleWidth} className="grid grid-cols-[14px_1fr] items-center gap-x-2.5 gap-y-1.5">
                                <Skeleton className="size-3.5 rounded-pill bg-hair-strong" />
                                <Skeleton className={cn("h-[11px] bg-hair-strong", titleWidth)} />
                                <Skeleton className={cn("col-start-2 h-[9px] bg-hair-strong", lineWidth)} />
                            </div>
                        ))}
                    </div>
                ) : hasNoThreadsAtAll ? (
                    <ListNote title="Your threads come here." testId="thread-list-quiet-empty" />
                ) : data === null ? null : isEmpty ? (
                    <ListNote title={hasFilters ? "No threads match these filters" : "No threads here"} testId="thread-list-empty">
                        {hasFilters ? (
                            <Button
                                variant="secondary"
                                onClick={clearFilters}
                                className="mt-1.5"
                            >
                                Clear filters
                            </Button>
                        ) : (
                            <p>Pick another view at the top to see more threads.</p>
                        )}
                    </ListNote>
                ) : (
                    <>
                        {busyWith === null ? null : (
                            <ListNote title="Nothing is waiting for you" testId="thread-list-calm">
                                {busyWith > 0 ? <p>Yak is busy with {busyWith} {busyWith === 1 ? "thread" : "threads"}.</p> : null}
                            </ListNote>
                        )}
                        {groups.map((group, index) => (
                            <ThreadGroup
                                key={group.key}
                                group={group}
                                isCollapsed={isFolded(group, collapsed)}
                                onToggle={() => toggleGroup(group.key)}
                                hasLine={index > 0 && index === firstAside}
                                activeThreadId={activeThreadId}
                                details={details}
                                repoName={repoName}
                                isGroupedByProject={arrangement.grouping === "project"}
                            />
                        ))}
                    </>
                )}
            </div>
        </div>
    );
}
