import Foundation
import Testing

@testable import YakKit

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

/// Answers by request path; each path replays its queue and repeats the last entry.
private actor RoutedTransport: HTTPTransport {
    private var routes: [String: [FakeTransport.Result]]
    private(set) var paths: [String] = []
    private(set) var authorizations: [String: String?] = [:]
    private(set) var bodies: [String: [Data]] = [:]

    init(_ routes: [String: [FakeTransport.Result]]) { self.routes = routes }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let path = request.url!.path.replacingOccurrences(of: "/api/app/v1/", with: "")
        paths.append(path)
        authorizations[path] = request.value(forHTTPHeaderField: "Authorization")
        if let body = request.httpBody { bodies[path, default: []].append(body) }
        guard var queue = routes[path], !queue.isEmpty else {
            return (Data(), HTTPURLResponse(url: request.url!, statusCode: 404, httpVersion: nil, headerFields: nil)!)
        }
        let next = queue.count > 1 ? queue.removeFirst() : queue[0]
        routes[path] = queue
        switch next {
        case .failure(let code): throw URLError(code)
        case .response(let status, let body, let headers):
            return (
                Data(body.utf8),
                HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: headers)!
            )
        }
    }
}

private final class Counter: @unchecked Sendable {
    private let lock = NSLock()
    private var count = 0
    func increment() { lock.withLock { count += 1 } }
    var value: Int { lock.withLock { count } }
}

private actor Gate {
    private(set) var isOpen = false
    func open() { isOpen = true }
}

private let address = URL(string: "https://yak.example.com")!
private let device = DeviceDescription(name: "Phone", model: "iPhone", osVersion: "27.0", appVersion: "1.0")
private let instanceOK = #"{"yak":true,"name":"Yak","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true}}"#
private let instanceWithMac =
    #"{"yak":true,"name":"Yak","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true},"macApp":true}"#
private let deviceCodeOK =
    #"{"device_code":"dc","user_code":"UC","verification_url":"https://yak.example.com/d","verification_url_complete":"https://yak.example.com/d?c=UC","expires_in":600,"interval":5}"#
private let pairOK =
    #"{"token":"yakdev_secret","device":{"id":"d1","name":"Phone","kind":"phone"},"user":{"id":1,"name":"Sam","email":"s@example.com"}}"#
private let meOK = """
    {"user":{"id":1,"name":"Sam Lee","email":"s@example.com","initials":"SL","isAdmin":false},
     "device":{"id":"d1","name":"Phone","kind":"phone"},
     "instance":{"name":"Acme Yak","url":"https://yak.example.com","version":"1"},
     "needsYouCount":2,"realtime":null,"terminal":{"wsUrl":"wss://yak.example.com/ws"},
     "attachments":{"maxFiles":4,"maxFileBytes":100},"push":{"apns":true,"bundleId":null,"environment":null},
     "features":{}}
    """
private func refusal(_ code: String, status: Int = 400) -> FakeTransport.Result {
    .json(status, #"{"error":"\#(code)","message":"m","details":{}}"#)
}

private struct Harness {
    let transport: RoutedTransport
    let store: InstanceStore
    let tokens = InMemoryTokenStore()
    let sleeps: SleepRecorder
    let clientSleeps: SleepRecorder
    let pairing: Pairing

    init(_ routes: [String: [FakeTransport.Result]], platform: AppPlatform = .phone) {
        transport = RoutedTransport(routes)
        store = InstanceStore(defaults: MemoryDefaults(), tokens: tokens, now: { Date() })
        let sleeps = SleepRecorder()
        self.sleeps = sleeps
        let transport = transport
        let clientSleeps = SleepRecorder()
        self.clientSleeps = clientSleeps
        pairing = Pairing(
            makeClient: {
                APIClient(
                    baseURL: $0, token: nil, transport: transport, appVersion: "1.0", systemDescription: "test",
                    sleep: { await clientSleeps.record($0) })
            },
            instances: store, sleep: { await sleeps.record($0) }, platform: platform)
    }
}

private final class MemoryDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

@Suite struct PairingTests {
    private let link = PairingLink(url: URL(string: "yak://pair?url=https%3A%2F%2Fyak.example.com&code=abc")!)!

    @Test func pairsWithACodeAndStoresTheInstance() async throws {
        let harness = Harness([
            "instance": [.json(200, instanceOK)], "device/pair": [.json(200, pairOK)], "me": [.json(200, meOK)],
        ])
        let instance = try await harness.pairing.pair(link: link, device: device)
        let stored = await harness.store.all()
        #expect(stored.count == 1)
        #expect(stored.first?.url == address)
        #expect(instance.name == "Acme Yak")
        #expect(instance.userName == "Sam Lee")
        #expect(await harness.store.state(of: instance.id) == .ready)
        let authorizations = await harness.transport.authorizations
        #expect(authorizations["me"] == "Bearer yakdev_secret")
        #expect(authorizations["device/pair"] == .some(nil))
        #expect(try harness.tokens.token(for: instance.id) == "yakdev_secret")
    }

    @Test(arguments: [FakeTransport.Result.json(500, "oops"), .failure(.notConnectedToInternet)])
    func aFailingMeKeepsThePairedInstance(me: FakeTransport.Result) async throws {
        let harness = Harness([
            "instance": [.json(200, instanceOK)], "device/pair": [.json(200, pairOK)], "me": [me],
        ])
        let instance = try await harness.pairing.pair(link: link, device: device)
        #expect(instance.name == "yak.example.com")
        #expect(await harness.store.all().count == 1)
        #expect(await harness.store.state(of: instance.id) == .ready)
        #expect(try harness.tokens.token(for: instance.id) == "yakdev_secret")
    }

    @Test func aWebSiteThatIsNotYakIsReported() async {
        let harness = Harness(["instance": [.json(200, "<html>Sign in to the Wi-Fi</html>")]])
        await #expect(throws: PairingProblem.notYak) { try await harness.pairing.check(address) }
        #expect(await harness.store.all().isEmpty)
    }

    @Test func redeemingSendsNoInstanceCheckFirst() async throws {
        let harness = Harness(["device/pair": [.json(200, pairOK)], "me": [.json(200, meOK)]])
        _ = try await harness.pairing.pair(link: link, device: device)
        #expect(await harness.transport.paths == ["device/pair", "me"])
    }

    @Test func theRequestIDGoesInTheBodyOfEveryAttempt() async throws {
        let harness = Harness([
            "device/pair": [.failure(.timedOut), .json(200, pairOK)], "me": [.json(200, meOK)],
        ])
        _ = try await harness.pairing.pair(link: link, device: device, requestID: "req-1")
        let bodies = await harness.transport.bodies["device/pair"] ?? []
        #expect(bodies.count == 2)
        for body in bodies {
            let json = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
            #expect(json["request_id"] == "req-1")
            #expect(json["code"] == "abc")
        }
        #expect(await harness.store.all().count == 1)
    }

    @Test func withoutARequestIDTheBodyHasNoRequestIDKey() async throws {
        let harness = Harness(["device/pair": [.json(200, pairOK)], "me": [.json(200, meOK)]])
        _ = try await harness.pairing.pair(link: link, device: device)
        let body = try #require(await harness.transport.bodies["device/pair"]?.first)
        let json = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
        #expect(json["request_id"] == nil)
    }

    @Test(arguments: [URLError.Code.timedOut, .networkConnectionLost])
    func aRedeemThatKeepsFailingMeansTheCodeMayBeUsed(code: URLError.Code) async {
        let harness = Harness(["device/pair": [.failure(code)]])
        await #expect(throws: PairingProblem.codeMayBeUsed) {
            try await harness.pairing.pair(link: link, device: device, requestID: "r")
        }
        #expect(await harness.transport.paths == ["device/pair", "device/pair"])
        #expect(await harness.store.all().isEmpty)
    }

    @Test func aRepeatRefusedAsInvalidMeansTheCodeMayBeUsed() async {
        let harness = Harness(["device/pair": [.failure(.timedOut), refusal("pairing_code_invalid")]])
        await #expect(throws: PairingProblem.codeMayBeUsed) {
            try await harness.pairing.pair(link: link, device: device)
        }
        #expect(await harness.transport.paths == ["device/pair", "device/pair"])
        #expect(await harness.store.all().isEmpty)
    }

    @Test func aRefusedRedeemIsNotRepeated() async {
        let harness = Harness(["device/pair": [refusal("pairing_code_invalid")]])
        await #expect(throws: PairingProblem.codeInvalid) { try await harness.pairing.pair(link: link, device: device) }
        #expect(await harness.transport.paths == ["device/pair"])
    }

    @Test func theSystemDescriptionHasNoPlatformPrefix() {
        #expect(device.systemDescription == "27.0; iPhone")
    }

    @Test func pollingSurvivesADroppedRequest() async throws {
        let harness = Harness([
            "device/token": [
                .failure(.networkConnectionLost), .failure(.timedOut), refusal("authorization_pending"),
                .json(200, pairOK),
            ],
            "me": [.json(200, meOK)],
        ])
        _ = try await harness.pairing.waitForApproval(flow())
        #expect(await harness.sleeps.delays == [.seconds(5), .seconds(5), .seconds(5), .seconds(5)])
    }

    @Test(arguments: [502, 503, 504])
    func pollingSurvivesAGatewayError(status: Int) async throws {
        let harness = Harness([
            "device/token": [
                .json(status, "<html>Bad Gateway</html>"),
                .json(status, #"{"error":"busy","message":"","details":{}}"#),
                refusal("authorization_pending"), .json(200, pairOK),
            ],
            "me": [.json(200, meOK)],
        ])
        _ = try await harness.pairing.waitForApproval(flow())
        #expect(await harness.store.all().count == 1)
    }

    @Test func aServerErrorOtherThanAGatewayErrorEndsTheWait() async {
        let harness = Harness(["device/token": [.json(500, "{}")]])
        await #expect(throws: PairingProblem.self) { try await harness.pairing.waitForApproval(flow()) }
    }

    @Test func theTokenCallbackFiresOnceWhenTheTokenAnswerArrives() async throws {
        let harness = Harness([
            "device/token": [refusal("authorization_pending"), .json(200, pairOK)], "me": [.json(200, meOK)],
        ])
        let count = Counter()
        _ = try await harness.pairing.waitForApproval(flow(), onTokenReceived: { count.increment() })
        #expect(count.value == 1)
    }

    @Test func theTokenCallbackDoesNotFireWithoutAToken() async {
        let harness = Harness(["device/token": [refusal("access_denied")]])
        let count = Counter()
        await #expect(throws: PairingProblem.denied) {
            try await harness.pairing.waitForApproval(flow(), onTokenReceived: { count.increment() })
        }
        #expect(count.value == 0)
    }

    @Test func aLostRedeemingPollIsRepeatedWithTheSameRequestID() async throws {
        let harness = Harness([
            "device/token": [.failure(.networkConnectionLost), .json(200, pairOK)], "me": [.json(200, meOK)],
        ])
        let pending = flow()
        _ = try await harness.pairing.waitForApproval(pending)
        let bodies = await harness.transport.bodies["device/token"] ?? []
        #expect(bodies.count == 2)
        for body in bodies {
            let json = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
            #expect(json["request_id"] == pending.requestID)
            #expect(json["device_code"] == "dc")
        }
        #expect(await harness.store.all().count == 1)
    }

    @Test func pollingThroughNetworkFailuresStillEndsAtTheCodeExpiry() async {
        let harness = Harness(["device/token": [.failure(.notConnectedToInternet)]])
        await #expect(throws: PairingProblem.codeExpired) {
            try await harness.pairing.waitForApproval(flow(interval: 5, expiresIn: 12))
        }
    }

    @Test(arguments: [0, -5, Int.max])
    func aBadIntervalFromTheServerNeitherTrapsNorHangs(interval: Int) async {
        let harness = Harness(["device/token": [refusal("authorization_pending")]])
        await #expect(throws: PairingProblem.codeExpired) {
            try await harness.pairing.waitForApproval(flow(interval: interval, expiresIn: 3))
        }
    }

    @Test func mapsEachPairingRefusal() async {
        let cases: [(String, [String: [FakeTransport.Result]], PairingProblem)] = [
            ("invalid", ["device/pair": [refusal("pairing_code_invalid")]], .codeInvalid),
            ("expired", ["device/pair": [refusal("pairing_code_expired")]], .codeExpired),
            (
                "app too old",
                [
                    "device/pair": [
                        .json(426, #"{"error":"protocol_too_old","message":"","details":{"min_protocol":2}}"#)
                    ]
                ],
                .appTooOld
            ),
            (
                "server too old", ["device/pair": [.json(200, pairOK, headers: ["X-Yak-Protocol": "0"])]], .serverTooOld
            ),
            ("offline", ["device/pair": [.failure(.notConnectedToInternet)]], .codeMayBeUsed),
            ("lost connection", ["device/pair": [.failure(.networkConnectionLost)]], .codeMayBeUsed),
            ("server error", ["device/pair": [.json(500, "{}")]], .codeMayBeUsed),
            ("proxy page", ["device/pair": [.json(502, "<html>Bad Gateway</html>")]], .codeMayBeUsed),
        ]
        for (name, routes, expected) in cases {
            let harness = Harness(["instance": [.json(200, instanceOK)]].merging(routes) { $1 })
            await #expect(throws: expected, "\(name)") { try await harness.pairing.pair(link: link, device: device) }
            #expect(await harness.store.all().isEmpty, "\(name)")
        }
    }

    @Test func checkRefusesAnInstanceOutsideTheProtocolRange() async {
        let newer = #"{"yak":true,"name":"Y","api":{"current":5,"min":3},"pairing":{"qr":true,"address":true}}"#
        let older = #"{"yak":true,"name":"Y","api":{"current":0,"min":0},"pairing":{"qr":true,"address":true}}"#
        let notYak = #"{"yak":false,"name":"Y","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true}}"#
        for (body, expected) in [(newer, PairingProblem.appTooOld), (older, .serverTooOld), (notYak, .notYak)] {
            let harness = Harness(["instance": [.json(200, body)]])
            await #expect(throws: expected) { try await harness.pairing.check(address) }
        }
    }

    @Test func deviceFlowPollsAtTheServersInterval() async throws {
        let harness = Harness([
            "instance": [.json(200, instanceOK)],
            "device/code": [
                .json(
                    200,
                    #"{"device_code":"dc","user_code":"UC","verification_url":"https://yak.example.com/d","verification_url_complete":"https://yak.example.com/d?c=UC","expires_in":600,"interval":5}"#
                )
            ],
            "device/token": [refusal("authorization_pending"), refusal("authorization_pending"), .json(200, pairOK)],
            "me": [.json(200, meOK)],
        ])
        let flow = try await harness.pairing.startDeviceFlow(address: address, device: device)
        let instance = try await harness.pairing.waitForApproval(flow)
        #expect(instance.name == "Acme Yak")
        #expect(await harness.sleeps.delays == [.seconds(5), .seconds(5), .seconds(5)])
    }

    private func flow(interval: Int = 5, expiresIn: Int = 600) -> PendingDeviceFlow {
        let info = try! JSONDecoder().decode(InstanceInfo.self, from: Data(instanceOK.utf8))
        let code = try! JSONDecoder().decode(
            DeviceCode.self,
            from: Data(
                #"{"device_code":"dc","user_code":"UC","verification_url":"u","verification_url_complete":"u","expires_in":\#(expiresIn),"interval":\#(interval)}"#
                    .utf8))
        return PendingDeviceFlow(instance: info, url: address, code: code)
    }

    @Test func slowDownLengthensTheInterval() async throws {
        let harness = Harness([
            "device/token": [refusal("slow_down"), refusal("authorization_pending"), .json(200, pairOK)],
            "me": [.json(200, meOK)],
        ])
        _ = try await harness.pairing.waitForApproval(flow())
        #expect(await harness.sleeps.delays == [.seconds(5), .seconds(10), .seconds(10)])
    }

    @Test func cancellingTheWaitThrowsCancelled() async {
        let transport = RoutedTransport(["device/token": [refusal("authorization_pending")]])
        let started = Gate()
        let store = InstanceStore(defaults: MemoryDefaults(), tokens: InMemoryTokenStore(), now: { Date() })
        let pairing = Pairing(
            makeClient: {
                APIClient(
                    baseURL: $0, token: nil, transport: transport, appVersion: "1.0", systemDescription: "t",
                    sleep: { _ in })
            },
            instances: store,
            sleep: { _ in
                await started.open()
                try await Task.sleep(for: .seconds(3600))
            })
        let pending = flow()
        let task = Task { () async -> PairingProblem? in
            do throws(PairingProblem) { _ = try await pairing.waitForApproval(pending) } catch { return error }
            return nil
        }
        while !(await started.isOpen) { await Task.yield() }
        task.cancel()
        #expect(await task.value == .cancelled)
        #expect(await store.all().isEmpty)
    }

    @Test func anExpiredDeviceCodeIsReported() async {
        let harness = Harness(["device/token": [refusal("expired_token")]])
        await #expect(throws: PairingProblem.codeExpired) { try await harness.pairing.waitForApproval(flow()) }
    }

    @Test func waitingStopsWhenTheCodeLifetimeHasPassed() async {
        let harness = Harness(["device/token": [refusal("authorization_pending")]])
        await #expect(throws: PairingProblem.codeExpired) {
            try await harness.pairing.waitForApproval(flow(interval: 5, expiresIn: 12))
        }
        #expect(await harness.sleeps.delays.count == 3)
    }

    @Test func deniedIsReported() async {
        let harness = Harness(["device/token": [refusal("access_denied")]])
        await #expect(throws: PairingProblem.denied) { try await harness.pairing.waitForApproval(flow()) }
    }

    @Test func macPairingNeedsMacSupport() async {
        let harness = Harness(["instance": [.json(200, instanceOK)]], platform: .mac)
        await #expect(throws: PairingProblem.serverTooOld) { try await harness.pairing.check(address) }
        let refused = Harness(
            ["instance": [.json(200, instanceOK.replacingOccurrences(of: "}}", with: #"},"macApp":false}"#))]],
            platform: .mac)
        await #expect(throws: PairingProblem.serverTooOld) { try await refused.pairing.check(address) }
    }

    @Test func macPairingAcceptsAServerWithMacSupportAndSendsTheMacKind() async throws {
        let harness = Harness(
            ["instance": [.json(200, instanceWithMac)], "device/code": [.json(200, deviceCodeOK)]], platform: .mac)
        _ = try await harness.pairing.startDeviceFlow(address: address, device: device)
        let body = try #require(await harness.transport.bodies["device/code"]?.first)
        let sent = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
        #expect(sent["kind"] == "mac")
    }

    @Test func phonePairingSendsNoMacKind() async throws {
        let harness = Harness(["instance": [.json(200, instanceOK)], "device/code": [.json(200, deviceCodeOK)]])
        _ = try await harness.pairing.startDeviceFlow(address: address, device: device)
        let body = try #require(await harness.transport.bodies["device/code"]?.first)
        let sent = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
        #expect(sent["kind"] == nil)
        #expect(sent["name"] == "Phone")
    }

    @Test func instanceAndMeReadTheMacFields() throws {
        let info = try JSONDecoder().decode(InstanceInfo.self, from: Data(instanceWithMac.utf8))
        #expect(info.macApp == true)
        let plain = try JSONDecoder().decode(InstanceInfo.self, from: Data(instanceOK.utf8))
        #expect(plain.macApp == nil)
        let withPreviews = meOK.replacingOccurrences(
            of: #""features":{}"#, with: #""features":{},"previews":{"hostSuffix":"preview.example.test"}"#)
        let me = try JSONDecoder().decode(Me.self, from: Data(withPreviews.utf8))
        #expect(me.previews?.hostSuffix == "preview.example.test")
        #expect(try JSONDecoder().decode(Me.self, from: Data(meOK.utf8)).previews == nil)
    }

    @Test func meReadsThePreviewHostSuffix() async throws {
        let withPreviews = meOK.replacingOccurrences(
            of: #""features":{}"#, with: #""features":{},"previews":{"hostSuffix":"preview.example.test"}"#)
        let me = try JSONDecoder().decode(Me.self, from: Data(withPreviews.utf8))
        #expect(me.previewHostSuffix == "preview.example.test")
        // The Yak keeps it over a restart, because its links need it before the server answers.
        let defaults = MemoryDefaults()
        let store = InstanceStore(defaults: defaults, tokens: InMemoryTokenStore(), now: { Date() })
        let url = try #require(URL(string: "https://yak.example.test"))
        let added = try await store.add(url: url, name: "Yak", userName: "Sam", token: "one")
        try await store.update(added.id, from: me)
        let reopened = InstanceStore(defaults: defaults, tokens: InMemoryTokenStore(), now: { Date() })
        #expect(await reopened.all().first?.previewHostSuffix == "preview.example.test")
    }

    @Test func meWithoutPreviewsHasNoSuffix() throws {
        #expect(try JSONDecoder().decode(Me.self, from: Data(meOK.utf8)).previewHostSuffix == nil)
    }

    @Test func macPairingAsAnotherPersonMakesANewInstance() async throws {
        let harness = Harness(
            ["device/pair": [.json(200, pairOK)], "me": [.json(200, meOK)]], platform: .mac)
        let first = try await harness.pairing.pair(link: link, device: device)
        let sameAgain = try await harness.pairing.pair(link: link, device: device)
        #expect(sameAgain.id == first.id)
        let other = Harness(
            [
                "device/pair": [.json(200, pairOK.replacingOccurrences(of: #""id":1,"#, with: #""id":2,"#))],
                "me": [.json(200, meOK)],
            ], platform: .mac)
        _ = try await other.store.add(
            url: address, name: "Yak", userName: "Sam", token: "old", userID: "1", separatesPeople: true)
        let before = await other.store.all()
        let second = try await other.pairing.pair(link: link, device: device)
        #expect(second.id != before.first?.id)
        #expect(await other.store.all().map(\.id) == [second.id])
    }
}
