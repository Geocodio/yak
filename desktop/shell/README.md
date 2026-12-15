# Yak desktop shell

Electron shell that shows Yak's own web pages in tabs. It bundles no
application code: every pixel below the tab strip is served by the Yak web
app. The only local UI is the tab strip (`src/tabstrip`, React).

## Development

```sh
npm ci
YAK_SHELL_URL=http://localhost:8000 npm run dev   # shows the installation at that address first
npm test
npm run build
```

## Layout

- `src/main/TabManager.ts`: pure tab semantics, no Electron imports, unit tested
- `src/main/shell.ts`: window, views, layout, IPC, same-origin navigation policy
- `src/main/menu.ts`: app menu and keyboard accelerators
- `src/main/persistence.ts`: tab restore, filtered to the current origin
- `src/preload/tabstrip.ts`: the `window.tabStrip` bridge for the strip

## Packaging, signing and updates

`electron-builder.config.cjs` builds a hardened-runtime `dmg` and `zip` for Apple Silicon (macOS 15 or later) and embeds Yak Quick at `Contents/Library/LoginItems/Yak Quick.app`. Everything private comes from the environment:

- `YAK_DESKTOP_BUNDLE_ID`, `YAK_QUICK_BUNDLE_ID`, `YAK_TEAM_ID`: identifiers (debug defaults apply when absent)
- `YAK_SIGNING_IDENTITY`: the Developer ID identity; absent means an unsigned build
- `YAK_UPDATE_URL`: the update feed (generic provider); absent means the app never checks for updates. Use the same value for `npm run build` and for packaging, since both read it

```sh
./scripts/build-quick.sh   # needs ../quick/Config.xcconfig, XcodeGen and Xcode
npm run build && npx electron-builder --config electron-builder.config.cjs --mac --arm64
```

A packaged app with a feed checks at start and every 4 hours, downloads in the background and installs when the app quits. It never restarts by itself.

### Proving an update

`scripts/prove-update.sh` builds 0.0.1 and 0.0.2 signed, serves 0.0.2 from `http://127.0.0.1:8765`, launches a copy of 0.0.1 from a temporary folder, waits for the download, quits it and waits for the bundle to read 0.0.2. It needs the four variables above in the environment and prints `PROVEN: 0.0.1 updated itself to 0.0.2` on success, followed by the `codesign` and `spctl` results.

Not proven yet: notarization. `spctl` is expected to report an unnotarized Developer ID build until the release step adds it.
