import Foundation
import Testing

@testable import YakKit

struct ShellLinksTests {
    private let yak = URL(string: "https://yak.example.test")!
    private let preview = URL(string: "https://branch-1.preview.example.test/page")!
    private var links: ShellLinks { ShellLinks(instanceURL: yak, previewHostSuffix: ".Preview.example.test") }

    private func route(
        _ address: String, on page: ShellLinks.Page = .yak, from source: URL? = nil,
        _ trigger: ShellLinks.Trigger = .tap
    ) -> ShellLinks.Route {
        links.route(URL(string: address)!, on: page, from: source ?? yak, trigger: trigger)
    }

    @Test func aPageOfThisYakStays() {
        #expect(route("https://yak.example.test/threads/abc") == .stay)
        #expect(route("https://YAK.example.test:443/threads/abc", .automatic) == .stay)
    }

    @Test func aPageThatAsksForItsOwnWindowOpensOverTheYak() {
        #expect(route("https://yak.example.test/files/x/raw", .newWindow) == .over)
        #expect(route("https://yak.example.test/files/y", on: .over, .newWindow) == .stay)
    }

    @Test(arguments: [ShellLinks.Trigger.tap, .automatic, .newWindow])
    func aPreviewOpensOverTheYak(_ trigger: ShellLinks.Trigger) {
        #expect(route(preview.absoluteString, trigger) == .over)
        #expect(route("https://a.b.preview.example.test/", on: .over, from: preview, trigger) == .stay)
    }

    @Test func theSignInOfAPreviewGoesThereAndBackInItsOwnScreen() {
        #expect(route("https://yak.example.test/preview/sign-in", on: .over, from: preview, .automatic) == .stay)
        #expect(route(preview.absoluteString, on: .over, .automatic) == .stay)
    }

    @Test func aLinkToTheYakInAPreviewReturnsToTheYak() {
        #expect(route("https://yak.example.test/threads/abc", on: .over, from: preview) == .yak)
    }

    @Test func aScriptOfAPreviewOpensNeitherTheYakNorAnotherApp() {
        #expect(route("https://yak.example.test/settings", on: .over, from: preview, .newWindow) == .ignore)
        #expect(route("https://other.example.org/", on: .over, from: preview, .automatic) == .ignore)
    }

    @Test(arguments: [
        "https://preview.example.test/", "https://preview.example.test.evil.test/", "https://evilpreview.example.test/",
        "https://other.example.test/", "http://branch-1.preview.example.test/", "http://yak.example.test/",
        "https://yak.example.test:8443/", "https://someone@yak.example.test/", "mailto:a@example.test",
        "tel:+4512345678",
    ])
    func everythingElseOpensInAnotherApp(_ address: String) {
        #expect(route(address) == .otherApp)
        #expect(route(address, .newWindow) == .otherApp)
    }

    @Test(arguments: [
        "javascript:alert(1)", "file:///etc/passwd", "shortcuts://run", "about:blank", "data:text/html,x",
    ])
    func anUnknownSchemeOpensNothing(_ address: String) {
        #expect(route(address) == .ignore)
    }

    @Test func aYakWithoutPreviewsHasNone() {
        for suffix in [nil, "", " . "] {
            let links = ShellLinks(instanceURL: yak, previewHostSuffix: suffix)
            #expect(links.route(preview, on: .yak, from: yak, trigger: .tap) == .otherApp)
        }
    }

    @Test func aFrameShowsWebPagesOnly() {
        #expect(ShellLinks.allowsFrame(URL(string: "about:srcdoc")!))
        #expect(ShellLinks.allowsFrame(URL(string: "https://anything.example.test/")!))
        #expect(!ShellLinks.allowsFrame(URL(string: "tel:123")!))
    }
}
