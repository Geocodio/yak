import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@Suite("ActiveTasks")
struct ActiveTasksTests {
    static let now = Date(timeIntervalSince1970: 1_800_000_000)

    static func ago(_ minutes: Int) -> String {
        Date.ISO8601FormatStyle(timeZone: .gmt).format(now.addingTimeInterval(-Double(minutes) * 60))
    }

    static func row(
        _ id: String, _ title: String, status: ThreadRowStatus = .running, reason: NeedsYouReason? = nil,
        label: String? = nil, step: String? = nil, minutes: Int = 1, children: [ThreadRow] = []
    ) -> ThreadRow {
        ThreadRow(
            id: id, title: title, repo: "example/web", status: status, needsYouReason: reason, needsYouLabel: label,
            isPrivate: false, isShared: false, isUnattended: false, isStarred: false, canDelete: true,
            lastActivityAt: ago(minutes), group: .today, children: children, step: step)
    }

    static func list(
        needsYou: [NeedsYouItem] = [], threads: [ThreadRow] = [], needsYouCount: Int? = nil
    ) -> ThreadList {
        ThreadList(
            starred: [], needsYou: needsYou, threads: threads, needsYouCount: needsYouCount ?? needsYou.count,
            hasAnyThreads: true)
    }

    static func installation(
        _ name: String, health: InstallationHealth = .ready, list: ThreadList? = nil, outbox: [OutboxItem] = [],
        asOf: Date? = nil
    ) -> InstallationTasks {
        InstallationTasks(
            id: UUID(), name: name, host: "\(name.lowercased()).example.test", health: health, list: list,
            listAsOf: asOf, outbox: outbox, retryInSeconds: 20)
    }

    static func waiting(_ text: String, state: OutboxState = .waiting, reached: Bool = false) -> OutboxItem {
        OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: text, model: nil,
            delivery: .steer, attachments: [], state: state, mayHaveReachedServer: reached, createdAt: now)
    }

    @Test func groupsComeInTheOrderOfTheBoards() {
        let source = Self.installation(
            "Example",
            list: Self.list(
                needsYou: [
                    .thread(
                        Self.row(
                            "a", "Fix sign-up limits", status: .blocked, reason: .question,
                            label: "Asked you a question", minutes: 4)),
                    .thread(
                        Self.row(
                            "b", "SSH access", status: .closed, reason: .unseen,
                            label: "Pull request #231, checks passed", minutes: 120)),
                ], threads: [Self.row("c", "Remove the banner", step: "Running the tests", minutes: 6)]),
            outbox: [Self.waiting("Add an FAQ")])
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        #expect(tasks.waiting.rows.map(\.title) == ["Add an FAQ"])
        #expect(tasks.needsYou.rows.map(\.title) == ["Fix sign-up limits"])
        #expect(tasks.working.rows.map(\.title) == ["Remove the banner"])
        #expect(tasks.finished.rows.map(\.title) == ["SSH access"])
        #expect(tasks.needsYou.rows.first?.subtitle == "Asked you a question")
        #expect(tasks.needsYou.rows.first?.age == "4 min")
        #expect(tasks.finished.rows.first?.age == "2 h")
        #expect(tasks.working.rows.first?.subtitle == "Running the tests")
    }

    @Test func aFinishedTaskIsNotInTheNumber() {
        let source = Self.installation(
            "Example",
            list: Self.list(
                needsYou: [
                    .thread(Self.row("a", "One", reason: .question)),
                    .thread(Self.row("b", "Two", status: .closed, reason: .unseen)),
                ], needsYouCount: 1))
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        #expect(tasks.needsYou.count == 1)
        #expect(tasks.finished.count == 1)
        #expect(tasks.icon == .count(1))
    }

    @Test func theNumberIsTheSumOfTheServersAndTheHeadingShowsTheSame() {
        let first = Self.installation(
            "Example", list: Self.list(needsYou: [.thread(Self.row("a", "One", reason: .question))], needsYouCount: 4))
        let second = Self.installation(
            "Other", list: Self.list(needsYou: [.thread(Self.row("b", "Two", reason: .question))], needsYouCount: 3))
        let tasks = ActiveTasks.make(sources: [first, second], now: Self.now)
        #expect(tasks.needsYou.count == 7)
        #expect(tasks.icon == .count(7))
        #expect(tasks.needsYou.rows.count == 2)
    }

    @Test func aTaskWithoutAThreadIsListedAndOpensItsTaskPage() {
        let task = TaskNeedsYou(
            taskId: LenientID("42"), title: "Review setup", needsYouReason: .blocked, needsYouLabel: "Blocked",
            lastActivityAt: Self.ago(3))
        let tasks = ActiveTasks.make(
            sources: [Self.installation("Example", list: Self.list(needsYou: [.task(task)]))], now: Self.now)
        let row = tasks.needsYou.rows.first
        #expect(row?.title == "Review setup")
        #expect(row?.opening == .page(path: "/tasks/42"))
    }

    @Test func aRunningSubThreadCountsAsItsParentsRow() {
        let child = Self.row("child", "Sub", step: "Reading the code")
        let parent = Self.row("parent", "Parent", status: .paused, children: [child])
        let tasks = ActiveTasks.make(
            sources: [Self.installation("Example", list: Self.list(threads: [parent]))], now: Self.now)
        #expect(tasks.working.rows.map(\.title) == ["Parent"])
        #expect(tasks.working.rows.first?.subtitle == "Reading the code")
        #expect(tasks.working.rows.first?.opening == .page(path: "/threads/parent"))
    }

    @Test func aWorkingRowWithoutAStepSaysWorking() {
        let tasks = ActiveTasks.make(
            sources: [Self.installation("Example", list: Self.list(threads: [Self.row("a", "Task")]))], now: Self.now)
        #expect(tasks.working.rows.first?.subtitle == "Working")
    }

    @Test func aGroupShowsFiveRowsAndOffersTheRest() {
        let rows = (1...6).map { Self.row("t\($0)", "Task \($0)", minutes: $0) }
        let tasks = ActiveTasks.make(
            sources: [Self.installation("Example", list: Self.list(threads: rows))], now: Self.now)
        #expect(tasks.working.count == 6)
        #expect(tasks.working.rows.count == 5)
        #expect(tasks.working.hasMore)
        #expect(!tasks.needsYou.hasMore)
    }

    @Test func twoInstallationsMergeByTimeAndGetLetters() {
        let first = Self.installation(
            "Geo", list: Self.list(threads: [Self.row("a", "Old", minutes: 30), Self.row("b", "New", minutes: 1)]))
        let second = Self.installation("Site", list: Self.list(threads: [Self.row("c", "Middle", minutes: 10)]))
        let tasks = ActiveTasks.make(sources: [first, second], now: Self.now)
        #expect(tasks.working.rows.map(\.title) == ["New", "Middle", "Old"])
        #expect(tasks.working.rows.map(\.installationLetter) == ["G", "S", "G"])
        let alone = ActiveTasks.make(sources: [first], now: Self.now)
        #expect(alone.working.rows.allSatisfy { $0.installationLetter == nil })
    }

    @Test func aSignedOutInstallationGivesOneProblemAndNoListedTasks() {
        let source = Self.installation(
            "Weekend", health: .signedOut, list: Self.list(threads: [Self.row("a", "Hidden")]),
            outbox: [Self.waiting("Hidden too")])
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        #expect(tasks.problems.count == 1)
        #expect(tasks.problems.first?.title == "Weekend is signed out")
        #expect(tasks.problems.first?.detail == "Sign in again to start these tasks.")
        #expect(tasks.problems.first?.actionTitle == "Sign in")
        #expect(tasks.problems.first?.letter == "W")
        #expect(tasks.working.rows.isEmpty)
        #expect(tasks.waiting.rows.map(\.title) == ["Hidden too"])
    }

    @Test func aSignedOutInstallationStillShowsItsWaitingTasksWithASignInAction() {
        let waiting = Self.waiting("Add an FAQ")
        let refused = Self.waiting("Fix the footer", state: .refused(OutboxRefusal(code: "x", message: "No")))
        let source = Self.installation("Weekend", health: .signedOut, outbox: [waiting, refused])
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        let row = tasks.waiting.rows.first { $0.title == "Add an FAQ" }
        #expect(row?.subtitle == "Sign in to Weekend to start it")
        #expect(row?.actionTitle == "Sign in")
        #expect(row?.opening == .signIn)
        #expect(row?.marker == .waitingOffline)
        let fix = tasks.waiting.rows.first { $0.title == "Fix the footer" }
        #expect(fix?.opening == .signIn && fix?.actionTitle == "Sign in" && fix?.marker == .refused)
        #expect(fix?.subtitle == "No")
        #expect(tasks.problems.map(\.kind) == [.signedOut])
    }

    @Test func aSignedOutInstallationWithoutWaitingTasksSaysItsTasksAreNotShown() {
        let source = Self.installation(
            "Weekend", health: .signedOut, list: Self.list(threads: [Self.row("a", "Hidden")]))
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        #expect(tasks.problems.first?.detail == "Its tasks are not shown")
    }

    @Test func offlineKeepsTheLastRowsUnderTheirOwnHeading() {
        let source = Self.installation(
            "Example", health: .offline, list: Self.list(threads: [Self.row("a", "Stable keys")]),
            asOf: Self.now.addingTimeInterval(-12 * 60))
        let tasks = ActiveTasks.make(sources: [source], now: Self.now)
        #expect(tasks.isWorkingStale)
        #expect(tasks.working.rows.first?.subtitle == "Seen 12 minutes ago")
        #expect(tasks.working.rows.first?.age == nil)
        #expect(tasks.problems.first?.title == "You are offline")
        #expect(tasks.problems.first?.detail == "Trying again in 20 seconds")
        #expect(tasks.problems.first?.actionTitle == "Try now")
        #expect(tasks.icon == .faded)
    }

    @Test func waitingAndRefusedTasksOfferEditAndFix() {
        let refused = Self.waiting(
            "Add an FAQ", state: .refused(OutboxRefusal(code: "x", message: "The Work account has reached its limit")))
        let waiting = Self.waiting("Remove the banner")
        let tasks = ActiveTasks.make(
            sources: [Self.installation("Example", outbox: [waiting, refused])], now: Self.now)
        #expect(tasks.waiting.count == 2)
        let wait = tasks.waiting.rows.first { $0.title == "Remove the banner" }
        let fail = tasks.waiting.rows.first { $0.title == "Add an FAQ" }
        #expect(wait?.subtitle == "Not sent yet")
        let offline = ActiveTasks.make(
            sources: [Self.installation("Example", health: .offline, outbox: [waiting])], now: Self.now)
        #expect(offline.waiting.rows.first?.subtitle == "Starts when you are back online")
        #expect(wait?.actionTitle == "Edit")
        #expect(wait?.opening == .edit(item: waiting.id))
        #expect(fail?.subtitle == "The Work account has reached its limit")
        #expect(fail?.actionTitle == "Fix")
        #expect(fail?.opening == .fix(item: refused.id))
        #expect(tasks.icon == .failed)
    }

    @Test func aTaskThatMayHaveStartedCannotBeEdited() {
        let item = Self.waiting("Maybe sent", reached: true)
        let tasks = ActiveTasks.make(sources: [Self.installation("Example", outbox: [item])], now: Self.now)
        #expect(tasks.waiting.rows.first?.subtitle == "This task may have started already")
        #expect(tasks.waiting.rows.first?.opening == nil)
    }

    @Test func theIconFollowsFailedThenFadedThenCount() {
        let quiet = ActiveTasks.make(sources: [Self.installation("Example", list: Self.list())], now: Self.now)
        #expect(quiet.icon == .quiet)
        let working = ActiveTasks.make(
            sources: [Self.installation("Example", list: Self.list(threads: [Self.row("a", "A")]))], now: Self.now)
        #expect(working.icon == .quiet)
        let down = ActiveTasks.make(
            sources: [
                Self.installation("A", health: .notAnswering), Self.installation("B", health: .offline),
            ], now: Self.now)
        #expect(down.icon == .faded)
        let oneDown = ActiveTasks.make(
            sources: [
                Self.installation("A", health: .offline),
                Self.installation("B", list: Self.list(needsYou: [.thread(Self.row("x", "X", reason: .question))])),
            ], now: Self.now)
        #expect(oneDown.icon == .count(1))
        let failedAndDown = ActiveTasks.make(
            sources: [
                Self.installation(
                    "A", health: .offline,
                    outbox: [Self.waiting("F", state: .refused(OutboxRefusal(code: "x", message: "No")))])
            ], now: Self.now)
        #expect(failedAndDown.icon == .failed)
    }

    @Test func theBadgeSaysNinetyNinePlusAboveNinetyNine() {
        #expect(MenuBarIcon.count(3).badge == "3")
        #expect(MenuBarIcon.count(99).badge == "99")
        #expect(MenuBarIcon.count(100).badge == "99+")
        #expect(MenuBarIcon.failed.badge == "!")
        #expect(MenuBarIcon.quiet.badge == nil)
        #expect(MenuBarIcon.faded.badge == nil)
    }

    @Test func nothingActiveIsQuiet() {
        let tasks = ActiveTasks.make(sources: [Self.installation("Example", list: Self.list())], now: Self.now)
        #expect(tasks.isQuiet)
        let none = ActiveTasks.make(sources: [], now: Self.now)
        #expect(none.isQuiet)
        #expect(none.icon == .quiet)
    }
}

@Suite("MenuRefresh")
struct MenuRefreshTests {
    @Test func successAsksAgainAtTheRateOfTheMenu() {
        #expect(MenuRefresh.delay(after: .answered, isMenuOpen: true) == .seconds(5))
        #expect(MenuRefresh.delay(after: .answered, isMenuOpen: false) == .seconds(60))
        #expect(MenuRefresh.delay(after: .answered, isMenuOpen: false, isChannelLive: true) == .seconds(300))
        #expect(MenuRefresh.delay(after: .answered, isMenuOpen: true, isChannelLive: true) == .seconds(5))
        #expect(
            MenuRefresh.delay(after: .failed(status: 503, retryAfter: nil), isMenuOpen: false, isChannelLive: true)
                == .seconds(60))
    }

    @Test func aFailureTheNetworkCausesKeepsTheRate() {
        #expect(MenuRefresh.delay(after: .failed(status: nil, retryAfter: nil), isMenuOpen: true) == .seconds(5))
        #expect(MenuRefresh.delay(after: .failed(status: 503, retryAfter: nil), isMenuOpen: false) == .seconds(60))
    }

    @Test func aResultWithoutDataPausesAndFollowsRetryAfter() {
        #expect(MenuRefresh.delay(after: .failed(status: 429, retryAfter: 120), isMenuOpen: true) == .seconds(120))
        #expect(MenuRefresh.delay(after: .failed(status: 429, retryAfter: nil), isMenuOpen: true) == .seconds(60))
        #expect(MenuRefresh.delay(after: .failed(status: 429, retryAfter: 1), isMenuOpen: true) == .seconds(60))
        for status in [401, 403, 404] {
            #expect(
                MenuRefresh.delay(after: .failed(status: status, retryAfter: nil), isMenuOpen: true) >= .seconds(60))
        }
    }

    @Test func onlyNetworkFailuresAndServerErrorsCountAsFailedRequests() {
        #expect(MenuRefresh.countsAsFailedRequest(.failed(status: nil, retryAfter: nil)))
        #expect(MenuRefresh.countsAsFailedRequest(.failed(status: 502, retryAfter: nil)))
        #expect(!MenuRefresh.countsAsFailedRequest(.failed(status: 429, retryAfter: 5)))
        #expect(!MenuRefresh.countsAsFailedRequest(.failed(status: 403, retryAfter: nil)))
        #expect(!MenuRefresh.countsAsFailedRequest(.cancelled))
        #expect(!MenuRefresh.countsAsFailedRequest(.answered))
    }
}

@Suite("MenuLayout")
struct MenuLayoutTests {
    @Test func aChangeOfRowsWaitsWhileThePointerIsOnARow() {
        #expect(MenuLayout.shouldRebuild(shown: ["a", "b"], next: ["a", "b"], hovered: "a") == false)
        #expect(MenuLayout.shouldRebuild(shown: ["a", "b"], next: ["c", "a", "b"], hovered: "a") == false)
        #expect(MenuLayout.shouldRebuild(shown: ["a", "b"], next: ["c", "a", "b"], hovered: nil))
        #expect(MenuLayout.shouldRebuild(shown: ["a", "b"], next: ["b"], hovered: nil))
    }
}

@Suite("MenuEntries")
struct MenuEntriesTests {
    @Test func sectionsFollowTheBoardsAndTheStaleOneSaysSo() {
        let source = ActiveTasksTests.installation(
            "Example", health: .offline,
            list: ActiveTasksTests.list(
                needsYou: [.thread(ActiveTasksTests.row("a", "A", reason: .question))],
                threads: (1...6).map { ActiveTasksTests.row("t\($0)", "T\($0)") }),
            outbox: [ActiveTasksTests.waiting("W")])
        let entries = ActiveTasks.make(sources: [source], now: ActiveTasksTests.now).entries()
        let headers = entries.compactMap { entry -> String? in
            if case .header(_, let title, let count) = entry { "\(title) \(count)" } else { nil }
        }
        #expect(headers == ["Waiting to start 1", "Needs you 1", "Working when last seen 6"])
        #expect(entries.contains { if case .showAll = $0 { true } else { false } })
        #expect(entries.last.map { if case .problem = $0 { true } else { false } } == true)
        #expect(Set(entries.map(\.id)).count == entries.count)
    }

    @Test func nothingActiveIsOneQuietEntry() {
        #expect(ActiveTasks.make(sources: [], now: ActiveTasksTests.now).entries() == [.quiet])
    }
}

@Suite("MenuRefreshPauses")
struct MenuRefreshPauseTests {
    @Test func aServerErrorFollowsItsRetryAfter() {
        #expect(MenuRefresh.delay(after: .failed(status: 503, retryAfter: 90), isMenuOpen: true) == .seconds(90))
        #expect(MenuRefresh.delay(after: .failed(status: 503, retryAfter: 2), isMenuOpen: true) == .seconds(5))
    }

    @Test func onlyAnswersWithoutDataOrWithARetryAfterPause() {
        #expect(MenuRefresh.pauses(.failed(status: 429, retryAfter: nil)))
        #expect(MenuRefresh.pauses(.failed(status: 403, retryAfter: nil)))
        #expect(MenuRefresh.pauses(.failed(status: 503, retryAfter: 30)))
        #expect(!MenuRefresh.pauses(.failed(status: 503, retryAfter: nil)))
        #expect(!MenuRefresh.pauses(.failed(status: nil, retryAfter: nil)))
        #expect(!MenuRefresh.pauses(.answered))
        #expect(!MenuRefresh.pauses(.cancelled))
    }
}

@Suite("MenuShowAll")
struct MenuShowAllTests {
    @Test func everyInstallationWithMoreTasksGetsItsOwnShowAll() {
        func busy(_ name: String) -> InstallationTasks {
            ActiveTasksTests.installation(
                name,
                list: ActiveTasksTests.list(threads: (1...6).map { ActiveTasksTests.row("\(name)\($0)", "T\($0)") }))
        }
        let sources = [busy("Garden"), busy("Site")]
        let entries = ActiveTasks.make(sources: sources, now: ActiveTasksTests.now).entries()
        let targets = entries.compactMap { entry -> UUID? in
            if case .showAll(_, let installation, _) = entry { installation } else { nil }
        }
        #expect(Set(targets) == Set(sources.map(\.id)))
        #expect(Set(entries.map(\.id)).count == entries.count)
    }
}

@Suite("MenuShowAllOnlyWhereMore")
struct MenuShowAllOnlyWhereMoreTests {
    @Test func anInstallationWhoseRowsAreAllShownGetsNoShowAll() {
        let busy = ActiveTasksTests.installation(
            "Garden",
            list: ActiveTasksTests.list(threads: (1...6).map { ActiveTasksTests.row("g\($0)", "G\($0)", minutes: $0) }))
        let small = ActiveTasksTests.installation(
            "Site", list: ActiveTasksTests.list(threads: [ActiveTasksTests.row("s1", "S1", minutes: 0)]))
        let entries = ActiveTasks.make(sources: [busy, small], now: ActiveTasksTests.now).entries()
        let targets = entries.compactMap { entry -> UUID? in
            if case .showAll(_, let installation, _) = entry { installation } else { nil }
        }
        #expect(targets == [busy.id])
    }
}
