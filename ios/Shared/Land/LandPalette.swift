import SwiftUI

/// One color as numbers, so one light can turn into the next.
struct LandColor: Equatable, Sendable {
    var red, green, blue: Double

    init(red: Double, green: Double, blue: Double) {
        self.red = red
        self.green = green
        self.blue = blue
    }

    init(hex: String) {
        let value = UInt32(hex.dropFirst(), radix: 16) ?? 0
        red = Double((value >> 16) & 0xFF) / 255
        green = Double((value >> 8) & 0xFF) / 255
        blue = Double(value & 0xFF) / 255
    }

    func mixed(with other: LandColor, by share: Double) -> LandColor {
        LandColor(
            red: red + (other.red - red) * share, green: green + (other.green - green) * share,
            blue: blue + (other.blue - blue) * share)
    }

    func color(_ opacity: Double = 1) -> Color { Color(.sRGB, red: red, green: green, blue: blue, opacity: opacity) }
}

/// The colors of the land in one light.
struct LandPalette: Equatable, Sendable {
    /// From the top to the horizon. The last one is also the mist in the valleys.
    var sky: [LandColor]
    var sun: LandColor
    var ridges: [LandColor]
    var front: LandColor
    /// The place of the sun or the moon from the summit, in land units; down is positive.
    var sunAt: CGPoint
    var stars: Double

    private static let all: [TimeOfDay: LandPalette] = Dictionary(
        uniqueKeysWithValues: TimeOfDay.allCases.map { time in
            guard let colors = LandShape.shared.palettes[time.rawValue] else {
                preconditionFailure("land.json lacks the colors of a time of day")
            }
            return (
                time,
                LandPalette(
                    sky: colors.sky.map(LandColor.init), sun: LandColor(hex: colors.sun),
                    ridges: colors.ridges.map(LandColor.init), front: LandColor(hex: colors.front),
                    sunAt: CGPoint(x: colors.sunAt[0], y: colors.sunAt[1]), stars: colors.stars)
            )
        })

    static func of(_ time: TimeOfDay) -> LandPalette { all[time]! }

    func mixed(with other: LandPalette, by share: Double) -> LandPalette {
        LandPalette(
            sky: zip(sky, other.sky).map { $0.mixed(with: $1, by: share) }, sun: sun.mixed(with: other.sun, by: share),
            ridges: zip(ridges, other.ridges).map { $0.mixed(with: $1, by: share) },
            front: front.mixed(with: other.front, by: share),
            sunAt: CGPoint(
                x: sunAt.x + (other.sunAt.x - sunAt.x) * share, y: sunAt.y + (other.sunAt.y - sunAt.y) * share),
            stars: stars + (other.stars - stars) * share)
    }
}
