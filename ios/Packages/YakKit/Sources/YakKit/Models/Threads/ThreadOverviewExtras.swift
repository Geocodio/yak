import Foundation

/// The kind of a shared file. Open: a kind this app does not know reads as a plain file.
public struct SharedFileKind: OpenValue {
    public let rawValue: String
    public init(rawValue: String) { self.rawValue = rawValue }
    public static let report = SharedFileKind(rawValue: "report")
    public static let image = SharedFileKind(rawValue: "image")
    public static let csv = SharedFileKind(rawValue: "csv")
    public static let pdf = SharedFileKind(rawValue: "pdf")
    public static let text = SharedFileKind(rawValue: "text")
    public static let file = SharedFileKind(rawValue: "file")
}

/// A file Claude made for the person on a thread (`sharedFiles` of the thread answer). The versions and the anchor the
/// conversation uses are not read here.
public struct SharedFile: Codable, Equatable, Sendable, Identifiable {
    public let id: String
    public let name: String
    public let kind: SharedFileKind
    public let sizeBytes: Int
    /// The file's page on the instance, as the server sends it.
    public let url: String
    public let sharedWithTeam: Bool
    public let createdAt: String?

    public init(
        id: String, name: String, kind: SharedFileKind = .file, sizeBytes: Int = 0, url: String,
        sharedWithTeam: Bool = false, createdAt: String? = nil
    ) {
        self.id = id
        self.name = name
        self.kind = kind
        self.sizeBytes = sizeBytes
        self.url = url
        self.sharedWithTeam = sharedWithTeam
        self.createdAt = createdAt
    }

    private enum CodingKeys: String, CodingKey { case id, name, kind, sizeBytes, url, sharedWithTeam, createdAt }

    /// A file with no id, name or page cannot be shown or opened and fails to decode; every other field has a default.
    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        id = try container.decode(String.self, forKey: .id)
        name = try container.decode(String.self, forKey: .name)
        url = try container.decode(String.self, forKey: .url)
        kind = (try? container.decodeIfPresent(SharedFileKind.self, forKey: .kind)) ?? .file
        sizeBytes = (try? container.decodeIfPresent(Int.self, forKey: .sizeBytes)) ?? 0
        sharedWithTeam = (try? container.decodeIfPresent(Bool.self, forKey: .sharedWithTeam)) ?? false
        createdAt = (try? container.decodeIfPresent(String.self, forKey: .createdAt)) ?? nil
    }
}

/// What the runs of a thread took (`runDetails` of the thread answer).
public struct ThreadRunDetails: Codable, Equatable, Sendable {
    public let runCount: Int
    public let stepCount: Int
    /// "2 of 3", worded by the server.
    public let attempts: String?
    public let durationSeconds: Int
    /// Nil when the server sent no number: the Cost row is then left out, never shown as zero.
    public let costUsd: Double?
    public let apiSpendUsd: Double?
    public let sessionId: String?
    public let startedAt: String?
    public let completedAt: String?
    public let errorLog: String?
    public let errorLogTruncated: Bool

    public init(
        runCount: Int = 0, stepCount: Int = 0, attempts: String? = nil, durationSeconds: Int = 0, costUsd: Double? = 0,
        apiSpendUsd: Double? = 0, sessionId: String? = nil, startedAt: String? = nil, completedAt: String? = nil,
        errorLog: String? = nil, errorLogTruncated: Bool = false
    ) {
        self.runCount = runCount
        self.stepCount = stepCount
        self.attempts = attempts
        self.durationSeconds = durationSeconds
        self.costUsd = costUsd
        self.apiSpendUsd = apiSpendUsd
        self.sessionId = sessionId
        self.startedAt = startedAt
        self.completedAt = completedAt
        self.errorLog = errorLog
        self.errorLogTruncated = errorLogTruncated
    }

    private enum CodingKeys: String, CodingKey {
        case runCount, stepCount, attempts, durationSeconds, costUsd, apiSpendUsd, sessionId, startedAt, completedAt
        case errorLog, errorLogTruncated
    }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        func number<Value: Decodable>(_ key: CodingKeys, _ fallback: Value) -> Value {
            ((try? container.decodeIfPresent(Value.self, forKey: key)) ?? nil) ?? fallback
        }
        func text(_ key: CodingKeys) -> String? { ((try? container.decodeIfPresent(String.self, forKey: key)) ?? nil) }
        runCount = number(.runCount, 0)
        stepCount = number(.stepCount, 0)
        attempts = text(.attempts)
        durationSeconds = number(.durationSeconds, 0)
        costUsd = ((try? container.decodeIfPresent(Double.self, forKey: .costUsd)) ?? nil)
        apiSpendUsd = ((try? container.decodeIfPresent(Double.self, forKey: .apiSpendUsd)) ?? nil)
        sessionId = text(.sessionId)
        startedAt = text(.startedAt)
        completedAt = text(.completedAt)
        errorLog = text(.errorLog)
        errorLogTruncated = number(.errorLogTruncated, false)
    }
}

extension ThreadRunDetails {
    /// The error log can hold secrets, so it is never written down: what the offline cache keeps has none.
    public func encode(to encoder: any Encoder) throws {
        var container = encoder.container(keyedBy: CodingKeys.self)
        try container.encode(runCount, forKey: .runCount)
        try container.encode(stepCount, forKey: .stepCount)
        try container.encodeIfPresent(attempts, forKey: .attempts)
        try container.encode(durationSeconds, forKey: .durationSeconds)
        try container.encodeIfPresent(costUsd, forKey: .costUsd)
        try container.encodeIfPresent(apiSpendUsd, forKey: .apiSpendUsd)
        try container.encodeIfPresent(sessionId, forKey: .sessionId)
        try container.encodeIfPresent(startedAt, forKey: .startedAt)
        try container.encodeIfPresent(completedAt, forKey: .completedAt)
        try container.encode(errorLogTruncated, forKey: .errorLogTruncated)
    }
}

/// What a sub-thread's parent asked it to do (`brief` of the thread answer; null on a thread that is not a sub-thread).
public struct ThreadBrief: Codable, Equatable, Sendable {
    public let text: String
    public let kind: StackChildKind
    public let model: String?
    public let effort: String?
    public let startedAt: String?
    public let branch: String?

    public init(
        text: String, kind: StackChildKind = .general, model: String? = nil, effort: String? = nil,
        startedAt: String? = nil, branch: String? = nil
    ) {
        self.text = text
        self.kind = kind
        self.model = model
        self.effort = effort
        self.startedAt = startedAt
        self.branch = branch
    }

    private enum CodingKeys: String, CodingKey { case text, kind, model, effort, startedAt, branch }

    public init(from decoder: any Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        text = try container.decode(String.self, forKey: .text)
        kind = (try? container.decodeIfPresent(StackChildKind.self, forKey: .kind)) ?? .general
        model = (try? container.decodeIfPresent(String.self, forKey: .model)) ?? nil
        effort = (try? container.decodeIfPresent(String.self, forKey: .effort)) ?? nil
        startedAt = (try? container.decodeIfPresent(String.self, forKey: .startedAt)) ?? nil
        branch = (try? container.decodeIfPresent(String.self, forKey: .branch)) ?? nil
    }
}
