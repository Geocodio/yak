/// The one rule for a path that names a page of an installation: one slash first (two would read as another host), no
/// backslash, no control character, and a bounded length in bytes.
public enum PlainPath {
    public static let defaultMaximumLength = 2_048

    public static func isAcceptable(_ path: String, maximumLength: Int = defaultMaximumLength) -> Bool {
        path.hasPrefix("/") && !path.hasPrefix("//") && path.utf8.count <= maximumLength
            && !path.unicodeScalars.contains { $0 == "\\" || $0.properties.generalCategory == .control }
    }
}
