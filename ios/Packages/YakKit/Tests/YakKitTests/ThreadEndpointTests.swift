import Foundation
import Testing

@testable import YakKit

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

private let sendKey = UUID(uuidString: "11111111-2222-3333-4444-555555555555")!
private let baseURL = URL(string: "https://yak.example.com")!

private func makeClient(_ transport: any HTTPTransport) -> APIClient {
    APIClient(
        baseURL: baseURL, token: "yakdev_abc", transport: transport, appVersion: "1.0.0",
        systemDescription: "27.2; iPhone19,4", sleep: { _ in })
}

private func encodedBody<R>(_ endpoint: Endpoint<R>) throws -> Data {
    guard let body = endpoint.body else { throw URLError(.zeroByteResource) }
    return try JSONEncoder().encode(body)
}

private func jsonBody<R>(_ endpoint: Endpoint<R>) throws -> [String: Any] {
    let data = try encodedBody(endpoint)
    return try #require(try JSONSerialization.jsonObject(with: data) as? [String: Any])
}

@Test func buildsTheEventsRequest() async throws {
    let transport = ScriptedTransport()
    await transport.on("GET threads/d0e515ef/events", try .scenario(200, "scenario-thread-events"))
    let page = try await makeClient(transport).send(.events("d0e515ef", after: 11, limit: 900))
    #expect(page.latestSequence == 14)
    let url = try #require(await transport.requests.first?.url)
    #expect(url.absoluteString == "https://yak.example.com/api/app/v1/threads/d0e515ef/events?after=11&limit=500")
}

@Test func clampsAfterAndLimit() {
    let endpoint = Endpoint<EventsPage>.events("a", after: -4, limit: 0)
    #expect(endpoint.query == [URLQueryItem(name: "after", value: "0"), URLQueryItem(name: "limit", value: "1")])
}

@Test func escapesIdentifiersInPaths() async throws {
    #expect(Endpoint<ThreadShow>.thread("../me").path == "threads/..%2Fme")
    let transport = ScriptedTransport()
    _ = try? await makeClient(transport).send(.thread("../me"))
    let url = try #require(await transport.requests.first?.url)
    #expect(url.absoluteString == "https://yak.example.com/api/app/v1/threads/..%2Fme")
}

@Test func keepsABasePathOnTheInstanceAddress() async throws {
    let transport = ScriptedTransport()
    let client = APIClient(
        baseURL: URL(string: "https://example.com/yak/")!, token: nil, transport: transport, appVersion: "1",
        systemDescription: "x", sleep: { _ in })
    _ = try? await client.send(.thread("a"))
    #expect(await transport.requests.first?.url?.absoluteString == "https://example.com/yak/api/app/v1/threads/a")
}

@Test func sendsAPlainMessageAsJSON() throws {
    let endpoint = Endpoint<MessageSendResult>.sendMessage(
        "d0e515ef", text: "Hi", model: nil, delivery: .afterTurn, sendKey: sendKey, attachments: [], references: [])
    #expect(endpoint.method == .post)
    #expect(endpoint.multipart == nil)
    let body = try jsonBody(endpoint)
    #expect(body as NSDictionary == ["message": "Hi", "send_key": sendKey.uuidString, "delivery": "after_turn"])
}

@Test func sendsTheEffortNextToTheModel() async throws {
    let json = Endpoint<MessageSendResult>.sendMessage(
        "d0e515ef", text: "Hi", model: "opus", effort: .xhigh, delivery: .steer, sendKey: sendKey, attachments: [],
        references: [])
    let body = try jsonBody(json)
    #expect(body["model"] as? String == "opus" && body["effort"] as? String == "xhigh")
    let file = MultipartBody.Part.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data("A".utf8))
    let multipart = Endpoint<MessageSendResult>.sendMessage(
        "d0e515ef", text: "Hi", model: "opus", effort: .max, delivery: .steer, sendKey: sendKey, attachments: [file],
        references: ["Image #1"])
    let text = String(decoding: try #require(multipart.multipart).encoded(), as: UTF8.self)
    #expect(text.contains("name=\"effort\"") && text.contains("max"))
}

@Test func sendsAttachmentsAsMultipartInOrder() async throws {
    let files: [MultipartBody.Part] = [
        .file(name: "x", fileName: "a.png", contentType: "image/png", data: Data("AAA".utf8)),
        .file(name: "x", fileName: "b.txt", contentType: "text/plain", data: Data("BBB".utf8)),
    ]
    let endpoint = Endpoint<MessageSendResult>.sendMessage(
        "d0e515ef", text: "Hi", model: "m", delivery: .steer, sendKey: sendKey, attachments: files,
        references: ["Image #1", "File #2"])
    let multipart = try #require(endpoint.multipart)
    #expect(multipart.boundary == "yak-\(sendKey.uuidString)")
    #expect(multipart == endpoint.multipart)
    let text = String(decoding: multipart.encoded(), as: UTF8.self)
    let markers = [
        "name=\"message\"", "name=\"model\"", "name=\"send_key\"", "name=\"delivery\"",
        "name=\"attachments[]\"; filename=\"a.png\"", "Image #1", "name=\"attachments[]\"; filename=\"b.txt\"",
        "File #2",
    ]
    var cursor = text.startIndex
    for marker in markers {
        let range = try #require(text.range(of: marker, range: cursor..<text.endIndex), "missing \(marker)")
        cursor = range.upperBound
    }
    #expect(text.hasSuffix("--yak-\(sendKey.uuidString)--\r\n"))
    #expect(text.contains("\r\n\r\nHi\r\n"))

    let transport = ScriptedTransport()
    _ = try? await makeClient(transport).send(endpoint)
    let request = try #require(await transport.requests.first)
    #expect(
        request.value(forHTTPHeaderField: "Content-Type") == "multipart/form-data; boundary=yak-\(sendKey.uuidString)")
    #expect(request.httpBody == multipart.encoded())
}

@Test func multipartNamesCannotBreakOutOfTheirQuotes() {
    let body = MultipartBody(
        parts: [.file(name: "a", fileName: "x\"\r\nInjected: 1.png", contentType: "image/png", data: Data())],
        boundary: "b")
    let text = String(decoding: body.encoded(), as: UTF8.self)
    #expect(text.contains("filename=\"x%22Injected: 1.png\""))
}

@Test func startThreadSendsExtraRepositoriesAsJSON() throws {
    let draft = NewThreadDraft(
        repo: "example/api", mode: "ask", repositories: [.init(repo: "example/web", role: "context")],
        claudeAccountId: 3, model: nil)
    let endpoint = Endpoint<ThreadCreated>.startThread(
        draft, description: "Fix it", sendKey: sendKey, attachments: [], references: [])
    let body = try jsonBody(endpoint)
    #expect(body["repo"] as? String == "example/api")
    #expect(body["description"] as? String == "Fix it")
    #expect(body["claude_account_id"] as? Int == 3)
    #expect(body["model"] == nil)
    #expect(body["send_key"] as? String == sendKey.uuidString)
    let repositories = try #require(body["repositories"] as? [[String: String]])
    #expect(repositories == [["repo": "example/web", "role": "context"]])
}

@Test func startThreadSendsEffort() throws {
    let draft = NewThreadDraft(repo: "example/api", mode: "fix", model: "opus", effort: .max)
    let endpoint = Endpoint<ThreadCreated>.startThread(
        draft, description: "d", sendKey: sendKey, attachments: [], references: [])
    #expect(try jsonBody(endpoint)["effort"] as? String == "max")
    let multipart = Endpoint<ThreadCreated>.startThread(
        draft, description: "d", sendKey: sendKey,
        attachments: [.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data())], references: [])
    let text = String(decoding: try #require(multipart.multipart).encoded(), as: UTF8.self)
    #expect(text.contains("name=\"effort\"\r\n\r\nmax"))
}

@Test func startThreadSendsThePullRequestNotTheBranch() throws {
    let draft = NewThreadDraft(repo: "example/api", mode: "fix", pullRequest: 412, branch: "try-new-hero")
    let body = try jsonBody(
        Endpoint<ThreadCreated>.startThread(draft, description: "d", sendKey: sendKey, attachments: [], references: []))
    #expect(body["pull_request"] as? Int == 412)
    #expect(body["branch"] == nil)
}

@Test func theWorkTitleIsNeverSent() throws {
    let draft = NewThreadDraft(repo: "example/api", mode: "fix", pullRequest: 412, workTitle: "New hero")
    let body = try jsonBody(
        Endpoint<ThreadCreated>.startThread(draft, description: "d", sendKey: sendKey, attachments: [], references: []))
    #expect(!body.keys.contains { $0.lowercased().contains("title") })
    let multipart = Endpoint<ThreadCreated>.startThread(
        draft, description: "d", sendKey: sendKey,
        attachments: [.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data())], references: [])
    let text = String(decoding: try #require(multipart.multipart).encoded(), as: UTF8.self)
    #expect(!text.contains("New hero"))
}

@Test func startThreadSendsTheBranchWithFilesToo() throws {
    let draft = NewThreadDraft(repo: "example/api", mode: "fix", branch: "try-new-hero")
    let json = try jsonBody(
        Endpoint<ThreadCreated>.startThread(draft, description: "d", sendKey: sendKey, attachments: [], references: []))
    #expect(json["branch"] as? String == "try-new-hero" && json["pull_request"] == nil)
    let multipart = Endpoint<ThreadCreated>.startThread(
        draft, description: "d", sendKey: sendKey,
        attachments: [.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data())], references: [])
    let text = String(decoding: try #require(multipart.multipart).encoded(), as: UTF8.self)
    #expect(text.contains("name=\"branch\"\r\n\r\ntry-new-hero"))
    #expect(!text.contains("name=\"pull_request\""))
    let pullRequest = Endpoint<ThreadCreated>.startThread(
        NewThreadDraft(repo: "example/api", mode: "fix", pullRequest: 412, branch: "x"), description: "d",
        sendKey: sendKey, attachments: [.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data())],
        references: [])
    let pullText = String(decoding: try #require(pullRequest.multipart).encoded(), as: UTF8.self)
    #expect(pullText.contains("name=\"pull_request\"\r\n\r\n412") && !pullText.contains("name=\"branch\""))
}

@Test func openWorkAsksForTheRepositoryAndTheSearch() {
    let endpoint = Endpoint<OpenWorkList>.openWork(repo: "example/web", search: "hero", number: 412)
    #expect(endpoint.path == "threads/new/existing-work")
    #expect(
        endpoint.query == [
            URLQueryItem(name: "repo", value: "example/web"), URLQueryItem(name: "search", value: "hero"),
            URLQueryItem(name: "number", value: "412"),
        ])
}

@Test func startThreadIndexesExtraRepositoriesInMultipart() throws {
    let draft = NewThreadDraft(
        repo: "example/api", mode: "ask", repositories: [.init(repo: "example/web", role: "context")])
    let endpoint = Endpoint<ThreadCreated>.startThread(
        draft, description: "d", sendKey: sendKey,
        attachments: [.file(name: "x", fileName: "a.png", contentType: "image/png", data: Data())],
        references: ["Image #1"])
    let text = String(decoding: try #require(endpoint.multipart).encoded(), as: UTF8.self)
    #expect(text.contains("name=\"repositories[0][repo]\"\r\n\r\nexample/web"))
    #expect(text.contains("name=\"repositories[0][role]\"\r\n\r\ncontext"))
    #expect(text.contains("name=\"attachment_refs[]\"\r\n\r\nImage #1"))
}

@Test func theThreadsRequestCarriesOnlyTheFilter() {
    #expect(Endpoint<ThreadList>.threads(filter: .mine).query == [URLQueryItem(name: "filter", value: "mine")])
    #expect(Endpoint<ThreadList>.threads(filter: .yak).query.map(\.name) == ["filter"])
}

@Test func escapesPlusAndAmpersandInTheSearch() async throws {
    let transport = ScriptedTransport()
    _ = try? await makeClient(transport).send(.search("c++ & x"))
    let url = try #require(await transport.requests.first?.url)
    #expect(url.absoluteString == "https://yak.example.com/api/app/v1/search?q=c%2B%2B%20%26%20x")
}

@Test func readsRetryAfterOnA429() async throws {
    let body = #"{"error":"rate_limited","message":"m"}"#
    func failure(_ header: String) async -> APIFailure? {
        let transport = FakeTransport(.json(429, body, headers: ["Retry-After": header]))
        do {
            _ = try await makeClient(transport).send(.thread("a"))
            return nil
        } catch { return error }
    }
    guard case .server(let error)? = await failure("12") else {
        Issue.record("not a server failure")
        return
    }
    #expect(error.retryAfterSeconds == 12)
    #expect(error.code == "rate_limited")
    for bad in ["abc", "-1", "99999", "1.5", ""] {
        guard case .server(let other)? = await failure(bad) else {
            Issue.record("not a server failure")
            return
        }
        #expect(other.retryAfterSeconds == nil, "\(bad)")
    }
}

@Test func readsRetryAfterOnA500() async throws {
    let transport = FakeTransport(
        .json(500, #"{"error":"unavailable","message":"m"}"#, headers: ["Retry-After": "90"]))
    do {
        _ = try await makeClient(transport).send(.thread("a"))
        Issue.record("no failure")
    } catch {
        guard case .server(let failure) = error else {
            Issue.record("not a server failure")
            return
        }
        #expect(failure.retryAfterSeconds == 90)
    }
}

@Test func updatesAQueuedMessageWithOnlyTheGivenKeys() throws {
    let endpoint = Endpoint<StatusResponse>.updateQueuedMessage("t", uuid: "u", mode: .steer, text: nil)
    #expect(try jsonBody(endpoint) as NSDictionary == ["mode": "steer"])
}

@Test func authorizesAChannelWithSnakeCaseKeys() throws {
    let endpoint = Endpoint<ChannelAuthorization>.authorizeChannel(socketID: "1.2", channelName: "private-thread.t")
    #expect(try jsonBody(endpoint) as NSDictionary == ["socket_id": "1.2", "channel_name": "private-thread.t"])
}

@Test func savesAThreadDraftWithItsBody() throws {
    let endpoint = Endpoint<EmptyResponse>.saveThreadDraft("t", body: "half a reply")
    #expect(try jsonBody(endpoint) as NSDictionary == ["body": "half a reply"])
}

private struct Row: Sendable, CustomTestStringConvertible {
    let name: String
    let method: Endpoint<EmptyResponse>.Method
    let path: String
    let query: [URLQueryItem]
    var testDescription: String { name }

    init<R>(_ name: String, _ endpoint: Endpoint<R>) {
        self.name = name
        method = Endpoint<EmptyResponse>.Method(rawValue: endpoint.method.rawValue)!
        path = endpoint.path
        query = endpoint.query
    }
}

private let rows: [Row] = [
    Row("threads", Endpoint<ThreadList>.threads(filter: .mine)),
    Row("thread", Endpoint<ThreadShow>.thread("t")),
    Row("markSeen", Endpoint<EmptyResponse>.markSeen("t")),
    Row("saveThreadDraft", Endpoint<EmptyResponse>.saveThreadDraft("t", body: "x")),
    Row("newThreadOptions", Endpoint<NewThreadOptions>.newThreadOptions()),
    Row(
        "startThread",
        Endpoint<ThreadCreated>.startThread(
            NewThreadDraft(repo: "r", mode: "m"), description: "d", sendKey: sendKey, attachments: [], references: [])),
    Row("repositoryAccess", Endpoint<RepositoryAccess>.repositoryAccess(repo: "r")),
    Row("events", Endpoint<EventsPage>.events("t", after: 0, limit: 10)),
    Row("event", Endpoint<ThreadEvent>.event("t", sequence: 7)),
    Row(
        "sendMessage",
        Endpoint<MessageSendResult>.sendMessage(
            "t", text: "x", model: nil, delivery: .steer, sendKey: sendKey, attachments: [], references: [])),
    Row("updateQueuedMessage", Endpoint<StatusResponse>.updateQueuedMessage("t", uuid: "u", mode: nil, text: "x")),
    Row("withdrawQueuedMessage", Endpoint<EmptyResponse>.withdrawQueuedMessage("t", uuid: "u")),
    Row("stopTurn", Endpoint<StatusResponse>.stopTurn("t")),
    Row("retryRestore", Endpoint<StatusResponse>.retryRestore("t")),
    Row("authorizeChannel", Endpoint<ChannelAuthorization>.authorizeChannel(socketID: "s", channelName: "c")),
]

private let expected: [String: (Endpoint<EmptyResponse>.Method, String)] = [
    "threads": (.get, "threads"),
    "thread": (.get, "threads/t"),
    "markSeen": (.post, "threads/t/seen"),
    "saveThreadDraft": (.put, "threads/t/draft"),
    "newThreadOptions": (.get, "threads/new"),
    "startThread": (.post, "threads"),
    "repositoryAccess": (.get, "threads/new/repository-access"),
    "events": (.get, "threads/t/events"),
    "event": (.get, "threads/t/events/7"),
    "sendMessage": (.post, "threads/t/messages"),
    "updateQueuedMessage": (.patch, "threads/t/queued-messages/u"),
    "withdrawQueuedMessage": (.delete, "threads/t/queued-messages/u"),
    "stopTurn": (.post, "threads/t/stop"),
    "retryRestore": (.post, "threads/t/restore/retry"),
    "authorizeChannel": (.post, "broadcasting/auth"),
]

@Test(arguments: rows) private func usesTheDocumentedMethodAndPath(_ row: Row) throws {
    let want = try #require(expected[row.name])
    #expect(row.method == want.0)
    #expect(row.path == want.1)
}

private func actionBody(_ endpoint: Endpoint<ThreadActionAnswer>) throws -> [String: Any]? {
    endpoint.body == nil ? nil : try jsonBody(endpoint)
}

@Test(arguments: [
    (ThreadWorkAction.retry, "retry", nil as [String: String]?),
    (.setUpAndContinue, "setup-and-continue", nil),
    (.cancel, "cancel", nil),
    (.move(repo: " example/web "), "move", ["repo": "example/web"]),
    (.requestReview, "request-review", nil),
    (.retryRender, "retry-render", nil),
    (.answerRepository(repo: "example/api"), "repository-answer", ["repo": "example/api"]),
    (.approve, "co-owner/approve", nil),
    (.requestChanges(feedback: " Please split it "), "co-owner/request-changes", ["feedback": "Please split it"]),
    (.reject, "co-owner/reject", nil),
    (.withdraw, "co-owner/withdraw", nil),
    (.checkAccess, "co-owner/check-access", nil),
    (.decline, "co-owner/decline", nil),
])
func buildsEveryThreadActionRequest(action: ThreadWorkAction, route: String, body: [String: String]?) throws {
    let endpoint = Endpoint<ThreadActionAnswer>.threadAction("d0e515ef", action)
    #expect(endpoint.method == .post && endpoint.path == "threads/d0e515ef/\(route)")
    #expect(try actionBody(endpoint) as NSDictionary? == body as NSDictionary?)
}

@Test func tagSendsTheUserIdWithASnakeCaseKey() throws {
    let endpoint = Endpoint<ThreadActionAnswer>.threadAction("d0e515ef", .tag(userID: 12))
    #expect(endpoint.path == "threads/d0e515ef/co-owner/tag")
    #expect(try jsonBody(endpoint) as NSDictionary == ["user_id": 12])
}

@Test func approveWaitsSixtySeconds() {
    #expect(Endpoint<ThreadActionAnswer>.threadAction("a", .approve).timeout == .seconds(60))
    #expect(Endpoint<ThreadActionAnswer>.threadAction("a", .retry).timeout == .seconds(15))
}

@Test func moveAndRepositoryAnswerTrimTheRepo() throws {
    let long = String(repeating: "a", count: 300)
    for action in [ThreadWorkAction.move(repo: long), .answerRepository(repo: long)] {
        let body = try jsonBody(Endpoint<ThreadActionAnswer>.threadAction("a", action))
        #expect((body["repo"] as? String)?.count == 255)
    }
}

@Test func feedbackIsCutAtFiveThousand() throws {
    let body = try jsonBody(
        Endpoint<ThreadActionAnswer>.threadAction("a", .requestChanges(feedback: String(repeating: "f", count: 6000))))
    #expect((body["feedback"] as? String)?.count == 5000)
}

@Test func theCandidatesRouteIsAGet() {
    let endpoint = Endpoint<CoOwnerCandidates>.threadCoOwnerCandidates("d0e515ef")
    #expect(endpoint.method == .get && endpoint.path == "threads/d0e515ef/co-owner/candidates" && endpoint.body == nil)
}

@Test func anActionAnswerDecodesStatusAndShow() async throws {
    let transport = ScriptedTransport()
    await transport.on(
        "POST threads/d0e515ef/retry",
        .json(200, String(decoding: try workShowData(["status": #""queued""#]), as: UTF8.self)))
    let answer = try await makeClient(transport).send(.threadAction("d0e515ef", .retry))
    #expect(answer.status == "queued" && answer.show.thread.id == "d0e515ef" && answer.show.latestSequence == 14)
}

@Test func onlyTheRepeatableActionsAreSafeToResend() {
    #expect(ThreadWorkAction.retry.isSafeToResend && ThreadWorkAction.approve.isSafeToResend)
    #expect(ThreadWorkAction.checkAccess.isSafeToResend && ThreadWorkAction.cancel.isSafeToResend)
    #expect(!ThreadWorkAction.move(repo: "a").isSafeToResend && !ThreadWorkAction.requestReview.isSafeToResend)
    #expect(!ThreadWorkAction.answerRepository(repo: "a").isSafeToResend)
}
