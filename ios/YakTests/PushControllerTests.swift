import Foundation
import Testing
import YakKit

@testable import Yak

/// Answers `METHOD path` requests from a table and records them.
actor RecordingTransport: HTTPTransport {
    private var answers: [String: (status: Int, body: String)] = [:]
    private var hooks: [String: @Sendable (_ host: String) async -> Void] = [:]
    private(set) var recorded: [(route: String, host: String, body: String)] = []

    func on(_ route: String, status: Int = 204, body: String = "") { answers[route] = (status, body) }
    /// Runs `hook` after the request arrived and before its answer leaves.
    func beforeAnswer(to route: String, _ hook: @escaping @Sendable (_ host: String) async -> Void) {
        hooks[route] = hook
    }
    func bodies(of route: String) -> [String] { recorded.filter { $0.route == route }.map(\.body) }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let path = request.url?.path.replacingOccurrences(of: "/api/app/v1/", with: "") ?? ""
        let route = "\(request.httpMethod ?? "GET") \(path)"
        let body = request.httpBody.map { String(decoding: $0, as: UTF8.self) } ?? ""
        recorded.append((route, request.url?.host() ?? "", body))
        await hooks[route]?(request.url?.host() ?? "")
        let answer = answers[route] ?? (404, #"{"error":"not_found","message":"Not found."}"#)
        let response = HTTPURLResponse(
            url: request.url!, statusCode: answer.status, httpVersion: nil,
            headerFields: ["Content-Type": "application/json", "X-Yak-Protocol": "1"])!
        return (Data(answer.body.utf8), response)
    }
}

final class FakePermission: NotificationPermission, @unchecked Sendable {
    private let lock = NSLock()
    private var state: NotificationAuthorization
    private(set) var requests = 0
    private(set) var registrations = 0
    init(_ state: NotificationAuthorization) { self.state = state }
    func authorization() async -> NotificationAuthorization { lock.withLock { state } }
    func request() async {
        lock.withLock {
            requests += 1
            state = .authorized
        }
    }
    @MainActor func registerForRemoteNotifications() { lock.withLock { registrations += 1 } }
    @MainActor func unregisterForRemoteNotifications() { lock.withLock { registrations -= 1 } }
}

private final class FakeCenter: NotificationCenterClient, @unchecked Sendable {
    private let lock = NSLock()
    private var notifications: [DeliveredNotification] = []
    private var badgeValue = -1
    func deliver(_ identifier: String, _ payload: PushPayload?) {
        lock.withLock { notifications.append(DeliveredNotification(identifier: identifier, payload: payload)) }
    }
    func delivered() async -> [DeliveredNotification] { lock.withLock { notifications } }
    func remove(_ identifiers: [String]) {
        lock.withLock { notifications.removeAll { identifiers.contains($0.identifier) } }
    }
    func setBadge(_ count: Int) async { lock.withLock { badgeValue = count } }
    var badge: Int { lock.withLock { badgeValue } }
    var identifiers: [String] { lock.withLock { notifications.map(\.identifier) } }
}

private final class FakeActivityHost: ActivityHost, @unchecked Sendable {
    private let lock = NSLock()
    private var activities: [RunningActivity] = []
    func add(_ id: String, on instance: String, thread: String, startedAt: TimeInterval) {
        lock.withLock {
            activities.append(
                RunningActivity(
                    activityID: id, instance: URL(string: instance)!, threadID: thread,
                    startedAt: Date(timeIntervalSince1970: startedAt)))
        }
    }
    func running() async -> [RunningActivity] { lock.withLock { activities } }
    func end(_ activityID: String) async { lock.withLock { activities.removeAll { $0.activityID == activityID } } }
    func changes() -> AsyncStream<Void> { AsyncStream { $0.finish() } }
    func pushToStartTokens() -> AsyncStream<Data> { AsyncStream { $0.finish() } }
}

private final class MemoryDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

/// Two paired Yaks that can both push to this build: two threads wait on one and three on the other.
@MainActor
struct PushRig {
    let push: PushController
    let instances: InstanceStore
    let tokens = InMemoryTokenStore()
    let transport = RecordingTransport()
    let permission: FakePermission
    fileprivate let center = FakeCenter()
    fileprivate let activities = FakeActivityHost()
    let home: Instance
    let other: Instance

    init(_ authorization: NotificationAuthorization = .authorized) async throws {
        instances = InstanceStore(
            defaults: MemoryDefaults(), tokens: tokens, now: { Date() },
            build: PushBuild(bundleID: "com.example.yak", environment: .production))
        for (host, count) in [("yak", 2), ("other", 3)] {
            let json = Self.me.replacingOccurrences(of: "yak.example.com", with: "\(host).example.com")
            let me = try JSONDecoder().decode(Me.self, from: Data(json.utf8))
            let added = try await instances.add(
                url: URL(string: "https://\(host).example.com")!, name: host, userName: "Test person", token: host)
            try await instances.update(added.id, from: me)
            try await instances.setNeedsYouCount(added.id, count)
        }
        let paired = await instances.all()
        home = paired.first { $0.url.host() == "yak.example.com" }!
        other = paired.first { $0.url.host() == "other.example.com" }!
        permission = FakePermission(authorization)
        push = PushController(
            instances: instances,
            registrar: PushRegistrar(
                instances: instances, tokens: tokens,
                environment: SessionEnvironment(
                    http: transport, webSockets: URLSessionWebSocketConnector(), files: InMemoryFileStore(),
                    clock: SystemClock(), makeID: UUID.init, appVersion: "1", systemDescription: "Test",
                    allowsInsecureRealtime: false)),
            permission: permission, center: center, activities: activities)
    }

    static let me = """
        {"attachments":{"maxFileBytes":10485760,"maxFiles":8},
         "device":{"id":1,"kind":"phone","name":"Test phone","pairedAt":"2026-11-12T10:00:00+00:00"},
         "features":{"liveActivities":true,"widgets":true},
         "instance":{"name":"Example Yak","url":"https://yak.example.com","version":"2026.11.1"},
         "needsYouCount":0,
         "push":{"apns":true,"bundleId":"com.example.yak","environment":"production"},
         "realtime":{"host":"ws.example.test","key":"reverb-key","port":443,"scheme":"https"},
         "terminal":{"wsUrl":"wss://yak.example.com/terminal"},
         "user":{"email":"person@example.test","id":1,"initials":"TP","isAdmin":false,"name":"Test Person"}}
        """
}

private func payload(_ name: String) throws -> PushPayload {
    var folder = URL(fileURLWithPath: #filePath)
    while folder.lastPathComponent != "ios" { folder.deleteLastPathComponent() }
    let file = folder.appendingPathComponent("Packages/YakKit/Tests/YakKitTests/Scenarios/scenario-push-\(name).json")
    return try PushPayload(json: Data(contentsOf: file))
}

@MainActor
struct PushControllerTests {
    @Test func aPairingOffersNotificationsUntilIOSHasAsked() async throws {
        let rig = try await PushRig(.notDetermined)
        #expect(await rig.push.paired(rig.home))
        #expect(rig.permission.requests == 0)
        await rig.push.turnOn()
        #expect(rig.permission.requests == 1)
        #expect(rig.push.authorization == .authorized)
        #expect(rig.permission.registrations == 1)
        #expect(await rig.push.paired(rig.other) == false)
        #expect(rig.permission.requests == 1)
    }

    @Test func aStartNeverAsksForThePermission() async throws {
        let rig = try await PushRig(.notDetermined)
        await rig.push.start()
        #expect(rig.permission.requests == 0)
        #expect(rig.permission.registrations == 0)
    }

    @Test func thePhoneRegistersWithEveryYak() async throws {
        let rig = try await PushRig()
        await rig.transport.on("PUT push-tokens/alert")
        await rig.push.start()
        await rig.push.didRegister(deviceToken: Data([0xAB, 0xCD]))
        for _ in 0..<2_000 where await rig.transport.bodies(of: "PUT push-tokens/alert").count < 2 {
            await Task.yield()
        }
        let sent = await rig.transport.recorded.filter { $0.route == "PUT push-tokens/alert" }
        #expect(Set(sent.map(\.host)) == ["yak.example.com", "other.example.com"])
        #expect(sent.allSatisfy { $0.body.contains("abcd") })
    }

    @Test func theBadgeCountsAllYaksAndFollowsAPush() async throws {
        let rig = try await PushRig()
        await rig.push.yaksRefreshed()
        #expect(rig.center.badge == 5)
        try await rig.instances.setNeedsYouCount(rig.home.id, 0)
        await rig.push.yaksRefreshed()
        #expect(rig.center.badge == 3)
        _ = await rig.push.foreground(for: try payload("alert-question"))
        #expect(rig.center.badge == 5)
    }

    @Test func aPushAboutTheOpenThreadStaysSilent() async throws {
        let rig = try await PushRig()
        let question = try payload("alert-question")
        #expect(await rig.push.foreground(for: question)?.showsBanner == true)
        rig.push.visibleThread = { VisibleThread(instance: rig.home.url, id: "d0e515ef") }
        #expect(await rig.push.foreground(for: question)?.showsBanner == false)
        rig.push.visibleThread = { VisibleThread(instance: rig.other.url, id: "d0e515ef") }
        #expect(await rig.push.foreground(for: question)?.showsBanner == true)
    }

    @Test func aTapOpensTheThreadOnItsYak() async throws {
        let rig = try await PushRig()
        var opened: [PushDestination] = []
        rig.push.open = { opened.append($0) }
        await rig.push.didTap(try payload("alert-question"))
        guard case .thread(let yak, let id, _) = opened.first else {
            Issue.record("The tap opened \(opened)")
            return
        }
        #expect(yak.id == rig.home.id)
        #expect(id == "d0e515ef")
    }

    @Test func aSecondActivityOfAThreadEnds() async throws {
        let rig = try await PushRig()
        rig.activities.add("old", on: "https://yak.example.com", thread: "d0e515ef", startedAt: 1)
        rig.activities.add("new", on: "https://yak.example.com", thread: "d0e515ef", startedAt: 2)
        await rig.push.yaksRefreshed()
        #expect(await rig.activities.running().map(\.activityID) == ["old"])
    }

    @Test func aRemovedYakLeavesNothingBehind() async throws {
        let rig = try await PushRig()
        rig.center.deliver("home", try payload("alert-question"))
        rig.center.deliver("stranger", nil)
        rig.activities.add("home", on: "https://yak.example.com", thread: "d0e515ef", startedAt: 1)
        rig.activities.add("other", on: "https://other.example.com", thread: "d0e515ef", startedAt: 1)
        try await rig.instances.remove(rig.home.id)
        await rig.push.forget(rig.home)
        #expect(rig.center.identifiers == ["stranger"])
        #expect(await rig.activities.running().map(\.activityID) == ["other"])
        #expect(rig.center.badge == 3)
    }

    @Test func aYakThatIsNotPairedShowsNothingAndTheLastOneEndsPush() async throws {
        let rig = try await PushRig()
        await rig.push.registerIfAllowed()
        try await rig.instances.remove(rig.home.id)
        await rig.push.forget(rig.home)
        #expect(await rig.push.foreground(for: try payload("alert-question")) == nil)
        #expect(rig.permission.registrations == 1)
        try await rig.instances.remove(rig.other.id)
        await rig.push.forget(rig.other)
        #expect(rig.permission.registrations == 0)
    }
}

@MainActor
struct NotificationSettingsModelTests {
    private let saved = #"{"events":{"needs_you":true,"turn_finished":false,"pull_request":true}}"#

    @Test func aRefusedSaveKeepsTheOldChoiceAndSaysWhy() async throws {
        let rig = try await PushRig()
        await rig.transport.on("GET notifications", status: 200, body: saved)
        let model = NotificationSettingsModel(registrar: rig.push.registrar, yak: rig.home.id)
        await model.load()
        #expect(model.switches.load == .loaded)
        let before = model.switches.isOn(.turnFinished)
        await model.toggle(.turnFinished, to: !before)
        #expect(model.switches.isOn(.turnFinished) == before)
        #expect(model.switches.problem?.event == .turnFinished)
        #expect(model.refusals == 1)
    }

    @Test func aFailedLoadCanBeRetried() async throws {
        let rig = try await PushRig()
        await rig.transport.on("GET notifications", status: 503, body: "{}")
        let model = NotificationSettingsModel(registrar: rig.push.registrar, yak: rig.home.id)
        await model.load()
        guard case .failed = model.switches.load else {
            Issue.record("The load did not fail")
            return
        }
        await rig.transport.on("GET notifications", status: 200, body: saved)
        await model.load()
        #expect(model.switches.load == .loaded)
    }

    @Test func aTestNotificationSaysHowItWent() async throws {
        let rig = try await PushRig()
        let model = NotificationSettingsModel(registrar: rig.push.registrar, yak: rig.home.id, sleep: { _ in })
        await model.sendTest()
        guard case .failed = model.test else {
            Issue.record("The test did not fail")
            return
        }
        #expect(model.refusals == 1)
    }
}
