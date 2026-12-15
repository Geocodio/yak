import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@MainActor
private final class FakePoster: NotificationPosting {
    var state = NotificationPermission.notDetermined
    private(set) var posted: [NotificationContent] = []
    private(set) var requests = 0
    private(set) var openedSettings = 0
    func permission() async -> NotificationPermission { state }
    func requestPermission() async -> NotificationPermission {
        requests += 1
        state = .allowed
        return state
    }
    func post(_ content: NotificationContent) async { posted.append(content) }
    private(set) var removed: [UUID] = []
    func removeDelivered(installation: UUID) async { removed.append(installation) }
    func openSystemSettings() { openedSettings += 1 }
}

private func notification(
    kind: String = "thread", event: String = "turn_finished", id: String? = "abc12345",
    url: String = "/threads/abc12345#card-question", count: Int = 2
) -> DesktopNotification {
    let object: [String: Any?] = [
        "title": "Plain team thread", "body": "Turn done", "url": url, "tag": "tag-1", "event": event, "kind": kind,
        "id": id, "needsYouCount": count,
    ]
    let data = try! JSONSerialization.data(withJSONObject: object.compactMapValues { $0 })
    return try! JSONDecoder().decode(DesktopNotification.self, from: data)
}

@MainActor
@Suite("DesktopNotifier")
struct DesktopNotifierTests {
    private func instance() async throws -> (Instance, PanelHarness) {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        return (instance, harness)
    }

    @Test func aThreadNotificationMapsToTheContent() async throws {
        let (instance, _) = try await instance()
        let content = DesktopNotifier.content(for: notification(), installation: instance, connectedCount: 1)
        #expect(content.identifier == "\(instance.id.uuidString):tag-1")
        #expect(content.threadIdentifier == "\(instance.id.uuidString):abc12345")
        #expect(content.title == "Plain team thread" && content.body == "Turn done")
        #expect(content.playsSound == false)
        #expect(content.userInfo[NotificationContent.pathKey] == "/threads/abc12345#card-question")
        #expect(content.userInfo[NotificationContent.installationKey] == instance.id.uuidString)
    }

    @Test func anAccountNotificationOpensThePushedPathAndGroupsByKind() async throws {
        let (instance, _) = try await instance()
        let content = DesktopNotifier.content(
            for: notification(kind: "account", id: nil, url: "/settings/claude-accounts"), installation: instance,
            connectedCount: 1)
        #expect(content.userInfo[NotificationContent.pathKey] == "/settings/claude-accounts")
        #expect(content.threadIdentifier == "\(instance.id.uuidString):account")
    }

    @Test func onlyNeedsYouPlaysASoundAndAPathThatIsNotPlainOpensTheRoot() async throws {
        let (instance, _) = try await instance()
        #expect(
            DesktopNotifier.content(for: notification(event: "needs_you"), installation: instance, connectedCount: 1)
                .playsSound)
        let odd = DesktopNotifier.content(
            for: notification(url: "//evil.example"), installation: instance, connectedCount: 1)
        #expect(odd.userInfo[NotificationContent.pathKey] == "/")
    }

    @Test func theInstallationNamePrefixesTheTitleOnlyWithMoreThanOneConnected() async throws {
        let (instance, _) = try await instance()
        let one = DesktopNotifier.content(for: notification(), installation: instance, connectedCount: 1)
        let two = DesktopNotifier.content(for: notification(), installation: instance, connectedCount: 2)
        #expect(one.title == "Plain team thread")
        #expect(two.title == "\(instance.name): Plain team thread")
    }

    @Test func aMessageIsPostedTheCountIsPushedAndThePermissionIsAskedOnce() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        await harness.sessions.start()
        let poster = FakePoster()
        let (stream, feed) = AsyncStream<PersonChannelMessage>.makeStream()
        var counts: [Int] = []
        var refreshed = 0
        var live: [Bool] = []
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: poster, events: { _ in stream }, open: { _, _ in },
            setNeedsYouCount: { _, count in counts.append(count) }, refresh: { _ in refreshed += 1 },
            setChannelLive: { _, isLive in live.append(isLive) })
        notifications.start()
        feed.yield(.subscribed)
        await waitUntil("the permission is asked") { poster.requests == 1 }
        feed.yield(.notification(notification(count: 3)))
        feed.yield(.needsYouChanged)
        feed.yield(.subscribed)
        await waitUntil("the notification is posted") { poster.posted.count == 1 && refreshed == 4 }
        #expect(counts == [3] && poster.requests == 1 && live.first == true)
        feed.yield(.subscriptionFailed(nil))
        await waitUntil("the channel is not live") { live.last == false }
        #expect(poster.posted.first?.userInfo[NotificationContent.installationKey] == instance.id.uuidString)
        notifications.stop()
    }

    @Test func aClickOpensThePathInThatInstallationAndAGoneOneIsDropped() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        await harness.sessions.start()
        var opened: [(String, UUID)] = []
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: FakePoster(), events: { _ in AsyncStream { _ in } },
            open: { path, installation in opened.append((path, installation.id)) }, setNeedsYouCount: { _, _ in },
            refresh: { _ in }, setChannelLive: { _, _ in })
        let content = DesktopNotifier.content(for: notification(), installation: instance, connectedCount: 1)
        notifications.handleClick(userInfo: content.userInfo)
        #expect(opened.count == 1 && opened[0].0 == "/threads/abc12345#card-question" && opened[0].1 == instance.id)
        notifications.handleClick(userInfo: [
            NotificationContent.installationKey: UUID().uuidString, NotificationContent.pathKey: "/",
        ])
        #expect(opened.count == 1)
    }

    @Test func aMessageForARemovedInstallationIsDropped() async throws {
        let harness = PanelHarness()
        _ = try await harness.pair("one.example.test")
        await harness.sessions.start()
        let poster = FakePoster()
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: poster, events: { _ in AsyncStream { _ in } }, open: { _, _ in },
            setNeedsYouCount: { _, _ in }, refresh: { _ in }, setChannelLive: { _, _ in })
        await notifications.handle(.notification(notification()), from: UUID())
        #expect(poster.posted.isEmpty)
    }

    @Test func aControlCharacterInThePathOpensTheRoot() async throws {
        let (instance, _) = try await instance()
        for url in ["/threads/a\u{0}b", "/threads/a\u{85}b", "/threads/a\u{7f}"] {
            let content = DesktopNotifier.content(
                for: notification(url: url), installation: instance, connectedCount: 1)
            #expect(content.userInfo[NotificationContent.pathKey] == "/")
        }
    }

    @Test func aStoppedAndStartedSessionIsFollowedAgain() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        await harness.sessions.start()
        var calls = 0
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: FakePoster(),
            events: { session in
                calls += 1
                return await session.desktopEvents()
            }, open: { _, _ in }, setNeedsYouCount: { _, _ in }, refresh: { _ in }, setChannelLive: { _, _ in })
        notifications.start()
        await waitUntil("followed") { calls == 1 }
        await harness.sessions.session(instance.id)?.stop()
        await waitUntil("followed again") { calls == 2 }
        notifications.stop()
    }

    @Test func aClickBeforeTheInstallationsAreLoadedWaitsForThem() async throws {
        let harness = PanelHarness()
        let instance = try await harness.pair("one.example.test")
        var opened: [String] = []
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: FakePoster(), events: { _ in AsyncStream { _ in } },
            open: { path, _ in opened.append(path) }, setNeedsYouCount: { _, _ in }, refresh: { _ in },
            setChannelLive: { _, _ in })
        notifications.handleClick(userInfo: [
            NotificationContent.installationKey: instance.id.uuidString, NotificationContent.pathKey: "/threads/x",
        ])
        #expect(opened.isEmpty)
        await harness.sessions.loadInstallations()
        await waitUntil("the click opens") { opened == ["/threads/x"] }
        notifications.stop()
    }

    @Test func thePrefixCountsOnlyConnectedInstallationsAndARemovedOneClearsItsNotifications() async throws {
        let harness = PanelHarness()
        let first = try await harness.pair("one.example.test")
        _ = try await harness.pair("two.example.test")
        await harness.sessions.start()
        let poster = FakePoster()
        let (stream, feed) = AsyncStream<PersonChannelMessage>.makeStream()
        let notifications = DesktopNotifications(
            sessions: harness.sessions, poster: poster,
            events: { _ in stream }, open: { _, _ in }, setNeedsYouCount: { _, _ in }, refresh: { _ in },
            setChannelLive: { _, _ in })
        notifications.start()
        feed.yield(.notification(notification()))
        await waitUntil("posted") { !poster.posted.isEmpty }
        // Only one installation is connected, so there is no prefix.
        #expect(poster.posted[0].title == "Plain team thread")
        try await harness.sessions.remove(first.id)
        await waitUntil("cleared") { poster.removed == [first.id] }
        notifications.stop()
    }
}
