# Yak Quick

A menu bar app for macOS 15 or later (Apple Silicon) that starts tasks on one or more Yak installations. It has no Dock icon. This folder holds the Swift package `QuickCore` (the logic and its tests) and the app target built from `project.yml`.

## Setup

1. Install Xcode (the version in `../../ios/.xcode-version`) and XcodeGen: `brew install xcodegen`.
2. Copy `Config.example.xcconfig` to `Config.xcconfig` (gitignored) and fill in your team ID, a bundle identifier and the bundle identifier of the main window app (`YAK_SHELL_BUNDLE_ID`). Nothing in this folder holds a team ID or bundle identifier.
3. `xcodegen generate` creates `YakQuick.xcodeproj`.
4. `xcodebuild -project YakQuick.xcodeproj -scheme YakQuick -allowProvisioningUpdates build`, or open the project in Xcode and run it. The icon appears in the menu bar with "Quit Yak".

## Everyday commands

- `scripts/check.sh` runs from any directory: the format check, the project rules (no `print(`, no `http://`, every string in `App/Resources/Localizable.xcstrings`, no em dash) and the tests. It fails on warnings.
- `swift test` runs only the `QuickCore` tests.
- CI (`.github/workflows/mac.yml`) runs `scripts/check.sh` and an unsigned build.

## Layout

- `Sources/QuickCore/Sessions/`: `QuickSessions` runs one `InstanceSession` per installation and `InstallationHealth` says how each is doing. Models are `@MainActor @Observable` and take a session or a closure, never a window.
- `App/`: the app, one folder per window as they are added (`Connect/` signs in with the browser). `Theme.swift` holds every color.
- The logic of pairing and talking to a Yak is `YakKit` (`../../ios/Packages/YakKit`), shared with the iPhone app.

## The main window link

The main window app (`../shell`) never holds a token. It asks Yak Quick over a Unix socket, `~/Library/Application Support/<bundle id>/desktop.sock` (folder mode 0700, socket 0600), for the list of installations and for single-use sign-in codes (`App/DesktopLink/`, logic in `Sources/QuickCore/DesktopLink/`). One JSON object per line, at most 64 KiB; every request has an `id` that its answer repeats:

- `{"id","type":"installations"}` answers `{"id","installations":[{"id","name","url","letter","state","previewHostSuffix"}],"defaultInstallation"}`; `state` is `ready`, `signedOut`, `unreachable` or `tooOld`.
- `{"id","type":"sessionCode","installation","path"}` answers `{"id","redeemUrl","code"}` or `{"id","error"}` (`unknownInstallation`, `signedOut`, `unreachable`, `tooOld`, `refused`). A path must start with one slash; anything else is `refused` without a request to the server.
- `{"id","type":"openConnect"}` answers `{"id","ok":true}` and shows the Connect window.
- `{"id","type":"quit"}` writes the open window's text to disk, answers `{"id","ok":true}` and quits Yak Quick. The main window sends it before an update installs.
- A line that is not understood answers `unknownRequest` or `badRequest`; a line over the limit answers `lineTooLong` and ends the connection. Yak Quick sends `{"type":"installationsChanged"}` (no id) when the list or a state changes (a sign-in, the network, a failing or recovering request, the default, a rename).
- Answers on one connection are sent in order, so a slow code request delays the next answer on that connection. A code request waits at most 10 seconds for Yak. A peer that closes its writing side still gets the answers it asked for.

A release build reads a peer only when its audit token passes the code-signing requirement `PeerRequirement.string`: the same team and the identifier `YAK_SHELL_BUNDLE_ID`, both read from `Info.plist` (`YakTeamIdentifier`, `YakShellBundleIdentifier`, filled from the build settings). A debug build, signed by whoever builds it, accepts a peer of the same user instead; the choice is made with `#if DEBUG`. A build without the two values starts no socket. Codes and tokens are never logged. `MainWindowThreadOpening` opens pages in the main window with `yak-desktop://open?installation=<uuid>&path=<path>` and uses the browser when no app handles that address. A notification click uses the same address with the thread path and a fragment such as `#card-question`; the main window focuses the open tab of that thread, moves it to the fragment, or opens a tab, also when the link arrived before the window was built. A thread page in the main window joins `presence-thread-viewing.<id>` while it is shown, so the server holds back a notification while the thread is open there. The by-hand list for notifications is in `../shell/README.md`.

## Signing and the Keychain

Tokens live in the Keychain through `KeychainTokenStore(accessGroup: nil)`: the login keychain, with no keychain access group. That works on the Mac without a provisioning profile that carries a group, which the data protection keychain would need. The login keychain ignores `kSecAttrAccessible`, so "after first unlock, this device only" does not apply here: the item is readable by this app while the login keychain is unlocked, and it is not synced because the login keychain is not iCloud Keychain. The app is not sandboxed (hardened runtime on, Developer ID outside the App Store). A debug build has the bundle identifier plus `.debug`, so it never shares files, defaults or tokens with a release build.

Sign debug builds with the development team from `Config.xcconfig`. With ad hoc signing the app's identity changes on every build, and macOS asks for the Keychain password again after each one.

## Looking at the windows

A debug build draws every state of its windows, light and dark, to PNG files and quits, without the Keychain or the network: `"build/Build/Products/Debug/Yak Quick.app/Contents/MacOS/Yak Quick" -renderStates <folder>`. A new window adds its scenes in `App/Debug/StateRenderer.swift`.

## The hotkey window

The window itself is SwiftUI inside the card (`App/Panel/TaskPanelView.swift`), drawn from a `PanelSource`: `TaskPanelModel` in the app, `FixedPanelSource` with plain values in the gallery and the measurement. Its height follows its content with the top edge fixed. The repository, account and model lists open under the text (`PickerList`); the installation menu is a native menu, and while it is open `keepsOpenWhenResigned` keeps the panel. Escape closes an open list first, then the window. `-gallery` (debug builds) opens a window with every state in light and dark, and `-renderStates <folder>` writes each one to a PNG.

Option+Command+Y (the default, `QuickSettings.hotkey`) opens `TaskPanel` over any app, also over full-screen apps and on every space. `HotkeyCenter` registers it with Carbon `RegisterEventHotKey`, which asks for no permission (no Accessibility, no Input Monitoring). The registration is exclusive, so a key that another app registered exclusively is refused, and so is a key that an enabled shortcut of macOS itself uses (`CopySymbolicHotKeys`). An app that registered the same key without the exclusive option cannot be detected, and our exclusive registration takes the key from it (per the Carbon header, normal registrants no longer receive an exclusively registered key). An app that watches keys with an event tap is not detected and still sees the key. A new hotkey replaces the old one only after the system accepted it. The hotkey works as soon as the stored installations are read from disk, not after the Yaks answered; a failed registration is logged (category `hotkey`) until settings show it. With no installation, or while the Connect window is open, the hotkey opens the Connect window instead.

The panel is a `.nonactivatingPanel` that can become key but not main, so the app you came from stays active and has the focus again when the panel closes. It opens with no animation on the display with the pointer, centered, with the card a quarter of the free height from the top. It closes with a 120 ms fade (none with Reduce Motion) by Escape, by the hotkey, Command-W (Command-Q does nothing in the panel and is swallowed with its repeats, so it never quits an app; the app is quit from the menu bar), a click on its shadow or margin (up to 84 points below the card; the click is swallowed), or when it stops being the key window. The panel leaves the screen and gives up the keyboard when a close starts; a picture of it fades, so keys typed during the fade go to the former app. `TaskPanel.keepsOpenWhenResigned` lets a later menu, file dialog or Quick Look of this app keep it open. A held Escape or hotkey does nothing, and an input method that is composing text gets Escape first (`EscapeKey`, shared with the Connect window).

## Messages after Start

`TaskMessages` (QuickCore) follows the outbox of every installation through `InstanceSession.outboxUpdates()` and builds at most three messages: refused ones and files that were not sent first, then the newest. Yak answering within a second shows only "Started"; "Starting" and "Sending N files" appear after one second; "Started" goes after four seconds and stays while the pointer is on it; a refused task stays until the person acts. Tasks that were saved while offline and then start give one "Back online" message. "Fix and retry", "Edit" and "Cancel" put the task back into the window (`TaskPanelModel.bringBack`): a text that was in the window is set aside on disk and returns when the restored task has been started or cleared. `App/Messages/MessagePanel.swift` is the window: top right below the menu bar, never the key window, and it announces each message to VoiceOver. Files go through a normal upload session (`App/Uploads/MacUploadSessions.swift` with `ios/Shared/Uploads`), because macOS may hold a background one for minutes without a word. No progress for 15 seconds fails the upload; the card then offers "Try again", and "Edit" while the task cannot have started. An upload that a quit or sleep stops starts again after it.

### Measuring

An `OSSignposter` interval named `open` (subsystem is the bundle identifier, category `panel`) starts in `TaskPanel.show()`, which the hotkey handler calls when the press opens the panel, and ends at the first character the text view accepts, or when the panel closes first; read it in Instruments (os_signpost or Points of Interest) to see the real figure with real keys. A release build also measures itself, with no Accessibility permission and no typing into other apps:

```
xcodebuild -project YakQuick.xcodeproj -scheme YakQuick -configuration Release -derivedDataPath build -allowProvisioningUpdates build
YAK_QUICK_MEASURE=1 "build/Build/Products/Release/Yak Quick.app/Contents/MacOS/Yak Quick" --measure-quick-window
```

The argument does nothing unless `YAK_QUICK_MEASURE=1` is set or the defaults key `allowQuickMeasurement` is true. It builds the panel, then 20 times calls `TaskPanel.toggle()` (what the hotkey calls when a Yak is connected), waits until the panel reports `isKeyWindow`, sends a key event to the panel with `sendEvent`, waits until the text view holds the character, and then ends the time after the run loop has turned, `displayIfNeeded` ran and a `CATransaction` completion fired. It then closes the panel, waits 250 ms, prints the first run, the minimum, median and maximum in milliseconds and how often the panel became the key window, and quits. The panel is on screen for about 8 seconds in all. It starts no sessions and reads no Keychain.

What the number leaves out: the Carbon event delivery before `onPress`; key focus as the window server hands it out for a real key press (the panel is asked for `isKeyWindow`, but the key reaches it by `sendEvent`, not through the window server); the keyboard delivery of a real key, an input method and key repeat; and the time until the display shows the new frame (the compositor and one refresh, 16.7 ms at 60 Hz). So it is the cost of showing the panel, becoming key, one insert and one drawing pass. The check with real keys is in "Check by hand".

| Date | Mac | macOS | First run, right after start | Min | Median | Max |
| --- | --- | --- | --- | --- | --- | --- |
| 2026-12-14 | Mac16,6 (Apple M4 Max) | 27.2.1 | 30.9 to 34.3 ms | 10.2 ms | 12.3 to 12.7 ms | 30.9 to 34.3 ms (the first run) |

Three runs of 20 on that Mac, a release build, the panel became the key window in all 60 runs: every run is under 100 ms. The first run after launch is the slowest (about 30 ms); the other 19 are between 10 and 15 ms. The run an hour after start is made by the person who ships the build: start the app normally, leave it for an hour, then run the command above from a second shell (the measurement ignores the single-instance check) and add the numbers to the table.

## Settings

`App/Settings/SettingsWindow.swift` is the Settings window (board "Settings", without the notifications row); Command-comma and the menu item open it, also from the hotkey window, which closes first (its text waits in the draft). `SettingsModel` (QuickCore) holds the logic:

- The hotkey field (`HotkeyField`) listens for the next key with Command, Option or Control (or a function key). `HotkeyCenter.register` tries it; when the system refuses it, the old hotkey stays registered and stored, and "Another app uses this hotkey. Pick a different one." shows under the field. A stored hotkey that did not register at launch shows the same line.
- "Open at login" shows `SMAppService.mainApp.status` each time the window opens or the app becomes active, so a switch made in System Settings is shown as it is. Nothing is stored in the app's defaults.
- "Sign out" asks first when the installation still holds tasks that have not started, and names how many are lost. It uses `QuickSessions.remove`: the Mac forgets the sign-in first, then tells the server. When the server could not be told (no network, no answer) the window says that the Mac can also be removed in Yak under Settings, Devices.
- "Add" opens the Connect window. There is no update feed in this app.

## Check by hand

These need a person at the Mac; the automated checks cannot show them. Go through the list on a local Yak, in light and dark appearance, and tick each line. Write the time from hotkey to ready in the table above.

Set-ups to repeat the state rows with: the server running; the server stopped (not answering); the Mac's network off; the Mac removed in Yak under Settings, Devices; the repository deactivated in Yak; a full disk (a small disk image as the file store in a debug build); two installations; VoiceOver on; larger text (System Settings, Accessibility, Display).

### The hotkey window

- Over a full-screen app (a full-screen Safari or Xcode window): the hotkey opens the panel over it, on that space, and Escape closes it.
- On a second display: with the pointer on each display, the panel opens on that one, centered a quarter from the top, inside the free area below the menu bar and above the Dock.
- Keyboard layouts US and Danish: the hotkey label in Settings shows the right character for the key, and the hotkey still fires on the key that carries the letter.
- The former app has the focus again after closing: type in a text field of another app, press the hotkey, press Escape, and keep typing in the same field with no click.
- Click outside the panel (on another app, on the desktop): it closes, and the click goes through to what was clicked.
- Press and hold the hotkey: the panel opens once and stays open; press it again during the fade: it opens again at once.
- Real keys: press the hotkey and type at once, ten times, then read the `open` interval in Instruments (os_signpost): each should be under 100 ms. Write the time from hotkey to ready in the table.
- The hotkey after an hour: leave the app running for an hour, press the hotkey and type at once; the interval is still under 100 ms.
- Keys typed while the panel fades (right after Escape) arrive in the former app, not in the panel.
- Command-W closes the panel and Command-Q does nothing in it; the app keeps running. Hold Command-Q over another app: it never quits. Hold Command-W over a window of another app with several tabs: a long hold may repeat into the former app once the panel is gone (accepted); check that a normal press closes only the panel. Also on a Russian, Greek and Hebrew layout.
- Command-H with the panel open does not hide the former app or leave the panel stuck. Command-? does nothing (the Help menu is removed). Command-W closes the Connect window and the Settings window too.
- A click on the shadow or margin around the card (up to 84 points below it) closes the panel and does not reach the app behind.
- The installation menu is open while you click another app: the panel stays or closes as designed and nothing is stuck.
- The panel's shadow does not move when its height changes (type several lines, then delete them).
- A Japanese input method: compose text, close the panel, open it again, press Command-Z; the composed text and the undo behave.
- The real file dialog (the attach button), paste of files and images, drop from Finder, Mail and Photos. Quick Look opens on Space and closes on Space, on Escape and when the window closes; the panel stays open while Quick Look is up.
- Dark and light appearance against boards W1 and W2 (the debug renderer draws `quick-window-empty-*.png` on the backdrop of the boards, with the shadow).

### The state table (hotkey window and after Start)

For each row, check both columns of the spec's table, with the set-up named:

- Very first opening, lists not loaded (server running, a fresh install): placeholders, Start off, after a few seconds "Still loading your repositories".
- Later openings: last known lists at once, refreshed quietly, no spinner.
- Mac is offline (network off): "You are offline", the button says "Start later"; after Start "Saved, not started yet".
- Mac is online, Yak does not answer (server stopped): the line names which Yak, the button says "Start later"; "Saved, not started yet".
- Offline before the lists ever loaded: the text is kept, Start is off.
- Signed out or removed (remove the Mac in Yak under Settings, Devices): "Sign in" button, text and waiting tasks kept; after Start "Sign in to start it"; Sign in opens Connect with the address filled in.
- App or Yak too old: the line says which of the two and the next step.
- Picked repository, branch or account is gone (deactivate the repository in Yak): it is named and another one is asked for; after Start "Fix and retry".
- File preparing, too large, unreadable: shown on the file itself; "Sending 2 files" with progress after Start.
- Yak takes longer than a second: "Starting".
- It is not known whether Yak got the task (stop the server right after Start): the task is sent again with the same `send_key` and never starts twice.
- Yak refuses the task: "Could not start the task" with the reason, until the person acts.
- Disk is full (file store on a small disk image): the window stays open with "Copy text".
- Connection returns: the line disappears and one message says "Back online, 2 tasks started".
- Network off, two tasks started, sleep the Mac, wake it, network on: both tasks start once, one message.
- Two installations: the installation menu changes it for this task; drafts, waiting tasks and choices stay per installation; one installation down does not change the other.

### Connect

- Connect brought to the front from the browser after approving; Return starts the sign-in; the focus is in the address field after Cancel.
- Command-W closes Connect; Command-? does nothing.

### Settings

- Change the hotkey: the new key works at once and the old one no longer does; it is kept after a restart.
- Pick a key that another app or macOS holds (for example Command-Space): the line "Another app uses this hotkey. Pick a different one." shows and the old hotkey still works.
- Open at login: switch it on, check System Settings, General, Login Items shows Yak Quick; switch it off in System Settings and bring Yak Quick's Settings forward: the switch shows off. Use a throwaway copy of the build, not your real login item.
- Command-comma while the hotkey panel is open closes the panel and opens Settings; the typed text is in the draft when the panel opens again.
- Sign out of an installation with waiting tasks: the question names how many are lost; Cancel keeps everything, Sign out removes the installation, its menu rows and messages.
- Sign out with the network off: the row goes and the window says the Mac can also be removed in Yak under Settings, Devices; check it is still listed there, then remove it.
- Sign out of the default installation with two installed: the other becomes the default for the hotkey.
- Add opens Connect.
- The Mac shown in Yak under Settings, Devices, with the name of the Mac; gone after a sign-out with the network on.

### The menu bar

- The icon and the menu in light and dark, against boards A2 to A3d.
- Settings in the menu opens the Settings window.
- CPU use of the menu over ten minutes with the menu closed and then open: it stays near idle.
- The message panel's shadow margin passes clicks through to the app below.
- VoiceOver: the icon's label, the rows of the menu, the messages (announced when they appear), the hotkey window's controls and the Settings window (the hotkey field reads its value and the hint).
- Larger text: the hotkey window, Connect and Settings still show everything, nothing is cut off.

## Notifications

How a notification gets to the Mac:

1. The server queues a job when a thread needs a person (a question, a plan to approve, a finished task).
2. The job sends it on `private-desktop.{deviceId}` on Reverb, one channel per Mac installation. Only a device of kind Mac may subscribe; the broadcast auth route refuses the rest.
3. YakKit, inside Yak Quick, holds the subscription (one per installation) and resubscribes after the network or the Mac comes back.
4. Yak Quick shows a macOS notification, named with its installation when more than one is signed in.
5. A click opens `yak-desktop://open?installation=...&path=...#card-...`; the main window focuses the thread's tab, or opens one, and scrolls to the card.

Presence rule: a thread page in the main window joins `presence-thread-presence.{id}` like any browser tab and stays on it, so others see you. It also joins `presence-thread-viewing.{id}` while it is shown, and the server holds back a notification while the person is on that channel. A page that has been hidden for a minute (background tab, hidden or minimized window, covered window) leaves the viewing channel, so a hidden page no longer stops notifications; it joins again the moment it shows.

By hand: the notification items in `../shell/README.md` under "To check by hand" (Yak Quick's own part: the Settings line when the notification permission is denied, the installation prefix with two installations, and a notification after Wi-Fi off and on).

## Notes

- The app keeps one copy of itself running: a second launch brings the first to the front and quits.
- Files are in Application Support under the bundle identifier.
- The Mac wake notification calls `QuickSessions.wake()`, which restarts sessions that could not read their token and lets every session catch up.
- Signing in as a Mac needs a server that answers `macApp: true` on `instance`; an older server shows as too old.

The release build of Yak Quick is embedded in the main window app by `desktop/shell/scripts/build-quick.sh`.
