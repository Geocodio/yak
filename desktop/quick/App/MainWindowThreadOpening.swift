import AppKit
import QuickCore
import YakKit

/// Opens a page in the main window app through its `yak-desktop://` address. When no app answers to that address
/// (development without the main window app) the page opens in the browser.
@MainActor
struct MainWindowThreadOpening: ThreadOpening {
    private let fallback: any ThreadOpening

    init(fallback: any ThreadOpening = BrowserThreadOpening()) {
        self.fallback = fallback
    }

    func open(path: String, in installation: Instance) {
        guard let url = DesktopLinkURL.open(installation: installation.id, path: path),
            NSWorkspace.shared.urlForApplication(toOpen: url) != nil
        else {
            fallback.open(path: path, in: installation)
            return
        }
        NSWorkspace.shared.open(url)
    }
}
