import SwiftUI
import YakKit

/// The half-height sheet behind the context ring: the web popover's rows for the context window, then the turn's steps,
/// the step limit and "Add N steps".
struct ContextSheetView: View {
    let thread: ThreadModel
    @Environment(\.dismiss) private var dismiss
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    private var show: ThreadShow? { thread.snapshot?.show }
    private var ring: ContextRing? { show.flatMap { ContextRing.make(composer: $0.composer) } }
    private var steps: StepsPart? {
        StepsPart.make(state: thread.contextSheet.steps, canDrive: show?.canDrive == true, isOffline: thread.isOffline)
    }

    var body: some View {
        VStack(spacing: 0) {
            header
            ScrollView {
                VStack(alignment: .leading, spacing: Design.Space.medium) {
                    if let ring, let usage = ring.usage { contextSection(ring, usage) }
                    if ring?.usage != nil, steps != nil { Divider() }
                    if let steps { stepsSection(steps) }
                    if ring?.usage == nil, steps == nil {
                        Text("context.empty").font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
                            .fixedSize(horizontal: false, vertical: true).accessibilityIdentifier("context.empty")
                    }
                }
                .padding(.horizontal, Design.Space.pageInset).padding(.bottom, Design.Space.section)
            }
            .scrollBounceBehavior(.basedOnSize)
        }
        .background(Color.yakBackground)
        .onChange(of: thread.contextSheet.raisedCount) {
            let sentence = String(localized: "context.steps.added \(thread.contextSheet.lastAdded)")
            AccessibilityNotification.Announcement(sentence).post()
        }
    }

    private var header: some View {
        HStack {
            Text("context.title").font(.yak(.headline)).foregroundStyle(Color.yakText)
                .accessibilityAddTraits(.isHeader).accessibilityIdentifier("context.title")
            Spacer(minLength: Design.Space.compact)
            Button {
                dismiss()
            } label: {
                Image(systemName: "xmark").font(.yak(.footnote, .semibold)).foregroundStyle(Color.yakMuted)
                    .frame(width: Design.Size.control, height: Design.Size.control).contentShape(.rect)
            }
            .buttonStyle(.plain).accessibilityLabel(Text("common.close")).accessibilityIdentifier("context.close")
        }
        .padding(.leading, Design.Space.pageInset).padding(.trailing, Design.Space.tight)
        .padding(.top, Design.Space.small)
    }

    // MARK: Context

    private func contextSection(_ ring: ContextRing, _ usage: ContextUsage) -> some View {
        VStack(alignment: .leading, spacing: Design.Space.compact) {
            row(
                "context.row.used",
                value: String(
                    localized:
                        "context.row.used.value \(usage.tokens.formatted()) \(ring.window.formatted()) \(ring.percent)"),
                tone: ring.tone == .normal ? .normal : .warn, identifier: "context.used")
            ProgressView(value: ring.fraction).progressViewStyle(.linear)
                .tint(ring.tone == .normal ? Color.yakMuted : Color.yakWarningDot)
                // The row above says the same in words.
                .accessibilityHidden(true)
            Divider()
            row("context.row.cacheRead", value: usage.cacheRead.formatted(), identifier: "context.cacheRead")
            Divider()
            row(
                "context.row.cacheCreation", value: usage.cacheCreation.formatted(), identifier: "context.cacheCreation"
            )
            Divider()
            row("context.row.input", value: usage.input.formatted(), identifier: "context.input")
            Text("context.note").font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
                .fixedSize(horizontal: false, vertical: true)
        }
        .accessibilityElement(children: .contain).accessibilityIdentifier("context.window")
    }

    // MARK: Steps

    private func stepsSection(_ part: StepsPart) -> some View {
        VStack(alignment: .leading, spacing: Design.Space.compact) {
            Text("context.steps.title").font(.yak(.headline)).foregroundStyle(Color.yakText)
                .accessibilityAddTraits(.isHeader)
            row(
                "context.steps.taken",
                value: part.limit.map { String(localized: "context.steps.takenOf \(part.taken) \($0)") }
                    ?? part.taken.formatted(),
                tone: part.isNearLimit ? .warn : .normal, identifier: "context.steps.taken")
            Divider()
            row(
                "context.steps.limit",
                value: part.limit.map { $0.formatted() } ?? String(localized: "context.steps.none"),
                identifier: "context.steps.limit")
            if let fraction = part.fraction {
                ProgressView(value: fraction).progressViewStyle(.linear)
                    .tint(part.isNearLimit ? Color.yakWarningDot : Color.yakAccent)
                    .accessibilityHidden(true)
            }
            Group {
                switch part.explanation {
                case .pausesAt(let limit): Text("context.steps.pauses \(limit)")
                case .runsUntilDone: Text("context.steps.runs")
                }
            }
            .font(.yak(.footnote)).foregroundStyle(Color.yakMuted).fixedSize(horizontal: false, vertical: true)
            if part.showsAddButton { addButton(part) }
            if let failure = part.failure { failureRow(failure) }
            if part.needsConnection {
                Text("chat.action.offline").font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
                    .fixedSize(horizontal: false, vertical: true).accessibilityIdentifier("context.steps.offline")
            }
        }
        .accessibilityElement(children: .contain).accessibilityIdentifier("context.steps")
    }

    /// "Add 300 steps", or "Try again" after a failure trying again can change. While the request runs it shows
    /// progress and cannot be pressed.
    private func addButton(_ part: StepsPart) -> some View {
        Button {
            Task { await thread.contextSheet.addSteps() }
        } label: {
            HStack(spacing: Design.Space.compact) {
                if part.isRequesting { ProgressView().controlSize(.small) }
                Group {
                    if part.isRequesting {
                        Text("context.steps.adding")
                    } else if part.showsRetry {
                        Text("context.steps.retry")
                    } else {
                        Text("context.steps.add \(part.stepsToAdd)")
                    }
                }
                .font(.yak(.subheadline, .medium))
                .foregroundStyle(part.buttonIsEnabled || part.isRequesting ? Color.primary : Color.yakMuted)
                .fixedSize(horizontal: false, vertical: true)
            }
            .frame(maxWidth: .infinity, minHeight: Design.Size.control)
            .background(Color.yakBar, in: .rect(cornerRadius: Design.Radius.small))
            .overlay(
                RoundedRectangle(cornerRadius: Design.Radius.small)
                    .strokeBorder(Color.yakBarBorder, lineWidth: Design.Space.line)
            )
            .contentShape(.rect)
        }
        .buttonStyle(UndimmedButtonStyle()).disabled(!part.buttonIsEnabled)
        .accessibilityIdentifier(part.showsRetry ? "context.steps.retry" : "context.steps.add")
    }

    private func failureRow(_ failure: StepLimitFailure) -> some View {
        HStack(alignment: .firstTextBaseline, spacing: Design.Space.small) {
            Image(systemName: "exclamationmark.circle").font(.yak(.footnote)).foregroundStyle(Color.yakDanger)
                .accessibilityHidden(true)
            Text(failureText(failure)).font(.yak(.footnote)).foregroundStyle(Color.primary)
                .fixedSize(horizontal: false, vertical: true).layoutPriority(1)
        }
        .accessibilityElement(children: .combine).accessibilityIdentifier("context.steps.failure")
    }

    private func failureText(_ failure: StepLimitFailure) -> LocalizedStringResource {
        switch failure {
        case .offline: "context.steps.failure.offline"
        case .signedOut: "context.steps.failure.signedOut"
        case .forbidden: "context.steps.failure.forbidden"
        case .unavailable: "context.steps.failure.unavailable"
        case .noStepLimit: "context.steps.failure.noStepLimit"
        case .tooManyRequests: "context.steps.failure.tooManyRequests"
        case .serverProblem: "context.steps.failure.serverProblem"
        }
    }

    // MARK: Rows

    private enum RowTone { case normal, warn }

    /// One label and value; at accessibility sizes the value goes under the label.
    private func row(_ label: LocalizedStringKey, value: String, tone: RowTone = .normal, identifier: String)
        -> some View
    {
        let layout =
            dynamicTypeSize.isAccessibilitySize
            ? AnyLayout(VStackLayout(alignment: .leading, spacing: Design.Space.nudge))
            : AnyLayout(HStackLayout(alignment: .firstTextBaseline, spacing: Design.Space.medium))
        return layout {
            Text(label).font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
            if !dynamicTypeSize.isAccessibilitySize { Spacer(minLength: Design.Space.compact) }
            Text(verbatim: value).font(.yak(.footnote, tone == .warn ? .semibold : .medium))
                .foregroundStyle(tone == .warn ? Color.yakPillWarnText : Color.yakText)
        }
        .fixedSize(horizontal: false, vertical: true)
        .accessibilityElement(children: .combine).accessibilityIdentifier(identifier)
    }
}
