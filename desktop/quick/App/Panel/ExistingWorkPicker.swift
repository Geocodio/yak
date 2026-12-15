import QuickCore
import SwiftUI
import YakKit

/// The list behind the branch button: a new branch, the open pull requests of the repository and its branches without
/// one. Its filter takes words, a number or a pasted link; work that has a thread is offered to be opened.
struct ExistingWorkPicker: View {
    let source: any PanelSource
    let ui: PanelUIState
    @State private var model: ExistingWorkModel
    @State private var hasPlacedActiveRow = false

    private static let openThreadID = "offer-open"
    private static let startAnywayID = "offer-start"

    init(source: any PanelSource, ui: PanelUIState) {
        self.source = source
        self.ui = ui
        _model = State(initialValue: Self.makeModel(source: source, repo: source.form.repo ?? "", query: ""))
    }

    private static func makeModel(source: any PanelSource, repo: String, query: String) -> ExistingWorkModel {
        ExistingWorkModel(
            repo: repo, query: query, picked: source.form.work, repositories: source.options?.repos.map(\.slug) ?? [],
            load: source.workLoader(repo: repo))
    }

    var body: some View {
        PickerList(
            sections: sections, state: state, filterPrompt: "Find by title, number or branch, or paste a link", ui: ui,
            label: "Pull requests and branches", onPick: pick, onRetry: { model.retry() }
        )
        .onChange(of: model.state, initial: true) { _, state in placeActiveRow(for: state) }
        .onChange(of: ui.filter) { _, words in model.query = words }
        .onChange(of: model.link) { _, link in
            if case .otherRepository(let slug, let number)? = link { switchRepository(to: slug, number: number) }
        }
    }

    /// When the list opens with work picked, that row is the one the arrow keys start from.
    private func placeActiveRow(for state: ExistingWorkModel.State) {
        guard !hasPlacedActiveRow, case .ready = state else { return }
        hasPlacedActiveRow = true
        let rows = model.sections.flatMap(\.rows).filter { !$0.isDisabled }
        if let index = rows.firstIndex(where: \.isPicked) { ui.activeIndex = index }
    }

    private var state: PickerState {
        if model.offer != nil { return .rows }
        if let problem = model.linkProblem { return .empty(problem) }
        switch model.state {
        case .loading: return .loading(String(localized: "Loading open pull requests"))
        case .failed(let text): return .failed(text)
        case .ready:
            if case .otherRepository? = model.link { return .loading(String(localized: "Loading open pull requests")) }
            if model.sections.allSatisfy({ $0.rows.isEmpty }) {
                return .empty(
                    model.query.allSatisfy(\.isWhitespace)
                        ? String(localized: "No open pull requests or other branches yet.")
                        : String(localized: "No open pull request or branch matches."))
            }
            return .rows
        }
    }

    private var sections: [PickerSection] {
        if let offer = model.offer { return offerSections(offer) }
        return model.sections.map { section in
            PickerSection(title: section.title, rows: section.rows.map(row))
        }
    }

    private func row(_ work: WorkRow) -> PickerRow {
        let symbol: PickerRow.Leading =
            if work.isNewBranch {
                .symbol("arrow.triangle.branch", .accent)
            } else if work.work?.pullRequest != nil {
                .pullRequest(.success)
            } else {
                .symbol("arrow.triangle.branch", .muted)
            }
        let trailing: PickerRow.Trailing =
            if let badge = work.badge {
                .badge(badge)
            } else if work.isPicked {
                .check
            } else {
                .none
            }
        return PickerRow(
            id: work.id, title: work.title, subtitle: work.subtitle, leading: symbol, trailing: trailing,
            isDimmed: work.isDisabled, isDisabled: work.isDisabled)
    }

    private func offerSections(_ offer: ExistingWorkModel.Offer) -> [PickerSection] {
        let owner = offer.owner ?? String(localized: "someone")
        let title =
            offer.canOpen
            ? String(localized: "\(offer.row.title) already has a thread")
            : String(localized: "A private thread of \(owner) works on this")
        var rows: [PickerRow] = []
        if offer.canOpen {
            rows.append(
                PickerRow(
                    id: Self.openThreadID, title: String(localized: "Open thread"),
                    subtitle: offer.title.map { String(localized: "\($0), started by \(owner)") },
                    leading: .symbol("bubble.left", .accent)))
        }
        rows.append(
            PickerRow(
                id: Self.startAnywayID, title: String(localized: "Start another thread"),
                leading: .symbol("arrow.triangle.branch", .muted)))
        return [PickerSection(title: title, rows: rows)]
    }

    private func pick(_ id: String) {
        switch id {
        case Self.openThreadID:
            if let offer = model.offer { ui.onOpenThread(offer.threadID) }
        case Self.startAnywayID: choose(model.startAnyway())
        default:
            switch model.pick(id) {
            case .chosen(let work): choose(work)
            case .offerThread: ui.activeIndex = 0
            case .refused: break
            }
        }
    }

    private func choose(_ work: ContinuedWork?) {
        var form = source.form
        form.selectWork(work)
        source.form = form
        ui.close()
    }

    /// A link to a pull request of another repository of this Yak: that repository is picked and its number looked up.
    private func switchRepository(to slug: String, number: Int) {
        guard let options = source.options else { return }
        var form = source.form
        form.selectRepository(slug, options: options)
        source.form = form
        let query = "#\(number)"
        model = Self.makeModel(source: source, repo: slug, query: query)
        ui.filter = query
    }
}

/// The pull request icon of the boards: two rings joined by a line that turns. It scales with its frame.
struct PullRequestGlyph: Shape {
    func path(in rect: CGRect) -> Path {
        let scale = min(rect.width, rect.height) / 24
        func point(_ x: CGFloat, _ y: CGFloat) -> CGPoint {
            CGPoint(x: rect.minX + x * scale, y: rect.minY + y * scale)
        }
        var path = Path()
        path.addEllipse(in: CGRect(origin: point(15, 15), size: CGSize(width: 6 * scale, height: 6 * scale)))
        path.addEllipse(in: CGRect(origin: point(3, 3), size: CGSize(width: 6 * scale, height: 6 * scale)))
        path.move(to: point(13, 6))
        path.addLine(to: point(16, 6))
        path.addArc(
            tangent1End: point(18, 6), tangent2End: point(18, 8), radius: 2 * scale)
        path.addLine(to: point(18, 15))
        path.move(to: point(6, 9))
        path.addLine(to: point(6, 21))
        return path
    }
}
