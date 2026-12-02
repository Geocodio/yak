import Foundation

/// The pull request chip and the context ring of a thread, on the core thread.
///
/// Chip scenarios: `pr-open`, `pr-draft`, `pr-merged`, `pr-closed`, `pr-failing` (open with failing checks), `pr-several`
/// (three pull requests), `pr-unknown` (a state this build does not know) and `pr-long` (long repository and branch).
/// Ring scenarios: `ring-low` (31 percent), `ring-high` (84), `ring-nearly` (97), `ring-turn` (84 percent and a running
/// turn at 168 of 200 steps that can be raised), `ring-turn-user` (a turn a person started: no limit), `ring-steps-only`
/// (a limited turn and nothing measured yet), `ring-viewer` (a person who may not drive: the server sends no turn) and
/// `ring-viewer-turn` (the same person with a turn, for the sheet's own rule).
///
/// The step limit route mirrors the server: it answers `raised` with the numbers now, 409 `no_step_limit` when no turn
/// runs or the turn has no limit, 403 for a person who may not drive. A test changes what it answers with
/// `/__stub/context/`: `mode` (`ok`, `fail`, `slow`, `nolimit`, `limited`, `notfound`, `unauthorized`), `release` (lets a
/// held answer go; the limit changes only then), `end-turn` (the running turn ends), `log` (one line per request, and `answered` when a held answer left).
final class StubContextRing: StubFeature, @unchecked Sendable {
    /// The longest a held answer waits for the release, so a test that never releases it cannot hang the stub.
    static let longestHold = Duration.seconds(120)
    /// What "Add steps" adds, as the server's configuration.
    static let stepsToAdd = 300

    let name = "context"
    let scenarios = [
        "pr-open", "pr-draft", "pr-merged", "pr-closed", "pr-failing", "pr-several", "pr-unknown", "pr-long",
        "pr-unsafe",
        "ring-low", "ring-high", "ring-nearly", "ring-turn", "ring-turn-user", "ring-steps-only", "ring-viewer",
        "ring-viewer-turn", "ring-closed",
    ]

    private struct Turn {
        var steps: Int
        var limit: Int?
    }

    private struct State {
        var scenario = ""
        var turn: Turn?
        var mode = "ok"
        var isReleased = false
        var log: [String] = []
    }

    private let state = Locked(State())

    func reset() { state.set(State()) }

    func played(scenario: String) {
        state.mutate {
            $0.scenario = scenario
            switch scenario {
            case "ring-turn", "ring-steps-only", "ring-viewer-turn": $0.turn = Turn(steps: 168, limit: 200)
            case "ring-turn-user": $0.turn = Turn(steps: 142, limit: nil)
            default: break
            }
        }
    }

    // MARK: Control

    func control(_ request: StubRequest) -> StubReply? {
        let body = String(decoding: request.body, as: UTF8.self).trimmingCharacters(in: .whitespacesAndNewlines)
        switch (request.method, request.path) {
        case ("GET", "/__stub/context/log"):
            return text(state.get().log.joined(separator: "\n"))
        case ("POST", "/__stub/context/mode"):
            guard ["ok", "fail", "slow", "nolimit", "limited", "notfound", "unauthorized"].contains(body) else {
                return nil
            }
            state.mutate { $0.mode = body }
            return text("ok")
        case ("POST", "/__stub/context/end-turn"):
            state.mutate { $0.turn = nil }
            return text("ok")
        case ("POST", "/__stub/context/release"):
            state.mutate { $0.isReleased = true }
            return text("ok")
        default:
            return nil
        }
    }

    // MARK: Routes

    func answer(route: String, request: StubRequest, context: StubContext) -> StubReply? {
        guard scenarios.contains(context.scenario) else { return nil }
        let parts = route.split(separator: " ", maxSplits: 1).map(String.init)
        guard parts.count == 2 else { return nil }
        let path = parts[1].split(separator: "/").map(String.init)
        guard path.count >= 2, path[0] == "threads" else { return nil }
        switch (parts[0], Array(path.dropFirst(2))) {
        case ("GET", []): return show(context)
        case ("POST", ["step-limit"]): return addSteps(path[1], context)
        default: return nil
        }
    }

    private static func pullRequest(_ number: Int, _ repository: String, _ state: String, _ checks: Any) -> [String:
        Any]
    {
        [
            "number": number, "url": "https://github.com/\(repository)/pull/\(number)", "repository": repository,
            "state": state, "checks": checks,
        ]
    }

    private func pullRequests(for scenario: String) -> [[String: Any]]? {
        let none: Any = NSNull()
        switch scenario {
        case "pr-open": return [Self.pullRequest(2301, "example/web", "open", "passing")]
        case "pr-draft": return [Self.pullRequest(2301, "example/web", "draft", none)]
        case "pr-merged": return [Self.pullRequest(2301, "example/web", "merged", "passing")]
        case "pr-closed": return [Self.pullRequest(2301, "example/web", "closed", none)]
        case "pr-failing": return [Self.pullRequest(2301, "example/web", "open", "failing")]
        case "pr-unknown": return [Self.pullRequest(2301, "example/web", "queued", "failing")]
        case "pr-unsafe":
            return [
                [
                    "number": 2301, "url": "ftp://example.test/pull/2301", "repository": "example/web",
                    "state": "open", "checks": none,
                ]
            ]
        case "pr-long": return [Self.pullRequest(2301, "example/web", "open", "failing")]
        case "pr-several":
            return [
                Self.pullRequest(2301, "example/web", "open", "failing"),
                Self.pullRequest(88, "example/api", "merged", "passing"),
                Self.pullRequest(412, "example/docs", "closed", none),
            ]
        default: return nil
        }
    }

    /// What the session holds: the three rows of the web's popover, and the total the ring measures.
    private func usage(for scenario: String) -> [String: Any]? {
        switch scenario {
        case "ring-low": return ["tokens": 62_000, "input": 1_906, "cacheRead": 50_000, "cacheCreation": 10_094]
        case "ring-high", "ring-turn", "ring-viewer", "ring-viewer-turn", "ring-closed":
            return ["tokens": 168_420, "input": 1_906, "cacheRead": 142_310, "cacheCreation": 9_204]
        case "ring-nearly": return ["tokens": 194_000, "input": 2_000, "cacheRead": 170_000, "cacheCreation": 22_000]
        case "ring-turn-user": return ["tokens": 62_000, "input": 1_906, "cacheRead": 50_000, "cacheCreation": 10_094]
        default: return nil
        }
    }

    private func turn() -> [String: Any]? {
        guard let turn = state.get().turn else { return nil }
        return [
            "steps": turn.steps, "limit": turn.limit.map { $0 as Any } ?? NSNull(), "canAddSteps": turn.limit != nil,
            "stepsToAdd": Self.stepsToAdd,
        ]
    }

    private func show(_ context: StubContext) -> StubReply? {
        guard case .reply(200, let contentType, let body) = context.core(),
            var page = (try? JSONSerialization.jsonObject(with: body)) as? [String: Any]
        else { return nil }
        let scenario = context.scenario
        if let rows = pullRequests(for: scenario) { page["pullRequests"] = rows }
        if scenario == "pr-long", var thread = page["thread"] as? [String: Any] {
            thread["repo"] = "example-organization/a-repository-with-a-very-long-name-for-the-header"
            thread["branch"] = "yak/retry-failed-rows-when-the-geocoder-times-out-for-the-whole-batch"
            page["thread"] = thread
        }
        if scenario.hasPrefix("ring-") {
            var composer = page["composer"] as? [String: Any] ?? [:]
            composer["model"] = "sonnet"
            composer["contextWindows"] = ["default": 200_000, "sonnet": 200_000]
            composer["context"] = usage(for: scenario) ?? NSNull()
            if scenario == "ring-closed" {
                composer["state"] = "disabled_closed"
                if var thread = page["thread"] as? [String: Any] {
                    thread["status"] = "closed"
                    page["thread"] = thread
                }
            }
            let isViewer = scenario.hasPrefix("ring-viewer")
            if isViewer {
                page["canDrive"] = false
                composer["state"] = "readonly"
            }
            // The server sends a turn only while one runs, and a viewer's composer is read-only, not working.
            let turn = scenario == "ring-viewer" ? nil : turn()
            if turn != nil, !isViewer { composer["state"] = "working" }
            composer["turn"] = turn ?? NSNull()
            page["composer"] = composer
        }
        let edited = (try? JSONSerialization.data(withJSONObject: page)) ?? body
        return StubReply(answer: .reply(status: 200, contentType: contentType, body: edited))
    }

    private func addSteps(_ id: String, _ context: StubContext) -> StubReply? {
        state.mutate { $0.log.append("POST threads/\(id)/step-limit") }
        if context.scenario.hasPrefix("ring-viewer") {
            return failure(403, "forbidden", "You cannot do this on this thread.")
        }
        let current = state.get()
        switch current.mode {
        case "fail": return failure(500, "server_error", "Something went wrong.")
        case "limited": return failure(429, "rate_limited", "Too many requests.", headers: ["Retry-After": "120"])
        case "notfound": return failure(404, "not_found", "This thread does not exist.")
        case "unauthorized": return failure(401, "invalid_token", "This device is not signed in.")
        case "nolimit":
            // The turn has no limit now, so the next page says so too.
            state.mutate { $0.turn?.limit = nil }
            return noStepLimit()
        default: break
        }
        guard let turn = current.turn, let limit = turn.limit else { return noStepLimit() }
        // The answer carries the numbers after the raise; the limit itself rises when the answer leaves, so a held
        // request cannot change what the next poll of the page reads.
        let raised: [String: Any] = [
            "steps": turn.steps, "limit": limit + Self.stepsToAdd, "canAddSteps": true, "stepsToAdd": Self.stepsToAdd,
        ]
        let data =
            (try? JSONSerialization.data(withJSONObject: ["status": "raised", "added": Self.stepsToAdd, "turn": raised]))
            ?? Data("{}".utf8)
        let reply = StubReply(answer: .reply(status: 200, contentType: "application/json", body: data))
        if current.mode == "slow" { return held(reply) }
        raise()
        return reply
    }

    private func noStepLimit() -> StubReply {
        failure(409, "no_step_limit", "This thread has no step limit to raise right now.")
    }

    private func raise() {
        state.mutate {
            guard var turn = $0.turn, let limit = turn.limit else { return }
            turn.limit = limit + Self.stepsToAdd
            $0.turn = turn
        }
    }

    // MARK: Replies

    private func held(_ reply: StubReply) -> StubReply {
        var held = reply
        held.hold = { [state, weak self] in
            let deadline = ContinuousClock.now + Self.longestHold
            while !state.get().isReleased, ContinuousClock.now < deadline {
                try? await Task.sleep(for: .milliseconds(100))
            }
            self?.raise()
            // The log says when the held answer left, so a test waits for that and not for a guess.
            state.mutate { $0.log.append("answered") }
        }
        return held
    }

    private func text(_ string: String) -> StubReply {
        StubReply(answer: .reply(status: 200, contentType: "text/plain", body: Data(string.utf8)))
    }

    private func failure(_ status: Int, _ code: String, _ message: String, headers: [String: String] = [:])
        -> StubReply
    {
        StubReply(answer: Scenario.error(status, code, message), headers: headers)
    }
}
