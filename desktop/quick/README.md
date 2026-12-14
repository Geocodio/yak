# Yak Quick

A menu bar app for macOS 15 or later (Apple Silicon) that starts tasks on one or more Yak installations. It has no Dock icon. This folder holds the Swift package `QuickCore` (the logic and its tests) and the app target built from `project.yml`.

## Setup

1. Install Xcode (the version in `../../ios/.xcode-version`) and XcodeGen: `brew install xcodegen`.
2. Copy `Config.example.xcconfig` to `Config.xcconfig` (gitignored) and fill in your team ID and a bundle identifier. Nothing in this folder holds a team ID or bundle identifier.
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

## Signing and the Keychain

Tokens live in the Keychain through `KeychainTokenStore(accessGroup: nil)`: the login keychain, with no keychain access group. That works on the Mac without a provisioning profile that carries a group, which the data protection keychain would need. The login keychain ignores `kSecAttrAccessible`, so "after first unlock, this device only" does not apply here: the item is readable by this app while the login keychain is unlocked, and it is not synced because the login keychain is not iCloud Keychain. The app is not sandboxed (hardened runtime on, Developer ID outside the App Store). A debug build has the bundle identifier plus `.debug`, so it never shares files, defaults or tokens with a release build.

Sign debug builds with the development team from `Config.xcconfig`. With ad hoc signing the app's identity changes on every build, and macOS asks for the Keychain password again after each one.

## Looking at the windows

A debug build draws every state of its windows, light and dark, to PNG files and quits, without the Keychain or the network: `"build/Build/Products/Debug/Yak Quick.app/Contents/MacOS/Yak Quick" -renderStates <folder>`. A new window adds its scenes in `App/Debug/StateRenderer.swift`.

## The hotkey window

Option+Command+Y (the default, `QuickSettings.hotkey`) opens `TaskPanel` over any app, also over full-screen apps and on every space. `HotkeyCenter` registers it with Carbon `RegisterEventHotKey`, which asks for no permission (no Accessibility, no Input Monitoring). A new hotkey replaces the old one only after the system accepted it. With no installation, or while the Connect window is open, the hotkey opens the Connect window instead.

The panel is a `.nonactivatingPanel` that can become key but not main, so the app you came from stays active and has the focus again when the panel closes. It opens with no animation on the display with the pointer, centered, with the card a quarter of the free height from the top. It closes with a 120 ms fade (none with Reduce Motion) by Escape, by the hotkey, or when it stops being the key window. `TaskPanel.keepsOpenWhenResigned` lets a later menu, file dialog or Quick Look of this app keep it open. A held Escape or hotkey does nothing, and an input method that is composing text gets Escape first (`EscapeKey`, shared with the Connect window).

### Measuring

An `OSSignposter` interval named `open` (subsystem is the bundle identifier, category `panel`) runs from the start of `TaskPanel.show()` to the first character the text view accepts; view it in Instruments with the Points of Interest or os_signpost instrument. A release build also measures itself, with no Accessibility permission and no typing into other apps:

```
xcodebuild -project YakQuick.xcodeproj -scheme YakQuick -configuration Release -derivedDataPath build -allowProvisioningUpdates build
YAK_QUICK_MEASURE=1 "build/Build/Products/Release/Yak Quick.app/Contents/MacOS/Yak Quick" --measure-quick-window
```

The argument does nothing unless `YAK_QUICK_MEASURE=1` is set or the defaults key `allowQuickMeasurement` is true. It builds the panel, then 20 times calls `TaskPanel.toggle()` (what the hotkey calls when a Yak is connected), sends a key event to the panel and waits until the text view holds the character; it closes the panel, waits 250 ms, prints the first run and the minimum, median and maximum in milliseconds, and quits. The panel is on screen for about 6 seconds. It starts no sessions and reads no Keychain. What it leaves out: the Carbon event delivery before `onPress`, and the time the window server takes to put the pixels on the display (one refresh, 16.7 ms at 60 Hz).

| Date | Mac | macOS | First run, right after start | Min | Median | Max |
| --- | --- | --- | --- | --- | --- | --- |
| 2026-12-14 | Mac16,6 (Apple M4 Max) | 27.2.1 | 18.9 to 23.1 ms | 2.3 ms | 2.7 to 2.8 ms | 18.9 to 23.1 ms (the first run) |

Three runs of 20 on that Mac, a release build: every run is under 100 ms. The first run after launch is the slowest (about 20 ms); the other 19 are under 3.5 ms. The run an hour after start is made by the person who ships the build: start the app normally, leave it for an hour, then run the command above from a second shell (the measurement ignores the single-instance check) and add the numbers to the table.

## Check by hand

These need a person at the Mac; the automated checks cannot show them.

- Over a full-screen app (a full-screen Safari or Xcode window): the hotkey opens the panel over it, on that space, and Escape closes it.
- On a second display: with the pointer on each display, the panel opens on that one, centered a quarter from the top, inside the free area below the menu bar and above the Dock.
- Keyboard layouts US and Danish: the hotkey label in settings shows the right character for the key, and the hotkey still fires on the key that carries the letter.
- The former app has the focus again after closing: type in a text field of another app, press the hotkey, press Escape, and keep typing in the same field with no click.
- Click outside the panel (on another app, on the desktop): it closes, and the click goes through to what was clicked.
- Press and hold the hotkey: the panel opens once and stays open; press it again during the fade: it opens again at once.
- Dark and light appearance against boards W1 and W2 (the debug renderer draws `quick-window-empty-*.png`, without the shadow).

## Notes

- The app keeps one copy of itself running: a second launch brings the first to the front and quits.
- Files are in Application Support under the bundle identifier.
- The Mac wake notification calls `QuickSessions.wake()`, which restarts sessions that could not read their token and lets every session catch up.
- Signing in as a Mac needs a server that answers `macApp: true` on `instance`; an older server shows as too old.
