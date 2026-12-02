import Foundation
import Testing

@testable import YakKit

private func pullRequest(_ number: Int = 2301, state: String = "open", checks: String? = nil) -> ShownPullRequest {
    ShownPullRequest(
        number: number, url: "https://github.com/example/web/pull/\(number)", repository: "example/web", state: state,
        checks: checks)
}

private func composer(
    model: String? = "sonnet", tokens: Int? = nil, windows: [String: Int] = ["default": 200_000, "sonnet": 200_000],
    turn: ComposerTurn? = nil
) -> Composer {
    Composer(
        state: .idle, model: model, models: [], nextAttachmentNumber: 1,
        context: tokens.map { ContextUsage(tokens: $0, input: 1_906, cacheRead: 142_310, cacheCreation: 9_204) },
        contextWindows: windows, turn: turn)
}

// MARK: Decoding

@Test func theServersComposerFixtureCarriesTheTurnAndAnEmptyPullRequestList() throws {
    let show = try JSONDecoder().decode(ThreadShow.self, from: Fixtures.data("thread-composer"))
    #expect(show.pullRequests == [])
    let turn = try #require(show.composer.turn)
    #expect(turn == ComposerTurn(steps: 262, limit: 300, canAddSteps: true, stepsToAdd: 300))
    #expect(show.composer.context == nil && show.composer.contextWindows["default"] == 200_000)
}

@Test func anOlderServerSendsNoPullRequestsNoTurnAndNoContext() throws {
    let show = try decoded(ThreadShow.self, "scenario-overview-thread-show")
    #expect(show.pullRequests == nil && show.composer.turn == nil && show.composer.context == nil)
    #expect(show.composer.contextWindows.isEmpty)
    #expect(PullRequestChip.make(show.pullRequests) == nil && ContextRing.make(composer: show.composer) == nil)
}

@Test func theStepLimitFixtureDecodes() throws {
    let answer = try JSONDecoder().decode(StepLimitAnswer.self, from: Fixtures.data("thread-step-limit"))
    #expect(answer.status == "raised" && answer.added == 300)
    #expect(answer.turn == ComposerTurn(steps: 262, limit: 600, canAddSteps: true, stepsToAdd: 300))
}

@Test func aBrokenPullRequestRowIsDroppedAndTheRestStay() throws {
    var object = try #require(
        try JSONSerialization.jsonObject(with: Fixtures.data("thread-composer")) as? [String: Any])
    object["pullRequests"] = [
        ["number": 7, "url": "https://github.com/example/web/pull/7", "repository": "example/web", "state": "merged"],
        ["url": "no number"],
    ]
    let show = try JSONDecoder().decode(ThreadShow.self, from: JSONSerialization.data(withJSONObject: object))
    #expect(show.pullRequests?.map(\.number) == [7])
}

// MARK: The chip

@Test func theChipFollowsTheStateOfTheFirstPullRequest() {
    let cases: [(String, String?, PullRequestChip.Kind)] = [
        ("open", nil, .open), ("open", "passing", .open), ("open", "pending", .open),
        ("open", "failing", .checksFailing),
        ("draft", nil, .draft), ("draft", "failing", .checksFailing), ("merged", "failing", .merged),
        ("closed", "failing", .closed), ("merged", nil, .merged), ("closed", nil, .closed),
    ]
    for (state, checks, kind) in cases {
        #expect(
            PullRequestChip.make([pullRequest(state: state, checks: checks)])?.kind == kind,
            "\(state) \(checks ?? "none")")
    }
}

@Test func theStateAloneSurvivesFailingChecks() {
    #expect(PullRequestChip.make([pullRequest(state: "open", checks: "failing")])?.stateKind == .open)
    #expect(PullRequestChip.make([pullRequest(state: "draft", checks: "failing")])?.stateKind == .draft)
    #expect(PullRequestChip.make([pullRequest(state: "merged", checks: "failing")])?.stateKind == .merged)
}

@Test func aStateFromTheFutureIsANeutralChipWithTheNumber() {
    for state in ["queued", "", "ready_for_review"] {
        let chip = PullRequestChip.make([pullRequest(2301, state: state, checks: "failing")])
        #expect(chip?.kind == .neutral && chip?.number == 2301)
    }
}

@Test func anUnknownStateKeepsTheServersWordInTheChip() {
    #expect(PullRequestChip.make([pullRequest(state: "auto_merge")])?.unknownStateWord == "Auto merge")
    #expect(PullRequestChip.make([pullRequest(state: "queued")])?.unknownStateWord == "Queued")
    #expect(PullRequestChip.make([pullRequest(state: "")])?.unknownStateWord == nil)
    #expect(PullRequestChip.make([pullRequest(state: "open")])?.unknownStateWord == nil)
}

@Test func noListOrAnEmptyListHidesTheChip() {
    #expect(PullRequestChip.make(nil) == nil)
    #expect(PullRequestChip.make([]) == nil)
}

@Test func severalPullRequestsShowTheFirstWithPlusNAndOpenTheList() {
    let one = PullRequestChip.make([pullRequest(1)])
    #expect(one?.extraLabel == nil && one?.opensList == false)
    let two = PullRequestChip.make([pullRequest(1), pullRequest(2)])
    #expect(two?.number == 1 && two?.extraLabel == "+1" && two?.opensList == true)
    #expect(PullRequestChip.make([pullRequest(1), pullRequest(2), pullRequest(3), pullRequest(4)])?.extraLabel == "+3")
}

// MARK: The ring

@Test func noContextAndNoLimitedTurnHidesTheRing() {
    #expect(ContextRing.make(composer: composer()) == nil)
    #expect(ContextRing.make(composer: composer(tokens: 0)) == nil)
    #expect(ContextRing.make(composer: composer(turn: ComposerTurn(steps: 12))) == nil)
    #expect(ContextRing.make(composer: composer(tokens: 100, windows: [:])) == nil)
}

@Test func theRingFractionToneAndCaptionFollowTheWebsSteps() {
    let low = ContextRing.make(composer: composer(tokens: 62_000))
    #expect(low?.percent == 31 && low?.tone == .normal && low?.caption == .percent(31) && low?.fraction == 0.31)
    let high = ContextRing.make(composer: composer(tokens: 168_420))
    #expect(high?.percent == 84 && high?.tone == .near && high?.caption == .percent(84))
    #expect(ContextRing.make(composer: composer(tokens: 159_999))?.tone == .normal)
    #expect(ContextRing.make(composer: composer(tokens: 160_000))?.tone == .near)
    let nearly = ContextRing.make(composer: composer(tokens: 194_000))
    #expect(nearly?.percent == 97 && nearly?.tone == .full && nearly?.caption == .nearlyFull)
    #expect(ContextRing.make(composer: composer(tokens: 190_000))?.tone == .full)
    #expect(ContextRing.make(composer: composer(tokens: 189_999))?.tone == .near)
}

@Test func aFullContextSaysFullAndNeverGoesOverOneHundred() {
    let full = ContextRing.make(composer: composer(tokens: 250_000))
    #expect(full?.percent == 100 && full?.fraction == 1 && full?.caption == .full)
}

@Test func theWindowIsTheModelsAndFallsBackToTheDefault() {
    let windows = ["default": 200_000, "opus": 1_000_000]
    #expect(ContextRing.make(composer: composer(model: "opus", tokens: 500_000, windows: windows))?.percent == 50)
    #expect(ContextRing.make(composer: composer(model: "mystery", tokens: 100_000, windows: windows))?.percent == 50)
    #expect(ContextRing.make(composer: composer(model: nil, tokens: 100_000, windows: windows))?.percent == 50)
}

@Test func aLimitedTurnWithNoContextYetDrivesTheRing() {
    let ring = ContextRing.make(composer: composer(turn: ComposerTurn(steps: 168, limit: 200, canAddSteps: true)))
    #expect(ring?.isFromSteps == true && ring?.percent == 84 && ring?.tone == .near && ring?.usage == nil)
}

// MARK: The steps part

private func state(
    _ turn: ComposerTurn? = ComposerTurn(steps: 168, limit: 200, canAddSteps: true, stepsToAdd: 300)
) -> StepLimitState {
    var state = StepLimitState()
    state.showReported(turn)
    return state
}

private func part(_ state: StepLimitState, canDrive: Bool = true, isOffline: Bool = false) -> StepsPart? {
    StepsPart.make(state: state, canDrive: canDrive, isOffline: isOffline)
}

@Test func noTurnHidesTheStepsPart() {
    #expect(part(state(nil)) == nil)
}

@Test func aLimitedTurnShowsTakenLimitAndTheButtonWithTheServersNumber() {
    let shown = part(state())
    #expect(shown?.taken == 168 && shown?.limit == 200 && shown?.fraction == 0.84 && shown?.isNearLimit == true)
    #expect(shown?.explanation == .pausesAt(200) && shown?.showsAddButton == true && shown?.stepsToAdd == 300)
}

@Test func aTurnAPersonStartedHasNoLimitAndNoButton() {
    let shown = part(state(ComposerTurn(steps: 142, limit: nil, canAddSteps: false, stepsToAdd: 300)))
    #expect(shown?.limit == nil && shown?.fraction == nil && shown?.explanation == .runsUntilDone)
    #expect(shown?.showsAddButton == false)
}

@Test func aViewerSeesTheNumbersButNoButton() {
    let shown = part(state(), canDrive: false)
    #expect(shown?.taken == 168 && shown?.showsAddButton == false && shown?.buttonIsEnabled == false)
}

@Test func offlineKeepsTheNumbersAndDisablesTheButton() {
    let shown = part(state(), isOffline: true)
    #expect(shown?.showsAddButton == true && shown?.buttonIsEnabled == false && shown?.needsConnection == true)
}

@Test func theButtonStartsOneRequestAndTheAnswerUpdatesTheNumbers() {
    var current = state()
    let first = current.begin()
    let second = current.begin()
    #expect(first && !second)
    #expect(part(current)?.isRequesting == true && part(current)?.buttonIsEnabled == false)
    current.finish(
        StepLimitResult(outcome: .done, turn: ComposerTurn(steps: 168, limit: 500, canAddSteps: true, stepsToAdd: 300)))
    #expect(part(current)?.limit == 500 && part(current)?.isRequesting == false && part(current)?.failure == nil)
}

@Test func aShowFromBeforeTheRaiseCannotTakeTheNumbersBackWhileTheRequestRuns() {
    var current = state()
    _ = current.begin()
    current.showReported(ComposerTurn(steps: 170, limit: 200, canAddSteps: true, stepsToAdd: 300))
    #expect(current.turn?.steps == 168)
}

@Test func aFailureShowsOneSentenceAndTryAgainWhereItCanHelp() {
    for (outcome, failure, retry) in [
        (ThreadActionOutcome.failed(.offline), StepLimitFailure.offline, true),
        (.failed(.needsPairing), .signedOut, false),
        (.failed(.notFound), .unavailable, false),
        (.failed(.server(code: "x", message: "")), .serverProblem, true),
        (.refused(code: "forbidden", message: "", fieldErrors: [:]), .forbidden, false),
        (.refused(code: "no_step_limit", message: "", fieldErrors: [:]), .noStepLimit, false),
        (.refused(code: "rate_limited", message: "", fieldErrors: [:]), .tooManyRequests, true),
        (.refused(code: "something_new", message: "", fieldErrors: [:]), .serverProblem, true),
    ] {
        var current = state()
        _ = current.begin()
        current.finish(StepLimitResult(outcome: outcome))
        let shown = part(current)
        #expect(shown?.failure == failure && shown?.showsRetry == retry, "\(failure)")
        #expect(StepLimitFailure(outcome) == failure && failure.isRetryable == retry)
        #expect(current.canRequest == retry)
    }
}

@Test func forbiddenAndNothingToRaiseTakeTheButtonAway() {
    for code in ["forbidden", "no_step_limit"] {
        var current = state()
        _ = current.begin()
        current.finish(StepLimitResult(outcome: .refused(code: code, message: "", fieldErrors: [:])))
        #expect(part(current)?.showsAddButton == false)
    }
}

@Test func theTurnEndingOrAFreshLimitClearsAFailureAboutIt() {
    var current = state()
    _ = current.begin()
    current.finish(StepLimitResult(outcome: .refused(code: "no_step_limit", message: "", fieldErrors: [:])))
    current.showReported(ComposerTurn(steps: 5, limit: 300, canAddSteps: true, stepsToAdd: 300))
    #expect(part(current)?.failure == nil && part(current)?.showsAddButton == true)
    var ended = state()
    _ = ended.begin()
    ended.finish(StepLimitResult(outcome: .failed(.offline)))
    ended.showReported(nil)
    #expect(part(ended) == nil)
    ended.showReported(ComposerTurn(steps: 1, limit: 300, canAddSteps: true, stepsToAdd: 300))
    #expect(part(ended)?.failure == nil)
}

@Test func comingBackOnlineClearsAnOfflineStepFailure() {
    var current = state()
    _ = current.begin()
    current.finish(StepLimitResult(outcome: .failed(.offline)))
    current.connectivityChanged(isOffline: true)
    #expect(part(current, isOffline: true)?.failure == .offline)
    current.connectivityChanged(isOffline: false)
    #expect(part(current)?.failure == nil)
}

@Test func aResultWithNoRequestRunningChangesNothing() {
    var current = state()
    current.finish(StepLimitResult(outcome: .failed(.offline)))
    #expect(current.phase == .idle)
}

// MARK: The engine

private func engineRig() async throws -> (engine: ThreadEngine, transport: ScriptedTransport) {
    let clock = ManualClock()
    let transport = ScriptedTransport()
    await transport.on("GET threads/d0e515ef", try .scenario(200, "scenario-thread-show"))
    await transport.on("POST threads/d0e515ef/seen", .json(200, "{}"))
    await EventServer(threadID: "d0e515ef", events: []).install(on: transport)
    let client = APIClient(
        baseURL: URL(string: "https://example.test")!, token: "test-token", transport: transport,
        appVersion: "1.0", systemDescription: "Test", sleep: { _ in })
    let cache = Cache(instance: UUID(), files: InMemoryFileStore(), clock: clock)
    let engine = ThreadEngine(threadID: "d0e515ef", client: client, cache: cache, clock: clock, frameInterval: .zero)
    await engine.open()
    _ = try await StreamRecorder(await engine.snapshots()).next { $0.load == .ready && !$0.isShowingCachedCopy }
    return (engine, transport)
}

private let route = "POST threads/d0e515ef/step-limit"

@Test func addStepsHasItsOwnRoute() {
    let endpoint = Endpoint.addSteps("d0e515ef")
    #expect(endpoint.method == .post && endpoint.path == "threads/d0e515ef/step-limit")
}

@Test func addStepsSendsOnceForADoubleTapAndReturnsTheNumbersNow() async throws {
    let rig = try await engineRig()
    await rig.transport.on(route, .json(200, String(decoding: try Fixtures.data("thread-step-limit"), as: UTF8.self)))
    await rig.transport.hold(route)
    async let first = rig.engine.addSteps()
    await rig.transport.waitForRequests(1, on: route)
    async let second = rig.engine.addSteps()
    for _ in 0..<50 { await Task.yield() }
    await rig.transport.release(route)
    let firstResult = await first
    #expect(firstResult.outcome == .done && firstResult.turn?.limit == 600 && firstResult.added == 300)
    #expect(await second == firstResult)
    #expect(await rig.transport.requests(on: route).count == 1)
}

@Test func addStepsMapsTheServersAnswers() async throws {
    let rig = try await engineRig()
    let answers: [(FakeTransport.Result, StepLimitFailure)] = [
        (.json(401, #"{"error":"invalid_token","message":"No."}"#), .signedOut),
        (.json(403, #"{"error":"forbidden","message":"No."}"#), .forbidden),
        (.json(404, #"{"error":"not_found","message":"No."}"#), .unavailable),
        (.json(409, #"{"error":"no_step_limit","message":"Nothing to raise."}"#), .noStepLimit),
        (
            .json(429, #"{"error":"rate_limited","message":"Slow down."}"#, headers: ["Retry-After": "3600"]),
            .tooManyRequests
        ),
        (.json(500, #"{"error":"server_error","message":"Oops"}"#), .serverProblem),
        (.failure(.timedOut), .offline),
    ]
    for (reply, expected) in answers {
        await rig.transport.on(route, reply)
        let result = await rig.engine.addSteps()
        #expect(StepLimitFailure(result.outcome) == expected && result.turn == nil, "\(expected)")
    }
}

// MARK: The Overview's list

@Test func theOverviewLinksListEveryPullRequestOnlyWhenThereAreSeveral() throws {
    func links(_ rows: [[String: Any]]) throws -> LinksGroup {
        var object = try #require(
            try JSONSerialization.jsonObject(with: Scenarios.data("scenario-overview-thread-show")) as? [String: Any])
        object["pullRequests"] = rows
        let show = try JSONDecoder().decode(ThreadShow.self, from: JSONSerialization.data(withJSONObject: object))
        return try #require(OverviewContent.make(OverviewInputs(show: show))).links
    }
    let first: [String: Any] = ["number": 1, "url": "https://github.com/example/web/pull/1"]
    let second: [String: Any] = ["number": 2, "url": "https://github.com/example/api/pull/2", "state": "merged"]
    #expect(try links([]).pullRequests.isEmpty)
    #expect(try links([first]).pullRequests.isEmpty)
    #expect(try links([first, second]).pullRequests.map(\.number) == [1, 2])
}

@Test func aStepsNearTheirLimitColourTheRingEvenWhenTheContextIsLow() {
    let ring = ContextRing.make(
        composer: composer(tokens: 62_000, turn: ComposerTurn(steps: 168, limit: 200, canAddSteps: true)))
    #expect(ring?.tone == .near && ring?.contextTone == .normal && ring?.caption == .percent(31))
    let calm = ContextRing.make(composer: composer(tokens: 62_000, turn: ComposerTurn(steps: 20, limit: 200)))
    #expect(calm?.tone == .normal)
    let user = ContextRing.make(composer: composer(tokens: 62_000, turn: ComposerTurn(steps: 900)))
    #expect(user?.tone == .normal)
}

@Test func aRingThatFollowsTheStepsNeverSaysFull() {
    for steps in [190, 200, 250] {
        let ring = ContextRing.make(composer: composer(turn: ComposerTurn(steps: steps, limit: 200)))
        #expect(ring?.isFromSteps == true && ring?.caption == .percent(min(100, Int((Double(steps) / 2).rounded()))))
    }
}

@Test func aPullRequestWithoutALinkTheBrowserMayOpenOpensTheListInstead() {
    let unsafe = ShownPullRequest(number: 5, url: "ftp://example.test/pull/5")
    #expect(PullRequestChip.make([unsafe])?.opensList == true)
    #expect(
        PullRequestChip.make([ShownPullRequest(number: 5, url: "https://github.com/example/web/pull/5")])?.opensList
            == false)
    #expect(PullRequestChip.make([ShownPullRequest(number: 5, url: "")])?.opensList == true)
}
