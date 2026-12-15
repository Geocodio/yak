import QuickCore
import SwiftUI

struct PickerRow: Identifiable, Equatable {
    enum Leading: Equatable {
        case none
        /// The first letter of an owner, on its square.
        case avatar(String)
        case check
        /// Keeps the title in line with the rows that have a check.
        case space
        /// A symbol in the color of its tone, for rows that stand for a pull request or a branch.
        case symbol(String, Tone)
        /// The pull request icon of the boards.
        case pullRequest(Tone)
    }

    enum Tone: Equatable {
        case accent, success, muted
    }

    enum Trailing: Equatable {
        case none
        case text(String)
        case badge(String)
        case spinner(String)
        /// The row that is picked now.
        case check
        case warning
        /// A small button of the row that does not pick it.
        case action(String)
        case disclosure(isExpanded: Bool)
    }

    let id: String
    var title: String
    var subtitle: String?
    var leading: Leading = .none
    var trailing: Trailing = .none
    /// Shown muted, for what cannot be used right now. It can still be on and picked unless `isDisabled`.
    var isDimmed = false
    var isDisabled = false
}

struct PickerSection: Equatable {
    var title: String?
    var rows: [PickerRow]
}

/// What a list shows when it has no rows.
enum PickerState: Equatable {
    case rows
    case loading(String)
    case empty(String)
    case failed(String)
}

/// The one list of the window: sections of rows, an optional filter, the row that is on, and the three states
/// without rows. The keys work through `PanelUIState`, so the text view and the filter share them.
struct PickerList: View {
    let sections: [PickerSection]
    let state: PickerState
    let filterPrompt: LocalizedStringKey?
    let ui: PanelUIState
    let label: LocalizedStringKey
    let onPick: (String) -> Void
    var onTrailingAction: (String) -> Void = { _ in }
    var onRetry: (() -> Void)?

    @FocusState private var isFilterFocused: Bool
    @State private var contentHeight: CGFloat = 0
    private static let maxHeight: CGFloat = 290

    private var rows: [PickerRow] { sections.flatMap(\.rows) }

    var body: some View {
        VStack(spacing: 2) {
            if let filterPrompt {
                HStack(spacing: 8) {
                    Image(systemName: "magnifyingglass").font(.system(size: 13)).accessibilityHidden(true)
                    TextField(filterPrompt, text: Bindable(ui).filter)
                        .textFieldStyle(.plain)
                        .focused($isFilterFocused)
                        .onKeyPress(.downArrow) {
                            ui.move(by: 1)
                            return .handled
                        }
                        .onKeyPress(.upArrow) {
                            ui.move(by: -1)
                            return .handled
                        }
                        .onKeyPress(.return) { ui.pickActive() ? .handled : .ignored }
                        .onKeyPress(.tab) { ui.pickActive() ? .handled : .ignored }
                }
                .foregroundStyle(Color(nsColor: Theme.quickMuted))
                .padding(.horizontal, 10)
                .padding(.top, 5)
                .padding(.bottom, 8)
            }
            switch state {
            case .rows: rowsView
            case .loading(let text): message(text, showsSpinner: true)
            case .empty(let text): message(text)
            case .failed(let text):
                message(text)
                if let onRetry {
                    Button("Try again", action: onRetry)
                        .buttonStyle(PanelChipStyle())
                        .padding(.horizontal, 10)
                        .padding(.bottom, 4)
                        .frame(maxWidth: .infinity, alignment: .leading)
                }
            }
        }
        .font(.system(size: 13.5))
        .padding(.top, 6)
        .overlay(alignment: .top) { Rectangle().fill(Color(nsColor: Theme.quickHairline)).frame(height: 1) }
        .padding(.horizontal, 10)
        .padding(.bottom, 8)
        .accessibilityElement(children: .contain)
        .accessibilityLabel(Text(label))
        .onAppear {
            ui.pick = onPick
            if filterPrompt != nil { isFilterFocused = true }
        }
        .onChange(of: rows.map(\.id), initial: true) { _, _ in
            ui.pick = onPick
            ui.rowIDs = rows.filter { !$0.isDisabled }.map(\.id)
            if ui.activeIndex >= ui.rowIDs.count { ui.activeIndex = max(0, ui.rowIDs.count - 1) }
        }
    }

    private var rowsView: some View {
        let content = VStack(spacing: 2) {
            ForEach(Array(sections.enumerated()), id: \.offset) { _, section in
                if let title = section.title {
                    Text(title)
                        .font(.system(size: 12.5, weight: .semibold))
                        .foregroundStyle(Color(nsColor: Theme.quickMuted))
                        .frame(maxWidth: .infinity, alignment: .leading)
                        .padding(.horizontal, 10)
                        .padding(.top, 8)
                        .padding(.bottom, 3)
                        .accessibilityAddTraits(.isHeader)
                }
                ForEach(section.rows) { row in
                    PickerRowView(
                        row: row, isActive: isActive(row), onPick: { onPick(row.id) },
                        onHover: { if let index = ui.rowIDs.firstIndex(of: row.id) { ui.activeIndex = index } },
                        onTrailingAction: { onTrailingAction(row.id) })
                }
            }
        }
        .onGeometryChange(for: CGFloat.self) {
            $0.size.height
        } action: {
            contentHeight = $0
        }
        return ScrollView {
            content
        }
        .scrollBounceBehavior(.basedOnSize)
        .frame(height: contentHeight == 0 ? nil : min(contentHeight, Self.maxHeight))
    }

    private func isActive(_ row: PickerRow) -> Bool {
        guard let index = ui.rowIDs.firstIndex(of: row.id) else { return false }
        return index == min(ui.activeIndex, ui.rowIDs.count - 1)
    }

    private func message(_ text: String, showsSpinner: Bool = false) -> some View {
        HStack(spacing: 9) {
            if showsSpinner { SpinnerArc().frame(width: 14, height: 14) }
            Text(verbatim: text)
            Spacer(minLength: 0)
        }
        .foregroundStyle(Color(nsColor: Theme.quickMuted))
        .padding(.horizontal, 10)
        .padding(.vertical, 10)
    }
}

private struct PickerRowView: View {
    let row: PickerRow
    let isActive: Bool
    let onPick: () -> Void
    let onHover: () -> Void
    let onTrailingAction: () -> Void

    var body: some View {
        HStack(spacing: 10) {
            leading
            VStack(alignment: .leading, spacing: 0) {
                Text(verbatim: row.title)
                    .font(.system(size: 14, weight: .medium))
                    .lineLimit(1)
                    .truncationMode(.tail)
                if let subtitle = row.subtitle {
                    Text(verbatim: subtitle).foregroundStyle(Color(nsColor: Theme.quickMuted))
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            trailing
        }
        .foregroundStyle(row.isDimmed ? Color(nsColor: Theme.quickMuted) : Color(nsColor: Theme.quickText))
        .padding(.horizontal, 10)
        .padding(.vertical, 5)
        .frame(minHeight: 38)
        .background(
            RoundedRectangle(cornerRadius: 9).fill(isActive ? Color(nsColor: Theme.quickRowActive) : .clear)
        )
        .contentShape(Rectangle())
        .onTapGesture { if !row.isDisabled { onPick() } }
        .onHover { if $0, !row.isDisabled { onHover() } }
        .accessibilityElement(children: .combine)
        .accessibilityAddTraits(row.leading == .check ? [.isButton, .isSelected] : .isButton)
    }

    @ViewBuilder private var leading: some View {
        switch row.leading {
        case .none: EmptyView()
        case .avatar(let letter): RepositoryAvatar(letter: letter, size: 22, fontSize: 13)
        case .check:
            Image(systemName: "checkmark")
                .font(.system(size: 13, weight: .semibold))
                .foregroundStyle(Color(nsColor: Theme.quickAccentInk))
                .frame(width: 16)
        case .space: Color.clear.frame(width: 16, height: 1)
        case .symbol(let name, let tone):
            Image(systemName: name)
                .font(.system(size: 14, weight: .medium))
                .foregroundStyle(Self.color(of: tone))
                .frame(width: 16)
                .accessibilityHidden(true)
        case .pullRequest(let tone):
            PullRequestGlyph()
                .stroke(Self.color(of: tone), style: StrokeStyle(lineWidth: 1.7, lineCap: .round, lineJoin: .round))
                .frame(width: 15, height: 15)
                .frame(width: 16)
                .accessibilityHidden(true)
        }
    }

    private static func color(of tone: PickerRow.Tone) -> Color {
        switch tone {
        case .accent: Color(nsColor: Theme.quickAccentInk)
        case .success: Theme.ok
        case .muted: Color(nsColor: Theme.quickMuted)
        }
    }

    @ViewBuilder private var trailing: some View {
        let muted = Color(nsColor: Theme.quickMuted)
        switch row.trailing {
        case .none: EmptyView()
        case .text(let text): Text(verbatim: text).foregroundStyle(muted)
        case .badge(let text):
            Text(verbatim: text)
                .font(.system(size: 12.5, weight: .medium))
                .foregroundStyle(muted)
                .padding(.horizontal, 7)
                .padding(.vertical, 2)
                .background(RoundedRectangle(cornerRadius: 5).fill(Color(nsColor: Theme.quickBadgeFill)))
        case .spinner(let text):
            HStack(spacing: 6) {
                SpinnerArc().frame(width: 14, height: 14)
                Text(verbatim: text)
            }
            .foregroundStyle(muted)
        case .check:
            Image(systemName: "checkmark")
                .font(.system(size: 13, weight: .semibold))
                .foregroundStyle(Color(nsColor: Theme.quickAccentInk))
                .accessibilityHidden(true)
        case .warning:
            Image(systemName: "exclamationmark.triangle")
                .font(.system(size: 15))
                .foregroundStyle(Theme.failure)
                .accessibilityLabel(Text("Needs attention"))
        case .action(let text):
            Button(action: onTrailingAction) { Text(verbatim: text) }
                .buttonStyle(.plain)
                .foregroundStyle(muted)
        case .disclosure(let isExpanded):
            Button(action: onTrailingAction) {
                Image(systemName: isExpanded ? "chevron.up" : "chevron.down").font(.system(size: 12))
            }
            .buttonStyle(.plain)
            .foregroundStyle(muted)
            .accessibilityLabel(Text(isExpanded ? "Hide older versions" : "Show older versions"))
        }
    }
}

/// The owner's first letter on a square, as the boards draw a repository.
struct RepositoryAvatar: View {
    let letter: String
    let size: CGFloat
    let fontSize: CGFloat

    var body: some View {
        Text(verbatim: letter)
            .font(.system(size: fontSize, weight: .semibold))
            .foregroundStyle(.white)
            .frame(width: size, height: size)
            .background(RoundedRectangle(cornerRadius: size * 0.23).fill(Color(nsColor: Theme.quickAvatar)))
            .accessibilityHidden(true)
    }
}

/// A quarter of a ring that turns, for what is loading. It stands still with Reduce Motion.
struct SpinnerArc: View {
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @State private var angle = 0.0

    var body: some View {
        ZStack {
            Circle().stroke(lineWidth: 2).opacity(0.25)
            Circle().trim(from: 0, to: 0.25).stroke(style: StrokeStyle(lineWidth: 2, lineCap: .round))
                .rotationEffect(.degrees(-90 + angle))
        }
        .padding(1)
        .onAppear {
            guard !reduceMotion else { return }
            withAnimation(.linear(duration: 1).repeatForever(autoreverses: false)) { angle = 360 }
        }
        .accessibilityHidden(true)
    }
}
