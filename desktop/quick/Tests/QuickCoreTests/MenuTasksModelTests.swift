import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@MainActor
@Suite("MenuTasksModel")
struct MenuTasksModelTests {
    private static let working = """
        {"needsYou":[],"threads":[{"id":"t1","title":"Remove the banner","repo":"example/web","status":"running",
        "isPrivate":false,"isShared":false,"isUnattended":false,"isStarred":false,"canDelete":true,
        "group":"today","children":[],"step":"Running the tests"}],"needsYouCount":0,"hasAnyThreads":true}
        """
    private static let errorBody = #"{"error":"rate_limited","message":"","details":{}}"#

    struct World {
        let harness: PanelHarness
        let instance: Instance
        let model: MenuTasksModel
        let clock: SteppedClock
    }

    private func world(
        threads: PanelAnswer = .json(200, working), me: PanelAnswer? = nil, host: String = "one.example.test"
    ) async throws -> World {
        let harness = PanelHarness()
        if let me { harness.transport.set("me", me) }
        harness.transport.set("threads", threads)
        let instance = try await harness.pair(host)
        await harness.sessions.start()
        let clock = SteppedClock()
        let model = MenuTasksModel(sessions: harness.sessions, clock: clock)
        model.start()
        return World(harness: harness, instance: instance, model: model, clock: clock)
    }

    /// The loop has finished a request and sleeps, so an advance of the clock cannot pass it by.
    private func waitForSleep(_ world: World, sleepers: Int = 1) async {
        await waitUntil("the loop sleeps") { world.clock.sleeperCount >= sleepers }
    }

    /// After an advance short of every deadline each sleeper is back asleep. The countdown of an open menu wakes every
    /// second and registers its next sleep a moment later, so the count is awaited, not read once.
    private func expectSleeping(_ world: World, sleepers: Int = 1) async {
        await waitUntil("the sleepers are asleep") { world.clock.sleeperCount == sleepers }
    }

    @Test func theDiskListIsOnlyReadForAnInstallationWithoutASignIn() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        let item = OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Add an FAQ",
            model: nil, delivery: .steer, attachments: [], state: .waiting, mayHaveReachedServer: false,
            createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(instance.id), protection: .untilFirstUnlock)
        await harness.sessions.loadInstallations()
        // The sign-in is there and no outbox is built yet: nothing is known, so nothing is shown.
        #expect(await harness.sessions.waitingTasks(instance.id) == nil)
        try harness.tokens.removeToken(for: instance.id)
        #expect(await harness.sessions.waitingTasks(instance.id)?.map(\.id) == [item.id])
    }

    @Test func aSignedOutRelaunchShowsTheWaitingTasksFromDiskWithASignInAction() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        let item = OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Add an FAQ",
            model: nil, delivery: .steer, attachments: [], state: .waiting, mayHaveReachedServer: false,
            createdAt: Date())
        try harness.files.write(
            try JSONEncoder().encode([item]), to: OutboxInbox.itemsPath(instance.id), protection: .untilFirstUnlock)
        try harness.tokens.removeToken(for: instance.id)
        await harness.sessions.start()
        let model = MenuTasksModel(sessions: harness.sessions, clock: SteppedClock())
        model.start()
        defer { model.stop() }
        await waitUntil("the row from disk") { model.tasks.waiting.rows.map(\.title) == ["Add an FAQ"] }
        #expect(model.tasks.waiting.rows.first?.opening == .signIn)
        #expect(model.tasks.waiting.rows.first?.actionTitle == "Sign in")
    }

    @Test func aClosedMenuAsksEverySixtySecondsAndAnOpenOneEveryFive() async throws {
        let world = try await world()
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") == 1 }
        await waitForSleep(world)
        await world.clock.advance(by: .seconds(59))
        await expectSleeping(world)
        #expect(transport.count("threads") == 1)
        await world.clock.advance(by: .seconds(1))
        await waitUntil("second request") { transport.count("threads") == 2 }
        world.model.setMenuOpen(true)
        await waitUntil("asked at once on opening") { transport.count("threads") == 3 }
        // The loop and the countdown of the open menu both sleep.
        await waitForSleep(world, sleepers: 2)
        await world.clock.advance(by: .seconds(4))
        await expectSleeping(world, sleepers: 2)
        #expect(transport.count("threads") == 3)
        await world.clock.advance(by: .seconds(1))
        await waitUntil("five seconds later") { transport.count("threads") == 4 }
        #expect(world.model.tasks.working.rows.map(\.title) == ["Remove the banner"])
    }

    @Test func aLiveChannelSlowsTheClosedPollToFiveMinutesAndLosingItAsksAtOnce() async throws {
        let world = try await world()
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") == 1 }
        await waitForSleep(world)
        world.model.setChannelLive(world.instance.id, true)
        // The sleeping 60 s wait ends, and the next wait is five minutes.
        await world.clock.advance(by: .seconds(60))
        await waitUntil("second request") { transport.count("threads") == 2 }
        await waitForSleep(world)
        await world.clock.advance(by: .seconds(299))
        await expectSleeping(world)
        #expect(transport.count("threads") == 2)
        world.model.setChannelLive(world.instance.id, false)
        await waitUntil("asked at once when the channel is lost") { transport.count("threads") == 3 }
        world.model.setMenuOpen(true)
        await waitUntil("asked at once on opening") { transport.count("threads") == 4 }
    }

    @Test func aChannelThatIsLiveBeforeTheModelKnowsTheInstallationKeepsItsFlag() async throws {
        let world = try await world()
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") == 1 }
        world.model.setChannelLive(UUID(), true)
        world.model.setChannelLive(world.instance.id, true)
        world.model.setChannelLive(world.instance.id, false)
        await waitUntil("asked at once when the channel is lost") { transport.count("threads") == 2 }
    }

    @Test func aPushedCountSurvivesAnOlderFetchAndShowsWithoutAList() async throws {
        let gate = Gate()
        let world = try await world(threads: .gated(gate, 200, Self.working))
        defer { world.model.stop() }
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        world.model.setNeedsYouCount(world.instance.id, 4)
        #expect(world.model.tasks.icon == .count(4))
        gate.open()
        await waitUntil("the answer is in") { world.model.tasks.working.rows.count == 1 }
        #expect(world.model.tasks.icon == .count(4))
    }

    @Test func onlyOneRequestIsOnItsWayPerInstallation() async throws {
        let gate = Gate()
        let world = try await world(threads: .gated(gate, 200, Self.working))
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        for _ in 0..<3 { world.model.refreshNow() }
        #expect(transport.count("threads") == 1)
        #expect(gate.waitingCount == 1)
        gate.open()
        await waitUntil("one new request after the old one") { transport.count("threads") == 2 }
        await waitForSleep(world)
        #expect(transport.count("threads") == 2)
    }

    @Test func everyAnswerIsNotedButACancelledRequestNever() async throws {
        let world = try await world(threads: .json(500, Self.errorBody))
        defer { world.model.stop() }
        let id = world.instance.id
        await waitUntil("a server error counts as failed") { world.harness.sessions.health(id) == .notAnswering }
        world.harness.transport.set("threads", .reply(429, Self.errorBody, ["Retry-After": "30"]))
        world.model.refreshNow(ignoringPause: true)
        await waitUntil("a 429 is an answer") { world.harness.sessions.health(id) == .ready }

        // A request that is cancelled while it waits says nothing about the installation.
        let gate = Gate()
        world.harness.transport.queue("threads", [.gated(gate, 500, Self.errorBody), .hang])
        let before = world.harness.transport.count("threads")
        world.model.refreshNow(ignoringPause: true)
        await waitUntil("the request waits") { gate.waitingCount == 1 }
        world.model.refreshNow(ignoringPause: true)
        gate.open()
        await waitUntil("the next request hangs") { world.harness.transport.count("threads") == before + 2 }
        #expect(world.harness.sessions.health(id) == .ready)
    }

    @Test func aPausedInstallationWaitsEvenWhenSomethingAsksAgain() async throws {
        let world = try await world(threads: .reply(429, Self.errorBody, ["Retry-After": "120"]))
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") == 1 }
        await waitForSleep(world)
        world.model.setMenuOpen(true)
        world.model.refreshNow()
        await waitForSleep(world, sleepers: 2)
        #expect(transport.count("threads") == 1)
        await world.clock.advance(by: .seconds(119))
        await expectSleeping(world, sleepers: 2)
        #expect(transport.count("threads") == 1)
        await world.clock.advance(by: .seconds(1))
        await waitUntil("asked after the pause") { transport.count("threads") == 2 }
    }

    @Test func tryNowIgnoresThePause() async throws {
        let world = try await world(threads: .reply(403, Self.errorBody, [:]))
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") == 1 }
        await waitForSleep(world)
        world.model.refreshNow(ignoringPause: true)
        await waitUntil("asked at once") { transport.count("threads") == 2 }
    }

    @Test func aServerErrorThatSaysWhenToComeBackIsLeftAlone() async throws {
        let world = try await world(threads: .reply(500, Self.errorBody, ["Retry-After": "90"]))
        defer { world.model.stop() }
        let transport = world.harness.transport
        await waitUntil("first request") { transport.count("threads") >= 1 }
        await waitForSleep(world)
        let asked = transport.count("threads")
        world.model.refreshNow()
        await expectSleeping(world)
        #expect(transport.count("threads") == asked)
        await world.clock.advance(by: .seconds(90))
        await waitUntil("asked after the pause") { transport.count("threads") > asked }
    }

    @Test func aRemovedInstallationLeavesNoRows() async throws {
        let world = try await world()
        defer { world.model.stop() }
        await waitUntil("a row") { world.model.tasks.working.count == 1 }
        try await world.harness.sessions.remove(world.instance.id)
        await waitUntil("no rows") { world.model.tasks.isQuiet }
    }

    @Test func aSignedOutInstallationShowsItsSignInStateAndAsksNothing() async throws {
        let world = try await world(me: .json(401, #"{"error":"unauthenticated","message":"","details":{}}"#))
        defer { world.model.stop() }
        await waitUntil("the sign-in line") { world.model.tasks.problems.first?.kind == .signedOut }
        world.model.refreshNow(ignoringPause: true)
        await waitUntil("the sign-in line stays") { world.model.tasks.problems.first?.kind == .signedOut }
        #expect(world.model.tasks.working.rows.isEmpty)
        #expect(world.harness.transport.count("threads") == 0)
    }
}

@MainActor
@Suite("MenuRetry")
struct MenuRetryTests {
    @Test func onlyAnInstallationThatIsDownCountsDown() {
        let now = Date(timeIntervalSince1970: 1_800_000_000)
        let next = now.addingTimeInterval(20)
        #expect(MenuTasksModel.retrySeconds(health: .ready, nextAttempt: next, now: now) == nil)
        #expect(MenuTasksModel.retrySeconds(health: .signedOut, nextAttempt: next, now: now) == nil)
        #expect(MenuTasksModel.retrySeconds(health: .offline, nextAttempt: next, now: now) == 20)
        #expect(MenuTasksModel.retrySeconds(health: .notAnswering, nextAttempt: now, now: now) == 1)
    }
}
