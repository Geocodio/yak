import SwiftUI
import YakKit

/// The pull request chip on the header's second line: an icon, the number and the state in words, tinted by the state.
/// It never truncates its number. A tap opens the pull request, or the Overview's list when the thread has several.
struct PullRequestChipView: View {
    let chip: PullRequestChip
    let action: () -> Void

    var body: some View {
        Button(action: action) {
            label
                // The tap area is as tall as a control and reaches into the line above and below; the layout keeps the
                // chip's own height.
                .padding(.vertical, (Design.Size.control - Design.Size.pullRequestChip) / 2)
                .contentShape(.rect)
                .padding(.vertical, -(Design.Size.control - Design.Size.pullRequestChip) / 2)
        }
        .buttonStyle(.plain)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(spokenLabel)
        .accessibilityHint(Text(chip.opensList ? "pr.chip.hint.list" : "pr.chip.hint.one"))
        .accessibilityAddTraits(.isButton)
        .accessibilityIdentifier("thread.pullRequestChip")
    }

    private var label: some View {
        HStack(spacing: Design.Space.tight) {
            HStack(spacing: Design.Space.nudge) {
                Image(systemName: "arrow.triangle.pull").font(.yak(.caption2, .semibold)).accessibilityHidden(true)
                Text(verbatim: "#\(chip.number)").font(.yakBadge)
                if let word = stateWord { Text(word).font(.yakBadge) }
            }
            .lineLimit(1).fixedSize(horizontal: true, vertical: true)
            .foregroundStyle(textColor)
            .padding(.horizontal, Design.Space.small)
            .frame(minHeight: Design.Size.pullRequestChip)
            .background(fill, in: .rect(cornerRadius: Design.Radius.chip))
            if let extra = chip.extraLabel {
                Text(verbatim: extra).font(.yakBadge).foregroundStyle(Color.yakMuted).lineLimit(1)
                    .fixedSize(horizontal: true, vertical: true)
            }
        }
    }

    /// The state's word; a state this build does not know shows the number alone.
    private var stateWord: LocalizedStringKey? {
        switch chip.kind {
        case .open: "pr.chip.open"
        case .draft: "pr.chip.draft"
        case .merged: "pr.chip.merged"
        case .closed: "pr.chip.closed"
        case .checksFailing: "pr.chip.checksFailing"
        case .neutral: nil
        }
    }

    private var fill: Color {
        switch chip.kind {
        case .open: Tone.ok.pillBackground
        case .checksFailing: Tone.bad.pillBackground
        case .merged: Color.yakAccent.opacity(Design.mergedChipTintOpacity)
        case .draft, .closed, .neutral: Tone.neutral.pillBackground
        }
    }

    private var textColor: Color {
        switch chip.kind {
        case .open: Tone.ok.pillText
        case .checksFailing: Tone.bad.pillText
        case .merged: Color.yakAction
        case .draft, .closed, .neutral: Tone.neutral.pillText
        }
    }

    /// "Pull request 2301, open, checks failing", and "plus 2 more" when there are several.
    private var spokenLabel: Text {
        var parts = [String(localized: "pr.chip.spoken \(String(chip.number))")]
        switch chip.stateKind {
        case .open: parts.append(String(localized: "pr.chip.spoken.open"))
        case .draft: parts.append(String(localized: "pr.chip.spoken.draft"))
        case .merged: parts.append(String(localized: "pr.chip.spoken.merged"))
        case .closed: parts.append(String(localized: "pr.chip.spoken.closed"))
        case .checksFailing, .neutral: break
        }
        if chip.kind == .checksFailing { parts.append(String(localized: "pr.chip.spoken.checksFailing")) }
        if chip.extraCount > 0 { parts.append(String(localized: "pr.chip.spoken.more \(chip.extraCount)")) }
        return Text(verbatim: parts.joined(separator: ", "))
    }
}
