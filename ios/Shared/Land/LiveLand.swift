import SwiftUI

/// The land with the yak on its summit, in the light of this moment. It moves only while something is in progress.
struct LiveLand: View {
    var place: LandPlace
    /// The land passes by, because something is in progress.
    var isPassing = false
    /// The haze of a device that is offline.
    var isHazy = false
    /// The share of a wait that is left, which the ring around the sun shows.
    var countdown: Double?
    var hasYak = true
    /// Leads from this land to the one on a page, which has not passed by.
    var isArriving = false

    @State private var time = TimeOfDay.at(.now)
    @State private var lastTime = TimeOfDay.at(.now)
    @State private var light = 1.0
    @State private var clock = LandClock()
    @State private var isSettling = false
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    private var passes: Bool { isPassing && !reduceMotion }

    var body: some View {
        TimelineView(.animation(paused: !passes && !isSettling)) { timeline in
            LandCanvas(
                place: place, light: light, haze: isHazy ? 1 : 0, countdown: countdown ?? 0,
                panShare: isArriving ? 0 : 1, from: .of(lastTime), to: .of(time), hasCountdown: countdown != nil,
                pan: clock.pan(at: timeline.date, isPassing: passes))
        }
        .animation(reduceMotion ? nil : .easeInOut(duration: 1.2), value: isHazy)
        .animation(reduceMotion ? nil : .linear(duration: 1), value: countdown)
        .overlay(alignment: .topLeading) { if hasYak { YakOnSummit(place: place) } }
        .accessibilityHidden(true)
        .allowsHitTesting(false)
        .onChange(of: passes) { isSettling = true }
        .task(id: passes) {
            guard isSettling, (try? await Task.sleep(for: .seconds(2))) != nil else { return }
            isSettling = passes
        }
        .task {
            // A screen can stay open into the evening, or come back after a night.
            while !Task.isCancelled {
                let now = TimeOfDay.at(.now)
                if now != time {
                    (lastTime, time, light) = (time, now, reduceMotion ? 1 : 0)
                    withAnimation(.linear(duration: 2)) { light = 1 }
                }
                let wait = min(60, max(1, TimeOfDay.nextChange(after: .now).timeIntervalSinceNow))
                do { try await Task.sleep(for: .seconds(wait)) } catch { return }
            }
        }
    }
}

/// The yak stands still on the summit.
struct YakOnSummit: View {
    var place: LandPlace

    var body: some View {
        let side = LandPlace.yakSide(at: place.scale)
        Image(.yakFigure).resizable().frame(width: side, height: side)
            .offset(x: place.summit.x - side / 2, y: place.summit.y + 3 * place.scale - side)
            .accessibilityHidden(true)
            .allowsHitTesting(false)
    }
}

/// How far the land has passed by. It starts and stops softly.
@MainActor
private final class LandClock {
    /// Land units in one second, as on the web.
    private static let pace = 26.0
    private var pan = 0.0
    private var energy = 0.0
    private var last: Date?

    func pan(at date: Date, isPassing: Bool) -> Double {
        // After a pause the land goes on from where it was.
        let seconds = min(0.05, max(0, date.timeIntervalSince(last ?? date)))
        last = date
        energy += ((isPassing ? 1 : 0) - energy) * min(1, seconds * 4.5)
        pan -= seconds * Self.pace * energy
        return pan
    }
}

/// What SwiftUI moves by itself: the place, the light, the haze and the ring.
private struct LandCanvas: View, Animatable {
    var place: LandPlace
    var light: Double
    var haze: Double
    var countdown: Double
    var panShare: Double
    let from: LandPalette
    let to: LandPalette
    let hasCountdown: Bool
    let pan: Double

    typealias Pair = AnimatablePair
    nonisolated var animatableData:
        Pair<Pair<CGPoint.AnimatableData, Double>, Pair<Pair<Double, Double>, Pair<Double, Double>>>
    {
        get { Pair(Pair(place.summit.animatableData, place.scale), Pair(Pair(light, haze), Pair(countdown, panShare))) }
        set {
            place.summit.animatableData = newValue.first.first
            place.scale = newValue.first.second
            (light, haze) = (newValue.second.first.first, newValue.second.first.second)
            (countdown, panShare) = (newValue.second.second.first, newValue.second.second.second)
        }
    }

    var body: some View {
        Canvas { context, size in
            LandDrawing.draw(
                LandMoment(
                    palette: from.mixed(with: to, by: light), pan: pan * panShare, haze: haze,
                    countdown: hasCountdown ? countdown : nil), at: place, in: context, size: size)
        }
    }
}
