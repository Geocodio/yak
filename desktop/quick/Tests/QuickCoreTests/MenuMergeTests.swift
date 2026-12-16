import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@MainActor
@Suite("MenuMerge")
struct MenuMergeTests {
    private static func list(ready: Bool) -> String {
        let rows =
            ready ? [ViewerStateMenuTests.row("c", "ready_to_merge")] : [ViewerStateMenuTests.row("d", "working")]
        return """
            {"starred":[],"needsYou":[],"threads":[\(rows.joined(separator: ","))],"needsYouCount":0,
             "hasAnyThreads":true}
            """
    }

    private func readyModel() async throws -> (PanelHarness, MenuTasksModel, ActiveTaskRow) {
        let harness = PanelHarness()
        harness.transport.set("threads", .json(200, Self.list(ready: true)))
        _ = try await harness.pair("one.example.test")
        await harness.sessions.start()
        let model = MenuTasksModel(sessions: harness.sessions, clock: SteppedClock())
        model.start()
        await waitUntil("the ready row") { model.tasks.readyToMerge.rows.count == 1 }
        return (harness, model, model.tasks.readyToMerge.rows[0])
    }

    @Test func onlyAReadyRowCanMergeAndItsStateFollowsTheRunningMerges() throws {
        let list = try ViewerStateMenuTests.decode(rows: [
            ViewerStateMenuTests.row("a", "needs_you"), ViewerStateMenuTests.row("c", "ready_to_merge"),
        ])
        let tasks = ViewerStateMenuTests.tasks(list)
        #expect(tasks.needsYou.rows[0].mergeState(merging: []) == .none)
        let ready = tasks.readyToMerge.rows[0]
        #expect(ready.mergeThreadID == "c")
        #expect(ready.mergeState(merging: []) == .available)
        #expect(ready.mergeState(merging: [ready.id]) == .merging)
    }

    @Test func aCleanMergeKeepsTheSpinnerUntilTheRowLeavesTheList() async throws {
        let (harness, model, row) = try await readyModel()
        defer { model.stop() }
        harness.transport.set("merge", .json(202, #"{"status":"merging","run":{"id":1}}"#))
        #expect(await model.merge(row) == .merging)
        #expect(model.mergingRows == [row.id])
        #expect(harness.transport.count("merge") == 1)
        // The refresh after the accepted merge no longer lists the thread as ready.
        harness.transport.set("threads", .json(200, Self.list(ready: false)))
        await waitUntil("the row left") { model.mergingRows.isEmpty && model.tasks.readyToMerge.rows.isEmpty }
    }

    @Test(arguments: [
        PanelAnswer.json(409, #"{"error":"merge_not_clean","message":"Not clean.","details":{"number":41}}"#),
        .json(409, #"{"error":"github_token_needed","message":"Connect GitHub.","details":{}}"#),
        .json(404, #"{"error":"not_found","message":"Gone."}"#),
    ])
    func anythingButACleanMergeOpensTheThread(answer: PanelAnswer) async throws {
        let (harness, model, row) = try await readyModel()
        defer { model.stop() }
        harness.transport.set("merge", answer)
        #expect(await model.merge(row) == .openThread)
        #expect(model.mergingRows.isEmpty)
    }
}
