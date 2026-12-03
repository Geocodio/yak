import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import { sentryVitePlugin } from '@sentry/vite-plugin';

const { SENTRY_AUTH_TOKEN, SENTRY_ORG, SENTRY_PROJECT, YAK_COMMIT } = process.env;
const uploadSourceMaps = Boolean(SENTRY_AUTH_TOKEN && SENTRY_ORG && SENTRY_PROJECT);

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.tsx'], refresh: true }),
        react(),
        tailwindcss(),
        wayfinder(),
        ...(uploadSourceMaps
            ? [
                  sentryVitePlugin({
                      authToken: SENTRY_AUTH_TOKEN,
                      org: SENTRY_ORG,
                      project: SENTRY_PROJECT,
                      release: { name: YAK_COMMIT || undefined },
                      telemetry: false,
                      sourcemaps: { filesToDeleteAfterUpload: ['public/build/**/*.map'] },
                  }),
              ]
            : []),
    ],
    build: { sourcemap: uploadSourceMaps ? 'hidden' : false },
    resolve: { alias: { '@': '/resources/js' } },
    server: { cors: true, watch: { ignored: ['**/storage/framework/views/**'] } },
});
