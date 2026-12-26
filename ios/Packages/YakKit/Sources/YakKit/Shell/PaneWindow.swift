import Foundation

/// A window that shows one pane of one thread, and stays on it. The system keeps the value to bring the window back
/// after a restart, and brings an open window with the same value to the front instead of opening a second one.
public struct PaneWindow: Codable, Hashable, Sendable {
    /// The paired Yak.
    public let yak: UUID
    public let threadID: String
    /// The web app's own name for the pane, such as `preview` or `overview`.
    public let pane: String

    /// Nil for a thread or a pane that cannot exist.
    public init?(yak: UUID, threadID: String, pane: String) {
        guard ThreadIdentifier.isValid(threadID), Self.isPane(pane) else { return nil }
        self.yak = yak
        self.threadID = threadID
        self.pane = pane
    }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        let window = Self(
            yak: try container.decode(UUID.self, forKey: .yak),
            threadID: try container.decode(String.self, forKey: .threadID),
            pane: try container.decode(String.self, forKey: .pane))
        guard let window else {
            throw DecodingError.dataCorrupted(.init(codingPath: decoder.codingPath, debugDescription: "Not a pane"))
        }
        self = window
    }

    public var threadPath: String { "/threads/\(threadID)" }

    /// The page of the window. The web app opens the pane that the fragment names.
    public var path: String { "\(threadPath)#panel=\(pane)" }

    /// The name of the page's window. It outlasts a redirect and a new load, which an address does not.
    public var windowName: String { "yak-pane:\(pane)" }

    /// The pane's name ends up in a script and an address, so it holds small letters only.
    private static func isPane(_ name: String) -> Bool {
        (1...20).contains(name.utf8.count) && name.utf8.allSatisfy { (0x61...0x7A).contains($0) }
    }
}
