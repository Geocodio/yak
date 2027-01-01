import Foundation
import Testing

@testable import Yak

@Suite struct ScanGateTests {
    private enum Event {
        case sees(String)
        case loses(String)
        case cardCloses
    }

    /// The seconds at which a code gets through.
    private func accepted(_ events: [(second: Double, event: Event)]) -> [Double] {
        var gate = ScanGate()
        var seconds: [Double] = []
        for (second, event) in events {
            let now = Date(timeIntervalSince1970: second)
            switch event {
            case .sees(let code): if gate.accepts(code, at: now) { seconds.append(second) }
            case .loses(let code): gate.left(code, at: now)
            case .cardCloses: gate.open()
            }
        }
        return seconds
    }

    @Test func oneCodeAtATime() {
        #expect(accepted([(0, .sees("a")), (1, .sees("a")), (2, .sees("b"))]) == [0])
    }

    @Test func aDismissedCodeThatStaysInThePictureIsIgnored() {
        // The camera loses a code for a moment while the hand shakes.
        #expect(
            accepted([
                (0, .sees("a")), (4, .cardCloses), (5, .sees("a")), (6, .loses("a")), (6.3, .sees("a")),
                (9, .sees("a")),
            ]) == [0])
    }

    @Test func aDismissedCodeCountsAgainAfterItLeftThePicture() {
        #expect(accepted([(0, .sees("a")), (4, .cardCloses), (5, .loses("a")), (6.5, .sees("a"))]) == [0, 6.5])
    }

    @Test func aCodeThatLeftBehindTheCardCountsAgain() {
        #expect(accepted([(0, .sees("a")), (1, .loses("a")), (4, .cardCloses), (5, .sees("a"))]) == [0, 5])
    }

    @Test func anotherCodeCountsAtOnce() {
        #expect(accepted([(0, .sees("a")), (4, .cardCloses), (4.1, .sees("b"))]) == [0, 4.1])
    }
}
