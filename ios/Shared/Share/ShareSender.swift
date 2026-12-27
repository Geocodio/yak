import Foundation
import YakKit

protocol ShareSending: Sendable {
    /// Sends the draft with the staged pictures. The Yak takes one `sendKey` once, so a repeat after a lost answer never
    /// becomes a second message.
    func send(_ draft: OutboxDraft, stagingFolder: String, to instance: Instance, token: String)
        async throws(APIFailure)
}

/// Sends while the sheet is open, so the person sees that the Yak took it.
struct ShareSender: ShareSending {
    let files: any FileStore
    let makeClient: @Sendable (Instance, String) -> APIClient

    func send(_ draft: OutboxDraft, stagingFolder: String, to instance: Instance, token: String)
        async throws(APIFailure)
    {
        guard let sendKey = draft.sendKey else { throw .encodingFailed }
        var parts: [MultipartBody.Part] = []
        for attachment in draft.attachments {
            guard let data = try? files.read("\(stagingFolder)/\(attachment.fileName)") else { throw .encodingFailed }
            parts.append(
                .file(
                    name: "attachments[]", fileName: attachment.fileName, contentType: attachment.contentType,
                    data: data))
        }
        let references = draft.attachments.map(\.reference)
        let client = makeClient(instance, token)
        switch draft.target {
        case .newThread(let thread):
            _ = try await client.send(
                .startThread(
                    thread, description: draft.text, sendKey: sendKey, attachments: parts, references: references))
        case .thread(let id):
            _ = try await client.send(
                .sendMessage(
                    id, text: draft.text, model: draft.model, delivery: draft.delivery, sendKey: sendKey,
                    attachments: parts, references: references))
        }
    }
}
