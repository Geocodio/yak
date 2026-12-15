import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'electron-vite';

export default defineConfig({
    main: {
        plugins: [
            {
                // Build-time values the main process reads at runtime (see src/main/buildSettings.ts).
                name: 'yak-build-settings',
                writeBundle(options) {
                    const settings = {
                        updateFeedUrl: process.env.YAK_UPDATE_URL ?? null,
                        quickBundleIdentifier: process.env.YAK_QUICK_BUNDLE_ID ?? 'build.yak.quick.debug',
                        teamIdentifier: process.env.YAK_TEAM_ID ?? null,
                    };
                    fs.writeFileSync(`${options.dir}/build-settings.json`, JSON.stringify(settings));
                    // The local notice page ships beside the bundles, out/pages.
                    fs.cpSync(fileURLToPath(new URL('./src/pages', import.meta.url)), `${options.dir}/../pages`, { recursive: true });
                },
            },
        ],
    },
    preload: {
        build: {
            rollupOptions: {
                input: {
                    tabstrip: 'src/preload/tabstrip.ts',
                    page: 'src/preload/page.ts',
                },
            },
        },
    },
    // The only bundled renderer is the tab strip — the app itself is loaded
    // straight from the server (thin-shell architecture).
    renderer: {
        root: 'src/tabstrip',
        plugins: [react()],
        build: {
            rollupOptions: {
                input: 'src/tabstrip/index.html',
            },
        },
    },
});
