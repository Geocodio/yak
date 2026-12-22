import { usePage } from "@inertiajs/react";
import { threadIdOfUrl } from "@/components/shell/threadUrl";
import {
    Button,
    IconButton,
    Skeleton,
    Tooltip,
    cn,
} from "@geocodio/console-ui";
import { useEffect, useRef } from "react";
import { ArrowLeft, CalendarDays, ListTree, PanelLeftClose, Plus, Search, X } from "lucide-react";
import { shortcutLabel } from "@/commandPalette/shortcuts";
import { isMacPlatform } from "@/commandPalette/platform";
import { ThreadFilterMenu, filterKeyLabel, starterLabel } from "@/components/shell/ThreadFilterMenu";
import { TAB_LABELS } from "@/components/shell/listTab";
import { ThreadGroup } from "@/components/shell/ThreadGroup";
import { legacyGroups, listGroups } from "@/components/shell/threadStates";
import { useListMotion, useListPreferences } from "@/components/shell/useListLayout";
import { ThreadViews } from "@/components/shell/ThreadViews";
import { useKeepThreadSeen } from "@/components/shell/useMarkThreadSeen";
import { useThreadList } from "@/components/shell/useThreadList";
import { openNewThread, openPalette } from "@/components/Sidebar";
import type { SharedProps } from "@/types/shared";
import type { ThreadListFilter, ThreadListGrouping } from "@/types/shell";

const FILTERS: { value: ThreadListFilter; label: string }[] = [
    { value: "mine", label: "Mine" },
    { value: "everyone", label: "Everyone" },
    { value: "closed", label: "Closed" },
];

const GROUPINGS: { value: ThreadListGrouping; label: string; icon: typeof ListTree }[] = [
    { value: "state", label: "State", icon: ListTree },
    { value: "date", label: "Date", icon: CalendarDays },
];

const SEGMENT = "flex items-center justify-center gap-1 whitespace-nowrap rounded-control px-1.5 py-0.5 text-[12px] text-muted hover:text-body";
const SEGMENT_ON = "bg-panel font-medium text-body shadow-card";

export function ThreadListPanel({
    onCollapse,
    touch = false,
}: {
    onCollapse?: () => void;
    touch?: boolean;
}) {
    const { props, url } = usePage<SharedProps>();
    const activeThreadId = threadIdOfUrl(url);
    // Mine shows the threads that need an owner to everybody, so opening one does not leave Mine.
    const isInNeedsOwner = props.threadList?.needsOwner?.some((row) => row.id === activeThreadId || row.children.some((child) => child.id === activeThreadId)) ?? false;
    const {
        data: latest,
        filter,
        setFilter,
        returnTo,
        sources,
        setSources,
        starters,
        setStarters,
        repos,
        setRepos,
        clearFilters,
        applyView,
        isLoading,
        listGeneration,
    } = useThreadList(props.threadList, { threadId: activeThreadId, listTab: isInNeedsOwner ? 'mine' : ((props as { listTab?: unknown }).listTab ?? null) });
    const { hasStates, grouping, collapsed, pickGrouping, showGrouping, toggleGroup } = useListPreferences(latest ?? props.threadList);
    const data = useListMotion(latest, grouping, listGeneration);
    const groups = data === null ? [] : hasStates ? listGroups(data, grouping) : legacyGroups(data);
    const viewerStarterKey = props.auth.user
        ? `user:${props.auth.user.id}`
        : null;
    const hasFilters = sources.length > 0 || starters.length > 0 || repos.length > 0;
    const chips = [
        ...repos.map((key) => ({
            key: `repo:${key}`,
            label: key,
            remove: () => setRepos(repos.filter((item) => item !== key)),
        })),
        ...sources.map((key) => ({
            key: `source:${key}`,
            label:
                data?.facets.sources.find((option) => option.key === key)
                    ?.label ?? filterKeyLabel(key),
            remove: () => setSources(sources.filter((item) => item !== key)),
        })),
        ...starters.map((key) => ({
            key: `starter:${key}`,
            label: starterLabel(
                key,
                data?.facets.starters.find((option) => option.key === key)
                    ?.name ?? filterKeyLabel(key),
                viewerStarterKey,
            ),
            remove: () =>
                setStarters(starters.filter((item) => item !== key)),
        })),
    ];
    useKeepThreadSeen(activeThreadId, data);
    const hasNoThreadsAtAll =
        data !== null && !data.hasAnyThreads;
    const isEmpty = data !== null && groups.length === 0;
    const listRef = useRef<HTMLDivElement>(null);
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
        setFilter(tab);
    };

    return (
        <div
            className="flex min-h-0 flex-1 flex-col"
            data-testid="thread-list-panel"
        >
            {/* The phone's drawer names the section in its own tabs. */}
            {touch ? null : (
                <div className="flex h-12 items-center justify-between px-3">
                    <span className="text-[13.5px] font-semibold tracking-tight">
                        Threads
                    </span>
                    {onCollapse ? (
                        <IconButton
                            label="Hide threads"
                            onClick={onCollapse}
                            data-testid="collapse-thread-list"
                        >
                            <PanelLeftClose size={14} />
                        </IconButton>
                    ) : null}
                </div>
            )}
            <div className="flex flex-col gap-2 px-3 pb-2">
                <div className="flex gap-2">
                    <Tooltip
                        label={`New thread ${shortcutLabel("newThread", isMacPlatform())}`}
                    >
                        <Button
                            variant="primary"
                            icon={<Plus size={14} />}
                            onClick={() => openNewThread()}
                            className={cn("min-w-0 flex-1", touch && "h-10")}
                            data-testid="new-thread"
                        >
                            New thread
                        </Button>
                    </Tooltip>
                    <Tooltip
                        label={`Search ${shortcutLabel("openPalette", isMacPlatform())}`}
                    >
                        <Button
                            variant="secondary"
                            icon={<Search size={14} />}
                            onClick={openPalette}
                            aria-label="Search"
                            className={cn(
                                "w-8 shrink-0 px-0",
                                touch && "h-10 w-10",
                            )}
                            data-testid="thread-search-button"
                        />
                    </Tooltip>
                    {hasNoThreadsAtAll ? null : (
                        <ThreadFilterMenu
                            facets={data?.facets ?? null}
                            sources={sources}
                            starters={starters}
                            repos={repos}
                            onSourcesChange={setSources}
                            onStartersChange={setStarters}
                            onReposChange={setRepos}
                            viewerStarterKey={viewerStarterKey}
                        className={cn(touch && "h-10")}
                        />
                    )}
                </div>
                {hasNoThreadsAtAll ? (
                    <p
                        className="px-1 pt-1 text-[12px] text-muted"
                        data-testid="thread-list-quiet-empty"
                    >
                        Your threads show up here. Filters appear once you have
                        a few.
                    </p>
                ) : (
                    <>
                        <div
                            className="flex min-w-0 gap-2"
                            data-testid="thread-filter"
                        >
                            <div
                                role="group"
                                aria-label="Thread filter"
                                className="flex min-w-0 flex-1 gap-0.5 rounded-control bg-panel-2 p-0.5"
                            >
                                {FILTERS.map((option) => (
                                    <button
                                        key={option.value}
                                        type="button"
                                        aria-pressed={filter === option.value}
                                        data-testid={`thread-filter-${option.value}`}
                                        onClick={() => pickTab(option.value)}
                                        className={cn(SEGMENT, "flex-auto", touch && "h-9", filter === option.value && SEGMENT_ON)}
                                    >
                                        {option.label}
                                    </button>
                                ))}
                            </div>
                            {hasStates ? (
                                <div
                                    role="group"
                                    aria-label="Group by"
                                    className="flex shrink-0 gap-0.5 rounded-control bg-panel-2 p-0.5"
                                    data-testid="thread-grouping"
                                >
                                    {GROUPINGS.map(({ value, label, icon: Icon }) => (
                                        <button
                                            key={value}
                                            type="button"
                                            aria-pressed={grouping === value}
                                            title={`Group by ${label.toLowerCase()}`}
                                            data-testid={`thread-grouping-${value}`}
                                            onClick={() => pickGrouping(value)}
                                            className={cn(SEGMENT, touch && "h-9", grouping === value && SEGMENT_ON)}
                                        >
                                            <Icon size={12} aria-hidden />
                                            <span className="sr-only">{label}</span>
                                        </button>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                        <ThreadViews
                            views={data?.views ?? []}
                            current={{ filter, sources, starters, repos, grouping }}
                            onApply={(view) => {
                                applyView(view);
                                if (view.grouping) {
                                    showGrouping(view.grouping);
                                }
                            }}
                            onClear={clearFilters}
                            canSave={hasFilters}
                        />
                        {returnTo !== null && returnTo !== filter ? (
                            <div
                                role="status"
                                className="flex min-w-0 items-center justify-between gap-2 rounded-control bg-panel-2 px-2 py-1 text-[12px] text-muted"
                                data-testid="thread-list-back"
                            >
                                <span className="min-w-0 truncate">This thread is in {TAB_LABELS[filter]}</span>
                                <button
                                    type="button"
                                    onClick={() => pickTab(returnTo)}
                                    className="inline-flex shrink-0 items-center gap-1 rounded-control font-medium text-body hover:underline"
                                    data-testid="thread-list-back-button"
                                >
                                    <ArrowLeft size={12} aria-hidden />
                                    Back to {TAB_LABELS[returnTo]}
                                </button>
                            </div>
                        ) : null}
                        {hasFilters ? (
                            <div
                                className="flex items-start justify-between gap-2"
                                data-testid="thread-filter-chips"
                            >
                                <div className="flex flex-wrap gap-1">
                                    {chips.map((chip) => (
                                        <span
                                            key={chip.key}
                                            className="inline-flex items-center gap-1 rounded-pill border border-hair bg-panel py-0.5 pl-2 pr-1 text-[12px]"
                                        >
                                            {chip.label}
                                            <button
                                                type="button"
                                                aria-label={`Remove ${chip.label} filter`}
                                                onClick={chip.remove}
                                                className="flex rounded-pill p-0.5 text-muted hover:text-body"
                                            >
                                                <X size={11} />
                                            </button>
                                        </span>
                                    ))}
                                </div>
                                <button
                                    type="button"
                                    onClick={clearFilters}
                                    className="shrink-0 py-0.5 text-[12px] text-muted hover:text-body"
                                    data-testid="thread-filter-clear"
                                >
                                    Clear
                                </button>
                            </div>
                        ) : null}
                    </>
                )}
            </div>
            <div ref={listRef} className="relative min-h-0 flex-1 overflow-y-auto px-2 pb-3">
                {data === null || (isLoading && isEmpty) ? (
                    <div
                        className="flex flex-col gap-2 px-1 pt-3"
                        data-testid="thread-list-loading"
                    >
                        {[0, 1, 2, 3, 4].map((index) => (
                            <Skeleton key={index} className="h-9 w-full" />
                        ))}
                    </div>
                ) : hasNoThreadsAtAll ? null : isEmpty ? (
                    <div
                        className="mt-3 rounded-card border border-dashed border-hair p-4 text-center"
                        data-testid="thread-list-empty"
                    >
                        <div className="text-[13px] font-medium">
                            {hasFilters
                                ? "No threads match these filters"
                                : "No threads here"}
                        </div>
                        {hasFilters ? (
                            <Button
                                variant="secondary"
                                onClick={clearFilters}
                                className="mt-2"
                            >
                                Clear filters
                            </Button>
                        ) : (
                            <p className="mt-1 text-[12px] text-muted">
                                Try another filter to see more threads.
                            </p>
                        )}
                    </div>
                ) : (
                    groups.map((group) => (
                        <ThreadGroup
                            key={group.key}
                            group={group}
                            isCollapsed={collapsed.includes(group.key)}
                            onToggle={() => toggleGroup(group.key)}
                            activeThreadId={activeThreadId}
                        />
                    ))
                )}
            </div>
        </div>
    );
}
