import Testing

@testable import QuickCore

struct PanelLifecycleTests {
    @Test func itStartsClosed() {
        let lifecycle = PanelLifecycle()
        #expect(!lifecycle.isOpen)
        #expect(!lifecycle.isFading)
    }

    @Test func openingAClosedPanelCancelsNothing() {
        var lifecycle = PanelLifecycle()
        let result1 = lifecycle.open()
        #expect(!result1)
        #expect(lifecycle.isOpen)
    }

    @Test func closingFadesAndTheFadeEndsOnce() {
        var lifecycle = PanelLifecycle()
        _ = lifecycle.open()
        guard case .fade(let generation) = lifecycle.close(reduceMotion: false) else {
            Issue.record("a fade was expected")
            return
        }
        #expect(!lifecycle.isOpen)
        #expect(lifecycle.isFading)
        let result2 = lifecycle.fadeFinished(generation)
        #expect(result2)
        #expect(!lifecycle.isFading)
        let result3 = lifecycle.fadeFinished(generation)
        #expect(!result3)
    }

    @Test func reduceMotionClosesAtOnceWithNoFade() {
        var lifecycle = PanelLifecycle()
        _ = lifecycle.open()
        let result4 = lifecycle.close(reduceMotion: true)
        #expect(result4 == .immediately)
        #expect(!lifecycle.isFading)
        #expect(!lifecycle.isOpen)
    }

    @Test func closingAClosedOrFadingPanelDoesNothing() {
        var lifecycle = PanelLifecycle()
        let result5 = lifecycle.close(reduceMotion: false)
        #expect(result5 == .none)
        _ = lifecycle.open()
        _ = lifecycle.close(reduceMotion: false)
        let result6 = lifecycle.close(reduceMotion: false)
        #expect(result6 == .none)
    }

    @Test func reopeningDuringTheFadeCancelsItAndALateFinishIsIgnored() {
        var lifecycle = PanelLifecycle()
        _ = lifecycle.open()
        guard case .fade(let generation) = lifecycle.close(reduceMotion: false) else { return }
        let result7 = lifecycle.open()
        #expect(result7)
        #expect(lifecycle.isOpen)
        let result8 = lifecycle.fadeFinished(generation)
        #expect(!result8)
        #expect(lifecycle.isOpen)
    }

    @Test func aSecondCloseAfterAReopenGetsItsOwnFade() {
        var lifecycle = PanelLifecycle()
        _ = lifecycle.open()
        guard case .fade(let first) = lifecycle.close(reduceMotion: false) else { return }
        _ = lifecycle.open()
        guard case .fade(let second) = lifecycle.close(reduceMotion: false) else { return }
        #expect(first != second)
        let result9 = lifecycle.fadeFinished(first)
        #expect(!result9)
        let result10 = lifecycle.fadeFinished(second)
        #expect(result10)
    }
}
