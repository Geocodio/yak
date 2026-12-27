import Foundation
import Testing

@testable import YakKit

struct ShellRetryTests {
    @Test func theWaitGrowsAndStartsOverAfterAnAnswer() {
        var retry = ShellRetry()
        var waits: [Int] = []
        for _ in 0..<7 { waits.append(retry.failed()) }
        #expect(waits == [2, 4, 8, 16, 30, 60, 60])
        retry.succeeded()
        let first = retry.failed()
        #expect(first == 2)
    }

    @Test func aPageThatEndsTwiceInThirtySecondsStopsLoadingByItself() {
        var retry = ShellRetry()
        let start = Date(timeIntervalSince1970: 0)
        var reloads: [Bool] = []
        for seconds in [0, 29, 30] {
            reloads.append(retry.pageEnded(at: start.addingTimeInterval(TimeInterval(seconds))))
        }
        #expect(reloads == [true, false, true])
    }
}
