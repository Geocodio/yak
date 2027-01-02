import Foundation

/// The light of the day on the clock of this device.
enum TimeOfDay: String, CaseIterable, Sendable {
    case morning, day, evening, night

    static func at(_ date: Date, calendar: Calendar = .current) -> TimeOfDay {
        let hour = calendar.component(.hour, from: date)
        return allCases.last { hour >= LandShape.shared.hour(of: $0) } ?? .night
    }

    static func nextChange(after date: Date, calendar: Calendar = .current) -> Date {
        let changes = allCases.compactMap {
            calendar.nextDate(
                after: date, matching: DateComponents(hour: LandShape.shared.hour(of: $0), minute: 0, second: 0),
                matchingPolicy: .nextTime)
        }
        return changes.min() ?? date.addingTimeInterval(3_600)
    }
}

/// The land in numbers, from the file the web app draws from too. Distances are in land units from the summit, where
/// the yak stands; up is positive.
struct LandShape: Decodable, Sendable {
    struct Ridge: Decodable, Sendable {
        /// How far below the summit it starts.
        let base: Double
        let height: Double
        /// How fast it passes by.
        let pace: Double
        let heights: [Double]
    }

    struct Colors: Decodable, Sendable {
        let sky: [String]
        let sun: String
        let ridges: [String]
        let front: String
        let sunAt: [Double]
        let stars: Double
    }

    let step: Double
    let front: [Double]
    /// From far to near.
    let ridges: [Ridge]
    let palettes: [String: Colors]
    private let hours: [String: Int]

    static let shared: LandShape = {
        guard let url = Bundle.main.url(forResource: "land", withExtension: "json"),
            let shape = try? JSONDecoder().decode(LandShape.self, from: Data(contentsOf: url))
        else { preconditionFailure("land.json is not in the bundle") }
        return shape
    }()

    func hour(of time: TimeOfDay) -> Int { hours[time.rawValue] ?? 0 }

    /// The height of a ridge line from 0 to 1. The line wraps round.
    func height(of line: [Double], at x: Double) -> Double {
        let count = Double(line.count)
        let turn = (x / step).truncatingRemainder(dividingBy: count)
        let place = turn < 0 ? turn + count : turn
        let index = Int(place) % line.count
        let between = place - place.rounded(.down)
        return (line[index] * (1 - between) + line[(index + 1) % line.count] * between) / 999
    }

    /// The top of a ridge above its own base, 0 being the farthest ridge. `pan` is how far the land has passed by.
    func ridgeTop(_ ridge: Int, at x: Double, pan: Double) -> Double {
        let line = ridges[ridge]
        return pow(height(of: line.heights, at: x - pan * line.pace + Double(ridge) * 97), 1.35) * line.height
            * rise(ridge, at: x)
    }

    /// The top of the front ridge. Smooth and highest at the summit, so the yak stands level.
    func frontTop(at x: Double) -> Double {
        -(58 * (1 - hill(x, 0, 210)) + (height(of: front, at: x + 300) - 0.5) * 26 * (1 - hill(x, 0, 34)))
    }

    private func rise(_ ridge: Int, at x: Double) -> Double {
        switch ridge {
        case 0: 0.6 + 1.12 * hill(x, 118, 105) + 0.34 * hill(x, -330, 120)
        case 1: 0.6 + 0.55 * hill(x, -215, 120) + 0.3 * hill(x, 330, 110)
        default: 0.6
        }
    }

    private func hill(_ x: Double, _ center: Double, _ width: Double) -> Double {
        exp(-pow(x - center, 2) / pow(width, 2))
    }
}
