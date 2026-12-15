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

## Checked

On Apple Silicon, signed with a Developer ID identity, no update feed, zip target only (`npx electron-builder --config electron-builder.config.cjs --mac zip --arm64`) after `scripts/build-quick.sh`:

- `codesign --verify --deep --strict` passes on `Yak.app` and `--strict` on the embedded `Yak Quick.app`. The shell's only entitlement is `com.apple.security.cs.allow-jit`; Yak Quick has none.
- Opening `Yak.app` starts Yak Quick from `Contents/Library/LoginItems/Yak Quick.app` inside it. Its socket is mode 600 in a folder of mode 700.
- A plain client (a node script on the system node) that connects and sends an `installations` request is closed with no answer, and Yak Quick logs "a peer was refused" once. The shell's own connection stays open, and no refusal is logged for it.
- Quitting `Yak.app` ends Yak Quick with it.

Not run with a real sign-in: an `installations` answer to the shell with an actual account.

## To check by hand

Not yet run. These need your own account and Mac settings.

- [ ] A tab signs in.
- [ ] The login item shows in System Settings, Login Items.
- [ ] A deep link from a Yak Quick message opens a tab.
- [ ] Two installations switch.
- [ ] A removed device lands on "Signed out of {name}".
- [ ] With the network off a tab shows "does not answer" with the countdown, and recovers when the network returns.
- [ ] Three signed-out tabs restored at once all sign in.
- [ ] The Cmd keys: new tab, close tab, next and previous tab, reload, back and forward, switching to tab 1 to 9.
- [ ] Cmd+W on the last tab hides the window, and the Dock icon brings it back.
- [ ] A thread that needs you gets a dot in its tab.
- [ ] "Restart to update" appears when an update is ready.
