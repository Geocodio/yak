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
    var gatesByName: [String: Gate] = [:]
    var isLocked = false
    var stored: [(name: String, size: Int)] = []
    var removed: [OutboxAttachment] = []
    var result: AttachResult = .stored

    func attachmentLimits() async -> FileLimits? { limits }

    func attach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        stored onStored: @escaping @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult {
        if let gate { await gate.wait() }
        if let gate = gatesByName[fileName] { await gate.wait() }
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

/// A promise of files that delivers what the test gives it, when the test says.
@MainActor final class FakeFilePromise: FilePromise {
    let fileNames: [String]
    var deliveries: [@Sendable (URL?) -> Void] = []
    var folder: URL?

    init(_ names: [String]) { fileNames = names }

    func receive(into folder: URL, delivered: @escaping @Sendable (URL?) -> Void) {
        self.folder = folder
        deliveries.append(delivered)
    }
}

@MainActor @Suite final class PanelFilesTests {
    let folder = FileManager.default.temporaryDirectory.appending(path: "panel-files-\(UUID().uuidString)")

    init() throws { try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true) }

    deinit { try? FileManager.default.removeItem(at: folder) }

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

extension PanelFilesTests {
    @Test func aLockedWindowRefusesFilesAndSaysSo() async throws {
        let sink = FakeFileSink()
        sink.isLocked = true
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt")])
        files.add(image: pngData())
        #expect(files.items.isEmpty && files.notice == .filesWhileStarting)
        sink.isLocked = false
        files.add([try file("b.txt")])
        #expect(files.notice == nil)
    }

    @Test func aResetKeepsTheFilesThatAreStillBeingPrepared() async throws {
        let sink = FakeFileSink()
        let gate = Gate()
        sink.gatesByName = ["slow.txt": gate]
        let files = PanelFiles(sink: sink)
        files.add([try file("done.txt"), try file("slow.txt"), folder.appending(path: "gone.txt")])
        await waitUntil("one waits") { gate.waitingCount == 1 }
        await waitUntil("the others finished") { files.items.map(\.state) == [.ready, .preparing, .unreadable] }
        files.reset()
        #expect(files.items.map(\.name).contains("slow.txt") && files.items.map(\.state).contains(.preparing))
        #expect(!files.items.contains { $0.state == .unreadable })
        gate.open()
        await files.waitUntilPrepared()
    }

    @Test func aSlowFileDoesNotHoldBackTheOthersAndTheOrderStays() async throws {
        let sink = FakeFileSink()
        let gate = Gate()
        sink.gatesByName = ["slow.txt": gate]
        let files = PanelFiles(sink: sink)
        files.add([try file("slow.txt"), try file("fast.txt")])
        await waitUntil("the fast one is ready") { files.items.map(\.state) == [.preparing, .ready] }
        #expect(files.items.map(\.name) == ["slow.txt", "fast.txt"])
        gate.open()
        await files.waitUntilPrepared()
        #expect(files.items.map(\.state) == [.ready, .ready])
    }

    @Test func theWaitBeforeStartEndsAtTheLimitAndNamesTheFile() async throws {
        let sink = FakeFileSink()
        let gate = Gate()
        sink.gate = gate
        let clock = TickClock()
        let files = PanelFiles(sink: sink, clock: clock)
        files.add([try file("photo.heic")])
        let check = Task { await files.checkBeforeStart() }
        await waitUntil("the limit runs") { clock.sleeperCount >= 1 }
        clock.tick()
        #expect(await check.value == false)
        #expect(files.notice == .fileStillReading("photo.heic"))
        gate.open()
        await files.waitUntilPrepared()
        #expect(files.notice == nil && files.items.map(\.state) == [.ready])
        #expect(await files.checkBeforeStart())
    }

    @Test func aFileThatCannotBeSentStopsStart() async throws {
        let files = PanelFiles(sink: FakeFileSink())
        files.add([folder.appending(path: "missing.txt")])
        #expect(await files.checkBeforeStart() == false)
        #expect(files.notice == nil)
        await files.remove(try #require(files.items.first))
        #expect(await files.checkBeforeStart())
    }

    @Test func anImageThatIsTooBigInBytesOrPixelsIsRefusedBeforeItIsDecoded() async throws {
        let sink = FakeFileSink()
        sink.limits = FileLimits(maxFiles: 3, maxFileBytes: 10_000)
        let tiff = try #require(NSImage(data: pngData())?.tiffRepresentation)
        let byBytes = PanelFiles(sink: sink, maximumImageBytes: 10)
        byBytes.add(image: tiff)
        await byBytes.waitUntilPrepared()
        #expect(byBytes.items.map(\.state) == [.tooLarge])
        let byPixels = PanelFiles(sink: sink, maximumImagePixels: 3)
        byPixels.add(image: tiff)
        byPixels.add(image: pngData())
        await byPixels.waitUntilPrepared()
        #expect(byPixels.items.map(\.state) == [.tooLarge, .tooLarge])
        #expect(sink.attachments.isEmpty)
    }

    @Test func aFilePromiseIsReceivedPreparedAndStoredLikeAFile() async throws {
        let sink = FakeFileSink()
        let files = PanelFiles(sink: sink)
        let promise = FakeFilePromise(["mail.pdf", "huge.bin", "broken.txt"])
        files.add(promises: [promise])
        #expect(files.items.map(\.name) == ["mail.pdf", "huge.bin", "broken.txt"])
        #expect(files.items.allSatisfy { $0.state == .preparing })
        let received = try #require(promise.folder)
        try FileManager.default.createDirectory(at: received, withIntermediateDirectories: true)
        let pdf = received.appending(path: "mail.pdf")
        try Data(repeating: 1, count: 20).write(to: pdf)
        let huge = received.appending(path: "huge.bin")
        try Data(repeating: 1, count: 101).write(to: huge)
        let deliver = try #require(promise.deliveries.first)
        deliver(pdf)
        deliver(huge)
        deliver(nil)
        await files.waitUntilPrepared()
        #expect(files.items.map(\.state) == [.ready, .tooLarge, .unreadable])
        #expect(sink.stored.map(\.name) == ["mail.pdf"])
        #expect(!FileManager.default.fileExists(atPath: pdf.path))
    }

    @Test func thePromiseFolderGoesOnEveryPath() async throws {
        let sink = FakeFileSink()
        sink.limits = FileLimits(maxFiles: 1, maxFileBytes: 100)
        let files = PanelFiles(sink: sink)
        let crowded = FakeFilePromise(["a.txt", "b.txt"])
        files.add(promises: [crowded])
        let crowdedFolder = try #require(crowded.folder)
        try FileManager.default.createDirectory(at: crowdedFolder, withIntermediateDirectories: true)
        let first = crowdedFolder.appending(path: "a.txt")
        try Data(repeating: 1, count: 5).write(to: first)
        crowded.deliveries[0](first)
        crowded.deliveries[0](nil)
        await files.waitUntilPrepared()
        #expect(files.items.map(\.name) == ["a.txt"])
        #expect(!FileManager.default.fileExists(atPath: crowdedFolder.path))

        let removed = FakeFilePromise(["c.txt"])
        sink.limits = FileLimits(maxFiles: 5, maxFileBytes: 100)
        sink.gate = Gate()
        files.add(promises: [removed])
        let removedFolder = try #require(removed.folder)
        try FileManager.default.createDirectory(at: removedFolder, withIntermediateDirectories: true)
        let item = try #require(files.items.first { $0.name == "c.txt" })
        await files.remove(item)
        removed.deliveries[0](nil)
        sink.gate?.open()
        await files.waitUntilPrepared()
        #expect(!FileManager.default.fileExists(atPath: removedFolder.path))

        let empty = FakeFilePromise([])
        files.add(promises: [empty])
        #expect(empty.folder == nil)
        let leftovers = try FileManager.default.contentsOfDirectory(atPath: FileManager.default.temporaryDirectory.path)
        #expect(leftovers.filter { $0.hasPrefix("yak-quick-promise-") }.isEmpty)
    }

    @Test func aStartThatStayedOpenClearsTheNoticeAboutStarting() async throws {
        let sink = FakeFileSink()
        sink.isLocked = true
        let files = PanelFiles(sink: sink)
        files.add([try file("a.txt")])
        #expect(files.notice == .filesWhileStarting)
        files.startEnded()
        #expect(files.notice == nil)
    }

    @Test func theTimedWaitStopsItsWaiterWhenTheLimitEnds() async throws {
        let sink = FakeFileSink()
        sink.gate = Gate()
        let clock = TickClock()
        let files = PanelFiles(sink: sink, clock: clock)
        files.add([try file("slow.bin")])
        let wait = Task { await files.waitUntilPrepared(timeout: .seconds(5)) }
        await waitUntil("the waiter waits") { files.idleWaiters.count == 1 }
        await waitUntil("the limit runs") { clock.sleeperCount >= 1 }
        clock.tick()
        #expect(await wait.value == false)
        await waitUntil("the waiter is gone") { files.idleWaiters.isEmpty }
        sink.gate?.open()
        await files.waitUntilPrepared()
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
