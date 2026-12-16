import AppKit
import Foundation
import QuickCore
import YakKit

/// What the app builds once at launch: the sessions of every installation and the store they share with the sign-in.
@MainActor
struct AppServices {
    let sessions: QuickSessions
    let instances: InstanceStore
    let files: any FileStore
    /// Application Support under the bundle id: the files of the app and the desktop socket.
    let supportFolder: URL
    private let appVersion: String
    private let systemDescription: String

    /// The standard defaults, the Keychain without a group, the real network, and files in Application Support under
    /// the bundle id.
    static func make() -> AppServices {
        let bundle = Bundle.main
        let version = bundle.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"
        let support = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appending(path: bundle.bundleIdentifier ?? "quick", directoryHint: .isDirectory)
        let system =
            "macOS \(ProcessInfo.processInfo.operatingSystemVersionString); \(DeviceDescription.hardwareModel())"
        let files = DiskFileStore(root: support)
        let tokens = KeychainTokenStore(accessGroup: nil)
        let defaults = UserDefaults.standard
        let instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        let uploads = MacUploadSessions(
            appBundleID: bundle.bundleIdentifier ?? "quick", files: files, clock: SystemClock())
        let environment = SessionEnvironment(
            http: URLSessionTransport(), webSockets: URLSessionWebSocketConnector(), files: files,
            clock: SystemClock(), makeID: UUID.init, appVersion: version, systemDescription: system,
            allowsInsecureRealtime: false, uploads: { uploads.link(for: $0) }, keepsLocalDataWhenSignedOut: true)
        let sessions = QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { NetworkPathWatcher().updates() })
        sessions.removed = { await uploads.remove($0) }
        return AppServices(
            sessions: sessions, instances: instances, files: files, supportFolder: support, appVersion: version,
            systemDescription: system)
    }

    /// A model for one opening of the Connect window. `didConnect` runs after the new installation is stored.
    func makeConnectModel(didConnect: @escaping @MainActor (Instance) -> Void) -> ConnectModel {
        let version = appVersion
        let system = systemDescription
        let pairing = Pairing(
            makeClient: {
                APIClient(
                    baseURL: $0, token: nil, transport: URLSessionTransport(), appVersion: version,
                    systemDescription: system)
            }, instances: instances, sleep: { try await Task.sleep(for: $0) }, platform: .mac)
        let sessions = sessions
        #if DEBUG
            let allowsLocalHTTP = true
        #else
            let allowsLocalHTTP = false
        #endif
        return ConnectModel(
            pairing: pairing, device: { DeviceDescription.thisMac(appVersion: version) },
            allowsLocalHTTP: allowsLocalHTTP, openURL: { NSWorkspace.shared.open($0) },
            connected: { instance in
                await sessions.add(instance)
                // `add` ignores a sign-in that a newer one replaced; the main window opens only for one that stays.
                if sessions.installations.contains(where: { $0.id == instance.id }) { didConnect(instance) }
            })
    }
}
