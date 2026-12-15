import Foundation

/// When a copy of the app started, so two copies started together agree on which one stays.
public struct LaunchStamp: Equatable, Sendable {
    public let date: Date?
    public let processIdentifier: Int32

    public init(date: Date?, processIdentifier: Int32) {
        self.date = date
        self.processIdentifier = processIdentifier
    }

    /// The earlier launch is older; on the same launch date the lower process identifier is. A copy with no known
    /// launch date counts as the newest.
    public func isOlder(than other: LaunchStamp) -> Bool {
        switch (date, other.date) {
        case (let mine?, let theirs?) where mine != theirs: mine < theirs
        case (nil, _?): false
        case (_?, nil): true
        default: processIdentifier < other.processIdentifier
        }
    }

    /// True when a running copy is older than this one, so this one quits.
    public static func shouldYield(mine: LaunchStamp, others: [LaunchStamp]) -> Bool {
        others.contains { $0.isOlder(than: mine) }
    }
}
