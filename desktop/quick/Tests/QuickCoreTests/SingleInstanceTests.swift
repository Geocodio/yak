import Foundation
import Testing

@testable import QuickCore

@Suite struct SingleInstanceTests {
    private let early = Date(timeIntervalSince1970: 100)
    private let late = Date(timeIntervalSince1970: 200)

    @Test func theOlderLaunchWins() {
        let older = LaunchStamp(date: early, processIdentifier: 900)
        let newer = LaunchStamp(date: late, processIdentifier: 100)
        #expect(older.isOlder(than: newer))
        #expect(!newer.isOlder(than: older))
    }

    @Test func theLowerProcessIdentifierWinsOnTheSameLaunchDate() {
        let first = LaunchStamp(date: early, processIdentifier: 100)
        let second = LaunchStamp(date: early, processIdentifier: 200)
        #expect(first.isOlder(than: second))
        #expect(!second.isOlder(than: first))
    }

    @Test func aCopyWithoutALaunchDateYields() {
        let known = LaunchStamp(date: early, processIdentifier: 900)
        let unknown = LaunchStamp(date: nil, processIdentifier: 100)
        #expect(known.isOlder(than: unknown))
        #expect(!unknown.isOlder(than: known))
    }

    @Test func iYieldOnlyToAnOlderCopy() {
        let mine = LaunchStamp(date: late, processIdentifier: 5)
        #expect(LaunchStamp.shouldYield(mine: mine, others: [LaunchStamp(date: early, processIdentifier: 9)]))
        #expect(!LaunchStamp.shouldYield(mine: mine, others: [LaunchStamp(date: late, processIdentifier: 9)]))
        #expect(!LaunchStamp.shouldYield(mine: mine, others: []))
    }
}
