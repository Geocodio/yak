import Foundation
import Observation
import YakKit

/// One row of the list of work: the new branch, an open pull request or a branch without one.
public struct WorkRow: Identifiable, Equatable, Sendable {
    public let id: String
    public let title: String
    public let subtitle: String?
    public let badge: String?
    /// A fork cannot be picked.
    public let isDisabled: Bool
    public let isPicked: Bool
    public let thread: ExistingWorkThread?
    /// What picking the row continues; nil for the new branch.
    public let work: ContinuedWork?
    public let isNewBranch: Bool
}

public struct WorkSection: Equatable, Sendable {
    public var title: String?
    public var rows: [WorkRow]
}

/// The pull requests and branches that a task can continue, for the list behind the branch button. It asks Yak when it
/// is made and again, 300 ms after the typing stops, for the words typed; an answer to an older question is dropped.
@MainActor @Observable
public final class ExistingWorkModel {
    public static let searchDelay: Duration = .milliseconds(300)

    public enum State: Equatable, Sendable {
        case loading
        case ready(OpenWorkList)
        case failed(String)
    }

    /// Where a pasted pull request link points.
    public enum Link: Equatable, Sendable {
        case sameRepository(Int)
        /// Another repository of this Yak, by the name Yak lists it with.
        case otherRepository(String, Int)
        case unknownRepository(String)
    }

    public enum Pick: Equatable, Sendable {
        case chosen(ContinuedWork?)
        /// The work has a thread already: the window offers to open it.
        case offerThread(WorkRow)
        case refused
    }

    /// The thread that a picked row already has.
    public struct Offer: Equatable, Sendable {
        public let row: WorkRow
        public let threadID: String
        /// A private thread of somebody else cannot be opened and shows no title.
        public let canOpen: Bool
        public let title: String?
        public let owner: String?
    }

    public typealias Load = (_ search: String, _ number: Int?) async throws(APIFailure) -> OpenWorkList

    public let repo: String
    public var query: String { didSet { if query != oldValue { queryChanged() } } }
    public private(set) var state: State = .loading
    /// True while a question about the typed words is on its way and the list shows the answer to an older one.
    public private(set) var isSearching = false
    public private(set) var offer: Offer?

    @ObservationIgnored private let repositories: [String]
    @ObservationIgnored private let picked: ContinuedWork?
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let load: Load
    @ObservationIgnored private var generation = 0
    @ObservationIgnored private var task: Task<Void, Never>?

    public init(
        repo: String, query: String = "", picked: ContinuedWork? = nil, repositories: [String] = [],
        clock: any YakClock = SystemClock(), load: @escaping Load
    ) {
        self.repo = repo
        self.query = query
        self.picked = picked
        self.repositories = repositories
        self.clock = clock
        self.load = load
        ask(waiting: false)
    }

    // MARK: What the words mean

    /// The first link to a pull request in `text`: its repository and number.
    public static func pullRequestLink(_ text: String) -> (repo: String, number: Int)? {
        let pattern = #"https?://(?:www\.)?github\.com/([\w.-]+/[\w.-]+)/pull/(\d{1,9})(?!\d)"#
        guard let expression = try? NSRegularExpression(pattern: pattern, options: .caseInsensitive),
            let match = expression.firstMatch(in: text, range: NSRange(text.startIndex..., in: text)),
            let repoRange = Range(match.range(at: 1), in: text), let numberRange = Range(match.range(at: 2), in: text),
            let number = Int(text[numberRange])
        else { return nil }
        return (String(text[repoRange]), number)
    }

    private var typed: String { query.trimmingCharacters(in: .whitespacesAndNewlines) }

    /// The number that a typed `412` or `#412` stands for.
    private static func number(of text: String) -> Int? {
        let digits = text.hasPrefix("#") ? String(text.dropFirst()) : text
        guard (1...9).contains(digits.count), digits.allSatisfy(\.isASCII), digits.allSatisfy(\.isNumber) else {
            return nil
        }
        return Int(digits)
    }

    public var link: Link? {
        guard let found = Self.pullRequestLink(query) else { return nil }
        if found.repo.lowercased() == repo.lowercased() { return .sameRepository(found.number) }
        if let known = repositories.first(where: { $0.lowercased() == found.repo.lowercased() }) {
            return .otherRepository(known, found.number)
        }
        return .unknownRepository(found.repo)
    }

    /// The reason a pasted link cannot be used, shown in place of the rows.
    public var linkProblem: String? {
        guard case .unknownRepository(let name)? = link else { return nil }
        return String(localized: "\(name) is not in this Yak")
    }

    // MARK: Asking

    private func queryChanged() {
        offer = nil
        ask(waiting: true)
    }

    /// Asks again, now or after the typing paused; whatever was asked before no longer matters.
    private func ask(waiting: Bool) {
        task?.cancel()
        generation += 1
        let mine = generation
        let words = typed
        var search = words
        var number = Self.number(of: words)
        switch link {
        case .sameRepository(let linked)?:
            search = ""
            number = linked
        case .otherRepository?, .unknownRepository?:
            // Nothing in this repository to look for.
            isSearching = false
            return
        case nil: break
        }
        if case .ready = state {
            isSearching = true
        } else {
            state = .loading
        }
        let delay = waiting && !words.isEmpty
        task = Task { [weak self, clock] in
            if delay {
                do { try await clock.sleep(for: Self.searchDelay) } catch { return }
            }
            guard !Task.isCancelled else { return }
            await self?.answer(generation: mine, search: search, number: number)
        }
    }

    private func answer(generation mine: Int, search: String, number: Int?) async {
        do {
            let list = try await load(search, number)
            guard mine == generation else { return }
            state = .ready(list)
            isSearching = false
        } catch {
            guard mine == generation, error != .network(.cancelled) else { return }
            state = .failed(Self.message(for: error))
            isSearching = false
        }
    }

    /// Asks again for the words typed, for "Try again".
    public func retry() {
        offer = nil
        state = .loading
        ask(waiting: false)
    }

    static func message(for failure: APIFailure) -> String {
        if case .server(let error) = failure, error.code == "github_unavailable", !error.message.isEmpty {
            return error.message
        }
        return String(localized: "Yak could not load the pull requests and branches.")
    }

    // MARK: Rows

    private var list: OpenWorkList? {
        if case .ready(let list) = state { list } else { nil }
    }

    /// The rows of the answer that match the words typed, in the groups of the boards.
    public var sections: [WorkSection] {
        guard let list else { return [] }
        let needle = typed.lowercased()
        let isAsking = needle.isEmpty || link != nil
        var result: [WorkSection] = []
        if needle.isEmpty {
            let title = String(localized: "New branch from \(list.defaultBranch)")
            result.append(
                WorkSection(
                    title: nil,
                    rows: [
                        WorkRow(
                            id: "new-branch", title: title, subtitle: nil, badge: nil, isDisabled: false,
                            isPicked: picked == nil, thread: nil, work: nil, isNewBranch: true)
                    ]))
        }
        let matching = list.pullRequests.filter {
            isAsking || "\($0.title) #\($0.number) \($0.branch) \($0.author ?? "")".lowercased().contains(needle)
        }
        let mine = matching.filter(\.isMine).map(row)
        let others = matching.filter { !$0.isMine }.map(row)
        let branches = list.branches.filter { isAsking || $0.name.lowercased().contains(needle) }.map(row)
        if !mine.isEmpty { result.append(WorkSection(title: String(localized: "Your pull requests"), rows: mine)) }
        if !others.isEmpty { result.append(WorkSection(title: String(localized: "Other pull requests"), rows: others)) }
        if !branches.isEmpty {
            result.append(WorkSection(title: String(localized: "Branches without a pull request"), rows: branches))
        }
        return result
    }

    private func row(_ pullRequest: OpenPullRequest) -> WorkRow {
        var parts = ["#\(pullRequest.number)"]
        if pullRequest.isFork {
            parts.append(String(localized: "Yak cannot push to a fork"))
        } else {
            if !pullRequest.isMine, let author = pullRequest.author { parts.append(String(localized: "by \(author)")) }
            parts.append(
                pullRequest.failedChecks == 0
                    ? String(localized: "all checks passed")
                    : pullRequest.failedChecks == 1
                        ? String(localized: "1 check failed")
                        : String(localized: "\(pullRequest.failedChecks) checks failed"))
        }
        let badge =
            pullRequest.isFork
            ? String(localized: "Fork")
            : Self.badge(of: pullRequest.thread) ?? (pullRequest.isDraft ? String(localized: "Draft") : nil)
        return WorkRow(
            id: "pull-request-\(pullRequest.number)", title: pullRequest.title,
            subtitle: parts.joined(separator: ", "), badge: badge, isDisabled: pullRequest.isFork,
            isPicked: picked?.pullRequest == pullRequest.number, thread: pullRequest.thread,
            work: ContinuedWork(pullRequest: pullRequest.number, branch: pullRequest.branch, title: pullRequest.title),
            isNewBranch: false)
    }

    private func row(_ branch: OpenBranch) -> WorkRow {
        WorkRow(
            id: "branch-\(branch.name)", title: branch.name, subtitle: nil, badge: Self.badge(of: branch.thread),
            isDisabled: false, isPicked: picked?.pullRequest == nil && picked?.branch == branch.name,
            thread: branch.thread, work: ContinuedWork(pullRequest: nil, branch: branch.name, title: nil),
            isNewBranch: false)
    }

    private static func badge(of thread: ExistingWorkThread?) -> String? {
        guard let thread else { return nil }
        return thread.isVisible ? String(localized: "Has a thread") : String(localized: "Private thread")
    }

    // MARK: Picking

    /// Picks a row. Work that has a thread is not chosen yet: `offer` says what can be done with it.
    @discardableResult
    public func pick(_ id: String) -> Pick {
        guard let row = sections.flatMap(\.rows).first(where: { $0.id == id }), !row.isDisabled else {
            return .refused
        }
        if let thread = row.thread {
            offer = Offer(
                row: row, threadID: thread.id, canOpen: thread.isVisible, title: thread.isVisible ? thread.title : nil,
                owner: thread.owner?.firstName)
            return .offerThread(row)
        }
        return .chosen(row.work)
    }

    /// The person saw that the work has a thread and starts another one on it.
    public func startAnyway() -> ContinuedWork? {
        defer { offer = nil }
        return offer?.row.work
    }

    public func dismissOffer() { offer = nil }
}
