import AppKit
import QuickCore
import SwiftUI

/// The Connect window. One window at a time: opening it again brings the open one to the front. Closing it, by the
/// button, Escape or after a sign-in, ends a wait that is still open.
@MainActor
final class ConnectWindowController: NSObject, NSWindowDelegate {
    private let makeModel: @MainActor () -> ConnectModel
    private var window: ConnectWindow?
    private var model: ConnectModel?

    init(makeModel: @escaping @MainActor () -> ConnectModel) {
        self.makeModel = makeModel
    }

    var isOpen: Bool { window != nil }

    /// `address` fills the field of a window that is not open yet.
    func show(address: String? = nil) {
        if let window {
            bringToFront(window)
            return
        }
        // An attempt that is storing its sign-in keeps its model, so the window shows it again.
        let model = self.model?.isSigningIn == true ? self.model! : makeModel()
        if let address, !model.isSigningIn { model.address = address }
        self.model = model
        let window = ConnectWindow(
            contentRect: NSRect(x: 0, y: 0, width: ConnectView.size.width, height: ConnectView.size.height),
            styleMask: [.titled, .closable, .fullSizeContentView], backing: .buffered, defer: false)
        window.titlebarAppearsTransparent = true
        window.titleVisibility = .hidden
        window.standardWindowButton(.miniaturizeButton)?.isHidden = true
        window.standardWindowButton(.zoomButton)?.isHidden = true
        window.isReleasedWhenClosed = false
        window.isMovableByWindowBackground = true
        window.delegate = self
        window.onEscape = { [weak self] in
            guard let self, let model = self.model else { return }
            model.escape(closeWindow: { self.window?.close() })
        }
        window.contentView = NSHostingView(
            rootView: ConnectScreen(
                model: model, close: { [weak window] in window?.close() },
                bringToFront: { [weak self] in
                    if let window = self?.window { self?.bringToFront(window) }
                }))
        window.center()
        self.window = window
        bringToFront(window)
    }

    private func bringToFront(_ window: NSWindow) {
        NSApplication.shared.activate()
        window.makeKeyAndOrderFront(nil)
        // The browser is the active app when a sign-in ends, so the window is ordered forward regardless.
        window.orderFrontRegardless()
    }

    func windowWillClose(_ notification: Notification) {
        model?.cancel()
        if model?.isSigningIn != true { model = nil }
        window = nil
    }
}
