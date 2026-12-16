import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

/// Opens once; every caller of `wait()` before or after the opening gets through.
final class Gate: @unchecked Sendable {
    private let lock = NSLock()
    private var isOpen = false
    private var continuations: [CheckedContinuation<Void, Never>] = []
    private(set) var waiting = 0
    private var passed = 0

    /// How many callers of `wait()` have been let through.
    var passedCount: Int { lock.withLock { passed } }

    func wait() async {
        defer { lock.withLock { passed += 1 } }
        await withCheckedContinuation { continuation in
            let ready = lock.withLock {
                if !isOpen {
                    continuations.append(continuation)
                    waiting += 1
                }
                return isOpen
            }
            if ready { continuation.resume() }
        }
    }

    var waitingCount: Int { lock.withLock { waiting } }

    func open() {
        let pending = lock.withLock {
            isOpen = true
            defer { continuations = [] }
            return continuations
        }
        for continuation in pending { continuation.resume() }
    }
}

/// What a host answers to `me`.
enum MeAnswer: Sendable {
    case answer(Int, String, [String: String] = [:])
    case fail(URLError.Code)
    /// Never answers until the request is cancelled.
    case hang
    case gated(Gate, Int, String)
}

/// What a host answers to every other request.
enum OtherAnswer: Sendable {
    case ok, fail, hang
    /// Answers 204 once the gate opens.
    case gated(Gate)
}

/// Answers by host, so each installation can be up, down, too old or silent on its own.
final class HostTransport: HTTPTransport, @unchecked Sendable {
    private let lock = NSLock()
    private var me: [String: MeAnswer]
    private var others: [String: OtherAnswer] = [:]
    private var seen: [String] = []
    private var pairing: [String: String] = [:]

    init(_ me: [String: MeAnswer]) { self.me = me }

    func setMe(_ host: String, _ answer: MeAnswer) { lock.withLock { me[host] = answer } }
    /// The answer of `device/pair` on a host: the person it signs in and the token it hands out.
    func setPair(_ host: String, userID: String, token: String) {
        let body =
            #"{"token":"\#(token)","device":{"id":"d1","name":"Mac","kind":"mac"},"user":{"id":"\#(userID)","name":"Sam","email":"person@example.test"}}"#
        lock.withLock { pairing[host] = body }
    }
    func setOthers(_ host: String, _ answer: OtherAnswer) { lock.withLock { others[host] = answer } }
    var requests: [String] { lock.withLock { seen } }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let url = try #require(request.url)
        let host = url.host() ?? ""
        let isMe = url.path.hasSuffix("/me")
        if url.path.hasSuffix("/device/pair"), let body = lock.withLock({ pairing[host] }) {
            lock.withLock { seen.append("POST \(host)/device/pair") }
            return try reply(url, 200, body, [:])
        }
        let (meAnswer, otherAnswer) = lock.withLock {
            seen.append("\(request.httpMethod ?? "GET") \(host)\(isMe ? "/me" : "")")
            return (me[host], others[host] ?? .ok)
        }
        if isMe {
            switch meAnswer {
            case nil: throw URLError(.cannotConnectToHost)
            case .fail(let code)?: throw URLError(code)
            case .hang?: try await Task.sleep(for: .seconds(3600))
            case .gated(let gate, let status, let body)?:
                await gate.wait()
                return try reply(url, status, body, [:])
            case .answer(let status, let body, let headers)?: return try reply(url, status, body, headers)
            }
        }
        switch otherAnswer {
        case .ok: return try reply(url, 204, "", [:])
        case .fail: throw URLError(.notConnectedToInternet)
        case .hang: try await Task.sleep(for: .seconds(3600))
        case .gated(let gate):
            await gate.wait()
            return try reply(url, 204, "", [:])
        }
        throw URLError(.timedOut)
    }

    private func reply(_ url: URL, _ status: Int, _ body: String, _ headers: [String: String]) throws
        -> (Data, HTTPURLResponse)
    {
        let response = try #require(
            HTTPURLResponse(url: url, statusCode: status, httpVersion: nil, headerFields: headers))
        return (Data(body.utf8), response)
    }
}

struct NoSockets: WebSocketConnector {
    func connect(to url: URL) async throws -> any WebSocketConnection { throw URLError(.cannotConnectToHost) }
}

final class Memory: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

/// Keychain stand-in whose removals can be refused.
final class RefusableTokens: TokenStore, @unchecked Sendable {
    private let inner = InMemoryTokenStore()
    private let lock = NSLock()
    private var refuses = false
    func refuseRemoval(_ value: Bool) { lock.withLock { refuses = value } }
    func token(for instance: UUID) throws -> String? { try inner.token(for: instance) }
    func setToken(_ token: String, for instance: UUID) throws { try inner.setToken(token, for: instance) }
    func removeToken(for instance: UUID) throws {
        if lock.withLock({ refuses }) { throw KeychainFailure.refused }
        try inner.removeToken(for: instance)
    }
    enum KeychainFailure: Error { case refused }
}

/// A clock that sleeps until the test calls `tick()`.
final class TickClock: YakClock, @unchecked Sendable {
    private let lock = NSLock()
    private var sleepers: [Int: CheckedContinuation<Void, any Error>] = [:]
    private var next = 0

    func now() -> Date { Date() }
    var sleeperCount: Int { lock.withLock { sleepers.count } }

    func sleep(for duration: Duration) async throws {
        // A model that polls for a state is not held up by a clock that only the test advances.
        if duration == TaskPanelModel.pollInterval {
            await Task.yield()
            return
        }
        let identifier = lock.withLock {
            next += 1
            return next
        }
        try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { continuation in
                // A task cancelled before it got here never registers: its cancel handler has already run.
                let isCancelled = lock.withLock {
                    if Task.isCancelled { return true }
                    sleepers[identifier] = continuation
                    return false
                }
                if isCancelled { continuation.resume(throwing: CancellationError()) }
            }
        } onCancel: {
            let continuation = lock.withLock { sleepers.removeValue(forKey: identifier) }
            continuation?.resume(throwing: CancellationError())
        }
    }

    func tick() {
        let pending = lock.withLock {
            defer { sleepers = [:] }
            return Array(sleepers.values)
        }
        for continuation in pending { continuation.resume() }
    }
}

/// Waits for a state, not for a time: gives up after many turns of the run loop.
@MainActor func waitUntil(_ comment: Comment = "state", _ condition: @MainActor () async -> Bool) async {
    for _ in 0..<2000 {
        if await condition() { return }
        try? await Task.sleep(for: .milliseconds(5))
    }
    Issue.record("never reached: \(comment)")
}
