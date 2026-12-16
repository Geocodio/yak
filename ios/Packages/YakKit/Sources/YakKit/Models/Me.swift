/// The list under `threadFilters`. A list keeps its string elements and drops the others; a value that is not a list
/// reads as absent (`names` is nil), as from an older server, and never fails `me`.
public struct ThreadFilterNames: Decodable, Sendable, Equatable {
    public let names: [String]?

    public init(names: [String]?) { self.names = names }

    public init(from decoder: any Decoder) throws {
        guard let entries = try? [LossyString](from: decoder) else {
            names = nil
            return
        }
        names = entries.compactMap(\.value)
    }

    private struct LossyString: Decodable {
        let value: String?
        init(from decoder: any Decoder) throws { value = try? String(from: decoder) }
    }
}

/// The signed-in answer: who this phone is and what the instance offers it.
public struct Me: Decodable, Sendable, Equatable {
    public struct UserInfo: Decodable, Sendable, Equatable {
        public let id: LenientID
        public let name: String
        public let email: String
        public let initials: String
        public let isAdmin: Bool
    }

    public struct DeviceInfo: Decodable, Sendable, Equatable {
        public let id: LenientID
        public let name: String
        /// Kept as text so a kind added by a newer server still decodes.
        public let kind: String
        /// Sent by `me` only, not by the pairing responses.
        public let pairedAt: String?
    }

    public struct InstanceDescription: Decodable, Sendable, Equatable {
        public let name: String
        public let url: String
        public let version: String?
    }

    public struct Realtime: Decodable, Sendable, Equatable {
        public let host: String
        public let key: String
        public let port: Int
        public let scheme: String
    }

    public struct Terminal: Decodable, Sendable, Equatable {
        public let wsUrl: String
    }

    public struct AttachmentLimits: Decodable, Sendable, Equatable {
        public let maxFiles: Int
        public let maxFileBytes: Int
    }

    public struct PushState: Decodable, Sendable, Equatable {
        public let apns: Bool
        public let bundleId: String?
        public let environment: String?
    }

    /// The web views this instance offers; absent on an older server.
    public struct WebSupport: Decodable, Sendable, Equatable {
        /// The version of the embedded thread page; 1 is the first.
        public let embed: Int
        /// The names of the embedded pages beyond the thread, such as `deployments`; empty on an older server.
        public let pages: [String]

        public init(embed: Int, pages: [String] = []) {
            self.embed = embed
            self.pages = pages
        }

        /// A `web` object without a whole-number `embed` offers nothing, and must not fail the whole `me` decode.
        public init(from decoder: any Decoder) throws {
            let container = try decoder.container(keyedBy: CodingKeys.self)
            embed = (try? container.decodeIfPresent(Int.self, forKey: .embed)) ?? 0
            let names = (try? container.decodeIfPresent([LossyName].self, forKey: .pages)) ?? []
            pages = names.compactMap(\.value)
        }

        private struct LossyName: Decodable {
            let value: String?
            init(from decoder: any Decoder) throws { value = try? String(from: decoder) }
        }

        private enum CodingKeys: String, CodingKey { case embed, pages }
    }

    /// Where branch previews are served.
    public struct Previews: Decodable, Sendable, Equatable {
        public let hostSuffix: String?
    }

    public let user: UserInfo
    public let device: DeviceInfo
    public let instance: InstanceDescription
    public let needsYouCount: Int
    public let realtime: Realtime?
    /// This Mac's own private channel, `private-desktop.{deviceId}`; nil for a phone, on an older server, or
    /// when realtime is not configured.
    public let desktopChannel: String?
    public let terminal: Terminal
    public let attachments: AttachmentLimits
    public let push: PushState
    public let features: [String: Bool]
    public let web: WebSupport?
    /// The `filter` words `GET threads` accepts; the key is absent on an older server.
    public let threadFilters: ThreadFilterNames?
    /// Absent on a server without preview hosts.
    public let previews: Previews?

    /// The host suffix of branch previews; nil when the instance serves none, or on an older server.
    public var previewHostSuffix: String? { previews?.hostSuffix }

    /// Nil on an older server, which has no Review or Closed tab and takes `yak` as a filter.
    public var threadFilterWords: [String]? { threadFilters?.names }

    /// True when the instance serves the embedded thread page.
    public var supportsEmbeddedThread: Bool { (web?.embed ?? 0) >= 1 }

    /// The embedded pages this instance offers and the app knows, in the order the drawer shows them. A name the app does
    /// not know is left out, and an instance without the embedded page offers none.
    public var offeredPageAreas: [WebPageArea] {
        guard supportsEmbeddedThread, let pages = web?.pages else { return [] }
        return WebPageArea.allCases.filter { pages.contains($0.rawValue) }
    }
}
