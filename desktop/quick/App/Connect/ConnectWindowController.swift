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

    func show() {
        if let window {
            bringToFront(window)
            return
        }
        let model = makeModel()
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
            if model.isSigningIn { model.cancel() } else { self.window?.close() }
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
        model = nil
        window = nil
    }
}

private final class ConnectWindow: NSWindow {
    var onEscape: (() -> Void)?

    override var canBecomeKey: Bool { true }

    override func cancelOperation(_ sender: Any?) { onEscape?() }
}
