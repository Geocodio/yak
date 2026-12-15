import AppKit
import OSLog
import QuickCore
import UserNotifications

/// Shows notifications through `UNUserNotificationCenter` and hands a click to `onClick`.
@MainActor
final class UserNotificationPoster: NSObject, NotificationPosting, UNUserNotificationCenterDelegate {
    /// Called with the `userInfo` of the notification the person clicked.
    var onClick: (([String: String]) -> Void)? {
        didSet { flushPendingClick() }
    }

    /// A click that arrived before `onClick` was set (the click launched the app).
    private var pendingClick: [String: String]?

    private let center = UNUserNotificationCenter.current()
    private let logger = Logger(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "notifications")

    override init() {
        super.init()
        center.delegate = self
    }

    func permission() async -> NotificationPermission {
        Self.permission(of: await center.notificationSettings().authorizationStatus)
    }

    func requestPermission() async -> NotificationPermission {
        do {
            _ = try await center.requestAuthorization(options: [.alert, .sound])
        } catch {
            logger.error("notification permission request failed: \(String(describing: error), privacy: .public)")
        }
        return await permission()
    }

    func post(_ content: NotificationContent) async {
        let request = UNNotificationRequest(
            identifier: content.identifier, content: Self.unContent(content), trigger: nil)
        do { try await center.add(request) } catch {
            logger.error("notification not posted: \(String(describing: error), privacy: .public)")
        }
    }

    func removeDelivered(installation: UUID) async {
        let delivered = await center.deliveredNotifications()
        let identifiers = delivered.filter {
            $0.request.content.userInfo[NotificationContent.installationKey] as? String == installation.uuidString
        }.map(\.request.identifier)
        center.removeDeliveredNotifications(withIdentifiers: identifiers)
    }

    private func flushPendingClick() {
        guard let onClick, let click = pendingClick else { return }
        pendingClick = nil
        onClick(click)
    }

    func openSystemSettings() {
        guard let url = URL(string: "x-apple.systempreferences:com.apple.Notifications-Settings.extension") else {
            return
        }
        NSWorkspace.shared.open(url)
    }

    private static func permission(of status: UNAuthorizationStatus) -> NotificationPermission {
        switch status {
        case .notDetermined: .notDetermined
        case .denied: .denied
        default: .allowed
        }
    }

    private static func unContent(_ content: NotificationContent) -> UNMutableNotificationContent {
        let result = UNMutableNotificationContent()
        result.title = content.title
        result.body = content.body
        result.threadIdentifier = content.threadIdentifier
        result.userInfo = content.userInfo
        if content.playsSound { result.sound = .default }
        return result
    }

    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter, didReceive response: UNNotificationResponse
    ) async {
        guard response.actionIdentifier == UNNotificationDefaultActionIdentifier,
            let info = response.notification.request.content.userInfo as? [String: String]
        else { return }
        await MainActor.run {
            if let onClick { onClick(info) } else { pendingClick = info }
        }
    }

    /// A notification shows while the app is in front too: Yak Quick has no window the person is looking at.
    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter, willPresent notification: UNNotification
    ) async -> UNNotificationPresentationOptions {
        [.banner, .list, .sound]
    }
}
