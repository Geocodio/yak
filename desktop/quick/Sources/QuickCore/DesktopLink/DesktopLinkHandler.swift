import Foundation
import YakKit

/// What the handler needs from the installations: their list, and a code minted with the stored sign-in. The main
/// window never sees a token; it only gets what this returns.
@MainActor
public protocol DesktopLinkSessions: AnyObject {
    func linkInstallations() async -> [DesktopLinkInstallation]
    var defaultInstallationID: UUID? { get }
    /// False when the stored installations could not be read, so an empty list does not mean nothing is paired.
    func isStoreReadable() async -> Bool
    func mintCode(for installation: UUID, path: String) async throws(APIFailure) -> DesktopSessionCode
}

/// Maps the requests of the main window to answers.
@MainActor
public final class DesktopLinkHandler {
    private let sessions: any DesktopLinkSessions
    private let openConnect: @MainActor () -> Void
    private let flushDrafts: @MainActor () async -> Void
    private let terminate: @MainActor () -> Void

    /// `flushDrafts` writes the text of an open window to disk; `terminate` quits the app from a later run loop turn.
    public init(
        sessions: any DesktopLinkSessions, openConnect: @escaping @MainActor () -> Void = {},
        flushDrafts: @escaping @MainActor () async -> Void = {}, terminate: @escaping @MainActor () -> Void = {}
    ) {
        self.sessions = sessions
        self.openConnect = openConnect
        self.flushDrafts = flushDrafts
        self.terminate = terminate
    }

    /// The answer line for one request line. Always an answer: a line that is not understood gets an error.
    public func answer(line: Data) async -> Data {
        switch DesktopLinkRequest.parse(line) {
        case .failure(let id, let code): return DesktopLinkAnswer.error(id: id, code).line
        case .request(let id, let request): return await answer(id: id, request).line
        }
    }

    /// Changes whenever the list the main window sees changes, so a notice is sent only for a real change.
    public func listSnapshot() async -> Data {
        await DesktopLinkAnswer.installations(
            id: "", sessions.linkInstallations(), defaultInstallation: sessions.defaultInstallationID,
            isStoreReadable: sessions.isStoreReadable()
        ).line
    }

    private func answer(id: String, _ request: DesktopLinkRequest) async -> DesktopLinkAnswer {
        switch request {
        case .installations:
            return await .installations(
                id: id, sessions.linkInstallations(), defaultInstallation: sessions.defaultInstallationID,
                isStoreReadable: sessions.isStoreReadable())
        case .openConnect:
            openConnect()
            return .ok(id: id)
        case .quit:
            await flushDrafts()
            terminate()
            return .ok(id: id)
        case .sessionCode(let installation, let path):
            return await mint(id: id, installation: installation, path: path)
        }
    }

    private func mint(id: String, installation: UUID, path: String) async -> DesktopLinkAnswer {
        guard let row = await sessions.linkInstallations().first(where: { $0.id == installation }) else {
            return .error(id: id, .unknownInstallation)
        }
        guard Self.isAcceptable(path: path) else { return .error(id: id, .refused) }
        switch row.state {
        case .signedOut: return .error(id: id, .signedOut)
        case .tooOld: return .error(id: id, .tooOld)
        case .unreachable: return .error(id: id, .unreachable)
        case .ready: break
        }
        do {
            let minted = try await sessions.mintCode(for: installation, path: path)
            return .sessionCode(id: id, redeemUrl: minted.redeemUrl.absoluteString, code: minted.code)
        } catch {
            return .error(id: id, Self.code(for: error))
        }
    }

    /// An absolute path of the installation: one slash first, not two (that is another host), no backslash, no control
    /// character, a bounded length. Anything else never reaches the server.
    static func isAcceptable(path: String) -> Bool {
        PlainPath.isAcceptable(path, maximumLength: DesktopLinkLimits.maxPathLength)
    }

    static func code(for failure: APIFailure) -> DesktopLinkErrorCode {
        switch failure {
        case .network, .notYak: .unreachable
        case .server(let error): error.status >= 500 ? .unreachable : .refused
        case .unauthorized: .signedOut
        case .appTooOld, .serverTooOld: .tooOld
        case .encodingFailed: .refused
        }
    }
}

extension QuickSessions: DesktopLinkSessions {
    public func linkInstallations() async -> [DesktopLinkInstallation] {
        var rows: [DesktopLinkInstallation] = []
        for instance in installations {
            let state: DesktopLinkInstallation.State =
                switch health(instance.id) {
                case .signedOut: .signedOut
                case .appTooOld, .serverTooOld: .tooOld
                case .offline, .notAnswering: .unreachable
                case .starting, .ready: .ready
                }
            let me = await session(instance.id)?.me()
            rows.append(
                DesktopLinkInstallation(
                    id: instance.id, name: instance.name, url: instance.url.absoluteString,
                    letter: InstanceInitial.make(name: instance.name, host: instance.url.host()), state: state,
                    previewHostSuffix: me?.previewHostSuffix))
        }
        return rows
    }

    public var defaultInstallationID: UUID? { defaultInstallation?.id }

    public func mintCode(for installation: UUID, path: String) async throws(APIFailure) -> DesktopSessionCode {
        await waitUntilSettled(installation, limit: DesktopLinkLimits.mintStartWait)
        guard let client = await session(installation)?.apiClient() else { throw .network(.notConnectedToInternet) }
        return try await client.send(.desktopSession(path: path))
    }
}
