import Carbon.HIToolbox
import Foundation

/// A global hotkey: a virtual key code and Carbon modifier bits (`cmdKey`, `optionKey`, `controlKey`, `shiftKey`).
public struct Hotkey: Codable, Equatable, Sendable {
    public var keyCode: UInt32
    public var modifiers: UInt32

    public init(keyCode: UInt32, modifiers: UInt32) {
        self.keyCode = keyCode
        self.modifiers = modifiers
    }

    /// Option+Command+Y.
    public static let `default` = Hotkey(keyCode: 16, modifiers: UInt32(optionKey | cmdKey))

    private static let allModifiers = UInt32(cmdKey | optionKey | controlKey | shiftKey)
    private static let strongModifiers = UInt32(cmdKey | optionKey | controlKey)
    private static let functionKeyCodes: Set<UInt32> = [
        122, 120, 99, 118, 96, 97, 98, 100, 101, 109, 103, 111, 105, 107, 113, 106, 64, 79, 80,
    ]

    /// Valid with Command, Option or Control, or a function key (F1 to F19) alone. A letter alone, or with Shift only,
    /// would take the key from every text field.
    public var isValid: Bool {
        guard keyCode < 128, modifiers & ~Self.allModifiers == 0 else { return false }
        return modifiers & Self.strongModifiers != 0 || Self.functionKeyCodes.contains(keyCode)
    }

    /// The hotkey as the menus show it, for example `⌥⌘Y`. The key's character comes from the current keyboard layout.
    @MainActor
    public var label: String { label(keyName: KeyboardLayout.character(forKeyCode:)) }

    /// `keyName` gives the character a key types, or nil when it types none.
    public func label(keyName: (UInt32) -> String?) -> String {
        var symbols = ""
        if modifiers & UInt32(controlKey) != 0 { symbols += "⌃" }
        if modifiers & UInt32(optionKey) != 0 { symbols += "⌥" }
        if modifiers & UInt32(shiftKey) != 0 { symbols += "⇧" }
        if modifiers & UInt32(cmdKey) != 0 { symbols += "⌘" }
        return symbols + (Self.keyNames[keyCode] ?? keyName(keyCode) ?? "Key \(keyCode)")
    }

    private static let keyNames: [UInt32: String] = [
        36: "Return", 48: "Tab", 49: "Space", 51: "Delete", 53: "Escape", 71: "Clear", 76: "Enter", 114: "Help",
        115: "Home", 116: "Page Up", 117: "Forward Delete", 119: "End", 121: "Page Down", 123: "Left Arrow",
        124: "Right Arrow", 125: "Down Arrow", 126: "Up Arrow", 122: "F1", 120: "F2", 99: "F3", 118: "F4",
        96: "F5", 97: "F6", 98: "F7", 100: "F8", 101: "F9", 109: "F10", 103: "F11", 111: "F12", 105: "F13",
        107: "F14", 113: "F15", 106: "F16", 64: "F17", 79: "F18", 80: "F19",
    ]
}

/// The character a key types in the current keyboard layout, with no modifier.
public enum KeyboardLayout {
    @MainActor
    public static func character(forKeyCode keyCode: UInt32) -> String? {
        guard let source = TISCopyCurrentKeyboardLayoutInputSource()?.takeRetainedValue(),
            let pointer = TISGetInputSourceProperty(source, kTISPropertyUnicodeKeyLayoutData)
        else { return nil }
        let layoutData = Unmanaged<CFData>.fromOpaque(pointer).takeUnretainedValue()
        guard let bytes = CFDataGetBytePtr(layoutData) else { return nil }
        var deadKeyState: UInt32 = 0
        var characters = [UniChar](repeating: 0, count: 4)
        var length = 0
        let status = bytes.withMemoryRebound(to: UCKeyboardLayout.self, capacity: 1) { layout in
            UCKeyTranslate(
                layout, UInt16(keyCode), UInt16(kUCKeyActionDisplay), 0, UInt32(LMGetKbdType()),
                OptionBits(kUCKeyTranslateNoDeadKeysBit), &deadKeyState, characters.count, &length, &characters)
        }
        guard status == noErr, length > 0 else { return nil }
        let text = String(utf16CodeUnits: characters, count: length).uppercased()
        return text.unicodeScalars.allSatisfy { $0.properties.generalCategory != .control } ? text : nil
    }
}

/// One of the keyboard shortcuts of macOS itself (Spotlight, screenshots, Mission Control), from `CopySymbolicHotKeys`.
/// Carbon does not report these as taken. Its modifiers are Carbon values (`cmdKey`, `shiftKey`, `optionKey`,
/// `controlKey`, and 131072 for the fn key).
public struct SymbolicHotkey: Equatable, Sendable {
    public var keyCode: UInt32
    public var modifiers: UInt32
    public var isEnabled: Bool

    /// Nil when a value does not fit, which a real entry never does.
    public init?(keyCode: Int, modifiers: Int, isEnabled: Bool) {
        guard let keyCode = UInt32(exactly: keyCode), let modifiers = UInt32(exactly: modifiers) else { return nil }
        self.keyCode = keyCode
        self.modifiers = modifiers
        self.isEnabled = isEnabled
    }

    private static let fnBit: UInt32 = 131_072
    private static let ordinaryBits = UInt32(cmdKey | shiftKey | optionKey | controlKey)
    /// Function keys, arrows and the keys beside them always carry the fn bit, so it says nothing there.
    private static let keysWithFnBitAlwaysSet: Set<UInt32> = [
        122, 120, 99, 118, 96, 97, 98, 100, 101, 109, 103, 111, 105, 107, 113, 106, 64, 79, 80, 90,
        123, 124, 125, 126, 115, 119, 116, 121, 117,
    ]

    /// True when an enabled shortcut has the same key code and the same modifiers.
    public static func isTaken(_ hotkey: Hotkey, by shortcuts: [SymbolicHotkey]) -> Bool {
        shortcuts.contains { shortcut in
            guard shortcut.isEnabled, shortcut.keyCode == hotkey.keyCode else { return false }
            let bits = keysWithFnBitAlwaysSet.contains(shortcut.keyCode) ? ordinaryBits : ordinaryBits | fnBit
            return shortcut.modifiers & bits == hotkey.modifiers
        }
    }

    /// The shortcuts that macOS has now.
    public static func system() -> [SymbolicHotkey] {
        var list: Unmanaged<CFArray>?
        guard CopySymbolicHotKeys(&list) == noErr, let entries = list?.takeRetainedValue() as? [[String: Any]] else {
            return []
        }
        return entries.compactMap { entry in
            guard let code = entry[kHISymbolicHotKeyCode as String] as? Int,
                let modifiers = entry[kHISymbolicHotKeyModifiers as String] as? Int,
                let enabled = entry[kHISymbolicHotKeyEnabled as String] as? Bool
            else { return nil }
            return SymbolicHotkey(keyCode: code, modifiers: modifiers, isEnabled: enabled)
        }
    }
}

/// Ignores the presses a held key repeats. A release ends the hold. A hold also ends when a press comes later than
/// `maxGap` after the last one (the caller passes the system's key repeat delay with some room), so a lost release
/// cannot block the hotkey for good.
public struct HotkeyHoldFilter: Sendable {
    private var lastPress: TimeInterval?

    public init() {}

    public mutating func accepts(pressAt time: TimeInterval, maxGap: TimeInterval) -> Bool {
        defer { lastPress = time }
        guard let lastPress else { return true }
        return time - lastPress > maxGap
    }

    public mutating func release() { lastPress = nil }
}

/// Why the system did not take a hotkey.
public enum HotkeyProblem: Equatable, Sendable {
    case takenByAnotherApp
    case notAllowed
}

/// What a key press means while the hotkey field listens for a new hotkey.
public enum HotkeyListening {
    public enum Outcome: Equatable, Sendable {
        /// The key is the new hotkey.
        case choose(Hotkey)
        /// Escape: stop listening.
        case cancel
        /// Tab: stop listening and let the key move the focus on.
        case leave
        /// Not a usable hotkey: swallow the key and keep listening.
        case ignore
        /// A shortcut of the app itself (Command-W, Command-Q, Command-comma): let it through and keep listening.
        case pass
    }

    public static func outcome(for hotkey: Hotkey, isOwnShortcut: Bool) -> Outcome {
        if isOwnShortcut { return .pass }
        if hotkey.modifiers == 0, hotkey.keyCode == UInt32(kVK_Escape) { return .cancel }
        if hotkey.keyCode == UInt32(kVK_Tab), hotkey.modifiers & ~UInt32(shiftKey) == 0 { return .leave }
        return hotkey.isValid ? .choose(hotkey) : .ignore
    }
}
