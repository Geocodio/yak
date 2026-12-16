import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { app } from 'electron';
import type { PersistedTabs } from './TabManager';

function tabsFile(): string {
    return path.join(app.getPath('userData'), 'tabs.json');
}

/** The tabs of each installation by its id, and the installation the window showed. */
export type PersistedWindow = { activeInstallation: string | null; installations: Record<string, PersistedTabs> };

export const emptyPersistedWindow: PersistedWindow = { activeInstallation: null, installations: {} };

export function withInstallationTabs(data: PersistedWindow, installationId: string, tabs: PersistedTabs): PersistedWindow {
    return { ...data, installations: { ...data.installations, [installationId]: tabs } };
}

/** Saved tabs of an installation that Yak Quick no longer lists are dropped. */
export function dropUnknownInstallations(data: PersistedWindow, knownIds: string[]): PersistedWindow {
    const known = new Set(knownIds);
    return {
        activeInstallation: data.activeInstallation !== null && known.has(data.activeInstallation) ? data.activeInstallation : null,
        installations: Object.fromEntries(Object.entries(data.installations).filter(([id]) => known.has(id))),
    };
}

function isPersistedTabs(value: unknown): value is PersistedTabs {
    const candidate = value as PersistedTabs;
    return typeof candidate === 'object' && candidate !== null && Array.isArray(candidate.urls) && typeof candidate.activeIndex === 'number';
}

/** Corrupt, missing, or foreign-shaped state → an empty window; the caller starts fresh. */
export function loadPersistedWindow(): PersistedWindow {
    try {
        if (!existsSync(tabsFile())) return emptyPersistedWindow;
        const data = JSON.parse(readFileSync(tabsFile(), 'utf8')) as PersistedWindow;
        if (typeof data.installations !== 'object' || data.installations === null) return emptyPersistedWindow;
        const installations: Record<string, PersistedTabs> = {};
        for (const [id, tabs] of Object.entries(data.installations)) {
            if (isPersistedTabs(tabs)) {
                installations[id] = { urls: tabs.urls.filter((url): url is string => typeof url === 'string'), activeIndex: tabs.activeIndex };
            }
        }
        return { activeInstallation: typeof data.activeInstallation === 'string' ? data.activeInstallation : null, installations };
    } catch {
        return emptyPersistedWindow;
    }
}

/**
 * Drop tabs from another origin before restoring -- a session saved against
 * production must never leak into a dev run (or vice versa), and a tab that
 * wandered off-origin via redirect is not worth resurrecting. The active
 * index follows the surviving active tab.
 */
export function sameOriginTabs(data: PersistedTabs, appOrigin: string): PersistedTabs {
    const origin = new URL(appOrigin).origin;
    const urls: string[] = [];
    let activeIndex = 0;

    data.urls.forEach((url, index) => {
        try {
            if (new URL(url).origin !== origin) return;
        } catch {
            return;
        }
        if (index === data.activeIndex) activeIndex = urls.length;
        urls.push(url);
    });

    return { urls, activeIndex };
}

export function savePersistedWindow(data: PersistedWindow): void {
    try {
        writeFileSync(tabsFile(), JSON.stringify(data));
    } catch {
        // Losing tab restore is not worth crashing over.
    }
}
