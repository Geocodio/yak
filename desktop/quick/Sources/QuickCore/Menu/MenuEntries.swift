import Foundation

/// One line of the menu, top to bottom, before the fixed actions (New task, Open Yak, Settings, Quit).
public enum MenuEntry: Equatable, Identifiable, Sendable {
    case quiet
    case header(id: String, title: String, count: Int)
    case row(ActiveTaskRow)
    /// "Show all in Yak", after a group with more tasks than rows.
    /// `letter` tells the installations apart when tasks of several are shown.
    case showAll(id: String, installation: UUID, letter: String?)
    case problem(InstallationProblem)
    case separator(id: String)

    public var id: String {
        switch self {
        case .quiet: "quiet"
        case .header(let id, _, _): id
        case .row(let row): row.id
        case .showAll(let id, _, _): id
        case .problem(let problem): "problem|\(problem.installation.uuidString)|\(problem.title)"
        case .separator(let id): id
        }
    }
}

extension ActiveTasks {
    /// The sections in the order of the boards, a separator between two sections.
    public func entries() -> [MenuEntry] {
        if isQuiet { return [.quiet] }
        var entries: [MenuEntry] = []
        func section(_ key: String, _ title: String, _ group: ActiveTaskGroup) {
            guard group.count > 0 || !group.rows.isEmpty else { return }
            if !entries.isEmpty { entries.append(.separator(id: "separator-\(key)")) }
            entries.append(.header(id: "header-\(key)", title: title, count: group.count))
            entries += group.rows.map(MenuEntry.row)
            if group.hasMore {
                for source in group.sources {
                    entries.append(
                        .showAll(
                            id: "all-\(key)-\(source.installation.uuidString)", installation: source.installation,
                            letter: source.letter))
                }
            }
        }
        section("waiting", String(localized: "Waiting to start"), waiting)
        section("needs-you", String(localized: "Needs you"), needsYou)
        section("review-for-you", String(localized: "Review for you"), reviewForYou)
        section("ready-to-merge", String(localized: "Ready to merge"), readyToMerge)
        section(
            "working", isWorkingStale ? String(localized: "Working when last seen") : String(localized: "Working"),
            working)
        section("your-turn", String(localized: "Your turn"), yourTurn)
        section("finished", String(localized: "Finished, not seen yet"), finished)
        for problem in problems {
            if !entries.isEmpty { entries.append(.separator(id: "separator-\(MenuEntry.problem(problem).id)")) }
            entries.append(.problem(problem))
        }
        return entries
    }
}
