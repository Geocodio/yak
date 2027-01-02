import CoreGraphics
import Testing

@testable import Yak

@Suite struct LandArrivalTests {
    private func answer(x: Any = 410.0, y: Any = 540.0, scale: Any = 0.6) -> [String: Any] {
        ["x": x, "y": y, "scale": scale]
    }

    @Test func thePageTellsWhereItsLandStands() {
        #expect(LandPlace(answer: answer()) == LandPlace(summit: CGPoint(x: 410, y: 540), scale: 0.6))
        #expect(
            LandPlace(answer: answer(x: 410, y: 540, scale: 1)) == LandPlace(summit: CGPoint(x: 410, y: 540), scale: 1))
    }

    @Test func thePageTellsWhetherItsYakCanBeSeen() {
        #expect(LandArrival(answer: answer())?.hasYak == true)
        #expect(LandArrival(answer: answer().merging(["isCovered": true]) { $1 })?.hasYak == false)
        #expect(LandArrival(answer: answer(scale: 0.0)) == nil)
    }

    @Test func anAnswerThatCannotBeDrawnCountsAsNoLand() {
        #expect(LandPlace(answer: nil) == nil)
        #expect(LandPlace(answer: "410") == nil)
        #expect(LandPlace(answer: ["x": 410.0, "y": 540.0]) == nil)
        #expect(LandPlace(answer: answer(x: Double.nan)) == nil)
        #expect(LandPlace(answer: answer(y: Double.infinity)) == nil)
        #expect(LandPlace(answer: answer(scale: 0.0)) == nil)
        #expect(LandPlace(answer: answer(scale: 1e-310)) == nil)
        #expect(LandPlace(answer: answer(scale: 1e9)) == nil)
        #expect(LandPlace(answer: answer(x: 1e300)) == nil)
    }

    @MainActor @Test func aPageThatNeverAnswersDoesNotHoldTheCover() async {
        let started = ContinuousClock.now
        let answer: Int? = await firstAnswer(within: .milliseconds(50)) {
            // Like a web view, this ignores that nobody waits any more.
            await withCheckedContinuation { continuation in
                Task.detached {
                    try? await Task.sleep(for: .seconds(20))
                    continuation.resume()
                }
            }
            return 1
        }
        #expect(answer == nil)
        #expect(started.duration(to: .now) < .seconds(10))
        #expect(await firstAnswer(within: .seconds(20)) { 2 } == 2)
    }

    @Test(arguments: [
        CGSize(width: 466, height: 678), CGSize(width: 669, height: 951), CGSize(width: 951, height: 669),
        CGSize(width: 1_210, height: 834), CGSize(width: 852, height: 393),
    ])
    func theWordsHaveRoomBelowTheSummit(size: CGSize) {
        let place = LandPlace.cover(size, hasLargeText: false)
        #expect(place.summit.x == size.width / 2)
        #expect(size.height - place.summit.y >= 170, "\(size)")
        #expect(place.summit.y - LandPlace.yakSide(at: place.scale) >= 60, "\(size)")
    }

    @Test func largeTextGetsMoreOfTheScreen() {
        let size = CGSize(width: 466, height: 678)
        #expect(
            LandPlace.cover(size, hasLargeText: true).summit.y < LandPlace.cover(size, hasLargeText: false).summit.y)
    }
}
