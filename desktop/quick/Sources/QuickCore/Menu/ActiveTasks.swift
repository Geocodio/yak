import Foundation
import YakKit

/// What the menu knows about one installation: its list as last seen, the tasks waiting in its outbox and how it is
/// doing.
public struct InstallationTasks: Sendable {
    public let id: UUID
    public let name: String
    public let host: String?
    public let health: InstallationHealth
    public let list: ThreadList?
    /// When the server answered with `list`; nil for a list that came from the disk or is not known.
    public let listAsOf: Date?
    public let outbox: [OutboxItem]
    /// Seconds until the next request, for the line under an offline or silent installation.
    public let retryInSeconds: Int?
    /// The waiting tasks whose files the upload ledger says may have been sent whole.
    public let sentBodies: Set<UUID>
    /// A count pushed by the server after `list` was read; it wins over the count inside `list`.
    public let needsYouCount: Int?

    public init(
        id: UUID, name: String, host: String?, health: InstallationHealth, list: ThreadList?, listAsOf: Date?,
        outbox: [OutboxItem], retryInSeconds: Int?, sentBodies: Set<UUID> = [], needsYouCount: Int? = nil
    ) {
        self.needsYouCount = needsYouCount
        self.sentBodies = sentBodies
        self.id = id
        self.name = name
        self.host = host
        self.health = health
        self.list = list
        self.listAsOf = listAsOf
        self.outbox = outbox
        self.retryInSeconds = retryInSeconds
    }
}

/// What the dot or symbol of a row shows.
public enum ActiveTaskMarker: Equatable, Sendable {
    /// Asked the person something, or has a plan for them.
    case needsYou
    case failed
    case working
    /// Finished and not seen yet.
    case unseen
    /// Saved here, waits for the connection.
    case waitingOffline
    /// Saved here and refused.
    case refused
    /// Last seen before the connection broke.
    case lastSeen
}

/// What a click on a row does.
public enum ActiveTaskOpening: Equatable, Sendable {
    /// A page of the installation, relative to its address.
    case page(path: String)
    /// Puts the waiting task back into the window.
    case edit(item: UUID)
    /// Puts the refused task back into the window.
    case fix(item: UUID)
    /// Opens the sign-in of the installation.
    case signIn
}

public struct ActiveTaskRow: Equatable, Identifiable, Sendable {
    public let id: String
    public let installation: UUID
    /// The letter of the installation; nil while only one installation is shown.
    public let installationLetter: String?
    public let title: String
    public let subtitle: String
    /// "4 min", "3 h"; nil where no time belongs.
    public let age: String?
    public let marker: ActiveTaskMarker
    public let opening: ActiveTaskOpening?
    /// The word on the button at the end of the row: "Edit" or "Fix".
    public let actionTitle: String?
    /// The thread a hover "Merge" merges; nil where the row has no such button.
    public let mergeThreadID: String?

    /// What the end of the row shows, given the rows whose merge is running.
    public func mergeState(merging: Set<String>) -> RowMergeState {
        guard mergeThreadID != nil else { return .none }
        return merging.contains(id) ? .merging : .available
    }
}

/// The merge button of a row: not there, shown on hover in place of the age, or running.
public enum RowMergeState: Equatable, Sendable {
    case none, available, merging
}

public struct ActiveTaskGroup: Equatable, Sendable {
    public static let limit = 5
    /// The number in the heading.
    public let count: Int
    /// At most five.
    public let rows: [ActiveTaskRow]
    /// More than the rows shown: "Show all in Yak" follows.
    public let hasMore: Bool
    /// The installations with tasks that are not shown, most recent first; each gets its own "Show all".
    public let sources: [ActiveTaskSource]

    init(count: Int, rows: [ActiveTaskRow], hasMore: Bool, sources: [ActiveTaskSource] = []) {
        self.count = count
        self.rows = rows
        self.hasMore = hasMore
        self.sources = sources
    }
}

public struct ActiveTaskSource: Equatable, Sendable {
    public let installation: UUID
    /// The letter of the installation; nil while only one installation is shown.
    public let letter: String?
}

public enum InstallationProblemKind: Equatable, Sendable {
    case signedOut, offline, notAnswering, appTooOld, serverTooOld
}

/// A line of its own for an installation that shows no tasks, or an offline Mac.
public struct InstallationProblem: Equatable, Sendable {
    public let installation: UUID
    public let kind: InstallationProblemKind
    public let letter: String
    public let title: String
    public let detail: String
    /// "Sign in" or "Try now"; nil when nothing helps from here.
    public let actionTitle: String?
}

/// The icon in the menu bar: failed, then faded, then the number of tasks that need the person, then quiet.
public enum MenuBarIcon: Equatable, Sendable {
    case quiet
    case count(Int)
    case failed, faded

    /// The text beside the icon.
    public var badge: String? {
        switch self {
        case .quiet, .faded: nil
        case .failed: "!"
        case .count(let number): number > 99 ? "99+" : String(number)
        }
    }
}

/// The projection of every installation's tasks into the sections of the menu.
public struct ActiveTasks: Equatable, Sendable {
    public let waiting: ActiveTaskGroup
    public let needsYou: ActiveTaskGroup
    public let working: ActiveTaskGroup
    public let finished: ActiveTaskGroup
    /// The groups of an installation whose rows carry a viewer state; empty for an older server.
    public let reviewForYou: ActiveTaskGroup
    public let readyToMerge: ActiveTaskGroup
    public let yourTurn: ActiveTaskGroup
    /// The working tasks are the last ones seen, because Yak cannot be asked now.
    public let isWorkingStale: Bool
    public let problems: [InstallationProblem]
    public let icon: MenuBarIcon

    public var isQuiet: Bool {
        waiting.count + needsYou.count + reviewForYou.count + readyToMerge.count + working.count + finished.count
            + yourTurn.count == 0 && problems.isEmpty
    }

    private struct Dated {
        let date: Date?
        let row: ActiveTaskRow
    }

    public static func make(sources: [InstallationTasks], now: Date) -> ActiveTasks {
        let usesLetters = sources.count > 1
        var waiting: [Dated] = []
        var needsYou: [Dated] = []
        var working: [Dated] = []
        var finished: [Dated] = []
        var reviewForYou: [Dated] = []
        var readyToMerge: [Dated] = []
        var yourTurn: [Dated] = []
        var needsYouCount = 0
        var attentionCount = 0
        var isStale = false
        for source in sources {
            let isStaleSource = source.health == .offline || source.health == .notAnswering
            isStale = isStale || isStaleSource
            let letter = usesLetters ? InstanceInitial.make(name: source.name, host: source.host) : nil
            func make(
                _ id: String, _ title: String, _ subtitle: String, date: Date?, marker: ActiveTaskMarker,
                opening: ActiveTaskOpening?, actionTitle: String? = nil, showsAge: Bool = true,
                mergeThreadID: String? = nil
            ) -> Dated {
                Dated(
                    date: date,
                    row: ActiveTaskRow(
                        id: "\(source.id.uuidString)|\(id)", installation: source.id, installationLetter: letter,
                        title: title, subtitle: subtitle, age: showsAge ? date.map { age(of: $0, now: now) } : nil,
                        marker: marker, opening: opening, actionTitle: actionTitle, mergeThreadID: mergeThreadID))
            }
            waiting += waitingRows(
                of: source, make: { make($0, $1, $2, date: nil, marker: $3, opening: $4, actionTitle: $5) })
            // A signed-out installation shows only the tasks that wait on this Mac; Yak holds nothing to list.
            if source.health != .signedOut, source.list == nil, let pushed = source.needsYouCount {
                needsYouCount += pushed
                attentionCount += pushed
            }
            guard source.health != .signedOut, let list = source.list else { continue }
            let isViewerList = (list.needsYou.compactMap(\.threadRow) + list.starred + list.threads).contains {
                $0.viewerState != nil
            }
            if isViewerList {
                let rows = list.needsYou.compactMap(\.threadRow) + list.starred + list.threads
                let needsYouRows = rows.filter { $0.viewerState == .needsYou }
                attentionCount +=
                    list.attentionCount ?? needsYouRows.count + rows.filter { $0.viewerState == .reviewForYou }.count
                needsYouCount += needsYouRows.count
            } else {
                let count = source.needsYouCount ?? list.needsYouCount
                needsYouCount += count
                attentionCount += count
            }
            for item in list.needsYou {
                switch item {
                case .thread where isViewerList: break
                case .thread(let row):
                    let label = row.needsYouLabel ?? String(localized: "Needs you")
                    let date = RelativeAge.parse(row.lastActivityAt)
                    if row.needsYouReason == .unseen {
                        finished.append(
                            make(
                                row.id, row.title, label, date: date, marker: .unseen,
                                opening: .page(path: "/threads/\(row.id)")))
                    } else {
                        needsYou.append(
                            make(
                                row.id, row.title, label, date: date,
                                marker: row.needsYouReason == .blocked ? .failed : .needsYou,
                                opening: .page(path: "/threads/\(row.id)")))
                    }
                case .task(let task):
                    let label = task.needsYouLabel ?? String(localized: "Needs you")
                    let date = RelativeAge.parse(task.lastActivityAt)
                    let isUnseen = task.needsYouReason == .unseen
                    let row = make(
                        "task-\(task.taskId.value)", task.title, label, date: date,
                        marker: isUnseen ? .unseen : .needsYou, opening: .page(path: "/tasks/\(task.taskId.value)"))
                    if isUnseen { finished.append(row) } else { needsYou.append(row) }
                case .unknown: break
                }
            }
            var seen = Set(
                isViewerList
                    ? []
                    : list.needsYou.compactMap { item -> String? in
                        if case .thread(let row) = item { row.id } else { nil }
                    })
            let candidates =
                isViewerList
                ? list.needsYou.compactMap(\.threadRow) + list.starred + list.threads : list.starred + list.threads
            for row in candidates where !seen.contains(row.id) {
                seen.insert(row.id)
                if isViewerList {
                    let date = RelativeAge.parse(row.lastActivityAt)
                    let opening = ActiveTaskOpening.page(path: "/threads/\(row.id)")
                    let line = row.stateLine ?? row.needsYouLabel ?? ""
                    switch row.viewerState {
                    case .needsYou:
                        needsYou.append(
                            make(
                                row.id, row.title, line, date: date,
                                marker: row.needsYouReason == .blocked ? .failed : .needsYou, opening: opening))
                    case .reviewForYou:
                        reviewForYou.append(
                            make(row.id, row.title, line, date: date, marker: .needsYou, opening: opening))
                    case .readyToMerge:
                        readyToMerge.append(
                            make(
                                row.id, row.title, line, date: date, marker: .unseen, opening: opening,
                                mergeThreadID: row.id))
                    case .working:
                        let subtitle: String
                        if isStaleSource, let asOf = source.listAsOf {
                            subtitle = String(localized: "Seen \(seenAgo(asOf, now: now))")
                        } else {
                            subtitle = row.stateLine ?? row.step ?? String(localized: "Working")
                        }
                        working.append(
                            make(
                                row.id, row.title, subtitle, date: date, marker: isStaleSource ? .lastSeen : .working,
                                opening: opening, showsAge: !isStaleSource))
                    case .yourTurn where row.needsYouReason == .unseen:
                        yourTurn.append(make(row.id, row.title, line, date: date, marker: .unseen, opening: opening))
                    default: break
                    }
                    continue
                }
                guard let step = runningStep(of: row) else { continue }
                let subtitle: String
                if isStaleSource, let asOf = source.listAsOf {
                    subtitle = String(localized: "Seen \(seenAgo(asOf, now: now))")
                } else {
                    subtitle = step.isEmpty ? String(localized: "Working") : step
                }
                working.append(
                    make(
                        row.id, row.title, subtitle, date: RelativeAge.parse(row.lastActivityAt),
                        marker: isStaleSource ? .lastSeen : .working, opening: .page(path: "/threads/\(row.id)"),
                        showsAge: !isStaleSource))
            }
        }
        let problems = problems(of: sources)
        let icon: MenuBarIcon
        if waiting.contains(where: { $0.row.marker == .refused }) {
            icon = .failed
        } else if !sources.isEmpty, sources.allSatisfy({ isUnreachable($0.health) }) {
            icon = .faded
        } else if attentionCount > 0 {
            icon = .count(attentionCount)
        } else {
            icon = .quiet
        }
        return ActiveTasks(
            waiting: group(waiting), needsYou: withCount(group(needsYou), needsYouCount), working: group(working),
            finished: group(finished), reviewForYou: group(reviewForYou), readyToMerge: group(readyToMerge),
            yourTurn: group(yourTurn),
            isWorkingStale: isStale, problems: problems, icon: icon)
    }

    // MARK: Rows

    private static func isUnreachable(_ health: InstallationHealth) -> Bool {
        switch health {
        case .offline, .notAnswering: true
        case .starting, .ready, .signedOut, .appTooOld, .serverTooOld: false
        }
    }

    private static func group(_ rows: [Dated]) -> ActiveTaskGroup {
        let sorted = rows.enumerated().sorted { first, second in
            switch (first.element.date, second.element.date) {
            case (let one?, let other?) where one != other: one > other
            case (nil, _?): false
            case (_?, nil): true
            default: first.offset < second.offset
            }
        }.map(\.element.row)
        return ActiveTaskGroup(
            count: sorted.count, rows: Array(sorted.prefix(ActiveTaskGroup.limit)),
            hasMore: sorted.count > ActiveTaskGroup.limit,
            sources: sources(of: Array(sorted.dropFirst(ActiveTaskGroup.limit))))
    }

    private static func sources(of rows: [ActiveTaskRow]) -> [ActiveTaskSource] {
        var sources: [ActiveTaskSource] = []
        for row in rows where !sources.contains(where: { $0.installation == row.installation }) {
            sources.append(ActiveTaskSource(installation: row.installation, letter: row.installationLetter))
        }
        return sources
    }

    /// The heading shows the servers' number; "Show all" follows when it is more than the rows we hold.
    private static func withCount(_ group: ActiveTaskGroup, _ count: Int) -> ActiveTaskGroup {
        guard count > 0 || !group.rows.isEmpty else { return group }
        // More than the rows we hold (the server's number): every installation of the rows offers its list.
        let sources = group.sources.isEmpty && count > group.rows.count ? sources(of: group.rows) : group.sources
        return ActiveTaskGroup(
            count: count, rows: group.rows, hasMore: group.hasMore || count > group.rows.count, sources: sources)
    }

    private static func waitingRows(
        of source: InstallationTasks,
        make: (String, String, String, ActiveTaskMarker, ActiveTaskOpening?, String?) -> Dated
    ) -> [Dated] {
        let isDown = source.health == .offline || source.health == .notAnswering
        var rows: [Dated] = []
        for item in source.outbox {
            guard case .newThread = item.target else { continue }
            let title = firstLine(of: item.text)
            switch item.state {
            case .refused(let refusal):
                // Fixing a task needs the sign-in of its installation first.
                let isSignedOut = source.health == .signedOut
                rows.append(
                    make(
                        item.id.uuidString, title, refusal.reason ?? refusal.message, .refused,
                        isSignedOut ? .signIn : .fix(item: item.id),
                        isSignedOut ? String(localized: "Sign in") : String(localized: "Fix")))
            case .waiting, .queued:
                if source.health == .signedOut {
                    rows.append(
                        make(
                            item.id.uuidString, title, String(localized: "Sign in to \(source.name) to start it"),
                            .waitingOffline, .signIn, String(localized: "Sign in")))
                    continue
                }
                if item.state == .queued, !isDown { continue }
                if item.mayHaveStarted(bodyMayHaveBeenSent: source.sentBodies.contains(item.id)) {
                    rows.append(
                        make(
                            item.id.uuidString, title, String(localized: "This task may have started already"),
                            .waitingOffline, nil, nil))
                } else {
                    rows.append(
                        make(
                            item.id.uuidString, title,
                            isDown
                                ? String(localized: "Starts when you are back online")
                                : String(localized: "Not sent yet"),
                            .waitingOffline, .edit(item: item.id), String(localized: "Edit")))
                }
            case .sending, .slow: continue
            }
        }
        return rows
    }

    /// The step of the row when it, or a sub-thread of it, is running; nil when nothing runs. An empty step means
    /// running without one.
    private static func runningStep(of row: ThreadRow) -> String? {
        if row.status == .running { return row.step ?? runningChildStep(of: row) ?? "" }
        return runningChildStep(of: row)
    }

    private static func runningChildStep(of row: ThreadRow) -> String? {
        for child in row.children {
            if child.status == .running || child.stackState == "working" {
                return child.step ?? runningChildStep(of: child) ?? ""
            }
            if let step = runningChildStep(of: child) { return step }
        }
        return nil
    }

    // MARK: Problems

    /// True when the menu lists tasks of this installation that wait on this Mac.
    private static func hasWaitingRows(_ source: InstallationTasks) -> Bool {
        source.outbox.contains { item in
            guard case .newThread = item.target else { return false }
            switch item.state {
            case .sending, .slow: return false
            case .waiting, .queued, .refused: return true
            }
        }
    }

    private static func problems(of sources: [InstallationTasks]) -> [InstallationProblem] {
        var problems: [InstallationProblem] = []
        var hasOfflineLine = false
        for source in sources {
            let letter = InstanceInitial.make(name: source.name, host: source.host)
            let name = source.name
            func problem(_ kind: InstallationProblemKind, _ title: String, _ detail: String, _ action: String?)
                -> InstallationProblem
            {
                InstallationProblem(
                    installation: source.id, kind: kind, letter: letter, title: title, detail: detail,
                    actionTitle: action)
            }
            let retry =
                source.retryInSeconds.map { String(localized: "Trying again in \($0) seconds") }
                ?? String(localized: "Trying again soon")
            switch source.health {
            case .signedOut:
                problems.append(
                    problem(
                        .signedOut, String(localized: "\(name) is signed out"),
                        hasWaitingRows(source)
                            ? String(localized: "Sign in again to start these tasks.")
                            : String(localized: "Its tasks are not shown"),
                        String(localized: "Sign in")))
            case .offline:
                // The Mac is offline for every installation at once: one line.
                guard !hasOfflineLine else { continue }
                hasOfflineLine = true
                problems.append(
                    problem(.offline, String(localized: "You are offline"), retry, String(localized: "Try now")))
            case .notAnswering:
                problems.append(
                    problem(
                        .notAnswering, String(localized: "\(name) does not answer"), retry, String(localized: "Try now")
                    ))
            case .appTooOld:
                problems.append(
                    problem(
                        .appTooOld, String(localized: "\(name) needs a newer version"),
                        String(localized: "Install the newest version of this app"), nil))
            case .serverTooOld:
                problems.append(
                    problem(
                        .serverTooOld, String(localized: "\(name) needs an update"),
                        String(localized: "Its tasks are not shown"), nil))
            case .starting, .ready: break
            }
        }
        return problems
    }

    // MARK: Words

    private static func firstLine(of text: String) -> String {
        text.split(whereSeparator: \.isNewline).first(where: { !$0.allSatisfy(\.isWhitespace) })
            .map { $0.trimmingCharacters(in: .whitespaces) } ?? ""
    }

    static func age(of date: Date, now: Date) -> String {
        switch RelativeAge.value(from: date, now: now) {
        case .now: String(localized: "now")
        case .minutes(let minutes): String(localized: "\(minutes) min")
        case .hours(let hours): String(localized: "\(hours) h")
        case .days(let days): String(localized: "\(days) d")
        case .date(let date): date.formatted(.dateTime.month(.abbreviated).day())
        }
    }

    private static func seenAgo(_ date: Date, now: Date) -> String {
        let style = RelativeDateTimeFormatter()
        style.unitsStyle = .full
        style.locale = Locale.current
        return style.localizedString(for: date, relativeTo: now)
    }
}

extension NeedsYouItem {
    fileprivate var threadRow: ThreadRow? {
        if case .thread(let row) = self { row } else { nil }
    }
}
