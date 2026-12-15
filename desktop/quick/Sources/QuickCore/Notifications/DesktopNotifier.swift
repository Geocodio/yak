import Foundation
import YakKit

/// What the system says about showing notifications from this app.
public enum NotificationPermission: Equatable, Sendable {
    case notDetermined, allowed, denied
}

/// One notification, ready for the system.
public struct NotificationContent: Equatable, Sendable {
    /// A notification with the same identifier replaces the one on screen.
    public let identifier: String
    /// Notifications of one thread or account are grouped under this.
    public let threadIdentifier: String
    public let title: String
    public let body: String
    public let playsSound: Bool
    /// The installation id and the path a click opens.
    public let userInfo: [String: String]

    public static let installationKey = "installation"
    public static let pathKey = "path"
}

/// The notification center behind a seam, so tests post to a fake.
@MainActor
public protocol NotificationPosting {
    func permission() async -> NotificationPermission
    /// Asks the person once; the system shows its question only while the permission is `notDetermined`.
    func requestPermission() async -> NotificationPermission
    func post(_ content: NotificationContent) async
    /// Takes the notifications of one installation out of the notification center.
    func removeDelivered(installation: UUID) async
    func openSystemSettings()
}

/// Turns what the server pushed into what the Mac shows.
public enum DesktopNotifier {
    static let needsYouEvent = "needs_you"

    public static func content(
        for notification: DesktopNotification, installation: Instance, connectedCount: Int
    ) -> NotificationContent {
        let path = path(for: notification)
        let title = connectedCount > 1 ? "\(installation.name): \(notification.title)" : notification.title
        return NotificationContent(
            identifier: "\(installation.id.uuidString):\(notification.tag)",
            threadIdentifier: "\(installation.id.uuidString):\(notification.id ?? notification.kind)",
            title: title, body: notification.body, playsSound: notification.event == needsYouEvent,
            userInfo: [
                NotificationContent.installationKey: installation.id.uuidString, NotificationContent.pathKey: path,
            ])
    }

    /// The pushed path when it is a plain one (an account notification carries the page of its accounts), else the
    /// installation's root.
    static func path(for notification: DesktopNotification) -> String {
        PlainPath.isAcceptable(notification.url, maximumLength: maximumPathLength) ? notification.url : "/"
    }

    private static let maximumPathLength = 512
}
