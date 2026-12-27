import Foundation
import Testing
import YakKit

@testable import Yak

struct ShareSenderTests {
    private let files = InMemoryFileStore()
    private let transport = RecordingTransport()
    private let staging = "\(InstanceFolders.shareStaging)/test"
    private let key = UUID()
    private let yak = Instance(
        url: URL(string: "https://yak.example.com")!, name: "Example Yak", userName: "Test person", lastUsedAt: Date())

    private var sender: ShareSender {
        ShareSender(files: files) { [transport] instance, token in
            APIClient(
                baseURL: instance.url, token: token, transport: transport, appVersion: "1", systemDescription: "test")
        }
    }

    private func draft(_ target: OutboxTarget) -> OutboxDraft {
        OutboxDraft(
            target: target, text: "Look at this",
            attachments: [
                OutboxAttachment(reference: "Image #1", fileName: "1-a.jpg", contentType: "image/jpeg", path: "unused")
            ], sendKey: key)
    }

    @Test func aMessageGoesOutWithItsPictureAndKey() async throws {
        try files.write(Data("picture".utf8), to: "\(staging)/1-a.jpg", protection: .untilFirstUnlock)
        await transport.on("POST threads/d0e515ef/messages", status: 500, body: "{}")
        await #expect(throws: APIFailure.self) {
            try await sender.send(draft(.thread("d0e515ef")), stagingFolder: staging, to: yak, token: "secret")
        }
        let body = try #require(await transport.bodies(of: "POST threads/d0e515ef/messages").first)
        #expect(body.contains("Look at this") && body.contains("picture") && body.contains("filename=\"1-a.jpg\""))
        #expect(body.lowercased().contains(key.uuidString.lowercased()))
        #expect(try files.read("\(staging)/1-a.jpg") != nil)
    }

    @Test func aMissingPictureSendsNothing() async {
        await #expect(throws: APIFailure.encodingFailed) {
            try await sender.send(draft(.thread("d0e515ef")), stagingFolder: staging, to: yak, token: "secret")
        }
        #expect(await transport.recorded.isEmpty)
    }
}
