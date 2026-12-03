import Foundation

/// Number and time wording the web uses in its Overview, so a value reads the same on the phone.
public enum OverviewFormat {
    /// `512 B`, `18 KB`, `1.5 MB`, `12 MB`: kilobytes round to a whole number, megabytes keep one decimal below ten.
    public static func bytes(_ count: Int) -> String {
        let bytes = max(0, count)
        if bytes < 1024 { return "\(bytes) B" }
        if bytes < 1024 * 1024 { return "\(Int((Double(bytes) / 1024).rounded())) KB" }
        let megabytes = Double(bytes) / (1024 * 1024)
        return megabytes < 10 ? String(format: "%.1f MB", megabytes) : "\(Int(megabytes.rounded())) MB"
    }

    /// `42s`, `14m` or `1h 5m`: whole seconds under a minute, then minutes rounded, then hours and minutes.
    public static func duration(seconds: Int) -> String {
        let total = max(0, seconds)
        if total < 60 { return "\(total)s" }
        let minutes = Int((Double(total) / 60).rounded())
        return minutes < 60 ? "\(minutes)m" : "\(minutes / 60)h \(minutes % 60)m"
    }

    /// `$1.84`: dollars with two decimals, never grouped, as the web writes them. A missing or negative amount is `$0.00`.
    public static func dollars(_ amount: Double) -> String {
        String(format: "$%.2f", amount.isFinite ? max(0, amount) : 0)
    }

    /// `just now`, `12s`, `5m`, `3h`, `2d`: the age of something, the web's `formatAgo` without the word "ago".
    public static func age(of date: Date, now: Date) -> String {
        let seconds = max(0, Int(now.timeIntervalSince(date)))
        if seconds < 5 { return "now" }
        if seconds < 60 { return "\(seconds)s" }
        if seconds < 3600 { return "\(seconds / 60)m" }
        if seconds < 86_400 { return "\(seconds / 3600)h" }
        return "\(seconds / 86_400)d"
    }

    static func date(_ text: String?) -> Date? {
        guard let text else { return nil }
        let withFraction = ISO8601DateFormatter()
        withFraction.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        let plain = ISO8601DateFormatter()
        plain.formatOptions = [.withInternetDateTime]
        return withFraction.date(from: text) ?? plain.date(from: text)
    }
}

extension EmbedOverviewSection {
    /// The Overview group the conversation's `openPane` asks to show.
    public var group: OverviewGroupKind {
        switch self {
        case .run: .runDetails
        case .subthreads: .subThreads
        case .files: .files
        }
    }
}

// MARK: Files

/// What an icon of a file row looks like; the app picks the symbol.
public enum SharedFileIcon: Equatable, Sendable { case image, document, table, pdf, plain }

public struct SharedFileRow: Equatable, Sendable, Identifiable {
    public let id: String
    public let name: String
    public let icon: SharedFileIcon
    public let isImage: Bool
    /// `18 KB · 5m`, or the size alone when the age is unknown.
    public let detail: String
    /// The age alone, `5m`, for a spoken label.
    public let age: String?
    public let size: String
    /// The file's page when it is a shared file page of the instance (https, or loopback http where the app allows it,
    /// no user or password, the instance's own origin); nil for any other address. A row without it is shown but cannot
    /// be opened or copied.
    public let url: URL?
    public let sharedWithTeam: Bool
}

public enum SharedFileRows {
    /// Newest first, as the web's list: the server sends oldest first. `navigation` is the instance's rule; with nil
    /// (no instance known) no row can be opened.
    public static func make(_ files: [SharedFile], now: Date, navigation: EmbedNavigationPolicy?) -> [SharedFileRow] {
        files.reversed().map { file in
            let size = OverviewFormat.bytes(file.sizeBytes)
            let age = OverviewFormat.date(file.createdAt).map { OverviewFormat.age(of: $0, now: now) }
            return SharedFileRow(
                id: file.id, name: file.name, icon: icon(file.kind), isImage: file.kind == .image,
                detail: age.map { "\(size) \u{00B7} \($0)" } ?? size, age: age, size: size,
                url: openableURL(file.url, navigation),
                sharedWithTeam: file.sharedWithTeam)
        }
    }

    private static func openableURL(_ text: String, _ navigation: EmbedNavigationPolicy?) -> URL? {
        guard let navigation, text.utf8.count <= WebLinkRule.maximumLength, let url = URL(string: text),
            navigation.isSharedFilePage(url)
        else { return nil }
        return url
    }

    private static func icon(_ kind: SharedFileKind) -> SharedFileIcon {
        switch kind {
        case .image: .image
        case .report, .text: .document
        case .csv: .table
        case .pdf: .pdf
        default: .plain
        }
    }
}

// MARK: Run details

public struct RunDetailRow: Equatable, Sendable, Identifiable {
    public enum Kind: String, Sendable { case turns, attempts, started, completed, duration, cost, session }
    public enum Value: Equatable, Sendable {
        case turns(runs: Int, steps: Int)
        case text(String)
        case date(Date)
        case stillRunning
        /// `api` is the spend billed to the API, set only when there is any.
        case cost(total: String, api: String?)
        case session(short: String, full: String)
    }

    public let kind: Kind
    public let value: Value
    public var id: Kind { kind }
}

public enum RunDetailsPresentation: Equatable, Sendable {
    /// Nothing has run yet.
    case empty
    case rows([RunDetailRow], errorLog: ErrorLog?)

    public struct ErrorLog: Equatable, Sendable, Identifiable {
        public var id: String { text }
        public let text: String
        public let isTruncated: Bool
    }

    /// `isRunning` is whether a turn of the thread works now: only then is a missing completion time "still running".
    public static func make(_ details: ThreadRunDetails, isRunning: Bool) -> RunDetailsPresentation {
        guard details.runCount > 0 else { return .empty }
        var rows = [RunDetailRow(kind: .turns, value: .turns(runs: details.runCount, steps: max(0, details.stepCount)))]
        if let attempts = nonEmpty(details.attempts) {
            rows.append(RunDetailRow(kind: .attempts, value: .text(attempts)))
        }
        if let started = OverviewFormat.date(details.startedAt) {
            rows.append(RunDetailRow(kind: .started, value: .date(started)))
        }
        if let completed = OverviewFormat.date(details.completedAt) {
            rows.append(RunDetailRow(kind: .completed, value: .date(completed)))
        } else if isRunning {
            rows.append(RunDetailRow(kind: .completed, value: .stillRunning))
        }
        rows.append(
            RunDetailRow(kind: .duration, value: .text(OverviewFormat.duration(seconds: details.durationSeconds))))
        rows.append(
            RunDetailRow(
                kind: .cost,
                value: .cost(
                    total: OverviewFormat.dollars(details.costUsd),
                    api: details.apiSpendUsd > 0 ? OverviewFormat.dollars(details.apiSpendUsd) : nil)))
        if let session = nonEmpty(details.sessionId) {
            rows.append(RunDetailRow(kind: .session, value: .session(short: shortSession(session), full: session)))
        }
        let log = nonEmpty(details.errorLog).map { ErrorLog(text: $0, isTruncated: details.errorLogTruncated) }
        return .rows(rows, errorLog: log)
    }

    /// `4f1c…9e0a`: the first and last four characters of a long session id.
    public static func shortSession(_ id: String) -> String {
        id.count > 12 ? "\(id.prefix(4))\u{2026}\(id.suffix(4))" : id
    }

    private static func nonEmpty(_ text: String?) -> String? {
        guard let text, !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else { return nil }
        return text
    }
}

// MARK: Brief

public struct BriefPresentation: Equatable, Sendable {
    /// More than this many characters or lines collapse behind "Show more".
    public static let collapsedCharacterLimit = 240
    public static let collapsedLineLimit = 4

    public let parentTitle: String?
    public let kind: StackChildKind
    public let model: String?
    public let text: String
    public let branch: String?
    public let startedAt: Date?
    public let isCollapsible: Bool

    /// Nil when the brief has no text.
    public static func make(_ brief: ThreadBrief?, parent: StackParent?) -> BriefPresentation? {
        guard let brief else { return nil }
        let text = brief.text.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty else { return nil }
        let lines = text.split(separator: "\n", omittingEmptySubsequences: false).count
        let branch = brief.branch.flatMap { $0.isEmpty ? nil : $0 }
        let model = brief.model.flatMap { $0.isEmpty ? nil : $0.prefix(1).uppercased() + $0.dropFirst() }
        let parentTitle = parent.map { $0.title.isEmpty ? $0.name : $0.title }
        return BriefPresentation(
            parentTitle: parentTitle, kind: brief.kind, model: model, text: text, branch: branch,
            startedAt: OverviewFormat.date(brief.startedAt),
            isCollapsible: text.count > collapsedCharacterLimit || lines > collapsedLineLimit)
    }
}
