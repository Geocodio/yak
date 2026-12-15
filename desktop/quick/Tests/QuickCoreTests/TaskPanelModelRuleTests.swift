import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private let oneHost = "one.example.test"
private let twoHost = "two.example.test"
private let api = NewThreadDraft(repo: "example/api", mode: "fix")

private func isRefused(_ item: OutboxItem) -> Bool {
    if case .refused = item.state { true } else { false }
}

/// The three rules of the second fix round: text leaves the window only when it is confirmed on disk; a used key
/// belongs to the content it was submitted with; no network request sits in the line.
@MainActor @Suite struct TaskPanelModelRuleTests {
    private func two(age: Duration = .zero) async throws -> (PanelHarness, Instance, Instance, TaskPanelModel) {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        let two = try await harness.pair(twoHost)
        try harness.transport.setOptions(panelOptions())
        try harness.seedLists(one, panelOptions(), age: age)
        try harness.seedLists(two, panelOptions(), age: age)
        await harness.sessions.start()
        harness.sessions.setDefault(one.id)
        return (harness, one, two, await harness.model(one))
    }

    /// While locked, writing a file into the installation's cache folder fails.
    private func lockCache(_ harness: PanelHarness, _ instance: Instance, _ isLocked: Bool) throws {
        let folder = harness.folder.appending(path: InstanceFolders.cache(instance.id))
        try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        try FileManager.default.setAttributes([.posixPermissions: isLocked ? 0o500 : 0o700], ofItemAtPath: folder.path)
    }

    // MARK: Rule A

    @Test func chooseToAnInstallationWithADraftSavesTheLastTypingFirst() async throws {
        let (harness, one, two, model) = try await two()
        await harness.saveDraft(two, ComposerDraft(text: "Docs"))
        await model.opened()
        model.text = "Fix"
        harness.files.holdNextDraftWrite()
        let moving = Task { await model.choose(installation: two) }
        await waitUntil("the write is held") { harness.files.isHoldingAWrite }
        model.text = "Fix the footer"
        harness.files.letGo()
        await moving.value
        #expect(model.text == "Docs")
        #expect(await harness.draft(one)?.text == "Fix the footer")
    }

    @Test func chooseStaysWhenTheSourceDraftCannotBeWritten() async throws {
        let (harness, one, two, model) = try await two()
        await harness.saveDraft(two, ComposerDraft(text: "Docs"))
        await model.opened()
        model.text = "Fix"
        try lockCache(harness, one, true)
        await model.choose(installation: two)
        #expect(model.installation.id == one.id && model.text == "Fix" && model.notice == .notSaved)
        try lockCache(harness, one, false)
        await model.closed()
        #expect(await harness.draft(one)?.text == "Fix")
    }

    @Test func chooseStaysWhenTheTargetDraftCannotBeWritten() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        model.text = "Fix"
        try lockCache(harness, two, true)
        await model.choose(installation: two)
        #expect(model.installation.id == one.id && model.text == "Fix" && model.notice == .notSaved)
        try lockCache(harness, two, false)
        await model.closed()
        #expect(await harness.draft(one)?.text == "Fix")
    }

    @Test func aRemovedInstallationAddsTheTextAfterTheDraftOfTheDefault() async throws {
        let (harness, one, two, model) = try await two()
        await harness.saveDraft(two, ComposerDraft(text: "Docs"))
        await model.opened()
        model.text = "Fix"
        try await harness.sessions.remove(one.id)
        await model.flush()
        #expect(model.installation.id == two.id && model.text == "Docs\nFix")
        #expect(await harness.draft(two)?.text == "Docs\nFix")
    }

    @Test func aRemovedInstallationWritesItsTextAtOnceWhenTheDefaultHoldsOnlyFiles() async throws {
        let (harness, one, two, model) = try await two()
        let session = try #require(harness.sessions.session(two.id))
        let stored = try await session.storeAttachment(
            Data("x".utf8), fileName: "a.png", contentType: "image/png", reference: "Image #1", sendKey: UUID())
        await harness.saveDraft(two, ComposerDraft(text: "", attachments: [stored]))
        await model.opened()
        model.text = "Fix"
        try await harness.sessions.remove(one.id)
        await model.flush()
        #expect(model.installation.id == two.id && model.text == "Fix")
        #expect(await harness.draft(two)?.text == "Fix")
    }

    @Test func aTrailingSpaceDoesNotMakeASecondTask() {
        #expect(
            SubmittedDigest.of(text: "Fix ", newThread: nil, attachments: [])
                == SubmittedDigest.of(text: "Fix", newThread: nil, attachments: []))
    }

    @Test func aStartForAnotherInstallationThanTheOneSeenSaysSo() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        model.text = "Fix"
        let seen = (id: one.id, text: "Fix", wasLoaded: true)
        await model.choose(installation: two)
        #expect(await model.startAsPressed(seen) == .stayedOpen)
        #expect(model.notice == .windowChanged)
        #expect(await harness.outboxItems(two).isEmpty)
    }

    @Test func aRemovedInstallationMovesTheTextWithoutItsErasedFiles() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        let session = try #require(harness.sessions.session(one.id))
        let stored = try await session.storeAttachment(
            Data("x".utf8), fileName: "a.png", contentType: "image/png", reference: "Image #1", sendKey: UUID())
        model.text = "Fix"
        model.attachments = [stored]
        try await harness.sessions.remove(one.id)
        await model.flush()
        #expect(model.installation.id == two.id && model.text == "Fix" && model.attachments.isEmpty)
        #expect(model.notice == .filesNotMoved)
        #expect(await harness.draft(two)?.text == "Fix")
    }

    // MARK: Rule B

    @Test func aLeftoverThatIsUnchangedAndInTheOutboxIsRemoved() async throws {
        let (harness, one, _, model) = try await two()
        await model.opened()
        model.text = "Old"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let digest = SubmittedDigest.of(text: "Old", newThread: model.form.draft, attachments: [])
        _ = digest
        let leftover = ComposerDraft(
            text: "Old", model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
            submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: []))
        await harness.saveDraft(one, leftover)
        let again = await harness.model(one)
        await again.opened()
        #expect(again.text.isEmpty)
        #expect(await harness.draft(one) == nil)
    }

    @Test func aLeftoverLoadedBeforeTheSessionExistedIsRemovedWhenTheWindowOpens() async throws {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        try harness.transport.setOptions(panelOptions())
        try harness.seedLists(one, panelOptions())
        let key = UUID()
        let item = OutboxItem(
            id: key, target: .newThread(api), text: "Old", model: nil, delivery: .steer, attachments: [],
            state: .waiting, mayHaveReachedServer: true, createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(one.id), protection: .untilFirstUnlock)
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: "Old", model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
                submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: [])))
        let model = await harness.model(one)
        // The app loads the window before the sessions start: no outbox exists yet to say the task is there.
        await model.flush()
        #expect(model.text == "Old")
        await harness.sessions.start()
        await model.opened()
        #expect(model.text.isEmpty)
        #expect(await harness.draft(one) == nil)
    }

    @Test func aTextSetAsideComesBackWhenTheLeftoverIsRemovedAtOpening() async throws {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        try harness.transport.setOptions(panelOptions())
        try harness.seedLists(one, panelOptions())
        let key = UUID()
        let item = OutboxItem(
            id: key, target: .newThread(api), text: "Old", model: nil, delivery: .steer, attachments: [],
            state: .waiting, mayHaveReachedServer: true, createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(one.id), protection: .untilFirstUnlock)
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: "Old", model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
                submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: [])))
        await Cache(instance: one.id, files: harness.files, clock: harness.modelClock)
            .saveComposerDraft(ComposerDraft(text: "Set aside"), for: .setAside)
        let model = await harness.model(one)
        // The app loads the window before the sessions start: no outbox exists yet to say the task is there.
        await model.flush()
        #expect(model.text == "Old")
        await harness.sessions.start()
        await model.opened()
        #expect(model.text == "Set aside")
        #expect(await harness.draft(one)?.text == "Set aside")
    }

    @Test func anEditedDraftSurvivesARestartAndGetsANewKey() async throws {
        let (harness, one, _, model) = try await two()
        await model.opened()
        model.text = "Old"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let edited = ComposerDraft(
            text: "Old and more", model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
            submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: []))
        await harness.saveDraft(one, edited)
        let again = await harness.model(one)
        await again.opened()
        #expect(again.text == "Old and more")
        #expect(await harness.draft(one)?.text == "Old and more")
        guard case .started(let newKey) = await again.start() else {
            Issue.record("not started")
            return
        }
        #expect(newKey != key)
        #expect(await harness.outboxItems(one).first { $0.id == newKey }?.text == "Old and more")
    }

    @Test func textTypedBeforeTheLoadMakesTheDraftDifferent() async throws {
        let (harness, one, _, _) = try await two()
        let key = UUID()
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: "Old", model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
                submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: [])))
        let again = await harness.model(one)
        again.text = "typed"
        await again.closed()
        #expect(again.text == "Old\ntyped")
        #expect(await harness.draft(one)?.text == "Old\ntyped")
        guard case .started(let newKey) = await again.start() else {
            Issue.record("not started")
            return
        }
        #expect(newKey != key)
    }

    @Test func aChosenAwayDraftThatWasSubmittedKeepsItsFiles() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        let session = try #require(harness.sessions.session(one.id))
        let stored = try await session.storeAttachment(
            Data("x".utf8), fileName: "a.png", contentType: "image/png", reference: "Image #1", sendKey: UUID())
        let digest = SubmittedDigest.of(text: "Fix", newThread: nil, attachments: [stored])
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: "Fix", model: nil, effort: nil, sendKey: UUID(), attachments: [stored], newThread: nil,
                submittedDigest: digest))
        let again = await harness.model(one)
        await again.opened()
        await again.choose(installation: two)
        #expect(again.installation.id == two.id && again.text == "Fix" && again.attachments.count == 1)
        #expect(try harness.files.exists(stored.path))
    }

    @Test func aDraftWhoseFilesAreGoneSaysSoAfterItsContentChanged() async throws {
        let (harness, one, _, _) = try await two()
        let session = try #require(harness.sessions.session(one.id))
        let stored = try await session.storeAttachment(
            Data("x".utf8), fileName: "a.png", contentType: "image/png", reference: "Image #1", sendKey: UUID())
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: "Old and more", model: nil, effort: nil, sendKey: UUID(), attachments: [stored], newThread: api,
                submittedDigest: SubmittedDigest.of(text: "Old", newThread: api, attachments: [stored])))
        try harness.files.remove(stored.path)
        let model = await harness.model(one)
        await model.opened()
        #expect(await model.start() == .stayedOpen)
        #expect(model.notice == .filesMissing)
    }

    // MARK: Rule C

    @Test func aRefusedStartKeepsTheLastTyping() async throws {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        try harness.seedLists(one, panelOptions())
        harness.transport.set("me", .json(401, #"{"error":"device_revoked","message":"m","details":{}}"#))
        await harness.sessions.start()
        let model = await harness.model(one)
        await model.opened()
        model.text = "Fix"
        #expect(await model.start() == .stayedOpen)
        #expect(await harness.draft(one)?.text == "Fix")
    }

    @Test func anAccessCheckWithoutAnAnswerDoesNotStopTheTask() async throws {
        let (harness, one, _, _) = try await two()
        harness.transport.set("access", .hang)
        let model = await harness.model(one, settleTimeout: .milliseconds(100))
        await model.opened()
        model.text = "Fix"
        model.form.addExtraRepository("example/api", role: "context")
        guard case .started = await model.start() else {
            Issue.record("not started")
            return
        }
    }

    @Test func offlineSkipsTheAccessChecks() async throws {
        let (harness, one, _, _) = try await two()
        await harness.sessions.networkChanged(isOnline: false)
        let model = await harness.model(one)
        await model.opened()
        model.text = "Fix"
        model.form.addExtraRepository("example/api", role: "context")
        guard case .started = await model.start() else {
            Issue.record("not started")
            return
        }
        #expect(harness.transport.count("access") == 0)
    }

    @Test func restoreDoesNotHoldTheLineForTheLookup() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set("start", .json(422, #"{"error":"validation_failed","message":"Nope","details":{}}"#))
        await model.opened()
        model.form.selectWork(ContinuedWork(pullRequest: nil, branch: "b", title: nil))
        model.text = "Look"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { await harness.outboxItems(one).first { $0.id == key }.map(isRefused) ?? false }
        let gate = Gate()
        harness.transport.set(
            "work", .gated(gate, 200, #"{"defaultBranch":"main","pullRequests":[],"branches":[],"hasMore":false}"#))
        let item = try #require(await harness.outboxItems(one).first)
        let restoring = Task { await model.restore(item) }
        await waitUntil("the lookup waits") { gate.waitingCount == 1 }
        await model.flush()
        #expect(await harness.draft(one)?.text == "Look")
        gate.open()
        #expect(await restoring.value)
    }

    @Test func aStartPressedRightAfterChooseSendsWhatThePersonSaw() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        model.text = "Fix"
        let moving = Task { await model.choose(installation: two) }
        let starting = Task { await model.start() }
        await moving.value
        guard case .started = await starting.value else {
            Issue.record("not started")
            return
        }
        #expect(await harness.outboxItems(one).map(\.text) == ["Fix"])
        #expect(await harness.outboxItems(two).isEmpty)
    }

    // MARK: The loop

    @Test(arguments: [404, 403, 429])
    func anAnswerWithoutListsIsAskedAgainOnlyAfterAPause(status: Int) async throws {
        let (harness, one, _, _) = try await two()
        try FileManager.default.removeItem(at: harness.folder.appending(path: InstanceFolders.shareContext(one.id)))
        harness.transport.set(
            "options",
            .reply(status, #"{"error":"refused","message":"m","details":{}}"#, ["Retry-After": "120"]))
        let model = await harness.model(one)
        await model.opened()
        await waitUntil("the pause runs") { harness.modelClock.sleeperCount > 0 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.transport.count("options") == 1)
        #expect(model.notice == .noListsNotAnswering(oneHost))
        await model.closed()
    }

    @Test func aFailedRequestWaitsItsPauseUntilTheYakIsReadyAgain() async throws {
        let (harness, one, _, _) = try await two()
        try FileManager.default.removeItem(at: harness.folder.appending(path: InstanceFolders.shareContext(one.id)))
        harness.transport.set("options", .fail(.cannotConnectToHost))
        let model = await harness.model(one)
        await model.opened()
        await waitUntil("the pause runs") { harness.modelClock.sleeperCount > 0 }
        let asked = harness.transport.count("options")
        #expect(asked >= 1)
        // Nothing moves the pause on: the clock is stepped by hand.
        #expect(harness.transport.count("options") == asked)
        try harness.transport.setOptions(panelOptions(repos: ["example/back"]))
        await harness.sessions.networkChanged(isOnline: false)
        await harness.sessions.networkChanged(isOnline: true)
        await waitUntil("the lists are back") { model.options?.repos.map(\.slug) == ["example/back"] }
        await model.closed()
    }

    @Test func aLookupThatFailsMakesTheLoopAskForTheListsAgain() async throws {
        let (harness, one, _, model) = try await two()
        await harness.saveDraft(
            one, ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/api", mode: "fix", branch: "b")))
        harness.transport.set("work", .json(500, "{}"))
        await model.opened()
        await waitUntil("asked again") { harness.transport.count("options") >= 1 }
        await model.closed()
    }

    @Test func aRetryAfterAndACancelledRequestAreTreatedRight() {
        let refused = APIError(status: 429, code: "x", message: "", details: [:], retryAfterSeconds: 120)
        #expect(TaskPanelModel.retryDelay(after: .server(refused), failures: 0) == .seconds(120))
        #expect(TaskPanelModel.retryDelay(after: .network(.timedOut), failures: 0) == .seconds(5))
        #expect(TaskPanelModel.retryDelay(after: .network(.timedOut), failures: 9) == .seconds(30))
        #expect(!TaskPanelModel.isUnanswered(.network(.cancelled)))
        #expect(TaskPanelModel.isUnanswered(.network(.timedOut)))
    }

    // MARK: Refusals by Yak

    @Test func aRefusalByYakDoesNotBlockStartAndGoesWhenTheContentChanges() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set(
            "start",
            .json(422, #"{"error":"validation_failed","message":"Nope","details":{"errors":{"branch":["Gone."]}}}"#))
        await model.opened()
        model.text = "Look"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { await harness.outboxItems(one).first { $0.id == key }.map(isRefused) ?? false }
        let item = try #require(await harness.outboxItems(one).first)
        #expect(await model.restore(item))
        #expect(model.notice == .refusedByYak("Gone."))
        harness.transport.set("start", .hang)
        guard case .started = await model.start() else {
            Issue.record("blocked")
            return
        }
        #expect(await model.restore(item) == false)
    }

    @Test func aRefusalByYakGoesWhenTheTextChanges() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set(
            "start",
            .json(422, #"{"error":"validation_failed","message":"Nope","details":{"errors":{"branch":["Gone."]}}}"#))
        await model.opened()
        model.text = "Look"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { await harness.outboxItems(one).first { $0.id == key }.map(isRefused) ?? false }
        #expect(await model.restore(try #require(await harness.outboxItems(one).first)))
        model.text += " more"
        #expect(model.notice == nil)
    }
}
