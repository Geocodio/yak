import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

/// Answers by host: `me` with the body that host was given, any other path with an empty answer.
private final class HostTransport: HTTPTransport, @unchecked Sendable {
    private let lock = NSLock()
    private var answers: [String: (status: Int, body: String)]
    private var seen: [String] = []

    init(_ answers: [String: (status: Int, body: String)]) { self.answers = answers }

    func answer(host: String, status: Int, body: String) { lock.withLock { answers[host] = (status, body) } }
    var hosts: [String] { lock.withLock { seen } }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let url = try #require(request.url)
        let host = url.host() ?? ""
        let answer = lock.withLock {
            seen.append(host)
            return answers[host]
        }
        guard let answer else { throw URLError(.cannotConnectToHost) }
        let isMe = url.path.hasSuffix("/me")
        let response = try #require(
            HTTPURLResponse(
                url: url, statusCode: isMe ? answer.status : 204, httpVersion: nil, headerFields: nil))
        return (Data((isMe ? answer.body : "").utf8), response)
    }
}

private struct NoSockets: WebSocketConnector {
    func connect(to url: URL) async throws -> any WebSocketConnection { throw URLError(.cannotConnectToHost) }
}

private final class Memory: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

private let meBody = """
    {"user":{"id":1,"name":"Sam Lee","email":"person@example.test","initials":"SL","isAdmin":false},
     "device":{"id":"d1","name":"Mac","kind":"mac"},
     "instance":{"name":"Example","url":"https://one.example.test","version":"1"},
     "needsYouCount":0,"realtime":null,"terminal":{"wsUrl":"wss://one.example.test/ws"},
     "attachments":{"maxFiles":4,"maxFileBytes":100},"push":{"apns":false,"bundleId":null,"environment":null},
     "features":{}}
    """
private let revoked = #"{"error":"token_revoked","message":"m","details":{}}"#

@MainActor private struct Harness {
    let transport: HostTransport
    let instances: InstanceStore
    let tokens = InMemoryTokenStore()
    let sessions: QuickSessions
    let defaults = Memory()
    let environment: SessionEnvironment

    init(hosts: [String: (status: Int, body: String)]) {
        transport = HostTransport(hosts)
        let tokens = tokens
        instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        let folder = FileManager.default.temporaryDirectory.appending(path: "quick-core-\(UUID().uuidString)")
        environment = SessionEnvironment(
            http: transport, webSockets: NoSockets(), files: DiskFileStore(root: folder), clock: SystemClock(),
            makeID: UUID.init, appVersion: "1.0", systemDescription: "test", allowsInsecureRealtime: false)
        sessions = Self.make(instances: instances, tokens: tokens, defaults: defaults, environment: environment)
    }

    private static func make(
        instances: InstanceStore, tokens: InMemoryTokenStore, defaults: Memory, environment: SessionEnvironment
    ) -> QuickSessions {
        QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { AsyncStream { _ in } })
    }

    /// A new `QuickSessions` over the same stores, as after the app starts again.
    func restarted() -> QuickSessions {
        Self.make(instances: instances, tokens: tokens, defaults: defaults, environment: environment)
    }

    @discardableResult
    func pair(_ host: String, token: String = "secret") async throws -> Instance {
        try await instances.add(
            url: URL(string: "https://\(host)")!, name: host, userName: "Sam", token: token)
    }
}

@MainActor @Suite struct QuickSessionsTests {
    @Test func startsOneSessionPerInstallation() async throws {
        let harness = Harness(hosts: ["one.example.test": (200, meBody), "two.example.test": (200, meBody)])
        let first = try await harness.pair("one.example.test")
        let second = try await harness.pair("two.example.test")
        await harness.sessions.start()
        #expect(Set(harness.sessions.installations.map(\.id)) == [first.id, second.id])
        #expect(harness.sessions.session(first.id) != nil)
        #expect(harness.sessions.session(second.id) != nil)
        #expect(harness.sessions.session(first.id) !== harness.sessions.session(second.id))
        #expect(harness.sessions.health(first.id) == .ready)
        #expect(harness.sessions.health(second.id) == .ready)
        #expect(Set(harness.transport.hosts) == ["one.example.test", "two.example.test"])
    }

    @Test func oneYakDownDoesNotAffectAnother() async throws {
        let harness = Harness(hosts: ["one.example.test": (401, revoked), "two.example.test": (200, meBody)])
        let broken = try await harness.pair("one.example.test")
        let working = try await harness.pair("two.example.test")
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
        let harness = Harness(hosts: ["one.example.test": (200, meBody)])
        let one = try await harness.pair("one.example.test")
        await harness.sessions.start()
        await harness.sessions.networkChanged(isOnline: false)
        #expect(harness.sessions.health(one.id) == .offline)
        await harness.sessions.networkChanged(isOnline: true)
        #expect(harness.sessions.health(one.id) == .ready)
    }

    @Test func removingTheDefaultPicksTheNextInstallation() async throws {
        let harness = Harness(hosts: ["one.example.test": (200, meBody), "two.example.test": (200, meBody)])
        let first = try await harness.pair("one.example.test")
        let second = try await harness.pair("two.example.test")
        await harness.sessions.start()
        harness.sessions.setDefault(first.id)
        #expect(harness.sessions.defaultInstallation?.id == first.id)
        await harness.sessions.remove(first.id)
        #expect(harness.sessions.installations.map(\.id) == [second.id])
        #expect(harness.sessions.defaultInstallation?.id == second.id)
        #expect(harness.sessions.session(first.id) == nil)
        #expect(await harness.instances.all().map(\.id) == [second.id])
        await harness.sessions.remove(second.id)
        #expect(harness.sessions.defaultInstallation == nil)
    }

    @Test func theDefaultSurvivesARestart() async throws {
        let harness = Harness(hosts: ["one.example.test": (200, meBody), "two.example.test": (200, meBody)])
        try await harness.pair("one.example.test")
        let second = try await harness.pair("two.example.test")
        await harness.sessions.start()
        harness.sessions.setDefault(second.id)
        let again = harness.restarted()
        await again.start()
        #expect(again.defaultInstallation?.id == second.id)
    }

    @Test func addingAnAddressThatIsConnectedReplacesItsSignInAndKeepsItsIdentity() async throws {
        let harness = Harness(hosts: ["one.example.test": (401, revoked)])
        let original = try await harness.pair("one.example.test", token: "old")
        await harness.sessions.start()
        #expect(harness.sessions.health(original.id) == .signedOut)
        let oldSession = try #require(harness.sessions.session(original.id))
        await oldSession.saveComposerDraft(ComposerDraft(text: "kept text"), for: .newThread)
        harness.transport.answer(host: "one.example.test", status: 200, body: meBody)
        let renewed = try await harness.pair("one.example.test", token: "new")
        #expect(renewed.id == original.id)
        await harness.sessions.add(renewed)
        #expect(harness.sessions.installations.count == 1)
        #expect(harness.sessions.installations.first?.id == original.id)
        #expect(harness.sessions.health(original.id) == .ready)
        #expect(harness.sessions.session(original.id) !== oldSession)
        let draft = await harness.sessions.session(original.id)?.composerDraft(.newThread)
        #expect(draft?.text == "kept text")
    }

    @Test func theFirstInstallationAddedBecomesTheDefault() async throws {
        let harness = Harness(hosts: ["one.example.test": (200, meBody)])
        await harness.sessions.start()
        #expect(harness.sessions.defaultInstallation == nil)
        let one = try await harness.pair("one.example.test")
        await harness.sessions.add(one)
        #expect(harness.sessions.defaultInstallation?.id == one.id)
        #expect(harness.sessions.health(one.id) == .ready)
    }
}
