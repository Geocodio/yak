import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { app } from 'electron';
import type { PersistedTabs } from './TabManager';

function tabsFile(): string {
    return path.join(app.getPath('userData'), 'tabs.json');
}

/** Corrupt, missing, or foreign-shaped state → null; the caller starts fresh. */
export function loadPersistedTabs(): PersistedTabs | null {
    try {
        if (!existsSync(tabsFile())) return null;
        const data = JSON.parse(readFileSync(tabsFile(), 'utf8')) as PersistedTabs;
        if (!Array.isArray(data.urls) || typeof data.activeIndex !== 'number') return null;
        return {
            urls: data.urls.filter((url): url is string => typeof url === 'string'),
            activeIndex: data.activeIndex,
        };
    } catch {
        return null;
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

export function savePersistedTabs(data: PersistedTabs): void {
    try {
        writeFileSync(tabsFile(), JSON.stringify(data));
    } catch {
        // Losing tab restore is not worth crashing over.
    }
}
