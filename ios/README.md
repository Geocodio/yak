# Yak for iPhone, iPad and Apple Vision Pro

Each company builds its own copy. Nothing in this folder holds a team ID, bundle identifier or key.

## Setup

1. Install Xcode (the version in `.xcode-version`), XcodeGen and bundler: `brew install xcodegen`, then `cd ios && bundle config set --local path vendor/bundle && bundle install`.
2. Copy `Config.example.xcconfig` to `Config.xcconfig` (gitignored) and fill in your team ID, bundle identifier, app group and display name.
3. `bundle exec fastlane generate` creates `Yak.xcodeproj` from `project.yml`.

## How it works

The app is a thin shell around the web app: one web view for each Yak, with its own cookies and storage (`Yak/Shell`). Everything on a page is the web app's, so a change there reaches the phone with the server's next deploy. Native code does only what a web page cannot: pairing (`Yak/Pairing`), notifications and Live Activities (`Yak/Push`), widgets (`YakWidgets`), the share sheet (`YakShare`) and the small settings sheet (`Yak/Settings`).

- **Sign-in.** The app holds one device token for each Yak. When the web view lands on `/login`, the app asks the API for a one-time code and posts it to `/desktop/session`, which signs the web view in and returns to the page the person wanted.
- **Links.** Pages of the Yak stay in its web view, a branch preview opens in a screen over it, and every other address opens in Safari.
- **Messages of the page.** The page posts to the `yakApp` message handler (`ShellMessage`), for example `{type: 'openSettings'}` from the menu's "App settings" row.
- **Windows.** On an iPad and Apple Vision Pro a pane of a thread, such as its preview, opens in a window of its own and stays on that thread (`Yak/Windows`). The window is a web view whose `window.name` names the pane, and the web app then draws that pane alone. There is one main window. All web views of a Yak share one session, and a sign-in ends the session before it, so they sign in one after another (`ShellSignInTurns`).
- **Apple Vision Pro.** `YakVision/target.yml` builds the same sources as a visionOS app. It has no Live Activities, widgets or share sheet, and pairs by address because apps cannot use the headset's cameras. TestFlight does not get it yet.

`Packages/YakKit` holds the logic without UIKit or SwiftUI. The menu bar app in `desktop/quick` uses it too, so it also has code that the iPhone app does not call.

## Everyday commands

- `bundle exec fastlane lint` checks the format and the project rules (`scripts/check-rules.sh`), and tests the rules themselves.
- `bundle exec fastlane test` runs the tests of `YakKit`, the unit tests and the UI tests on an iPhone Duo simulator. `only:YakTests/ShellModelTests` runs a part, `device:"iPhone 18 Pro"` takes another simulator.
- `bundle exec fastlane vision` builds the app for the simulator of Apple Vision Pro. On GitHub the job runs only when someone starts the iOS workflow by hand.
- `cd Packages/YakKit && swift test` runs only the package tests (also works on Linux).

The UI tests start their own small server (`YakUITests/TestYak.swift`). A Debug build starts with Yaks that are paired already when `YAK_TEST_YAKS` holds a `name|address|token` line for each. This also works with a Yak on your Mac: `SIMCTL_CHILD_YAK_TEST_YAKS="Local|http://127.0.0.1:8000|<device token>" xcrun simctl launch <device> <bundle identifier>`.

The simulator cannot fold or turn an iPhone Duo. An iPad on its side shows the layout of the unfolded phone.

## Limit of push trust

Every Yak this phone is paired with holds the same device token, so a push cannot prove which one sent it. A push names its Yak in its payload, and a paired Yak can claim to be another one. The app limits what such a push can do: it opens a thread or a task only on a paired Yak, an unpaired address only offers pairing, and an account or notification push opens only the fixed pages in `PushDestination.knownWebPaths`. A link from outside the app matches a Yak only by the address the app verified at pairing.

When you remove a Yak that does not answer, it is not told, and can send notifications for as long as another Yak is paired. The app shows none of them while it is open. Remove the phone under Settings, Devices of that Yak to end them.

## Building your own copy

Each company builds and signs its own app. You do these steps once, in this order. Every value below is an example; use your own and never commit it.

1. Join the Apple Developer Program and accept the current agreements in App Store Connect.
2. In App Store Connect, open Users and Access, Integrations, and create an API key with the Admin role. Download the `.p8` file once and keep it outside the repository, for example in `~/keys/`. Note the key ID and the issuer ID.
3. Create the app record in App Store Connect (My Apps, plus) for your bundle identifier, named like your `YAK_DISPLAY_NAME`. The API cannot create it.
4. Create an APNs key in the developer portal and give it to your Yak instance as the server's push setup describes (the key file on the server and `YAK_APNS_KEY_PATH`). The app cannot receive pushes without it.
5. Copy `Config.example.xcconfig` to `Config.xcconfig` and fill in `YAK_TEAM_ID`, `YAK_BUNDLE_ID`, `YAK_APP_GROUP` and `YAK_DISPLAY_NAME`.
6. Write the testers file outside the repository: one email address per line, at most 100. Point `YAK_TESTERS_FILE` at it.
7. Run bootstrap three times:
   - `bundle exec fastlane bootstrap dry_run:true` only reads and prints what it would do. Export `ASC_KEY_ID`, `ASC_ISSUER_ID`, `ASC_KEY_PATH` (the `.p8` file) and the `YAK_*` values from step 5 first. The lane names every missing value.
   - `bundle exec fastlane bootstrap` registers the three identifiers (`<id>`, `<id>.widgets`, `<id>.share`), enables their capabilities, creates the tester group and adds the testers.
   - Run it once more. Every row should read "already present" except the app group and Broadcast rows, which always read "check by hand".
8. Do each row that bootstrap marks "check by hand" or "needs a person" in the developer portal. Likely:
   - Register the app group and assign it to all three identifiers (the API cannot).
   - Turn on Broadcast Capability under Push Notifications for `<id>`.
   - Push Notifications is enabled on both `<id>` and `<id>.widgets`. On `<id>.widgets` it carries the widget push token; keep the app group and the Keychain group on it too. The app uses it for alerts and Live Activity tokens. The widget extension carries `aps-environment` for widget pushes, and automatic signing needs the capability on its identifier to make its profile.
   - Turn on Time Sensitive Notifications on `<id>`.
   - Debug builds get sandbox push tokens and Release builds get production tokens. An instance set to `production` pushes only to TestFlight builds, and a Release build run from Xcode gets a sandbox token that Apple refuses.
   - Invite anyone listed as "not an App Store Connect user yet".
9. Create the GitHub environment `testflight` (Settings, Environments), restricted to the `main` branch, with required reviewers if you want them. Add these:

   | Name | Kind | Lives in | Required | Example | What it is |
   |---|---|---|---|---|---|
   | `YAK_TEAM_ID` | variable | environment | yes | `YOUR_TEAM_ID` | Your Apple developer team |
   | `YAK_BUNDLE_ID` | variable | environment | yes | `com.example.yak` | The app's bundle identifier |
   | `YAK_APP_GROUP` | variable | environment | yes | `group.com.example.yak` | The app group shared with the extensions |
   | `YAK_DISPLAY_NAME` | variable | environment | yes | `Yak` | The app's name |
   | `YAK_TESTER_GROUP` | variable | environment | yes | `Yak team` | The TestFlight group that receives each build |
   | `ASC_KEY_ID` | secret | environment | yes | `ABC123DEFG` | The App Store Connect API key ID |
   | `ASC_ISSUER_ID` | secret | environment | yes | a UUID | The key's issuer ID |
   | `ASC_KEY_CONTENT` | secret | environment | yes | base64 of the `.p8` file | The key itself (`base64 -i AuthKey.p8 \| pbcopy`) |
   | `YAK_IOS_RELEASE` | variable | repository | yes | `on` | The release switch (see below) |
   | `YAK_BUILD_NUMBER_OFFSET` | variable | environment | no | `0` | Added to the run number after you rename the workflow |

   `YAK_IOS_RELEASE` is set under Settings, Secrets and variables, Actions, Variables, not in the environment: a job-level `if` is evaluated before the environment applies and cannot read the environment's variables. Without it a fork skips the release job quietly. With it set and a value missing, the lane stops at its first step and names each missing value. Allow the workflow to push `ios/v*` tags if you protect tags.
10. Run the "iOS release" workflow by hand (Actions, "iOS release", Run workflow, lane `beta`). The job summary shows the version, build number, tester group and tag.
11. Open TestFlight on your iPhone, install the build and open it.

## The share sheet

The sheet sends straight to the Yak and stays open until the Yak has the message. A second try carries the same key, so the Yak never gets the message twice. The extension reads the paired Yaks from the app group, and the token from the Keychain group that both targets list first in their entitlements.

## Releases

- The version lives in `VERSION` and changes by pull request.
- Every merge to `main` that touches `ios/` builds and uploads to TestFlight. There is no tag trigger: the release job writes the tag itself, `ios/v<version>-<build>`, and `refresh` and the release notes read these tags.
- The build number is the workflow's run number (`412`, and `412.2` on a re-run). The lane refuses when that is not above TestFlight's latest build. After you rename the workflow the run numbers restart; set `YAK_BUILD_NUMBER_OFFSET` high enough to stay above the last build.
- TestFlight builds expire after 90 days. On the 1st of every other month the `refresh` lane rebuilds the last released tag, so a build is always available.
- GitHub turns off scheduled workflows in a public repository after 60 days without repository activity. A quiet fork can lose the refresh this way. Whether a tag pushed by the workflow's own `GITHUB_TOKEN` counts as activity is not stated in GitHub's documentation, so do not rely on it; a merge to `main` is the sure way. To check, open the Actions tab: a turned-off workflow shows as disabled. Turn it back on with Actions, "iOS release", "Enable workflow". A manual run of `refresh` covers a missed one.
