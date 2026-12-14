import AppKit

/// The window of the hotkey: a transparent panel that takes typing without making the app active, so the app the
/// person came from stays active and has the focus again when the panel closes. It floats over full-screen apps and
/// shows on every space.
public final class QuickPanel: NSPanel {
    public var onEscape: (() -> Void)?
    /// Command-Q and Command-W close the panel. Quitting is in the menu bar. It is called on the first press only; the
    /// panel keeps the keyboard, and holds back the repeats, until the key is released and `onCloseShortcutReleased`
    /// is called, so a held key never reaches the app that comes to the front.
    public var onCloseShortcut: (() -> Void)?
    public var onCloseShortcutReleased: (() -> Void)?
    /// The card in window coordinates. A click in the window outside it (shadow or margin) is a click outside.
    public var cardFrame: (() -> NSRect)?
    public var onClickOutside: (() -> Void)?
    private var heldShortcutKeyCode: UInt16?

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
        if let held = heldShortcutKeyCode {
            if event.type == .keyUp, event.keyCode == held {
                heldShortcutKeyCode = nil
                onCloseShortcutReleased?()
            }
            if event.type == .keyDown || event.type == .keyUp { return }
        }
        if [.leftMouseDown, .rightMouseDown, .otherMouseDown].contains(event.type), let cardFrame,
            !cardFrame().contains(event.locationInWindow)
        {
            onClickOutside?()
            return
        }
        if !EscapeKey.consume(event, firstResponder: firstResponder, handler: onEscape) {
            super.sendEvent(event)
        }
    }

    override public func performKeyEquivalent(with event: NSEvent) -> Bool {
        guard let onCloseShortcut, event.type == .keyDown,
            event.modifierFlags.intersection([.shift, .control, .option, .command]) == .command,
            Self.isCloseKey(event)
        else { return super.performKeyEquivalent(with: event) }
        if !event.isARepeat, heldShortcutKeyCode == nil {
            heldShortcutKeyCode = event.keyCode
            onCloseShortcut()
        }
        return true
    }

    /// Q or W by the letter the layout types, and by the key's position on a layout that types no Latin letter.
    private static func isCloseKey(_ event: NSEvent) -> Bool {
        if let letter = event.charactersIgnoringModifiers?.lowercased(), letter.count == 1,
            let scalar = letter.unicodeScalars.first, scalar.isASCII
        {
            return letter == "q" || letter == "w"
        }
        return event.keyCode == 12 || event.keyCode == 13
    }

    override public func cancelOperation(_ sender: Any?) {
        if !EscapeKey.isComposing(firstResponder) { onEscape?() }
    }
}
