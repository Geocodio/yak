import Foundation
import Testing

@testable import YakKit

private let instance = URL(string: "https://yak.example.com")!
private let policy = EmbedNavigationPolicy(instanceURL: instance)

@Test(arguments: [
    ("/app/embed/deployments", WebPageRoute.deployments),
    ("/app/embed/deployments/a1B2c3D4", .deployment(id: "a1B2c3D4")),
    ("/app/embed/pr-reviews", .prReviews),
    ("/app/embed/pr-reviews/web/2301", .prReview(repository: "web", number: 2301)),
    ("/app/embed/pr-reviews/example/web/2301", .prReview(repository: "example/web", number: 2301)),
    ("/deployments", .deployments),
    ("/pr-reviews/example/api/417", .prReview(repository: "example/api", number: 417)),
    ("/app/embed/deployments?status=running", .deployments),
    ("/app/embed/deployments#top", .deployments),
])
func aKnownPathIsARoute(path: String, route: WebPageRoute) {
    #expect(WebPageRoute(path: path) == route)
    #expect(WebPageRoute(path: route.path) == route)
    #expect(WebPageRoute(path: route.webPath) == route)
}

@Test(arguments: [
    "", "/", "//app/embed/deployments", "/app/embed//deployments", "/app/embed/deployments/",
    "\\app\\embed\\deployments",
    "/app/embed/deployments/short", "/app/embed/deployments/toolongid", "/app/embed/deployments/a1B2c3D4/extra",
    "/app/embed/deployments/a1B2%2F3D4", "/app/embed/threads/a1b2c3d4", "/threads/a1b2c3d4", "/app/embed/settings",
    "/app/embed/pr-reviews/web", "/app/embed/pr-reviews/web/abc", "/app/embed/pr-reviews/../2301",
    "/app/embed/pr-reviews/./web/2301", "/app/embed/pr-reviews/a/b/c/2301", "/app/embed/pr-reviews/web/12345678901",
    "/app/embed/pr-reviews/we b/2301", "/app/embed/pr-reviews/%2e%2e/web/2301", "https://evil.example.com/deployments",
    "javascript:alert(1)", "/app/session", "/app/embed", "deployments", "/repos",
])
func anythingElseIsNotARoute(path: String) {
    #expect(WebPageRoute(path: path) == nil, "\(path)")
}

@Test func aRouteOnlyComesFromTheInstancesOwnOrigin() {
    let good = URL(string: "https://yak.example.com/app/embed/deployments")!
    #expect(WebPageRoute.route(for: good, policy: policy) == .deployments)
    for text in [
        "https://other.example.com/app/embed/deployments", "http://yak.example.com/app/embed/deployments",
        "https://yak.example.com.evil.example/app/embed/deployments",
        "https://user:pass@yak.example.com/app/embed/deployments", "https://yak.example.com:8443/deployments",
        "ftp://yak.example.com/deployments",
    ] {
        #expect(WebPageRoute.route(for: URL(string: text)!, policy: policy) == nil, "\(text)")
    }
}

@Test func theOfferedAreasFollowMeAndSkipNamesTheAppDoesNotKnow() throws {
    func areas(_ web: String) throws -> [WebPageArea] {
        try JSONDecoder().decode(Me.self, from: Fixtures.data("me", setting: ["web"], toJSON: web)).offeredPageAreas
    }
    #expect(try areas(#"{"embed": 1, "pages": ["pr-reviews", "deployments"]}"#) == [.deployments, .prReviews])
    #expect(try areas(#"{"embed": 1, "pages": ["deployments", "insights", 7]}"#) == [.deployments])
    #expect(try areas(#"{"embed": 1}"#) == [])
    #expect(try areas(#"{"embed": 1, "pages": "deployments"}"#) == [])
    #expect(try areas(#"{"embed": 0, "pages": ["deployments"]}"#) == [])
}

@Test(arguments: [
    ("https://yak.example.com/threads/a1b2c3d4", WebPageLink.Decision.openThread("a1b2c3d4")),
    ("https://yak.example.com/app/embed/deployments/a1B2c3D4", .samePage(.deployment(id: "a1B2c3D4"))),
    (
        "https://yak.example.com/pr-reviews/example/web/2301",
        .samePage(.prReview(repository: "example/web", number: 2301))
    ),
    ("https://example.com/docs", .openBrowser(URL(string: "https://example.com/docs")!)),
    ("https://yak.example.com/repos", .openBrowser(URL(string: "https://yak.example.com/repos")!)),
    ("http://example.com/docs", .refuse),
    ("javascript:alert(1)", .refuse),
    ("file:///etc/passwd", .refuse),
    ("https://user:pass@example.com/docs", .refuse),
    (
        "https://yak.example.com.evil.example/threads/a1b2c3d4",
        .openBrowser(URL(string: "https://yak.example.com.evil.example/threads/a1b2c3d4")!)
    ),
])
func aLinkIsDecidedByWhereItPoints(text: String, decision: WebPageLink.Decision) {
    #expect(WebPageLink.decide(URL(string: text)!, policy: policy) == decision)
}

private func navigate(
    _ text: String, method: String? = nil, main: Bool = true, tap: Bool = false, redeem: Bool = false
) -> WebPageLink.Navigation {
    WebPageLink.navigation(
        url: URL(string: text), method: method, isMainFrame: main, isUserInitiated: tap, policy: policy,
        isRedeemPending: redeem)
}

@Test func theFramesNavigationAllowsOnlyItsOwnEmbedPagesAndTheRedeem() {
    #expect(navigate("https://yak.example.com/app/embed/session", method: "POST", redeem: true) == .allow)
    #expect(navigate("https://yak.example.com/app/embed/session", redeem: true) == .cancel)
    #expect(navigate("https://yak.example.com/app/embed/deployments") == .allow)
    #expect(navigate("https://yak.example.com/app/embed/pr-reviews/example/web/2301") == .allow)
    #expect(navigate("https://yak.example.com/app/embed/deployments", method: "POST") == .cancel)
    // The thread page and unknown embedded pages are not this frame's.
    #expect(navigate("https://yak.example.com/app/embed/settings", tap: true) == .cancel)
    #expect(navigate("https://yak.example.com/app/embed/threads/a1b2c3d4") == .cancel)
    #expect(navigate("https://yak.example.com/app/embed/threads/a1b2c3d4", tap: true) == .openThread("a1b2c3d4"))
    // Links need a tap.
    #expect(navigate("https://example.com/docs") == .cancel)
    #expect(navigate("https://example.com/docs", tap: true) == .openLink(URL(string: "https://example.com/docs")!))
    #expect(navigate("https://yak.example.com/threads/a1b2c3d4", tap: true) == .openThread("a1b2c3d4"))
    #expect(navigate("javascript:alert(1)", tap: true) == .cancel)
    #expect(navigate("https://example.com/", main: false) == .cancel)
    #expect(navigate("about:blank", main: false) == .allow)
    #expect(
        WebPageLink.navigation(url: nil, method: nil, isMainFrame: true, isUserInitiated: true, policy: policy)
            == .cancel)
}

@Test func aPageCannotStartARedeemTheAppDidNotAskFor() {
    for method in ["POST", "GET", nil] {
        for tap in [false, true] {
            #expect(navigate("https://yak.example.com/app/embed/session", method: method, tap: tap) == .cancel)
        }
    }
}

@Test func aWebFormAddressOfAPageIsReopenedThroughItsEmbedPathNeverLoaded() {
    #expect(
        navigate("https://yak.example.com/deployments/a1B2c3D4", tap: true)
            == .loadInFrame(.deployment(id: "a1B2c3D4")))
    #expect(
        navigate("https://yak.example.com/pr-reviews/example/web/2301", tap: true)
            == .loadInFrame(.prReview(repository: "example/web", number: 2301)))
    #expect(navigate("https://yak.example.com/deployments/a1B2c3D4") == .cancel)
}

@Test(arguments: [
    "https://yak.example.com/", "https://yak.example.com/settings", "https://yak.example.com/threads/a1b2c3d4",
    "https://yak.example.com/repos", "https://yak.example.com/files/01HZX3K9ABCDEFGHJKMNPQRSTV",
    "https://yak.example.com/tasks/abc", "https://yak.example.com/deployments", "https://yak.example.com/pr-reviews",
    "https://yak.example.com/deployments/a1B2c3D4/rebuild",
    "https://yak.example.com//app/embed/deployments", "https://yak.example.com/app/embed/../settings",
    "https://yak.example.com/app/embed", "https://yak.example.com/login",
])
func noInstanceAddressOutsideTheEmbedPagesIsEverLoadedByTheFrame(address: String) {
    for isTap in [false, true] {
        for method in ["GET", "POST", nil] {
            #expect(navigate(address, method: method, tap: isTap) != .allow, "\(address) \(method ?? "nil") \(isTap)")
        }
    }
}

@Test func theThreadPageOfAnyFormOpensTheNativeThread() {
    let embed = URL(string: "https://yak.example.com/app/embed/threads/a1b2c3d4")!
    let web = URL(string: "https://yak.example.com/threads/a1b2c3d4")!
    #expect(WebPageLink.decide(embed, policy: policy) == .openThread("a1b2c3d4"))
    #expect(WebPageLink.decide(web, policy: policy) == .openThread("a1b2c3d4"))
    #expect(
        WebPageLink.threadID(in: URL(string: "https://yak.example.com/app/embed/threads/short")!, policy: policy) == nil
    )
    #expect(
        WebPageLink.threadID(in: URL(string: "https://other.example.com/app/embed/threads/a1b2c3d4")!, policy: policy)
            == nil)
}

@Test func theThreadsWebViewLoadsNoEmbeddedPageButAThread() {
    func isPage(_ path: String) -> Bool { policy.isEmbedPage(URL(string: "https://yak.example.com" + path)!) }
    #expect(isPage("/app/embed/threads/a1b2c3d4"))
    #expect(!isPage("/app/embed/deployments"))
    #expect(!isPage("/app/embed/pr-reviews/example/web/2301"))
    #expect(!isPage("/app/embed/session"))
    #expect(
        policy.decide(
            url: URL(string: "https://yak.example.com/app/embed/deployments"), method: "GET", isMainFrame: true,
            isUserInitiated: false) == .cancel)
}

@Test(arguments: [
    (WebConversationMachine.Phase.ready, true, true, WebPageFramePresentation.page),
    (.loading(.minting), true, true, .loading),
    (.loading(.waitingForReady), true, true, .loading),
    (.signedOut, true, true, .loading),
    (.slow, true, true, .slow),
    (.unsupported, true, true, .updateNeeded),
    (.failed(.network), true, true, .couldNotOpen),
    (.failed(.network), false, true, .offline),
    (.failed(.server(500)), true, true, .couldNotOpen),
    (.failed(.timeout), true, false, .couldNotOpen),
    (.failed(.pageCrashed), true, false, .couldNotOpen),
    (.failed(.sessionExpired), true, true, .signedOut),
    (.failed(.deviceUnauthorized), true, true, .signedOut),
    (.failed(.forbidden), true, true, .refused),
    (.failed(.notFound), true, true, .updateNeeded),
    (.failed(.notFound), true, false, .notFound),
    (.failed(.mintRejected), true, false, .updateNeeded),
])
func eachPhaseHasOnePresentation(
    phase: WebConversationMachine.Phase, isOnline: Bool, isList: Bool, expected: WebPageFramePresentation
) {
    #expect(WebPageFramePresentation.make(phase: phase, isOnline: isOnline, isList: isList) == expected)
}

@Test func onlyTheStatesThatCanBeRetriedOfferRetry() {
    let offering: [WebPageFramePresentation] = [.slow, .couldNotOpen, .signedOut]
    for state in [
        WebPageFramePresentation.page, .loading, .slow, .offline, .couldNotOpen, .signedOut, .refused, .notFound,
        .updateNeeded,
    ] {
        #expect(state.offersRetry == offering.contains(state))
    }
}
