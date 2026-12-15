import QuickCore
import SwiftUI
import YakKit

/// The list behind the model button: the Claude accounts, then the models with the effort of the chosen one.
struct AccountModelPicker: View {
    let source: any PanelSource
    let ui: PanelUIState

    private static let olderID = "older"
    private static let effortID = "effort"

    private var options: NewThreadOptions? { source.options }

    var body: some View {
        PickerList(
            sections: sections, state: .rows, filterPrompt: nil, ui: ui, label: "Account and model", onPick: pick,
            onTrailingAction: { id in if id.hasPrefix("model:") { cycleEffort() } })
    }

    private var families: [ModelFamily] { options?.models ?? [] }

    private var sections: [PickerSection] {
        guard let options else { return [] }
        let accounts = options.picker.accounts.map { account in
            var row = PickerRow(
                id: "account:\(account.id.value)", title: account.name,
                leading: account.id == source.form.accountID ? .check : .space)
            if account.isDefault { row.trailing = .badge(String(localized: "Default")) }
            if !account.usable {
                row.subtitle = account.status
                row.isDimmed = true
                row.isDisabled = true
                row.trailing = .none
            }
            return row
        }
        let expanded = ui.expandedFamilies
        var models = ModelChoices.rows(families: families, selected: source.form.model, expanded: expanded).map {
            choice in
            var row = PickerRow(
                id: "model:\(choice.id)", title: choice.label, leading: choice.isSelected ? .check : .space)
            if choice.isSelected { row.trailing = .action(effortText) }
            return row
        }
        if families.contains(where: { !$0.older.isEmpty }) {
            models.append(
                PickerRow(
                    id: Self.olderID, title: String(localized: "Older versions"), leading: .space,
                    trailing: .disclosure(isExpanded: !expanded.isEmpty)))
        }
        return [
            PickerSection(title: String(localized: "Account"), rows: accounts),
            PickerSection(title: String(localized: "Model"), rows: models),
        ]
    }

    private var effortText: String {
        let name = source.form.effort?.displayName ?? String(localized: "Auto")
        return String(localized: "Effort: \(name)")
    }

    private func pick(_ id: String) {
        guard let options else { return }
        var form = source.form
        if id == Self.olderID {
            ui.expandedFamilies = ui.expandedFamilies.isEmpty ? Set(families.map(\.family)) : []
        } else if id.hasPrefix("account:") {
            form.selectAccount(LenientID(String(id.dropFirst("account:".count))))
            source.form = form
        } else if id.hasPrefix("model:") {
            form.selectModel(String(id.dropFirst("model:".count)), families: options.models)
            source.form = form
            ui.close()
        }
    }

    /// Auto, then each level the model supports, then Auto again.
    private func cycleEffort() {
        var form = source.form
        let levels: [EffortLevel?] = [nil] + ModelChoices.efforts(for: form.model, in: families).map { $0 }
        let index = levels.firstIndex { $0 == form.effort } ?? 0
        form.selectEffort(levels[(index + 1) % levels.count])
        source.form = form
    }
}
