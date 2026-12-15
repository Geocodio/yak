import react from '@vitejs/plugin-react';
import { defineConfig } from 'electron-vite';

export default defineConfig({
    main: {},
    preload: {
        build: {
            rollupOptions: {
                input: {
                    tabstrip: 'src/preload/tabstrip.ts',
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
