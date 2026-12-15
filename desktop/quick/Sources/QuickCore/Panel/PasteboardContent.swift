import AppKit

/// What a paste or a drop brings that is not text: files, files that are promised by another app, or an image.
public enum PasteboardContent: Equatable {
    case files([URL])
    /// Files that the other app writes when asked (Mail, Photos, Safari).
    case promises([NSFilePromiseReceiver])
    case image(Data)

    public static func == (left: PasteboardContent, right: PasteboardContent) -> Bool {
        switch (left, right) {
        case (.files(let a), .files(let b)): a == b
        case (.promises(let a), .promises(let b)): a.count == b.count && zip(a, b).allSatisfy { $0 === $1 }
        case (.image(let a), .image(let b)): a == b
        default: false
        }
    }

    private static let promiseTypes = Set(
        NSFilePromiseReceiver.readableDraggedTypes.map { NSPasteboard.PasteboardType(rawValue: $0) })

    /// Whether a drag brings files or an image, judged by the types it offers and nothing else: nothing is read, so it
    /// is cheap enough to ask on every update of a drag.
    public static func holdsFilesOrImage(_ pasteboard: NSPasteboard) -> Bool {
        let types = Set(pasteboard.types ?? [])
        if types.contains(.fileURL) || !types.isDisjoint(with: promiseTypes) { return true }
        return !types.contains(.string) && (types.contains(.png) || types.contains(.tiff))
    }

    /// The files on the pasteboard, else promised files, else an image when there is no text with it; nil leaves the
    /// pasteboard to the text. A screenshot is an image only; a copied file is a file whatever name text comes with it.
    /// Promised files come from drops only: a paste of them falls back to the image or the text.
    /// An image is read as bytes only; its size is judged before anything decodes it.
    public static func read(_ pasteboard: NSPasteboard, allowingPromises: Bool = true) -> PasteboardContent? {
        let urls = pasteboard.readObjects(forClasses: [NSURL.self], options: [.urlReadingFileURLsOnly: true]) as? [URL]
        if let urls, !urls.isEmpty { return .files(urls) }
        let promises =
            allowingPromises
            ? pasteboard.readObjects(forClasses: [NSFilePromiseReceiver.self]) as? [NSFilePromiseReceiver] : nil
        if allowingPromises, let promises, !promises.isEmpty { return .promises(promises) }
        guard pasteboard.string(forType: .string) == nil else { return nil }
        for type in [NSPasteboard.PasteboardType.png, .tiff] {
            if let data = pasteboard.data(forType: type) { return .image(data) }
        }
        return nil
    }
}
