import Foundation

/// Where an address opens: in the Yak's own web view, in the screen over it, or in another app.
public struct ShellLinks: Equatable, Sendable {
    /// What a web view shows: the Yak itself, or the screen over it with a preview or a page that asked for its own window.
    public enum Page: Equatable, Sendable { case yak, over }

    public enum Trigger: Equatable, Sendable {
        /// A touch on a link.
        case tap
        /// A redirect, a form or a script.
        case automatic
        /// A touch on a link that asks for a new window.
        case tapForNewWindow
        /// A script that asks for a new window.
        case newWindow

        fileprivate var isTouch: Bool { self == .tap || self == .tapForNewWindow }
    }

    public enum Route: Equatable, Sendable {
        case stay
        /// The Yak's own web view, closing the screen over it.
        case yak
        /// The screen over the Yak.
        case over
        /// Safari, Mail or Phone.
        case otherApp
        case ignore
    }

    private enum Place { case yak, preview, otherApp, nowhere }

    public let instanceURL: URL
    public let previewHostSuffix: String?

    public init(instanceURL: URL, previewHostSuffix: String?) {
        self.instanceURL = instanceURL
        let suffix = previewHostSuffix?.trimmingCharacters(in: .whitespaces).lowercased().drop { $0 == "." }
        self.previewHostSuffix = suffix.flatMap { $0.isEmpty ? nil : String($0) }
    }

    /// A preview or a framed page runs code that is not the Yak's, so without a touch it opens neither the Yak nor
    /// another app. `isTrusted` says whether the page that shows the link is the Yak's own.
    public func route(_ url: URL, on page: Page, isTrusted: Bool, trigger: Trigger) -> Route {
        switch place(of: url) {
        case .nowhere: return .ignore
        case .otherApp: return isTrusted || trigger.isTouch ? .otherApp : .ignore
        case .yak:
            switch trigger {
            case .automatic: return .stay
            case .tap: return page == .over && !isTrusted ? .yak : .stay
            case .newWindow, .tapForNewWindow: return !isTrusted ? .ignore : page == .yak ? .over : .stay
            }
        case .preview: return page == .yak ? .over : .stay
        }
    }

    /// Whether what a frame asks for counts as the Yak's own wish. A frame inside a page has to come from the Yak itself.
    /// The page as a whole can have no address yet, while the app loads its first one.
    public func isTrusted(source: URL?, isMainFrame: Bool) -> Bool {
        guard let source else { return isMainFrame }
        return isMainFrame ? !isPreview(source) : Self.isSameOrigin(source, instanceURL)
    }

    public func isPreview(_ url: URL) -> Bool { place(of: url) == .preview }

    /// A frame inside a page may show any web page; it never reaches the app.
    public static func allowsFrame(_ url: URL) -> Bool {
        ["about", "http", "https", "blob", "data"].contains(url.scheme?.lowercased() ?? "")
    }

    /// The scheme, the host and the port are equal, with a default port the same as none, and there is no user in it.
    public static func isSameOrigin(_ url: URL, _ other: URL) -> Bool {
        guard let origin = origin(of: url) else { return false }
        return origin == self.origin(of: other)
    }

    private func place(of url: URL) -> Place {
        guard let scheme = url.scheme?.lowercased() else { return .nowhere }
        if ["mailto", "tel"].contains(scheme) { return .otherApp }
        guard ["http", "https"].contains(scheme), let host = url.host()?.lowercased(), !host.isEmpty else {
            return .nowhere
        }
        if Self.isSameOrigin(url, instanceURL) { return .yak }
        if let previewHostSuffix, scheme == instanceURL.scheme?.lowercased(), url.user == nil,
            host.hasSuffix(".\(previewHostSuffix)")
        {
            return .preview
        }
        return .otherApp
    }

    private static func origin(of url: URL) -> String? {
        guard let scheme = url.scheme?.lowercased(), let host = url.host()?.lowercased(), !host.isEmpty,
            url.user == nil, url.password == nil
        else { return nil }
        let port = url.port ?? ["https": 443, "http": 80][scheme] ?? 0
        return "\(scheme)://\(host):\(port)"
    }
}
