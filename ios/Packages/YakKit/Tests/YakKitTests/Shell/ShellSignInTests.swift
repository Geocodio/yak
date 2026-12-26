import Foundation
import Testing

@testable import YakKit

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

struct ShellSignInTests {
    private let yak = URL(string: "https://yak.example.test")!
    private let start = Date(timeIntervalSince1970: 1_000)

    private func address(_ text: String) -> URL { URL(string: text, relativeTo: yak)!.absoluteURL }

    @Test func aLoginPageGetsACodeForThePageThatWasWanted() {
        var signIn = ShellSignIn(instanceURL: yak)
        signIn.wants(address("/threads/7?tab=2#message-3"))
        #expect(signIn.landing(address("/login")) == .login)
        let decision = signIn.landedOnLogin(at: start)
        #expect(decision == .redeem(path: "/threads/7?tab=2#message-3"))
    }

    @Test func theLoginPageAndTheRedeemAreNeverTheWantedPage() {
        var signIn = ShellSignIn(instanceURL: yak)
        signIn.wants(address("/threads/7"))
        signIn.wants(address("/login"))
        signIn.wants(address("/login/"))
        signIn.wants(address("/desktop/session"))
        signIn.wants(URL(string: "https://other.example.test/x")!)
        #expect(signIn.wantedURL == address("/threads/7"))
    }

    @Test func aSecondLoginPageWithinThirtySecondsGivesUp() {
        var signIn = ShellSignIn(instanceURL: yak)
        _ = signIn.landedOnLogin(at: start)
        let early = signIn.landedOnLogin(at: start.addingTimeInterval(29.9))
        let later = signIn.landedOnLogin(at: start.addingTimeInterval(30))
        #expect(early == .giveUp)
        #expect(later == .redeem(path: "/"))
    }

    @Test func tryAgainAsksForACodeAtOnce() {
        var signIn = ShellSignIn(instanceURL: yak)
        _ = signIn.landedOnLogin(at: start)
        signIn.allowRedeem()
        let decision = signIn.landedOnLogin(at: start.addingTimeInterval(1))
        #expect(decision == .redeem(path: "/"))
    }

    @Test func aRedeemPageThatShowsIsARefusal() {
        #expect(ShellSignIn(instanceURL: yak).landing(address("/desktop/session")) == .refusedRedeem)
        #expect(ShellSignIn(instanceURL: yak).landing(address("/threads/7")) == .page)
        #expect(ShellSignIn(instanceURL: yak).landing(URL(string: "https://other.example.test/login")!) == nil)
    }

    @Test(arguments: [
        "//evil.example.test/x", "/\\evil", "https://evil.example.test", "javascript:alert(1)",
        "/" + String(repeating: "a", count: 10_000), "/a\nb", "/..//evil.example.test/x", "/.//evil.example.test",
        "/%2e%2e//evil.example.test", "/threads/../login", "threads/7", "",
    ])
    func anUnsafePathBecomesTheHomePage(_ candidate: String) {
        #expect(ShellSignIn.safePath(candidate, on: yak) == "/")
    }

    @Test func anOrdinaryPathIsKept() {
        #expect(ShellSignIn.safePath("/threads/12?tab=log", on: yak) == "/threads/12?tab=log")
        #expect(ShellSignIn.url(path: "/threads/12#x", on: yak) == address("/threads/12#x"))
    }

    @Test func theCodeTravelsInTheBodyOnly() throws {
        let session = DesktopSessionCode(redeemUrl: address("/desktop/session"), code: "s3cret+/=", expiresAt: start)
        let request = try #require(ShellSignIn(instanceURL: yak).redeemRequest(for: session))
        #expect(request.url == address("/desktop/session"))
        #expect(request.httpMethod == "POST")
        #expect(request.httpBody.map { String(decoding: $0, as: UTF8.self) } == "code=s3cret%2B%2F%3D")
    }

    @Test(arguments: [
        "https://evil.example.test/desktop/session", "http://yak.example.test/desktop/session",
        "https://yak.example.test/other", "https://yak.example.test/desktop/session?next=x",
    ])
    func aCodeIsNeverSentAnywhereElse(_ redeemAddress: String) {
        let session = DesktopSessionCode(redeemUrl: URL(string: redeemAddress)!, code: "c", expiresAt: start)
        #expect(ShellSignIn(instanceURL: yak).redeemRequest(for: session) == nil)
    }
}
