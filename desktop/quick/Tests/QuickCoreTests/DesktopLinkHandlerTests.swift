import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@MainActor
private final class FakeSessions: DesktopLinkSessions {
    var rows: [DesktopLinkInstallation] = []
    var defaultID: UUID?
    var failure: APIFailure?
    var isReadable = true
    private(set) var minted: [(installation: UUID, path: String)] = []

    func linkInstallations() async -> [DesktopLinkInstallation] { rows }
    var defaultInstallationID: UUID? { defaultID }
    func isStoreReadable() async -> Bool { isReadable }

    func mintCode(for installation: UUID, path: String) async throws(APIFailure) -> DesktopSessionCode {
        minted.append((installation, path))
        if let failure { throw failure }
        return DesktopSessionCode(
            redeemUrl: URL(string: "https://yak.example.test/desktop/redeem")!, code: "c0de",
            expiresAt: Date(timeIntervalSince1970: 1_800_000_060))
    }
}

@MainActor @Suite struct DesktopLinkHandlerTests {
    private let installation = UUID(uuidString: "11111111-2222-3333-4444-555555555555")!
    private let sessions = FakeSessions()

    private func row(_ state: DesktopLinkInstallation.State) -> DesktopLinkInstallation {
        DesktopLinkInstallation(
            id: installation, name: "Acme", url: "https://yak.example.test", letter: "A", state: state,
            previewHostSuffix: "preview.example.test")
    }

    private func ask(
        _ type: String, installation: String? = nil, path: String? = nil, connect: @escaping @MainActor () -> Void = {}
    ) async throws -> [String: Any] {
        var request: [String: Any] = ["id": "r1", "type": type]
        if let installation { request["installation"] = installation }
        if let path { request["path"] = path }
        let line = try JSONSerialization.data(withJSONObject: request)
        let handler = DesktopLinkHandler(sessions: sessions, openConnect: connect)
        let reply = await handler.answer(line: line)
        return try #require(JSONSerialization.jsonObject(with: reply) as? [String: Any])
    }

    @Test func theListComesFromTheSessions() async throws {
        sessions.rows = [row(.ready)]
        sessions.defaultID = installation
        let answer = try await ask("installations")
        #expect((answer["installations"] as? [[String: Any]])?.count == 1)
        #expect(answer["defaultInstallation"] as? String == installation.uuidString)
    }

    @Test func anUnreadableStoreIsReported() async throws {
        sessions.isReadable = false
        #expect(try await ask("installations")["isStoreReadable"] as? Bool == false)
        sessions.isReadable = true
        #expect(try await ask("installations")["isStoreReadable"] as? Bool == true)
    }

    @Test func aCodeIsMintedForTheAskedPath() async throws {
        sessions.rows = [row(.ready)]
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/threads/abc12345")
        #expect(answer["code"] as? String == "c0de")
        #expect(answer["redeemUrl"] as? String == "https://yak.example.test/desktop/redeem")
        #expect(sessions.minted.count == 1)
        #expect(sessions.minted.first?.installation == installation)
        #expect(sessions.minted.first?.path == "/threads/abc12345")
    }

    @Test func aSignedOutInstallationAnswersSignedOut() async throws {
        sessions.rows = [row(.signedOut)]
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "signedOut")
        #expect(answer["code"] == nil)
        #expect(sessions.minted.isEmpty)
    }

    @Test func aTooOldInstallationAnswersTooOldAndMintsNothing() async throws {
        sessions.rows = [row(.tooOld)]
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "tooOld")
        #expect(sessions.minted.isEmpty)
    }

    @Test func anUnreachableInstallationAnswersUnreachableAndMintsNothing() async throws {
        sessions.rows = [row(.unreachable)]
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "unreachable")
        #expect(sessions.minted.isEmpty)
    }

    @Test func anUnknownInstallationAnswersUnknownInstallation() async throws {
        sessions.rows = [row(.ready)]
        let answer = try await ask("sessionCode", installation: UUID().uuidString, path: "/")
        #expect(answer["error"] as? String == "unknownInstallation")
        #expect(sessions.minted.isEmpty)
    }

    @Test func aServerRefusalAnswersRefused() async throws {
        sessions.rows = [row(.ready)]
        sessions.failure = .server(APIError(status: 403, code: "forbidden", message: "", details: [:]))
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "refused")
    }

    @Test func aNetworkFailureAnswersUnreachable() async throws {
        sessions.rows = [row(.ready)]
        sessions.failure = .network(.notConnectedToInternet)
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "unreachable")
    }

    @Test func aServerErrorAnswersUnreachable() async throws {
        sessions.rows = [row(.ready)]
        sessions.failure = .server(APIError(status: 503, code: "unavailable", message: "", details: [:]))
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "unreachable")
    }

    @Test func aRevokedSignInAnswersSignedOut() async throws {
        sessions.rows = [row(.ready)]
        sessions.failure = .unauthorized(code: "device_revoked")
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "signedOut")
    }

    @Test func anOldServerOrAppAnswersTooOld() async throws {
        sessions.rows = [row(.ready)]
        sessions.failure = .serverTooOld(current: 1)
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: "/")
        #expect(answer["error"] as? String == "tooOld")
    }

    @Test(arguments: [
        "threads/x", "https://other.test/", "//other.test/x", "", "/a\nb", "/a\\b", "/\u{7f}",
        "/" + String(repeating: "a", count: 3000),
    ])
    func aPathThatIsNotAbsoluteIsRefusedLocally(path: String) async throws {
        sessions.rows = [row(.ready)]
        let answer = try await ask("sessionCode", installation: installation.uuidString, path: path)
        #expect(answer["error"] as? String == "refused")
        #expect(sessions.minted.isEmpty)
    }

    @Test func openConnectShowsTheConnectWindow() async throws {
        var shown = 0
        let answer = try await ask("openConnect", connect: { shown += 1 })
        #expect(answer["ok"] as? Bool == true)
        #expect(shown == 1)
    }

    @Test func quitFlushesTheDraftsThenTerminatesAndAnswersOk() async throws {
        var steps: [String] = []
        let line = try JSONSerialization.data(withJSONObject: ["id": "q1", "type": "quit"])
        let handler = DesktopLinkHandler(
            sessions: sessions, flushDrafts: { steps.append("flush") }, terminate: { steps.append("terminate") })
        let reply = await handler.answer(line: line)
        let answer = try #require(JSONSerialization.jsonObject(with: reply) as? [String: Any])
        #expect(answer["ok"] as? Bool == true)
        #expect(answer["id"] as? String == "q1")
        #expect(steps == ["flush", "terminate"])
    }

    @Test func garbageAnswersAnErrorAndDoesNotCrash() async {
        let handler = DesktopLinkHandler(sessions: sessions)
        let reply = await handler.answer(line: Data("\u{0}{{{".utf8))
        let object = try? JSONSerialization.jsonObject(with: reply) as? [String: Any]
        #expect(object?["error"] as? String == "badRequest")
    }

    @Test func theChangeSnapshotFollowsTheList() async {
        let handler = DesktopLinkHandler(sessions: sessions)
        sessions.rows = [row(.ready)]
        let before = await handler.listSnapshot()
        #expect(await handler.listSnapshot() == before)
        sessions.rows = [row(.signedOut)]
        #expect(await handler.listSnapshot() != before)
    }
}
