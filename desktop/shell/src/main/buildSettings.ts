import fs from 'node:fs';
import path from 'node:path';

export type BuildSettings = {
    updateFeedUrl: string | null;
    quickBundleIdentifier: string;
    teamIdentifier: string | null;
};

const defaults: BuildSettings = {
    updateFeedUrl: null,
    quickBundleIdentifier: 'build.yak.quick.debug',
    teamIdentifier: null,
};

/** Values fixed at build time; electron.vite.config.ts writes build-settings.json next to the main bundle. */
function loadBuildSettings(): BuildSettings {
    try {
        const raw = fs.readFileSync(path.join(__dirname, 'build-settings.json'), 'utf8');
        return { ...defaults, ...(JSON.parse(raw) as Partial<BuildSettings>) };
    } catch {
        return defaults;
    }
}

export const buildSettings: BuildSettings = loadBuildSettings();
