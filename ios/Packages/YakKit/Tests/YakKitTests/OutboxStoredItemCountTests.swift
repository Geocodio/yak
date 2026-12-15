import Foundation
import Testing

@testable import YakKit

struct OutboxStoredItemCountTests {
    private let instance = UUID()

    private func item() -> OutboxItem {
        OutboxItem(
            id: UUID(), target: .thread("t1"), text: "task", model: nil, delivery: .afterTurn, attachments: [],
            createdAt: Date())
    }

    @Test func nothingStoredCountsZero() {
        #expect(OutboxInbox.storedItemCount(instance: instance, files: InMemoryFileStore()) == 0)
    }

    @Test func theSavedListAndTheInboxAreCounted() throws {
        let files = InMemoryFileStore()
        try files.write(
            JSONEncoder().encode([item(), item()]), to: OutboxInbox.itemsPath(instance), protection: .untilFirstUnlock)
        try files.write(
            Data("{}".utf8), to: OutboxInbox.itemPath(instance: instance, id: UUID()), protection: .untilFirstUnlock)
        #expect(OutboxInbox.storedItemCount(instance: instance, files: files) == 3)
    }

    @Test func anUnreadableListGivesNil() throws {
        let files = InMemoryFileStore()
        try files.write(Data("nope".utf8), to: OutboxInbox.itemsPath(instance), protection: .untilFirstUnlock)
        #expect(OutboxInbox.storedItemCount(instance: instance, files: files) == nil)
    }
}
