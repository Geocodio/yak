import Foundation

/// How long the shell waits before it asks a Yak that does not answer again, and when a page that ended loads again.
public struct ShellRetry: Equatable, Sendable {
    private static let delays = [2, 4, 8, 16, 30]
    private static let steadyDelay = 60
    /// A page that ends twice in this time would end again.
    public static let reloadWindow: TimeInterval = 30

    private var failures = 0
    private var lastReloadAt: Date?

    public init() {}

    /// Seconds until the next try: 2, 4, 8, 16, 30, then 60 every time.
    public mutating func failed() -> Int {
        defer { failures += 1 }
        return failures < Self.delays.count ? Self.delays[failures] : Self.steadyDelay
    }

    public mutating func succeeded() { failures = 0 }

    /// iOS ended the process of the page. True when the page may load again by itself.
    public mutating func pageEnded(at now: Date) -> Bool {
        if let lastReloadAt, now.timeIntervalSince(lastReloadAt) < Self.reloadWindow { return false }
        lastReloadAt = now
        return true
    }
}
