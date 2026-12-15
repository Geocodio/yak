import AppKit

/// The window of the Connect screen. Escape is taken here, before any view sees the key, so it works whether or not a
/// text field is being edited.
public final class ConnectWindow: NSWindow {
    public var onEscape: (() -> Void)?

    override public var canBecomeKey: Bool { true }

    override public func sendEvent(_ event: NSEvent) {
        if !EscapeKey.consume(event, firstResponder: firstResponder, handler: onEscape) {
            super.sendEvent(event)
        }
    }

    override public func performKeyEquivalent(with event: NSEvent) -> Bool {
        guard CommandKey.shortcut(for: event) == .closeWindow else { return super.performKeyEquivalent(with: event) }
        close()
        return true
    }

    override public func cancelOperation(_ sender: Any?) {
        if !EscapeKey.isComposing(firstResponder) { onEscape?() }
    }
}
