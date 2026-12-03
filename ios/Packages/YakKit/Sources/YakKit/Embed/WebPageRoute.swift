import Foundation

/// The two areas of the web app that open inside the app's own frame, named as the server's `me.web.pages` names them.
public enum WebPageArea: String, CaseIterable, Sendable, Equatable {
    case deployments
    case prReviews = "pr-reviews"

    /// The embedded list page of the area, which is what the frame opens first.
    public var listRoute: WebPageRoute {
        switch self {
        case .deployments: .deployments
        case .prReviews: .prReviews
        }
    }
}

/// A page of the embedded Deployments or PR reviews area, as a value that can only name a path the server's allow-list
/// accepts. The patterns mirror the server's: an eight character deployment id, and a review of one or two slug segments
/// and a number.
public enum WebPageRoute: Equatable, Hashable, Sendable {
    case deployments
    case deployment(id: String)
    case prReviews
    /// `repository` is one slug segment, or two joined by `/` when it came from GitHub (owner/name).
    case prReview(repository: String, number: Int)

    public var area: WebPageArea {
        switch self {
        case .deployments, .deployment: .deployments
        case .prReviews, .prReview: .prReviews
        }
    }

    public var isList: Bool {
        switch self {
        case .deployments, .prReviews: true
        case .deployment, .prReview: false
        }
    }

    /// The embedded page's path, which a hand-off code is bound to.
    public var path: String { Self.embedPrefix + suffix }

    /// The same page on the web app, which the browser sheet opens.
    public var webPath: String { "/" + suffix }

    private var suffix: String {
        switch self {
        case .deployments: "deployments"
        case .deployment(let id): "deployments/\(id)"
        case .prReviews: "pr-reviews"
        case .prReview(let repository, let number): "pr-reviews/\(repository)/\(number)"
        }
    }

    private static let embedPrefix = "/app/embed/"

    /// The route for a path (`/app/embed/deployments` or the web form `/deployments`), with any query or fragment
    /// ignored. Nil for anything the server's patterns would refuse: a second slash, a backslash, an encoded
    /// character, a dot segment or another area.
    public init?(path: String) {
        let bare = String(path.prefix { $0 != "?" && $0 != "#" })
        let relative: Substring
        if bare.hasPrefix(Self.embedPrefix) {
            relative = bare.dropFirst(Self.embedPrefix.count)
        } else if bare.hasPrefix("/"), !bare.hasPrefix("/app/") {
            relative = bare.dropFirst()
        } else {
            return nil
        }
        let parts = relative.split(separator: "/", omittingEmptySubsequences: false).map(String.init)
        guard !parts.contains(where: \.isEmpty) else { return nil }
        switch parts.first {
        case "deployments":
            if parts.count == 1 {
                self = .deployments
            } else if parts.count == 2, parts[1].wholeMatch(of: /[A-Za-z0-9]{8}/) != nil {
                self = .deployment(id: parts[1])
            } else {
                return nil
            }
        case "pr-reviews":
            if parts.count == 1 {
                self = .prReviews
                return
            }
            guard parts.count == 3 || parts.count == 4, let number = Self.number(parts[parts.count - 1]) else {
                return nil
            }
            let segments = parts[1..<(parts.count - 1)]
            guard segments.allSatisfy(Self.isSlugSegment) else { return nil }
            self = .prReview(repository: segments.joined(separator: "/"), number: number)
        default:
            return nil
        }
    }

    private static func number(_ text: String) -> Int? {
        text.wholeMatch(of: /[0-9]{1,10}/) != nil ? Int(text) : nil
    }

    private static func isSlugSegment(_ segment: String) -> Bool {
        segment != "." && segment != ".." && segment.wholeMatch(of: /[A-Za-z0-9._-]{1,100}/) != nil
    }

    /// The route of a URL on the instance's own origin, or nil for any other host, scheme or address.
    public static func route(for url: URL, policy: EmbedNavigationPolicy) -> WebPageRoute? {
        guard policy.isInstanceOrigin(url), let components = URLComponents(url: url, resolvingAgainstBaseURL: false)
        else { return nil }
        return WebPageRoute(path: components.percentEncodedPath)
    }
}

/// What a link inside one of the two pages does.
public enum WebPageLink {
    public enum Decision: Equatable, Sendable {
        /// A thread of this instance opens as the native thread.
        case openThread(String)
        /// Another page of the two areas stays in the same frame.
        case samePage(WebPageRoute)
        /// An address outside them that passed `WebLinkRule` opens in the app's browser sheet.
        case openBrowser(URL)
        /// Nothing happens.
        case refuse
    }

    /// What the frame's web view does with one navigation.
    public enum Navigation: Equatable, Sendable {
        /// The web view loads it: only the redeem POST and an `/app/embed/` page of the two areas.
        case allow
        /// Nothing happens.
        case cancel
        /// The web view stays; the page of the two areas is opened in the frame through its embed path.
        case loadInFrame(WebPageRoute)
        case openThread(String)
        case openLink(URL)
    }

    public static let embedThreadPrefix = "/app/embed/threads/"

    public static func decide(_ url: URL, policy: EmbedNavigationPolicy) -> Decision {
        if let id = threadID(in: url, policy: policy) { return .openThread(id) }
        if let route = WebPageRoute.route(for: url, policy: policy) { return .samePage(route) }
        guard let link = WebLinkRule.safeURL(url.absoluteString) else { return .refuse }
        return .openBrowser(link)
    }

    /// The id in a link to a thread of this instance, as the web page (`/threads/<id>`) or the embedded page
    /// (`/app/embed/threads/<id>`) names it.
    public static func threadID(in url: URL, policy: EmbedNavigationPolicy) -> String? {
        if let id = policy.threadID(in: url) { return id }
        guard policy.isInstanceOrigin(url), let components = URLComponents(url: url, resolvingAgainstBaseURL: false),
            components.query == nil,
            let match = components.percentEncodedPath.wholeMatch(of: /\/app\/embed\/threads\/([A-Za-z0-9]{8})/)
        else { return nil }
        return String(match.1)
    }

    /// The main frame may make the redeem POST (only while the app has a redeem pending) and load an `/app/embed/` page of the two areas with a GET, and nothing
    /// else: the web app's own address of a page (`/deployments/...`) is never loaded with the embed session, it is
    /// opened in the frame through its embed path. A tap on a link follows `decide`; every other navigation is cancelled.
    public static func navigation(
        url: URL?, method: String?, isMainFrame: Bool, isUserInitiated: Bool, policy: EmbedNavigationPolicy,
        isRedeemPending: Bool = false
    ) -> Navigation {
        guard let url else { return .cancel }
        guard isMainFrame else {
            return policy.decide(url: url, method: method, isMainFrame: false, isUserInitiated: false) == .allow
                ? .allow : .cancel
        }
        let verb = (method ?? "GET").uppercased()
        if policy.isInstanceOrigin(url) {
            // The redeem is the app's own request: a page that starts one by itself gets nothing.
            if url.path == EmbedRedeem.redeemPath {
                return isRedeemPending && verb == "POST" && url.query == nil ? .allow : .cancel
            }
            if url.path.hasPrefix(EmbedNavigationPolicy.embedPathPrefix),
                WebPageRoute.route(for: url, policy: policy) != nil
            {
                return verb == "GET" ? .allow : .cancel
            }
            // An embedded page the frame does not know (the thread's own is the one exception) is nobody's to open.
            if url.path.hasPrefix(EmbedNavigationPolicy.embedPathPrefix), threadID(in: url, policy: policy) == nil {
                return .cancel
            }
        }
        guard isUserInitiated, verb == "GET" else { return .cancel }
        switch decide(url, policy: policy) {
        case .openThread(let id): return .openThread(id)
        case .samePage(let route): return .loadInFrame(route)
        case .openBrowser(let link): return .openLink(link)
        case .refuse: return .cancel
        }
    }
}

/// What the frame of a Deployments or PR reviews page shows for the machine's phase.
public enum WebPageFramePresentation: Equatable, Sendable {
    /// The web page itself.
    case page
    case loading
    /// The load takes longer than usual; Retry is offered.
    case slow
    case offline
    /// The server did not answer or the page could not load; Retry is offered.
    case couldNotOpen
    /// The session ended and a new one could not be made; Retry is offered.
    case signedOut
    /// The server refused this account the page.
    case refused
    /// One page is gone, or the person may not see it.
    case notFound
    /// The server does not know the page: it is older than the app, or offers none.
    case updateNeeded
    /// The server offered the page and stopped offering it while the frame was open.
    case notOffered

    public var offersRetry: Bool {
        switch self {
        case .slow, .couldNotOpen, .signedOut: true
        default: false
        }
    }

    /// `isList` is true for a list page: a list the server answers 404 or refuses to hand off is a page the server does
    /// not have, while one deployment or review that is gone is only gone.
    public static func make(
        phase: WebConversationMachine.Phase, isOnline: Bool, isList: Bool
    ) -> WebPageFramePresentation {
        switch phase {
        case .ready: .page
        case .loading, .signedOut: .loading
        case .slow: .slow
        case .offline: .offline
        case .unsupported: .updateNeeded
        case .failed(let failure):
            switch failure {
            case .network: isOnline ? .couldNotOpen : .offline
            case .server, .timeout, .pageCrashed: .couldNotOpen
            case .sessionExpired, .deviceUnauthorized: .signedOut
            case .forbidden: .refused
            case .notFound: isList ? .updateNeeded : .notFound
            case .mintRejected: .updateNeeded
            }
        }
    }
}
