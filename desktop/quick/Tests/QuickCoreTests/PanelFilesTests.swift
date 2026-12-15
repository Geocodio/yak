import AppKit
import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

/// A window that holds files in memory; `gate` holds the store until the test lets it go.
@MainActor final class FakeFileSink: PanelFileSink {
    var attachments: [OutboxAttachment] = []
    var limits: FileLimits? = FileLimits(maxFiles: 3, maxFileBytes: 100)
    var gate: Gate?
    var stored: [(name: String, size: Int)] = []
    var removed: [OutboxAttachment] = []
    var result: AttachResult = .stored

    func attachmentLimits() async -> FileLimits? { limits }

    func attach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        stored onStored: @escaping @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult {
        if let gate { await gate.wait() }
        guard result == .stored else { return result }
        let reference = "\(isImage ? "Image" : "File") #\(attachments.count + 1)"
        let attachment = OutboxAttachment(
            reference: reference, fileName: fileName, contentType: contentType, path: "files/\(UUID().uuidString)")
        attachments.append(attachment)
        stored.append((fileName, data.count))
        onStored(attachment)
        return .stored
    }

    func removeAttachment(_ attachment: OutboxAttachment) async {
        removed.append(attachment)
        attachments.removeAll { $0 == attachment }
    }
}

private func pngData() -> Data {
    let bitmap = NSBitmapImageRep(
        bitmapDataPlanes: nil, pixelsWide: 2, pixelsHigh: 2, bitsPerSample: 8, samplesPerPixel: 4, hasAlpha: true,
        isPlanar: false, colorSpaceName: .deviceRGB, bytesPerRow: 0, bitsPerPixel: 0)!
    return bitmap.representation(using: .png, properties: [:])!
}

@MainActor @Suite struct PanelFilesTests {
    let folder = FileManager.default.temporaryDirectory.appending(path: "panel-files-\(UUID().uuidString)")

    init() throws { try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true) }

    private func file(_ name: String, bytes: Int = 10) throws -> URL {
        let url = folder.appending(path: name)
        try Data(repeating: 7, count: bytes).write(to: url)
        return url
    }

    private func settled(_ files: PanelFiles) async { await files.waitUntilPrepared() }

    @Test func aPastedImageIsAPngCalledScreenshot() async throws {
        let sink = FakeFileSink()
        let files = PanelFiles(sink: sink)
        files.add(image: pngData())
        files.add(image: pngData())
        await settled(files)
        #expect(files.items.map(\.name) == ["screenshot.png", "screenshot-2.png"])
        #expect(sink.attachments.allSatisfy { $0.contentType == "image/png" && $0.reference.hasPrefix("Image") })
    }

    @Test func anImageInAnotherFormatBecomesAPng() async throws {
        let sink = FakeFileSink()
        sink.limits = FileLimits(maxFiles: 3, maxFileBytes: 10_000)
        let files = PanelFiles(sink: sink)
        let tiff = try #require(NSImage(data: pngData())?.tiffRepresentation)
        files.add(image: tiff)
        await settled(files)
        #expect(sink.stored.count == 1)
        let first = try #require(sink.attachments.first)
        #expect(first.fileName == "screenshot.png")
    }

    @Test func moreFilesThanTheMostAreRefusedByName() async throws {
        let sink = FakeFileSink()
        sink.limits = FileLimits(maxFiles: 2, maxFileBytes: 100)
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt"), try file("b.txt"), try file("c.txt"), try file("d.txt")])
        await settled(files)
        #expect(files.items.map(\.name) == ["a.txt", "b.txt"])
        #expect(files.notice == .tooManyFiles(names: ["c.txt", "d.txt"], maximum: 2))
        #expect(!files.hasProblem)
    }

    @Test func aFileOverTheLimitIsRefusedFromItsSizeAndNeverRead() async throws {
        let sink = FakeFileSink()
        let reads = ReadCounter()
        let files = PanelFiles(
            sink: sink,
            readData: { url in
                reads.count += 1
                return try Data(contentsOf: url)
            })
        files.add([try file("export.zip", bytes: 101), try file("small.txt", bytes: 100)])
        await settled(files)
        #expect(files.items.map(\.state) == [.tooLarge, .ready])
        #expect(reads.count == 1)
        #expect(files.hasProblem)
    }

    @Test func aFolderAndAMissingFileAreUnreadable() async throws {
        let sink = FakeFileSink()
        let files = PanelFiles(sink: sink)
        let directory = folder.appending(path: "a-folder")
        try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
        files.add([directory, folder.appending(path: "missing.txt")])
        await settled(files)
        #expect(files.items.map(\.state) == [.unreadable, .unreadable])
        #expect(sink.attachments.isEmpty)
    }

    @Test func anAliasThatCannotBeResolvedIsUnreadable() async throws {
        let target = try file("target.txt")
        let alias = folder.appending(path: "alias.txt")
        let bookmark = try target.bookmarkData(options: .suitableForBookmarkFile)
        try URL.writeBookmarkData(bookmark, to: alias)
        try FileManager.default.removeItem(at: target)
        let files = PanelFiles(sink: FakeFileSink())
        files.add([alias])
        await settled(files)
        #expect(files.items.map(\.state) == [.unreadable])
    }

    @Test func anAliasThatResolvesIsTheFileItPointsTo() async throws {
        let target = try file("target.txt", bytes: 12)
        let alias = folder.appending(path: "alias.txt")
        try URL.writeBookmarkData(try target.bookmarkData(options: .suitableForBookmarkFile), to: alias)
        let sink = FakeFileSink()
        let files = PanelFiles(sink: sink)
        files.add([alias])
        await settled(files)
        #expect(sink.stored.map(\.size) == [12])
    }

    @Test func startWaitsForFilesThatArePreparing() async throws {
        let sink = FakeFileSink()
        let gate = Gate()
        sink.gate = gate
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt")])
        #expect(files.isPreparing && files.items.map(\.state) == [.preparing])
        var didFinish = false
        let waiting = Task {
            await files.waitUntilPrepared()
            didFinish = true
        }
        await waitUntil("the store waits") { gate.waitingCount == 1 }
        #expect(!didFinish)
        gate.open()
        await waiting.value
        #expect(didFinish && !files.isPreparing && files.items.map(\.state) == [.ready])
    }

    @Test func aFileOfAnEarlierDraftShowsAsReady() async throws {
        let sink = FakeFileSink()
        sink.attachments = [
            OutboxAttachment(reference: "File #1", fileName: "notes.txt", contentType: "text/plain", path: "files/x")
        ]
        let files = PanelFiles(sink: sink)
        #expect(files.items.map(\.name) == ["notes.txt"] && files.items.map(\.state) == [.ready])
    }

    @Test func removingAReadyFileTakesItFromTheWindow() async throws {
        let sink = FakeFileSink()
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt"), try file("b.txt")])
        await settled(files)
        let first = try #require(files.items.first)
        await files.remove(first)
        #expect(files.items.map(\.name) == ["b.txt"] && sink.removed.count == 1)
    }

    @Test func aFileRemovedWhilePreparingIsNotKept() async throws {
        let sink = FakeFileSink()
        let gate = Gate()
        sink.gate = gate
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt")])
        await waitUntil("the store waits") { gate.waitingCount == 1 }
        await files.remove(try #require(files.items.first))
        gate.open()
        await settled(files)
        for _ in 0..<20 { await Task.yield() }
        #expect(files.items.isEmpty && sink.attachments.isEmpty)
    }

    @Test func aFailedFileCanBeRemoved() async throws {
        let files = PanelFiles(sink: FakeFileSink())
        files.add([folder.appending(path: "missing.txt")])
        await settled(files)
        await files.remove(try #require(files.items.first))
        #expect(files.items.isEmpty && !files.hasProblem)
    }
}

final class ReadCounter: @unchecked Sendable {
    private let lock = NSLock()
    private var value = 0
    var count: Int {
        get { lock.withLock { value } }
        set { lock.withLock { value = newValue } }
    }
}
