import AppKit

/// The window of the Connect screen. Escape is taken here, before any view sees the key, so it works whether or not a
/// text field is being edited.
public final class ConnectWindow: NSWindow {
    public var onEscape: (() -> Void)?

    override public var canBecomeKey: Bool { true }

    override public func sendEvent(_ event: NSEvent) {
        switch EscapeKey.action(for: event, firstResponder: firstResponder) {
        case .handle where onEscape != nil:
            onEscape?()
        case .swallow:
            break
        default:
            super.sendEvent(event)
        }
    }

    override public func cancelOperation(_ sender: Any?) {
        if !EscapeKey.isComposing(firstResponder) { onEscape?() }
    }
}
