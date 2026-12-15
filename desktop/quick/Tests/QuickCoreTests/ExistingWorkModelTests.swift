import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private func workList(
    pullRequests: [String] = [], branches: [String] = [], hasMore: Bool = false
) throws -> OpenWorkList {
    let json = """
        {"defaultBranch":"main","pullRequests":[\(pullRequests.joined(separator: ","))],
         "branches":[\(branches.joined(separator: ","))],"hasMore":\(hasMore)}
        """
    return try JSONDecoder().decode(OpenWorkList.self, from: Data(json.utf8))
}

private func pullRequest(
    _ number: Int, title: String = "Fix the footer links", isFork: Bool = false, isMine: Bool = true,
    failedChecks: Int = 0, thread: String = "null"
) -> String {
    """
    {"repo":"example/web","number":\(number),"title":"\(title)","url":"https://example.test/pull/\(number)",
     "branch":"fix-\(number)","isDraft":false,"isMine":\(isMine),"isFork":\(isFork),"author":"dana",
     "failedChecks":\(failedChecks),"thread":\(thread)}
    """
}

private func thread(isVisible: Bool) -> String {
    """
    {"id":"t1","isVisible":\(isVisible),"title":\(isVisible ? "\"Sign-up form\"" : "null"),"lastActiveAt":null,
     "owner":{"name":"Dana Ray","firstName":"Dana"},"request":"none"}
    """
}

/// Records every request and answers each by its search text; a search with a gate waits for it.
@MainActor private final class WorkLoader {
    struct Request: Equatable {
        var search: String
        var number: Int?
    }

    var requests: [Request] = []
    var answers: [String: Result<OpenWorkList, APIFailure>] = [:]
    var gates: [String: Gate] = [:]
    var fallback: OpenWorkList

    init(fallback: OpenWorkList) { self.fallback = fallback }

    func load(_ search: String, _ number: Int?) async throws(APIFailure) -> OpenWorkList {
        requests.append(Request(search: search, number: number))
        if let gate = gates[search] { await gate.wait() }
        switch answers[search] {
        case .failure(let failure)?: throw failure
        case .success(let list)?: return list
        case nil: return fallback
        }
    }
}

@MainActor @Suite struct ExistingWorkModelTests {
    private func make(
        _ loader: WorkLoader, query: String = "", clock: TickClock = TickClock(),
        repositories: [String] = ["example/web", "example/api"]
    ) -> ExistingWorkModel {
        ExistingWorkModel(
            repo: "example/web", query: query, repositories: repositories, clock: clock,
            load: { search, number throws(APIFailure) in try await loader.load(search, number) })
    }

    @Test func loadsTheOpenWorkWhenItIsCreated() async throws {
        let loader = WorkLoader(fallback: try workList(pullRequests: [pullRequest(412)]))
        let model = make(loader)
        #expect(model.state == .loading)
        await waitUntil("the list") { if case .ready = model.state { true } else { false } }
        #expect(loader.requests == [.init(search: "", number: nil)])
    }

    @Test func waitsThreeHundredMillisecondsAfterTyping() async throws {
        let clock = TickClock()
        let loader = WorkLoader(fallback: try workList())
        let model = make(loader, clock: clock)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = "foo"
        model.query = "foot"
        await waitUntil("the timer of the last keystroke") { clock.sleeperCount == 1 }
        #expect(loader.requests.count == 1)
        clock.tick()
        await waitUntil("the request answered") {
            loader.requests.count == 2 && clock.sleeperCount == 0 && model.state != .loading
        }
        #expect(loader.requests.count == 2)
        #expect(loader.requests.last == .init(search: "foot", number: nil))
    }

    @Test func dropsTheAnswerOfAnOlderRequest() async throws {
        let clock = TickClock()
        let old = try workList(pullRequests: [pullRequest(1, title: "Old answer")])
        let new = try workList(pullRequests: [pullRequest(2, title: "New answer")])
        let loader = WorkLoader(fallback: try workList())
        loader.answers = ["a": .success(old), "ab": .success(new)]
        let slow = Gate()
        loader.gates["a"] = slow
        let model = make(loader, clock: clock)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = "a"
        await waitUntil("timer") { clock.sleeperCount == 1 }
        clock.tick()
        await waitUntil("a is asked") { loader.requests.count == 2 }
        model.query = "ab"
        await waitUntil("timer") { clock.sleeperCount == 1 }
        clock.tick()
        await waitUntil("the new answer") { model.state == .ready(new) }
        slow.open()
        for _ in 0..<20 { await Task.yield() }
        #expect(model.state == .ready(new))
    }

    @Test(arguments: ["412", "#412", " #412 "])
    func aNumberLooksUpByNumber(_ query: String) async throws {
        let clock = TickClock()
        let loader = WorkLoader(fallback: try workList())
        let model = make(loader, clock: clock)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = query
        await waitUntil("timer") { clock.sleeperCount == 1 }
        clock.tick()
        await waitUntil("the lookup") { loader.requests.count == 2 }
        #expect(loader.requests.last?.number == 412)
    }

    @Test func aLinkIsReadFromAnyTextAndItsRepositoryIsKept() {
        let link = ExistingWorkModel.pullRequestLink("see https://github.com/example/web/pull/412/files please")
        #expect(link?.repo == "example/web" && link?.number == 412)
        #expect(ExistingWorkModel.pullRequestLink("https://github.com/example/web/issues/4") == nil)
        #expect(ExistingWorkModel.pullRequestLink("412") == nil)
    }

    @Test func aLinkToThisRepositoryLooksUpItsNumber() async throws {
        let clock = TickClock()
        let loader = WorkLoader(fallback: try workList())
        let model = make(loader, clock: clock)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = "https://github.com/example/web/pull/412"
        #expect(model.link == .sameRepository(412))
        await waitUntil("timer") { clock.sleeperCount == 1 }
        clock.tick()
        await waitUntil("the lookup") { loader.requests.count == 2 }
        #expect(loader.requests.last?.number == 412)
    }

    @Test func aLinkToAnotherRepositoryOfThisYakSelectsIt() async throws {
        let loader = WorkLoader(fallback: try workList())
        let model = make(loader)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = "https://github.com/Example/API/pull/7"
        #expect(model.link == .otherRepository("example/api", 7))
        #expect(model.linkProblem == nil)
        #expect(loader.requests.count == 1)
    }

    @Test func aLinkToAnUnknownRepositoryIsNamed() async throws {
        let loader = WorkLoader(fallback: try workList())
        let model = make(loader)
        await waitUntil("the first list") { loader.requests.count == 1 }
        model.query = "https://github.com/example/old/pull/7"
        #expect(model.link == .unknownRepository("example/old"))
        #expect(model.linkProblem == "example/old is not in this Yak")
    }

    @Test func aForkCannotBePickedAndSaysWhy() async throws {
        let list = try workList(pullRequests: [pullRequest(9, isFork: true)])
        let model = make(WorkLoader(fallback: list))
        await waitUntil("the list") { model.state == .ready(list) }
        let row = try #require(model.sections.flatMap(\.rows).first { $0.id == "pull-request-9" })
        #expect(row.isDisabled && row.subtitle?.contains("Yak cannot push to a fork") == true && row.badge == "Fork")
        #expect(model.pick("pull-request-9") == .refused)
    }

    @Test func workWithAThreadSaysSoAndOffersToOpenIt() async throws {
        let list = try workList(pullRequests: [pullRequest(408, thread: thread(isVisible: true))])
        let model = make(WorkLoader(fallback: list))
        await waitUntil("the list") { model.state == .ready(list) }
        let row = try #require(model.sections.flatMap(\.rows).first { $0.id == "pull-request-408" })
        #expect(row.badge == "Has a thread")
        guard case .offerThread(let offered) = model.pick(row.id) else {
            Issue.record("no offer")
            return
        }
        #expect(model.offer?.row == offered && model.offer?.canOpen == true)
        #expect(
            model.startAnyway() == ContinuedWork(pullRequest: 408, branch: "fix-408", title: "Fix the footer links"))
    }

    @Test func aPrivateThreadShowsOnlyItsOwner() async throws {
        let list = try workList(pullRequests: [pullRequest(408, thread: thread(isVisible: false))])
        let model = make(WorkLoader(fallback: list))
        await waitUntil("the list") { model.state == .ready(list) }
        let row = try #require(model.sections.flatMap(\.rows).first { $0.id == "pull-request-408" })
        #expect(row.badge == "Private thread")
        _ = model.pick(row.id)
        let offer = try #require(model.offer)
        #expect(!offer.canOpen && offer.owner == "Dana" && offer.title == nil)
    }

    @Test func aPlainRowIsChosenAndTheNewBranchRowClearsTheChoice() async throws {
        let list = try workList(pullRequests: [pullRequest(412)], branches: [#"{"name":"try-new-hero","thread":null}"#])
        let model = make(WorkLoader(fallback: list))
        await waitUntil("the list") { model.state == .ready(list) }
        #expect(
            model.pick("branch-try-new-hero")
                == .chosen(ContinuedWork(pullRequest: nil, branch: "try-new-hero", title: nil)))
        #expect(model.pick("new-branch") == .chosen(nil))
        #expect(model.sections.first?.rows.first?.title == "New branch from main")
    }

    @Test func theQueryFiltersTheRowsOnTheScreen() async throws {
        let list = try workList(
            pullRequests: [pullRequest(412), pullRequest(408, title: "Move the sign-up form")],
            branches: [#"{"name":"try-new-hero","thread":null}"#])
        let model = make(WorkLoader(fallback: list))
        await waitUntil("the list") { model.state == .ready(list) }
        model.query = "sign-up"
        #expect(model.sections.flatMap(\.rows).map(\.id) == ["pull-request-408"])
    }

    @Test func aServerTextShowsAndTryAgainAsksAgain() async throws {
        let loader = WorkLoader(fallback: try workList())
        let refusal = APIError(
            status: 503, code: "github_unavailable", message: "GitHub did not answer. Try again in a moment.",
            details: [:])
        loader.answers[""] = .failure(.server(refusal))
        let model = make(loader)
        await waitUntil("the failure") { model.state == .failed("GitHub did not answer. Try again in a moment.") }
        loader.answers[""] = nil
        model.retry()
        await waitUntil("the list") { if case .ready = model.state { true } else { false } }
        #expect(loader.requests.count == 2)
    }

    @Test func aNetworkFailureHasItsOwnWords() async throws {
        let loader = WorkLoader(fallback: try workList())
        loader.answers[""] = .failure(.network(.timedOut))
        let model = make(loader)
        await waitUntil("the failure") { if case .failed = model.state { true } else { false } }
        #expect(model.state == .failed("Yak could not load the pull requests and branches."))
    }
}
