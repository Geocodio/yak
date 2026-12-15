import AppKit

/// Which letter a Command shortcut means. Both windows of the app use it for Command-W (and the panel for Command-Q).
public enum CommandKey {
    public enum Shortcut: Equatable {
        case quit
        case closeWindow
        case settings
    }

    /// The letter the key types with Command down, which is Latin on Greek, Hebrew, Bulgarian and "Dvorak - QWERTY
    /// Command" too. On a layout that types no Latin letter (Russian) the key's position decides: Q is key code 12,
    /// W is 13.
    public static func letter(of event: NSEvent) -> Character? {
        if let typed = event.characters?.lowercased(), typed.count == 1, let letter = typed.first,
            letter.isASCII, letter.isLetter
        {
            return letter
        }
        switch event.keyCode {
        case 12: return "q"
        case 13: return "w"
        default: return nil
        }
    }

    /// Command-W with no other modifier, or Q with Command and any other modifier but Control.
    public static func shortcut(for event: NSEvent) -> Shortcut? {
        guard event.type == .keyDown else { return nil }
        let flags = event.modifierFlags.intersection([.shift, .control, .option, .command])
        if flags == .command, event.characters == "," { return .settings }
        switch letter(of: event) {
        case "w" where flags == .command: return .closeWindow
        case "q" where flags.contains(.command) && !flags.contains(.control): return .quit
        default: return nil
        }
    }
}
