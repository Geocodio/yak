import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private func meBody(name: String = "Example") -> String {
    """
    {"user":{"id":1,"name":"Sam Lee","email":"person@example.test","initials":"SL","isAdmin":false},
     "device":{"id":"d1","name":"Mac","kind":"mac"},
     "instance":{"name":"\(name)","url":"https://one.example.test","version":"1"},
     "needsYouCount":0,"realtime":null,"terminal":{"wsUrl":"wss://one.example.test/ws"},
     "attachments":{"maxFiles":4,"maxFileBytes":100},"push":{"apns":false,"bundleId":null,"environment":null},
     "features":{}}
    """
}
private let revoked = #"{"error":"device_revoked","message":"m","details":{}}"#
private let ok = MeAnswer.answer(200, meBody())
private let tooOld = MeAnswer.answer(200, meBody(), ["X-Yak-Protocol": "0"])

private let oneHost = "one.example.test"
private let twoHost = "two.example.test"

@MainActor private final class Harness {
    let transport: HostTransport
    let instances: InstanceStore
    let tokens = RefusableTokens()
    let defaults = Memory()
    let clock = TickClock()
    let folder: URL
    let environment: SessionEnvironment
    let network = AsyncStream<Bool>.makeStream()
    let sessions: QuickSessions

    init(_ hosts: [String: MeAnswer]) {
        transport = HostTransport(hosts)
        instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        folder = FileManager.default.temporaryDirectory.appending(path: "quick-core-\(UUID().uuidString)")
        environment = SessionEnvironment(
            http: transport, webSockets: NoSockets(), files: DiskFileStore(root: folder), clock: SystemClock(),
            makeID: UUID.init, appVersion: "1.0", systemDescription: "test", allowsInsecureRealtime: false,
            keepsLocalDataWhenSignedOut: true)
        sessions = Self.make(instances, tokens, defaults, environment, clock, network.stream)
    }

    deinit { try? FileManager.default.removeItem(at: folder) }

    private static func make(
        _ instances: InstanceStore, _ tokens: RefusableTokens, _ defaults: Memory, _ environment: SessionEnvironment,
        _ clock: TickClock, _ updates: AsyncStream<Bool> = AsyncStream { _ in }
    ) -> QuickSessions {
        QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { updates }, clock: clock)
    }

    /// A new `QuickSessions` over the same stores, as after the app starts again.
    func restarted() -> QuickSessions { Self.make(instances, tokens, defaults, environment, clock) }

    /// Like `restarted`, with the stored list read again from the defaults.
    func relaunched() -> QuickSessions {
        let stored = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        return Self.make(stored, tokens, defaults, environment, clock)
    }

    func writeDraft(_ id: UUID) throws {
        try environment.files.write(Data("x".utf8), to: draftPath(id), protection: .untilFirstUnlock)
    }
    func hasDraft(_ id: UUID) throws -> Bool { try environment.files.read(draftPath(id)) != nil }
    private func draftPath(_ id: UUID) -> String { InstanceFolders.cache(id) + "/kept.json" }

    /// While locked, the content of the instance's folder cannot be removed.
    func lockFolder(_ id: UUID, _ isLocked: Bool) throws {
        try FileManager.default.setAttributes(
            [.posixPermissions: isLocked ? 0o500 : 0o700],
            ofItemAtPath: folder.appending(path: InstanceFolders.cache(id)).path)
    }

    /// A sign-in as `userID`, the way the Mac app signs in: through `Pairing`, which stores the entry.
    @discardableResult
    func signIn(_ host: String, as userID: String, token: String) async throws -> Instance {
        transport.setPair(host, userID: userID, token: token)
        let transport = transport
        let pairing = Pairing(
            makeClient: {
                APIClient(
                    baseURL: $0, token: nil, transport: transport, appVersion: "1.0", systemDescription: "test",
                    sleep: { _ in })
            }, instances: instances, sleep: { _ in }, platform: .mac)
        let link = try #require(
            PairingLink(url: URL(string: "yak://pair?url=https%3A%2F%2F\(host)&code=abc")!))
        let device = DeviceDescription(name: "Mac", model: "Mac", osVersion: "15", appVersion: "1")
        return try await pairing.pair(link: link, device: device)
    }

    @discardableResult
    func pair(_ host: String, token: String = "secret", name: String? = nil) async throws -> Instance {
        try await instances.add(url: URL(string: "https://\(host)")!, name: name ?? host, userName: "Sam", token: token)
    }
}

@MainActor @Suite struct QuickSessionsTests {
    @Test func startsOneSessionPerInstallation() async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        let first = try await harness.pair(oneHost)
        let second = try await harness.pair(twoHost)
        await harness.sessions.start()
        #expect(Set(harness.sessions.installations.map(\.id)) == [first.id, second.id])
        #expect(harness.sessions.session(first.id) != nil)
        #expect(harness.sessions.session(first.id) !== harness.sessions.session(second.id))
        #expect(harness.sessions.health(first.id) == .ready)
        #expect(harness.sessions.health(second.id) == .ready)
        #expect(Set(harness.transport.requests) == ["GET \(oneHost)/me", "GET \(twoHost)/me"])
    }

    @Test func oneYakDownDoesNotAffectAnother() async throws {
        let harness = Harness([oneHost: .answer(401, revoked), twoHost: ok])
        let broken = try await harness.pair(oneHost)
        let working = try await harness.pair(twoHost)
        await harness.sessions.start()
        #expect(harness.sessions.health(broken.id) == .signedOut)
        #expect(harness.sessions.health(working.id) == .ready)
        harness.sessions.noteRequest(working.id, failed: true)
        #expect(harness.sessions.health(working.id) == .notAnswering)
        #expect(harness.sessions.health(broken.id) == .signedOut)
        harness.sessions.noteRequest(working.id, failed: false)
        #expect(harness.sessions.health(working.id) == .ready)
    }

    @Test func noNetworkMakesEveryInstallationOffline() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        await harness.sessions.networkChanged(isOnline: false)
        #expect(harness.sessions.health(one.id) == .offline)
        await harness.sessions.networkChanged(isOnline: true)
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func aNameThatMeChangesShowsWithoutARestart() async throws {
        let harness = Harness([oneHost: .answer(200, meBody(name: "Renamed"))])
        try await harness.pair(oneHost)
        await harness.sessions.start()
        #expect(harness.sessions.installations.first?.name == "Renamed")
    }

    @Test func theDefaultSurvivesARestart() async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        try await harness.pair(oneHost)
        let second = try await harness.pair(twoHost)
        await harness.sessions.start()
        harness.sessions.setDefault(second.id)
        let again = harness.restarted()
        await again.start()
        #expect(again.defaultInstallation?.id == second.id)
    }

    @Test func theFirstInstallationAddedBecomesTheDefault() async throws {
        let harness = Harness([oneHost: ok])
        await harness.sessions.start()
        #expect(harness.sessions.defaultInstallation == nil)
        let one = try await harness.pair(oneHost)
        await harness.sessions.add(one)
        #expect(harness.sessions.defaultInstallation?.id == one.id)
        #expect(harness.sessions.health(one.id) == .ready)
    }

    // MARK: Sign-in replaced, revoked

    @Test func addingAnAddressThatIsConnectedReplacesItsSignInAndKeepsItsIdentity() async throws {
        let harness = Harness([oneHost: .answer(401, revoked)])
        let original = try await harness.pair(oneHost, token: "old")
        await harness.sessions.start()
        #expect(harness.sessions.health(original.id) == .signedOut)
        let oldSession = try #require(harness.sessions.session(original.id))
        await oldSession.saveComposerDraft(ComposerDraft(text: "kept text"), for: .newThread)
        harness.transport.setMe(oneHost, ok)
        let renewed = try await harness.pair(oneHost, token: "new")
        #expect(renewed.id == original.id)
        await harness.sessions.add(renewed)
        #expect(harness.sessions.installations.count == 1)
        #expect(harness.sessions.installations.first?.id == original.id)
        #expect(harness.sessions.health(original.id) == .ready)
        #expect(harness.sessions.session(original.id) !== oldSession)
        let draft = await harness.sessions.session(original.id)?.composerDraft(.newThread)
        #expect(draft?.text == "kept text")
    }

    @Test func aRevokeKeepsTheDraftAndTheWaitingTask() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(one.id))
        await session.saveComposerDraft(ComposerDraft(text: "half a thought"), for: .newThread)
        harness.transport.setOthers(oneHost, .fail)
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "waiting task"))
        harness.transport.setMe(oneHost, .answer(401, revoked))
        _ = try? await session.apiClient()?.send(.me())
        await waitUntil("signed out") { harness.sessions.health(one.id) == .signedOut }

        harness.transport.setMe(oneHost, ok)
        let renewed = try await harness.pair(oneHost, token: "new")
        await harness.sessions.add(renewed)
        let renewedSession = try #require(harness.sessions.session(one.id))
        #expect(await renewedSession.composerDraft(.newThread)?.text == "half a thought")
        await waitUntil("outbox loaded") { await renewedSession.outbox()?.items().map(\.text) == ["waiting task"] }
    }

    @Test func aLateRevokeForTheOldTokenKeepsTheNewSignIn() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost, token: "old")
        await harness.sessions.start()
        let oldSession = try #require(harness.sessions.session(one.id))
        await oldSession.saveComposerDraft(ComposerDraft(text: "kept text"), for: .newThread)
        let gate = Gate()
        harness.transport.setMe(oneHost, .gated(gate, 401, revoked))
        let late = Task { _ = try? await oldSession.apiClient()?.send(.me()) }
        await waitUntil("request held") { gate.waitingCount == 1 }

        let renewed = try await harness.pair(oneHost, token: "new")
        gate.open()
        await late.value
        #expect(try harness.tokens.token(for: one.id) == "new")
        harness.transport.setMe(oneHost, ok)
        await harness.sessions.add(renewed)
        #expect(try harness.tokens.token(for: one.id) == "new")
        #expect(harness.sessions.health(one.id) == .ready)
        #expect(await harness.sessions.session(one.id)?.composerDraft(.newThread)?.text == "kept text")
    }

    @Test func theStoredInstallationsAreKnownBeforeAnySessionAnswers() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        let gate = Gate()
        harness.transport.setMe(oneHost, .gated(gate, 200, meBody()))
        let sessions = harness.relaunched()
        await sessions.loadInstallations()
        #expect(sessions.installations.map(\.id) == [one.id])
        #expect(gate.waitingCount == 0)
        let starting = Task { await sessions.start() }
        await waitUntil("the silent Yak is asked") { gate.waitingCount == 1 }
        #expect(sessions.installations.map(\.id) == [one.id])
        gate.open()
        await starting.value
        #expect(sessions.health(one.id) == .ready)
    }

    @Test func waitingForAStartingSessionEndsWhenItAnswers() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        let gate = Gate()
        harness.transport.setMe(oneHost, .gated(gate, 200, meBody()))
        let sessions = harness.relaunched()
        let starting = Task { await sessions.start() }
        await waitUntil("the Yak is asked") { gate.waitingCount == 1 }
        #expect(sessions.health(one.id) == .starting)
        let waiting = Task {
            await sessions.waitUntilSettled(one.id, limit: .seconds(8))
            return sessions.health(one.id)
        }
        gate.open()
        #expect(await waiting.value == .ready)
        await starting.value
    }

    @Test func waitingForAStartingSessionEndsAtTheLimit() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        let gate = Gate()
        harness.transport.setMe(oneHost, .gated(gate, 200, meBody()))
        let sessions = harness.relaunched()
        let starting = Task { await sessions.start() }
        await waitUntil("the Yak is asked") { gate.waitingCount == 1 }
        let waiting = Task {
            await sessions.waitUntilSettled(one.id, limit: .seconds(8))
            return sessions.health(one.id)
        }
        await waitUntil("the recheck and the wait are sleeping") { harness.clock.sleeperCount >= 2 }
        harness.clock.tick()
        #expect(await waiting.value == .starting)
        gate.open()
        await starting.value
    }

    // MARK: People

    @Test func theSamePersonSigningInAgainKeepsTheDraftAndTheWaitingTask() async throws {
        let harness = Harness([oneHost: ok])
        let first = try await harness.signIn(oneHost, as: "u1", token: "one")
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(first.id))
        await session.saveComposerDraft(ComposerDraft(text: "half a thought"), for: .newThread)
        harness.transport.setOthers(oneHost, .fail)
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "waiting task"))
        let again = try await harness.signIn(oneHost, as: "u1", token: "two")
        #expect(again.id == first.id)
        await harness.sessions.add(again)
        let renewed = try #require(harness.sessions.session(first.id))
        #expect(await renewed.composerDraft(.newThread)?.text == "half a thought")
        await waitUntil("outbox loaded") { await renewed.outbox()?.items().map(\.text) == ["waiting task"] }
    }

    @Test func aLateAnswerOfAnOlderSignInIsIgnored() async throws {
        let harness = Harness([oneHost: ok])
        let older = try await harness.signIn(oneHost, as: "u1", token: "one")
        let newer = try await harness.signIn(oneHost, as: "u2", token: "two")
        #expect(older.id != newer.id)
        await harness.sessions.add(newer)
        await harness.sessions.add(older)
        #expect(harness.sessions.installations.map(\.id) == [newer.id])
        #expect(harness.sessions.session(older.id) == nil)
        #expect(harness.sessions.session(newer.id) != nil)
    }

    @Test func anotherPersonAtTheSameAddressEndsTheBackgroundUploadsOfTheReplacedId() async throws {
        let harness = Harness([oneHost: ok])
        let first = try await harness.signIn(oneHost, as: "u1", token: "one")
        await harness.sessions.start()
        var endedIDs: [UUID] = []
        harness.sessions.removed = { endedIDs.append($0) }
        let second = try await harness.signIn(oneHost, as: "u2", token: "two")
        await harness.sessions.add(second)
        #expect(endedIDs == [first.id])
        let samePerson = try await harness.signIn(oneHost, as: "u2", token: "three")
        await harness.sessions.add(samePerson)
        #expect(endedIDs == [first.id])
    }

    @Test func anotherPersonGetsNeitherAndNothingIsSentWithTheNewToken() async throws {
        let harness = Harness([oneHost: ok])
        let first = try await harness.signIn(oneHost, as: "u1", token: "one")
        await harness.sessions.start()
        harness.sessions.setDefault(first.id)
        let session = try #require(harness.sessions.session(first.id))
        await session.saveComposerDraft(ComposerDraft(text: "first person's text"), for: .newThread)
        harness.transport.setOthers(oneHost, .fail)
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "first person's task"))
        harness.transport.setOthers(oneHost, .ok)

        let second = try await harness.signIn(oneHost, as: "u2", token: "two")
        #expect(second.id != first.id)
        harness.transport.setMe(oneHost, .hang)
        let adding = Task { await harness.sessions.add(second) }
        await waitUntil("the new session asks me") { harness.sessions.session(second.id) != nil }
        let requestsBefore = harness.transport.requests.filter {
            $0.hasPrefix("POST") && $0.contains("/device") == false
        }
        await harness.sessions.wake()
        await harness.sessions.networkChanged(isOnline: true)
        #expect(
            harness.transport.requests.filter { $0.hasPrefix("POST") && $0.contains("/device") == false }
                == requestsBefore)
        adding.cancel()
        await adding.value

        #expect(harness.sessions.installations.map(\.id) == [second.id])
        #expect(harness.sessions.defaultInstallation?.id == second.id)
        #expect(harness.sessions.session(first.id) == nil)
        #expect(try harness.environment.files.list(InstanceFolders.folder(first.id)).isEmpty)
        #expect(try harness.tokens.token(for: first.id) == nil)
        let fresh = try #require(harness.sessions.session(second.id))
        #expect(await fresh.composerDraft(.newThread) == nil)
        #expect(await fresh.outbox()?.items().isEmpty == true)
    }

    @Test func anOfflineStartWithAKnownPersonShowsTheDraftAtOnceAndAcceptsATask() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.signIn(oneHost, as: "u1", token: "one")
        await harness.sessions.start()
        await harness.sessions.session(one.id)?.saveComposerDraft(ComposerDraft(text: "typed"), for: .newThread)
        harness.transport.setMe(oneHost, .fail(.notConnectedToInternet))
        harness.transport.setOthers(oneHost, .fail)
        let offline = harness.restarted()
        await offline.start()
        let session = try #require(offline.session(one.id))
        #expect(await session.composerDraft(.newThread)?.text == "typed")
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "typed offline"))
        await waitUntil("accepted") { await session.outbox()?.items().map(\.text) == ["typed offline"] }
    }

    @Test func aFolderOfAnUnknownInstanceStays() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.signIn(oneHost, as: "u1", token: "one")
        let unknown = UUID()
        try harness.writeDraft(unknown)
        await harness.sessions.start()
        let second = try await harness.signIn(oneHost, as: "u2", token: "two")
        await harness.sessions.add(second)
        #expect(second.id != one.id)
        #expect(try harness.hasDraft(unknown))
    }

    /// Nothing is erased while the list is missing or does not decode: neither the folder of an instance that list
    /// held nor one that waits to be erased.
    @Test(arguments: [nil, Data("not a list".utf8)] as [Data?])
    func anUnreadableListErasesNothing(stored: Data?) async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        let replaced = try await harness.signIn(oneHost, as: "u1", token: "one")
        let current = try await harness.signIn(oneHost, as: "u2", token: "two")
        let other = try await harness.signIn(twoHost, as: "u1", token: "three")
        for id in [replaced.id, current.id, other.id] { try harness.writeDraft(id) }
        harness.defaults.set(stored, forKey: "instances.v1")
        let relaunched = harness.relaunched()
        await relaunched.start()
        #expect(relaunched.installations.isEmpty)
        for id in [replaced.id, current.id, other.id] { #expect(try harness.hasDraft(id)) }
    }

    @Test func stoppingBeforeTheEraseErasesAtTheNextStartAndMovesTheDefault() async throws {
        let harness = Harness([
            oneHost: .answer(200, meBody(name: "Zulu")), twoHost: .answer(200, meBody(name: "Alpha")),
        ])
        let first = try await harness.signIn(oneHost, as: "u1", token: "one")
        let other = try await harness.signIn(twoHost, as: "u1", token: "three")
        await harness.sessions.start()
        harness.sessions.setDefault(first.id)
        try harness.writeDraft(first.id)
        try harness.writeDraft(other.id)

        let second = try await harness.signIn(oneHost, as: "u2", token: "two")
        #expect(try harness.hasDraft(first.id))
        let relaunched = harness.relaunched()
        await relaunched.start()
        #expect(try harness.environment.files.list(InstanceFolders.folder(first.id)).isEmpty)
        #expect(try harness.hasDraft(other.id))
        #expect(relaunched.defaultInstallation?.id == second.id)
    }

    @Test func anEraseThatFailsIsTriedAgainAtTheNextStart() async throws {
        let harness = Harness([oneHost: ok])
        let first = try await harness.signIn(oneHost, as: "u1", token: "one")
        await harness.sessions.start()
        try harness.writeDraft(first.id)
        try harness.lockFolder(first.id, true)
        await harness.sessions.add(try await harness.signIn(oneHost, as: "u2", token: "two"))
        #expect(try harness.hasDraft(first.id))
        try harness.lockFolder(first.id, false)
        await harness.relaunched().start()
        #expect(try harness.environment.files.list(InstanceFolders.folder(first.id)).isEmpty)

        // The record went with the folder: a later folder of that id is not erased.
        try harness.writeDraft(first.id)
        await harness.relaunched().start()
        #expect(try harness.hasDraft(first.id))
    }

    // MARK: Independence

    @Test func wakeDoesNotWaitForAnInstallationThatDoesNotAnswer() async throws {
        let harness = Harness([oneHost: tooOld, twoHost: tooOld])
        let silent = try await harness.pair(oneHost, name: "a")
        let working = try await harness.pair(twoHost, name: "b")
        await harness.sessions.start()
        #expect(harness.sessions.health(silent.id) == .serverTooOld)
        harness.transport.setMe(oneHost, .hang)
        harness.transport.setMe(twoHost, ok)
        let waking = Task { await harness.sessions.wake() }
        await waitUntil("the other recovers") { harness.sessions.health(working.id) == .ready }
        #expect(harness.sessions.health(silent.id) == .starting)
        waking.cancel()
        await waking.value
    }

    @Test func aSilentHostDoesNotBlockTheNextNetworkChange() async throws {
        let harness = Harness([oneHost: tooOld, twoHost: ok])
        try await harness.pair(oneHost, name: "a")
        let healthy = try await harness.pair(twoHost, name: "b")
        await harness.sessions.start()
        harness.transport.setMe(oneHost, .hang)
        harness.network.continuation.yield(true)
        await waitUntil("the silent host is asked") {
            harness.transport.requests.filter { $0 == "GET \(oneHost)/me" }.count == 2
        }
        harness.network.continuation.yield(false)
        await waitUntil("the healthy host reads offline") { harness.sessions.health(healthy.id) == .offline }
    }

    @Test func aNetworkChangeDoesNotWaitForAnInstallationThatDoesNotAnswer() async throws {
        let harness = Harness([oneHost: tooOld, twoHost: tooOld])
        try await harness.pair(oneHost, name: "a")
        let working = try await harness.pair(twoHost, name: "b")
        await harness.sessions.start()
        harness.transport.setMe(oneHost, .hang)
        harness.transport.setMe(twoHost, ok)
        let changing = Task { await harness.sessions.networkChanged(isOnline: true) }
        await waitUntil("the other recovers") { harness.sessions.health(working.id) == .ready }
        changing.cancel()
        await changing.value
    }

    @Test func wakeWithAnUnreachableHostStillRecoversTheOther() async throws {
        let harness = Harness([oneHost: tooOld, twoHost: tooOld])
        try await harness.pair(oneHost, name: "a")
        let working = try await harness.pair(twoHost, name: "b")
        await harness.sessions.start()
        harness.transport.setMe(oneHost, .fail(.cannotConnectToHost))
        harness.transport.setMe(twoHost, ok)
        await harness.sessions.wake()
        #expect(harness.sessions.health(working.id) == .ready)
    }

    // MARK: Too old recovers

    @Test func aServerThatWasTooOldRecoversOnWake() async throws {
        let harness = Harness([oneHost: tooOld])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        #expect(harness.sessions.health(one.id) == .serverTooOld)
        harness.transport.setMe(oneHost, ok)
        await harness.sessions.wake()
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func aServerThatWasTooOldRecoversWhenTheNetworkReturns() async throws {
        let harness = Harness([oneHost: tooOld])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.transport.setMe(oneHost, ok)
        await harness.sessions.networkChanged(isOnline: true)
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func recheckAsksAgainAndStaysTooOldWhileTheAnswerIsTheSame() async throws {
        let harness = Harness([oneHost: tooOld])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        await harness.sessions.recheck(one.id)
        #expect(harness.sessions.health(one.id) == .serverTooOld)
        harness.transport.setMe(oneHost, ok)
        await harness.sessions.recheck(one.id)
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func tooOldInstallationsAreCheckedEveryThirtyMinutes() async throws {
        let harness = Harness([oneHost: tooOld])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        await waitUntil("the loop sleeps") { harness.clock.sleeperCount == 1 }
        harness.transport.setMe(oneHost, ok)
        harness.clock.tick()
        await waitUntil("recovered") { harness.sessions.health(one.id) == .ready }
    }

    // MARK: Failure flags

    @Test func theNetworkReturningClearsEveryFailureFlag() async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        let first = try await harness.pair(oneHost)
        let second = try await harness.pair(twoHost)
        await harness.sessions.start()
        harness.sessions.noteRequest(first.id, failed: true)
        harness.sessions.noteRequest(second.id, failed: true)
        await harness.sessions.networkChanged(isOnline: false)
        await harness.sessions.networkChanged(isOnline: true)
        #expect(harness.sessions.health(first.id) == .ready)
        #expect(harness.sessions.health(second.id) == .ready)
    }

    @Test func addingAnInstallationClearsItsFailureFlag() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.sessions.noteRequest(one.id, failed: true)
        #expect(harness.sessions.health(one.id) == .notAnswering)
        await harness.sessions.add(try await harness.pair(oneHost, token: "new"))
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func wakeSendsTheWaitingTasksAtOnce() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(one.id))
        harness.transport.setOthers(oneHost, .fail)
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "waiting task"))
        await waitUntil("waiting") { await session.outbox()?.items().first?.state == .waiting }
        harness.transport.setOthers(oneHost, .hang)
        await harness.sessions.wake()
        await waitUntil("sent at once") { await session.outbox()?.items().first?.state == .sending }
    }

    // MARK: Removing

    @Test func removingTheDefaultPicksTheNextInstallation() async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        let first = try await harness.pair(oneHost)
        let second = try await harness.pair(twoHost)
        await harness.sessions.start()
        harness.sessions.setDefault(first.id)
        #expect(harness.sessions.defaultInstallation?.id == first.id)
        try await harness.sessions.remove(first.id)
        #expect(harness.sessions.installations.map(\.id) == [second.id])
        #expect(harness.sessions.defaultInstallation?.id == second.id)
        #expect(harness.sessions.session(first.id) == nil)
        #expect(await harness.instances.all().map(\.id) == [second.id])
        try await harness.sessions.remove(second.id)
        #expect(harness.sessions.defaultInstallation == nil)
    }

    @Test func removingWithoutASessionErasesTheFilesAndTellsTheServer() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        let leftover = InstanceFolders.outbox(one.id) + "/item.json"
        try harness.environment.files.write(Data("x".utf8), to: leftover, protection: .untilFirstUnlock)
        await harness.sessions.start()
        let fresh = harness.restarted()
        try await fresh.remove(one.id)
        #expect(try harness.environment.files.read(leftover) == nil)
        #expect(harness.transport.requests.contains("DELETE \(oneHost)"))
        #expect(await harness.instances.all().isEmpty)
        #expect(try harness.tokens.token(for: one.id) == nil)
    }

    @Test func aRemovalTheKeychainRefusesIsReportedAndTheRowComesBack() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.tokens.refuseRemoval(true)
        await #expect(throws: (any Error).self) { try await harness.sessions.remove(one.id) }
        #expect(harness.sessions.installations.map(\.id) == [one.id])
        #expect(harness.sessions.session(one.id) != nil)
        #expect(harness.sessions.health(one.id) == .ready)
        harness.tokens.refuseRemoval(false)
        try await harness.sessions.remove(one.id)
        #expect(harness.sessions.installations.isEmpty)
    }

    @Test func quittingDuringTheServerCallDoesNotUndoTheRemoval() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.transport.setOthers(oneHost, .hang)
        let removing = Task { try await harness.sessions.remove(one.id) }
        await waitUntil("the server call started") { harness.transport.requests.contains("DELETE \(oneHost)") }
        #expect(harness.sessions.installations.isEmpty)
        #expect(await harness.instances.all().isEmpty)
        #expect(try harness.tokens.token(for: one.id) == nil)
        removing.cancel()
        _ = try? await removing.value
    }
}

@MainActor private final class StillLoginItem: LoginItemControl {
    var state = LoginItemState.disabled
    func enable() throws { state = .enabled }
    func disable() throws { state = .disabled }
}

@MainActor @Suite struct SignOutTests {
    private func makeModel(_ harness: Harness) -> SettingsModel {
        let defaults = UserDefaults(suiteName: "sign-out-\(UUID().uuidString)")!
        return SettingsModel(
            sessions: harness.sessions, settings: QuickSettings(defaults: defaults), loginItem: StillLoginItem(),
            registerHotkey: { _ in nil })
    }

    private func queueWaitingTask(_ harness: Harness, _ installation: Instance) async throws {
        let session = try #require(harness.sessions.session(installation.id))
        harness.transport.setOthers(oneHost, .fail)
        _ = try await session.send(OutboxDraft(target: .thread("t1"), text: "waiting task"))
        await waitUntil("waiting") { await session.outbox()?.items().first?.state == .waiting }
    }

    @Test func signingOutWithNothingWaitingRemovesTheInstallationAtOnce() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(model.signOutQuestion == nil)
        #expect(harness.sessions.installations.isEmpty)
        #expect(harness.transport.requests.contains("DELETE \(oneHost)"))
        #expect(model.notice == nil)
    }

    @Test func signingOutWithWaitingTasksAsksFirstAndNamesHowManyAreLost() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        try await queueWaitingTask(harness, one)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(harness.sessions.installations.map(\.id) == [one.id])
        let question = try #require(model.signOutQuestion)
        #expect(question.waitingCount == 1)
        #expect(question.message == "1 task has not started yet. Signing out loses it.")
        model.cancelSignOut()
        #expect(model.signOutQuestion == nil)
        #expect(harness.sessions.installations.map(\.id) == [one.id])
    }

    @Test func aTypedTextIsNamedInTheQuestionWithOrWithoutWaitingTasks() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(one.id))
        await session.saveComposerDraft(ComposerDraft(text: "typed"), for: .newThread)
        let model = makeModel(harness)
        await model.signOut(one.id)
        let draftOnly = try #require(model.signOutQuestion)
        #expect(draftOnly.message == "Signing out removes the text you typed for Example.")
        #expect(harness.sessions.installations.map(\.id) == [one.id])
        model.cancelSignOut()
        try await queueWaitingTask(harness, one)
        await model.signOut(one.id)
        #expect(
            model.signOutQuestion?.message
                == "Signing out removes 1 waiting task and the text you typed for Example.")
        model.cancelSignOut()
        try await queueWaitingTask(harness, one)
        await model.signOut(one.id)
        #expect(
            model.signOutQuestion?.message
                == "Signing out removes 2 waiting tasks and the text you typed for Example.")
    }

    @Test func aTextSetAsideCountsAndABlankDraftDoesNot() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(one.id))
        await session.saveComposerDraft(ComposerDraft(text: "aside"), for: .setAside)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(model.signOutQuestion?.message == "Signing out removes the text you typed for Example.")
        model.cancelSignOut()
        await session.saveComposerDraft(nil, for: .setAside)
        await session.saveComposerDraft(ComposerDraft(text: "  \n"), for: .newThread)
        await model.signOut(one.id)
        #expect(model.signOutQuestion == nil)
        #expect(harness.sessions.installations.isEmpty)
    }

    @Test func confirmingTheQuestionSignsOut() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        try await queueWaitingTask(harness, one)
        let model = makeModel(harness)
        await model.signOut(one.id)
        let question = try #require(model.signOutQuestion)
        await model.confirmSignOut(question)
        #expect(model.signOutQuestion == nil)
        #expect(harness.sessions.installations.isEmpty)
    }

    @Test func theSignOutButtonStillWorksAfterTheAlertClosedItsQuestion() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        try await queueWaitingTask(harness, one)
        let model = makeModel(harness)
        await model.signOut(one.id)
        let question = try #require(model.signOutQuestion)
        model.cancelSignOut()
        await model.confirmSignOut(question)
        #expect(harness.sessions.installations.isEmpty)
    }

    @Test func tasksOnDiskAreCountedWhenThereIsNoOutbox() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        let refused = OutboxItem(
            id: UUID(), target: .thread("t1"), text: "refused task", model: nil, delivery: .afterTurn,
            attachments: [], state: .refused(OutboxRefusal(code: "x", message: "m")), createdAt: Date())
        try harness.environment.files.write(
            try JSONEncoder().encode([refused]), to: InstanceFolders.outbox(one.id) + "/items.json",
            protection: .untilFirstUnlock)
        await harness.sessions.loadInstallations()
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(model.signOutQuestion?.waitingCount == 1)
        #expect(harness.sessions.installations.map(\.id) == [one.id])
    }

    @Test func anUnreadableOutboxStillAsksFirst() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        try harness.environment.files.write(
            Data("not json".utf8), to: InstanceFolders.outbox(one.id) + "/items.json", protection: .untilFirstUnlock)
        await harness.sessions.loadInstallations()
        let model = makeModel(harness)
        await model.signOut(one.id)
        let question = try #require(model.signOutQuestion)
        #expect(question.waitingCount == nil)
        #expect(question.message == "Some tasks may not have started yet. Signing out loses them.")
    }

    @Test func noNoticeWhenTheServerRemovedTheMac() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.sessions.noteRequest(one.id, failed: true)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(model.notice == nil)
    }

    @Test func theNoticeComesFromTheServerNotFromEarlierHealth() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.transport.setOthers(oneHost, .fail)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(
            model.notice == "Removed from this Mac. You can also remove it in Yak under Settings, Devices.")
    }

    @Test func aSecondUnpairWaitsForTheRunningOneAndGivesItsResult() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let session = try #require(harness.sessions.session(one.id))
        let gate = Gate()
        harness.transport.setOthers(oneHost, .gated(gate))
        async let first = session.unpairLocalFirstReportingServer()
        await waitUntil("the server call is out") { gate.waitingCount == 1 }
        async let second = session.unpairLocalFirstReportingServer()
        gate.open()
        #expect(try await first)
        #expect(try await second)
    }

    @Test func theQuestionCountsEveryWaitingTask() {
        let question = SignOutQuestion(installation: UUID(), name: "Example", waitingCount: 3)
        #expect(question.message == "3 tasks have not started yet. Signing out loses them.")
    }

    @Test func signingOutOfflineRemovesTheMacHereAndPointsToYak() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        await harness.sessions.networkChanged(isOnline: false)
        harness.transport.setOthers(oneHost, .fail)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(harness.sessions.installations.isEmpty)
        #expect(
            model.notice
                == "Removed from this Mac. You can also remove it in Yak under Settings, Devices.")
    }

    @Test func aFailedRemovalKeepsTheRowAndSaysSo() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        harness.tokens.refuseRemoval(true)
        let model = makeModel(harness)
        await model.signOut(one.id)
        #expect(harness.sessions.installations.map(\.id) == [one.id])
        #expect(model.notice == "Could not sign out. Try again.")
    }
}

@MainActor @Suite struct QuickSessionsAnnouncementTests {
    /// What the main window sees: the rows and the default, as one comparable value.
    private func snapshot(_ sessions: QuickSessions) async -> [String] {
        await sessions.linkInstallations().map {
            "\($0.id) \($0.name) \($0.state.rawValue) \($0.previewHostSuffix ?? "-")"
        }
            + ["default \(sessions.defaultInstallationID?.uuidString ?? "-")"]
    }

    @Test func theNetworkGoingOffAndBackIsAnnouncedAndChangesTheSnapshot() async throws {
        let harness = Harness([oneHost: ok])
        try await harness.pair(oneHost)
        await harness.sessions.start()
        let before = await snapshot(harness.sessions)
        var changes = harness.sessions.sessionChanges().makeAsyncIterator()
        await harness.sessions.networkChanged(isOnline: false)
        #expect(await changes.next() != nil)
        let offline = await snapshot(harness.sessions)
        #expect(offline != before)
        await harness.sessions.networkChanged(isOnline: true)
        #expect(await changes.next() != nil)
        #expect(await snapshot(harness.sessions) == before)
    }

    @Test func aFailingThenSucceedingRequestIsAnnouncedAndChangesTheSnapshot() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let before = await snapshot(harness.sessions)
        var changes = harness.sessions.sessionChanges().makeAsyncIterator()
        harness.sessions.noteRequest(one.id, failed: true)
        #expect(await changes.next() != nil)
        #expect(await snapshot(harness.sessions) != before)
        harness.sessions.noteRequest(one.id, failed: false)
        #expect(await changes.next() != nil)
        #expect(await snapshot(harness.sessions) == before)
    }

    @Test func aDefaultChangeIsAnnouncedAndChangesTheSnapshot() async throws {
        let harness = Harness([oneHost: ok, twoHost: ok])
        try await harness.pair(oneHost)
        try await harness.pair(twoHost)
        await harness.sessions.start()
        let current = try #require(harness.sessions.defaultInstallationID)
        let other = try #require(harness.sessions.installations.first { $0.id != current })
        let before = await snapshot(harness.sessions)
        var changes = harness.sessions.sessionChanges().makeAsyncIterator()
        harness.sessions.setDefault(other.id)
        #expect(await changes.next() != nil)
        #expect(await snapshot(harness.sessions) != before)
    }

    @Test func aRenameIsAnnouncedAndChangesTheSnapshot() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.pair(oneHost)
        await harness.sessions.start()
        let before = await snapshot(harness.sessions)
        var changes = harness.sessions.sessionChanges().makeAsyncIterator()
        let renamed = try JSONDecoder().decode(Me.self, from: Data(meBody(name: "Renamed Elsewhere").utf8))
        try await harness.instances.update(one.id, from: renamed)
        await harness.sessions.wake()
        #expect(await changes.next() != nil)
        #expect(await snapshot(harness.sessions) != before)
    }
}
