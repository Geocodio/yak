import Foundation
import Testing

@testable import Yak

/// The numbers come from `resources/js/land/landShape.ts`, so the app and the web draw the same land.
@Suite struct LandShapeTests {
    private static let places = [-330, -97.5, 0, 118, 801]

    @Test(arguments: [
        (0, [131.7588, 87.7887, 117.0697, 166.7561, 25.5340]),
        (1, [90.3206, 37.2787, 34.3209, 67.5610, 29.3237]),
        (2, [36.3432, 20.3481, 16.7850, 64.0864, 26.7949]),
        (3, [34.9067, 19.1666, 27.5956, 35.7314, 37.8368]),
    ])
    func aRidgeIsAsHighAsOnTheWeb(ridge: Int, heights: [Double]) {
        for (x, height) in zip(Self.places, heights) {
            #expect(abs(LandShape.shared.ridgeTop(ridge, at: x, pan: 40) - height) < 0.01, "ridge \(ridge) at \(x)")
        }
    }

    @Test func theFrontIsAsHighAsOnTheWeb() {
        for (x, height) in [(-400, -58.4502), (-50, -7.6303), (0, 0), (10.5, -0.1425), (333, -52.8781)] {
            #expect(abs(LandShape.shared.frontTop(at: x) - height) < 0.01, "front at \(x)")
        }
    }

    @Test func theLandComesRoundWithoutAStep() {
        let shape = LandShape.shared
        #expect(abs(shape.height(of: shape.front, at: 1_599.99) - shape.height(of: shape.front, at: 0)) < 0.001)
        #expect(shape.height(of: shape.front, at: -3_200) == shape.height(of: shape.front, at: 0))
    }

    private var calendar: Calendar {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = TimeZone(identifier: "Europe/Copenhagen")!
        return calendar
    }

    private func clock(_ hour: Int, _ minute: Int = 0, day: Int = 5) -> Date {
        calendar.date(from: DateComponents(year: 2026, month: 3, day: day, hour: hour, minute: minute))!
    }

    @Test(arguments: [
        (0, 0, TimeOfDay.night), (4, 59, .night), (5, 0, .morning), (9, 59, .morning), (10, 0, .day), (16, 59, .day),
        (17, 0, .evening), (20, 59, .evening), (21, 0, .night), (23, 59, .night),
    ])
    func theLightFollowsTheClock(hour: Int, minute: Int, light: TimeOfDay) {
        #expect(TimeOfDay.at(clock(hour, minute), calendar: calendar) == light)
    }

    @Test func theNextLightComesOnTheHour() {
        #expect(TimeOfDay.nextChange(after: clock(9, 59), calendar: calendar) == clock(10))
        #expect(TimeOfDay.nextChange(after: clock(10), calendar: calendar) == clock(17))
        #expect(TimeOfDay.nextChange(after: clock(23, 30), calendar: calendar) == clock(5, day: 6))
    }

    @Test func eachLightHasItsColors() {
        for time in TimeOfDay.allCases {
            let palette = LandPalette.of(time)
            #expect(palette.sky.count == 3 && palette.ridges.count == 4, "\(time)")
        }
        #expect(LandPalette.of(.night).stars > 0.5)
        #expect(LandPalette.of(.day).stars == 0)
    }
}
