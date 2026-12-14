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

## Notes

- The app keeps one copy of itself running: a second launch brings the first to the front and quits.
- Files are in Application Support under the bundle identifier.
- The Mac wake notification calls `QuickSessions.wake()`, which restarts sessions that could not read their token and lets every session catch up.
- Signing in as a Mac needs a server that answers `macApp: true` on `instance`; an older server shows as too old.
