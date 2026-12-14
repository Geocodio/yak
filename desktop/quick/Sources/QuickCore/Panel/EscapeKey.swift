import AppKit

/// What a window does with an Escape key event. Both floating windows of the app apply the same three points.
public enum EscapeKey {
    public enum Action: Equatable {
        /// Not Escape, or Escape for an input method: the window passes the event on.
        case passOn
        /// Escape held down: nothing happens, so one press never works twice.
        case swallow
        /// A fresh Escape: the window handles it.
        case handle
    }

    private static let keyCode: UInt16 = 53
    private static let modifiers: NSEvent.ModifierFlags = [.shift, .control, .option, .command]

    /// Caps Lock and the numeric pad flag are not modifiers here. An input method that is composing text gets the
    /// key first, because Escape cancels the composition.
    @MainActor
    public static func action(for event: NSEvent, firstResponder: NSResponder?) -> Action {
        guard event.type == .keyDown, event.keyCode == keyCode,
            event.modifierFlags.intersection(modifiers).isEmpty
        else { return .passOn }
        if isComposing(firstResponder) { return .passOn }
        return event.isARepeat ? .swallow : .handle
    }

    /// Runs `handler` for a fresh Escape and says whether the window must keep the event from its views.
    @MainActor
    public static func consume(_ event: NSEvent, firstResponder: NSResponder?, handler: (() -> Void)?) -> Bool {
        switch action(for: event, firstResponder: firstResponder) {
        case .handle:
            guard let handler else { return false }
            handler()
            return true
        case .swallow: return true
        case .passOn: return false
        }
    }

    /// True while an input method is composing text in the responder: Escape belongs to it, also when it reaches the
    /// window as `cancelOperation(_:)`.
    @MainActor
    public static func isComposing(_ responder: NSResponder?) -> Bool {
        (responder as? NSTextView)?.hasMarkedText() == true
    }
}
