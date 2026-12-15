import AppKit
import Foundation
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

/// The files of the window: it reads each file off the main thread, checks its size on disk before reading it, and hands
/// the bytes to the draft. The draft is the one place the files live; this only keeps what is not in it yet (a file that
/// is being prepared) or never will be (a file that is too large or cannot be read), so each can be shown and removed.
@MainActor @Observable
public final class PanelFiles {
    private struct Entry: Identifiable {
        let id = UUID()
        var name: String
        var byteCount: Int?
        var state: PanelFile.State
        var attachment: OutboxAttachment?
    }

    private var entries: [Entry] = []
    private var refusedNames: [String] = []
    private var refusedMaximum = 0

    @ObservationIgnored private let sink: any PanelFileSink
    @ObservationIgnored private let readData: @Sendable (URL) throws -> Data
    @ObservationIgnored private var chain: Task<Void, Never>?

    public init(
        sink: any PanelFileSink, readData: @escaping @Sendable (URL) throws -> Data = { try Data(contentsOf: $0) }
    ) {
        self.sink = sink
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

    /// What to tell about files that were left out because the task holds the most already.
    public var notice: PanelNotice? {
        refusedNames.isEmpty ? nil : .tooManyFiles(names: refusedNames, maximum: refusedMaximum)
    }

    // MARK: Adding

    /// Adds files by their addresses. They show at once as preparing; the reading happens one file after the other.
    public func add(_ urls: [URL]) {
        refusedNames = []
        let ids = urls.map { url -> UUID in
            let entry = Entry(name: url.lastPathComponent, state: .preparing)
            entries.append(entry)
            return entry.id
        }
        let work = zip(ids, urls).map { ($0, $1) }
        enqueue { [self] in
            for (id, url) in work { await prepare(id, url: url) }
        }
    }

    /// Adds an image from the pasteboard or a drop; it becomes a PNG called screenshot.png, screenshot-2.png, and so on.
    public func add(image data: Data) {
        refusedNames = []
        let taken = Set(items.map(\.name))
        var name = "screenshot.png"
        var counter = 2
        while taken.contains(name) {
            name = "screenshot-\(counter).png"
            counter += 1
        }
        let entry = Entry(name: name, state: .preparing)
        entries.append(entry)
        enqueue { [self] in await prepare(entry.id, image: data) }
    }

    /// Returns when every file that was being prepared is done, ready or not.
    public func waitUntilPrepared() async {
        while isPreparing, let chain { await chain.value }
    }

    public func remove(_ file: PanelFile) async {
        refusedNames = []
        entries.removeAll { $0.id.uuidString == file.id || $0.attachment?.path == file.id }
        if let attachment = file.attachment { await sink.removeAttachment(attachment) }
    }

    /// The window was emptied by a start: what was left over goes.
    public func reset() {
        entries = []
        refusedNames = []
    }

    private func enqueue(_ work: @escaping @MainActor () async -> Void) {
        let previous = chain
        chain = Task { @MainActor in
            await previous?.value
            await work()
        }
    }

    // MARK: Preparing

    private func isPresent(_ id: UUID) -> Bool { entries.contains { $0.id == id } }

    private func update(_ id: UUID, _ change: (inout Entry) -> Void) {
        guard let index = entries.firstIndex(where: { $0.id == id }) else { return }
        change(&entries[index])
    }

    private func drop(_ id: UUID) { entries.removeAll { $0.id == id } }

    private func limits() async -> FileLimits { await sink.attachmentLimits() ?? .assumed }

    private func hasRoom(_ limits: FileLimits) -> Bool {
        sink.attachments.count < limits.maxFiles
    }

    private func refuse(_ id: UUID, limits: FileLimits) {
        guard let entry = entries.first(where: { $0.id == id }) else { return }
        refusedNames.append(entry.name)
        refusedMaximum = limits.maxFiles
        drop(id)
    }

    private func prepare(_ id: UUID, url: URL) async {
        guard isPresent(id) else { return }
        let limits = await limits()
        guard isPresent(id) else { return }
        guard hasRoom(limits) else { return refuse(id, limits: limits) }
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

    private func prepare(_ id: UUID, image: Data) async {
        guard isPresent(id) else { return }
        let limits = await limits()
        guard isPresent(id) else { return }
        guard hasRoom(limits) else { return refuse(id, limits: limits) }
        let png = await Task.detached { Self.png(from: image) }.value
        guard isPresent(id), let name = entries.first(where: { $0.id == id })?.name else { return }
        guard let png else { return update(id) { $0.state = .unreadable } }
        guard png.count <= limits.maxFileBytes else {
            return update(id) {
                $0.byteCount = png.count
                $0.state = .tooLarge
            }
        }
        update(id) { $0.byteCount = png.count }
        await store(id, data: png, name: name, contentType: "image/png", isImage: true, limits: limits)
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
        // The window says that the task could not be saved.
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

    /// The image as PNG; a PNG stays as it is.
    private nonisolated static func png(from data: Data) -> Data? {
        if data.starts(with: [0x89, 0x50, 0x4E, 0x47]) { return data }
        return NSBitmapImageRep(data: data)?.representation(using: .png, properties: [:])
    }
}

extension TaskPanelModel: PanelFileSink {}
