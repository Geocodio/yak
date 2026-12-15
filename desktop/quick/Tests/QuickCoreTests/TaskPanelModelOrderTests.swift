import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private let oneHost = "one.example.test"
private let twoHost = "two.example.test"
private let api = NewThreadDraft(repo: "example/api", mode: "fix")

private func json(_ options: NewThreadOptions) throws -> String {
    String(decoding: try JSONEncoder().encode(options), as: UTF8.self)
}

private func isRefused(_ item: OutboxItem) -> Bool {
    if case .refused = item.state { true } else { false }
}

/// The cases where the window's content was read again after an await.
@MainActor @Suite struct TaskPanelModelOrderTests {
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

    @Test func textTypedBeforeTheDraftIsReadComesAfterTheStoredText() async throws {
        let (harness, one, _, _) = try await two()
        await harness.saveDraft(one, ComposerDraft(text: "Stored"))
        let model = await harness.model(one)
        model.text = "typed"
        await model.closed()
        #expect(model.text == "Stored\ntyped")
        #expect(await harness.draft(one)?.text == "Stored\ntyped")
    }

    @Test func aStartBeforeAnyOpeningStillSeesTheStoredDraft() async throws {
        let (harness, one, _, _) = try await two()
        await harness.saveDraft(one, ComposerDraft(text: "Stored", newThread: api))
        let model = await harness.model(one)
        model.text += "x"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let item = try #require(await harness.outboxItems(one).first { $0.id == key })
        #expect(item.text == "Stored\nx")
        #expect(
            item.target
                == .newThread(NewThreadDraft(repo: "example/api", mode: "fix", claudeAccountId: 1, model: "opus")))
    }

    @Test func chooseCarriesTheTextAsItIsAtTheSwitchAndKeepsOneCopyOnDisk() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        model.text = "A"
        let moving = Task { await model.choose(installation: two) }
        model.text = "AB"
        await moving.value
        #expect(model.installation.id == two.id && model.text == "AB")
        #expect(await harness.draft(two)?.text == "AB")
        #expect(await harness.draft(one) == nil)
    }

    @Test func chooseStaysWhenAFileCannotBeCopied() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        let session = try #require(harness.sessions.session(one.id))
        let stored = try await session.storeAttachment(
            Data("x".utf8), fileName: "a.png", contentType: "image/png", reference: "Image #1", sendKey: UUID())
        model.text = "A"
        model.attachments = [stored]
        try harness.files.remove(stored.path)
        await model.choose(installation: two)
        #expect(model.installation.id == one.id && model.text == "A" && model.notice == .notSaved)
        #expect(await harness.draft(two) == nil)
    }

    @Test func chooseAndCloseDuringStartChangeNothingAboutTheTask() async throws {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        let two = try await harness.pair(twoHost)
        for instance in [one, two] { try harness.seedLists(instance, panelOptions()) }
        harness.sessions.setDefault(one.id)
        let gate = Gate()
        harness.transport.set("me", .gated(gate, 200, panelMeBody(oneHost)))
        let starting = Task { await harness.sessions.start() }
        await waitUntil("both sessions ask me") { gate.waitingCount == 2 }
        let model = await harness.model(one)
        model.text = "Fix"
        let result = Task { await model.start() }
        await waitUntil("the window is locked") { model.isLocked }
        await model.choose(installation: two)
        model.text = "typed while locked"
        let closing = Task { await model.closed() }
        gate.open()
        guard case .started(let key) = await result.value else {
            Issue.record("not started")
            return
        }
        await closing.value
        await starting.value
        #expect(model.installation.id == one.id && model.text.isEmpty)
        let items = await harness.outboxItems(one)
        #expect(items.map(\.text) == ["Fix"] && items.first?.id == key)
        #expect(await harness.outboxItems(two).isEmpty)
        #expect(await harness.draft(one) == nil)
        #expect(await harness.draft(two) == nil)
    }

    private func submitted(_ key: UUID, text: String) -> ComposerDraft {
        ComposerDraft(
            text: text, model: nil, effort: nil, sendKey: key, attachments: [], newThread: api,
            submittedDigest: SubmittedDigest.of(text: text, newThread: api, attachments: []))
    }

    @Test func aSubmittedDraftThatTheOutboxHoldsIsDropped() async throws {
        let (harness, one, _, model) = try await two()
        await model.opened()
        model.text = "Fix"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await harness.saveDraft(one, submitted(key, text: "Fix"))
        let again = await harness.model(one)
        await again.opened()
        #expect(again.text.isEmpty)
        #expect(await harness.draft(one) == nil)
    }

    @Test func aSubmittedDraftThatIsEditedGetsANewKeyAndAnUnchangedOneKeepsIt() async throws {
        let (harness, one, _, _) = try await two()
        let key = UUID()
        await harness.saveDraft(one, submitted(key, text: "Old"))
        let unchanged = await harness.model(one)
        await unchanged.opened()
        #expect(unchanged.text == "Old")
        #expect(await unchanged.start() == .started(key))
        await harness.saveDraft(one, submitted(key, text: "Old"))
        let edited = await harness.model(one)
        await edited.opened()
        edited.text = "New"
        guard case .started(let newKey) = await edited.start() else {
            Issue.record("not started")
            return
        }
        #expect(newKey != key)
        #expect(await harness.outboxItems(one).first { $0.id == newKey }?.text == "New")
    }

    @Test func restoreSetsTheTextAsideAndPutsTheFormerDraftBackWhenTheItemIsGone() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set("start", .json(422, #"{"error":"validation_failed","message":"Nope","details":{}}"#))
        await model.opened()
        model.text = "Look into it"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { await harness.outboxItems(one).first { $0.id == key }.map(isRefused) ?? false }
        let item = try #require(await harness.outboxItems(one).first)
        let gone = OutboxItem(
            id: UUID(), target: item.target, text: "Not there", model: nil, delivery: .steer, attachments: [],
            state: item.state, createdAt: Date())
        let cache = Cache(instance: one.id, files: harness.files, clock: harness.modelClock)
        model.text = "typed"
        #expect(!(await model.restore(gone)) && model.text == "typed")
        #expect(await cache.composerDraft(.setAside) == nil)
        model.text = ""
        await harness.saveDraft(one, ComposerDraft(text: "", newThread: api))
        #expect(!(await model.restore(gone)))
        #expect(await harness.draft(one)?.newThread == api)
        #expect(await harness.draft(one)?.text == "")
        model.text = "typed"
        #expect(await model.restore(item) && model.text == "Look into it")
        #expect(await cache.composerDraft(.setAside)?.text == "typed")
    }

    @Test func aSetAsideDraftComesBackWhenTheWindowIsEmptyAtLoad() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set("start", .hang)
        await model.opened()
        model.text = "Look into it"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let item = try #require(await harness.outboxItems(one).first { $0.id == key })
        let cache = Cache(instance: one.id, files: harness.files, clock: harness.modelClock)
        await cache.saveComposerDraft(ComposerDraft(text: "Aside"), for: .setAside)
        // The state a stop leaves between writing the restored draft and taking the item.
        await harness.saveDraft(
            one,
            ComposerDraft(
                text: item.text, model: nil, effort: nil, sendKey: key, attachments: [], newThread: nil,
                submittedDigest: SubmittedDigest.of(text: item.text, newThread: nil, attachments: [])))
        let reopened = await harness.model(one)
        await reopened.opened()
        #expect(reopened.text == "Aside")
        #expect(await cache.composerDraft(.setAside) == nil)
    }

    @Test func aRefusalNamesTheRepositoryOnlyWhenItWasTheCause() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set(
            "start",
            .json(
                422,
                #"{"error":"validation_failed","message":"Nope","details":{"errors":{"branch":["The branch is gone."]}}}"#
            ))
        await model.opened()
        model.text = "Look into it"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { await harness.outboxItems(one).first { $0.id == key }.map(isRefused) ?? false }
        #expect(await model.restore(try #require(await harness.outboxItems(one).first)))
        #expect(model.notice == .refusedByYak("The branch is gone."))
    }

    @Test func aGoneAccountAndAGoneBranchSurviveACloseAndANewModel() async throws {
        let (harness, one, _, model) = try await two(age: .seconds(3600))
        let draft = NewThreadDraft(repo: "example/api", mode: "fix", claudeAccountId: 9, branch: "try-new-hero")
        await harness.saveDraft(one, ComposerDraft(text: "Fix", newThread: draft))
        harness.transport.set(
            "work", .json(200, #"{"defaultBranch":"main","pullRequests":[],"branches":[],"hasMore":false}"#))
        await model.opened()
        #expect(model.notice == .accountGone)
        await model.closed()
        let later = await harness.model(one)
        await later.opened()
        #expect(later.notice == .accountGone && later.form.accountID == LenientID("9"))
        later.form.selectAccount(LenientID("1"))
        #expect(later.notice == .branchGone("try-new-hero"))
        later.form.selectWork(nil)
        #expect(later.notice == nil)
    }

    @Test func aListThatHasMoreAndNoMatchKeepsTheChoice() async throws {
        let (harness, one, _, model) = try await two()
        await harness.saveDraft(
            one, ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/api", mode: "fix", branch: "b")))
        harness.transport.set(
            "work", .json(200, #"{"defaultBranch":"main","pullRequests":[],"branches":[],"hasMore":true}"#))
        await model.opened()
        #expect(model.notice == nil && model.form.work?.branch == "b")
    }

    @Test func aRefusedLookupGoesAwayWhenALaterLookupWorks() async throws {
        let (harness, one, _, model) = try await two()
        await harness.saveDraft(
            one, ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/api", mode: "fix", branch: "b")))
        harness.transport.queue(
            "work",
            [
                .json(422, #"{"error":"validation_failed","message":"m","details":{"errors":{"branch":["Closed."]}}}"#),
                .json(
                    200,
                    #"{"defaultBranch":"main","pullRequests":[],"branches":[{"name":"b","thread":null}],"hasMore":false}"#
                ),
            ])
        await model.opened()
        #expect(model.notice == .refusedRepository("example/api", reason: "Closed."))
        await model.closed()
        await model.opened()
        #expect(model.notice == nil)
    }

    @Test func aRepositoryMissingFromListsOnDiskIsNotCalledGoneUntilYakSaysSo() async throws {
        let (harness, one, _, model) = try await two()
        harness.transport.set("options", .fail(.cannotConnectToHost))
        await harness.saveDraft(
            one, ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/beyond", mode: "fix")))
        await model.opened()
        #expect(model.notice != .repositoryGone("example/beyond"))
        try harness.transport.setOptions(panelOptions())
        await model.retry()
        #expect(model.notice == .repositoryGone("example/beyond"))
    }

    @Test func theListsComeBackWhenTheNetworkReturns() async throws {
        let (harness, _, _, model) = try await two()
        await model.opened()
        await harness.sessions.networkChanged(isOnline: false)
        try harness.transport.setOptions(panelOptions(repos: ["example/after"]))
        await harness.sessions.networkChanged(isOnline: true)
        await waitUntil("the lists are asked for again") { model.options?.repos.map(\.slug) == ["example/after"] }
        await model.closed()
    }

    @Test func aFailedRequestIsAskedAgainWithGrowingPauses() async throws {
        let (harness, one, _, _) = try await two()
        harness.transport.set("options", .fail(.cannotConnectToHost))
        try FileManager.default.removeItem(at: harness.folder.appending(path: InstanceFolders.shareContext(one.id)))
        let model = await harness.model(one)
        await model.opened()
        #expect(model.notice == .noListsNotAnswering(oneHost))
        try harness.transport.setOptions(panelOptions(repos: ["example/later"]))
        await waitUntil("asked again after the pause") {
            harness.modelClock.tick()
            return model.options?.repos.map(\.slug) == ["example/later"]
        }
        #expect(model.notice == nil && harness.sessions.health(one.id) == .ready)
        await model.closed()
    }

    @Test func stillLoadingShowsOnlyWhileARequestRuns() async throws {
        let (harness, one, _, _) = try await two()
        try FileManager.default.removeItem(at: harness.folder.appending(path: InstanceFolders.shareContext(one.id)))
        let gate = Gate()
        harness.transport.set("options", .gated(gate, 200, try json(panelOptions())))
        let model = await harness.model(one)
        let opening = Task { await model.opened() }
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        await waitUntil("the timer runs") { harness.modelClock.sleeperCount > 0 }
        harness.modelClock.tick()
        await waitUntil("still loading") { model.notice == .stillLoading }
        gate.open()
        await opening.value
        #expect(model.notice == nil)
        await model.closed()
    }

    @Test func extraRepositoriesAreCheckedBeforeStart() async throws {
        let (harness, one, _, model) = try await two()
        await model.opened()
        model.text = "Fix"
        model.form.addExtraRepository("example/api", role: "context")
        harness.transport.set("access", .json(200, #"{"allowed":false,"reason":"No access."}"#))
        #expect(await model.start() == .stayedOpen)
        #expect(model.notice == .refusedRepository("example/api", reason: "No access."))
        model.form.removeExtraRepository("example/api")
        model.form.addExtraRepository("example/web", role: "context")
        #expect(await model.start() == .stayedOpen)
        #expect(model.notice?.text.contains("twice") == true)
        model.form.removeExtraRepository("example/web")
        model.form.addExtraRepository("example/old", role: "context")
        #expect(await model.start() == .stayedOpen)
        #expect(model.notice == .repositoryGone("example/old"))
        #expect(await harness.outboxItems(one).isEmpty)
    }

    @Test func aWindowOpensOnTheDefaultUnlessTheLastShownOneHoldsAWaitingText() async throws {
        let (harness, one, two, model) = try await two()
        await harness.saveDraft(two, ComposerDraft(text: "Update the docs"))
        await model.opened()
        #expect(model.installation.id == one.id && model.text.isEmpty)
        model.text = "Fix"
        await model.choose(installation: two)
        await model.closed()
        let restarted = await harness.model(one)
        await restarted.opened()
        #expect(restarted.installation.id == two.id && restarted.text == "Update the docs")
        restarted.text = ""
        await restarted.closed()
        let third = await harness.model(one)
        await third.opened()
        #expect(third.installation.id == one.id)
    }

    @Test func aRemovedInstallationMovesTheTextToTheDefaultOrKeepsItInMemory() async throws {
        let (harness, one, two, model) = try await two()
        await model.opened()
        model.text = "Fix"
        try await harness.sessions.remove(one.id)
        await model.flush()
        #expect(model.installation.id == two.id && model.text == "Fix")
        #expect(await harness.draft(two)?.text == "Fix")
        #expect(await harness.draft(one) == nil)
        try await harness.sessions.remove(two.id)
        model.text = "Fix more"
        await model.flush()
        #expect(model.notice == .signedOut(twoHost) && model.text == "Fix more")
        #expect(await model.start() == .stayedOpen)
        #expect(await harness.draft(two) == nil)
    }

    @Test func noListsSaysWhichOfTheTwoIsTrue() async throws {
        let (harness, one, _, _) = try await two()
        try FileManager.default.removeItem(at: harness.folder.appending(path: InstanceFolders.shareContext(one.id)))
        harness.transport.set("options", .fail(.cannotConnectToHost))
        let model = await harness.model(one)
        await model.opened()
        #expect(model.notice == .noListsNotAnswering(oneHost) && model.notice?.action == .tryAgain)
        await model.closed()
    }

    @Test func aStartThatWaitsForTheSessionAndThenSucceeds() async throws {
        let harness = PanelHarness()
        let one = try await harness.pair(oneHost)
        try harness.seedLists(one, panelOptions())
        let gate = Gate()
        harness.transport.set("me", .gated(gate, 200, panelMeBody(oneHost)))
        let starting = Task { await harness.sessions.start() }
        await waitUntil("the session asks me") { gate.waitingCount == 1 }
        let model = await harness.model(one)
        model.text = "Fix"
        let result = Task { await model.start() }
        await waitUntil("the window is locked") { model.isLocked }
        gate.open()
        guard case .started = await result.value else {
            Issue.record("not started")
            return
        }
        await starting.value
        #expect(await harness.outboxItems(one).map(\.text) == ["Fix"])
        #expect(!model.isLocked && model.text.isEmpty)
    }
}
