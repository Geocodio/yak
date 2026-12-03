import Foundation
import Testing

@testable import YakStub

@Suite struct EmbedPagesRoutesTests {
    private let bearer = ["authorization": "Bearer stub-token"]
    private let deployments = "/app/embed/deployments"

    private func context(_ scenario: String) throws -> StubContext {
        var directory = URL(fileURLWithPath: #filePath)
        while directory.lastPathComponent != "ios" { directory.deleteLastPathComponent() }
        return StubContext(
            scenario: scenario, baseURL: "http://127.0.0.1:5555",
            fixtures: try StubFixtures(directory: directory.appendingPathComponent("fixtures")),
            threads: StubThreads(),
            core: {
                .reply(
                    status: 200, contentType: "application/json",
                    body: Data(#"{"web":{"embed":1,"pages":["deployments"]},"user":{}}"#.utf8))
            })
    }

    private func status(_ reply: StubReply?) -> Int {
        guard let reply, case .reply(let status, _, _) = reply.answer else { return 0 }
        return status
    }

    private func body(_ reply: StubReply?) -> String {
        guard let reply, case .reply(_, _, let data) = reply.answer else { return "" }
        return String(decoding: data, as: UTF8.self)
    }

    private func mint(_ feature: StubEmbed, _ scenario: String, path: String) throws -> StubReply? {
        let request = StubRequest(
            method: "POST", path: "/api/app/v1/web-session", headers: bearer, body: Data(#"{"path":"\#(path)"}"#.utf8))
        return feature.answer(route: "POST web-session", request: request, context: try context(scenario))
    }

    /// Signs a session in and loads `path`.
    private func load(_ feature: StubEmbed, _ scenario: String, path: String) throws -> StubReply? {
        let minted = try #require(try mint(feature, scenario, path: path))
        let code = try #require(
            (try JSONSerialization.jsonObject(with: Data(body(minted).utf8)) as? [String: Any])?["code"] as? String)
        let redeem = StubRequest(
            method: "POST", path: StubEmbed.redeemPath,
            headers: ["user-agent": "Mozilla/5.0 YakApp/1.0", "content-type": "application/x-www-form-urlencoded"],
            body: Data("code=\(code)".utf8))
        let redeemed = try #require(feature.web(redeem, context: try context(scenario)))
        let cookie = try #require(redeemed.headers["Set-Cookie"]?.split(separator: ";").first)
        let page = StubRequest(method: "GET", path: path, headers: ["cookie": String(cookie)])
        return feature.web(page, context: try context(scenario))
    }

    @Test(arguments: [
        "/app/embed/deployments", "/app/embed/deployments/a1B2c3D4", "/app/embed/pr-reviews",
        "/app/embed/pr-reviews/web/2301", "/app/embed/pr-reviews/example/web/2301",
    ])
    func everyPageOfBothAreasMintsAndServesThePageFormOfReady(path: String) throws {
        let reply = try load(StubEmbed(), "pages-basic", path: path)
        #expect(status(reply) == 200)
        let html = body(reply)
        #expect(html.contains(#"post({ type: "ready", url: location.pathname + location.search"#))
        #expect(!html.contains("threadId"))
        #expect(
            html.contains("/threads/d0e515ef") && html.contains(#"href="https://example.com/docs" target="_blank""#))
        #expect(html.contains("/deployments/a1B2c3D4") && html.contains("Post a link message"))
    }

    @Test(arguments: [
        "/deployments", "/app/embed/deployments/short", "/app/embed/deployments/a1B2c3D4/x",
        "/app/embed/pr-reviews/web",
        "/app/embed/pr-reviews/../2301", "/app/embed/settings",
    ])
    func anyOtherPathIsNotMinted(path: String) throws {
        #expect(status(try mint(StubEmbed(), "pages-basic", path: path)) == 422)
    }

    @Test func aDeploymentThatIsGoneAnswers404() throws {
        #expect(status(try load(StubEmbed(), "pages-basic", path: "/app/embed/deployments/g0ne0001")) == 404)
    }

    @Test func aPageNeedsTheSession() throws {
        let request = StubRequest(method: "GET", path: deployments, headers: [:])
        #expect(status(StubEmbed().web(request, context: try context("pages-basic"))) == 401)
    }

    @Test func theScenariosAnswerTheirOwnFailure() throws {
        #expect(status(try load(StubEmbed(), "pages-failed", path: deployments)) == 500)
        #expect(status(try load(StubEmbed(), "pages-refused", path: deployments)) == 403)
        #expect(status(try load(StubEmbed(), "pages-signed-out", path: deployments)) == 401)
        #expect(status(try mint(StubEmbed(), "pages-unknown", path: deployments)) == 422)
        // The thread page still mints under the unknown-page scenario.
        #expect(status(try mint(StubEmbed(), "pages-unknown", path: "/app/embed/threads/d0e515ef")) == 201)
    }

    @Test func aSlowPageIsHeldUntilItIsReleased() throws {
        let feature = StubEmbed()
        let reply = try #require(try load(feature, "pages-slow", path: deployments))
        #expect(reply.hold != nil)
        #expect(feature.control(StubRequest(method: "POST", path: "/__stub/embed/release")) != nil)
        #expect(feature.lock.withLock { feature.isReleased })
        feature.reset()
        #expect(!feature.lock.withLock { feature.isReleased })
    }

    @Test func pagesNoneTakesThePagesOutOfMeAndKeepsTheRest() throws {
        let me = StubReply(
            answer: .reply(
                status: 200, contentType: "application/json",
                body: Data(#"{"web":{"embed":1,"pages":["deployments"]},"user":{}}"#.utf8)))
        let edited = body(StubEmbed.meReply(me, scenario: "pages-none"))
        #expect(edited.contains("embed") && edited.contains("user") && !edited.contains("pages"))
        #expect(body(StubEmbed.meReply(me, scenario: "pages-basic")).contains("pages"))
    }
}
