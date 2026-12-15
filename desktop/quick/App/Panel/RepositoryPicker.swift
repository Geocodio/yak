import QuickCore
import SwiftUI
import YakKit

/// The list of repositories, under the `@` in the text (the query is the text after it) or from the repository button
/// (the query is typed into the list's own filter).
struct RepositoryPicker: View {
    let source: any PanelSource
    let ui: PanelUIState
    let retry: () -> Void

    private var query: String {
        if case .mention(let mention)? = ui.openList { return mention.query }
        return ui.filter
    }

    private var isFromMention: Bool {
        if case .mention? = ui.openList { return true }
        return false
    }

    var body: some View {
        PickerList(
            sections: [PickerSection(title: isFull ? Self.fullMessage : nil, rows: rows)], state: state,
            filterPrompt: isFromMention ? nil : "Find a repository", ui: ui, label: "Repositories",
            onPick: pick, onRetry: retry)
    }

    private var matching: [NewThreadRepository] {
        guard let repos = source.options?.repos else { return [] }
        let needle = query.lowercased()
        return needle.isEmpty ? repos : repos.filter { $0.slug.lowercased().contains(needle) }
    }

    /// The mention cannot attach another repository: the list says so above the ones the task holds already, which
    /// can still be picked.
    private var isFull: Bool {
        isFromMention && RepositoryMention.isFull(form: source.form, text: source.text)
    }

    private static var fullMessage: String { String(localized: "Up to 6 repositories per task.") }

    private var offered: [NewThreadRepository] {
        isFull ? matching.filter { RepositoryMention.isAttached($0.slug, form: source.form) } : matching
    }

    private var rows: [PickerRow] {
        offered.map { repository in
            let owner = repository.slug.split(separator: "/").first.map { String($0.prefix(1)).uppercased() } ?? "?"
            var row = PickerRow(id: repository.slug, title: repository.slug, leading: .avatar(owner))
            switch repository.setupStatus {
            case "ready": break
            case "failed":
                row.subtitle = String(localized: "Setup failed. Open Yak to try again.")
                row.trailing = .warning
                row.isDimmed = true
            default:
                row.subtitle = repository.setupStep
                row.trailing = .spinner(String(localized: "Setting up"))
            }
            return row
        }
    }

    private var state: PickerState {
        guard source.options != nil else {
            return source.notice?.action == .tryAgain
                ? .failed(String(localized: "Your repositories have not loaded."))
                : .loading(String(localized: "Loading your repositories."))
        }
        if isFull, offered.isEmpty { return .empty(Self.fullMessage) }
        return offered.isEmpty ? .empty(String(localized: "No matching repository")) : .rows
    }

    private func pick(_ slug: String) {
        guard let options = source.options else { return }
        if case .mention? = ui.openList {
            // The mention is worked out again from the text of this moment.
            let text = source.text
            let caret = String.Index(utf16Offset: min(ui.caretOffset, text.utf16.count), in: text)
            guard let mention = RepositoryMention.find(in: text, caret: caret) else {
                ui.close()
                return
            }
            let result = RepositoryMention.pick(slug, mention: mention, text: text, form: source.form, options: options)
            ui.pendingCaretOffset = result.text.utf16.distance(from: result.text.startIndex, to: result.caret)
            source.form = result.form
            source.text = result.text
        } else {
            var form = source.form
            form.selectRepository(slug, options: options)
            source.form = form
        }
        ui.close()
    }
}
