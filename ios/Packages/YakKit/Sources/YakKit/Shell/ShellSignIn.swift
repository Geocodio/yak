import Foundation

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

/// When the web view of a Yak needs a new one-time code, and which page the person gets back after it.
public struct ShellSignIn: Equatable, Sendable {
    public enum Landing: Equatable, Sendable {
        /// The login page: the web session is gone.
        case login
        /// The page that redeems a code. A redeem that works answers with a redirect, so showing this page is a refusal.
        case refusedRedeem
        case page
    }

    public enum Decision: Equatable, Sendable {
        case redeem(path: String)
        case giveUp
    }

    public static let redeemPath = "/desktop/session"
    /// A login page this soon after a code means the code did not help, so asking for another one would go round forever.
    public static let redeemWindow: TimeInterval = 30
    static let maximumPathLength = 2048

    public let instanceURL: URL
    /// Path, query and fragment of the last page that was asked for, other than the login page.
    public private(set) var wantedPath = "/"
    private var lastRedeemAt: Date?

    public init(instanceURL: URL) { self.instanceURL = instanceURL }

    /// What an address of this Yak means; nil for any other origin.
    public func landing(_ url: URL) -> Landing? {
        guard ShellLinks.isSameOrigin(url, instanceURL) else { return nil }
        switch url.path {
        case "/login": return .login
        case Self.redeemPath: return .refusedRedeem
        default: return .page
        }
    }

    /// Remembers a page the web view goes to, so a sign-in on the way returns to it.
    public mutating func wants(_ url: URL) {
        guard landing(url) == .page, let components = URLComponents(url: url, resolvingAgainstBaseURL: false) else {
            return
        }
        var path = components.percentEncodedPath.isEmpty ? "/" : components.percentEncodedPath
        if let query = components.percentEncodedQuery { path += "?\(query)" }
        if let fragment = components.percentEncodedFragment { path += "#\(fragment)" }
        wantedPath = Self.safePath(path, on: instanceURL)
    }

    public mutating func landedOnLogin(at now: Date) -> Decision {
        if let lastRedeemAt, now.timeIntervalSince(lastRedeemAt) < Self.redeemWindow { return .giveUp }
        lastRedeemAt = now
        return .redeem(path: wantedPath)
    }

    /// The person asked to try again, which is worth a new code at once.
    public mutating func allowRedeem() { lastRedeemAt = nil }

    /// The address of the wanted page.
    public var wantedURL: URL { Self.url(path: wantedPath, on: instanceURL) }

    /// The page at `path` on `instance`, or its home page when the path is not safe.
    public static func url(path: String, on instance: URL) -> URL {
        URL(string: safePath(path, on: instance), relativeTo: instance)?.absoluteURL ?? instance
    }

    /// A path with a single leading slash that stays on the origin of `instance`, else `/`.
    public static func safePath(_ candidate: String, on instance: URL) -> String {
        guard isPlainPath(candidate), candidate.count <= maximumPathLength,
            let resolved = URL(string: candidate, relativeTo: instance)?.absoluteURL.standardized,
            ShellLinks.isSameOrigin(resolved, instance),
            let path = URLComponents(url: resolved, resolvingAgainstBaseURL: false)?.percentEncodedPath,
            isPlainPath(path.isEmpty ? "/" : path), !hasDotSegment(candidate)
        else { return "/" }
        return candidate
    }

    /// The POST that redeems a code. The code goes in the body only, never in an address. Nil when the server names a
    /// redeem address on another origin.
    public func redeemRequest(for session: DesktopSessionCode) -> URLRequest? {
        guard ShellLinks.isSameOrigin(session.redeemUrl, instanceURL), session.redeemUrl.path == Self.redeemPath,
            session.redeemUrl.query == nil
        else { return nil }
        var request = URLRequest(url: session.redeemUrl)
        request.httpMethod = "POST"
        request.setValue("application/x-www-form-urlencoded", forHTTPHeaderField: "Content-Type")
        let unreserved = CharacterSet(
            charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
        guard let code = session.code.addingPercentEncoding(withAllowedCharacters: unreserved) else { return nil }
        request.httpBody = Data("code=\(code)".utf8)
        return request
    }

    private static func isPlainPath(_ path: String) -> Bool {
        path.hasPrefix("/") && !path.hasPrefix("//")
            && !path.unicodeScalars.contains { $0 == "\\" || $0.value < 0x20 || $0.value == 0x7F }
    }

    /// The server refuses a path with dot segments, also when they are percent-encoded.
    private static func hasDotSegment(_ path: String) -> Bool {
        let plain = path.prefix { $0 != "?" && $0 != "#" }
        return (String(plain).removingPercentEncoding ?? "..").split(separator: "/").contains {
            $0 == "." || $0 == ".."
        }
    }
}
