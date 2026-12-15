import AppKit
import SwiftUI

/// Yak's colors for this app, light and dark. Values are the tokens of `resources/css/app.css` and console-ui
/// (`--bg`, `--panel`, `--text`, `--text-2`, `--accent`, `--ok`, `--warn`, `--fail`, `--panel-2`, `--border-strong`).
/// Message colors are darker than the base tokens in light mode so text on the window background stays readable.
enum Theme {
    static let background = color(light: 0xFBFBFC, dark: 0x0F1011)
    static let panel = color(light: 0xFFFFFF, dark: 0x171819)
    static let text = color(light: 0x282A30, dark: 0xE6E7EA)
    static let textMuted = color(light: 0x62666D, dark: 0x9499A1)
    static let fieldBorder = color(light: 0xC3C6CE, dark: 0x303137)
    static let accent = color(light: 0xB45C35, dark: 0xD58F71)
    static let accentInk = color(light: 0xFFFFFF, dark: 0x101014)
    static let ok = color(light: 0x2F7329, dark: 0x6FBE68)
    static let warning = color(light: 0x8F4B0E, dark: 0xE8985A)
    static let failure = color(light: 0xB53430, dark: 0xE0655F)
    static let disabledFill = color(light: 0xE6E8EC, dark: 0x232427)
    static let disabledText = color(light: 0x5D6168, dark: 0x9499A1)
    static let secondaryButtonBorder = color(light: 0xD9DCE1, dark: 0x303137)

    /// The hotkey window: its card, the hairline around it and the shadow under it (boards W1 and W2).
    static let quickCard = nsColor(light: 0xFAFAFB, dark: 0x1C1D20)
    static let quickRing = NSColor(name: nil) { appearance in
        appearance.bestMatch(from: [.aqua, .darkAqua]) == .darkAqua
            ? NSColor(white: 1, alpha: 0.10) : NSColor(srgbRed: 20 / 255, green: 24 / 255, blue: 30 / 255, alpha: 0.12)
    }
    static let quickShadow = NSColor(name: nil) { appearance in
        appearance.bestMatch(from: [.aqua, .darkAqua]) == .darkAqua
            ? NSColor(white: 0, alpha: 0.5) : NSColor(srgbRed: 15 / 255, green: 20 / 255, blue: 28 / 255, alpha: 0.24)
    }
    /// The desktop behind the window in boards W1 and W2, for the debug renderer only.
    static let quickBackdrop = nsColor(light: 0xDFE5EA, dark: 0x26313B)
    static let quickText = nsColor(light: 0x282A30, dark: 0xE6E7EA)
    static let quickCaret = nsColor(light: 0xB45C35, dark: 0xD58F71)

    static let quickMuted = nsColor(light: 0x5D6168, dark: 0xA3A8B0)
    static let quickChipFill = nsColor(light: 0xFFFFFF, dark: 0x28292D)
    static let quickChipBorder = nsColor(light: 0xD9DCE1, dark: 0x3A3C43)
    static let quickHairline = nsColor(light: 0xE3E5E9, dark: 0x303137)
    /// The row of a list that the arrow keys or the pointer are on.
    static let quickRowActive = nsColor(light: 0xF3E4DC, dark: 0xD58F71, darkAlpha: 0.16)
    /// Icons and links in the accent color (the board's `--accent-ink`).
    static let quickAccentInk = nsColor(light: 0xA8552F, dark: 0xD58F71)
    static let quickBadgeFill = nsColor(light: 0xEEF0F2, dark: 0xFFFFFF, darkAlpha: 0.08)
    static let quickAvatar = nsColor(light: 0x41586A, dark: 0x41586A)

    /// The square of an installation in Settings, by its tint (board "Settings").
    static func installationTint(_ tint: String?) -> Color {
        switch tint {
        case "green": Color(nsColor: nsColor(light: 0x5F7A40, dark: 0x5F7A40))
        case "blue": Color(nsColor: nsColor(light: 0x3D6FA8, dark: 0x3D6FA8))
        case "purple": Color(nsColor: nsColor(light: 0x7A5A99, dark: 0x7A5A99))
        case "teal": Color(nsColor: nsColor(light: 0x3F7F7D, dark: 0x3F7F7D))
        case "gold": Color(nsColor: nsColor(light: 0x9A7A2C, dark: 0x9A7A2C))
        default: Color(nsColor: nsColor(light: 0x4A6580, dark: 0x4A6580))
        }
    }
    static let quickSkeleton = nsColor(light: 0xE6E8EC, dark: 0xFFFFFF, darkAlpha: 0.07)
    static let quickWarningFill = nsColor(light: 0xFBEADB, dark: 0xE8985A, darkAlpha: 0.14)
    static let quickFailureFill = nsColor(light: 0xF9E3E2, dark: 0xE0655F, darkAlpha: 0.14)

    /// The dots of the rows in the menu bar menu: a task that failed, and one that finished and was not seen yet.
    static let quickDotFailure = nsColor(light: 0xB53430, dark: 0xEC837D)
    static let quickDotInfo = nsColor(light: 0x3D7CB8, dark: 0x3D7CB8)

    private static func color(light: UInt32, dark: UInt32) -> Color {
        Color(nsColor: nsColor(light: light, dark: dark))
    }

    private static func nsColor(light: UInt32, dark: UInt32, darkAlpha: CGFloat = 1) -> NSColor {
        NSColor(name: nil) { appearance in
            let isDark = appearance.bestMatch(from: [.aqua, .darkAqua]) == .darkAqua
            return NSColor(hex: isDark ? dark : light, alpha: isDark ? darkAlpha : 1)
        }
    }
}

extension NSColor {
    fileprivate convenience init(hex: UInt32, alpha: CGFloat = 1) {
        self.init(
            srgbRed: CGFloat((hex >> 16) & 0xFF) / 255, green: CGFloat((hex >> 8) & 0xFF) / 255,
            blue: CGFloat(hex & 0xFF) / 255, alpha: alpha)
    }
}
