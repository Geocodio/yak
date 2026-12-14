import AppKit

/// The window of the hotkey: a transparent panel that takes typing without making the app active, so the app the
/// person came from stays active and has the focus again when the panel closes. It floats over full-screen apps and
/// shows on every space.
public final class QuickPanel: NSPanel {
    public var onEscape: (() -> Void)?

    public init(size: CGSize) {
        super.init(
            contentRect: NSRect(origin: .zero, size: size), styleMask: [.borderless, .nonactivatingPanel],
            backing: .buffered, defer: false)
        isFloatingPanel = true
        level = .floating
        hidesOnDeactivate = false
        isReleasedWhenClosed = false
        collectionBehavior = [.canJoinAllSpaces, .fullScreenAuxiliary]
        animationBehavior = .none
        isOpaque = false
        backgroundColor = .clear
        hasShadow = false
    }

    override public var canBecomeKey: Bool { true }
    override public var canBecomeMain: Bool { false }

    override public func sendEvent(_ event: NSEvent) {
        if !EscapeKey.consume(event, firstResponder: firstResponder, handler: onEscape) {
            super.sendEvent(event)
        }
    }

    override public func cancelOperation(_ sender: Any?) {
        if !EscapeKey.isComposing(firstResponder) { onEscape?() }
    }
}
