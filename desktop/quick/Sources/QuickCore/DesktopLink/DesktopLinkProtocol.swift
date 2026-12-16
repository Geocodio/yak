import Foundation

public enum DesktopLinkLimits {
    /// The longest request line, without its newline. A longer one ends the connection.
    public static let maxLineBytes = 64 * 1024
    /// The longest `id` a request may carry.
    public static let maxIdentifierLength = 128
    /// The longest path a session code is asked for.
    public static let maxPathLength = 2048
    /// How long a code request waits for a session that is still starting. The main window waits 20 seconds for an
    /// answer, and a request after this wait may take 10 more, so it still has time.
    public static let mintStartWait = Duration.seconds(8)
}

/// What a request asks, after the line was read.
public enum DesktopLinkRequest: Equatable, Sendable {
    case installations
    case sessionCode(installation: UUID, path: String)
    case openConnect
    case quit
}

public enum DesktopLinkErrorCode: String, Equatable, Sendable {
    case unknownRequest, badRequest, lineTooLong
    case unknownInstallation, signedOut, unreachable, tooOld, refused
}

public enum DesktopLinkParse: Equatable, Sendable {
    case request(id: String, DesktopLinkRequest)
    /// `id` is nil when the line carried no usable id.
    case failure(id: String?, DesktopLinkErrorCode)
}

extension DesktopLinkRequest {
    /// Reads one request line. Every line is untrusted: anything that is not the exact shape is a failure.
    public static func parse(_ line: Data) -> DesktopLinkParse {
        guard let object = (try? JSONSerialization.jsonObject(with: line)) as? [String: Any],
            let id = object["id"] as? String, !id.isEmpty, id.count <= DesktopLinkLimits.maxIdentifierLength
        else { return .failure(id: nil, .badRequest) }
        switch object["type"] as? String {
        case "installations": return .request(id: id, .installations)
        case "openConnect": return .request(id: id, .openConnect)
        case "quit": return .request(id: id, .quit)
        case "sessionCode":
            guard let text = object["installation"] as? String, let installation = UUID(uuidString: text),
                let path = object["path"] as? String
            else { return .failure(id: id, .badRequest) }
            return .request(id: id, .sessionCode(installation: installation, path: path))
        case nil: return .failure(id: id, .badRequest)
        default: return .failure(id: id, .unknownRequest)
        }
    }
}

/// One installation as the main window sees it.
public struct DesktopLinkInstallation: Equatable, Sendable, Encodable {
    public enum State: String, Equatable, Sendable, CaseIterable, Encodable {
        case ready, signedOut, unreachable, tooOld
    }

    public let id: UUID
    public let name: String
    public let url: String
    public let letter: String
    public let state: State
    public let previewHostSuffix: String?

    public init(id: UUID, name: String, url: String, letter: String, state: State, previewHostSuffix: String?) {
        self.id = id
        self.name = name
        self.url = url
        self.letter = letter
        self.state = state
        self.previewHostSuffix = previewHostSuffix
    }

    private enum CodingKeys: String, CodingKey { case id, name, url, letter, state, previewHostSuffix }

    /// `previewHostSuffix` is written as null, never left out.
    public func encode(to encoder: any Encoder) throws {
        var container = encoder.container(keyedBy: CodingKeys.self)
        try container.encode(id, forKey: .id)
        try container.encode(name, forKey: .name)
        try container.encode(url, forKey: .url)
        try container.encode(letter, forKey: .letter)
        try container.encode(state, forKey: .state)
        try container.encode(previewHostSuffix, forKey: .previewHostSuffix)
    }
}

/// What Yak Quick writes: one JSON object and a newline.
public enum DesktopLinkAnswer: Sendable {
    case installations(id: String, [DesktopLinkInstallation], defaultInstallation: UUID?, isStoreReadable: Bool = true)
    case sessionCode(id: String, redeemUrl: String, code: String)
    case ok(id: String)
    case error(id: String?, DesktopLinkErrorCode)
    case installationsChanged

    private struct InstallationsBody: Encodable {
        let id: String
        let installations: [DesktopLinkInstallation]
        let defaultInstallation: UUID?
        /// False when the stored list could not be read: the list is then empty without anything being unpaired.
        let isStoreReadable: Bool

        func encode(to encoder: any Encoder) throws {
            var container = encoder.container(keyedBy: Keys.self)
            try container.encode(id, forKey: .id)
            try container.encode(installations, forKey: .installations)
            try container.encode(defaultInstallation, forKey: .defaultInstallation)
            try container.encode(isStoreReadable, forKey: .isStoreReadable)
        }

        private enum Keys: String, CodingKey { case id, installations, defaultInstallation, isStoreReadable }
    }
    private struct CodeBody: Encodable {
        let id: String
        let redeemUrl: String
        let code: String
    }
    private struct OkBody: Encodable {
        let id: String
        let ok = true
    }
    private struct ErrorBody: Encodable {
        let id: String?
        let error: String
    }
    private struct NoticeBody: Encodable { let type = "installationsChanged" }

    /// The line to write, newline included. An encoding failure cannot happen for these shapes; it falls back to a bare
    /// error line so a connection never gets silence.
    public var line: Data {
        let encoder = JSONEncoder()
        // The same value always gives the same bytes: a snapshot of the list is compared byte for byte.
        encoder.outputFormatting = [.sortedKeys]
        let body: Data?
        switch self {
        case .installations(let id, let rows, let defaultInstallation, let isStoreReadable):
            body = try? encoder.encode(
                InstallationsBody(
                    id: id, installations: rows, defaultInstallation: defaultInstallation,
                    isStoreReadable: isStoreReadable))
        case .sessionCode(let id, let redeemUrl, let code):
            body = try? encoder.encode(CodeBody(id: id, redeemUrl: redeemUrl, code: code))
        case .ok(let id): body = try? encoder.encode(OkBody(id: id))
        case .error(let id, let code): body = try? encoder.encode(ErrorBody(id: id, error: code.rawValue))
        case .installationsChanged: body = try? encoder.encode(NoticeBody())
        }
        return (body ?? Data(#"{"error":"refused"}"#.utf8)) + Data("\n".utf8)
    }
}

/// Cuts a byte stream into request lines and enforces the line limit. Once a line is too long the reader is closed:
/// the connection ends after the error answer and nothing more is read.
public struct DesktopLinkLineReader: Sendable {
    public enum Output: Equatable, Sendable {
        case line(Data)
        case tooLong
    }

    private var buffer = Data()
    public private(set) var isClosed = false

    public init() {}

    public mutating func append(_ chunk: Data) -> [Output] {
        guard !isClosed else { return [] }
        buffer.append(chunk)
        var outputs: [Output] = []
        var start = buffer.startIndex
        while let newline = buffer[start...].firstIndex(of: UInt8(ascii: "\n")) {
            let line = buffer[start..<newline]
            guard line.count <= DesktopLinkLimits.maxLineBytes else { return close(with: &outputs) }
            if !line.isEmpty { outputs.append(.line(Data(line))) }
            start = buffer.index(after: newline)
        }
        // The consumed lines are dropped once per call, so a chunk of many lines is cut in one pass.
        buffer = Data(buffer[start...])
        if buffer.count > DesktopLinkLimits.maxLineBytes { return close(with: &outputs) }
        return outputs
    }

    private mutating func close(with outputs: inout [Output]) -> [Output] {
        isClosed = true
        buffer = Data()
        outputs.append(.tooLong)
        return outputs
    }
}

/// The address that opens a page in the main window.
public enum DesktopLinkURL {
    /// `yak-desktop://open?installation=<uuid>&path=<percent-encoded path>`.
    public static func open(installation: UUID, path: String) -> URL? {
        let allowed = CharacterSet(charactersIn: "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~")
        guard let encoded = path.addingPercentEncoding(withAllowedCharacters: allowed) else { return nil }
        return URL(string: "yak-desktop://open?installation=\(installation.uuidString)&path=\(encoded)")
    }
}
