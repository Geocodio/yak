import Testing

@testable import YakKit

@Suite struct ComposerAttachmentsNumberTests {
    @Test func theNextNumberFollowsTheHighestInUse() {
        #expect(ComposerAttachments.nextNumber(after: []) == 1)
        #expect(ComposerAttachments.nextNumber(after: ["File #1", "Image #2"]) == 3)
        // The first of two was removed: the second keeps its number and the next is a new one.
        #expect(ComposerAttachments.nextNumber(after: ["Image #2"]) == 3)
        #expect(ComposerAttachments.nextNumber(after: ["odd", "File #x"]) == 1)
    }
}
