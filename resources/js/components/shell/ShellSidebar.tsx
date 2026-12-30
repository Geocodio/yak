import { usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { IconRail } from '@/components/shell/IconRail';
import { SettingsPanel } from '@/components/shell/SettingsPanel';
import { railPageForUrl, sectionForUrl, type RailSection } from '@/components/shell/sections';
import { ThreadListPanel } from '@/components/shell/ThreadListPanel';
import { RestartToUpdate, VersionLine } from '@/components/shell/VersionLine';
import { isReviewUrl } from '@/components/shell/threadUrl';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { useMarkThreadSeen } from '@/components/shell/useMarkThreadSeen';
import { useThreadDocked } from '@/components/shell/useThreadDocked';
import { panelLayout } from '@/threads/dock/panelLayout';
import { useViewportWidth } from '@/threads/dock/useViewportWidth';

const COLLAPSED_KEY = 'yak:shell-collapsed';

function readCollapsed(): boolean {
    try {
        return window.localStorage.getItem(COLLAPSED_KEY) === '1';
    } catch {
        return false;
    }
}

function writeCollapsed(isCollapsed: boolean): void {
    try {
        window.localStorage.setItem(COLLAPSED_KEY, isCollapsed ? '1' : '0');
    } catch {
        // Storage can be blocked; the panel simply does not remember.
    }
}

/** Icon rail plus the panel of the active section, which the Ideas page and Automations have none of; hidden below `lg`. An open thread panel keeps the list from 1440 px and folds it below that. */
export function ShellSidebar() {
    const { url, props } = usePage<{ idea?: object }>();
    const [picked, setPicked] = useState<RailSection | null>(null);
    const [isCollapsed, setIsCollapsed] = useState(readCollapsed);
    const isDocked = useThreadDocked();
    const isListBesidePanel = panelLayout(useViewportWidth(), { isListOpen: true, isPanelOpen: isDocked }).list;
    // A thread panel that leaves no room folds the list until the person asks for it with the rail.
    const [isOpenedOverDock, setIsOpenedOverDock] = useState(false);
    const active = picked ?? sectionForUrl(url);
    const railPage = picked !== null ? null : railPageForUrl(url);
    // Ideas and Automations are single pages with their own rail entries, so they open without a section panel. The
    // open work of Observations is a group of the thread list, so that page keeps the list.
    const pageWithoutPanel = railPage === 'observations' ? null : railPage;
    // The review of a pull request needs the width for its texts and its code.
    const hasNoPanel = pageWithoutPanel !== null || (picked === null && isReviewUrl(url));
    // The thread page of an idea has the thread list like any thread, and the light bulb stays its place in the rail.
    const isIdea = props.idea !== undefined;
    const isPanelHidden = hasNoPanel || isCollapsed || (isDocked && !isListBesidePanel && !isOpenedOverDock);

    useMarkThreadSeen(url);

    useEffect(() => {
        setPicked(null);
    }, [url]);

    useEffect(() => {
        setIsOpenedOverDock(false);
    }, [url, isDocked]);

    const open = () => {
        setIsOpenedOverDock(isDocked && !isListBesidePanel);
        if (isCollapsed) {
            setIsCollapsed(false);
            writeCollapsed(false);
        }
    };

    const collapse = () => {
        setIsOpenedOverDock(false);
        setIsCollapsed(true);
        writeCollapsed(true);
    };

    const isThreadListShown = active === 'threads' && !isPanelHidden;

    const show = (section: RailSection) => {
        setPicked(section);
        open();
    };

    const select = (section: RailSection) => {
        if (section === 'threads' && isThreadListShown) {
            collapse();
            return;
        }
        show(section);
    };

    const togglePanel = () => {
        if (hasNoPanel) {
            show('threads');
        } else if (isPanelHidden) {
            open();
        } else {
            collapse();
        }
    };

    // The registered actions read the latest functions without re-registering.
    const latest = useRef({ togglePanel, show });
    latest.current = { togglePanel, show };

    const isDesktop = useMediaQuery('(min-width: 900px)');
    const actions = useMemo<PaletteAction[]>(
        () =>
            !isDesktop
                ? []
                : [
                      { id: 'toggle-sidebar', label: 'Toggle the sidebar', keywords: ['sidebar', 'collapse', 'hide', 'show', 'threads', 'panel'], shortcut: 'toggleSidebar', run: () => latest.current.togglePanel() },
                      { id: 'show-threads', label: 'Show your threads', keywords: ['sidebar', 'list'], shortcut: 'goThreads', run: () => latest.current.show('threads') },
                      { id: 'show-settings', label: 'Show the settings menu', keywords: ['sidebar'], shortcut: 'openSettings', run: () => latest.current.show('settings') },
                  ],
        [isDesktop],
    );
    useCommandPaletteActions('View', actions);

    return (
        <aside className="hidden shrink-0 border-r border-hair bg-sidebar pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] lg:flex" data-testid="sidebar">
            <IconRail active={railPage !== null || hasNoPanel || (isIdea && active === 'threads') ? null : active} railPage={isIdea ? 'ideas' : railPage} isThreadListShown={isThreadListShown} onSelect={select} onShowThreads={isPanelHidden && !hasNoPanel ? open : undefined} />
            <div
                className={cn('min-h-0 overflow-hidden transition-[width] duration-200 ease-out motion-reduce:transition-none', isPanelHidden ? 'w-0' : 'w-[300px] min-[1920px]:w-[360px]')}
                aria-hidden={isPanelHidden || undefined}
                inert={isPanelHidden}
                data-testid="sidebar-panel"
            >
                <div className="flex h-full w-[300px] min-h-0 flex-col min-[1920px]:w-[360px]">
                    {active === 'threads' ? <ThreadListPanel onCollapse={collapse} /> : <SettingsPanel onCollapse={collapse} />}
                    <VersionLine />
                    <RestartToUpdate />
                </div>
            </div>
        </aside>
    );
}
