import SwiftUI

/// Where the land stands in its view.
struct LandPlace: Equatable, Sendable {
    /// The summit, in points from the top left corner.
    var summit: CGPoint
    /// Points per land unit.
    var scale: Double
}

/// One moment of the land.
struct LandMoment: Equatable, Sendable {
    var palette: LandPalette
    /// How far the land has passed by, in land units.
    var pan = 0.0
    /// From 0, clear air, to 1, the haze of being offline.
    var haze = 0.0
    /// The share of the wait that is left, as a ring around the sun.
    var countdown: Double?
}

/// Draws the land the way `resources/js/land/drawLand.ts` does, with its sky.
enum LandDrawing {
    private static let black = LandColor(red: 0, green: 0, blue: 0)
    private static let stars: [(x: Double, y: Double, size: Double)] = (0..<70).map { index in
        let number = Double(index)
        return (
            (number * 0.618034).truncatingRemainder(dividingBy: 1),
            (number * 0.41421).truncatingRemainder(dividingBy: 1), 0.35 + Double(index * 7 % 10) / 14
        )
    }

    static func draw(_ moment: LandMoment, at place: LandPlace, in context: GraphicsContext, size: CGSize) {
        // A view that is not laid out yet has no land to draw.
        guard size.width > 0, size.height > 0, place.scale > 0 else { return }
        let palette = moment.palette
        let bounds = CGRect(origin: .zero, size: size)

        let hazySky = palette.sky.map { $0.mixed(with: palette.sky[1], by: moment.haze * 0.4) }
        context.fill(
            Path(bounds),
            with: .linearGradient(
                Gradient(stops: zip(hazySky, [0, 0.56, 0.96]).map { Gradient.Stop(color: $0.color(), location: $1) }),
                startPoint: .zero, endPoint: CGPoint(x: 0, y: max(place.summit.y, 40))))
        drawSun(moment, at: place, in: context, size: size)
        for ridge in LandShape.shared.ridges.indices {
            drawRidge(ridge, moment: moment, at: place, in: context, size: size)
        }
        drawFront(palette, at: place, in: context, size: size)
    }

    private static func drawSun(
        _ moment: LandMoment, at place: LandPlace, in context: GraphicsContext, size: CGSize
    ) {
        let palette = moment.palette
        let clear = 1 - moment.haze
        let center = CGPoint(
            x: place.summit.x + palette.sunAt.x * place.scale, y: place.summit.y + palette.sunAt.y * place.scale)
        func circle(_ radius: Double) -> Path {
            Path(ellipseIn: CGRect(x: center.x - radius, y: center.y - radius, width: radius * 2, height: radius * 2))
        }
        let glow = (palette.stars > 0.6 ? 0.14 : 0.42) * (1 - moment.haze * 0.6)
        context.fill(
            Path(CGRect(origin: .zero, size: size)),
            with: .radialGradient(
                Gradient(colors: [palette.sun.color(glow), palette.sun.color(0)]), center: center, startRadius: 0,
                endRadius: 230 * place.scale))
        if palette.stars > 0.02 {
            for star in stars {
                let side = star.size * max(0.7, place.scale) * 2
                let origin = CGPoint(x: star.x * size.width, y: star.y * (place.summit.y - 80 * place.scale))
                context.fill(
                    Path(ellipseIn: CGRect(origin: origin, size: CGSize(width: side, height: side))),
                    with: .color(.white.opacity(palette.stars * (1 - star.y) * (0.3 + 0.7 * clear))))
            }
        }
        context.fill(circle(15 * place.scale), with: .color(palette.sun.color(0.25 + 0.75 * clear)))
        guard let countdown = moment.countdown else { return }
        let radius = 27 * place.scale
        context.stroke(circle(radius), with: .color(palette.sun.color(0.28)), lineWidth: 2)
        var left = Path()
        left.addArc(
            center: center, radius: radius, startAngle: .degrees(-90),
            endAngle: .degrees(-90 + 360 * min(1, max(0.001, countdown))), clockwise: false)
        context.stroke(left, with: .color(palette.sun.color()), style: StrokeStyle(lineWidth: 2, lineCap: .round))
    }

    private static func drawRidge(
        _ ridge: Int, moment: LandMoment, at place: LandPlace, in context: GraphicsContext, size: CGSize
    ) {
        let shape = LandShape.shared
        let line = shape.ridges[ridge]
        let bottom = place.summit.y + line.base * place.scale
        var highest = bottom
        let path = outline(size: size) { x in
            let top = shape.ridgeTop(ridge, at: (x - place.summit.x) / place.scale, pan: moment.pan)
            let y = bottom - top * place.scale
            highest = min(highest, y)
            return y
        }
        let mist = moment.palette.sky[2]
        let color = moment.palette.ridges[ridge].mixed(with: mist, by: moment.haze * 0.42)
        context.fill(
            path,
            with: .linearGradient(
                Gradient(colors: [color.color(), color.mixed(with: mist, by: 0.62 - 0.1 * Double(ridge)).color()]),
                startPoint: CGPoint(x: 0, y: highest), endPoint: CGPoint(x: 0, y: bottom + 14 * place.scale)))
    }

    private static func drawFront(
        _ palette: LandPalette, at place: LandPlace, in context: GraphicsContext, size: CGSize
    ) {
        let path = outline(size: size) { x in
            place.summit.y - LandShape.shared.frontTop(at: (x - place.summit.x) / place.scale) * place.scale
        }
        let colors = [
            palette.front.mixed(with: palette.ridges[3], by: 0.35), palette.front,
            palette.front.mixed(with: black, by: 0.14),
        ]
        context.fill(
            path,
            with: .linearGradient(
                Gradient(colors: colors.map { $0.color() }),
                startPoint: CGPoint(x: 0, y: place.summit.y - 10 * place.scale),
                endPoint: CGPoint(x: 0, y: max(size.height, place.summit.y + 70))))
    }

    /// The area under a line across the whole width.
    private static func outline(size: CGSize, top: (Double) -> Double) -> Path {
        var path = Path()
        path.move(to: CGPoint(x: -4, y: size.height))
        for x in stride(from: -4, through: size.width + 5.5, by: 1.5) { path.addLine(to: CGPoint(x: x, y: top(x))) }
        path.addLine(to: CGPoint(x: size.width + 5.5, y: size.height))
        path.closeSubpath()
        return path
    }
}

/// The land as one still picture, for widgets, Live Activities and screens where nothing is in progress.
struct StillLand: View {
    var time: TimeOfDay
    /// The summit from the top left corner, for the size of the view.
    var place: (CGSize) -> LandPlace

    var body: some View {
        Canvas(opaque: false) { context, size in
            LandDrawing.draw(LandMoment(palette: .of(time)), at: place(size), in: context, size: size)
        }
        .accessibilityHidden(true)
        .allowsHitTesting(false)
    }
}

extension LandPlace {
    /// Where the land stands on a screen that has words below the summit. Large text gets more of the screen.
    static func cover(_ size: CGSize, hasLargeText: Bool) -> LandPlace {
        let isLow = size.height < 560
        return LandPlace(
            summit: CGPoint(x: size.width / 2, y: size.height * (hasLargeText ? 0.26 : isLow ? 0.46 : 0.55)),
            scale: min(hasLargeText ? 0.7 : 1, size.height / 620))
    }

    /// The side of the square that the yak on the summit is drawn in, as on the web.
    static func yakSide(at scale: Double) -> Double { 74 * (0.43 + 0.37 * scale) }
}

extension LandPlace {
    /// Reads the answer of a page about its own land. Nil for anything that cannot be drawn.
    init?(answer: Any?) {
        guard let answer = answer as? [String: Any], let x = (answer["x"] as? NSNumber)?.doubleValue,
            let y = (answer["y"] as? NSNumber)?.doubleValue, let scale = (answer["scale"] as? NSNumber)?.doubleValue,
            abs(x) < 100_000, abs(y) < 100_000, (0.01...10).contains(scale)
        else { return nil }
        self.init(summit: CGPoint(x: x, y: y), scale: scale)
    }
}

/// Where the land of a page stands, so that the land of the app can hand over to it.
struct LandArrival: Equatable {
    var place: LandPlace
    /// Whether the yak of the page can be seen. On a low screen the message box covers it.
    var hasYak: Bool

    init?(answer: Any?) {
        guard let place = LandPlace(answer: answer) else { return nil }
        self.place = place
        hasYak = (answer as? [String: Any])?["isCovered"] as? Bool != true
    }
}
