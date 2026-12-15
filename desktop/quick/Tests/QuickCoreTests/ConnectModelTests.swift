import AppKit
import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private func instanceBody(_ name: String) -> String {
    #"{"yak":true,"name":"\#(name)","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true},"macApp":true}"#
}
private let notYakBody = #"{"yak":false,"name":"x","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true}}"#
private let oldServerBody =
    #"{"yak":true,"name":"x","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true},"macApp":false}"#
private let oldAppBody =
    #"{"yak":true,"name":"x","api":{"current":9,"min":9},"pairing":{"qr":true,"address":true},"macApp":true}"#
private func codeBody(expiresIn: Int = 600) -> String {
    #"{"device_code":"dc","user_code":"KTRM-4821","verification_url":"https://elsewhere.example.test/d","verification_url_complete":"https://elsewhere.example.test/d?c=1","expires_in":\#(expiresIn),"interval":1}"#
}
private func pairBody(userID: String) -> String {
    #"{"token":"secret-\#(userID)","device":{"id":"d1","name":"Mac","kind":"mac"},"user":{"id":"\#(userID)","name":"Sam","email":"person@example.test"}}"#
}
private let meBody = """
    {"user":{"id":1,"name":"Sam","email":"person@example.test","initials":"S","isAdmin":false},
     "device":{"id":"d1","name":"Mac","kind":"mac"},
     "instance":{"name":"Acme","url":"https://yak.example.com","version":"1"},
     "needsYouCount":0,"realtime":null,"terminal":{"wsUrl":"wss://yak.example.com/ws"},
     "attachments":{"maxFiles":4,"maxFileBytes":100},"push":{"apns":false,"bundleId":null,"environment":null},
     "features":{}}
    """

/// Answers by path under `/api/app/v1/`; a path with a queue replays it and repeats the last entry.
final class ConnectTransport: HTTPTransport, @unchecked Sendable {
    enum Reply: Sendable {
        case body(Int, String)
        case fail(URLError.Code)
        case gated(Gate, String)
    }
    private let lock = NSLock()
    private var routes: [String: [Reply]] = [:]
    private var seen: [URLRequest] = []

    func route(_ path: String, _ replies: Reply...) { lock.withLock { routes[path] = replies } }
    var requests: [URLRequest] { lock.withLock { seen } }
    func urls(_ path: String) -> [String] {
        requests.filter { $0.url?.path.hasSuffix("/api/app/v1/\(path)") == true }.compactMap { $0.url?.absoluteString }
    }
    func bodies(_ path: String) -> [String] {
        requests.filter { $0.url?.path.hasSuffix("/api/app/v1/\(path)") == true }
            .map { String(decoding: $0.httpBody ?? Data(), as: UTF8.self) }
    }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let url = try #require(request.url)
        let path = url.path.replacingOccurrences(of: "/api/app/v1/", with: "")
        let reply: Reply? = lock.withLock {
            seen.append(request)
            guard var queue = routes[path], !queue.isEmpty else { return nil }
            let next = queue.count > 1 ? queue.removeFirst() : queue[0]
            routes[path] = queue
            return next
        }
        switch reply {
        case nil: return try response(url, 404, "")
        case .fail(let code)?: throw URLError(code)
        case .body(let status, let body)?: return try response(url, status, body)
        case .gated(let gate, let body)?:
            await gate.wait()
            return try response(url, 200, body)
        }
    }

    private func response(_ url: URL, _ status: Int, _ body: String) throws -> (Data, HTTPURLResponse) {
        (
            Data(body.utf8),
            try #require(HTTPURLResponse(url: url, statusCode: status, httpVersion: nil, headerFields: nil))
        )
    }
}

private func refusal(_ code: String) -> ConnectTransport.Reply {
    .body(400, #"{"error":"\#(code)","message":"","details":{}}"#)
}

/// Records how long the model asked to wait, and lets the test end the wait.
private final class RecordingClock: YakClock, @unchecked Sendable {
    let inner = TickClock()
    private let lock = NSLock()
    private var asked: [Duration] = []
    var durations: [Duration] { lock.withLock { asked } }
    func now() -> Date { Date() }
    func sleep(for duration: Duration) async throws {
        lock.withLock { asked.append(duration) }
        try await inner.sleep(for: duration)
    }
}

@MainActor private final class Outcomes {
    var opened: [URL] = []
    var connected: [Instance] = []
    /// How many times the installation was added, which ends after the session has started.
    var added = 0
    /// When set, adding the installation waits until the gate opens.
    var holdsAdding: Gate?
}

@MainActor private final class Harness {
    let transport = ConnectTransport()
    let clock = RecordingClock()
    let instances: InstanceStore
    let tokens = RefusableTokens()
    let defaults = Memory()
    let sessions: QuickSessions
    private(set) var model: ConnectModel
    let outcomes = Outcomes()
    private let allowsLocalHTTP: Bool
    private let makeModel: @MainActor (Bool) -> ConnectModel
    private let folder = FileManager.default.temporaryDirectory.appending(path: "connect-\(UUID().uuidString)")

    /// `pollsInstantly` false makes Pairing wait for an approval that only a cancel ends.
    init(allowsLocalHTTP: Bool = false, pollsInstantly: Bool = true) {
        self.allowsLocalHTTP = allowsLocalHTTP
        let transport = transport
        let instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        self.instances = instances
        let environment = SessionEnvironment(
            http: transport, webSockets: NoSockets(), files: DiskFileStore(root: folder), clock: SystemClock(),
            makeID: UUID.init, appVersion: "1.0", systemDescription: "test", allowsInsecureRealtime: false,
            keepsLocalDataWhenSignedOut: true)
        let sessions = QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { AsyncStream { _ in } }, clock: clock.inner)
        self.sessions = sessions
        let clock = clock
        let outcomes = outcomes
        let pairing = Pairing(
            makeClient: {
                APIClient(
                    baseURL: $0, token: nil, transport: transport, appVersion: "1.0", systemDescription: "test",
                    sleep: { _ in })
            }, instances: instances,
            sleep: { _ in
                if pollsInstantly {
                    try await Task.sleep(for: .milliseconds(1))
                } else {
                    try await Task.sleep(for: .seconds(3600))
                }
            }, platform: .mac)
        makeModel = { allowsLocalHTTP in
            ConnectModel(
                pairing: pairing,
                device: { DeviceDescription.thisMac(name: "Sam's Mac", model: "Mac16,1", appVersion: "1.0") },
                clock: clock, allowsLocalHTTP: allowsLocalHTTP,
                openURL: { outcomes.opened.append($0) },
                connected: { instance in
                    outcomes.connected.append(instance)
                    await outcomes.holdsAdding?.wait()
                    await sessions.add(instance)
                    outcomes.added += 1
                })
        }
        model = makeModel(allowsLocalHTTP)
        transport.route("me", .body(200, meBody))
    }

    deinit { try? FileManager.default.removeItem(at: folder) }

    /// The person opens the window again: a fresh model over the same stores.
    func reopen() { model = makeModel(allowsLocalHTTP) }

    /// Types an address and lets the quiet time pass, then waits for the check to settle.
    func type(_ address: String) async {
        model.address = address
        await waitUntil("the model waits for the quiet time") { self.clock.inner.sleeperCount == 1 }
        clock.inner.tick()
        await waitUntil("the check settles") { self.model.state != .checking }
    }

    /// The model has finished the sign-in `times` times: the installation is added and the field is free again.
    func isConnected(times: Int) -> Bool {
        outcomes.added == times
    }

    func foundYak(_ name: String = "Acme") async {
        transport.route("instance", .body(200, instanceBody(name)))
        await type("yak.example.com")
    }
}

@MainActor @Suite struct ConnectModelTests {
    @Test func checksFourHundredMillisecondsAfterTheLastKey() async {
        let harness = Harness()
        harness.transport.route("instance", .body(200, instanceBody("Acme")))
        harness.model.address = "y"
        harness.model.address = "yak.example.com"
        #expect(harness.model.state == .checking)
        await waitUntil("only the last key waits") { harness.clock.inner.sleeperCount == 1 }
        #expect(harness.transport.requests.isEmpty)
        #expect(harness.clock.durations.last == .milliseconds(400))
        harness.clock.inner.tick()
        await waitUntil("found") { harness.model.state == .found(name: "Acme") }
        #expect(harness.transport.urls("instance") == ["https://yak.example.com/api/app/v1/instance"])
    }

    @Test func anEmptyAddressIsNotChecked() async {
        let harness = Harness()
        harness.model.address = "   "
        #expect(harness.model.state == .empty)
        #expect(harness.clock.inner.sleeperCount == 0)
        #expect(harness.transport.requests.isEmpty)
    }

    @Test func theAnswerForAnOlderAddressIsDropped() async {
        let harness = Harness()
        let gate = Gate()
        harness.transport.route("instance", .gated(gate, instanceBody("Old")), .body(200, instanceBody("New")))
        harness.model.address = "old.example.com"
        await waitUntil("first quiet time") { harness.clock.inner.sleeperCount == 1 }
        harness.clock.inner.tick()
        await waitUntil("first check is out") { gate.waitingCount == 1 }
        harness.model.address = "new.example.com"
        await waitUntil("second quiet time") { harness.clock.inner.sleeperCount == 1 }
        harness.clock.inner.tick()
        await waitUntil("second answer") { harness.model.state == .found(name: "New") }
        gate.open()
        await waitUntil("the late answer was let through") { gate.passedCount == 1 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.model.state == .found(name: "New"))
    }

    @Test(arguments: [
        (ConnectTransport.Reply.body(200, notYakBody), ConnectState.notYak),
        (.body(200, oldServerBody), .tooOld),
        (.body(200, oldAppBody), .appTooOld),
        (.fail(.cannotConnectToHost), .noAnswer),
        (.fail(.timedOut), .noAnswer),
    ])
    func eachProblemHasItsState(reply: ConnectTransport.Reply, state: ConnectState) async {
        let harness = Harness()
        harness.transport.route("instance", reply)
        await harness.type("yak.example.com")
        #expect(harness.model.state == state)
    }

    @Test func anAddressWithoutSchemeIsCheckedOverHTTPS() async {
        let harness = Harness()
        await harness.foundYak()
        #expect(harness.transport.urls("instance").first?.hasPrefix("https://yak.example.com/") == true)
    }

    @Test func plainHTTPIsRefusedAndNeverSent() async {
        let harness = Harness()
        harness.transport.route("instance", .body(200, instanceBody("Acme")))
        await harness.type("http://yak.example.com")
        #expect(harness.model.state == .insecureAddress)
        await harness.type("http://localhost:8000")
        #expect(harness.model.state == .insecureAddress)
        #expect(harness.transport.requests.isEmpty)
    }

    @Test func plainHTTPIsAllowedForLocalhostWhenTheBuildAllowsIt() async {
        let harness = Harness(allowsLocalHTTP: true)
        harness.transport.route("instance", .body(200, instanceBody("Local")))
        await harness.type("http://localhost:8000")
        #expect(harness.model.state == .found(name: "Local"))
        #expect(harness.transport.urls("instance") == ["http://localhost:8000/api/app/v1/instance"])
        await harness.type("http://yak.example.com")
        #expect(harness.model.state == .insecureAddress)
    }

    @Test func anAddressThatIsNoHostIsNotAYak() async {
        let harness = Harness()
        await harness.type("not a host")
        #expect(harness.model.state == .notYak)
        #expect(harness.transport.requests.isEmpty)
    }

    @Test func signingInOpensTheCheckedAddressWhateverHostTheAnswerNames() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        let expected = URL(string: "https://yak.example.com/device?code=KTRM-4821")
        #expect(harness.outcomes.opened == [expected].compactMap { $0 })
        harness.model.openBrowserAgain()
        #expect(harness.outcomes.opened.count == 2)
        #expect(harness.outcomes.opened.last == harness.outcomes.opened.first)
        harness.model.cancel()
    }

    @Test func theDeviceIsTheMacByNameAndModel() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        let body = harness.transport.bodies("device/code").first ?? ""
        #expect(body.contains(#""name":"Sam's Mac""#))
        #expect(body.contains(#""model":"Mac16,1""#))
        #expect(body.contains(#""kind":"mac""#))
        harness.model.cancel()
    }

    @Test func thisMacReadsTheHardwareModel() {
        let device = DeviceDescription.thisMac(appVersion: "2.0")
        var size = 0
        sysctlbyname("hw.model", nil, &size, nil, 0)
        var bytes = [CChar](repeating: 0, count: size)
        sysctlbyname("hw.model", &bytes, &size, nil, 0)
        #expect(device.model == String(decoding: bytes.prefix { $0 != 0 }.map { UInt8(bitPattern: $0) }, as: UTF8.self))
        #expect(!device.model.isEmpty)
        #expect(!device.name.isEmpty)
        #expect(device.appVersion == "2.0")
        #expect(device.osVersion.hasPrefix("macOS "))
    }

    @Test func approvalConnectsAndAddsTheInstallation() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"), .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("connected") {
            if case .connected = harness.model.state { return true }
            return false
        }
        await waitUntil("added") { harness.outcomes.added == 1 }
        #expect(harness.outcomes.connected.count == 1)
        #expect(harness.sessions.installations.map(\.url) == [URL(string: "https://yak.example.com")!])
    }

    @Test func signingInAgainAsTheSamePersonKeepsTheInstallation() async {
        let harness = Harness()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")))
        await harness.foundYak()
        harness.model.signIn()
        await waitUntil("first connected") { harness.isConnected(times: 1) }
        let first = harness.sessions.installations
        harness.reopen()
        await harness.foundYak()
        harness.model.signIn()
        await waitUntil("second connected") { harness.isConnected(times: 2) }
        #expect(harness.sessions.installations.count == 1)
        #expect(harness.sessions.installations.first?.id == first.first?.id)
    }

    @Test func anotherPersonAtTheSameAddressReplacesTheInstallation() async {
        let harness = Harness()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")), .body(200, pairBody(userID: "2")))
        await harness.foundYak()
        harness.model.signIn()
        await waitUntil("first connected") { harness.isConnected(times: 1) }
        harness.reopen()
        await harness.foundYak()
        harness.model.signIn()
        await waitUntil("second connected") { harness.isConnected(times: 2) }
        #expect(harness.sessions.installations.count == 1)
        #expect(harness.sessions.installations.first?.id != harness.outcomes.connected.first?.id)
    }

    @Test func cancellingEndsThePolling() async {
        let harness = Harness(pollsInstantly: false)
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        harness.model.cancel()
        #expect(harness.model.state == .found(name: "Acme"))
        await waitUntil("the poll is stopped") { harness.clock.inner.sleeperCount == 0 }
        harness.clock.inner.tick()
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.transport.urls("device/token").isEmpty)
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(harness.outcomes.connected.isEmpty)
    }

    @Test func theFieldIsLockedWhileTheBrowserWaits() async {
        let harness = Harness(pollsInstantly: false)
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.model.signIn()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        #expect(harness.model.isFieldLocked)
        harness.model.address = "other.example.com"
        #expect(harness.model.address == "yak.example.com")
        harness.model.cancel()
        #expect(!harness.model.isFieldLocked)
    }

    @Test(arguments: [
        (ConnectTransport.Reply.body(400, #"{"error":"access_denied","message":"","details":{}}"#), ConnectState.ended),
        (.body(400, #"{"error":"expired_token","message":"","details":{}}"#), .ended),
        (.body(500, #"{"error":"boom","message":"","details":{}}"#), .failed),
    ])
    func aSignInThatDoesNotFinishHasItsState(reply: ConnectTransport.Reply, state: ConnectState) async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", reply)
        harness.model.signIn()
        await waitUntil("ended") { harness.model.state == state }
    }

    @Test func theCodeRunningOutEndsTheWait() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody(expiresIn: 2)))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("ended") { harness.model.state == .ended }
    }

    @Test func retryAsksAgainAndStartAgainSignsInAgain() async {
        let harness = Harness()
        // A GET is tried four times before it gives up.
        harness.transport.route(
            "instance", .fail(.timedOut), .fail(.timedOut), .fail(.timedOut), .fail(.timedOut),
            .body(200, instanceBody("Acme")))
        await harness.type("yak.example.com")
        #expect(harness.model.state == .noAnswer)
        harness.model.retry()
        await waitUntil("found") { harness.model.state == .found(name: "Acme") }
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(400, #"{"error":"access_denied","message":"","details":{}}"#))
        harness.model.signIn()
        await waitUntil("ended") { harness.model.state == .ended }
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.retry()
        await waitUntil("waiting again") { harness.model.state == .waiting(code: "KTRM-4821") }
        harness.model.cancel()
    }

    @Test func theMainButtonDoesWhatTheStateOffers() async {
        let harness = Harness()
        harness.model.primaryAction()
        #expect(harness.model.state == .empty)
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.primaryAction()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        harness.model.primaryAction()
        #expect(harness.outcomes.opened.count == 2)
        harness.model.cancel()
    }

    @Test func anUnfinishedAddressShowsNoErrorBeforeTheQuietTime() async {
        let harness = Harness()
        harness.transport.route("instance", .body(200, instanceBody("Acme")))
        harness.model.address = "yak."
        #expect(harness.model.state == .checking)
        harness.model.address = "http://yak"
        #expect(harness.model.state == .checking)
        harness.model.address = "yak.example.com"
        await waitUntil("quiet time") { harness.clock.inner.sleeperCount == 1 }
        harness.clock.inner.tick()
        await waitUntil("found") { harness.model.state == .found(name: "Acme") }
    }

    /// The sign-in is approved while the person cancels; the installation is still added.
    private func approveDuringCancel(_ harness: Harness, gate: Gate) async {
        await harness.foundYak()
        // The code outlives the test: a second sign-in polls every millisecond and must not run out of code meanwhile.
        harness.transport.route("device/code", .body(200, codeBody(expiresIn: 1_000_000)))
        harness.transport.route("device/token", .gated(gate, pairBody(userID: "1")), refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("a poll is out") { gate.waitingCount == 1 }
        harness.model.cancel()
    }

    @Test func anApprovalThatWinsAgainstACancelAddsTheInstallationAndKeepsTheState() async {
        let harness = Harness()
        let gate = Gate()
        await approveDuringCancel(harness, gate: gate)
        gate.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(!harness.model.isSigningIn)
    }

    @Test func anApprovalThatWinsAgainstACancelDoesNotTouchAnotherAddress() async {
        let harness = Harness()
        let gate = Gate()
        await approveDuringCancel(harness, gate: gate)
        await harness.type("other.example.com")
        gate.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(harness.model.address == "other.example.com")
    }

    @Test func anApprovalThatWinsAgainstACancelDoesNotTouchASecondSignIn() async {
        let harness = Harness()
        let gate = Gate()
        await approveDuringCancel(harness, gate: gate)
        harness.model.signIn()
        await waitUntil("second wait") { harness.model.state == .waiting(code: "KTRM-4821") }
        gate.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.model.state == .waiting(code: "KTRM-4821"))
        #expect(harness.model.isSigningIn)
        harness.model.cancel()
    }

    @Test func theWindowSaysFinishingFromTheTokenOnAndConnectedWhenTheSignInIsStored() async {
        let harness = Harness()
        let gate = Gate()
        harness.transport.route("me", .gated(gate, meBody))
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"), .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("finishing") { harness.model.state == .finishing }
        #expect(harness.model.isFieldLocked)
        gate.open()
        await waitUntil("connected") {
            if case .connected = harness.model.state { return true }
            return false
        }
    }

    @Test func closingTheWindowWhileFinishingDoesNotLoseTheSignIn() async {
        let harness = Harness()
        let gate = Gate()
        harness.transport.route("me", .gated(gate, meBody))
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("finishing") { harness.model.state == .finishing }
        harness.model.cancel()
        #expect(harness.model.state == .finishing)
        gate.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
    }

    @Test func connectedDoesNotWaitForTheSessionToStart() async {
        let harness = Harness()
        let hold = Gate()
        harness.outcomes.holdsAdding = hold
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("connected") {
            if case .connected = harness.model.state { return true }
            return false
        }
        #expect(harness.sessions.installations.isEmpty)
        hold.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
    }

    @Test func troubleWithTheNetworkWhileWaitingDoesNotEndTheWait() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route(
            "device/token", .fail(.notConnectedToInternet), .body(502, "<html></html>"), .fail(.timedOut),
            refusal("authorization_pending"), .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("connected") {
            if case .connected = harness.model.state { return true }
            return false
        }
    }

    @Test func twoPressesStartOneSignIn() async {
        let harness = Harness()
        let gate = Gate()
        await harness.foundYak()
        harness.transport.route("device/code", .gated(gate, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        harness.model.signIn()
        harness.model.primaryAction()
        await waitUntil("the code is requested") { gate.waitingCount == 1 }
        gate.open()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        #expect(harness.transport.urls("device/code").count == 1)
        #expect(harness.outcomes.opened.count == 1)
        harness.model.cancel()
    }

    @Test func cancelWorksWhileTheCodeIsRequested() async {
        let harness = Harness()
        let gate = Gate()
        await harness.foundYak()
        harness.transport.route("device/code", .gated(gate, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("the code is requested") { gate.waitingCount == 1 }
        #expect(harness.model.state == .opening)
        harness.model.cancel()
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(!harness.model.isFieldLocked)
        gate.open()
        await waitUntil("the late answer was let through") { gate.passedCount == 1 }
        for _ in 0..<20 { await Task.yield() }
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(harness.outcomes.opened.isEmpty)
        #expect(harness.transport.urls("device/token").isEmpty)
    }

    @Test func theFieldStaysLockedOnceConnected() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("connected") {
            if case .connected = harness.model.state { return true }
            return false
        }
        #expect(harness.model.isFieldLocked)
        harness.model.address = "other.example.com"
        #expect(harness.model.address == "yak.example.com")
    }

    /// Sends a real Escape key to a real window, as the keyboard does, and says whether the window was asked to close.
    private func pressEscape(_ harness: Harness) -> Bool {
        _ = NSApplication.shared
        let window = ConnectWindow(
            contentRect: NSRect(x: 0, y: 0, width: 100, height: 100), styleMask: [.titled], backing: .buffered,
            defer: true)
        var closed = false
        window.onEscape = { harness.model.escape(closeWindow: { closed = true }) }
        let event = NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [], timestamp: 0, windowNumber: window.windowNumber,
            context: nil, characters: "\u{1b}", charactersIgnoringModifiers: "\u{1b}", isARepeat: false,
            keyCode: 53)
        window.sendEvent(try! #require(event))
        return closed
    }

    @Test func escapeInAFoundStateClosesTheWindow() async {
        let harness = Harness()
        await harness.foundYak()
        #expect(pressEscape(harness))
        #expect(harness.model.state == .found(name: "Acme"))
    }

    @Test func escapeWhileTheCodeIsRequestedCancelsTheAttempt() async {
        let harness = Harness()
        let gate = Gate()
        await harness.foundYak()
        harness.transport.route("device/code", .gated(gate, codeBody()))
        harness.model.signIn()
        await waitUntil("the code is requested") { gate.waitingCount == 1 }
        #expect(!pressEscape(harness))
        #expect(harness.model.state == .found(name: "Acme"))
        gate.open()
    }

    @Test func escapeWhileWaitingCancelsTheAttemptAndASecondOneClosesTheWindow() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", refusal("authorization_pending"))
        harness.model.signIn()
        await waitUntil("waiting") { harness.model.state == .waiting(code: "KTRM-4821") }
        #expect(!pressEscape(harness))
        #expect(harness.model.state == .found(name: "Acme"))
        #expect(pressEscape(harness))
    }

    @Test func escapeWhileFinishingClosesTheWindowAndKeepsTheSignIn() async {
        let harness = Harness()
        let gate = Gate()
        harness.transport.route("me", .gated(gate, meBody))
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(200, pairBody(userID: "1")))
        harness.model.signIn()
        await waitUntil("finishing") { harness.model.state == .finishing }
        #expect(pressEscape(harness))
        #expect(harness.model.state == .finishing)
        gate.open()
        await waitUntil("added") { harness.sessions.installations.count == 1 }
    }

    @Test func escapeWhenEndedClosesTheWindow() async {
        let harness = Harness()
        await harness.foundYak()
        harness.transport.route("device/code", .body(200, codeBody()))
        harness.transport.route("device/token", .body(400, #"{"error":"access_denied","message":"","details":{}}"#))
        harness.model.signIn()
        await waitUntil("ended") { harness.model.state == .ended }
        #expect(pressEscape(harness))
    }
}
