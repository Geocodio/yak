import SwiftUI
import UIKit
import YakKit

// MARK: Files

/// The files Claude shared on the thread, newest first with the count. A row opens the file in the viewer; its menu
/// copies the link.
struct FilesGroupView: View {
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    let rows: [SharedFileRow]
    let isOffline: Bool
    let open: (SharedFileRow) -> Void
    let copy: (SharedFileRow) -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: Design.Space.small) {
            HStack {
                Text("overview.group.files").font(.yakGroupHeading).foregroundStyle(Color.yakMuted)
                    .accessibilityAddTraits(.isHeader)
                Spacer(minLength: 0)
                Text(verbatim: "\(rows.count)").font(.yakGroupHeading).foregroundStyle(Color.yakMuted)
                    .fixedSize(horizontal: false, vertical: true).id(dynamicTypeSize)
                    .accessibilityLabel(Text("overview.files.count \(rows.count)"))
                    .accessibilityIdentifier("overview.files.count")
            }
            .padding(.horizontal, Design.Space.medium)
            VStack(alignment: .leading, spacing: 0) {
                ForEach(Array(rows.enumerated()), id: \.element.id) { index, row in
                    if index > 0 { RowDivider() }
                    FileRowView(row: row, isOffline: isOffline, open: open, copy: copy)
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(Color.yakCard, in: .rect(cornerRadius: Design.Radius.group))
        }
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("overview.group.files")
    }
}

private struct FileRowView: View {
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    let row: SharedFileRow
    let isOffline: Bool
    let open: (SharedFileRow) -> Void
    let copy: (SharedFileRow) -> Void

    var body: some View {
        HStack(spacing: Design.Space.medium) {
            if row.url != nil {
                Button {
                    open(row)
                } label: {
                    content
                }
                .buttonStyle(.plain).foregroundStyle(.primary)
                .accessibilityElement(children: .ignore)
                .accessibilityLabel(Text(verbatim: spokenLabel))
                .accessibilityHint(isOffline ? Text("overview.notOffline") : Text("overview.files.openHint"))
                .accessibilityAddTraits(.isButton)
                .disabled(isOffline)
                .accessibilityIdentifier("overview.file.\(row.id)")
                menu
            } else {
                content
                    .padding(.trailing, Design.Space.rowInset)
                    .accessibilityElement(children: .ignore)
                    .accessibilityLabel(Text(verbatim: spokenLabel))
                    .accessibilityIdentifier("overview.file.\(row.id)")
            }
        }
        .padding(.leading, Design.Space.rowInset)
        .padding(.vertical, Design.Space.tight)
    }

    private var content: some View {
        HStack(spacing: Design.Space.medium) {
            if !dynamicTypeSize.isAccessibilitySize { tile }
            VStack(alignment: .leading, spacing: Design.Space.nudge) {
                Text(verbatim: row.name).font(.yak(.body)).fixedSize(horizontal: false, vertical: true)
                // At accessibility sizes the size, the age and the Team badge stack so no word breaks apart.
                let layout =
                    dynamicTypeSize.isAccessibilitySize
                    ? AnyLayout(VStackLayout(alignment: .leading, spacing: Design.Space.tight))
                    : AnyLayout(HStackLayout(spacing: Design.Space.compact))
                layout {
                    Text(verbatim: row.detail).font(.yak(.footnote, .medium)).foregroundStyle(Color.yakMuted)
                        .fixedSize(horizontal: false, vertical: true)
                    if row.sharedWithTeam {
                        TonePill(text: String(localized: "overview.files.team"), tone: .warn)
                    }
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
        }
        .frame(minHeight: Design.Size.control).contentShape(.rect)
    }

    private var menu: some View {
        Menu {
            Button {
                open(row)
            } label: {
                Label("overview.files.open", systemImage: "arrow.up.forward.square")
            }
            .disabled(isOffline)
            Button {
                copy(row)
            } label: {
                Label("overview.files.copyLink", systemImage: "link")
            }
        } label: {
            Image(systemName: "ellipsis").frame(minWidth: Design.Size.control, minHeight: Design.Size.control)
                .contentShape(.rect)
        }
        .tint(.primary)
        .accessibilityLabel(Text("overview.files.menu \(row.name)"))
        .accessibilityIdentifier("overview.file.\(row.id).menu")
    }

    private var spokenLabel: String {
        var parts = [row.name, row.size]
        if let age = row.spokenAge {
            parts.append(String(localized: "overview.files.ageSpoken \(age)"))
        } else if row.age != nil {
            parts.append(String(localized: "overview.files.justNow"))
        }
        if row.sharedWithTeam { parts.append(String(localized: "overview.files.team")) }
        return parts.joined(separator: ", ")
    }

    private var tile: some View {
        Image(systemName: symbol).font(.yak(.body, .medium)).foregroundStyle(Color.yakMuted)
            .frame(width: Design.Size.fileTile, height: Design.Size.fileTile)
            .background(Color.yakBubble, in: .rect(cornerRadius: Design.Radius.small))
            .accessibilityHidden(true)
    }

    private var symbol: String {
        switch row.icon {
        case .image: "photo"
        case .document: "doc.text"
        case .table: "tablecells"
        case .pdf: "doc.richtext"
        case .plain: "doc"
        }
    }
}

// MARK: Run details

extension View {
    fileprivate static func spokenCost(total: Double, api: Double?) -> String {
        let spoken = OverviewFormat.spokenDollars(total)
        guard let api else { return spoken }
        return "\(spoken), " + String(localized: "overview.run.costApiSpoken \(OverviewFormat.spokenDollars(api))")
    }

    /// A duration row is one element that reads "Duration, 13 minutes": the short `13m` on screen is never spoken.
    @ViewBuilder fileprivate func runRowAccessibility(_ row: RunDetailRow, title: LocalizedStringKey) -> some View {
        if case .duration(let seconds) = row.value {
            accessibilityElement(children: .ignore).accessibilityLabel(Text(title))
                .accessibilityValue(Text(verbatim: OverviewFormat.spokenDuration(seconds: seconds)))
                .accessibilityIdentifier("overview.run.\(row.kind.rawValue)")
        } else if case .cost(let total, let api) = row.value {
            accessibilityElement(children: .ignore).accessibilityLabel(Text(title))
                .accessibilityValue(Text(verbatim: Self.spokenCost(total: total, api: api)))
                .accessibilityIdentifier("overview.run.\(row.kind.rawValue)")
        } else {
            accessibilityElement(children: .contain).accessibilityIdentifier("overview.run.\(row.kind.rawValue)")
        }
    }
}

/// What the runs took: turns, attempts, times, cost and the session; an error log of a failed run opens in a sheet.
struct RunDetailsGroupView: View {
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    let details: RunDetailsPresentation
    let model: OverviewModel
    let showErrorLog: (RunDetailsPresentation.ErrorLog) -> Void

    var body: some View {
        OverviewGroupCard(kind: .runDetails, title: "overview.group.runDetails") {
            switch details {
            case .empty:
                Text("overview.run.empty").font(.yak(.body)).foregroundStyle(Color.yakMuted)
                    .fixedSize(horizontal: false, vertical: true)
                    .padding(.horizontal, Design.Space.rowInset).padding(.vertical, Design.Space.medium)
                    .frame(maxWidth: .infinity, minHeight: Design.Size.control, alignment: .leading)
                    .accessibilityIdentifier("overview.run.empty")
            case .rows(let rows, let errorLog):
                ForEach(Array(rows.enumerated()), id: \.element.id) { index, row in
                    if index > 0 { RowDivider() }
                    runRow(row)
                }
                if let errorLog {
                    RowDivider()
                    Button {
                        showErrorLog(errorLog)
                    } label: {
                        HStack(spacing: Design.Space.medium) {
                            Text("overview.run.errorLog").font(.yak(.body)).foregroundStyle(Color.yakFailure)
                            Spacer(minLength: 0)
                            Image(systemName: "chevron.right").font(.yak(.footnote, .semibold))
                                .foregroundStyle(Color.yakMuted).accessibilityHidden(true)
                        }
                        .padding(.horizontal, Design.Space.rowInset).padding(.vertical, Design.Space.snug)
                        .frame(minHeight: Design.Size.control).contentShape(.rect)
                    }
                    .buttonStyle(.plain)
                    .accessibilityHint(Text("overview.run.errorLogHint"))
                    .accessibilityIdentifier("overview.run.errorLog")
                }
            }
        }
    }

    @ViewBuilder private func runRow(_ row: RunDetailRow) -> some View {
        if dynamicTypeSize.isAccessibilitySize {
            // The title sits over its value so a long value never squeezes the title into single letters.
            VStack(alignment: .leading, spacing: Design.Space.tight) {
                Text(title(row.kind)).font(.yak(.body)).fixedSize(horizontal: false, vertical: true)
                value(row).font(.yak(.body)).foregroundStyle(Color.yakMuted)
                    .fixedSize(horizontal: false, vertical: true)
            }
            .padding(.horizontal, Design.Space.rowInset).padding(.vertical, Design.Space.snug)
            .frame(maxWidth: .infinity, minHeight: Design.Size.control, alignment: .leading)
            .runRowAccessibility(row, title: title(row.kind))
        } else {
            OverviewRow(title: Text(title(row.kind))) {
                EmptyView()
            } trailing: {
                value(row).font(.yak(.body)).multilineTextAlignment(.trailing)
            }
            .runRowAccessibility(row, title: title(row.kind))
        }
    }

    private func title(_ kind: RunDetailRow.Kind) -> LocalizedStringKey {
        switch kind {
        case .turns: "overview.run.turns"
        case .attempts: "overview.run.attempts"
        case .started: "overview.run.started"
        case .completed: "overview.run.completed"
        case .duration: "overview.run.duration"
        case .cost: "overview.run.cost"
        case .session: "overview.run.session"
        }
    }

    @ViewBuilder private func value(_ row: RunDetailRow) -> some View {
        switch row.value {
        case .turns(let runs, let steps):
            Text(
                verbatim:
                    "\(String(localized: "overview.run.runs \(runs)")), \(String(localized: "overview.run.steps \(steps)"))"
            )
        case .text(let text): Text(verbatim: text)
        case .duration(let seconds): Text(verbatim: OverviewFormat.duration(seconds: seconds))
        case .date(let date): Text(date, format: .dateTime.day().month(.abbreviated).year().hour().minute())
        case .stillRunning: Text("overview.run.stillRunning").foregroundStyle(Color.yakMuted)
        case .cost(let total, let api):
            if let api {
                Text("overview.run.costWithApi \(OverviewFormat.dollars(total)) \(OverviewFormat.dollars(api))")
            } else {
                Text(verbatim: OverviewFormat.dollars(total))
            }
        case .session(let short, let full):
            HStack(spacing: 0) {
                Text(verbatim: short).font(.yak(.callout, isMonospaced: true)).textSelection(.enabled)
                CopyButton(
                    text: full, key: "run.session", label: "overview.run.copySession",
                    identifier: "overview.run.session.copy", model: model)
            }
        }
    }
}

/// The error log of a failed run in a sheet. The text can be selected but there is no Copy button: a log can hold
/// secrets, and a copy would travel to the person's other devices. While the app is locked or covered the sheet shows
/// nothing of the log.
struct ErrorLogSheet: View {
    let log: RunDetailsPresentation.ErrorLog
    let isCovered: Bool
    @Environment(\.dismiss) private var dismiss
    @State private var detent: PresentationDetent = .large

    var body: some View {
        NavigationStack {
            content.toolbar(.hidden, for: .navigationBar)
        }
        .presentationDetents([.medium, .large], selection: $detent)
        .presentationBackground(Color.yakBackground)
        .accessibilityHidden(isCovered)
    }

    private var content: some View {
        VStack(spacing: 0) {
            SheetHeader(title: "overview.run.errorLog") {
                Button("common.done") { dismiss() }.foregroundStyle(Color.primary)
                    .accessibilityIdentifier("overview.run.errorLog.done")
            } confirm: {
                EmptyView()
            }
            ScrollView {
                if !isCovered {
                    VStack(alignment: .leading, spacing: Design.Space.medium) {
                        Text(verbatim: log.text).font(.yak(.footnote, isMonospaced: true)).textSelection(.enabled)
                            .fixedSize(horizontal: false, vertical: true)
                            .frame(maxWidth: .infinity, alignment: .leading)
                            .accessibilityIdentifier("overview.run.errorLog.text")
                        if log.isTruncated {
                            Text("overview.run.errorLogCut").font(.yak(.footnote, .medium))
                                .foregroundStyle(Color.yakMuted).fixedSize(horizontal: false, vertical: true)
                        }
                    }
                    .padding(Design.Space.pageInset)
                }
            }
        }
        .background(Color.yakBackground)
    }
}

// MARK: Brief

/// What the parent asked this sub-thread to do, in the place of the request. A long brief shows its first lines and
/// "Show more", which appears only when the text really is cut at the width on screen: the full text is measured
/// beside the limited one.
struct BriefGroupView: View {
    let brief: BriefPresentation
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    @State private var isExpanded = false
    @State private var limitedHeight: CGFloat = 0
    @State private var fullHeight: CGFloat = 0

    private var isCut: Bool { fullHeight > limitedHeight + 1 }

    var body: some View {
        OverviewGroupCard(kind: .brief, title: "overview.group.brief") {
            VStack(alignment: .leading, spacing: Design.Space.compact) {
                header
                text
                if isCut || isExpanded {
                    Button {
                        isExpanded.toggle()
                    } label: {
                        Text(isExpanded ? "overview.brief.showLess" : "overview.brief.showMore")
                            .font(.yak(.subheadline, .medium)).foregroundStyle(Color.yakAction)
                            .frame(minHeight: Design.Size.control, alignment: .leading).contentShape(.rect)
                    }
                    .buttonStyle(.plain)
                    .accessibilityIdentifier("overview.brief.toggle")
                }
                if let line = footer {
                    Text(verbatim: line).font(.yak(.footnote, .medium)).foregroundStyle(Color.yakMuted)
                        .fixedSize(horizontal: false, vertical: true)
                        .accessibilityIdentifier("overview.brief.footer")
                }
            }
            .padding(.horizontal, Design.Space.rowInset).padding(.vertical, Design.Space.medium)
            .frame(maxWidth: .infinity, alignment: .leading)
            .motion(Motion.content, value: isExpanded)
        }
    }

    private var text: some View {
        Text(verbatim: isExpanded ? brief.text : brief.collapsedText).font(.yak(.body))
            .lineLimit(isExpanded ? nil : Design.Size.briefCollapsedLines)
            .fixedSize(horizontal: false, vertical: true).textSelection(.enabled).id(dynamicTypeSize)
            .accessibilityIdentifier("overview.brief.text")
            .onGeometryChange(for: CGFloat.self, of: { $0.size.height }) { height in
                if !isExpanded { limitedHeight = height }
            }
            .background(alignment: .topLeading) {
                Text(verbatim: brief.collapsedText).font(.yak(.body))
                    .fixedSize(horizontal: false, vertical: true).hidden().accessibilityHidden(true)
                    .onGeometryChange(for: CGFloat.self, of: { $0.size.height }) { fullHeight = $0 }
            }
    }

    private var header: some View {
        VStack(alignment: .leading, spacing: Design.Space.small) {
            if let title = brief.parentTitle {
                Text("overview.brief.from \(title)").font(.yak(.subheadline, .semibold))
                    .fixedSize(horizontal: false, vertical: true)
            }
            let layout =
                dynamicTypeSize.isAccessibilitySize
                ? AnyLayout(VStackLayout(alignment: .leading, spacing: Design.Space.compact))
                : AnyLayout(HStackLayout(spacing: Design.Space.compact))
            layout {
                TonePill(text: brief.kind.text)
                if let model = brief.model { TonePill(text: model) }
            }
        }
    }

    private var footer: String? {
        var parts: [String] = []
        if let branch = brief.branch { parts.append(String(localized: "overview.brief.worksOn \(branch)")) }
        if let startedAt = brief.startedAt {
            let started = startedAt.formatted(.dateTime.day().month(.abbreviated).year().hour().minute())
            parts.append(String(localized: "overview.brief.started \(started)"))
        }
        return parts.isEmpty ? nil : parts.joined(separator: " \u{00B7} ")
    }
}
