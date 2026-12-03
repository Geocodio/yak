import XCTest

/// Every state of the Deployments and PR reviews entries and their frame, shot and audited: the drawer with its tiles,
/// each page, a page inside one, and the loading, slow, error, offline, signed-out, refused and update states.
@MainActor final class WebPagesWalkthroughTests: WalkthroughCase {
    private func element(_ identifier: String) -> XCUIElement { app.descendants(matching: .any)[identifier] }

    private func launch(_ scenario: String, extraArguments: [String] = []) throws {
        try start(scenario, paired: true, extraArguments: extraArguments)
        // A cold start with no thread shows the new thread screen, the drawer being one tap away.
        _ = app.otherElements["drawer"].waitForExistence(timeout: 10)
        if !app.buttons["drawer.account"].isHittable, app.buttons["threads.button"].exists {
            app.buttons["threads.button"].tap()
        }
        XCTAssertTrue(element("drawer.tile.observations").waitForExistence(timeout: Wait.firstLoad))
    }

    private func open(_ tile: String) {
        XCTAssertTrue(element("drawer.tile.\(tile)").waitForExistence(timeout: Wait.appear))
        element("drawer.tile.\(tile)").tap()
    }

    private func waitForPage(_ text: String) {
        XCTAssertTrue(app.webViews.staticTexts[text].firstMatch.waitForExistence(timeout: Wait.firstLoad))
    }

    func testDrawerWithTiles() throws {
        // At the largest text size the three tiles stack and a list would run under the bottom bar, so that run shows
        // the drawer over an empty list.
        let isLargest = environment["YAK_TEXT_SIZE"] == "largest"
        try launch(isLargest ? "pages-quiet" : "pages-basic")
        if isLargest {
            XCTAssertTrue(element("drawer.tile.pr-reviews").isHittable)
        } else {
            XCTAssertTrue(element("drawer.row.thread:d0e515ef").waitForExistence(timeout: Wait.firstLoad))
        }
        try shoot("pages-drawer")
    }

    func testDeploymentsAndItsDetail() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        try shoot("pages-deployments")
        app.webViews.links["Open the deployment Retry failed rows"].firstMatch.tap()
        waitForPage("Retry failed rows deployment")
        try shoot("pages-deployment-detail")
    }

    func testPRReviews() throws {
        try launch("pages-basic")
        open("pr-reviews")
        waitForPage("PR reviews")
        try shoot("pages-pr-reviews")
    }

    func testLoadingAndSlow() throws {
        try launch("pages-slow", extraArguments: ["-yakTestWebPageFailAfter", "600"])
        open("deployments")
        XCTAssertTrue(element("webPage.loading").waitForExistence(timeout: Wait.appear))
        try shoot("pages-loading")
        XCTAssertTrue(element("webPage.slow").waitForExistence(timeout: Wait.appear))
        try shoot("pages-slow")
        try stub.post("embed/release", "")
    }

    func testError() throws {
        try launch("pages-failed")
        open("deployments")
        XCTAssertTrue(element("webPage.error").waitForExistence(timeout: Wait.firstLoad))
        try shoot("pages-error")
    }

    func testOffline() throws {
        try launch("pages-basic")
        try stub.setOnline(false)
        open("deployments")
        XCTAssertTrue(element("webPage.offline").waitForExistence(timeout: Wait.firstLoad))
        try shoot("pages-offline")
        try stub.setOnline(true)
    }

    func testUpdateNeeded() throws {
        try launch("pages-unknown")
        open("deployments")
        XCTAssertTrue(element("webPage.updateNeeded").waitForExistence(timeout: Wait.firstLoad))
        try shoot("pages-update-needed")
    }

    func testSignedOut() throws {
        try launch("pages-signed-out")
        open("deployments")
        XCTAssertTrue(element("webPage.signedOut").waitForExistence(timeout: Wait.firstLoad))
        try shoot("pages-signed-out")
    }

    func testRefused() throws {
        try launch("pages-refused")
        open("pr-reviews")
        XCTAssertTrue(element("webPage.refused").waitForExistence(timeout: Wait.firstLoad))
        try shoot("pages-refused")
    }
}
