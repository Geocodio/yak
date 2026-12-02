import XCTest

/// The pull request chip and the context ring in every state, one screenshot each in `$YAK_SHOT_DIR`. Run it with
/// `bundle exec fastlane walkthrough only:ContextRingWalkthroughTests/<test>`; the smoke tests hold the audits of the
/// sheet, and the thread screens here are audited with the thread helper.
@MainActor final class ContextRingWalkthroughTests: WalkthroughCase {
    private func open(_ scenario: String, waiting identifier: String) throws {
        try start(scenario, paired: true)
        if !app.otherElements["drawer"].waitForExistence(timeout: Wait.appear) { app.buttons["threads.button"].tap() }
        let row = app.descendants(matching: .any)["drawer.row.thread:d0e515ef"]
        XCTAssertTrue(row.waitForExistence(timeout: Wait.firstLoad))
        row.tap()
        XCTAssertTrue(element(identifier).waitForExistence(timeout: Wait.firstLoad))
        // The conversation loads behind the bar; the audit reads the screen once it is still.
        AuditRules.waitUntilStill(app)
    }

    private func element(_ identifier: String) -> XCUIElement { app.descendants(matching: .any)[identifier] }

    private func openSheet() {
        element("composer.context").tap()
        XCTAssertTrue(element("context.title").firstMatch.waitForExistence(timeout: Wait.appear))
    }

    private func wait(_ predicate: String, _ element: XCUIElement) {
        wait(
            for: [XCTNSPredicateExpectation(predicate: NSPredicate(format: predicate), object: element)],
            timeout: Wait.appear)
    }

    // MARK: Chip

    func testChipOpen() throws {
        try open("pr-open", waiting: "thread.pullRequestChip")
        try shootThread("pr-chip-open")
    }

    func testChipDraft() throws {
        try open("pr-draft", waiting: "thread.pullRequestChip")
        try shoot("pr-chip-draft", audits: false)
    }

    func testChipMerged() throws {
        try open("pr-merged", waiting: "thread.pullRequestChip")
        try shoot("pr-chip-merged", audits: false)
    }

    func testChipClosed() throws {
        try open("pr-closed", waiting: "thread.pullRequestChip")
        try shoot("pr-chip-closed", audits: false)
    }

    func testChipFailing() throws {
        try open("pr-failing", waiting: "thread.pullRequestChip")
        try shootThread("pr-chip-failing")
    }

    func testChipUnknownState() throws {
        try open("pr-unknown", waiting: "thread.pullRequestChip")
        try shoot("pr-chip-unknown", audits: false)
    }

    func testChipSeveral() throws {
        try open("pr-several", waiting: "thread.pullRequestChip")
        try shootThread("pr-chip-several")
    }

    func testChipSeveralOverview() throws {
        try open("pr-several", waiting: "thread.pullRequestChip")
        element("thread.pullRequestChip").tap()
        XCTAssertTrue(element("overview.pullRequest.0").waitForExistence(timeout: Wait.appear))
        try shoot("pr-chip-several-overview", audits: false)
    }

    func testChipLongNames() throws {
        try open("pr-long", waiting: "thread.pullRequestChip")
        try shootThread("pr-chip-long")
    }

    func testChipNone() throws {
        try start("paired", paired: true)
        if !app.otherElements["drawer"].waitForExistence(timeout: Wait.appear) { app.buttons["threads.button"].tap() }
        let row = app.descendants(matching: .any)["drawer.row.thread:d0e515ef"]
        XCTAssertTrue(row.waitForExistence(timeout: Wait.firstLoad))
        row.tap()
        XCTAssertTrue(app.textFields["composer.field"].waitForExistence(timeout: Wait.firstLoad))
        try shoot("pr-chip-none", audits: false)
    }

    // MARK: Ring

    func testRingLow() throws {
        try open("ring-low", waiting: "composer.context")
        try shootThread("ring-low")
    }

    func testRingHigh() throws {
        try open("ring-high", waiting: "composer.context")
        try shootThread("ring-high")
    }

    func testRingNearlyFull() throws {
        try open("ring-nearly", waiting: "composer.context")
        try shootThread("ring-nearly")
    }

    func testRingDuringATurn() throws {
        try open("ring-turn", waiting: "composer.context")
        try shootThread("ring-turn")
    }

    // MARK: Sheet

    func testSheet() throws {
        try open("ring-high", waiting: "composer.context")
        openSheet()
        try shoot("sheet-context", audits: false)
    }

    func testSheetWithSteps() throws {
        try open("ring-turn", waiting: "composer.context")
        openSheet()
        XCTAssertTrue(app.buttons["context.steps.add"].waitForExistence(timeout: Wait.appear))
        try shoot("sheet-steps", audits: false)
    }

    func testSheetAdding() throws {
        try open("ring-turn", waiting: "composer.context")
        openSheet()
        try stub.post("context/mode", "slow")
        app.buttons["context.steps.add"].tap()
        wait("label == 'Adding steps'", app.buttons["context.steps.add"])
        try shoot("sheet-adding", audits: false)
        try stub.post("context/release", "go")
    }

    func testSheetFailure() throws {
        try open("ring-turn", waiting: "composer.context")
        openSheet()
        try stub.post("context/mode", "fail")
        app.buttons["context.steps.add"].tap()
        XCTAssertTrue(element("context.steps.failure").waitForExistence(timeout: Wait.appear))
        try shoot("sheet-failure", audits: false)
    }

    func testSheetOffline() throws {
        try open("ring-turn", waiting: "composer.context")
        openSheet()
        try stub.setOnline(false)
        XCTAssertTrue(element("context.steps.offline").waitForExistence(timeout: Wait.appear))
        try shoot("sheet-offline", audits: false)
    }

    func testSheetViewer() throws {
        try open("ring-viewer-turn", waiting: "composer.context")
        openSheet()
        try shoot("sheet-viewer", audits: false)
    }

    func testSheetPersonStartedTurn() throws {
        try open("ring-turn-user", waiting: "composer.context")
        openSheet()
        try shoot("sheet-user-turn", audits: false)
    }
}
