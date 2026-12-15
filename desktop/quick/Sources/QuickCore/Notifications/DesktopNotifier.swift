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
    static let accountKind = "account"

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

    /// An account notification opens the installation's root; any other opens the pushed path when it is a plain one.
    static func path(for notification: DesktopNotification) -> String {
        guard notification.kind != accountKind else { return "/" }
        let url = notification.url
        let hasControlCharacter = url.unicodeScalars.contains { $0.value <= 0x1f || (0x7f...0x9f).contains($0.value) }
        guard url.hasPrefix("/"), !url.hasPrefix("//"), !url.contains("\\"), !hasControlCharacter, url.count <= 512
        else { return "/" }
        return url
    }
}
