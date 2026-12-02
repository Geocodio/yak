import Foundation
import Testing

@testable import YakStub

@Suite struct ContextRingRoutesTests {
    private let thread = "d0e515ef"
    private let show =
        #"{"thread":{"id":"d0e515ef","repo":"example/api"},"canDrive":true,"composer":{"state":"idle","model":"opus"}}"#

    private func context(_ scenario: String) throws -> StubContext {
        var directory = URL(fileURLWithPath: #filePath)
        while directory.lastPathComponent != "ios" { directory.deleteLastPathComponent() }
        return StubContext(
            scenario: scenario, baseURL: "http://127.0.0.1:5555",
            fixtures: try StubFixtures(directory: directory.appendingPathComponent("fixtures")),
            threads: StubThreads(),
            core: { .reply(status: 200, contentType: "application/json", body: Data(show.utf8)) })
    }

    private func started(_ scenario: String) throws -> (StubContextRing, StubContext) {
        let feature = StubContextRing()
        feature.reset()
        feature.played(scenario: scenario)
        return (feature, try context(scenario))
    }

    private func call(_ feature: StubContextRing, _ method: String, _ path: String, _ context: StubContext) throws
        -> (status: Int, object: [String: Any], headers: [String: String])
    {
        let request = StubRequest(method: method, path: "/api/app/v1/\(path)", headers: [:], body: Data())
        let reply = try #require(feature.answer(route: "\(method) \(path)", request: request, context: context))
        guard case .reply(let status, _, let body) = reply.answer else { return (0, [:], [:]) }
        return (status, (try? JSONSerialization.jsonObject(with: body)) as? [String: Any] ?? [:], reply.headers)
    }

    private func control(_ feature: StubContextRing, _ method: String, _ path: String, _ body: String = "") -> String? {
        let request = StubRequest(method: method, path: "/__stub/context/\(path)", headers: [:], body: Data(body.utf8))
        guard case .reply(200, _, let data)? = feature.control(request)?.answer else { return nil }
        return String(decoding: data, as: UTF8.self)
    }

    private func composer(_ object: [String: Any]) -> [String: Any] { object["composer"] as? [String: Any] ?? [:] }

    @Test func eachChipScenarioListsItsPullRequests() throws {
        for (scenario, count, state) in [
            ("pr-open", 1, "open"), ("pr-draft", 1, "draft"), ("pr-merged", 1, "merged"), ("pr-closed", 1, "closed"),
            ("pr-failing", 1, "open"), ("pr-several", 3, "open"), ("pr-unknown", 1, "queued"),
        ] {
            let (feature, context) = try started(scenario)
            let rows = try #require(
                try call(feature, "GET", "threads/\(thread)", context).object["pullRequests"] as? [[String: Any]])
            #expect(rows.count == count && rows.first?["state"] as? String == state, "\(scenario)")
        }
        let (feature, context) = try started("pr-failing")
        let row = try #require(
            (try call(feature, "GET", "threads/\(thread)", context).object["pullRequests"] as? [[String: Any]])?.first)
        #expect(row["checks"] as? String == "failing" && row["repository"] as? String == "example/web")
    }

    @Test func aLongThreadScenarioLengthensTheRepositoryAndTheBranch() throws {
        let (feature, context) = try started("pr-long")
        let thread = try #require(
            try call(feature, "GET", "threads/\(thread)", context).object["thread"] as? [String: Any])
        #expect((thread["repo"] as? String)?.count ?? 0 > 40 && (thread["branch"] as? String)?.count ?? 0 > 40)
    }

    @Test func theRingScenariosMeasureTheContextAgainstTheDefaultWindow() throws {
        for (scenario, tokens) in [("ring-low", 62_000), ("ring-high", 168_420), ("ring-nearly", 194_000)] {
            let (feature, context) = try started(scenario)
            let composer = composer(try call(feature, "GET", "threads/\(thread)", context).object)
            #expect((composer["context"] as? [String: Any])?["tokens"] as? Int == tokens, "\(scenario)")
            #expect((composer["contextWindows"] as? [String: Int])?["sonnet"] == 200_000)
            #expect(composer["turn"] is NSNull)
        }
    }

    @Test func aTurnScenarioIsWorkingAndCarriesTheServersTurnShape() throws {
        let (feature, context) = try started("ring-turn")
        let composer = composer(try call(feature, "GET", "threads/\(thread)", context).object)
        let turn = try #require(composer["turn"] as? [String: Any])
        #expect(composer["state"] as? String == "working")
        #expect(turn["steps"] as? Int == 168 && turn["limit"] as? Int == 200)
        #expect(turn["canAddSteps"] as? Bool == true && turn["stepsToAdd"] as? Int == 300)
    }

    @Test func aTurnAPersonStartedHasNoLimit() throws {
        let (feature, context) = try started("ring-turn-user")
        let turn = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(turn["limit"] is NSNull && turn["canAddSteps"] as? Bool == false)
        let answer = try call(feature, "POST", "threads/\(thread)/step-limit", context)
        #expect(answer.status == 409 && answer.object["error"] as? String == "no_step_limit")
    }

    @Test func aViewerGetsNoTurnFromTheServerAndAForbiddenAnswer() throws {
        let (feature, context) = try started("ring-viewer")
        let page = try call(feature, "GET", "threads/\(thread)", context).object
        #expect(page["canDrive"] as? Bool == false && composer(page)["turn"] is NSNull)
        #expect(composer(page)["state"] as? String == "readonly")
        let answer = try call(feature, "POST", "threads/\(thread)/step-limit", context)
        #expect(answer.status == 403 && answer.object["error"] as? String == "forbidden")
        let (other, otherContext) = try started("ring-viewer-turn")
        #expect(composer(try call(other, "GET", "threads/\(thread)", otherContext).object)["turn"] is [String: Any])
    }

    @Test func raisingAnswersLikeTheServerAndTheNextShowCarriesTheNewLimit() throws {
        let (feature, context) = try started("ring-turn")
        let answer = try call(feature, "POST", "threads/\(thread)/step-limit", context)
        let turn = try #require(answer.object["turn"] as? [String: Any])
        #expect(answer.status == 200 && answer.object["status"] as? String == "raised")
        #expect(answer.object["added"] as? Int == 300 && turn["limit"] as? Int == 500 && turn["steps"] as? Int == 168)
        let shown = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(shown["limit"] as? Int == 500)
        #expect(control(feature, "GET", "log") == "POST threads/\(thread)/step-limit")
    }

    @Test func aHeldRaiseChangesTheLimitOnlyWhenTheAnswerLeaves() async throws {
        let (feature, context) = try started("ring-turn")
        _ = control(feature, "POST", "mode", "slow")
        let request = StubRequest(
            method: "POST", path: "/api/app/v1/threads/\(thread)/step-limit", headers: [:], body: Data())
        let reply = try #require(
            feature.answer(route: "POST threads/\(thread)/step-limit", request: request, context: context))
        let hold = try #require(reply.hold)
        let beforeTurn = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(beforeTurn["limit"] as? Int == 200)
        _ = control(feature, "POST", "release")
        await hold()
        let afterTurn = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(afterTurn["limit"] as? Int == 500)
        #expect(control(feature, "GET", "log")?.hasSuffix("answered") == true)
    }

    @Test func theFailureModesAnswerTheServersErrors() throws {
        let (feature, context) = try started("ring-turn")
        for (mode, status, code) in [
            ("fail", 500, "server_error"), ("limited", 429, "rate_limited"), ("notfound", 404, "not_found"),
            ("unauthorized", 401, "invalid_token"),
        ] {
            _ = control(feature, "POST", "mode", mode)
            let answer = try call(feature, "POST", "threads/\(thread)/step-limit", context)
            #expect(answer.status == status && answer.object["error"] as? String == code, "\(mode)")
        }
        _ = control(feature, "POST", "mode", "limited")
        #expect(try call(feature, "POST", "threads/\(thread)/step-limit", context).headers["Retry-After"] == "120")
        let shown = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(shown["limit"] as? Int == 200)
    }

    @Test func nothingToRaiseAnswers409AndTheNextShowHasNoLimit() throws {
        let (feature, context) = try started("ring-turn")
        _ = control(feature, "POST", "mode", "nolimit")
        let answer = try call(feature, "POST", "threads/\(thread)/step-limit", context)
        #expect(answer.status == 409 && answer.object["error"] as? String == "no_step_limit")
        let shown = try #require(
            composer(try call(feature, "GET", "threads/\(thread)", context).object)["turn"] as? [String: Any])
        #expect(shown["limit"] is NSNull && shown["canAddSteps"] as? Bool == false)
    }

    @Test func theClosedScenarioIsClosedWithContext() throws {
        let (feature, context) = try started("ring-closed")
        let page = try call(feature, "GET", "threads/\(thread)", context).object
        #expect((page["thread"] as? [String: Any])?["status"] as? String == "closed")
        #expect(composer(page)["state"] as? String == "disabled_closed" && composer(page)["turn"] is NSNull)
        #expect((composer(page)["context"] as? [String: Any])?["tokens"] as? Int == 168_420)
    }

    @Test func anUnsafeLinkScenarioAndEndingTheTurn() throws {
        let (feature, context) = try started("pr-unsafe")
        let rows = try #require(
            try call(feature, "GET", "threads/\(thread)", context).object["pullRequests"] as? [[String: Any]])
        #expect(rows.first?["url"] as? String == "ftp://example.test/pull/2301")
        let (other, otherContext) = try started("ring-turn")
        #expect(control(other, "POST", "end-turn") == "ok")
        #expect(composer(try call(other, "GET", "threads/\(thread)", otherContext).object)["turn"] is NSNull)
    }

    @Test func otherScenariosAreLeftAlone() throws {
        let feature = StubContextRing()
        feature.played(scenario: "paired")
        let request = StubRequest(method: "GET", path: "/api/app/v1/threads/\(thread)", headers: [:], body: Data())
        #expect(try feature.answer(route: "GET threads/\(thread)", request: request, context: context("paired")) == nil)
    }
}
