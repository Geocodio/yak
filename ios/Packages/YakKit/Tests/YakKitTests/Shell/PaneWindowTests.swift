import Foundation
import Testing

@testable import YakKit

struct PaneWindowTests {
    private let yak = UUID()

    @Test func aWindowOpensItsPaneOnItsThread() throws {
        let window = try #require(PaneWindow(yak: yak, threadID: "abc12345", pane: "preview"))
        #expect(window.path == "/threads/abc12345#panel=preview")
        #expect(window.windowName == "yak-pane:preview")
    }

    @Test(arguments: [
        ("../login", "preview"), ("", "preview"), ("abc12345", ""), ("abc12345", "x';alert(1)//"),
        ("abc12345", "Preview"), ("abc12345", "thread:abc12345"), ("abc12345", String(repeating: "a", count: 21)),
    ])
    func whatCannotBeAThreadOrAPaneOpensNoWindow(_ thread: String, _ pane: String) {
        #expect(PaneWindow(yak: yak, threadID: thread, pane: pane) == nil)
    }

    @Test func aWindowComesBackAfterARestartAndABrokenOneDoesNot() throws {
        let window = try #require(PaneWindow(yak: yak, threadID: "abc12345", pane: "files"))
        #expect(try JSONDecoder().decode(PaneWindow.self, from: JSONEncoder().encode(window)) == window)
        let broken = Data(#"{"yak":"\#(yak)","threadID":"abc12345","pane":"';x"}"#.utf8)
        #expect(throws: DecodingError.self) { try JSONDecoder().decode(PaneWindow.self, from: broken) }
    }
}
