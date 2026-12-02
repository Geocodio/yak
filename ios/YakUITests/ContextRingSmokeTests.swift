import XCTest

/// The pull request chip on the header's second line and the context ring at the end of the message field, against
/// the stub's `pr-*` and `ring-*` scenarios.
@MainActor final class ContextRingSmokeTests: XCTestCase {
    private var stub: StubControl!
    private let app = XCUIApplication()

    override func setUp() async throws {
        continueAfterFailure = false
        stub = try StubControl()
        XCUIDevice.shared.orientation = .portrait
    }

    private func open(_ scenario: String, contentSize: String? = nil) throws {
        try stub.play(scenario)
        app.launchArguments = ["-yakTestInstance", stub.url, "-yakTestToken", "stub-token"]
        if let contentSize { app.launchArguments += ["-UIPreferredContentSizeCategoryName", contentSize] }
        app.launchRetryingOnce()
        if !app.otherElements["drawer"].waitForExistence(timeout: 10) { app.buttons["threads.button"].tap() }
        let row = app.descendants(matching: .any)["drawer.row.thread:d0e515ef"]
        XCTAssertTrue(row.waitForExistence(timeout: Wait.firstLoad))
        row.tap()
        XCTAssertTrue(app.descendants(matching: .any)["thread.title"].waitForExistence(timeout: Wait.appear))
    }

    private func element(_ identifier: String) -> XCUIElement { app.descendants(matching: .any)[identifier] }
    private var chip: XCUIElement { element("thread.pullRequestChip") }
    private var ring: XCUIElement { element("composer.context") }

    private func waitFor(_ predicate: String, _ element: XCUIElement, _ message: String = "") {
        let expectation = XCTNSPredicateExpectation(predicate: NSPredicate(format: predicate), object: element)
        XCTAssertEqual(XCTWaiter().wait(for: [expectation], timeout: Wait.appear), .completed, message)
    }

    private func waitForLabel(_ label: String, _ element: XCUIElement) {
        waitFor("label == %@".replacingOccurrences(of: "%@", with: "'\(label)'"), element, "the label is not \(label)")
    }

    /// The sheet is pulled to its large size, where the audit judges all of it.
    private func openSheet(large: Bool = false) {
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        ring.tap()
        XCTAssertTrue(element("context.title").firstMatch.waitForExistence(timeout: Wait.appear))
        if large {
            let top = app.windows.firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.05))
            element("context.title").firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.02))
                .press(forDuration: 0.1, thenDragTo: top)
            AuditRules.waitUntilStill(app)
        }
    }

    private func auditSheet() throws {
        try auditThreadScreen(app)
    }

    // MARK: The chip

    func testTheOpenChipSaysNumberAndStateAndPassesTheAudit() throws {
        try open("pr-open")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(chip.label, "Pull request 2301, open")
        XCTAssertGreaterThanOrEqual(chip.frame.height, 20)
        XCTAssertGreaterThan(chip.frame.minY, element("thread.title").frame.minY)
        try auditThreadScreen(app)
    }

    func testEveryStateHasItsOwnWords() throws {
        for (scenario, label) in [
            ("pr-draft", "Pull request 2301, draft"), ("pr-merged", "Pull request 2301, merged"),
            ("pr-closed", "Pull request 2301, closed"), ("pr-failing", "Pull request 2301, open, checks failing"),
            ("pr-unknown", "Pull request 2301, queued"),
        ] {
            try open(scenario)
            XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad), scenario)
            XCTAssertEqual(chip.label, label, scenario)
            app.terminate()
        }
    }

    func testAThreadWithoutAPullRequestHasNoChipAndNoRing() throws {
        try open("paired")
        XCTAssertTrue(app.textFields["composer.field"].waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(chip.exists)
        XCTAssertFalse(ring.exists)
    }

    func testALongRepositoryAndBranchKeepTheChipWhole() throws {
        try open("pr-long")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(chip.label, "Pull request 2301, open, checks failing")
        let window = app.windows.firstMatch.frame
        XCTAssertLessThanOrEqual(chip.frame.maxX, window.maxX)
        XCTAssertTrue(app.staticTexts["#2301"].exists, "the number is never cut")
        XCTAssertTrue(app.staticTexts["Checks failing"].exists)
        try auditThreadScreen(app)
    }

    /// A link the browser may not open is not a dead tap: the chip shows the Overview's list instead.
    func testAPullRequestWithAnUnsafeLinkOpensTheOverviewInstead() throws {
        try open("pr-unsafe")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        chip.tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertFalse(sheet.wait(for: .runningForeground, timeout: 3))
        XCTAssertTrue(element("overview").waitForExistence(timeout: Wait.appear))
    }

    func testOnePullRequestOpensTheBrowserSheet() throws {
        try open("pr-open")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        chip.tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertTrue(sheet.wait(for: .runningForeground, timeout: Wait.appear))
    }

    func testSeveralPullRequestsShowPlusNAndOpenTheOverviewList() throws {
        try open("pr-several")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(chip.label, "Pull request 2301, open, checks failing, plus 2 more pull requests")
        XCTAssertTrue(app.staticTexts["+2"].exists)
        chip.tap()
        let sheet = XCUIApplication(bundleIdentifier: "com.apple.SafariViewService")
        XCTAssertFalse(sheet.wait(for: .runningForeground, timeout: 3), "several pull requests open no browser")
        for index in 0..<3 {
            XCTAssertTrue(element("overview.pullRequest.\(index)").waitForExistence(timeout: Wait.appear))
        }
        XCTAssertEqual(element("overview.pullRequest.0").label, "#2301 Open, example/web")
    }

    func testTheTitleStillOpensTheOverviewWithAChip() throws {
        try open("pr-open")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        element("thread.title").tap()
        XCTAssertTrue(element("overview").waitForExistence(timeout: Wait.appear))
    }

    // MARK: The ring

    func testTheRingShowsThePercentBesideItAndOpensTheSheet() throws {
        try open("ring-low")
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(ring.label, "Context 31 percent full")
        XCTAssertTrue(ring.isEnabled)
        XCTAssertGreaterThanOrEqual(ring.frame.height, 44)
        try auditThreadScreen(app)
        openSheet(large: true)
        XCTAssertEqual(element("context.used").label, "Used, 62,000 of 200,000 (31%)")
        XCTAssertEqual(element("context.cacheRead").label, "Read from cache, 50,000")
        XCTAssertEqual(element("context.cacheCreation").label, "Added to cache, 10,094")
        XCTAssertEqual(element("context.input").label, "New input, 1,906")
        XCTAssertFalse(element("context.steps").exists, "no turn runs")
        try auditSheet()
    }

    func testTheCloseButtonDismissesTheSheet() throws {
        try open("ring-low")
        openSheet()
        let close = element("context.close")
        XCTAssertTrue(close.waitForExistence(timeout: Wait.appear))
        close.tap()
        waitFor("exists == false", element("context.title").firstMatch)
    }

    func testAHighContextShowsThePercentInAmber() throws {
        try open("ring-high")
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(ring.label, "Context 84 percent full")
        try auditThreadScreen(app)
    }

    func testANearlyFullContextSaysSoInWords() throws {
        try open("ring-nearly")
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(ring.label, "Context nearly full")
        try auditThreadScreen(app)
    }

    // MARK: The step limit

    func testTheSheetShowsTheTurnsStepsAndAddsThemWithOneRequest() throws {
        try open("ring-turn")
        openSheet(large: true)
        XCTAssertEqual(element("context.steps.taken").label, "Taken, 168 of 200")
        XCTAssertEqual(element("context.steps.limit").label, "Limit, 200")
        let add = app.buttons["context.steps.add"]
        XCTAssertTrue(add.exists)
        XCTAssertEqual(add.label, "Add 300 steps")
        try stub.setStepLimitMode("slow")
        add.tap()
        // While the request is held the button shows progress and cannot be pressed again.
        let adding = app.buttons["context.steps.add"]
        waitFor("label == 'Adding steps' AND isEnabled == false", adding)
        let requested = NSPredicate { _, _ in (try? self.stub.stepLimitRequests().count) == 1 }
        XCTAssertEqual(
            XCTWaiter().wait(for: [XCTNSPredicateExpectation(predicate: requested, object: nil)], timeout: Wait.appear),
            .completed)
        XCTAssertEqual(element("context.steps.limit").label, "Limit, 200", "the numbers wait for the answer")
        try stub.releaseStepLimit()
        let answered = NSPredicate { _, _ in self.stub.stepLimitAnswersSent() >= 1 }
        XCTAssertEqual(
            XCTWaiter().wait(for: [XCTNSPredicateExpectation(predicate: answered, object: nil)], timeout: Wait.appear),
            .completed)
        waitForLabel("Limit, 500", element("context.steps.limit"))
        waitForLabel("Taken, 168 of 500", element("context.steps.taken"))
        XCTAssertEqual(try stub.stepLimitRequests().count, 1)
        XCTAssertEqual(app.buttons["context.steps.add"].label, "Add 300 steps")
        XCTAssertFalse(element("context.steps.failure").exists)
    }

    /// A closed thread still shows what filled its context; the sheet has the numbers and no button.
    func testAClosedThreadShowsTheRingAndASheetWithoutAButton() throws {
        try open("ring-closed")
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(ring.label, "Context 84 percent full")
        openSheet(large: true)
        XCTAssertEqual(element("context.used").label, "Used, 168,420 of 200,000 (84%)")
        XCTAssertFalse(app.buttons["context.steps.add"].exists)
        try auditSheet()
    }

    /// The ring goes when its turn ends and nothing else was measured; the sheet stays and says so.
    func testTheSheetStaysWhenTheRingGoes() throws {
        try open("ring-steps-only")
        openSheet()
        XCTAssertTrue(app.buttons["context.steps.add"].waitForExistence(timeout: Wait.appear))
        try stub.endStepLimitTurn()
        // The next answer from the server carries no turn: the press is refused and the page is read again.
        app.buttons["context.steps.add"].tap()
        XCTAssertTrue(element("context.empty").waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(element("context.title").firstMatch.exists)
        waitFor("exists == false", ring)
    }

    func testTheAddingStatePassesTheAudit() throws {
        try open("ring-turn")
        openSheet(large: true)
        try stub.setStepLimitMode("slow")
        app.buttons["context.steps.add"].tap()
        waitFor("label == 'Adding steps'", app.buttons["context.steps.add"])
        try auditSheet()
        try stub.releaseStepLimit()
    }

    func testTheStepsPartPassesTheAudit() throws {
        try open("ring-turn")
        openSheet(large: true)
        XCTAssertTrue(app.buttons["context.steps.add"].waitForExistence(timeout: Wait.appear))
        try auditSheet()
    }

    func testAFailureSaysSoAndTryAgainAddsTheSteps() throws {
        try open("ring-turn")
        openSheet(large: true)
        try stub.setStepLimitMode("fail")
        app.buttons["context.steps.add"].tap()
        let failure = element("context.steps.failure")
        XCTAssertTrue(failure.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(failure.label, "Could not add steps. Try again.")
        XCTAssertEqual(app.buttons["context.steps.retry"].label, "Try again")
        try stub.setStepLimitMode("ok")
        app.buttons["context.steps.retry"].tap()
        waitFor("exists == false", failure)
        waitForLabel("Limit, 500", element("context.steps.limit"))
        XCTAssertEqual(try stub.stepLimitRequests().count, 2)
    }

    func testTheFailureStatePassesTheAudit() throws {
        try open("ring-turn")
        openSheet(large: true)
        try stub.setStepLimitMode("fail")
        app.buttons["context.steps.add"].tap()
        XCTAssertTrue(element("context.steps.failure").waitForExistence(timeout: Wait.appear))
        try auditSheet()
    }

    func testRateLimitedAsksForAMomentAndOffersTryAgain() throws {
        try open("ring-turn")
        openSheet(large: true)
        try stub.setStepLimitMode("limited")
        app.buttons["context.steps.add"].tap()
        let failure = element("context.steps.failure")
        XCTAssertTrue(failure.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(failure.label, "Too many requests. Try again in a minute.")
        XCTAssertTrue(app.buttons["context.steps.retry"].exists)
    }

    /// 409 `no_step_limit`: the turn ended or has no limit, so asking again cannot help and the button goes.
    func testNothingToRaiseSaysSoAndTakesTheButtonAway() throws {
        try open("ring-turn")
        openSheet(large: true)
        try stub.setStepLimitMode("nolimit")
        app.buttons["context.steps.add"].tap()
        let failure = element("context.steps.failure")
        XCTAssertTrue(failure.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(failure.label, "This thread has no step limit to raise right now.")
        XCTAssertFalse(app.buttons["context.steps.add"].exists)
        XCTAssertFalse(app.buttons["context.steps.retry"].exists)
    }

    func testATurnAPersonStartedHasNoButton() throws {
        try open("ring-turn-user")
        openSheet(large: true)
        XCTAssertEqual(element("context.steps.taken").label, "Taken, 142")
        XCTAssertEqual(element("context.steps.limit").label, "Limit, None")
        XCTAssertTrue(
            app.staticTexts["You started this turn, so Claude keeps going until it is done. Press Stop to end it."]
                .exists)
        XCTAssertFalse(app.buttons["context.steps.add"].exists)
        try auditSheet()
    }

    func testALimitedTurnWithNothingMeasuredStillHasARing() throws {
        try open("ring-steps-only")
        XCTAssertTrue(ring.waitForExistence(timeout: Wait.firstLoad))
        XCTAssertEqual(ring.label, "Step limit 84 percent used")
        openSheet(large: true)
        XCTAssertFalse(element("context.window").exists)
        XCTAssertTrue(app.buttons["context.steps.add"].exists)
    }

    func testAViewerSeesTheContextNumbersButNoSteps() throws {
        try open("ring-viewer")
        openSheet(large: true)
        XCTAssertEqual(element("context.used").label, "Used, 168,420 of 200,000 (84%)")
        XCTAssertFalse(element("context.steps").exists)
        try auditSheet()
    }

    func testAViewerWhoSeesATurnGetsTheNumbersButNoButton() throws {
        try open("ring-viewer-turn")
        openSheet(large: true)
        XCTAssertEqual(element("context.steps.taken").label, "Taken, 168 of 200")
        XCTAssertFalse(app.buttons["context.steps.add"].exists)
        try auditSheet()
    }

    func testOfflineKeepsTheNumbersAndDisablesTheButton() throws {
        try open("ring-turn")
        openSheet(large: true)
        XCTAssertTrue(app.buttons["context.steps.add"].exists)
        try stub.setOnline(false)
        waitFor("isEnabled == false", app.buttons["context.steps.add"])
        XCTAssertTrue(element("context.steps.offline").exists)
        XCTAssertEqual(element("context.steps.taken").label, "Taken, 168 of 200")
        try stub.setOnline(true)
        waitFor("isEnabled == true", app.buttons["context.steps.add"])
    }

    func testTheOfflineStatePassesTheAudit() throws {
        try open("ring-turn")
        openSheet(large: true)
        XCTAssertTrue(app.buttons["context.steps.add"].waitForExistence(timeout: Wait.appear))
        try stub.setOnline(false)
        XCTAssertTrue(element("context.steps.offline").waitForExistence(timeout: Wait.appear))
        try auditSheet()
    }

    func testTheSheetOpensFullAtTheLargestTextSizeAndPassesTheAudit() throws {
        try open("ring-turn", contentSize: "UICTContentSizeCategoryAccessibilityXXXL")
        openSheet()
        XCTAssertTrue(app.buttons["context.steps.add"].waitForExistence(timeout: Wait.appear))
        try auditSheet()
    }

    func testTheChipAndTheRingPassTheAuditAtTheLargestTextSize() throws {
        try open("pr-failing", contentSize: "UICTContentSizeCategoryAccessibilityXXXL")
        XCTAssertTrue(chip.waitForExistence(timeout: Wait.firstLoad))
        try auditThreadScreen(app)
    }
}
