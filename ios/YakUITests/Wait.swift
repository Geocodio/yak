import XCTest

/// The longest waits of the UI tests, in one place. A wait for something to appear or to become true costs time only
/// when something is wrong, and a hosted runner is slow, so these are generous.
enum Wait {
    /// Something appears or becomes true.
    static let appear: TimeInterval = 60
    /// The first page or thread load after a launch.
    static let firstLoad: TimeInterval = 120
}

extension XCUIApplication {
    /// Launches the app; when it is not running in the foreground within a minute, terminates it and launches once more.
    /// A hosted simulator sometimes fails the first launch ("does not have a process ID").
    func launchRetryingOnce() {
        launch()
        if !wait(for: .runningForeground, timeout: Wait.appear) {
            terminate()
            launch()
        }
    }

    /// What the screen shows, for the message of a failed assertion: the identifiers and labels of the visible buttons,
    /// static texts and elements that carry an identifier, at most `limit` of them.
    func screenSummary(limit: Int = 40) -> String {
        var lines: [String] = []
        for query in [staticTexts, buttons, otherElements.matching(NSPredicate(format: "identifier != ''"))] {
            for element in query.allElementsBoundByIndex.prefix(limit) where element.exists {
                let label = element.label.isEmpty ? "" : " \"\(element.label.prefix(60))\""
                lines.append("\(element.elementType.rawValue) \(element.identifier)\(label)")
            }
        }
        return "screen:\n" + lines.prefix(limit).joined(separator: "\n")
    }
}

extension XCUIElement {
    /// Taps the element once its frame has stopped moving. A menu item exists while the menu is still sliding into
    /// place, and on a slow hosted simulator a tap computed from that first frame lands beside the item: the menu
    /// closes and its action never runs.
    func tapWhenSettled(timeout: TimeInterval = Wait.appear) {
        var previous = CGRect.null
        let settled = NSPredicate { [self] _, _ in
            guard exists, isHittable else { return false }
            let current = frame
            defer { previous = current }
            return current == previous
        }
        _ = XCTWaiter().wait(for: [XCTNSPredicateExpectation(predicate: settled, object: nil)], timeout: timeout)
        tap()
    }
}
