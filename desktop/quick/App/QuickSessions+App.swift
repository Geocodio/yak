import Foundation
import QuickCore
import YakKit

extension QuickSessions {
    /// The sessions of this app: the standard defaults, the Keychain without a group, the real network, and files in
    /// Application Support under the bundle id.
    static func makeForApp() -> QuickSessions {
        let bundle = Bundle.main
        let version = bundle.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"
        let support = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appending(path: bundle.bundleIdentifier ?? "quick", directoryHint: .isDirectory)
        let system = "macOS \(ProcessInfo.processInfo.operatingSystemVersionString); \(hardwareModel())"
        let files = DiskFileStore(root: support)
        let tokens = KeychainTokenStore(accessGroup: nil)
        let defaults = UserDefaults.standard
        let instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        let environment = SessionEnvironment(
            http: URLSessionTransport(), webSockets: URLSessionWebSocketConnector(), files: files,
            clock: SystemClock(), makeID: UUID.init, appVersion: version, systemDescription: system,
            allowsInsecureRealtime: false, keepsLocalDataWhenSignedOut: true)
        return QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { NetworkPathWatcher().updates() })
    }

    private static func hardwareModel() -> String {
        var size = 0
        sysctlbyname("hw.model", nil, &size, nil, 0)
        var bytes = [CChar](repeating: 0, count: size)
        sysctlbyname("hw.model", &bytes, &size, nil, 0)
        return String(decoding: bytes.prefix { $0 != 0 }.map { UInt8(bitPattern: $0) }, as: UTF8.self)
    }
}
