import Foundation
import Testing

@testable import YakKit

private let answer =
    #"{"redeemUrl":"https://yak.example.test/desktop/session","code":"yakmac_abcdefghijklmnopqrstuvwxyzabcdefghijklmnopqrstuv","expiresAt":"2026-12-15T10:00:00+00:00"}"#

private func client(_ transport: FakeTransport) -> APIClient {
    APIClient(
        baseURL: URL(string: "https://yak.example.test")!, token: "yakdev_abc", transport: transport,
        appVersion: "1.0.0", systemDescription: "27.2; Mac", sleep: { _ in })
}

@Test func desktopSessionPostsThePathToDesktopSession() async throws {
    let transport = FakeTransport(.json(201, answer))
    _ = try await client(transport).send(.desktopSession(path: "/threads/abc12345"))
    let request = try #require(await transport.requests.first)
    #expect(request.httpMethod == "POST" && request.url?.path == "/api/app/v1/desktop-session")
    let body = try #require(request.httpBody)
    #expect(try JSONDecoder().decode([String: String].self, from: body) == ["path": "/threads/abc12345"])
}

@Test func decodesTheCodeAnswer() async throws {
    let transport = FakeTransport(.json(201, answer))
    let result = try await client(transport).send(.desktopSession(path: "/threads/abc12345"))
    #expect(result.redeemUrl.absoluteString == "https://yak.example.test/desktop/session")
    #expect(result.code.hasPrefix("yakmac_"))
    #expect(result.expiresAt == Date(timeIntervalSince1970: 1_797_328_800))
    #expect(!String(describing: result).contains("yakmac_"))
}

@Test func aRefusedPathIsAnInvalidRequest() async throws {
    let transport = FakeTransport(.json(422, #"{"error":"validation_failed"}"#))
    do {
        _ = try await client(transport).send(.desktopSession(path: "//evil.example.test"))
        Issue.record("expected a failure")
    } catch {
        guard case .server(let apiError) = error else {
            Issue.record("wrong failure \(error)")
            return
        }
        #expect(apiError.status == 422 && apiError.code == "validation_failed")
    }
}
