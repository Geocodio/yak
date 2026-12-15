import Foundation
import YakKit

/// Follows the desktop channel of every installation: posts what arrives, keeps the menu bar count current and
/// opens a page when a notification is clicked.
@MainActor
public final class DesktopNotifications {
    private struct Subscription {
        let session: InstanceSession
        let token: UUID
        let task: Task<Void, Never>
    }

    private let sessions: QuickSessions
    private let poster: any NotificationPosting
    private let events: (InstanceSession) async -> AsyncStream<PersonChannelMessage>
    private let open: (String, Instance) -> Void
    private let setNeedsYouCount: (UUID, Int) -> Void
    private let refresh: (UUID) -> Void
    private let reportChannelLive: (UUID, Bool) -> Void
    private var subscriptions: [UUID: Subscription] = [:]
    private var watcher: Task<Void, Never>?
    private var hasAskedPermission = false
    private var liveInstallations: Set<UUID> = []
    private var seenInstallations: Set<UUID> = []
    private var pendingClick: [String: String]?

    /// `events` is the session's desktop channel (`{ await $0.desktopEvents() }`); tests give their own stream.
    public init(
        sessions: QuickSessions, poster: any NotificationPosting,
        events: @escaping (InstanceSession) async -> AsyncStream<PersonChannelMessage>,
        open: @escaping (String, Instance) -> Void, setNeedsYouCount: @escaping (UUID, Int) -> Void,
        refresh: @escaping (UUID) -> Void, setChannelLive: @escaping (UUID, Bool) -> Void
    ) {
        self.reportChannelLive = setChannelLive
        self.sessions = sessions
        self.poster = poster
        self.events = events
        self.open = open
        self.setNeedsYouCount = setNeedsYouCount
        self.refresh = refresh
    }

    private func setChannelLive(_ id: UUID, _ isLive: Bool) {
        if isLive { liveInstallations.insert(id) } else { liveInstallations.remove(id) }
        reportChannelLive(id, isLive)
    }

    public func start() {
        guard watcher == nil else { return }
        let changes = sessions.sessionChanges()
        watcher = Task { [weak self] in
            await self?.reconcile()
            self?.openPendingClick()
            for await _ in changes {
                await self?.reconcile()
                self?.openPendingClick()
            }
        }
    }

    public func stop() {
        watcher?.cancel()
        watcher = nil
        for subscription in subscriptions.values { subscription.task.cancel() }
        subscriptions = [:]
    }

    /// Follows the stream of every installation whose session has none yet: a new session, or one whose stream ended.
    /// The session keeps the stream valid across reconnects, a new `me` and a new realtime client.
    func reconcile() async {
        let present = Set(sessions.installations.map(\.id))
        // An installation that is gone clears its notifications, whether or not it ever had a session.
        for id in seenInstallations.subtracting(present) {
            drop(id)
            await poster.removeDelivered(installation: id)
        }
        seenInstallations = present
        for id in Array(subscriptions.keys) where !present.contains(id) { drop(id) }
        for installation in sessions.installations {
            let id = installation.id
            guard let session = sessions.session(id) else {
                drop(id)
                continue
            }
            if let current = subscriptions[id] {
                if current.session === session { continue }
                drop(id)
            }
            let stream = await events(session)
            // A change during the await may have replaced the session; the stream then belongs to a dead one.
            guard sessions.session(id) === session, subscriptions[id] == nil else { continue }
            let token = UUID()
            let task = Task { [weak self] in
                for await message in stream {
                    guard let self, !Task.isCancelled else { return }
                    await self.handle(message, from: id)
                }
                self?.streamEnded(id, token: token)
            }
            subscriptions[id] = Subscription(session: session, token: token, task: task)
        }
    }

    private func drop(_ id: UUID) {
        subscriptions[id]?.task.cancel()
        subscriptions[id] = nil
        setChannelLive(id, false)
    }

    private func streamEnded(_ id: UUID, token: UUID) {
        guard subscriptions[id]?.token == token else { return }
        subscriptions[id] = nil
        setChannelLive(id, false)
        // The session may be the same object, stopped and started again: it keeps a stream for the next run.
        if sessions.session(id) != nil { Task { await reconcile() } }
    }

    private func askPermissionOnce() async {
        guard !hasAskedPermission else { return }
        hasAskedPermission = true
        if await poster.permission() == .notDetermined { _ = await poster.requestPermission() }
    }

    func handle(_ message: PersonChannelMessage, from id: UUID) async {
        guard let installation = sessions.installations.first(where: { $0.id == id }) else { return }
        switch message {
        case .notification(let notification):
            setNeedsYouCount(id, notification.needsYouCount)
            let content = DesktopNotifier.content(
                for: notification, installation: installation, connectedCount: liveInstallations.union([id]).count)
            await poster.post(content)
            refresh(id)
        case .subscribed:
            // The first successful connect is the moment to ask; the channel also catches up on what was missed.
            setChannelLive(id, true)
            await askPermissionOnce()
            refresh(id)
        case .needsYouChanged:
            refresh(id)
        case .connection(let state):
            if state != .live { setChannelLive(id, false) }
        case .subscriptionFailed:
            setChannelLive(id, false)
        }
    }

    /// A click on a notification: opens its path in the installation it came from. A notification of an installation
    /// that is gone, or one without a usable path, does nothing.
    public func handleClick(userInfo: [String: String]) {
        // A click that launched the app comes before the stored installations are read; it waits for them.
        guard sessions.isLoaded else {
            pendingClick = userInfo
            Task { [weak self] in
                await self?.sessions.waitUntilLoaded()
                self?.openPendingClick()
            }
            return
        }
        guard let identifier = userInfo[NotificationContent.installationKey].flatMap(UUID.init(uuidString:)),
            let installation = sessions.installations.first(where: { $0.id == identifier }),
            let path = userInfo[NotificationContent.pathKey], path.hasPrefix("/")
        else { return }
        open(path, installation)
    }

    private func openPendingClick() {
        guard sessions.isLoaded, let click = pendingClick else { return }
        pendingClick = nil
        handleClick(userInfo: click)
    }
}
