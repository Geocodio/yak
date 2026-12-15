import Testing

@testable import QuickCore
@testable import YakKit

@Suite struct InstallationHealthTests {
    @Test(arguments: [
        (SessionStatus.starting, true, false, InstallationHealth.starting),
        (.active, true, false, .ready), (.active, false, false, .offline),
        (.active, false, true, .offline), (.active, true, true, .notAnswering),
        (.needsPairing, false, false, .signedOut), (.tokenUnreadable, true, false, .signedOut),
        (.appTooOld(minimum: 2), true, false, .appTooOld), (.serverTooOld, true, false, .serverTooOld),
    ])
    func health(status: SessionStatus, network: Bool, failed: Bool, expected: InstallationHealth) {
        #expect(
            InstallationHealth.resolve(status: status, hasNetwork: network, lastRequestFailed: failed) == expected)
    }
}
