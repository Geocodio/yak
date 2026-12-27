import Foundation
import Testing

@testable import YakKit

@MainActor
struct ShellSignInTurnsTests {
    private let turns = ShellSignInTurns()
    private let main = UUID()
    private let preview = UUID()

    init() {
        turns.join(main)
        turns.join(preview)
    }

    private func land(_ webView: UUID) -> ShellSignInTurns.Turn { turns.landedOnLogin(webView, whenFree: {}) }

    @Test func theSecondWindowWaitsAndThenLoadsWithTheSessionOfTheFirst() {
        var isFree = false
        #expect(land(main) == .signIn)
        #expect(turns.landedOnLogin(preview, whenFree: { isFree = true }) == .wait)
        #expect(!isFree)
        turns.end(main, signedIn: true)
        #expect(isFree)
        #expect(land(preview) == .load)
    }

    @Test func aWindowWhoseLoadWithTheNewSessionFailsSignsInItself() {
        _ = land(main)
        turns.end(main, signedIn: true)
        #expect(land(preview) == .load)
        #expect(land(preview) == .signIn)
    }

    @Test func aWaitingWindowTakesOverWhenTheSignInFailed() {
        var next: [ShellSignInTurns.Turn] = []
        let third = UUID()
        turns.join(third)
        _ = land(main)
        for webView in [preview, third] {
            _ = turns.landedOnLogin(webView) { next.append(turns.landedOnLogin(webView, whenFree: {})) }
        }
        turns.end(main)
        #expect(next == [.signIn, .wait])
    }

    @Test func aClosedWindowKeepsNobodyWaiting() {
        var isFree = false
        _ = land(main)
        _ = turns.landedOnLogin(preview, whenFree: { isFree = true })
        turns.leave(main)
        #expect(isFree)
        #expect(land(preview) == .signIn)
    }

    @Test func aWindowThatStoppedWaitingIsNotCalled() {
        var isFree = false
        _ = land(main)
        _ = turns.landedOnLogin(preview, whenFree: { isFree = true })
        turns.end(preview)
        turns.end(main, signedIn: true)
        #expect(!isFree)
    }

    @Test func aWindowThatOpensLaterStartsWithTheSessionThatIsThere() {
        _ = land(main)
        turns.end(main, signedIn: true)
        let later = UUID()
        turns.join(later)
        #expect(land(later) == .signIn)
    }
}
