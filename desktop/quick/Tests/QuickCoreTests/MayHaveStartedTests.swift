import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

@Suite("MayHaveStarted")
struct MayHaveStartedTests {
    private func item(
        state: OutboxState, reached: Bool, files: Bool = false
    ) -> OutboxItem {
        OutboxItem(
            id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: "Fix", model: nil,
            delivery: .steer,
            attachments: files
                ? [OutboxAttachment(reference: "r", fileName: "a.png", contentType: "image/png", path: "a")] : [],
            state: state, mayHaveReachedServer: reached, createdAt: Date())
    }

    @Test func aWaitingTaskWithoutFilesFollowsTheFlag() {
        #expect(item(state: .waiting, reached: true).mayHaveStarted(bodyMayHaveBeenSent: false))
        #expect(item(state: .queued, reached: true).mayHaveStarted(bodyMayHaveBeenSent: false))
        #expect(!item(state: .waiting, reached: false).mayHaveStarted(bodyMayHaveBeenSent: false))
    }

    @Test func aWaitingTaskWithFilesMayHaveStartedByTheFlagOrTheLedger() {
        #expect(item(state: .waiting, reached: true, files: true).mayHaveStarted(bodyMayHaveBeenSent: false))
        #expect(item(state: .waiting, reached: false, files: true).mayHaveStarted(bodyMayHaveBeenSent: true))
        #expect(!item(state: .waiting, reached: false, files: true).mayHaveStarted(bodyMayHaveBeenSent: false))
    }

    @Test func aTaskOnTheWireIsJudgedByTheLedgerAlone() {
        #expect(!item(state: .sending, reached: true).mayHaveStarted(bodyMayHaveBeenSent: true))
        #expect(!item(state: .sending, reached: true, files: true).mayHaveStarted(bodyMayHaveBeenSent: false))
        #expect(item(state: .slow, reached: true, files: true).mayHaveStarted(bodyMayHaveBeenSent: true))
    }

    @Test func aRefusedTaskNeverHasStarted() {
        #expect(
            !item(state: .refused(OutboxRefusal(code: "x", message: "No")), reached: true, files: true)
                .mayHaveStarted(bodyMayHaveBeenSent: true))
    }
}
