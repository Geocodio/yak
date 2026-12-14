import AppKit

/// The window of the Connect screen. Escape is taken here, before any view sees the key, so it works whether or not a
/// text field is being edited.
public final class ConnectWindow: NSWindow {
    public var onEscape: (() -> Void)?

    override public var canBecomeKey: Bool { true }

    override public func sendEvent(_ event: NSEvent) {
        let isPlainEscape =
            event.type == .keyDown && event.keyCode == 53
            && event.modifierFlags.intersection(.deviceIndependentFlagsMask).isEmpty
        if isPlainEscape, let onEscape {
            onEscape()
            return
        }
        super.sendEvent(event)
    }

    override public func cancelOperation(_ sender: Any?) {
        onEscape?()
    }
}
