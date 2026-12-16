import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@Suite("ViewerStateMenu")
struct ViewerStateMenuTests {
    static func row(
        _ id: String, _ state: String?, reason: String? = nil, step: String? = nil, extra: String = ""
    ) -> String {
        """
        {"id":"\(id)","title":"Thread \(id)","repo":"example/web","status":"running",
         \(state.map { "\"viewerState\":\"\($0)\"," } ?? "")
         \(reason.map { "\"needsYouReason\":\"\($0)\"," } ?? "")
         \(step.map { "\"step\":\"\($0)\"," } ?? "")
         "stateLine":"Line \(id)","isDusty":false,"idleDays":null,
         "isPrivate":false,"isShared":false,"isUnattended":false,"isStarred":false,"canDelete":true,
         "lastActivityAt":"\(ActiveTasksTests.ago(5))","group":"today","children":[]\(extra)}
        """
    }

    static func decode(rows: [String], attentionCount: String = "") throws -> ThreadList {
        let json = """
            {"starred":[],"needsYou":[],"threads":[\(rows.joined(separator: ","))],"needsYouCount":0,
             "hasAnyThreads":true\(attentionCount)}
            """
        return try JSONDecoder().decode(ThreadList.self, from: Data(json.utf8))
    }

    static func tasks(_ list: ThreadList) -> ActiveTasks {
        ActiveTasks.make(
            sources: [ActiveTasksTests.installation("Example", list: list)], now: ActiveTasksTests.now)
    }

    @Test func sectionsFollowTheViewerStates() throws {
        let list = try Self.decode(
            rows: [
                Self.row("a", "needs_you"), Self.row("b", "review_for_you"), Self.row("c", "ready_to_merge"),
                Self.row("d", "working", step: "Running the tests"), Self.row("e", "your_turn", reason: "unseen"),
                Self.row("f", "your_turn"), Self.row("g", "waiting_on_others"), Self.row("h", "merged"),
            ], attentionCount: ",\"attentionCount\":2")
        let entries = Self.tasks(list).entries()
        let titles = entries.compactMap { entry -> String? in
            if case .header(_, let title, _) = entry { title } else { nil }
        }
        #expect(titles == ["Needs you", "Review for you", "Ready to merge", "Working", "Your turn"])
        let rows = entries.compactMap { entry -> String? in
            if case .row(let row) = entry { row.title } else { nil }
        }
        #expect(rows == ["Thread a", "Thread b", "Thread c", "Thread d", "Thread e"])
    }

    @Test func withoutViewerStatesTheOldSectionsStay() throws {
        let list = try Self.decode(rows: [Self.row("a", nil, step: "Running the tests")])
        let tasks = Self.tasks(list)
        #expect(tasks.working.rows.map(\.title) == ["Thread a"])
        #expect(tasks.reviewForYou.count + tasks.readyToMerge.count + tasks.yourTurn.count == 0)
    }

    @Test func iconCountIsTheAttentionCount() throws {
        let list = try Self.decode(
            rows: [Self.row("a", "needs_you"), Self.row("b", "review_for_you")], attentionCount: ",\"attentionCount\":7"
        )
        #expect(Self.tasks(list).icon == .count(7))
        let counted = try Self.decode(rows: [Self.row("a", "needs_you"), Self.row("b", "review_for_you")])
        #expect(Self.tasks(counted).icon == .count(2))
    }

    @Test func rowsDecodeLeniently() throws {
        let list = try Self.decode(rows: [Self.row("a", "from_the_future"), Self.row("b", "your_turn")])
        #expect(list.threads.map(\.viewerState) == [nil, .yourTurn])
        #expect(list.threads[1].stateLine == "Line b")
        #expect(list.attentionCount == nil)
    }
}
