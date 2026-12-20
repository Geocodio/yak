import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private let oneHost = "one.example.test"
private let created = #"{"id":"t1"}"#
private let refusal =
    #"{"error":"validation_failed","message":"Nope","details":{"errors":{"claude_account_id":["The Work account has reached its limit"]}}}"#
private let revoked = #"{"error":"device_revoked","message":"m","details":{}}"#

private func isRefused(_ item: OutboxItem) -> Bool {
    if case .refused = item.state { true } else { false }
}

private func draftText(_ files: HeldFiles, _ path: String) -> String? {
    ((try? files.read(path)) ?? nil).flatMap { try? JSONDecoder().decode(ComposerDraft.self, from: $0) }?.text
}

@MainActor @Suite struct TaskMessagesTests {
    @MainActor struct World {
        let harness: PanelHarness
        let instance: Instance
        let model: TaskPanelModel
        let messages: TaskMessages
        let clock: SteppedClock

        var kinds: [TaskMessage.Kind] { messages.messages.map(\.kind) }
    }

    private func world(uploads: Bool = false, options: NewThreadOptions = panelOptions()) async throws -> World {
        let harness = PanelHarness(uploads: uploads)
        let instance = try await harness.pair(oneHost)
        try harness.transport.setOptions(options)
        try harness.seedLists(instance, options)
        await harness.sessions.start()
        let model = await harness.model(instance)
        await model.opened()
        let clock = SteppedClock()
        let messages = TaskMessages(sessions: harness.sessions, files: harness.files, clock: clock)
        messages.restorer = model
        messages.start()
        return World(harness: harness, instance: instance, model: model, messages: messages, clock: clock)
    }

    private func started(_ world: World, _ text: String, repo: String? = nil) async -> UUID? {
        if let repo { world.model.form.selectRepository(repo, options: panelOptions()) }
        world.model.text = text
        guard case .started(let key) = await world.model.start() else {
            Issue.record("not started")
            return nil
        }
        return key
    }

    // MARK: When a message shows

    @Test func aTaskThatYakAnswersWithinASecondOnlyShowsStarted() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        let gate = Gate()
        world.harness.transport.set("start", .gated(gate, 200, created))
        _ = await started(world, "Remove the banner from the landing page")
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        #expect(world.messages.messages.isEmpty)
        gate.open()
        await waitUntil("started") { world.kinds == [.started] }
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Started in web")
        #expect(message.detail == "Remove the banner from the landing page")
        #expect(message.action?.title == "Open thread")
        #expect(message.action?.kind == .openThread(path: "/threads/t1"))
        #expect(message.action?.installation == world.instance.id)
    }

    @Test func startingShowsAfterOneSecondAndIsReplacedByStarted() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        let gate = Gate()
        world.harness.transport.set("start", .gated(gate, 200, created))
        _ = await started(world, "Fix the footer")
        await waitUntil("the second is counted") { world.clock.sleeperCount == 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("starting") { world.kinds == [.starting] }
        #expect(world.messages.messages.first?.title == "Starting")
        #expect(world.messages.messages.first?.detail == "Fix the footer")
        #expect(world.messages.messages.first?.action == nil)
        gate.open()
        await waitUntil("started") { world.kinds == [.started] }
    }

    @Test func startedGoesAfterFourSecondsAndStaysUnderThePointer() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(200, created))
        _ = await started(world, "One")
        await waitUntil("started") { world.kinds == [.started] }
        await waitUntil("the timer runs") { world.clock.sleeperCount == 1 }
        await world.clock.advance(by: .seconds(3))
        #expect(world.kinds == [.started])
        await world.clock.advance(by: .seconds(1))
        await waitUntil("gone") { world.messages.messages.isEmpty }

        _ = await started(world, "Two")
        await waitUntil("started again") { world.kinds == [.started] }
        let id = try #require(world.messages.messages.first?.id)
        await waitUntil("the timer runs again") { world.clock.sleeperCount == 1 }
        world.messages.setHovering(id, isHovering: true)
        await world.clock.advance(by: .seconds(10))
        #expect(world.kinds == [.started])
        world.messages.setHovering(id, isHovering: false)
        await waitUntil("gone after the pointer left") { world.messages.messages.isEmpty }
    }

    @Test func aRefusedTaskStaysUntilThePersonActs() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(422, refusal))
        _ = await started(world, "Fix")
        await waitUntil("refused") { world.kinds == [.refused] }
        await world.clock.advance(by: .seconds(3600))
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Could not start the task")
        #expect(message.detail == "The Work account has reached its limit")
        #expect(message.action?.title == "Fix and retry")
    }

    @Test func aRepositoryInSetupGivesStartedWaitingForSetup() async throws {
        let world = try await world(options: panelOptions(runningSetup: ["example/web"]))
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(200, created))
        _ = await started(world, "Fix")
        await waitUntil("waiting") { world.kinds == [.waitingForSetup] }
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Started, waiting for setup")
        #expect(message.detail == "web is being set up. Yak begins after that.")
        #expect(message.action?.title == "Open thread")
    }

    @Test func aTaskThatCannotBeSentIsSavedAndTwoOfThemGiveOneBackOnlineMessage() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.notConnectedToInternet))
        _ = await started(world, "One")
        _ = await started(world, "Two", repo: "example/api")
        await waitUntil("two saved") { world.kinds == [.savedOffline, .savedOffline] }
        let saved = try #require(world.messages.messages.first)
        #expect(saved.title == "Saved, not started yet")
        #expect(saved.detail == "Yak starts it when you are back online")
        #expect(saved.action?.title == "Edit")
        world.harness.transport.set("start", .json(200, created))
        await waitUntil("one message") { world.kinds == [.backOnline(count: 2)] }
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Back online, 2 tasks started")
        #expect(message.detail == "In web and api")
        #expect(message.action?.title == "Show")
    }

    @Test func aRemovedMacGivesSignInWithTheRealNameAndTheTaskStartsAfterSigningInAgain() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(401, revoked))
        let key = await started(world, "Fix")
        await waitUntil("signed out") { world.kinds == [.savedSignedOut] }
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Saved, not started yet")
        #expect(message.detail == "Sign in to \(oneHost) to start it")
        #expect(message.action?.title == "Sign in")
        #expect(message.action?.kind == .signIn)
        #expect(try world.harness.savedOutbox(world.instance).map(\.id) == [try #require(key)])

        world.harness.transport.set("start", .json(200, created))
        let renewed = try await world.harness.pair(oneHost)
        await world.harness.sessions.add(renewed)
        await waitUntil("started without another click") { world.kinds == [.started] }
        #expect(try world.harness.savedOutbox(world.instance).isEmpty)
    }

    @Test func atMostThreeMessagesTheNewestOnTopRefusedFirst() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        func item(_ text: String, _ state: OutboxState) -> OutboxItem {
            OutboxItem(
                id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: text,
                model: nil, delivery: .steer, attachments: [], state: state, createdAt: Date())
        }
        let failed = OutboxRefusal(code: "validation_failed", message: "Nope")
        let items = [
            item("a", .waiting), item("b", .waiting), item("c", .refused(failed)), item("d", .waiting),
            item("e", .waiting),
        ]
        for count in 1...items.count {
            world.messages.receive(.items(Array(items.prefix(count))), installation: world.instance.id)
        }
        #expect(world.messages.messages.count == 3)
        #expect(world.kinds == [.refused, .savedOffline, .savedOffline])
        #expect(world.messages.messages.map(\.id) == [items[2], items[4], items[3]].map(\.id.uuidString))
    }

    // MARK: Putting a task back

    @Test func fixAndRetryPutsTextFilesAndChoicesBackInTheWindow() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(422, refusal))
        world.model.form.selectRepository("example/api", options: panelOptions())
        world.model.form.mode = .research
        world.model.text = "Look"
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "notes.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        guard case .started = await world.model.start() else {
            Issue.record("not started")
            return
        }
        await waitUntil("refused") { world.kinds == [.refused] }
        let action = try #require(world.messages.messages.first?.action)
        #expect(await world.messages.bringBack(action) == .restored)
        #expect(world.model.text == "Look" && world.model.form.repo == "example/api")
        #expect(world.model.form.mode == .research && world.model.attachments.map(\.fileName) == ["notes.txt"])
        #expect(world.messages.messages.isEmpty)
        #expect(await world.harness.outboxItems(world.instance).isEmpty)
    }

    @Test func theDraftIsOnDiskBeforeTheTaskLeavesTheOutbox() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(422, refusal))
        _ = await started(world, "Look")
        await waitUntil("refused") { world.kinds == [.refused] }
        world.model.text = "Already here"
        let seen = Locked<[(draft: String?, setAside: String?)]>([])
        let files = world.harness.files
        let id = world.instance.id
        files.onWrite = { path in
            guard path == OutboxInbox.itemsPath(id) else { return }
            seen.withLock {
                $0.append(
                    (
                        draftText(files, "\(InstanceFolders.cache(id))/new-thread.json"),
                        draftText(files, "\(InstanceFolders.cache(id))/threads/quick-set-aside/composer.json")
                    ))
            }
        }
        let action = try #require(world.messages.messages.first?.action)
        #expect(await world.messages.bringBack(action) == .restored)
        files.onWrite = { _ in }
        let writes = seen.withLock { $0 }
        #expect(!writes.isEmpty)
        #expect(writes.allSatisfy { $0.draft == "Look" && $0.setAside == "Already here" })
    }

    @Test func aTextThatWasInTheWindowIsSetAsideAndComesBackAfterTheRestoredTaskStarts() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(422, refusal))
        _ = await started(world, "Look")
        await waitUntil("refused") { world.kinds == [.refused] }
        world.model.text = "Already here"
        let action = try #require(world.messages.messages.first?.action)
        #expect(await world.messages.bringBack(action) == .restored)
        #expect(world.model.text == "Look")
        let cache = Cache(instance: world.instance.id, files: world.harness.files, clock: world.harness.modelClock)
        #expect(await cache.composerDraft(.setAside)?.text == "Already here")

        world.harness.transport.set("start", .json(200, created))
        guard case .started = await world.model.start() else {
            Issue.record("not started")
            return
        }
        #expect(world.model.text == "Already here")
        #expect(await cache.composerDraft(.setAside) == nil)
        #expect(await world.harness.draft(world.instance)?.text == "Already here")
    }

    @Test func aTextThatWasSetAsideComesBackWhenTheRestoredTaskIsCleared() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(422, refusal))
        _ = await started(world, "Look")
        await waitUntil("refused") { world.kinds == [.refused] }
        world.model.text = "Already here"
        #expect(await world.messages.bringBack(try #require(world.messages.messages.first?.action)) == .restored)
        world.model.text = ""
        await world.model.flush()
        #expect(world.model.text == "Already here")
        let cache = Cache(instance: world.instance.id, files: world.harness.files, clock: world.harness.modelClock)
        #expect(await cache.composerDraft(.setAside) == nil)
    }

    @Test func editOnATaskYakMayAlreadyHaveSaysSoAndOpensNothing() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.networkConnectionLost))
        _ = await started(world, "Fix")
        await waitUntil("saved") { world.kinds == [.savedOffline] }
        world.model.text = "Typed since"
        // A retry on the wire has an Edit; once the task rests the card says it may have started and has none.
        await waitUntil("the task rests") {
            world.messages.messages.first?.detail == "This task may have started already"
        }
        #expect(world.messages.messages.first?.action == nil)
        #expect(world.model.text == "Typed since")
        #expect(await world.harness.outboxItems(world.instance).count == 1)
        let message = try #require(world.messages.messages.first)
        #expect(message.detail == "This task may have started already" && message.action == nil)
    }

    @Test func aRefusedTaskOfASignedOutInstallationOffersSignInNotFix() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        let item = OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Add an FAQ",
            model: nil, delivery: .steer, attachments: [],
            state: .refused(OutboxRefusal(code: "validation_failed", message: "Nope")), createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(instance.id), protection: .untilFirstUnlock)
        try harness.tokens.removeToken(for: instance.id)
        await harness.sessions.start()
        let messages = TaskMessages(sessions: harness.sessions, files: harness.files, clock: SteppedClock())
        messages.start()
        defer { messages.stop() }
        await waitUntil("the card from disk") { messages.messages.map(\.kind) == [.refused] }
        #expect(messages.messages.first?.action?.kind == .signIn)
        #expect(messages.messages.first?.action?.title == "Sign in")
    }

    @Test func aSignedOutRelaunchShowsTheSavedCardFromDisk() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        let item = OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Add an FAQ",
            model: nil, delivery: .steer, attachments: [], state: .waiting, mayHaveReachedServer: false,
            createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(instance.id), protection: .untilFirstUnlock)
        try harness.tokens.removeToken(for: instance.id)
        await harness.sessions.start()
        let messages = TaskMessages(sessions: harness.sessions, files: harness.files, clock: SteppedClock())
        messages.start()
        defer { messages.stop() }
        await waitUntil("the card from disk") { messages.messages.map(\.kind) == [.savedSignedOut] }
        #expect(messages.messages.first?.action?.title == "Sign in")
    }

    @Test func aSavedTaskThatMayHaveReachedYakOffersNoEditOnTheCardAndSaysSoInTheMenu() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.networkConnectionLost))
        _ = await started(world, "Fix")
        await waitUntil("saved without Edit") {
            world.messages.messages.first?.detail == "This task may have started already"
        }
        #expect(world.messages.messages.first?.action == nil)
        // The outbox keeps retrying, so the menu is read from a snapshot in which the task rests again.
        await waitUntil("the menu says so without Edit") {
            let items = await world.harness.outboxItems(world.instance)
            let source = InstallationTasks(
                id: world.instance.id, name: "Example", host: nil, health: .ready, list: nil, listAsOf: nil,
                outbox: items, retryInSeconds: nil)
            let row = ActiveTasks.make(sources: [source], now: Date()).waiting.rows.first
            return row?.subtitle == "This task may have started already" && row?.opening == nil
        }
    }

    @Test func editOnATaskThatNeverLeftTheMacPutsItBackInTheWindow() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.notConnectedToInternet))
        _ = await started(world, "Fix")
        await waitUntil("saved") { world.kinds == [.savedOffline] }
        // A retry that is on the wire answers "unavailable"; the task is taken when it rests again.
        var outcome: QuickCore.RestoreOutcome?
        await waitUntil("the task rests and is taken") {
            guard let action = world.messages.messages.first?.action else { return true }
            outcome = await world.messages.bringBack(action)
            return outcome != .unavailable
        }
        #expect(outcome == .restored)
        #expect(world.model.text == "Fix")
        #expect(await world.harness.outboxItems(world.instance).isEmpty)
    }

    @Test func editWhileAnOfflineRetryIsOnTheWireIsUnavailableAndNotSticky() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        let gate = Gate()
        world.harness.transport.queue("start", [.fail(.notConnectedToInternet)])
        world.harness.transport.set("start", .gated(gate, 503, "{}"))
        _ = await started(world, "Fix")
        await waitUntil("the retry is on the wire") { gate.waitingCount == 1 }
        await waitUntil("the saved message") { world.messages.messages.first?.action != nil }
        let action = try #require(world.messages.messages.first?.action)
        #expect(await world.messages.bringBack(action) == .unavailable)
        #expect(world.messages.messages.first?.detail != "This task may have started already")
        gate.open()
    }

    @Test func theMayHaveStartedNoteGoesWhenTheTaskIsKnownNotToHaveLeft() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        let restorer = StubRestorer(outcome: .mayHaveStarted)
        world.messages.restorer = restorer
        func item(sent: Bool) -> OutboxItem {
            OutboxItem(
                id: fixedID, target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Fix",
                model: nil, delivery: .steer, attachments: [], state: .waiting, mayHaveReachedServer: sent,
                createdAt: Date())
        }
        world.messages.receive(.items([item(sent: true)]), installation: world.instance.id)
        #expect(world.messages.messages.first?.action == nil)
        world.messages.receive(.items([item(sent: false)]), installation: world.instance.id)
        #expect(world.messages.messages.first?.action?.title == "Edit")
        let action = try #require(world.messages.messages.first?.action)
        #expect(await world.messages.bringBack(action) == .mayHaveStarted)
        #expect(world.messages.messages.first?.action == nil)
        world.messages.receive(.items([item(sent: false)]), installation: world.instance.id)
        #expect(world.messages.messages.first?.action?.title == "Edit")
    }

    @Test func aRefusedTaskKeepsFixAndRetryWhileTheAppIsTooOld() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.notConnectedToInternet))
        _ = await started(world, "Fix")
        await waitUntil("saved") { world.kinds == [.savedOffline] }
        world.harness.transport.set(
            "me", .json(426, #"{"error":"protocol_too_old","message":"m","details":{"min_protocol":99}}"#))
        await world.harness.sessions.recheck(world.instance.id)
        await waitUntil("app too old") { world.kinds == [.savedNeedsUpdate] }
        let refused = OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Other",
            model: nil, delivery: .steer, attachments: [],
            state: .refused(OutboxRefusal(code: "validation_failed", message: "Nope")), createdAt: Date())
        world.messages.receive(
            .items(await world.harness.outboxItems(world.instance) + [refused]), installation: world.instance.id)
        #expect(world.messages.messages.first?.action?.title == "Fix and retry")
    }

    @Test func aTaskThatYakRetriedAfterAServerErrorIsNotBackOnline() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.queue("start", [.json(503, "{}")])
        world.harness.transport.set("start", .json(200, created))
        _ = await started(world, "Fix")
        await waitUntil("started") { world.kinds == [.started] }
    }

    @Test func removingAnInstallationDropsItsMessages() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .json(401, revoked))
        _ = await started(world, "Fix")
        await waitUntil("signed out") { world.kinds == [.savedSignedOut] }
        try await world.harness.sessions.remove(world.instance.id)
        await waitUntil("the message is gone") { world.messages.messages.isEmpty }
    }

    @Test func aTaskWaitingForANewerAppOrServerSaysWhichUpdateItNeeds() async throws {
        let world = try await world()
        defer { world.messages.stop() }
        world.harness.transport.set("start", .fail(.notConnectedToInternet))
        _ = await started(world, "Fix")
        await waitUntil("saved") { world.kinds == [.savedOffline] }
        world.harness.transport.set(
            "me", .json(426, #"{"error":"protocol_too_old","message":"m","details":{"min_protocol":99}}"#))
        await world.harness.sessions.recheck(world.instance.id)
        await waitUntil("app too old") { world.kinds == [.savedNeedsUpdate] }
        let app = try #require(world.messages.messages.first)
        #expect(
            app.title == "Saved, not started yet" && app.detail == "Install the newest version of this app to start it."
        )
        world.harness.transport.set("me", .reply(200, panelMeBody(oneHost), ["X-Yak-Protocol": "0"]))
        await world.harness.sessions.recheck(world.instance.id)
        await waitUntil("server too old") {
            world.messages.messages.first?.detail == "\(oneHost) needs an update before it can start this."
        }
    }

    @Test func theAnnouncementDoesNotChangeWithTheProgress() {
        func message(_ kind: TaskMessage.Kind, _ title: String, _ detail: String) -> TaskMessage {
            TaskMessage(id: "a", kind: kind, title: title, detail: detail, action: nil)
        }
        let first = message(.sendingFiles(count: 2, progress: 0.1), "Sending 2 files", "10% sent")
        let later = message(.sendingFiles(count: 2, progress: 0.2), "Sending 2 files", "20% sent")
        #expect(first.announcementKey == later.announcementKey)
        let next = message(.sendingFiles(count: 3, progress: 0.2), "Sending 3 files", "20% sent")
        #expect(first.announcementKey != next.announcementKey)
    }

    // MARK: Files on their way

    @Test func cancelWhileFilesAreOnTheirWayPutsTheTaskBack() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        world.model.text = "Fix"
        for name in ["a.txt", "b.txt"] {
            _ = await world.model.attach(
                Data(repeating: 1, count: 10), fileName: name, contentType: "text/plain", isImage: false,
                stored: { _ in })
        }
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 60, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("sending") { world.kinds == [.sendingFiles(count: 2, progress: 0.6)] }
        let message = try #require(world.messages.messages.first)
        #expect(message.title == "Sending 2 files")
        #expect(message.detail == "Yak starts when they are there. 60% sent")
        #expect(message.action?.title == "Cancel")
        #expect(await world.messages.bringBack(try #require(message.action)) == .restored)
        #expect(rig.session.cancelled == [key])
        #expect(world.model.text == "Fix" && world.model.attachments.map(\.fileName) == ["a.txt", "b.txt"])
        #expect(world.messages.messages.isEmpty)
        #expect(await world.harness.outboxItems(world.instance).isEmpty)
    }

    @Test func cancelOnceEveryByteIsSentLeavesTheTaskAndSaysItMayHaveStarted() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 100, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("sending") { world.kinds == [.sendingFiles(count: 1, progress: 1)] }
        // The card knows before anyone clicks: it has no Cancel.
        await waitUntil("no Cancel") { world.messages.messages.first?.action == nil }
        #expect(world.messages.messages.first?.detail == "This task may have started already")
        #expect(rig.session.cancelled.isEmpty)
        #expect(await world.harness.outboxItems(world.instance).map(\.id) == [key])
    }

    @Test func theCardLosesItsCancelWhenCancelAnswersMayHaveStarted() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 40, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("sending") { world.kinds == [.sendingFiles(count: 1, progress: 0.4)] }
        let action = try #require(world.messages.messages.first?.action)
        #expect(action.title == "Cancel")
        let restorer = StubRestorer(outcome: .mayHaveStarted)
        world.messages.restorer = restorer
        #expect(await world.messages.bringBack(action) == .mayHaveStarted)
        withExtendedLifetime(restorer) {}
        let card = try #require(world.messages.messages.first)
        #expect(card.action == nil && card.detail == "This task may have started already")
        #expect(card.title == "Sending 1 file")
    }

    @Test func theCardNeverShowsCancelAtOneHundredPercent() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 40, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("Cancel") { world.messages.messages.first?.action?.title == "Cancel" }
        // The summary arrives before the ledger is asked again; the card must not offer Cancel in between.
        world.messages.receive(UploadSummary(progress: [key: 1]), installation: world.instance.id)
        let card = try #require(world.messages.messages.first)
        #expect(card.action == nil && card.detail == "This task may have started already")
    }

    @Test func aRetriedUploadOffersCancelAgain() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 100, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("no Cancel") { world.messages.messages.first?.detail == "This task may have started already" }
        await rig.fail(key, on: world.instance.id)
        await waitUntil("held") { await world.harness.outboxItems(world.instance).first?.state == .waiting }
        await world.harness.sessions.wake()
        await waitUntil("attempt two") { rig.session.started.count == 2 }
        await waitUntil("recorded") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, attempt: 2, bytes: 30, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("Cancel is back") { world.messages.messages.first?.action?.title == "Cancel" }
    }

    /// A task with a file whose upload failed and waits for a trigger.
    private func failedUpload(sentBytes: Int64 = 40) async throws -> (World, UploadRig) {
        let world = try await world(uploads: true)
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: sentBytes, of: 100)
        await rig.fail(key, on: world.instance.id)
        await waitUntil("held") { await world.harness.outboxItems(world.instance).first?.state == .waiting }
        return (world, rig)
    }

    @Test func aFailedUploadSaysSoAndOffersEditAndTryAgain() async throws {
        let (world, rig) = try await failedUpload()
        defer { world.messages.stop() }
        await waitUntil("the card") { world.kinds == [.uploadFailed(count: 1)] }
        await waitUntil("Edit") { world.messages.messages.first?.secondaryAction?.kind == .edit }
        let card = try #require(world.messages.messages.first)
        #expect(card.title == "Could not send 1 file")
        #expect(card.detail == "Yak did not answer. The task is saved.")
        #expect(card.action?.title == "Try again")
        await world.messages.tryAgain(try #require(card.action))
        await waitUntil("attempt two") { rig.session.started.count == 2 }
        // The card says so at once, without the second that a first attempt waits.
        await waitUntil("sending") { world.kinds == [.sendingFiles(count: 1, progress: 0)] }
        let key = try #require(rig.session.started.last?.item)
        await waitUntil("recorded") { await rig.isUploading(key, on: world.instance.id) }
        await rig.fail(key, on: world.instance.id, attempt: 2)
        await waitUntil("failed again") { world.kinds == [.uploadFailed(count: 1)] }
    }

    @Test func editPutsATaskWhoseFilesWereNotSentBackIntoTheWindow() async throws {
        let (world, _) = try await failedUpload()
        defer { world.messages.stop() }
        await waitUntil("Edit") { world.messages.messages.first?.secondaryAction?.kind == .edit }
        let edit = try #require(world.messages.messages.first?.secondaryAction)
        #expect(await world.messages.bringBack(edit) == .restored)
        #expect(world.model.text == "Fix" && world.model.attachments.map(\.fileName) == ["a.txt"])
    }

    @Test func aFailedUploadThatWasAllSentOffersOnlyTryAgain() async throws {
        let (world, _) = try await failedUpload(sentBytes: 100)
        defer { world.messages.stop() }
        await waitUntil("the card") { world.kinds == [.uploadFailed(count: 1)] }
        let card = try #require(world.messages.messages.first)
        #expect(card.title == "No answer from Yak" && card.detail == "This task may have started already")
        #expect(card.action?.title == "Try again" && card.secondaryAction == nil)
    }

    @Test func aFailedUploadWhileOfflineWaitsForTheNetwork() async throws {
        let (world, _) = try await failedUpload()
        defer { world.messages.stop() }
        await world.harness.sessions.networkChanged(isOnline: false)
        await waitUntil("saved") { world.kinds == [.savedOffline] }
    }

    @Test func aFailedUploadStartsAgainWhenTheMacWakes() async throws {
        let (world, rig) = try await failedUpload()
        defer { world.messages.stop() }
        #expect(rig.session.started.count == 1)
        await world.harness.sessions.wake()
        await waitUntil("attempt two") { rig.session.started.count == 2 }
    }

    @Test func aFailedUploadStartsAgainWhenTheNetworkReturns() async throws {
        let (world, rig) = try await failedUpload()
        defer { world.messages.stop() }
        await world.harness.sessions.networkChanged(isOnline: true)
        await waitUntil("attempt two") { rig.session.started.count == 2 }
    }

    @Test func aFailedUploadStartsAgainWhenTheInstallationAnswersAgain() async throws {
        let (world, rig) = try await failedUpload()
        defer { world.messages.stop() }
        world.harness.sessions.noteRequest(world.instance.id, failed: true)
        #expect(rig.session.started.count == 1)
        world.harness.sessions.noteRequest(world.instance.id, failed: false)
        await waitUntil("attempt two") { rig.session.started.count == 2 }
    }

    @Test func aRelaunchWhileTheSystemHoldsTheUploadShowsNoCancel() async throws {
        let world = try await world(uploads: true)
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 40, of: 100)
        world.messages.stop()
        rig.relaunch(world.instance.id)
        let clock = SteppedClock()
        let relaunched = TaskMessages(sessions: world.harness.sessions, files: world.harness.files, clock: clock)
        defer { relaunched.stop() }
        relaunched.start()
        await waitUntil("the card waits for its timer") { clock.sleeperCount >= 1 }
        await clock.advance(by: .seconds(1))
        await waitUntil("the card") { relaunched.messages.first?.kind == .sendingFiles(count: 1, progress: 0) }
        await waitUntil("no Cancel") { relaunched.messages.first?.action == nil }
        #expect(relaunched.messages.first?.detail == "This task may have started already")
    }

    @Test func cancelingAnUploadThatJustFinishedShowsStarted() async throws {
        let world = try await world(uploads: true)
        defer { world.messages.stop() }
        let rig = try #require(world.harness.uploads)
        _ = await world.model.attach(
            Data(repeating: 1, count: 10), fileName: "a.txt", contentType: "text/plain", isImage: false,
            stored: { _ in })
        let key = try #require(await started(world, "Fix"))
        await waitUntil("the upload runs") { await rig.isUploading(key, on: world.instance.id) }
        await rig.progress(key, on: world.instance.id, bytes: 60, of: 100)
        await waitUntil("the second is counted") { world.clock.sleeperCount >= 1 }
        await world.clock.advance(by: .seconds(1))
        await waitUntil("sending") { world.kinds.count == 1 && world.kinds != [.starting] }
        let action = try #require(world.messages.messages.first?.action)
        await rig.answer(key, on: world.instance.id)
        #expect(await world.messages.bringBack(action) == .unavailable)
        await waitUntil("started") { world.kinds == [.started] }
        #expect(world.model.text.isEmpty)
    }
}

private let fixedID = UUID(uuidString: "00000000-0000-4000-8000-000000000001")!

@MainActor private final class StubRestorer: TaskRestoring {
    let outcome: QuickCore.RestoreOutcome
    init(outcome: QuickCore.RestoreOutcome) { self.outcome = outcome }
    func bringBack(_ item: OutboxItem, in installation: UUID, cancelling: Bool) async
        -> QuickCore.RestoreOutcome
    { outcome }
}

/// A value several threads may change.
final class Locked<Value>: @unchecked Sendable {
    private let lock = NSLock()
    private var value: Value

    init(_ value: Value) { self.value = value }

    func withLock<Result>(_ body: (inout Value) -> Result) -> Result { lock.withLock { body(&value) } }
}
