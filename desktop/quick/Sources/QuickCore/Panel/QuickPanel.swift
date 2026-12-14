import AppKit

/// The window of the hotkey: a transparent panel that takes typing without making the app active, so the app the
/// person came from stays active and has the focus again when the panel closes. It floats over full-screen apps and
/// shows on every space.
public final class QuickPanel: NSPanel {
    public var onEscape: (() -> Void)?
    /// Command-W closes the panel on the first press, like Escape; a repeat that still arrives is swallowed.
    /// Command-Q, also with Option or Shift, does nothing here (quitting is in the menu bar): it is swallowed with its
    /// repeats, so it never reaches the app behind.
    public var onCloseShortcut: (() -> Void)?
    /// The card in window coordinates. A click in the window outside it (shadow or margin) is a click outside.
    public var cardFrame: (() -> NSRect)?
    public var onClickOutside: (() -> Void)?

    public init(size: CGSize) {
        super.init(
            contentRect: NSRect(origin: .zero, size: size), styleMask: [.borderless, .nonactivatingPanel],
            backing: .buffered, defer: false)
        isFloatingPanel = true
        level = .floating
        hidesOnDeactivate = false
        canHide = false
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
        if [.leftMouseDown, .rightMouseDown, .otherMouseDown].contains(event.type), let cardFrame,
            !NSMouseInRect(event.locationInWindow, cardFrame(), false)
        {
            onClickOutside?()
            return
        }
        if !EscapeKey.consume(event, firstResponder: firstResponder, handler: onEscape) {
            super.sendEvent(event)
        }
    }

    override public func performKeyEquivalent(with event: NSEvent) -> Bool {
        switch CommandKey.shortcut(for: event) {
        case .quit?: return true
        case .closeWindow? where onCloseShortcut != nil:
            if !event.isARepeat { onCloseShortcut?() }
            return true
        default: return super.performKeyEquivalent(with: event)
        }
    }

    override public func cancelOperation(_ sender: Any?) {
        if !EscapeKey.isComposing(firstResponder) { onEscape?() }
    }
}
