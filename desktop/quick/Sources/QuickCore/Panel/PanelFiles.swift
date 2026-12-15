import AppKit
import Foundation
import ImageIO
import Observation
import UniformTypeIdentifiers
import YakKit

/// The most files a task takes and the most bytes of one file.
public struct FileLimits: Equatable, Sendable {
    public var maxFiles: Int
    public var maxFileBytes: Int

    public init(maxFiles: Int, maxFileBytes: Int) {
        self.maxFiles = maxFiles
        self.maxFileBytes = maxFileBytes
    }

    /// What the app assumes before its Yak has told it.
    public static let assumed = FileLimits(maxFiles: 8, maxFileBytes: 10_485_760)
}

public enum AttachResult: Equatable, Sendable {
    case stored
    case tooMany(Int)
    case tooLarge(Int)
    /// The file could not be written next to the draft.
    case notSaved
}

/// Where the files of the window are kept: the files of the draft of the window, under its key.
@MainActor
public protocol PanelFileSink: AnyObject {
    var attachments: [OutboxAttachment] { get }
    /// True while a start runs: the window takes no more files.
    var isLocked: Bool { get }
    func attachmentLimits() async -> FileLimits?
    /// Stores the file with the draft. `stored` runs in the same step that adds it to the window.
    func attach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        stored: @escaping @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult
    func removeAttachment(_ attachment: OutboxAttachment) async
}

public struct PanelFile: Identifiable, Equatable, Sendable {
    public enum State: Equatable, Sendable { case preparing, ready, tooLarge, unreadable }

    public let id: String
    public var name: String
    /// The size on disk of a file that was added in this run.
    public var byteCount: Int?
    /// "File #2", for a file of an earlier draft whose size is not known.
    public var reference: String?
    public var state: State
    public var attachment: OutboxAttachment?
}

/// Files that another app writes when asked for them, as a drag from Mail, Photos or Safari offers.
@MainActor
public protocol FilePromise: AnyObject {
    var fileNames: [String] { get }
    /// Asks for the files in `folder`. `delivered` is called once per file, with the file or nil when it failed.
    func receive(into folder: URL, delivered: @escaping @Sendable (URL?) -> Void)
}

@MainActor
private final class ReceiverPromise: FilePromise {
    private let receiver: NSFilePromiseReceiver

    init(_ receiver: NSFilePromiseReceiver) { self.receiver = receiver }

    var fileNames: [String] { receiver.fileNames }

    func receive(into folder: URL, delivered: @escaping @Sendable (URL?) -> Void) {
        receiver.receivePromisedFiles(atDestination: folder, options: [:], operationQueue: .main) { url, error in
            delivered(error == nil ? url : nil)
        }
    }
}

/// Hands each delivered file to the entry that waits for it, by name; a failure goes to the first one still waiting.
private final class PromiseRouter: @unchecked Sendable {
    private let lock = NSLock()
    private var waiting: [(name: String, continuation: AsyncStream<URL?>.Continuation)]
    private var unfinished: Int

    init(_ waiting: [(name: String, continuation: AsyncStream<URL?>.Continuation)]) {
        self.waiting = waiting
        unfinished = waiting.count
    }

    func deliver(_ url: URL?) {
        let target = lock.withLock { () -> AsyncStream<URL?>.Continuation? in
            guard !waiting.isEmpty else { return nil }
            let index = url.flatMap { url in waiting.firstIndex { $0.name == url.lastPathComponent } } ?? 0
            return waiting.remove(at: index).continuation
        }
        target?.yield(url)
        target?.finish()
    }

    /// True for the last file to finish.
    func finishOne() -> Bool {
        lock.withLock {
            unfinished -= 1
            return unfinished == 0
        }
    }
}

/// The files of the window: it reads each file off the main thread, checks its size on disk before reading it, and hands
/// the bytes to the draft. The draft is the one place the files live; this only keeps what is not in it yet (a file that
/// is being prepared) or never will be (a file that is too large or cannot be read), so each can be shown and removed.
/// Files are prepared side by side; the chips keep the order in which they were added.
@MainActor @Observable
public final class PanelFiles {
    private struct Entry: Identifiable {
        let id = UUID()
        var name: String
        var byteCount: Int?
        var state: PanelFile.State
        var attachment: OutboxAttachment?
        /// It has a place among the files of the task, so it counts against the most.
        var isAdmitted = false
    }

    private var entries: [Entry] = []
    private var refusedNames: [String] = []
    private var refusedMaximum = 0
    private var isRefusingWhileLocked = false
    private var reportsStillReading = false

    @ObservationIgnored private let sink: any PanelFileSink
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let maximumImageBytes: Int
    @ObservationIgnored private let maximumImagePixels: Int
    @ObservationIgnored private let readData: @Sendable (URL) throws -> Data
    @ObservationIgnored private var tasks: [UUID: Task<Void, Never>] = [:]
    /// The places among the files of the task are handed out in the order the files were added.
    @ObservationIgnored private var admission: Task<Void, Never>?

    public init(
        sink: any PanelFileSink, clock: any YakClock = SystemClock(),
        maximumImageBytes: Int = DropIntake.maximumImageReadBytes, maximumImagePixels: Int = 100_000_000,
        readData: @escaping @Sendable (URL) throws -> Data = { try Data(contentsOf: $0) }
    ) {
        self.sink = sink
        self.clock = clock
        self.maximumImageBytes = maximumImageBytes
        self.maximumImagePixels = maximumImagePixels
        self.readData = readData
    }

    /// The files in the window, in order: those of the draft, then those added since.
    public var items: [PanelFile] {
        let inDraft = Set(sink.attachments.map(\.path))
        let known = Set(entries.compactMap(\.attachment?.path))
        let earlier = sink.attachments.filter { !known.contains($0.path) }.map {
            PanelFile(
                id: $0.path, name: $0.fileName, byteCount: nil, reference: $0.reference, state: .ready, attachment: $0)
        }
        let added = entries.compactMap { entry -> PanelFile? in
            if let attachment = entry.attachment, !inDraft.contains(attachment.path) { return nil }
            return PanelFile(
                id: entry.attachment?.path ?? entry.id.uuidString, name: entry.name, byteCount: entry.byteCount,
                reference: nil, state: entry.state, attachment: entry.attachment)
        }
        return earlier + added
    }

    public var isPreparing: Bool { entries.contains { $0.state == .preparing } }

    /// A file that is too large or cannot be read: the task does not start until it is removed.
    public var hasProblem: Bool { entries.contains { $0.state == .tooLarge || $0.state == .unreadable } }

    /// What to tell about the files: the window is busy starting, a file is still being read, or files were left out
    /// because the task holds the most already.
    public var notice: PanelNotice? {
        if isRefusingWhileLocked { return .filesWhileStarting }
        if reportsStillReading, let name = entries.first(where: { $0.state == .preparing })?.name {
            return .fileStillReading(name)
        }
        return refusedNames.isEmpty ? nil : .tooManyFiles(names: refusedNames, maximum: refusedMaximum)
    }

    // MARK: Adding

    /// False while a start runs: what is added then would be lost with the task that leaves the window.
    private func takesFiles() -> Bool {
        isRefusingWhileLocked = sink.isLocked
        guard !isRefusingWhileLocked else { return false }
        refusedNames = []
        reportsStillReading = false
        return true
    }

    /// Adds files by their addresses. They show at once as preparing.
    public func add(_ urls: [URL]) {
        guard takesFiles() else { return }
        for url in urls {
            let entry = Entry(name: url.lastPathComponent, state: .preparing)
            entries.append(entry)
            spawn(entry.id) { [self] limits in await prepare(entry.id, url: url, limits: limits) }
        }
    }

    /// Adds an image from the pasteboard or a drop; it becomes a PNG called screenshot.png, screenshot-2.png, and so on.
    public func add(image data: Data) {
        guard takesFiles() else { return }
        let taken = Set(items.map(\.name))
        var name = "screenshot.png"
        var counter = 2
        while taken.contains(name) {
            name = "screenshot-\(counter).png"
            counter += 1
        }
        let entry = Entry(name: name, state: .preparing)
        entries.append(entry)
        spawn(entry.id) { [self] limits in await prepare(entry.id, image: data, limits: limits) }
    }

    /// Adds the files that other apps promise. Each shows by its promised name while it is written and read.
    public func add(receivers: [NSFilePromiseReceiver]) {
        add(promises: receivers.map { ReceiverPromise($0) })
    }

    public func add(promises: [any FilePromise]) {
        guard takesFiles() else { return }
        for promise in promises {
            let folder = FileManager.default.temporaryDirectory.appending(
                path: "yak-quick-promise-\(UUID().uuidString)")
            try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            guard !promise.fileNames.isEmpty else {
                try? FileManager.default.removeItem(at: folder)
                continue
            }
            var streams: [(id: UUID, stream: AsyncStream<URL?>)] = []
            var waiting: [(name: String, continuation: AsyncStream<URL?>.Continuation)] = []
            for name in promise.fileNames {
                let entry = Entry(name: name, state: .preparing)
                entries.append(entry)
                let (stream, continuation) = AsyncStream<URL?>.makeStream()
                streams.append((entry.id, stream))
                waiting.append((name, continuation))
            }
            let router = PromiseRouter(waiting)
            for (id, stream) in streams {
                let finishOne: @MainActor @Sendable () -> Void = {
                    if router.finishOne() { try? FileManager.default.removeItem(at: folder) }
                }
                spawn(
                    id,
                    work: { [self] limits in
                        var iterator = stream.makeAsyncIterator()
                        if let delivered = await iterator.next(), let url = delivered {
                            await prepare(id, url: url, limits: limits)
                            try? FileManager.default.removeItem(at: url)
                        } else {
                            update(id) { $0.state = .unreadable }
                        }
                        finishOne()
                    },
                    skipped: finishOne)
            }
            promise.receive(into: folder) { router.deliver($0) }
        }
    }

    /// Returns when every file that was being prepared is done, ready or not.
    /// Cancelling the caller ends the wait; the files go on being prepared.
    public func waitUntilPrepared() async {
        while !tasks.isEmpty, !Task.isCancelled {
            let key = UUID()
            await withTaskCancellationHandler {
                await withCheckedContinuation { (waiter: CheckedContinuation<Void, Never>) in
                    if Task.isCancelled { waiter.resume() } else { idleWaiters[key] = waiter }
                }
            } onCancel: {
                Task { @MainActor in self.idleWaiters.removeValue(forKey: key)?.resume() }
            }
        }
    }

    var idleWaiters: [UUID: CheckedContinuation<Void, Never>] = [:]

    /// Like `waitUntilPrepared`, and gives up after `timeout`: false when files are still being prepared then.
    public func waitUntilPrepared(timeout: Duration) async -> Bool {
        let (answers, answer) = AsyncStream<Bool>.makeStream()
        let waiter = Task { @MainActor [self] in
            await waitUntilPrepared()
            answer.yield(true)
        }
        let timer = Task { [clock] in
            do { try await clock.sleep(for: timeout) } catch { return }
            answer.yield(false)
        }
        var iterator = answers.makeAsyncIterator()
        let finished = await iterator.next() ?? false
        timer.cancel()
        waiter.cancel()
        return finished
    }

    /// Whether the task may start: the files are read, and none of them is too large or unreadable. When a file is
    /// still being read after `timeout`, `notice` names it.
    public func checkBeforeStart(timeout: Duration = .seconds(5)) async -> Bool {
        guard await waitUntilPrepared(timeout: timeout) else {
            reportsStillReading = true
            return false
        }
        return !hasProblem
    }

    public func remove(_ file: PanelFile) async {
        refusedNames = []
        reportsStillReading = false
        entries.removeAll { $0.id.uuidString == file.id || $0.attachment?.path == file.id }
        if let attachment = file.attachment { await sink.removeAttachment(attachment) }
    }

    /// The window was emptied by a start: what was left over goes, except the files still being prepared, which belong
    /// to the next task.
    public func reset() {
        entries = entries.filter { $0.state == .preparing }
        startEnded()
    }

    /// A start ended, whether or not the window emptied: the notices about it go.
    public func startEnded() {
        refusedNames = []
        isRefusingWhileLocked = false
        reportsStillReading = false
    }

    // MARK: Preparing

    /// Gives the entry its place among the files, in the order of adding, then runs `work` beside the others.
    /// `skipped` runs when the entry never got its place, so whatever `work` would have released is released anyway.
    private func spawn(
        _ id: UUID, work: @escaping @MainActor (FileLimits) async -> Void, skipped: @escaping @MainActor () -> Void = {}
    ) {
        let previous = admission
        let admitted = Task { @MainActor [self] () -> FileLimits? in
            await previous?.value
            guard isPresent(id) else { return nil }
            let limits = await limits()
            guard isPresent(id) else { return nil }
            guard occupiedPlaces < limits.maxFiles else {
                refuse(id, limits: limits)
                return nil
            }
            update(id) { $0.isAdmitted = true }
            return limits
        }
        admission = Task { _ = await admitted.value }
        tasks[id] = Task { @MainActor [self] in
            if let limits = await admitted.value { await work(limits) } else { skipped() }
            tasks[id] = nil
            let waiting = idleWaiters
            idleWaiters = [:]
            for waiter in waiting.values { waiter.resume() }
        }
    }

    /// The files of earlier drafts and the admitted ones that are ready or on their way.
    private var occupiedPlaces: Int {
        let known = Set(entries.compactMap(\.attachment?.path))
        let earlier = sink.attachments.filter { !known.contains($0.path) }.count
        return earlier + entries.filter { $0.isAdmitted && ($0.state == .preparing || $0.state == .ready) }.count
    }

    private func isPresent(_ id: UUID) -> Bool { entries.contains { $0.id == id } }

    private func update(_ id: UUID, _ change: (inout Entry) -> Void) {
        guard let index = entries.firstIndex(where: { $0.id == id }) else { return }
        change(&entries[index])
    }

    private func drop(_ id: UUID) { entries.removeAll { $0.id == id } }

    private func limits() async -> FileLimits { await sink.attachmentLimits() ?? .assumed }

    private func refuse(_ id: UUID, limits: FileLimits) {
        guard let entry = entries.first(where: { $0.id == id }) else { return }
        refusedNames.append(entry.name)
        refusedMaximum = limits.maxFiles
        drop(id)
    }

    private func prepare(_ id: UUID, url: URL, limits: FileLimits) async {
        let reader = readData
        let outcome = await Task.detached { Self.read(url, limit: limits.maxFileBytes, readData: reader) }.value
        guard isPresent(id) else { return }
        switch outcome {
        case .tooLarge(let size):
            update(id) {
                $0.byteCount = size
                $0.state = .tooLarge
            }
        case .unreadable: update(id) { $0.state = .unreadable }
        case .file(let data, let name, let contentType, let isImage):
            update(id) {
                $0.name = name
                $0.byteCount = data.count
            }
            await store(id, data: data, name: name, contentType: contentType, isImage: isImage, limits: limits)
        }
    }

    private func prepare(_ id: UUID, image: Data, limits: FileLimits) async {
        let (bytes, pixels) = (maximumImageBytes, maximumImagePixels)
        let outcome = await Task.detached { Self.png(from: image, maximumBytes: bytes, maximumPixels: pixels) }.value
        guard isPresent(id), let name = entries.first(where: { $0.id == id })?.name else { return }
        switch outcome {
        case .unreadable: return update(id) { $0.state = .unreadable }
        case .tooLarge(let size):
            return update(id) {
                $0.byteCount = size
                $0.state = .tooLarge
            }
        case .png(let png):
            guard png.count <= limits.maxFileBytes else {
                return update(id) {
                    $0.byteCount = png.count
                    $0.state = .tooLarge
                }
            }
            update(id) { $0.byteCount = png.count }
            await store(id, data: png, name: name, contentType: "image/png", isImage: true, limits: limits)
        }
    }

    private func store(_ id: UUID, data: Data, name: String, contentType: String, isImage: Bool, limits: FileLimits)
        async
    {
        let result = await sink.attach(data, fileName: name, contentType: contentType, isImage: isImage) {
            [weak self] attachment in
            guard let self else { return }
            guard isPresent(id) else {
                // Removed while it was being stored: it does not stay in the draft.
                Task { await self.sink.removeAttachment(attachment) }
                return
            }
            update(id) {
                $0.attachment = attachment
                $0.state = .ready
            }
        }
        switch result {
        case .stored: break
        case .tooMany: refuse(id, limits: limits)
        case .tooLarge: update(id) { $0.state = .tooLarge }
        // The model has said why in its own notice (the task could not be saved), so the chip goes.
        case .notSaved: drop(id)
        }
    }

    private enum ReadOutcome: Sendable {
        case file(Data, name: String, contentType: String, isImage: Bool)
        case tooLarge(Int)
        case unreadable
    }

    /// Checks the file on disk before reading it: a folder, an alias that does not resolve or a file that cannot be
    /// read is unreadable; a file over `limit` is never read.
    private nonisolated static func read(_ url: URL, limit: Int, readData: @Sendable (URL) throws -> Data)
        -> ReadOutcome
    {
        let keys: Set<URLResourceKey> = [.isDirectoryKey, .isAliasFileKey, .fileSizeKey]
        var target = url
        guard var values = try? target.resourceValues(forKeys: keys) else { return .unreadable }
        if values.isAliasFile == true {
            guard let resolved = try? URL(resolvingAliasFileAt: target, options: [.withoutUI]),
                let resolvedValues = try? resolved.resourceValues(forKeys: keys)
            else { return .unreadable }
            target = resolved
            values = resolvedValues
        }
        guard values.isDirectory == false, let size = values.fileSize else { return .unreadable }
        guard size <= limit else { return .tooLarge(size) }
        guard let data = try? readData(target) else { return .unreadable }
        // A file that grew since it was measured is still held to the limit.
        guard data.count <= limit else { return .tooLarge(data.count) }
        let type = UTType(filenameExtension: target.pathExtension)
        return .file(
            data, name: url.lastPathComponent, contentType: type?.preferredMIMEType ?? "application/octet-stream",
            isImage: type?.conforms(to: .image) ?? false)
    }

    private enum ImageOutcome: Sendable {
        case png(Data)
        case tooLarge(Int)
        case unreadable
    }

    /// The image as PNG; a PNG stays as it is. The byte size and the pixel size are judged first, from the header, so
    /// an image that is far too big is never decoded.
    private nonisolated static func png(from data: Data, maximumBytes: Int, maximumPixels: Int) -> ImageOutcome {
        guard data.count <= maximumBytes else { return .tooLarge(data.count) }
        guard let source = CGImageSourceCreateWithData(data as CFData, nil),
            let properties = CGImageSourceCopyPropertiesAtIndex(source, 0, nil) as? [CFString: Any],
            let width = properties[kCGImagePropertyPixelWidth] as? Int,
            let height = properties[kCGImagePropertyPixelHeight] as? Int
        else { return .unreadable }
        guard width * height <= maximumPixels else { return .tooLarge(data.count) }
        if data.starts(with: [0x89, 0x50, 0x4E, 0x47]) { return .png(data) }
        guard let png = NSBitmapImageRep(data: data)?.representation(using: .png, properties: [:]) else {
            return .unreadable
        }
        return .png(png)
    }
}

extension TaskPanelModel: PanelFileSink {}
