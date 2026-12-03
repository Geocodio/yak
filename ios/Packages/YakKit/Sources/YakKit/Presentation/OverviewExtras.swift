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

    private static let withFraction = Date.ISO8601FormatStyle(includingFractionalSeconds: true)
    private static let plain = Date.ISO8601FormatStyle()

    static func date(_ text: String?) -> Date? {
        guard let text else { return nil }
        return (try? Date(text, strategy: withFraction)) ?? (try? Date(text, strategy: plain))
    }

    /// What VoiceOver says for a duration: `13 minutes`, `1 hour, 5 minutes`, never `13m`. It speaks the same rounded
    /// value `duration(seconds:)` shows.
    public static func spokenDuration(seconds: Int, locale: Locale = .current) -> String {
        let total = max(0, seconds)
        let shownSeconds = total < 60 ? total : Int((Double(total) / 60).rounded()) * 60
        let allowed: Set<Duration.UnitsFormatStyle.Unit> = total < 60 ? [.seconds] : [.hours, .minutes]
        return Duration.seconds(shownSeconds).formatted(.units(allowed: allowed, width: .wide).locale(locale))
    }

    /// What VoiceOver says for an amount: `1.84 US dollars`, never `$1.84`.
    public static func spokenDollars(_ amount: Double, locale: Locale = .current) -> String {
        let value = Decimal(string: String(format: "%.2f", amount.isFinite ? max(0, amount) : 0)) ?? 0
        return value.formatted(.currency(code: "USD").presentation(.fullName).locale(locale))
    }

    /// What VoiceOver says for an age, without the word "ago" (the app adds it in the reader's language): `5 minutes`,
    /// `2 hours`. Nil for under five seconds, which reads "just now".
    public static func spokenAge(of date: Date, now: Date, locale: Locale = .current) -> String? {
        let seconds = max(0, Int(now.timeIntervalSince(date)))
        if seconds < 5 { return nil }
        let (whole, unit): (Int, Duration.UnitsFormatStyle.Unit) =
            seconds < 60
            ? (seconds, .seconds)
            : seconds < 3600
                ? (seconds / 60, .minutes) : seconds < 86_400 ? (seconds / 3600, .hours) : (seconds / 86_400, .days)
        let scale = [.seconds: 1, .minutes: 60, .hours: 3600, .days: 86_400][unit] ?? 1
        return Duration.seconds(whole * scale).formatted(.units(allowed: [unit], width: .wide).locale(locale))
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
    /// The age alone, `5m`.
    public let age: String?
    /// The age as VoiceOver says it without "ago": `5 minutes`; nil under five seconds.
    public let spokenAge: String?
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
            let created = OverviewFormat.date(file.createdAt)
            let age = created.map { OverviewFormat.age(of: $0, now: now) }
            return SharedFileRow(
                id: file.id, name: file.name, icon: icon(file.kind), isImage: file.kind == .image,
                detail: age.map { "\(size) \u{00B7} \($0)" } ?? size, age: age,
                spokenAge: created.flatMap { OverviewFormat.spokenAge(of: $0, now: now) }, size: size,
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
        /// Whole seconds; the view writes `13m` and VoiceOver says `13 minutes`.
        case duration(seconds: Int)
        case date(Date)
        case stillRunning
        /// `api` is the spend billed to the API, set only when there is any.
        /// Dollars; `api` is set only when some spend went to the API.
        case cost(total: Double, api: Double?)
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
        rows.append(RunDetailRow(kind: .duration, value: .duration(seconds: max(0, details.durationSeconds))))
        // A cost that did not decode leaves the row out; zero is shown only when the server sent zero.
        if let cost = details.costUsd {
            let api = details.apiSpendUsd.flatMap { $0 > 0 && $0.isFinite ? $0 : nil }
            rows.append(RunDetailRow(kind: .cost, value: .cost(total: cost.isFinite ? max(0, cost) : 0, api: api)))
        }
        if let session = nonEmpty(details.sessionId) {
            rows.append(RunDetailRow(kind: .session, value: .session(short: shortSession(session), full: session)))
        }
        let log = nonEmpty(details.errorLog).map { text -> ErrorLog in
            let shown = cap(text)
            return ErrorLog(text: shown, isTruncated: details.errorLogTruncated || shown.utf8.count < text.utf8.count)
        }
        return .rows(rows, errorLog: log)
    }

    /// The most of an error log the app renders, in UTF-8 bytes: what the server sends at most.
    public static let errorLogLimitBytes = 16_384

    private static func cap(_ text: String) -> String {
        guard text.utf8.count > errorLogLimitBytes else { return text }
        var shown = ""
        var bytes = 0
        for character in text {
            bytes += String(character).utf8.count
            if bytes > errorLogLimitBytes { break }
            shown.append(character)
        }
        return shown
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
    public let parentTitle: String?
    public let kind: StackChildKind
    /// The model as the server names it in the thread answer (`Opus 5.5`), else the raw value as the web shows it.
    public let model: String?
    public let text: String
    /// The text with every run of blank lines folded to one line break, so a line limit never ends on an empty line.
    public let collapsedText: String
    public let branch: String?
    public let startedAt: Date?

    /// Nil when the brief has no text.
    public static func make(_ brief: ThreadBrief?, parent: StackParent?, modelLabels: [String: String]? = nil)
        -> BriefPresentation?
    {
        guard let brief else { return nil }
        let text = brief.text.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty else { return nil }
        let branch = brief.branch.flatMap { $0.isEmpty ? nil : $0 }
        let model = brief.model.flatMap { $0.isEmpty ? nil : (modelLabels?[$0] ?? $0) }
        let parentTitle = parent.map { $0.title.isEmpty ? $0.name : $0.title }
        return BriefPresentation(
            parentTitle: parentTitle, kind: brief.kind, model: model, text: text,
            collapsedText: text.replacing(/\s*\n\s*\n\s*/, with: "\n"), branch: branch,
            startedAt: OverviewFormat.date(brief.startedAt))
    }
}
