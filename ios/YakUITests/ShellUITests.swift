import XCTest

/// What only the whole app can show: the web view, its cookies, links that leave it, and iOS opening the app.
@MainActor
final class ShellUITests: XCTestCase {
    private var yak: TestYak!
    private var app: XCUIApplication!

    override func setUp() async throws {
        continueAfterFailure = false
        yak = try TestYak()
        app = XCUIApplication()
    }

    override func tearDown() async throws {
        app.terminate()
        yak.stop()
    }

    private func launch(paired: Bool = true) {
        app.launchEnvironment["YAK_TEST_YAKS"] =
            paired ? "Example Yak|\(yak.address)|token\nOther Yak|https://yak.test|other" : ""
        app.launchEnvironment["YAK_TEST_SERVER"] = yak.address
        app.launch()
    }

    private func expectPage(_ path: String, file: StaticString = #filePath, line: UInt = #line) {
        XCTAssertTrue(
            app.webViews.staticTexts["Page \(path)"].waitForExistence(timeout: 30), "Page \(path) does not show",
            file: file, line: line)
    }

    func testSignsInAndSignsInAgainOnThePageThePersonWanted() {
        launch()
        expectPage("/")
        yak.endSession()
        app.webViews.links["Open the thread"].tap()
        // A session that ends right after a sign-in could end after every sign-in, so the app asks before the next one.
        let tryAgain = app.buttons["Try again"]
        XCTAssertTrue(tryAgain.waitForExistence(timeout: 30))
        tryAgain.tap()
        expectPage("/threads/abc12345")
        XCTAssertFalse(app.webViews.staticTexts["Login page"].exists)
    }

    func testAPairingLinkAsksFirstAndThenShowsTheYak() throws {
        launch(paired: false)
        XCTAssertTrue(app.buttons["Scan a code"].waitForExistence(timeout: 30))
        app.open(try XCTUnwrap(URL(string: "yak://pair?url=https://yak.test&code=ABCD1234")))
        let pair = app.buttons["Pair with yak.test"]
        XCTAssertTrue(pair.waitForExistence(timeout: 30))
        XCTAssertTrue(app.staticTexts["Example Yak"].exists)
        pair.tap()
        // Only the API of `yak.test` answers, so the app says that its pages do not.
        XCTAssertTrue(app.staticTexts["Example Yak does not answer"].waitForExistence(timeout: 30))
        app.buttons["shell.settings"].tap()
        XCTAssertTrue(app.descendants(matching: .any)["settings.yak.yak.test"].waitForExistence(timeout: 30))
    }

    func testALinkFromOutsideOpensTheYakItNames() throws {
        launch()
        expectPage("/")
        app.open(try XCTUnwrap(URL(string: "yak://thread?instance=https://yak.test&id=abc12345")))
        // Pages of `yak.test` never load, so its name in the notice says that the app went there.
        XCTAssertTrue(app.staticTexts["Other Yak does not answer"].waitForExistence(timeout: 30))
    }

    func testAPreviewOpensOverTheYakAndAnotherSiteInSafari() {
        launch()
        expectPage("/")
        app.webViews.links["Open the preview"].tap()
        let done = app.buttons["over.done"]
        XCTAssertTrue(done.waitForExistence(timeout: 30))
        // iOS refuses this host without https, so the notice names the preview that the screen tried to load.
        XCTAssertTrue(app.staticTexts["branch.localhost does not answer"].waitForExistence(timeout: 30))
        done.tap()
        XCTAssertTrue(done.waitForNonExistence(timeout: 30))
        expectPage("/")
        app.webViews.links["Open another site"].tap()
        XCTAssertTrue(
            XCUIApplication(bundleIdentifier: "com.apple.mobilesafari").wait(for: .runningForeground, timeout: 30))
    }

    func testAFramedPageLeavesTheAppOnlyAfterATouch() {
        launch()
        expectPage("/")
        app.webViews.links["Open the framed page"].tap()
        XCTAssertTrue(app.webViews.staticTexts["Clicked by a script"].waitForExistence(timeout: 30))
        XCTAssertEqual(app.state, .runningForeground)
        expectPage("/framed")
        app.webViews.buttons["Ask"].tap()
        XCTAssertTrue(app.alerts["Embedded page"].waitForExistence(timeout: 30))
        app.alerts.buttons["OK"].tap()
        app.webViews.links["Framed link"].tap()
        XCTAssertTrue(
            XCUIApplication(bundleIdentifier: "com.apple.mobilesafari").wait(for: .runningForeground, timeout: 30))
    }

    func testATappedLinkLeavesTheAppAlsoAfterASlowRedirect() {
        launch()
        expectPage("/")
        app.webViews.links["Open the framed link"].tap()
        let link = app.webViews.links["Slow link"]
        XCTAssertTrue(link.waitForExistence(timeout: 30))
        link.tap()
        XCTAssertTrue(
            XCUIApplication(bundleIdentifier: "com.apple.mobilesafari").wait(for: .runningForeground, timeout: 30))
    }

    func testATapWithinThePageGivesALaterScriptNothing() {
        launch()
        expectPage("/")
        app.webViews.links["Open the framed anchor"].tap()
        let anchor = app.webViews.links["Anchor"]
        XCTAssertTrue(anchor.waitForExistence(timeout: 30))
        anchor.tap()
        XCTAssertTrue(app.webViews.staticTexts["Clicked by a script"].waitForExistence(timeout: 30))
        XCTAssertFalse(
            XCUIApplication(bundleIdentifier: "com.apple.mobilesafari").wait(for: .runningForeground, timeout: 8))
        expectPage("/framed-anchor")
    }

    func testThePageOpensTheSettingsAndARemovedYakMakesRoomForTheNext() {
        launch()
        expectPage("/")
        app.webViews.buttons["App settings"].tap()
        let remove = app.buttons["settings.removeActive"]
        XCTAssertTrue(remove.waitForExistence(timeout: 30))
        remove.tap()
        app.buttons["Remove"].firstMatch.tap()
        XCTAssertTrue(app.staticTexts["Other Yak does not answer"].waitForExistence(timeout: 30))
    }
}
