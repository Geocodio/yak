import SwiftUI

/// New builds of the app come through TestFlight.
enum AppUpdate {
    private static let testFlight = URL(string: "itms-beta://")!
    /// Apple's page about TestFlight, for a phone that does not have it.
    private static let aboutTestFlight = URL(string: "https://testflight.apple.com")!

    @MainActor
    static func open(with openURL: OpenURLAction) {
        openURL(testFlight) { isOpen in if !isOpen { openURL(aboutTestFlight) } }
    }
}
