import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private let revoked = #"{"error":"device_revoked","message":"m","details":{}}"#
private let oneHost = "one.example.test"
private let twoHost = "two.example.test"

@MainActor @Suite struct TaskPanelModelTests {
    /// A harness with one started installation, lists on disk and the same lists from the network.
    private func ready(seed: Bool = true) async throws -> (PanelHarness, Instance, TaskPanelModel) {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.transport.setOptions(panelOptions())
        if seed { try harness.seedLists(instance, panelOptions()) }
        await harness.sessions.start()
        let model = await harness.model(instance)
        return (harness, instance, model)
    }

    @Test func showsTheLastKnownListsBeforeTheNetworkAnswers() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        let known = panelOptions(repos: ["example/known"])
        let fresh = panelOptions(repos: ["example/fresh"])
        let gate = Gate()
        harness.transport.set(
            "options", .gated(gate, 200, String(decoding: try JSONEncoder().encode(fresh), as: UTF8.self)))
        try harness.seedLists(instance, known, age: .seconds(3600))
        await harness.sessions.start()
        let model = await harness.model(instance)
        let opening = Task { await model.opened() }
        await waitUntil("the lists on disk") { model.options == known }
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        #expect(model.options == known && model.form.repo == "example/known" && model.notice == nil)
        gate.open()
        await opening.value
        #expect(model.options == fresh)
    }

    @Test func aQuietRefreshKeepsWhatThePersonPicked() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.form.selectRepository("example/api", options: panelOptions())
        model.form.selectModel("sonnet")
        try harness.seedLists(instance, panelOptions(), age: .seconds(3600))
        await model.closed()
        await model.opened()
        #expect(harness.transport.count("options") >= 1)
        #expect(model.form.repo == "example/api" && model.form.model == "sonnet" && model.notice == nil)
    }

    @Test func typingIsSavedAfterHalfASecondAndWhenTheWindowCloses() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.text = "Fix the footer"
        #expect(await harness.draft(instance) == nil)
        await waitUntil("the timer runs") { harness.modelClock.sleeperCount > 0 }
        harness.modelClock.tick()
        await waitUntil("the draft is on disk") { await harness.draft(instance)?.text == "Fix the footer" }
        model.text = "Fix the footer links"
        await model.closed()
        #expect(await harness.draft(instance)?.text == "Fix the footer links")
    }

    @Test func startWritesToDiskBeforeItReports() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.text = "Fix the footer"
        let result = await model.start()
        guard case .started(let key) = result else {
            Issue.record("not started: \(result)")
            return
        }
        let saved = try harness.savedOutbox(instance)
        #expect(saved.map(\.id) == [key] && saved.first?.text == "Fix the footer")
        #expect(await harness.draft(instance) == nil)
        #expect(model.text.isEmpty)
    }

    @Test func twoQuickStartsMakeOneTask() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.text = "Fix the footer"
        async let first = model.start()
        async let second = model.start()
        let results = await [first, second]
        #expect(results.filter { if case .started = $0 { true } else { false } }.count == 1)
        #expect(results.contains(.stayedOpen))
        #expect(await harness.outboxItems(instance).count == 1)
    }

    @Test func aStartAfterACrashUsesTheSameKey() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.text = "Fix the footer"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        // The app died after the item was on disk and before the draft went: the draft is still there.
        await harness.saveDraft(instance, ComposerDraft(text: "Fix the footer", sendKey: key))
        let again = await harness.model(instance)
        await again.opened()
        #expect(await again.start() == .started(key))
        #expect(await harness.outboxItems(instance).count == 1)
    }

    @Test func aFullDiskKeepsTheWindowOpenWithTheText() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        let folder = harness.folder.appending(
            path: (OutboxInbox.itemsPath(instance.id) as NSString).deletingLastPathComponent)
        try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        try FileManager.default.setAttributes([.posixPermissions: 0o500], ofItemAtPath: folder.path)
        model.text = "Fix the footer"
        let result = await model.start()
        #expect(result == .stayedOpen)
        #expect(model.notice == .notSaved)
        #expect(!model.text.isEmpty)
        let key = try #require(await harness.draft(instance)?.sendKey)
        try FileManager.default.setAttributes([.posixPermissions: 0o700], ofItemAtPath: folder.path)
        #expect(await model.start() == .started(key))
        #expect(model.notice == nil)
    }

    @Test func theMenuOffersEveryInstallation() async throws {
        let harness = PanelHarness()
        let first = try await harness.pair(oneHost)
        let second = try await harness.pair(twoHost)
        await harness.sessions.start()
        let model = await harness.model(first)
        #expect(Set(model.installations.map(\.id)) == [first.id, second.id])
    }

    @Test func checkingAgainAsksTheListsAgain() async throws {
        let (harness, _, model) = try await ready()
        await model.opened()
        let before = harness.transport.count("options")
        await model.checkAgain()
        #expect(harness.transport.count("options") > before)
    }

    @Test func offlineStartsLaterWithTheKnownLists() async throws {
        let (harness, _, model) = try await ready()
        await harness.sessions.networkChanged(isOnline: false)
        await model.opened()
        #expect(model.startLabel == .startLater && model.canStart)
        #expect(model.notice == .offline)
        model.text = "Fix the footer"
        guard case .started = await model.start() else {
            Issue.record("not started")
            return
        }
    }

    @Test func offlineWithoutListsCannotStart() async throws {
        let (harness, _, model) = try await ready(seed: false)
        harness.transport.set("options", .fail(.notConnectedToInternet))
        await harness.sessions.networkChanged(isOnline: false)
        await model.opened()
        #expect(!model.canStart)
        #expect(model.notice == .noLists)
        model.text = "Fix the footer"
        #expect(await model.start() == .stayedOpen)
        #expect(model.text == "Fix the footer")
    }

    @Test func aLaunchWithoutNetworkStillSavesTheTask() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.seedLists(instance, panelOptions())
        harness.transport.set("me", .fail(.notConnectedToInternet))
        await harness.sessions.networkChanged(isOnline: false)
        await harness.sessions.start()
        let model = await harness.model(instance)
        await model.opened()
        model.text = "Fix the footer"
        #expect(model.startLabel == .startLater)
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        #expect(try harness.savedOutbox(instance).map(\.id) == [key])
        await harness.sessions.session(instance.id)?.stop()
    }

    @Test func signedOutCannotStartButKeepsTheText() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.seedLists(instance, panelOptions())
        harness.transport.set("me", .json(401, revoked))
        await harness.sessions.start()
        let model = await harness.model(instance)
        await model.opened()
        model.text = "Fix the footer"
        #expect(!model.canStart)
        #expect(model.notice == .signedOut(oneHost))
        #expect(await model.start() == .stayedOpen)
        #expect(model.text == "Fix the footer")
        await model.closed()
        #expect(await harness.draft(instance)?.text == "Fix the footer")
    }

    @Test func tooOldInstallationsCannotStart() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.seedLists(instance, panelOptions())
        harness.transport.set(
            "me", .json(426, #"{"error":"protocol_too_old","message":"m","details":{"min_protocol":99}}"#))
        await harness.sessions.start()
        let model = await harness.model(instance)
        await model.opened()
        model.text = "Fix the footer"
        #expect(!model.canStart && model.notice == .appTooOld(oneHost))
        #expect(await model.start() == .stayedOpen)
    }

    @Test func startWhileTheSessionStartsWaitsForIt() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.seedLists(instance, panelOptions())
        let gate = Gate()
        harness.transport.set("me", .gated(gate, 401, revoked))
        let starting = Task { await harness.sessions.start() }
        await waitUntil("the session asks me") { gate.waitingCount == 1 }
        let model = await harness.model(instance)
        await model.opened()
        model.text = "Fix the footer"
        let starting2 = Task { await model.start() }
        await waitUntil("the window is locked") { model.isLocked }
        gate.open()
        #expect(await starting2.value == .stayedOpen)
        #expect(!model.isLocked && model.notice == .signedOut(oneHost))
        await starting.value
    }

    @Test func startGivesUpWaitingAfterTheTimeout() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.seedLists(instance, panelOptions())
        let gate = Gate()
        harness.transport.set("me", .gated(gate, 200, "{}"))
        let starting = Task { await harness.sessions.start() }
        await waitUntil("the session asks me") { gate.waitingCount == 1 }
        let model = await harness.model(instance, settleTimeout: .milliseconds(50))
        await model.opened()
        model.text = "Fix the footer"
        #expect(await model.start() == .stayedOpen)
        #expect(model.notice == .stillLoading && model.text == "Fix the footer" && !model.isLocked)
        gate.open()
        await starting.value
    }

    @Test func textFollowsToAnotherInstallation() async throws {
        let (harness, one, model) = try await ready()
        let two = try await harness.pair(twoHost)
        try harness.seedLists(two, panelOptions())
        await harness.sessions.start()
        await model.opened()
        model.text = "Fix the footer"
        await model.choose(installation: two)
        #expect(model.installation.id == two.id && model.text == "Fix the footer")
        #expect(await harness.draft(one) == nil)
        #expect(await harness.draft(two)?.text == "Fix the footer")
    }

    @Test func aDraftThatWaitsThereIsShownAndThisOneIsKept() async throws {
        let (harness, one, model) = try await ready()
        let two = try await harness.pair(twoHost)
        try harness.seedLists(two, panelOptions())
        await harness.sessions.start()
        await harness.sessions.loadInstallations()
        await harness.saveDraft(two, ComposerDraft(text: "Update the docs"))
        await model.opened()
        model.text = "Fix the footer"
        await model.choose(installation: two)
        #expect(model.text == "Update the docs")
        #expect(await harness.draft(one)?.text == "Fix the footer")
        await model.choose(installation: one)
        #expect(model.text == "Fix the footer")
    }

    @Test func afterAStartTheNextWindowIsEmptyWithTheSameRepository() async throws {
        let (harness, instance, model) = try await ready()
        await model.opened()
        model.form.selectRepository("example/api", options: panelOptions())
        model.text = "Fix the footer"
        guard case .started = await model.start() else {
            Issue.record("not started")
            return
        }
        #expect(model.text.isEmpty && model.form.repo == "example/api")
        await model.closed()
        await model.opened()
        #expect(model.text.isEmpty && model.form.repo == "example/api")
        let later = await harness.model(instance)
        await later.opened()
        #expect(later.form.repo == "example/api")
    }

    @Test func anAnswerForAnotherInstallationIsDropped() async throws {
        let (harness, _, model) = try await ready(seed: false)
        let two = try await harness.pair(twoHost)
        try harness.seedLists(two, panelOptions(repos: ["example/two"]))
        await harness.sessions.start()
        let gate = Gate()
        harness.transport.set(
            "options",
            .gated(
                gate, 200,
                String(decoding: try JSONEncoder().encode(panelOptions(repos: ["example/one"])), as: UTF8.self)))
        let opening = Task { await model.opened() }
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        await model.choose(installation: two)
        gate.open()
        await opening.value
        #expect(model.options?.repos.map(\.slug) == ["example/two"])
    }

    @Test func oneRequestForTheListsAtATime() async throws {
        let (harness, instance, _) = try await ready(seed: false)
        try harness.seedLists(instance, panelOptions(), age: .seconds(3600))
        let model = await harness.model(instance)
        let gate = Gate()
        harness.transport.set(
            "options",
            .gated(
                gate, 200,
                String(decoding: try JSONEncoder().encode(panelOptions(repos: ["example/one"])), as: UTF8.self)))
        let first = Task { await model.opened() }
        await waitUntil("the first request waits") { gate.waitingCount == 1 }
        let again = Task { await model.retry() }
        let second = Task { await model.opened() }
        await Task.yield()
        gate.open()
        await first.value
        await again.value
        await second.value
        #expect(harness.transport.count("options") == 1)
        #expect(model.options?.repos.map(\.slug) == ["example/one"])
        await model.closed()
    }

    @Test func theHealthFollowsWhatTheListRequestsSaw() async throws {
        let (harness, instance, model) = try await ready()
        harness.transport.set("options", .fail(.cannotConnectToHost))
        await model.retry()
        #expect(harness.sessions.health(instance.id) == .notAnswering)
        #expect(model.notice == .notAnswering(oneHost))
        harness.transport.set("options", .json(500, "{}"))
        await model.retry()
        #expect(harness.sessions.health(instance.id) == .notAnswering)
        try harness.transport.setOptions(panelOptions())
        await model.retry()
        #expect(harness.sessions.health(instance.id) == .ready)
        harness.transport.set("options", .json(401, revoked))
        await model.retry()
        #expect(harness.sessions.health(instance.id) != .notAnswering)
    }

    @Test func aPickedRepositoryThatIsGoneIsNamedAndNeverReplaced() async throws {
        let (harness, instance, model) = try await ready()
        await harness.saveDraft(
            instance, ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/old", mode: "fix")))
        await model.opened()
        #expect(model.notice == .repositoryGone("example/old"))
        #expect(model.form.repo == "example/old")
        #expect(await model.start() == .stayedOpen)
        model.form.selectRepository("example/api", options: panelOptions())
        #expect(model.notice == nil)
    }

    @Test func aPickedAccountThatIsGoneIsNeverReplacedSilently() async throws {
        let (harness, instance, model) = try await ready()
        await harness.saveDraft(
            instance,
            ComposerDraft(text: "Fix", newThread: NewThreadDraft(repo: "example/api", mode: "fix", claudeAccountId: 9)))
        await model.opened()
        #expect(model.notice == .accountGone && model.form.accountID == LenientID("9"))
        #expect(await model.start() == .stayedOpen)
        model.form.selectAccount(LenientID("1"))
        #expect(model.notice == nil)
    }

    @Test func aPickedBranchThatIsNoLongerOpenIsNamed() async throws {
        let (harness, instance, model) = try await ready()
        let work = ContinuedWork(pullRequest: nil, branch: "try-new-hero", title: nil)
        let draft = NewThreadDraft(repo: "example/api", mode: "fix", branch: "try-new-hero")
        await harness.saveDraft(instance, ComposerDraft(text: "Fix", newThread: draft))
        harness.transport.set(
            "work", .json(200, #"{"defaultBranch":"main","pullRequests":[],"branches":[],"hasMore":false}"#))
        await model.opened()
        #expect(model.notice == .branchGone("try-new-hero") && model.form.work == work)
        model.form.selectWork(nil)
        #expect(model.notice == nil)
    }

    @Test func aLookupThatCannotCheckKeepsTheChoice() async throws {
        let (harness, instance, model) = try await ready()
        let draft = NewThreadDraft(repo: "example/api", mode: "fix", branch: "try-new-hero")
        await harness.saveDraft(instance, ComposerDraft(text: "Fix", newThread: draft))
        harness.transport.set("work", .json(503, #"{"error":"github_unavailable","message":"m","details":{}}"#))
        await model.opened()
        #expect(model.notice == nil && model.form.work?.branch == "try-new-hero")
    }

    @Test func aRefusedPullRequestShowsItsReason() async throws {
        let (harness, instance, model) = try await ready()
        let draft = NewThreadDraft(repo: "example/api", mode: "fix", pullRequest: 12, branch: "fix-footer")
        await harness.saveDraft(instance, ComposerDraft(text: "Fix", newThread: draft))
        harness.transport.set(
            "work",
            .json(
                422,
                #"{"error":"validation_failed","message":"m","details":{"errors":{"pull_request":["This pull request is closed."]}}}"#
            ))
        await model.opened()
        #expect(model.notice == .refusedRepository("example/api", reason: "This pull request is closed."))
    }

    @Test func restorePutsARefusedItemBackOnlyIntoAnEmptyWindow() async throws {
        let (harness, instance, model) = try await ready()
        harness.transport.set("start", .json(422, #"{"error":"validation_failed","message":"Nope","details":{}}"#))
        await model.opened()
        model.form.selectRepository("example/api", options: panelOptions())
        model.form.mode = .research
        model.text = "Look into it"
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("the item is refused") {
            await harness.outboxItems(instance).first { $0.id == key }.map {
                if case .refused = $0.state { true } else { false }
            } ?? false
        }
        let item = try #require(await harness.outboxItems(instance).first)
        #expect(await model.restore(item))
        #expect(model.text == "Look into it" && model.form.repo == "example/api" && model.form.mode == .research)
        #expect(model.notice == .refusedByYak("Nope"))
        #expect(await harness.outboxItems(instance).isEmpty)
        #expect(!(await model.restore(item)))
    }
}
