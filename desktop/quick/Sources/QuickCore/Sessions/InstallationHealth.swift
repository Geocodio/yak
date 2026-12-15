import YakKit

/// How one Yak installation is doing, in the words the menu and the panel show.
public enum InstallationHealth: Equatable, Sendable {
    case starting, ready, offline, notAnswering, signedOut, appTooOld, serverTooOld

    /// The network decides before a failed request does: with no network a failure is expected.
    public static func resolve(status: SessionStatus, hasNetwork: Bool, lastRequestFailed: Bool) -> InstallationHealth {
        switch status {
        case .starting: .starting
        case .needsPairing, .tokenUnreadable: .signedOut
        case .appTooOld: .appTooOld
        case .serverTooOld: .serverTooOld
        case .active:
            if !hasNetwork { .offline } else if lastRequestFailed { .notAnswering } else { .ready }
        }
    }
}
