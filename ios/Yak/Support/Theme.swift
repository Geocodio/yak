import SwiftUI

/// Named color tokens. The rust accent is only for the primary button and a switch that is on.
extension Color {
    static let yakRust = Color("Rust")
    static let yakOnRust = Color("OnRust")
    /// Links and plain actions: the rust as text color, which passes the contrast bar where the fill color does not.
    static let yakAction = Color("Action")
    static let yakDanger = Color("Danger")
    /// The page color of the web app, so nothing flashes between the app and its page.
    static let yakBackground = token(dark: 0x0F1011, light: 0xFBFBFC)
    /// A card on the page color.
    static let yakCard = token(dark: 0x1A1B1E, light: 0xFFFFFF)
    static let yakMuted = token(dark: 0xB0B4BB, light: 0x50545B, contrastDark: 0xE6E7EA, contrastLight: 0x282A30)
    static let yakFill = token(dark: 0x303137, light: 0xE0E1E6, contrastDark: 0x4A4B4E, contrastLight: 0xCBCBCD)

    private static func token(dark: UInt32, light: UInt32, contrastDark: UInt32? = nil, contrastLight: UInt32? = nil)
        -> Color
    {
        Color(
            uiColor: UIColor { traits in
                let isHighContrast = traits.accessibilityContrast == .high
                let value =
                    traits.userInterfaceStyle == .dark
                    ? (isHighContrast ? contrastDark : nil) ?? dark : (isHighContrast ? contrastLight : nil) ?? light
                return UIColor(
                    red: CGFloat((value >> 16) & 0xFF) / 255, green: CGFloat((value >> 8) & 0xFF) / 255,
                    blue: CGFloat(value & 0xFF) / 255, alpha: 1)
            })
    }
}

/// IBM Plex Sans and Mono, as on the web. Each style takes the size of the system text style and scales with it.
extension Font {
    static func yak(_ style: Font.TextStyle, _ weight: Font.Weight? = nil, isMonospaced: Bool = false) -> Font {
        let weight = weight ?? (style == .headline ? .semibold : .regular)
        return .custom(
            yakFaceName(weight: weight, isMonospaced: isMonospaced, isBoldText: isBoldText), size: size(of: style),
            relativeTo: style)
    }

    /// Bold Text restarts the phone when it changes, so one read is enough.
    @MainActor private static let boldTextSetting = UIAccessibility.isBoldTextEnabled
    private static var isBoldText: Bool {
        Thread.isMainThread ? MainActor.assumeIsolated { boldTextSetting } : false
    }

    /// The bundled face for a weight. With Bold Text each weight is one step heavier.
    static func yakFaceName(weight: Font.Weight, isMonospaced: Bool, isBoldText: Bool = false) -> String {
        let family = isMonospaced ? "IBMPlexMono" : "IBMPlexSans"
        let rank = weight == .regular ? 0 : weight == .medium ? 1 : 2
        switch rank + (isBoldText ? 1 : 0) {
        case 0: return family
        case 1: return family + "-Medm"
        case 2: return family + "-SmBld"
        default: return isMonospaced ? family + "-SmBld" : family + "-Bold"
        }
    }

    private static func size(of style: Font.TextStyle) -> CGFloat {
        switch style {
        case .largeTitle: 34
        case .title: 28
        case .title2: 22
        case .title3: 20
        case .callout: 16
        case .subheadline: 15
        case .footnote: 13
        case .caption: 12
        case .caption2: 11
        default: 17
        }
    }
}

extension View {
    /// The app's default text. The root and every cover use it.
    func yakRootFont() -> some View { font(.yak(.body)) }
}

/// The one filled control on a screen.
struct PrimaryButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        FilledLabel(configuration: configuration, text: .yakOnRust, fill: .yakRust)
    }
}

/// A quiet control next to the primary one.
struct SecondaryButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        FilledLabel(configuration: configuration, text: .primary, fill: .yakFill)
    }
}

/// A quiet control on the land.
struct LandButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        FilledLabel(configuration: configuration, text: .onLand, fill: .onLandFill)
    }
}

private struct FilledLabel: View {
    let configuration: ButtonStyleConfiguration
    let text: Color
    let fill: Color
    @Environment(\.isEnabled) private var isEnabled
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        configuration.label
            .font(.yak(.headline))
            .foregroundStyle(text)
            .multilineTextAlignment(.center)
            .frame(maxWidth: .infinity, minHeight: 32)
            .padding(.vertical, 10)
            .padding(.horizontal, 12)
            .background(fill, in: .rect(cornerRadius: 14))
            .opacity(isEnabled ? (configuration.isPressed ? 0.85 : 1) : 0.5)
            .scaleEffect(configuration.isPressed && !reduceMotion ? 0.97 : 1)
            .animation(.snappy(duration: 0.15), value: configuration.isPressed)
    }
}

/// A screen with its actions pinned to the bottom. At accessibility text sizes the actions follow the content
/// inside the scroll view instead, because pinned buttons of that size would cover half the screen.
struct ActionPage<Content: View, Actions: View>: View {
    @ViewBuilder let content: Content
    @ViewBuilder let actions: Actions
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 24) {
                content
                if dynamicTypeSize.isAccessibilitySize { actionStack }
            }
            .frame(maxWidth: 560, alignment: .leading)
            .frame(maxWidth: .infinity)
            .padding(24)
        }
        .safeAreaInset(edge: .bottom) {
            if !dynamicTypeSize.isAccessibilitySize {
                actionStack
                    .frame(maxWidth: 560)
                    .padding(.horizontal, 24)
                    .padding(.vertical, 12)
                    .frame(maxWidth: .infinity)
                    .background(Color.yakBackground)
            }
        }
        .background(Color.yakBackground.ignoresSafeArea())
    }

    private var actionStack: some View { VStack(spacing: 12) { actions } }
}
