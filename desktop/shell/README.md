# Yak desktop shell

Electron shell that shows Yak's own web pages in tabs. It bundles no
application code: every pixel below the tab strip is served by the Yak web
app. The only local UI is the tab strip (`src/tabstrip`, React).

## Development

```sh
npm ci
YAK_QUICK_APP="/path/to/Yak Quick.app" YAK_QUICK_BUNDLE_ID=<id>.debug YAK_SHELL_URL=http://localhost:8000 npm run dev
npm test
npm run build
```

`npm run dev` starts the Yak Quick at `YAK_QUICK_APP` (a debug build of `../quick`) and trusts the bundle identifier in `YAK_QUICK_BUNDLE_ID`; a debug Yak Quick has the identifier `<id>.debug`, where `<id>` is its release identifier. `YAK_SHELL_URL` shows the installation at that address first. A development run keeps its data in a separate `Yak Dev` folder, so it never touches the packaged app's tabs or cookies.

## Layout

- `src/main/shell.ts`: composition of the window, tab views, layout and IPC from the parts below
- `src/main/notices/`, `src/main/signIn/SignInController.ts`, `src/main/installations/InstallationsController.ts`, `src/main/connection/LoadWatcher.ts`: the parts, each with an explicit dependency object and tests with fake views
- `src/main/TabManager.ts`: pure tab semantics, no Electron imports, unit tested
- `src/main/menu.ts`: app menu and keyboard accelerators
- `src/main/persistence.ts`: tab restore, filtered to the known installations
- `src/main/quick/`: the client of Yak Quick's socket and the start of Yak Quick
- `src/main/signIn/`: the redeem of a hand-off code and the rules for when a tab signs in
- `src/main/installations/`: the list of installations and the active one
- `src/main/connection/`, `src/main/retry/`: the retry schedule for a page that does not answer
- `src/main/links/`: which links stay in the app, open a tab or leave for the browser, and the `yak-desktop://open` addresses (by installation id from Yak Quick, or by page address from a browser hand-off)
- `src/main/bridge.ts`: the check of the sender of the page bridge
- `src/main/sleep/`: unloads the page of a tab that was out of sight for ten minutes, and what its history is when it loads again
- `src/preload/`: the `window.tabStrip` bridge for the strip and the bridge for Yak's pages
- `src/pages/`: the local notice pages
- `src/tabstrip/`: the tab strip (React)
- `scripts/`: building and signing Yak Quick, and the update proof

## Sleeping tabs

A tab that nobody looked at for ten minutes gives its page's memory back (`TabSleeper`). It stays in the strip with its title, dimmed, and its last dot; a look at it loads the page again with its Back and Forward history. The page is asked for past the cache, because Chromium answers a restored history from the cache however old it is.

These stay awake: the tab in front, a preview, a thread that works (its dot must change when it needs the person), and a tab with a notice, sound, open developer tools or a page still loading. The page has the last word through `yakCanSleep()` (`resources/js/lib/tabSleep.ts`), which says no while it holds something unsent or something that lives only in the page, such as a terminal. A page without that function, from an older Yak, never sleeps, and a form that guards `beforeunload` can still refuse.

`OpeningNotice` covers a tab whose page takes longer than 0.4 s to appear, for a tab that wakes and for any other load of a tab. After 8 s it offers "Try again".

## Packaging, signing and updates

`electron-builder.config.cjs` builds a hardened-runtime `dmg` and `zip` for Apple Silicon (macOS 15 or later) and embeds Yak Quick at `Contents/Library/LoginItems/Yak Quick.app`. Yak Quick alone owns the login item: it registers itself once on its first run, and its Settings switch "Open at login" is the only control. Yak registers nothing. Everything private comes from the environment:

- `YAK_DESKTOP_BUNDLE_ID`, `YAK_QUICK_BUNDLE_ID`, `YAK_TEAM_ID`: identifiers (debug defaults apply when absent)
- `YAK_SIGNING_IDENTITY`: the Developer ID identity; absent means an unsigned build
- `YAK_UPDATE_URL`: the update feed (generic provider); absent means the app never checks for updates. Use the same value for `npm run build` and for packaging, since both read it

```sh
./scripts/build-quick.sh   # needs ../quick/Config.xcconfig, XcodeGen and Xcode
npm run build && npx electron-builder --config electron-builder.config.cjs --mac --arm64
```

A packaged app with a feed checks at start and every 4 hours, downloads in the background and installs when the app quits. An idle install and the person's own quit restart it; nothing else does. "Check for Updates…" in the Yak menu checks at once and answers in a dialog: up to date, downloading, ready (with "Restart to Update"), failed, or "cannot install from here" when Squirrel refuses to stage the copy (run from the disk image or a translocated path) or has not staged it 5 minutes after the download; a copy without a feed says it does not check.

### Proving an update

`scripts/prove-update.sh` builds 0.0.1 and 0.0.2 signed, serves 0.0.2 from `http://127.0.0.1:8765`, launches a copy of 0.0.1 from a temporary folder, waits for the download, quits it and waits for the bundle to read 0.0.2. It needs the four variables above in the environment and prints `PROVEN: 0.0.1 updated itself to 0.0.2` on success, followed by the `codesign` and `spctl` results.

Before a scratch copy of Yak launches, set Yak Quick's default so it never registers a login item: `defaults write <YAK_QUICK_BUNDLE_ID> loginItemOffered -bool true` (the script does this and puts it back). Do the same before any other smoke run of a copy.

Notarization runs only in the release workflow (see Releasing); a local build without `APPLE_API_KEY` is signed but not notarized, and `spctl` reports it as such.

## Releasing

A `mac-v*` tag on main builds, signs, notarizes and publishes Yak. `.github/workflows/mac-release.yml` runs `scripts/release.sh` (the same script runs on a Mac with the same environment; leave `APPLE_API_KEY` unset to skip notarization).

Repository variables: `YAK_MAC_RELEASE` (`on` turns the workflow on; a fork without it skips), `YAK_TEAM_ID`, `YAK_DESKTOP_BUNDLE_ID`, `YAK_QUICK_BUNDLE_ID`, and optionally `YAK_QUICK_DISPLAY_NAME`.

Secrets live in the environment `mac-release`, whose deployment rules allow only the tags `mac-v*` and the branch `main`; a tag ruleset that protects `mac-v*` keeps others from creating them. The secrets are `MAC_DEVELOPER_ID_P12` (the Developer ID Application certificate with its key, base64), `MAC_DEVELOPER_ID_P12_PASSWORD`, and the App Store Connect key `ASC_KEY_ID`, `ASC_ISSUER_ID`, `ASC_KEY_CONTENT` (the `.p8` text), which notarizes.

To release:

1. In `desktop/shell`, run `npm version <x.y.z> --no-git-tag-version`, commit and merge to main.
2. The PR that bumps the version for the first release also adds the changelog entry (`changelog/mac-app.md`: type feature, icon `laptop-minimal`, which must first be added to the icon lists in `app/Support/Changelog/ChangelogIcons.php` and `resources/js/components/changelog/changelogIcon.ts` on main), and the install sets `YAK_MAC_DOWNLOAD_URL` to `https://github.com/<owner>/<repo>/releases/download/mac-latest/Yak.dmg`. Nothing is visible before both.
3. On main, tag `mac-v<x.y.z>` with `git tag -a` (an annotated tag is required; a version with a `-`, such as a beta, is refused) and push the tag. A third tag pushed while one run is waiting cancels the waiting run.

The workflow checks that the tag is on main and matches `package.json` before it reads a secret. It builds Yak Quick from a clean checkout (no build cache: a cache restored into the signing job could carry code from another workflow) and Yak, signs with a temporary keychain, and notarizes once: `scripts/release.sh` builds the signed app, builds the dmg from that exact app (`--prepackaged`, which does not sign again), signs and notarizes the dmg (its ticket covers the app inside), staples the dmg and the app, and only then makes the zip, blockmap and `latest-mac.yml` from the stapled app. It then proves with `codesign --verify --deep --strict`, `spctl` and `stapler validate` on the app and the dmg. It publishes the dmg, zip, blockmap, `latest-mac.yml` and `SHA256SUMS` on the numbered release (never GitHub's "latest", which belongs to the CLI), then overwrites the fixed `mac-latest` release (only when the version is not older than the one there; `latest-mac.yml` is uploaded last) that the app updates from, with the zip, blockmap, `latest-mac.yml` and a copy of the dmg named `Yak.dmg` (a stable download link). The feed URL is that release's download folder, set at build time.

What the workflow does not prove, so check by hand before each release: install the dmg on a clean Mac and open it with no warning; sign in; the hotkey opens Yak Quick and the time from hotkey to ready is within the table in `../quick/README.md`; a notification arrives with the main window closed; Open at login survives a restart; the previous version updates itself and "Restart to update" restarts into the new one; Yak Quick keeps its draft through the update.

## Checked

On Apple Silicon, signed with a Developer ID identity, no update feed, zip target only (`npx electron-builder --config electron-builder.config.cjs --mac zip --arm64`) after `scripts/build-quick.sh`:

- `codesign --verify --deep --strict` passes on `Yak.app` and `--strict` on the embedded `Yak Quick.app`. The shell's only entitlement is `com.apple.security.cs.allow-jit`; Yak Quick has none.
- Opening `Yak.app` starts Yak Quick from `Contents/Library/LoginItems/Yak Quick.app` inside it. Its socket is mode 600 in a folder of mode 700.
- A plain client (a node script on the system node) that connects and sends an `installations` request is closed with no answer, and Yak Quick logs "a peer was refused" once. The shell's own connection stays open, and no refusal is logged for it.
- Fuses on the signed `Yak.app` (`npx @electron/fuses read --app Yak.app`): RunAsNode, EnableNodeOptionsEnvironmentVariable and EnableNodeCliInspectArguments are Disabled; EnableCookieEncryption, EnableEmbeddedAsarIntegrityValidation and OnlyLoadAppFromAsar are Enabled.
- `ELECTRON_RUN_AS_NODE=1 Yak.app/Contents/MacOS/Yak -e "console.log(1)"` does not run Node: nothing prints and the app starts as the app.

Not run with a real sign-in: an `installations` answer to the shell with an actual account.

## Notifications

How a notification gets to the Mac:

1. The server queues a job when a thread needs a person (a question, a plan to approve, a finished task).
2. The job sends it on `private-desktop.{deviceId}` on Reverb, one channel per Mac installation. Only a device of kind Mac may subscribe; the broadcast auth route refuses the rest.
3. YakKit, inside Yak Quick, holds the subscription (one per installation) and resubscribes after the network or the Mac comes back.
4. Yak Quick shows a macOS notification, named with its installation when more than one is signed in.
5. A click opens `yak-desktop://open?installation=...&path=...#card-...`; the main window focuses the thread's tab, or opens one, and scrolls to the card.

Presence rule: a thread page in the main window joins `presence-thread-presence.{id}` like any browser tab and stays on it, so others see you. It also joins `presence-thread-viewing.{id}` while it is shown, and the server holds back a notification while the person is on that channel. A page that has been hidden for a minute (background tab, hidden or minimized window, covered window) leaves the viewing channel, so a hidden page no longer stops notifications; it joins again the moment it shows.

By hand: the notification items under "To check by hand" below, run on a Mac with a signed build and a real account.

## To check by hand

Not yet run. These need your own account and Mac settings.

- [ ] A tab signs in.
- [ ] First start with no installation shows only the connect window; after sign-in the main window opens in front.
- [ ] Yak Quick shows in System Settings, Login Items, after its first run, and stays off once it is switched off.
- [ ] In Safari and Chrome on a Mac with the app signed in, a Yak link opened from another app asks "Open links in the Yak app?" once; after "Open in app" the next link opens a tab in the app (`yak-desktop://open?url=…`, matched to the installation by origin) and the browser tab shows "Opened in the Yak app".
- [ ] A deep link from a Yak Quick message opens a tab; one to a thread that is already open focuses that tab and scrolls to the card in the link.
- [ ] A notification arrives with the main window closed.
- [ ] No notification arrives while the thread is open in a visible tab of the main window; a tab in the background, a hidden or minimized window, or a window fully covered by other apps counts as hidden and gets them after a minute, as in a browser. Others still see you on the thread meanwhile.
- [ ] A notification click opens the thread's tab, or focuses it if it is open; a second click on the same card scrolls to it again.
- [ ] A reply typed in an open thread survives a click that moves its tab to a card.
- [ ] A click on a thread whose tab was restored but not yet loaded opens it at the card.
- [ ] Wi-Fi off and on again resubscribes, and notifications arrive after it.
- [ ] With the notification permission denied, Yak Quick's Settings shows the line that says so.
- [ ] With two installations, a notification names its installation in a prefix.
- [ ] Two installations switch.
- [ ] A removed device lands on "Signed out of {name}".
- [ ] With the network off a tab says "You are offline", and opens by itself when the network returns; with Yak down it shows "does not answer" with the countdown.
- [ ] A tab left alone for ten minutes gets a dimmed title and its process is gone in Activity Monitor; a click opens it as it is now, and Back still works.
- [ ] A tab with a half-written message, a picked answer or an open terminal is still awake after ten minutes, and nothing in it is lost.
- [ ] In dark mode no white shows while a tab opens.
- [ ] Cmd+R with the network off shows the countdown, and the tab loads again when the network returns.
- [ ] A session that ends while a thread is open signs in again without a login page.
- [ ] After Cmd+Q on Yak, the menu bar icon and the hotkey stay.
- [ ] The Open at login switch in Yak Quick and System Settings, Login Items agree.
- [ ] Three signed-out tabs restored at once all sign in.
- [ ] Every Cmd key in the app menu (`src/main/menu.ts`) does what its label says.
- [ ] A walkthrough video's fullscreen button fills the screen, and Escape returns to the tab.
- [ ] Cmd+W on the last tab hides the window, and the Dock icon brings it back.
- [ ] A thread that needs you gets a dot in its tab.
- [ ] "Restart to update" appears when an update is ready.
- [ ] "Check for Updates…" says "up to date" on the newest version, "downloading" right after a release, and offers "Restart to Update" once it is ready.
- [ ] Restart to update restarts into the new version (once a release exists, install the previous release and update from the `mac-latest` feed).
- [ ] Cmd+Q with an update waiting installs it, and Yak Quick comes back (menu bar icon, hotkey) with no window, no Dock icon and no focus taken. Cmd+Q from a copy run from the disk image (never staged) just quits.
- [ ] Open at login is still on after an update.
- [ ] The relaunch after an idle install takes no focus and shows no window.
- [ ] Log Out or Restart of the Mac with an update waiting does not hang and Yak Quick is there after login.
