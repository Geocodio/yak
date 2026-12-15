import Foundation

#if canImport(FoundationNetworking)
    import FoundationNetworking
#endif

private struct DesktopSessionBody: Encodable, Sendable {
    let path: String
}

/// The answer to a desktop-session mint. `code` is a secret that signs the Mac app's main window in once: it is never
/// stored (the type is not `Encodable`) and every textual form of the value hides it.
public struct DesktopSessionCode: Decodable, Sendable, Equatable, CustomStringConvertible,
    CustomDebugStringConvertible, CustomReflectable
{
    public let redeemUrl: URL
    public let code: String
    public let expiresAt: Date

    public init(redeemUrl: URL, code: String, expiresAt: Date) {
        self.redeemUrl = redeemUrl
        self.code = code
        self.expiresAt = expiresAt
    }

    private enum CodingKeys: String, CodingKey { case redeemUrl, code, expiresAt }

    /// `expiresAt` is an ISO 8601 timestamp, with or without fractional seconds.
    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        redeemUrl = try container.decode(URL.self, forKey: .redeemUrl)
        code = try container.decode(String.self, forKey: .code)
        let text = try container.decode(String.self, forKey: .expiresAt)
        guard
            let date = (try? Date(text, strategy: .iso8601))
                ?? (try? Date(text, strategy: Date.ISO8601FormatStyle(includingFractionalSeconds: true)))
        else {
            throw DecodingError.dataCorruptedError(
                forKey: .expiresAt, in: container, debugDescription: "Not an ISO 8601 date.")
        }
        expiresAt = date
    }

    public var description: String { "DesktopSessionCode(code: <redacted>)" }
    public var debugDescription: String { description }
    public var customMirror: Mirror { Mirror(self, children: ["code": "<redacted>"]) }
}

extension Endpoint where Response == DesktopSessionCode {
    /// `path` is the web page the code is bound to, such as `/threads/abc12345`.
    public static func desktopSession(path: String) -> Endpoint<DesktopSessionCode> {
        Endpoint(method: .post, path: "desktop-session", body: DesktopSessionBody(path: path), timeout: .seconds(10))
    }
}
