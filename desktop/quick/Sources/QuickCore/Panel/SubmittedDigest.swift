import CryptoKit
import Foundation
import YakKit

/// The digest of what a draft held when it was handed to the outbox under its key. The key belongs to that content: a
/// draft that holds anything else needs a new key. Files count by what they are called, not by where they are stored,
/// so a copy of a file in another folder is the same file. The text is trimmed, as the send trims it.
enum SubmittedDigest {
    private struct Basis: Encodable {
        let text: String
        let newThread: NewThreadDraft?
        let files: [[String]]
    }

    static func of(text: String, newThread: NewThreadDraft?, attachments: [OutboxAttachment]) -> String {
        let basis = Basis(
            text: text.trimmingCharacters(in: .whitespacesAndNewlines), newThread: newThread,
            files: attachments.map { [$0.reference, $0.fileName, $0.contentType] })
        let encoder = JSONEncoder()
        encoder.outputFormatting = .sortedKeys
        let data = (try? encoder.encode(basis)) ?? Data()
        return SHA256.hash(data: data).map { String(format: "%02x", $0) }.joined()
    }
}
