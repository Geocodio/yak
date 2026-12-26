import Testing

@testable import YakKit

struct ShellMessageTests {
    @Test func eachMessageOfTheWebAppIsKnown() {
        #expect(ShellMessage(["type": "openSettings"]) == .openSettings)
        #expect(ShellMessage(["type": "closeWindow"]) == .closeWindow)
        #expect(
            ShellMessage(["type": "openPane", "threadId": "abc12345", "pane": "files"])
                == .openPane(threadID: "abc12345", pane: "files"))
        #expect(ShellMessage(["type": "openInMain", "path": "/threads/new"]) == .openInMain(path: "/threads/new"))
    }

    @Test func anythingElseIsIgnored() {
        #expect(ShellMessage("openSettings") == nil)
        #expect(ShellMessage(["type": "somethingNew"]) == nil)
        #expect(ShellMessage(["type": "openPane", "pane": "files"]) == nil)
        #expect(ShellMessage(["type": "openInMain", "path": 7]) == nil)
    }
}
