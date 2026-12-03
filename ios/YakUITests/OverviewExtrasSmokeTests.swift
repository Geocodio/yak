import XCTest

/// The Files, Run details and Brief groups of the Overview, against the stub's `overview-files*`, `overview-run*` and
/// `overview-brief*` scenarios. The stub has no share route, so no test here shares a file.
@MainActor final class OverviewExtrasSmokeTests: XCTestCase {
    private var stub: StubControl!
    private let app = XCUIApplication()
    private let rootID = "s7ackr00"
    private let childID = "b4ckf111"

    override func setUp() async throws {
        continueAfterFailure = false
        stub = try StubControl()
        XCUIDevice.shared.orientation = .portrait
    }

    private func element(_ identifier: String) -> XCUIElement { app.descendants(matching: .any)[identifier] }

    private func openOverview(scenario: String, thread: String? = nil) throws {
        try stub.play(scenario)
        app.launchArguments = ["-yakTestInstance", stub.url, "-yakTestToken", "stub-token"]
        app.launchRetryingOnce()
        if !app.otherElements["drawer"].exists {
            let threads = app.buttons["threads.button"]
            if threads.waitForExistence(timeout: Wait.firstLoad) { threads.tap() }
        }
        let row = element("drawer.row.thread:\(thread ?? rootID)")
        XCTAssertTrue(row.waitForExistence(timeout: Wait.firstLoad))
        row.tap()
        let title = element("thread.title")
        XCTAssertTrue(title.waitForExistence(timeout: Wait.firstLoad))
        title.tap()
        XCTAssertTrue(element("overview").waitForExistence(timeout: Wait.firstLoad))
    }

    /// Polls a condition until it holds or the wait runs out.
    private func waitUntil(_ message: String, _ condition: () -> Bool) {
        let deadline = Date().addingTimeInterval(Wait.appear)
        while !condition(), Date() < deadline { RunLoop.current.run(until: Date().addingTimeInterval(0.05)) }
        XCTAssertTrue(condition(), message)
    }

    private func vanishes(_ element: XCUIElement) {
        wait(
            for: [XCTNSPredicateExpectation(predicate: NSPredicate(format: "exists == false"), object: element)],
            timeout: Wait.appear)
    }

    /// Swipes the pane up until the element is on screen.
    private func reveal(_ target: XCUIElement) {
        for _ in 0..<6 where !target.isHittable { app.scrollViews.firstMatch.swipeUp() }
        XCTAssertTrue(target.waitForExistence(timeout: Wait.appear))
    }

    // MARK: Files

    func testFilesListNewestFirstWithTheCountAndTheTeamBadge() throws {
        try openOverview(scenario: "overview-files")
        let group = element("overview.group.files")
        XCTAssertTrue(group.waitForExistence(timeout: Wait.appear))
        let rows = ["failed-rows.csv", "timeouts-before-after.png", "Retry report.html"].map {
            element("overview.file.\(fileID($0))")
        }
        for row in rows { XCTAssertTrue(row.waitForExistence(timeout: Wait.appear), row.identifier) }
        let tops = rows.map(\.frame.minY)
        XCTAssertEqual(tops, tops.sorted(), "newest first: the csv, the image, the report")
        XCTAssertEqual(element("overview.files.count").label, "3 files")
        XCTAssertTrue(rows[1].label.contains("Team"), rows[1].label)
        XCTAssertFalse(rows[0].label.contains("Team"))
        XCTAssertLessThan(group.frame.minY, element("overview.group.status").frame.minY)
    }

    /// One file keeps the pane short enough that every row is fully on screen for the audit.
    func testASingleFileRowPassesTheAccessibilityAudit() throws {
        try openOverview(scenario: "overview-files-one")
        XCTAssertTrue(element("overview.file.\(fileID("Retry report.html"))").waitForExistence(timeout: Wait.appear))
        try audit()
    }

    func testTwoFilesWithATeamFilePassTheAccessibilityAudit() throws {
        try openOverview(scenario: "overview-files-two")
        let team = element("overview.file.\(fileID("timeouts-before-after.png"))")
        XCTAssertTrue(team.waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(team.label.contains("Team"))
        try audit()
    }

    func testNoSharedFilesHidesTheGroupAndAnOlderServerToo() throws {
        try openOverview(scenario: "overview-files-none")
        XCTAssertTrue(element("overview.group.status").waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(element("overview.group.files").exists)
        try stub.play("overview-no-sub-threads")
        XCTAssertFalse(element("overview.group.files").exists)
    }

    func testTheFileMenuHasOpenAndCopyLinkButNoShareItem() throws {
        try openOverview(scenario: "overview-files-one")
        let menu = element("overview.file.\(fileID("Retry report.html")).menu")
        XCTAssertTrue(menu.waitForExistence(timeout: Wait.appear))
        menu.tap()
        XCTAssertTrue(app.buttons["Open"].waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(app.buttons["Copy link"].exists)
        XCTAssertFalse(app.buttons["Share with team"].exists)
    }

    func testUnknownKindsAndBigSizesReadPlainly() throws {
        try openOverview(scenario: "overview-files-kinds")
        let plain = element("overview.file.\(fileID("model.bin"))")
        XCTAssertTrue(plain.waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(plain.label.contains("12 MB"), plain.label)
        XCTAssertTrue(element("overview.file.\(fileID("invoice.pdf"))").label.contains("1.5 MB"))
    }

    func testAFileRowOpensTheFileInTheViewer() throws {
        try openOverview(scenario: "overview-files-one")
        let row = element("overview.file.\(fileID("Retry report.html"))")
        XCTAssertTrue(row.waitForExistence(timeout: Wait.appear))
        row.tap()
        XCTAssertTrue(element("fileViewer").waitForExistence(timeout: Wait.appear), app.screenSummary())
        app.buttons["fileViewer.done"].tap()
        vanishes(element("fileViewer"))
    }

    func testOfflineDisablesOpenButTheLastValuesStay() throws {
        try openOverview(scenario: "overview-files-one")
        let row = element("overview.file.\(fileID("Retry report.html"))")
        XCTAssertTrue(row.waitForExistence(timeout: Wait.appear))
        try stub.setOnline(false)
        let offline = element("overview.offline")
        XCTAssertTrue(offline.waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(row.exists)
        XCTAssertFalse(row.isEnabled)
    }

    // MARK: Run details

    func testFinishedRunDetailsShowEveryRowInTheWebsWords() throws {
        try openOverview(scenario: "overview-run")
        let group = element("overview.group.runDetails")
        reveal(group)
        for kind in ["turns", "attempts", "started", "completed", "duration", "cost", "session"] {
            XCTAssertTrue(element("overview.run.\(kind)").exists, kind)
        }
        XCTAssertTrue(app.staticTexts["3 runs, 47 steps"].exists)
        XCTAssertTrue(app.staticTexts["1 of 3"].exists)
        XCTAssertEqual(element("overview.run.duration").value as? String, "13 minutes")
        XCTAssertEqual(element("overview.run.cost").value as? String, "1.84 US dollars, 0.20 US dollars on the API")
        XCTAssertTrue(app.staticTexts["4f1c\u{2026}9e0a"].exists)
        XCTAssertFalse(app.staticTexts["Still running"].exists)
    }

    /// The failed run's group is fully on screen without scrolling, so the audit sees every row.
    func testFailedRunDetailsPassTheAccessibilityAudit() throws {
        try openOverview(scenario: "overview-run-failed")
        XCTAssertTrue(app.buttons["overview.run.errorLog"].waitForExistence(timeout: Wait.appear))
        let window = app.windows.firstMatch.frame
        XCTAssertTrue(window.contains(element("overview.group.runDetails").frame), "the group is fully on screen")
        try audit()
    }

    func testTheErrorLogSheetPassesTheAccessibilityAudit() throws {
        try openOverview(scenario: "overview-run-failed")
        let row = app.buttons["overview.run.errorLog"]
        XCTAssertTrue(row.waitForExistence(timeout: Wait.appear))
        row.tap()
        XCTAssertTrue(element("overview.run.errorLog.text").waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(app.buttons["Copy"].exists, "the log has no Copy button")
        try audit()
    }

    func testSpokenDurationsUseFullUnits() throws {
        try openOverview(scenario: "overview-run")
        reveal(element("overview.group.runDetails"))
        let row = element("overview.run.duration")
        XCTAssertTrue(row.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(row.label, "Duration")
        XCTAssertEqual(row.value as? String, "13 minutes")
    }

    func testRunDetailsWhileRunningSayStillRunning() throws {
        try openOverview(scenario: "overview-run-running")
        reveal(element("overview.group.runDetails"))
        XCTAssertTrue(app.staticTexts["Still running"].waitForExistence(timeout: Wait.appear))
    }

    func testAFailedRunHasAnErrorLogRowThatOpensASheet() throws {
        try openOverview(scenario: "overview-run-failed")
        let row = app.buttons["overview.run.errorLog"]
        reveal(row)
        XCTAssertFalse(element("overview.run.session").exists)
        row.tap()
        let text = element("overview.run.errorLog.text")
        XCTAssertTrue(text.waitForExistence(timeout: Wait.appear))
        XCTAssertTrue(text.label.hasPrefix("Exit 1 in the CI step"), text.label)
        app.buttons["Done"].tap()
        vanishes(text)
    }

    func testNothingHasRunYet() throws {
        try openOverview(scenario: "overview-run-none")
        reveal(element("overview.run.empty"))
        XCTAssertTrue(app.staticTexts["Nothing has run yet."].exists)
    }

    func testVeryLargeValuesKeepTheWebsFormatting() throws {
        try openOverview(scenario: "overview-run-big")
        reveal(element("overview.run.cost"))
        XCTAssertEqual(
            element("overview.run.cost").value as? String,
            "12,345.68 US dollars, 1,000.50 US dollars on the API")
        XCTAssertEqual(element("overview.run.duration").value as? String, "111 hours, 7 minutes")
        let turns = app.staticTexts.matching(NSPredicate(format: "label BEGINSWITH %@", "120 runs")).firstMatch
        XCTAssertTrue(turns.exists, app.screenSummary(limit: 80))
        XCTAssertTrue(turns.label.hasSuffix("98765 steps") || turns.label.hasSuffix("98,765 steps"), turns.label)
    }

    // MARK: The conversation opens a group

    private func askTheConversation(_ title: String, scenario: String) throws {
        try stub.play(scenario)
        app.launchArguments = ["-yakTestInstance", stub.url, "-yakTestToken", "stub-token"]
        app.launchRetryingOnce()
        if !app.otherElements["drawer"].exists {
            let threads = app.buttons["threads.button"]
            if threads.waitForExistence(timeout: Wait.firstLoad) { threads.tap() }
        }
        let row = element("drawer.row.thread:\(rootID)")
        XCTAssertTrue(row.waitForExistence(timeout: Wait.firstLoad))
        row.tap()
        XCTAssertFalse(element("overview").exists, "the Overview is not open yet")
        let button = app.buttons[title]
        XCTAssertTrue(button.waitForExistence(timeout: Wait.firstLoad), app.screenSummary())
        button.tap()
        XCTAssertTrue(element("overview").waitForExistence(timeout: Wait.appear))
    }

    private func assertAtTheTop(_ group: String) {
        let target = element("overview.group.\(group)")
        XCTAssertTrue(target.waitForExistence(timeout: Wait.appear))
        waitUntil("\(group) is scrolled to the top") { target.isHittable && target.frame.minY < 260 }
    }

    func testTheConversationOpensTheOverviewAtTheRunDetails() throws {
        try askTheConversation("Open the Overview at run details", scenario: "overview-extras-stack")
        assertAtTheTop("runDetails")
    }

    func testTheConversationOpensTheOverviewAtTheFiles() throws {
        try askTheConversation("Open the Overview at files", scenario: "overview-extras-stack")
        assertAtTheTop("files")
    }

    func testTheConversationOpensTheOverviewAtTheSubThreadsWhileTheStackLoads() throws {
        try askTheConversation("Open the Overview at sub-threads", scenario: "overview-extras-slow")
        XCTAssertFalse(element("overview.group.subThreads").isHittable && element("overview.child.b4ckf111").exists)
        assertAtTheTop("subThreads")
    }

    // MARK: Brief

    func testASubThreadShowsItsBriefInPlaceOfTheRequest() throws {
        try openOverview(scenario: "overview-brief", thread: childID)
        XCTAssertTrue(element("overview.group.brief").waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(element("overview.group.request").exists)
        XCTAssertTrue(app.staticTexts["From Rebuild the search index"].exists)
        XCTAssertTrue(app.staticTexts["Opus 5.5"].exists && app.staticTexts["Implement"].exists)
        XCTAssertFalse(element("overview.brief.toggle").exists)
        XCTAssertTrue(element("overview.brief.footer").label.contains("Works on yak/search-backfill"))
        try audit()
    }

    func testALongBriefCollapsesAndExpands() throws {
        try openOverview(scenario: "overview-brief-long", thread: childID)
        let toggle = app.buttons["overview.brief.toggle"]
        XCTAssertTrue(toggle.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(toggle.label, "Show more")
        try audit()
        let collapsed = element("overview.brief.text").frame.height
        toggle.tap()
        waitUntil("the brief grows") { self.element("overview.brief.text").frame.height > collapsed + 1 }
        XCTAssertEqual(toggle.label, "Show less")
        toggle.tap()
        waitUntil("the brief collapses again") { abs(self.element("overview.brief.text").frame.height - collapsed) < 1 }
        XCTAssertEqual(toggle.label, "Show more")
    }

    func testAnExpandedBriefDoesNotCarryOverToAnotherThread() throws {
        try openOverview(scenario: "overview-brief-long", thread: childID)
        let toggle = app.buttons["overview.brief.toggle"]
        XCTAssertTrue(toggle.waitForExistence(timeout: Wait.appear))
        toggle.tap()
        XCTAssertEqual(toggle.label, "Show less")
        try openThreadFromTheDrawer(rootID)
        XCTAssertTrue(element("overview.group.status").waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(element("overview.group.brief").exists)
        try openThreadFromTheDrawer(childID)
        let again = app.buttons["overview.brief.toggle"]
        XCTAssertTrue(again.waitForExistence(timeout: Wait.appear))
        XCTAssertEqual(again.label, "Show more", "the brief of the other thread starts collapsed")
    }

    func testAThreadWithoutABriefKeepsItsRequest() throws {
        try openOverview(scenario: "overview-brief-none", thread: childID)
        XCTAssertTrue(element("overview.group.status").waitForExistence(timeout: Wait.appear))
        XCTAssertFalse(element("overview.group.brief").exists)
    }

    // MARK: Helpers

    private func openThreadFromTheDrawer(_ id: String) throws {
        let row = element("drawer.row.thread:\(id)")
        if !row.isHittable { app.buttons["threads.button"].tap() }
        waitUntil("the drawer row of \(id) can be tapped") { row.isHittable }
        row.tap()
        if !element("overview").waitForExistence(timeout: 5) {
            element("thread.title").tap()
            XCTAssertTrue(element("overview").waitForExistence(timeout: Wait.appear))
        }
    }

    /// The stub gives each file a fixed id; the names map to them here.
    private func fileID(_ name: String) -> String {
        [
            "Retry report.html": "01HZX3K9AFILEREPORT0000001",
            "timeouts-before-after.png": "01HZX3K9AFILEIMAGE00000002",
            "failed-rows.csv": "01HZX3K9AFILETABLE00000003", "invoice.pdf": "01HZX3K9AFILEPDF0000000004",
            "notes.txt": "01HZX3K9AFILETEXT000000005", "model.bin": "01HZX3K9AFILEOTHER00000006",
        ][name] ?? name
    }

    private func audit() throws {
        try auditTwice(app) { [app] in
            let auditBars = AuditRules.Bars(app)
            return { issue in
                let centre = CGPoint(x: auditBars.window.midX, y: auditBars.window.midY)
                let bars =
                    app.navigationBars.allElementsBoundByIndex
                    + app.toolbars.allElementsBoundByIndex.filter { !$0.frame.contains(centre) }
                if let element = issue.element, bars.contains(where: { $0.frame.contains(element.frame) }) {
                    if [.dynamicType, .textClipped].contains(issue.auditType) { return true }
                }
                if AuditRules.isContrastOfAnElementOffScreen(issue, bars: auditBars) { return true }
                if AuditRules.isContrastOfTextBehindABar(issue, bars: auditBars) { return true }
                return false
            }
        }
    }
}
