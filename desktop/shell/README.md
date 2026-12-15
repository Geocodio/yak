# Yak desktop shell

Electron shell that shows Yak's own web pages in tabs. It bundles no
application code: every pixel below the tab strip is served by the Yak web
app. The only local UI is the tab strip (`src/tabstrip`, React).

## Development

```sh
npm ci
YAK_SHELL_URL=http://localhost:8000 npm run dev   # without it the shell opens about:blank
npm test
npm run build
```

## Layout

- `src/main/TabManager.ts`: pure tab semantics, no Electron imports, unit tested
- `src/main/shell.ts`: window, views, layout, IPC, same-origin navigation policy
- `src/main/menu.ts`: app menu and keyboard accelerators
- `src/main/persistence.ts`: tab restore, filtered to the current origin
- `src/preload/tabstrip.ts`: the `window.tabStrip` bridge for the strip
