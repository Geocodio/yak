import Foundation

/// When the menu asks an installation for its tasks again, and what an answer means.
public enum MenuRefresh {
    public enum Result: Equatable, Sendable {
        case answered
        /// `status` is nil for a failure of the network.
        case failed(status: Int?, retryAfter: Int?)
        case cancelled
    }

    public static let openInterval: Duration = .seconds(5)
    public static let closedInterval: Duration = .seconds(60)
    /// The closed rate while the desktop channel is subscribed: the channel brings the changes, the poll is a fallback.
    public static let closedChannelInterval: Duration = .seconds(300)

    /// The wait before the next request. A result without data (429, 401, 403, 404, anything the server answers other
    /// than a 5xx) never asks faster than the closed rate, and a 429 follows its Retry-After.
    public static func delay(after result: Result, isMenuOpen: Bool, isChannelLive: Bool = false) -> Duration {
        let usual = isMenuOpen ? openInterval : closedInterval
        switch result {
        case .answered, .cancelled: return isMenuOpen || !isChannelLive ? usual : closedChannelInterval
        case .failed(let status, let retryAfter):
            // A failed request is asked again at the usual rate: the slow wait is for a poll that answered.
            let rate = usual
            guard let status else { return rate }
            if (500..<600).contains(status) {
                return retryAfter.map { max(.seconds($0), rate) } ?? rate
            }
            if status == 429, let retryAfter { return max(.seconds(retryAfter), closedInterval) }
            return closedInterval
        }
    }

    /// The installation is left alone until the delay is over: the server answered without data, or asked to wait.
    /// A failure of the network or a bare 5xx keeps the usual rate and pauses nothing.
    public static func pauses(_ result: Result) -> Bool {
        guard case .failed(let status, let retryAfter) = result, let status else { return false }
        return !(500..<600).contains(status) || retryAfter != nil
    }

    /// Only the network failing or the server failing says the installation does not answer.
    public static func countsAsFailedRequest(_ result: Result) -> Bool {
        guard case .failed(let status, _) = result else { return false }
        guard let status else { return true }
        return (500..<600).contains(status)
    }
}

/// What the open menu does with new rows.
public enum MenuLayout {
    /// A change of the rows (one added, removed or moved) waits while the pointer is on a row, so the row under the
    /// pointer never moves; the text of the rows that stay changes in place at any time.
    public static func shouldRebuild(shown: [String], next: [String], hovered: String?) -> Bool {
        guard shown != next else { return false }
        return hovered == nil
    }
}
