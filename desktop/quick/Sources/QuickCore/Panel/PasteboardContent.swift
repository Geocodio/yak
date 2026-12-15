import AppKit

/// What a paste or a drop brings that is not text: files, or an image.
public enum PasteboardContent: Equatable {
    case files([URL])
    case image(Data)

    /// The files on the pasteboard, else an image when there is no text with it; nil leaves the pasteboard to the
    /// text. A screenshot is an image only; a copied file is a file whatever name text comes with it.
    public static func read(_ pasteboard: NSPasteboard) -> PasteboardContent? {
        let urls = pasteboard.readObjects(forClasses: [NSURL.self], options: [.urlReadingFileURLsOnly: true]) as? [URL]
        if let urls, !urls.isEmpty { return .files(urls) }
        guard pasteboard.string(forType: .string) == nil else { return nil }
        for type in [NSPasteboard.PasteboardType.png, .tiff] {
            if let data = pasteboard.data(forType: type) { return .image(data) }
        }
        return nil
    }
}
