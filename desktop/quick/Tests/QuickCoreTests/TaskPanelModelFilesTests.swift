import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

private let oneHost = "one.example.test"

@MainActor @Suite struct TaskPanelModelFilesTests {
    private func ready() async throws -> (PanelHarness, Instance, TaskPanelModel) {
        let harness = PanelHarness()
        let instance = try await harness.pair(oneHost)
        try harness.transport.setOptions(panelOptions())
        try harness.seedLists(instance, panelOptions())
        await harness.sessions.start()
        let model = await harness.model(instance)
        await model.opened()
        return (harness, instance, model)
    }

    private func add(_ model: TaskPanelModel, _ name: String, bytes: Int = 10, isImage: Bool = false) async
        -> AttachResult
    {
        await model.attach(
            Data(repeating: 1, count: bytes), fileName: name, contentType: isImage ? "image/png" : "text/plain",
            isImage: isImage, stored: { _ in })
    }

    @Test func theLimitsAreThoseOfTheYak() async throws {
        let (_, _, model) = try await ready()
        await waitUntil("limits") { await model.attachmentLimits() != nil }
        #expect(await model.attachmentLimits() == FileLimits(maxFiles: 4, maxFileBytes: 100))
    }

    @Test func aFileLivesWithTheDraftUnderItsKeyAndSurvivesARestart() async throws {
        let (harness, instance, model) = try await ready()
        model.text = "Look at this"
        #expect(await add(model, "notes.txt") == .stored)
        #expect(await add(model, "shot.png", isImage: true) == .stored)
        #expect(model.attachments.map(\.reference) == ["File #1", "Image #2"])
        await model.closed()
        let draft = try #require(await harness.draft(instance))
        let key = try #require(draft.sendKey)
        #expect(draft.attachments.count == 2)
        #expect(draft.attachments.allSatisfy { $0.path.contains(key.uuidString) })
        let again = await harness.model(instance)
        await again.opened()
        #expect(again.attachments == draft.attachments)
        #expect(try harness.files.read(draft.attachments[0].path) == Data(repeating: 1, count: 10))
    }

    @Test func referencesNeverRepeatAfterARemoval() async throws {
        let (_, _, model) = try await ready()
        _ = await add(model, "a.txt")
        _ = await add(model, "b.txt")
        await model.removeAttachment(model.attachments[0])
        _ = await add(model, "c.txt")
        #expect(model.attachments.map(\.reference) == ["File #2", "File #3"])
    }

    @Test func removingAFileDeletesItFromDisk() async throws {
        let (harness, _, model) = try await ready()
        _ = await add(model, "a.txt")
        let stored = try #require(model.attachments.first)
        await model.removeAttachment(stored)
        #expect(model.attachments.isEmpty)
        #expect(try harness.files.read(stored.path) == nil)
    }

    @Test func aRemovedFileIsOutOfTheSavedDraftBeforeItsBytesGo() async throws {
        let (harness, instance, model) = try await ready()
        model.text = "Look"
        _ = await add(model, "a.txt")
        _ = await add(model, "b.txt")
        await model.closed()
        let first = try #require(model.attachments.first)
        await model.removeAttachment(first)
        let draft = try #require(await harness.draft(instance))
        #expect(draft.attachments.map(\.fileName) == ["b.txt"])
        #expect(try harness.files.read(first.path) == nil)
    }

    @Test func theLimitsOfTheYakStopTooManyAndTooLargeFiles() async throws {
        let (_, _, model) = try await ready()
        await waitUntil("limits") { await model.attachmentLimits() != nil }
        #expect(await add(model, "big.bin", bytes: 101) == .tooLarge(100))
        for index in 1...4 { #expect(await add(model, "f\(index).txt") == .stored) }
        #expect(await add(model, "f5.txt") == .tooMany(4))
        #expect(model.attachments.count == 4)
    }

    @Test func aTaskStartedWithFilesCarriesThem() async throws {
        let (harness, instance, model) = try await ready()
        model.text = "Fix the footer"
        _ = await add(model, "notes.txt")
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let item = try #require(try harness.savedOutbox(instance).first { $0.id == key })
        #expect(item.attachments.map(\.fileName) == ["notes.txt"])
        #expect(model.attachments.isEmpty)
    }

    @Test func aFileAddedAfterAStartThatStayedOpenGetsANewKey() async throws {
        let (harness, instance, model) = try await ready()
        let folder = harness.folder.appending(
            path: (OutboxInbox.itemsPath(instance.id) as NSString).deletingLastPathComponent)
        model.text = "Fix the footer"
        #expect(await add(model, "a.txt") == .stored)
        try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        try FileManager.default.setAttributes([.posixPermissions: 0o500], ofItemAtPath: folder.path)
        #expect(await model.start() == .stayedOpen)
        #expect(model.attachments.count == 1)
        #expect(await add(model, "b.txt") == .stored)
        try FileManager.default.setAttributes([.posixPermissions: 0o700], ofItemAtPath: folder.path)
        guard case .started(let key) = await model.start() else {
            Issue.record("not started")
            return
        }
        let item = try #require(try harness.savedOutbox(instance).first { $0.id == key })
        #expect(item.attachments.map(\.fileName) == ["a.txt", "b.txt"])
        #expect(try item.attachments.allSatisfy { try harness.files.read($0.path) != nil })
    }

    @Test func aFullDiskSaysSoAndKeepsTheFilesThatAreThere() async throws {
        let (harness, instance, model) = try await ready()
        _ = await add(model, "a.txt")
        let folder = harness.folder.appending(path: (model.attachments[0].path as NSString).deletingLastPathComponent)
        try FileManager.default.setAttributes([.posixPermissions: 0o500], ofItemAtPath: folder.path)
        let result = await add(model, "b.txt")
        try FileManager.default.setAttributes([.posixPermissions: 0o700], ofItemAtPath: folder.path)
        #expect(result == .notSaved && model.notice == .notSaved)
        #expect(model.attachments.map(\.fileName) == ["a.txt"])
        _ = instance
    }

    @Test func theLoaderForWorkAsksTheInstallationOfTheWindow() async throws {
        let (harness, _, model) = try await ready()
        harness.transport.set(
            "work", .json(200, #"{"defaultBranch":"main","pullRequests":[],"branches":[],"hasMore":false}"#))
        let list = try await model.workLoader(repo: "example/web")("", nil)
        #expect(list.defaultBranch == "main" && harness.transport.count("work") >= 1)
    }

    @Test func aGitHubOutageIsNotAYakThatDoesNotAnswer() async throws {
        let (harness, instance, model) = try await ready()
        harness.transport.set("work", .json(503, #"{"error":"github_unavailable","message":"Down","details":{}}"#))
        do {
            _ = try await model.workLoader(repo: "example/web")("", nil)
            Issue.record("did not throw")
        } catch {
            guard case .server(let refusal) = error else { return }
            #expect(refusal.code == "github_unavailable")
        }
        #expect(harness.sessions.health(instance.id) == .ready)
    }
}
