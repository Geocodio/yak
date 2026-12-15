# Task 5 report: the model behind the window

Commit 6915a1930 on feat/mac-app-quick. Nothing under ios/ changed (no iOS build needed).

## Built
- `Sources/QuickCore/Panel/PanelNotice.swift`: `PanelNotice`, `PanelAction`, `resolve`. Text is `String` (via `String(localized:)`), keys added to `App/Resources/Localizable.xcstrings`.
- `Sources/QuickCore/Panel/TaskPanelModel.swift`: `TaskPanelModel`, `StartLabel`, `StartResult`.
- Tests: `PanelNoticeTests`, `TaskPanelModelTests`, `PanelSupport` (transport, harness). 36 new tests.
- Fixed the over-long doc comment on `onCloseShortcut`.

## RED
`swift test --filter "TaskPanelModelTests|PanelNoticeTests"` before the implementation:
`PanelSupport.swift:137:86: error: cannot find type 'TaskPanelModel' in scope` ... `error: Build failed`.

## GREEN
`scripts/check.sh` (format lint, rules, `swift test -warnings-as-errors`): exit 0, `Test run with 173 tests in 15 suites passed`. The 36 new tests were run 6 times in a row without a failure (one flake found and fixed: the test clock was shared with the sessions' 30-minute timer).

## Decisions and deviations
- `resolve` has two more labels than the brief: `installationName:` (texts name the Yak), `hasText:` (W7 "write something first") and `pinned:` (a choice that is gone or refused, held by the model until the person changes repository, work or account). Order: not saved, signed out, app/server too old, pinned, gone repository, unusable account, failed setup, missing text/repository (only after Start), no lists, offline, not answering, still loading. Still loading also shows when Start waited 5 s for a session that was still starting.
- `PanelAction` has a 6th case `updateApp` (board C9 has "Update and restart"). `serverTooOld` uses `checkAgain`.
- Copy with no board: `branchGone`, `accountUnusable`, `accountGone`, `serverTooOld`, `missingText`, `refusedRepository` without reason were written in the boards' voice. `setupFailed` uses W3's line. Please check these words.
- `noLists` has C6's text ("You are offline, ...") also when the Yak does not answer and there are no lists (the brief's order puts it before not answering). Board C6 has no text for that case.
- `notYak` counts as a failed request for `noteRequest` besides network failures and 5xx (otherwise the window would stay silent). A 503 `github_unavailable` from `openWork` does not count and keeps the choice.
- Gone detection: the model never lets `NewThreadForm` swap a picked repository or account silently. A picked repository that the lists no longer hold stays in the form and is named (`repositoryGone`); a picked account that is gone is cleared and `accountGone` is pinned; a PR or branch that `openWork` does not list is cleared and `branchGone` is pinned; a 422 from `openWork` pins `refusedRepository(repo, reason)` with the reason from `details.errors.pull_request.0` or `.branch.0`. Start does nothing while any of these shows.
- The model reads the draft with its own `Cache` over the same `FileStore` (the session's `composerDraft` needs no session either, but this keeps one path), and the lists with `ShareContextStore.read`. It needs `files` in its init: `TaskPanelModel(sessions:files:clock:installation:settleTimeout:)`. `form`, `text` and `attachments` are settable (views bind to them; each change schedules the 500 ms save).
- Installation choice: an opening with an empty window starts at the default installation, or at the first installation (default first) whose draft holds a text or file, so a waiting text is never hidden. A window with a text keeps its installation. `choose` moves text and files (files are copied through the other session; if a copy fails nothing moves and the other draft is shown), the mode goes along.
- Start: flag set before the first await; the second call returns `.stayedOpen`. The `send_key` is in the draft on disk before `session.send`; `Outbox.enqueue` returns the existing item for a known key, so a draft that survives a crash starts nothing twice (tested). `.started` is returned after `send` returned, which is after the outbox list was written (tested by reading the file). A failed write gives `.notSaved` and keeps the key in the draft (tested with a read-only folder).
- Launch without a network (checked, tested): when `me` fails with a network error the session still becomes `.active`, builds its outbox, and retries `me`. So Start saves to the outbox and the label is "Start later". Nothing is missing. If `me` takes longer than `settleTimeout` (5 s) the window stays open with `stillLoading` and the text stays in the draft; the task is not saved in that case (there is no outbox before the session is active). A smaller change is not obvious; if that case matters, `InstanceSession` would need an outbox before `me` answers.
- `restore(_:)` returns `Bool`, works on the current installation (the caller must `choose` first; the item carries no installation), takes the item out of the outbox with `takeOutboxItem` (so a new start with the same key is not answered with the old refused item), and only works on an empty window. A refused item with code `validation_failed` pins `refusedRepository(repo, reason: nil)`.

## Concerns for later tasks
- `OutboxRefusal` keeps only `code` and `message`, so the reason in `details.errors` is lost for a refused item. Task 8 needs a `reason` in YakKit's refusal if the message should show it (the server's message is "The request is not valid.").
- `form.work` is looked up on every opening through `openWork(repo:search:number:)`; task 7's picker should set the work with `form.selectWork`.
- Lists are asked for again only when older than 30 s (age from the share context file or the last answer).

# Fix round 1

## RED
Tests first (`TaskPanelModelOrderTests`, new `PanelSupport` settings, updated old tests). Before the change:
`PanelSupport.swift:148:76: error: extra argument 'settings' in call`, then no `PanelNotice.noListsNotAnswering`, `refusedByYak`, `model.flush()`, `QuickSessions.isLoaded`. Build failed.
A first version of the new model also showed one real crash that the tests found: `swift test` exited with signal 11 in `chooseAndCloseDuringStartChangeNothingAboutTheTask` (the locked setters undid a change by assigning inside `didSet`, which `@Observable` runs again; now `revert` guards it).

## GREEN
- `scripts/check.sh`: exit 0, 193 tests pass (the EscapeKeyTests warning is older and not an error).
- The 56 panel tests ran 10 times in a row: all passed.
- `swift test` in YakKit: 1938 tests pass. iOS: `xcodebuild build-for-testing` (scheme Yak, simulator SDK, `-skipPackagePluginValidation -skipMacroValidation`) succeeds. I did not run the iOS app tests (no simulator matched the 27.0 deployment target in this session); the YakKit changes only add optional fields and an overload.

## Structure
- One line of operations (`run`): load, save, choose, start, restore, closed, flush each wait for the one before and read the window when their turn comes. Typing is a plain assignment. The list requests are not in the line.
- One `Cache` per installation for the life of the model.
- `start()` sets `isLocked` at once; `text`, `form` and `attachments` ignore changes while locked; `choose` and `restore` return at once while a start runs. Inside the line start takes installation, session, lists, form, text, files and key first and uses only those. If the lists on disk lack a choice it asks Yak once before judging (only Yak's answer may say "gone").
- YakKit: `ComposerDraft.wasSubmitted` (optional, an init overload with it), `OutboxRefusal.reason` and `.field` (optional, an init overload; filled from `details.errors`). YakKit tests for both and for old files.
- QuickSettings: `lastShownInstallation`. QuickSessions: `isLoaded`.

## The numbered points
1 stored text first, typed text on a new line, saved at once, `closed()` waits for the load. 2 the draft loads when the model is created and before any save, start, restore, close or flush. 3 `choose`: files copied first (failure: stay, `notSaved`), target draft written with its files, text read at the switch, source removed after. 4 see structure. 5 `wasSubmitted` written before `enqueue`; a submitted draft the outbox holds is removed at load; edited gets a new key and copied files; unchanged keeps the key. 6 restore writes the draft (marked submitted) before taking the item; `unavailable` puts the former draft back; text typed meanwhile stays after the item's. 7 a gone account stays in the form (id not in the list), a gone branch or pull request stays in the form and is found again by the lookup on every opening, choice and restore; any pick clears it. 8 a watcher while the window is open asks again when the health becomes ready and after a failure at 5, 10, 20, then every 30 seconds; "still loading" only while a request runs (or the session starts). 9 extra repositories go through `repositoryAccess`; refused gives `refusedRepository` with the reason; repeated and gone extras give notices; every `.stayedOpen` has a notice. 10 `hasMore` with no match keeps the choice. 11 a removed or replaced installation: content moves to the default installation, or stays in memory with `signedOut`, nothing written to the removed folder (removal also erases its folder). 12 default installation, except the last shown one (kept in QuickSettings) while a text or file waits there. 13 `noListsNotAnswering` with "Try again". 15 no failure counted while the session has no client (health starting). 16 `choose` resets the flags. 17 only a fresh answer may call a choice gone. 18 `refusedRepository` only when the refusal field is `repo`/`repositories...`, else `refusedByYak(reason or message)`. 19 a later good lookup clears a refused lookup. 20 assertion removed. `flush()` added.

## Notes
- `PanelNotice` gained `noListsNotAnswering(String)` and `refusedByYak(String)`; `resolve` gained `listsAreFresh:` and `goneWork:` (both with defaults). New strings are in the catalog: "%@ does not answer, and your repositories have not loaded yet. Your text is kept." and "%@ is listed twice. Remove one of them." (the second is my wording).
- Not covered by a dedicated test: items 15, 16 (small code paths).

## Fix round 2

Rules, each in one place:
- A (text leaves the window only when confirmed on disk): `Cache.writeComposerDraft` in YakKit returns whether the file is as asked (overload; `saveComposerDraft` unchanged). The model's `write(_:_:)` writes, checks the result, compares the draft with the window again after the await and writes again when it changed. `writeDraft`, `switchTo` (source draft, target draft, source removal) and the leftover removal all use it. A failed write keeps the window where it is, removes nothing and shows `notSaved`. A removed installation keeps its text in the window and adds it after the default's draft on a new line; its files went with the folder, so the text moves without them and the notice says "Your files could not be moved. Add them again." A file added while others are copied is copied too (loop until every window file has a copy).
- B (a used key belongs to the content it was submitted with): `ComposerDraft.wasSubmitted` is replaced by `submittedDigest` (SHA-256 of text, choices, files by name; old files decode as nil). It is set before the send and never recalculated at load. At load an unchanged draft whose key is in the outbox is removed; unchanged and not in the outbox keeps its key; a changed draft, or text typed before the load, keeps the old digest, so Start gives it a new key with its files copied. `choose` never deletes files of a submitted draft. Missing files at that copy say "Some of your files are missing. Add them again." instead of "no space left".
- C (no network request in the line, one time limit for Start): Start's first step writes the draft. Everything it then waits for (starting session, a list request, the access checks) shares one deadline of `settleTimeout`; offline or not answering skips the access checks, an access check without an answer does not stop the task. `restore` looks the work up after the line. `closed()` and `flush()` only write. Start does nothing when the installation or the text differ from what the person saw at the press.
- Points: list requests are single-flight (`requestLists`, joined by `opened`, `retry`, `choose` and the watcher); every result without lists pauses (Retry-After, else 5/10/20/30 s) and only a change to ready ends the pause; any refusal answer with no lists notes the request as failed so `noListsNotAnswering` shows; while the Yak is `notAnswering` and the window is open the watcher asks again; `.cancelled` is never a failure; `refusedByYak` does not block Start and goes when text, choices or files change.

Tests first: `TaskPanelModelRuleTests.swift` (22 tests, with the 404/403/429 probe as an argument test) was written before the model change. Against 64ba66ff4 it did not build, which is the failing output I have; I did not capture a run of each probe's behaviour on the old code:
```
TaskPanelModelRuleTests.swift:98:34: error: type 'PanelNotice?' has no member 'filesNotMoved'
TaskPanelModelRuleTests.swift:109:22: error: cannot find 'SubmittedDigest' in scope
TaskPanelModelRuleTests.swift:113:30: error: cannot find 'SubmittedDigest' in scope
```
Also replaced `anOlderAnswerAfterANewerOneIsDropped` by `oneRequestForTheListsAtATime`; `aDraftThatWaitsThereIsShownAndThisOneIsKept` now loads the installations (it had treated a never-loaded installation as removed, which the old code hid).

Results: `scripts/check.sh` exit 0 (215 tests); the panel tests (69) passed 10 of 10 runs; YakKit `swift test` 1939 tests pass; iOS `xcodebuild build-for-testing` (scheme Yak, with -skipPackagePluginValidation -skipMacroValidation) succeeded; the iOS app tests were not run.

Not covered by a test: the branch where Start is pressed while a `choose` is already past its guard (installation differs at Start's turn); it needs a race that the harness cannot hold still.
