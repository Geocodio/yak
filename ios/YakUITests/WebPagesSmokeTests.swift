import XCTest

/// The Deployments and PR reviews entries of the drawer and the frame that shows those two web pages, against the
/// stub's `pages-` scenarios. The stub serves test pages that speak the script bridge; they are not the real pages.
@MainActor final class WebPagesSmokeTests: XCTestCase {
    private var stub: StubControl!
    private let app = XCUIApplication()

    override func setUp() async throws {
        continueAfterFailure = false
        stub = try StubControl()
        XCUIDevice.shared.orientation = .portrait
    }

    private func element(_ identifier: String) -> XCUIElement { app.descendants(matching: .any)[identifier] }

    private func launch(_ scenario: String, extraArguments: [String] = []) throws {
        try stub.play(scenario)
        app.launchArguments = ["-yakTestInstance", stub.url, "-yakTestToken", "stub-token"] + extraArguments
        app.launchRetryingOnce()
        if !app.otherElements["drawer"].waitForExistence(timeout: 10) { app.buttons["threads.button"].tap() }
        XCTAssertTrue(element("drawer.tile.observations").waitForExistence(timeout: Wait.firstLoad))
    }

    private func open(_ tile: String) {
        let button = element("drawer.tile.\(tile)")
        XCTAssertTrue(button.waitForExistence(timeout: Wait.appear))
        button.tap()
    }

    private func waitForTitle(_ text: String) {
        let shown = NSPredicate(format: "label == %@ OR value BEGINSWITH %@", text, text)
        wait(
            for: [XCTNSPredicateExpectation(predicate: shown, object: element("webPage.title"))],
            timeout: Wait.firstLoad)
    }

    private func waitForPage(_ text: String) {
        XCTAssertTrue(
            app.webViews.staticTexts[text].firstMatch.waitForExistence(timeout: Wait.firstLoad), "no page text \(text)")
    }

    private func embedState() throws -> String { try stub.get("embed/state") }

    // MARK: Tiles

    func testTheTilesShowInOneRowOfEqualWidthWhenTheServerOffersThePages() throws {
        try launch("pages-basic")
        let tiles = ["observations", "deployments", "pr-reviews"].map { element("drawer.tile.\($0)") }
        for tile in tiles { XCTAssertTrue(tile.waitForExistence(timeout: Wait.appear)) }
        XCTAssertEqual(Set(tiles.map { $0.frame.minY.rounded() }).count, 1, "the tiles are not in one row")
        XCTAssertEqual(Set(tiles.map { $0.frame.width.rounded() }).count, 1, "the tiles are not equal")
        XCTAssertEqual(tiles[1].label, "Deployments")
        XCTAssertEqual(tiles[2].label, "PR reviews")
        XCTAssertGreaterThanOrEqual(tiles[1].frame.height, 44)
        XCTAssertTrue(element("drawer.row.thread:d0e515ef").waitForExistence(timeout: Wait.firstLoad))
        try audit()
    }

    func testTheTilesAreNotThereWhenTheServerOffersNoPages() throws {
        try launch("pages-none")
        XCTAssertTrue(element("drawer.row.thread:d0e515ef").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertFalse(element("drawer.tile.deployments").exists)
        XCTAssertFalse(element("drawer.tile.pr-reviews").exists)
        XCTAssertTrue(element("drawer.tile.observations").exists)
    }

    // MARK: Pages

    func testEachTileOpensItsPageWithTheTitleAndBackReturnsToTheDrawer() throws {
        try launch("pages-basic")
        open("deployments")
        waitForTitle("Deployments")
        waitForPage("Deployments")
        XCTAssertTrue(app.webViews["webPage.page"].exists)
        XCTAssertEqual(element("webPage.back").label, "Threads")
        try audit()
        element("webPage.back").tap()
        XCTAssertTrue(app.otherElements["drawer"].waitForExistence(timeout: Wait.appear))
        open("pr-reviews")
        waitForTitle("PR reviews")
        waitForPage("PR reviews")
        XCTAssertTrue(try embedState().contains("mints=2 redeems=2"))
    }

    func testAThreadLinkOpensTheNativeThread() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open the thread of this deployment"].firstMatch.tap()
        XCTAssertTrue(app.staticTexts["Stub conversation d0e515ef"].waitForExistence(timeout: Wait.firstLoad))
        XCTAssertFalse(element("webPage.frame").exists)
    }

    func testALinkInTheSameAreaStaysInTheFrameAndBackStepsWithinIt() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open the deployment Retry failed rows"].firstMatch.tap()
        waitForTitle("Retry failed rows deployment")
        XCTAssertEqual(element("webPage.back").label, "Back")
        try audit()
        element("webPage.back").tap()
        waitForTitle("Deployments")
        XCTAssertTrue(element("webPage.frame").exists)
        XCTAssertEqual(element("webPage.back").label, "Threads")
    }

    func testALinkToTheOtherAreaStaysInTheFrame() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open the review of example/web #2301"].firstMatch.tap()
        waitForTitle("example/web #2301")
        XCTAssertTrue(element("webPage.frame").exists)
    }

    /// A deployment that is gone, opened from the list: the response is cancelled, the web view stays on the list, and Back
    /// returns to the list without closing the frame.
    func testAGonePageSaysSoAndBackReturnsToTheListThatIsStillShown() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open a deployment that is gone"].firstMatch.tap()
        XCTAssertTrue(element("webPage.notFound").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["Page not found"].exists)
        // The list is what the header still names, and Back is a step back, not a way out of the frame.
        waitForTitle("Deployments")
        try audit()
        element("webPage.back").tap()
        XCTAssertTrue(element("webPage.notFound").waitForNonExistence(timeout: Wait.appear))
        waitForPage("Deployments")
        XCTAssertTrue(element("webPage.frame").exists)
        XCTAssertFalse(app.otherElements["drawer"].isHittable)
        // The same page works on: its links still open pages.
        app.webViews.links["Open the deployment Retry failed rows"].firstMatch.tap()
        waitForTitle("Retry failed rows deployment")
    }

    func testAnOutsideLinkOpensTheBrowserSheet() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open the documentation"].firstMatch.tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertTrue(sheet.wait(for: .runningForeground, timeout: Wait.appear))
    }

    func testALinkMessageOfThePageOpensTheBrowserSheet() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.buttons["Post a link message"].firstMatch.tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertTrue(sheet.wait(for: .runningForeground, timeout: Wait.appear))
    }

    /// The web app's own address of a page is never loaded with the embed session: it opens in the frame through its
    /// embed path.
    func testAWebAddressOfAPageOpensInTheFrameThroughItsEmbedPath() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.links["Open the deployment by its web address"].firstMatch.tap()
        waitForTitle("Retry failed rows deployment")
        waitForPage("/app/embed/deployments/a1B2c3D4")
        XCTAssertTrue(try embedState().contains("loads=2"))
    }

    func testTheOpenInBrowserButtonOpensThePageOnTheWeb() throws {
        try launch("pages-basic")
        open("pr-reviews")
        waitForPage("PR reviews")
        element("webPage.openInBrowser").tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertTrue(sheet.wait(for: .runningForeground, timeout: Wait.appear))
    }

    func testAnExpiredSessionRenewsItselfOnce() throws {
        try launch("pages-basic")
        open("deployments")
        waitForPage("Deployments")
        app.webViews.buttons["Expire the session"].firstMatch.tap()
        let renewed = NSPredicate { _, _ in ((try? self.embedState()) ?? "").contains("mints=2 redeems=2") }
        wait(for: [XCTNSPredicateExpectation(predicate: renewed, object: nil)], timeout: Wait.appear)
        waitForPage("Deployments")
        XCTAssertFalse(element("webPage.signedOut").exists)
    }

    // MARK: States

    func testAFailingPageSaysSoAndRetryLoadsAgain() throws {
        try launch("pages-failed")
        open("deployments")
        XCTAssertTrue(element("webPage.error").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["Could not open Deployments"].exists)
        XCTAssertTrue(app.staticTexts["Yak did not answer. Check the connection and try again."].exists)
        XCTAssertFalse(app.webViews["webPage.page"].isHittable)
        try audit()
        element("webPage.retry").tap()
        let loadedAgain = NSPredicate { _, _ in ((try? self.embedState()) ?? "").contains("mints=2") }
        wait(for: [XCTNSPredicateExpectation(predicate: loadedAgain, object: nil)], timeout: Wait.appear)
        XCTAssertTrue(element("webPage.error").waitForExistence(timeout: Wait.firstLoad))
    }

    func testOfflineSaysSoAndTheReturnOfTheConnectionLoadsThePage() throws {
        try launch("pages-basic")
        try stub.setOnline(false)
        open("deployments")
        XCTAssertTrue(element("webPage.offline").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["You are offline"].exists)
        XCTAssertTrue(app.staticTexts["Deployments load when the connection returns."].exists)
        try audit()
        try stub.setOnline(true)
        waitForPage("Deployments")
        XCTAssertFalse(element("webPage.offline").exists)
    }

    func testAPageThatKeepsRefusingTheSessionSaysThePersonIsSignedOut() throws {
        try launch("pages-signed-out")
        open("deployments")
        XCTAssertTrue(element("webPage.signedOut").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["You are signed out"].exists)
        // One fresh hand-off was tried, and no more.
        XCTAssertTrue(try embedState().contains("mints=2 redeems=2"))
        try audit()
    }

    func testARefusedPageShowsASentenceNotABlankPage() throws {
        try launch("pages-refused")
        open("pr-reviews")
        XCTAssertTrue(element("webPage.refused").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["No access to PR reviews"].exists)
        XCTAssertTrue(app.staticTexts["Yak did not let your account open PR reviews."].exists)
        try audit()
    }

    func testAPageTheServerDoesNotKnowAsksForAnUpdateAndOffersTheBrowser() throws {
        try launch("pages-unknown")
        open("deployments")
        XCTAssertTrue(element("webPage.updateNeeded").waitForExistence(timeout: Wait.firstLoad))
        XCTAssertTrue(app.staticTexts["Update needed"].exists)
        try audit()
        element("webPage.updateOpenInBrowser").tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertTrue(sheet.wait(for: .runningForeground, timeout: Wait.appear))
    }

    func testASlowPageShowsTheSlowStateThenThePageOnceTheServerAnswers() throws {
        // The page may wait as long as the test needs: the audit of the slow state cannot race the timeout.
        try launch("pages-slow", extraArguments: ["-yakTestWebPageFailAfter", "600"])
        open("deployments")
        XCTAssertTrue(element("webPage.loading").waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(element("webPage.slow").waitForExistence(timeout: Wait.appear))
        try audit()
        try stub.post("embed/release", "")
        waitForPage("Deployments")
        XCTAssertFalse(element("webPage.slow").exists)
    }

    // MARK: Settings

    func testSettingsKeepsOnlyTheSetupRunsLink() throws {
        try launch("pages-basic")
        element("drawer.account").tap()
        XCTAssertTrue(app.navigationBars["Settings"].waitForExistence(timeout: Wait.appear))
        // PR reviews has its tile in the drawer; the setup runs row is the only way to that page.
        XCTAssertFalse(element("settings.web.reviews").exists)
        // The list is lazy: the row is made once it scrolls into view.
        var scrolls = 0
        while !element("settings.web.setup").exists, scrolls < 8 {
            app.swipeUp()
            scrolls += 1
        }
        XCTAssertTrue(element("settings.web.setup").exists)
        XCTAssertTrue(app.staticTexts["On the web"].exists)
    }

    private func audit() throws {
        try auditTwice(app) { [app] in
            let auditBars = AuditRules.Bars(app)
            // What the web page itself draws is the page's, not ours to restyle.
            let page = AuditRules.Page(app)
            return { issue in
                if AuditRules.isInsidePage(issue, page: page) { return true }
                if AuditRules.isContrastOfAnElementOffScreen(issue, bars: auditBars) { return true }
                if AuditRules.isContrastOfTextBehindABar(issue, bars: auditBars) { return true }
                return false
            }
        }
    }
}
