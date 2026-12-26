import Foundation

/// What a page of the Yak asks of the app, sent to the `yakApp` message handler.
public enum ShellMessage: Equatable, Sendable {
    case openSettings
    /// Opens a pane of a thread in a window of its own.
    case openPane(threadID: String, pane: String)
    /// Opens a page of the Yak in the main window. Sent by a pane's window, which stays on its thread.
    case openInMain(path: String)
    case closeWindow

    /// Nil for a message this version of the app does not know.
    public init?(_ body: Any) {
        guard let body = body as? [String: Any] else { return nil }
        switch body["type"] as? String {
        case "openSettings": self = .openSettings
        case "closeWindow": self = .closeWindow
        case "openPane":
            guard let threadID = body["threadId"] as? String, let pane = body["pane"] as? String else { return nil }
            self = .openPane(threadID: threadID, pane: pane)
        case "openInMain":
            guard let path = body["path"] as? String else { return nil }
            self = .openInMain(path: path)
        default: return nil
        }
    }
}
