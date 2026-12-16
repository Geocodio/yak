import Testing

@testable import YakKit

@Suite struct PlainPathTests {
    @Test(arguments: ["/", "/threads/abc", "/settings/claude-accounts?tab=1#top"])
    func aPlainPathPasses(_ path: String) {
        #expect(PlainPath.isAcceptable(path))
    }

    @Test(arguments: [
        "", "threads", "//example.test/x", "/a\\b", "/a\u{0}b", "/a\nb", "/a\u{7f}b", "/a\u{85}b",
        "https://example.test/",
    ])
    func anythingElseFails(_ path: String) {
        #expect(!PlainPath.isAcceptable(path))
    }

    @Test func theLengthLimitCountsBytes() {
        #expect(PlainPath.isAcceptable("/" + String(repeating: "a", count: 9), maximumLength: 10))
        #expect(!PlainPath.isAcceptable("/" + String(repeating: "a", count: 10), maximumLength: 10))
        #expect(!PlainPath.isAcceptable("/" + String(repeating: "\u{e9}", count: 5), maximumLength: 10))
    }
}
