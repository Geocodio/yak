import AppKit
import YakKit

/// Opens a page of an installation: a thread of a started task, or its home.
@MainActor
protocol ThreadOpening {
    /// `path` starts with a slash and is relative to the installation's address.
    func open(path: String, in installation: Instance)
}

/// Opens the page in the default browser.
struct BrowserThreadOpening: ThreadOpening {
    func open(path: String, in installation: Instance) {
        NSWorkspace.shared.open(installation.url.appending(path: path))
    }
}
