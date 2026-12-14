import Foundation
import Testing

@testable import YakKit

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

private let threadID = "d0e515ef"
private let meRoute = "GET me"
private let showRoute = "GET threads/\(threadID)"
private let messages = "POST threads/\(threadID)/messages"
private let revokedAnswer = FakeTransport.Result.json(
    401, #"{"error":"device_revoked","message":"This device was removed."}"#)

private final class MemoryDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

/// Writes a token slowly, so a test can act while a sign-in is being stored.
private final class SlowTokens: TokenStore, @unchecked Sendable {
    private let inner = InMemoryTokenStore()
    private let lock = NSLock()
    private var writing = false
    var isWriting: Bool { lock.withLock { writing } }
    func token(for instance: UUID) throws -> String? { try inner.token(for: instance) }
    func removeToken(for instance: UUID) throws { try inner.removeToken(for: instance) }
    func setToken(_ token: String, for instance: UUID) throws {
        lock.withLock { writing = true }
        Thread.sleep(forTimeInterval: 0.3)
        try inner.setToken(token, for: instance)
        lock.withLock { writing = false }
    }
}

private struct Rig {
    let session: InstanceSession
    let transport: ScriptedTransport
    let files: InMemoryFileStore
    let instances: InstanceStore
    let instance: Instance
    let tokens: InMemoryTokenStore
    let clock: ManualClock
}

private func meAnswer(userID: String) throws -> FakeTransport.Result {
    .json(
        200,
        String(
            decoding: try Scenarios.data("scenario-me", setting: ["user", "id"], toJSON: "\"\(userID)\""),
            as: UTF8.self))
}

private func makeRig(keepsLocalData: Bool) async throws -> Rig {
    let clock = ManualClock()
    let files = InMemoryFileStore()
    let tokens = InMemoryTokenStore()
    let instances = InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { clock.now() })
    let instance = try await instances.add(
        url: URL(string: "https://example.test")!, name: "Example", userName: "Person", token: "test-token")
    let transport = ScriptedTransport()
    await transport.on(meRoute, try meAnswer(userID: "first"))
    let privateAnswer = try FakeTransport.Result.scenario(200, "scenario-broadcasting-auth-private")
    await transport.on(prefix: "POST broadcasting/auth") { _ in privateAnswer }
    let ids = IDSequence()
    let environment = SessionEnvironment(
        http: transport, webSockets: FakeWebSocketServer(), files: files, clock: clock, makeID: { ids.next() },
        appVersion: "1.0.0", systemDescription: "Test", allowsInsecureRealtime: false,
        keepsLocalDataWhenSignedOut: keepsLocalData)
    let session = InstanceSession(
        instance: instance, instances: instances, tokens: tokens, environment: environment)
    return Rig(
        session: session, transport: transport, files: files, instances: instances, instance: instance,
        tokens: tokens, clock: clock)
}

/// Revokes the started session through a real 401 and waits until it asks to pair again.
private func revoke(_ rig: Rig) async throws {
    await rig.transport.on(showRoute, revokedAnswer)
    let statuses = StreamRecorder(await rig.session.statuses())
    _ = await rig.session.openThread(threadID)
    _ = try await statuses.next { $0 == .needsPairing }
}

private func saveListAndDraft(_ rig: Rig) async throws {
    let cache = Cache(instance: rig.instance.id, files: rig.files, clock: rig.clock)
    await cache.saveThreadList(try decoded(ThreadList.self, "scenario-thread-list"), filter: .mine)
    await rig.session.saveComposerDraft(ComposerDraft(text: "half a thought"), for: .newThread)
}

private func listPath(_ id: UUID) -> String { "\(InstanceFolders.cache(id))/lists/mine.json" }

@Suite struct SessionRevokeTests {
    // MARK: Phone defaults

    @Test func aRevokeAfterTheTokenWasRemovedStillWipesThePhone() async throws {
        let rig = try await makeRig(keepsLocalData: false)
        await rig.session.start()
        try await saveListAndDraft(rig)
        try await rig.instances.markRevoked(rig.instance.id)
        try await revoke(rig)
        #expect(try rig.files.list(InstanceFolders.cache(rig.instance.id)).isEmpty)
        #expect(await rig.session.composerDraft(.newThread) == nil)
        await rig.session.stop()
    }

    @Test func aRevokeWhenTheKeychainCannotBeReadStillEnds() async throws {
        let rig = try await makeRig(keepsLocalData: false)
        await rig.session.start()
        let statuses = StreamRecorder(await rig.session.statuses())
        await rig.session.handle(.unauthorized(code: "device_revoked"), token: "test-token")
        _ = try await statuses.next { $0 == .needsPairing }
        await rig.session.stop()
    }

    // MARK: A newer sign-in

    @Test func aRevokeForAnOldTokenKeepsTheNewSignIn() async throws {
        let rig = try await makeRig(keepsLocalData: false)
        await rig.session.start()
        try rig.tokens.setToken("new-token", for: rig.instance.id)
        await rig.session.handle(.unauthorized(code: "device_revoked"), token: "test-token")
        #expect(try rig.tokens.token(for: rig.instance.id) == "new-token")
        #expect(await rig.instances.state(of: rig.instance.id) == .ready)
        await rig.session.stop()
    }

    @Test func comparingAndDeletingTheTokenIsOneStep() async throws {
        let tokens = SlowTokens()
        let store = InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { Date() })
        let url = URL(string: "https://example.test")!
        let instance = try await store.add(url: url, name: "Example", userName: "Person", token: "old-token")
        let writing = Task { try await store.add(url: url, name: "Example", userName: "Person", token: "new-token") }
        while !tokens.isWriting { await Task.yield() }
        let deleted = try await store.markRevoked(instance.id, ifTokenIs: "old-token")
        _ = try await writing.value
        #expect(deleted == false)
        #expect(try tokens.token(for: instance.id) == "new-token")
        #expect(try await store.markRevoked(instance.id, ifTokenIs: "new-token"))
        #expect(try tokens.token(for: instance.id) == nil)
        #expect(try await store.markRevoked(instance.id, ifTokenIs: "anything"))
    }

    // MARK: What the Mac keeps

    @Test func aMacKeepsOnlyDraftsAndTheOutboxAfterARevoke() async throws {
        let rig = try await makeRig(keepsLocalData: true)
        await rig.session.start()
        try await saveListAndDraft(rig)
        try await revoke(rig)
        #expect(try rig.files.read(listPath(rig.instance.id)) == nil)
        #expect(await rig.session.composerDraft(.newThread)?.text == "half a thought")
        #expect(await rig.session.offlineCopies().entries().isEmpty)
        await rig.session.stop()
    }

    @Test func theSamePersonSigningInAgainKeepsTheDraftAndTheWaitingTask() async throws {
        let rig = try await makeRig(keepsLocalData: true)
        await rig.session.start()
        await rig.transport.hold(messages)
        let item = try await rig.session.send(OutboxDraft(target: .thread(threadID), text: "waiting task"))
        await rig.session.saveComposerDraft(ComposerDraft(text: "half a thought"), for: .newThread)
        try await revoke(rig)
        try rig.tokens.setToken("new-token", for: rig.instance.id)
        let statuses = StreamRecorder(await rig.session.statuses())
        await rig.session.start()
        _ = try await statuses.next { $0 == .active }
        #expect(await rig.session.composerDraft(.newThread)?.text == "half a thought")
        let outbox = try #require(await rig.session.outbox())
        #expect(await outbox.items().map(\.id) == [item.id])
        await rig.transport.release(messages)
        await rig.session.stop()
    }

    @Test func anotherPersonGetsNeitherAndNothingIsSent() async throws {
        let rig = try await makeRig(keepsLocalData: true)
        await rig.session.start()
        await rig.transport.hold(messages)
        _ = try await rig.session.send(OutboxDraft(target: .thread(threadID), text: "first person's task"))
        await rig.transport.waitForRequests(1, on: messages)
        await rig.session.saveComposerDraft(ComposerDraft(text: "first person's text"), for: .newThread)
        try await revoke(rig)
        await rig.transport.on(meRoute, try meAnswer(userID: "second"))
        try rig.tokens.setToken("new-token", for: rig.instance.id)
        let statuses = StreamRecorder(await rig.session.statuses())
        await rig.session.start()
        _ = try await statuses.next { $0 == .active }
        #expect(await rig.session.composerDraft(.newThread) == nil)
        #expect(await rig.session.outbox()?.items().isEmpty == true)
        #expect(await rig.transport.requests(on: messages).count == 1)
        await rig.session.stop()
    }

    @Test func whenThePersonIsNotKnownYetNothingIsSentAndNoDraftShows() async throws {
        let rig = try await makeRig(keepsLocalData: true)
        await rig.session.start()
        await rig.transport.hold(messages)
        _ = try await rig.session.send(OutboxDraft(target: .thread(threadID), text: "waiting task"))
        await rig.transport.waitForRequests(1, on: messages)
        await rig.session.saveComposerDraft(ComposerDraft(text: "half a thought"), for: .newThread)
        try await revoke(rig)
        await rig.transport.on(meRoute, .json(503, #"{"error":"unavailable","message":"Down."}"#))
        try rig.tokens.setToken("new-token", for: rig.instance.id)
        let statuses = StreamRecorder(await rig.session.statuses())
        await rig.session.start()
        _ = try await statuses.next { $0 == .active }
        #expect(await rig.session.composerDraft(.newThread) == nil)
        await #expect(throws: SendProblem.notActive) {
            _ = try await rig.session.send(OutboxDraft(target: .thread(threadID), text: "typed meanwhile"))
        }
        #expect(await rig.transport.requests(on: messages).count == 1)
        await rig.session.stop()
    }
}
