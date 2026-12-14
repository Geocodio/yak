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

    @Test func foldersOfNoKnownInstallationGoAtStart() async throws {
        let harness = Harness([oneHost: ok])
        let one = try await harness.signIn(oneHost, as: "u1", token: "one")
        let orphan = UUID()
        let files = harness.environment.files
        try files.write(Data("x".utf8), to: InstanceFolders.cache(orphan) + "/a.json", protection: .untilFirstUnlock)
        try files.write(Data("x".utf8), to: InstanceFolders.cache(one.id) + "/a.json", protection: .untilFirstUnlock)
        await harness.sessions.start()
        #expect(try files.list(InstanceFolders.folder(orphan)).isEmpty)
        #expect(try files.read(InstanceFolders.cache(one.id) + "/a.json") != nil)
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
