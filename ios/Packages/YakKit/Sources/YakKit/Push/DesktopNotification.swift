import Foundation

/// The `desktop.notification` event of the per-Mac channel: what to show and where a click goes.
public struct DesktopNotification: Decodable, Equatable, Sendable {
    public let title: String
    public let body: String
    /// A path on the instance, such as `/threads/abc12345#card-question`.
    public let url: String
    /// Notifications with the same tag replace each other.
    public let tag: String
    public let event: String
    public let kind: String
    /// The thread or account id; nil for an account notification without one.
    public let id: String?
    public let needsYouCount: Int

    static func decode(_ data: Data) -> DesktopNotification? {
        // Decode probe: a payload of another shape is dropped by the caller.
        try? JSONDecoder().decode(DesktopNotification.self, from: data)
    }
}
