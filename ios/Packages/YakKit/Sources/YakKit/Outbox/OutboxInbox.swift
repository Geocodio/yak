import Foundation

/// How another process, the share extension, hands an item to the app's outbox.
public enum OutboxInbox {
    static func folder(_ instance: UUID) -> String { "\(InstanceFolders.outbox(instance))/incoming" }
    static func itemPath(instance: UUID, id: UUID) -> String { "\(folder(instance))/\(id.uuidString).json" }
    static func itemsPath(_ instance: UUID) -> String { "\(InstanceFolders.outbox(instance))/items.json" }
    static func unreadableItemsPath(_ instance: UUID) -> String {
        "\(InstanceFolders.outbox(instance))/items.unreadable.json"
    }
    static func attachmentFolder(instance: UUID, item: UUID) -> String {
        "\(InstanceFolders.outbox(instance))/files/\(item.uuidString)"
    }

    /// How many items an instance has stored: its saved list plus the files waiting in the inbox. Nil when either
    /// cannot be read, so a caller that must not lose tasks can ask anyway.
    public static func storedItemCount(instance: UUID, files: any FileStore) -> Int? {
        do {
            var count = 0
            if let data = try files.read(itemsPath(instance)) {
                count += try JSONDecoder().decode([OutboxItem].self, from: data).count
            }
            return count + (try files.list(folder(instance))).filter { $0.hasSuffix(".json") }.count
        } catch {
            return nil
        }
    }

    /// The items an instance has stored on disk, read without an outbox: its saved list plus the items waiting in the
    /// inbox. Nil when either cannot be read.
    public static func storedItems(instance: UUID, files: any FileStore) -> [OutboxItem]? {
        do {
            var items: [OutboxItem] = []
            if let data = try files.read(itemsPath(instance)) {
                items += try JSONDecoder().decode([OutboxItem].self, from: data)
            }
            let decoder = JSONDecoder()
            for name in try files.list(folder(instance)) where name.hasSuffix(".json") {
                guard let data = try files.read("\(folder(instance))/\(name)") else { continue }
                items.append(try decoder.decode(OutboxItem.self, from: data))
            }
            return items
        } catch {
            return nil
        }
    }

    /// The folder name (the item id) inside `files/` that holds an attachment path, or nil for any other path.
    public static func attachmentFolderName(of path: String) -> String? {
        let parts = path.split(separator: "/").map(String.init)
        guard let index = parts.lastIndex(of: "files"), index + 2 < parts.count else { return nil }
        return parts[index + 1]
    }

    /// Writes one item where the app's outbox picks it up. The caller writes each attachment's bytes to
    /// the `path` of its `OutboxAttachment`, which comes from `attachmentPath`, before calling this,
    /// with `.untilFirstUnlock` protection so the app can read them while the device is locked.
    public static func add(
        _ draft: OutboxDraft, instance: UUID, files: any FileStore, id: UUID, now: Date
    ) throws(FileStoreError) {
        let item = item(for: draft, id: id, now: now)
        let data: Data
        do { data = try JSONEncoder().encode(item) } catch { throw .unreadable }
        try files.write(data, to: itemPath(instance: instance, id: id), protection: .untilFirstUnlock)
    }

    /// The exact item `add` writes for `draft`. The share sender passes it to `UploadLedger.prepare`, so the record
    /// and the inbox item have the same id, text and attachments.
    public static func item(for draft: OutboxDraft, id: UUID, now: Date) -> OutboxItem {
        OutboxItem(
            id: id, target: draft.target, text: draft.text, model: draft.model, delivery: draft.delivery,
            attachments: draft.attachments, createdAt: now, intent: draft.intent, effort: draft.effort)
    }

    /// Where an attachment's bytes live. The file name loses any path part, so it cannot leave the folder.
    public static func attachmentPath(instance: UUID, item: UUID, fileName: String) -> String {
        let safe = fileName.replacingOccurrences(of: "/", with: "_").replacingOccurrences(of: "\\", with: "_")
        let name = safe.isEmpty || safe == ".." || safe == "." ? "file" : safe
        return "\(attachmentFolder(instance: instance, item: item))/\(name)"
    }
}
