import SwiftUI
import YakKit

/// The context ring at the end of the message field: how full the model's context is, the percent beside it (a bare
/// ring reads as a spinner) and, once nearly full, a word. A tap opens the sheet with the web popover's rows and the
/// step limit.
struct ContextRingView: View {
    let thread: ThreadModel
    let ring: ContextRing
    @State private var isSheetOpen = false

    var body: some View {
        Button {
            isSheetOpen = true
        } label: {
            HStack(spacing: Design.Space.tight) {
                RingShape(fraction: ring.fraction, tone: ring.tone)
                caption
            }
            .padding(.horizontal, Design.Space.small)
            .frame(minWidth: Design.Size.control, minHeight: Design.Size.control)
            .contentShape(.rect)
        }
        .buttonStyle(.plain)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(spokenLabel)
        .accessibilityHint(Text("context.ring.hint"))
        .accessibilityAddTraits(.isButton)
        .accessibilityIdentifier("composer.context")
        .sheet(isPresented: $isSheetOpen) {
            ContextSheetView(thread: thread)
                .shortSheetDetents()
                .presentationDragIndicator(.visible)
                .presentationBackground(Color.yakBackground)
        }
    }

    @ViewBuilder private var caption: some View {
        let color = ring.tone == .normal ? Color.yakMuted : Color.yakPillWarnText
        Group {
            switch ring.caption {
            case .percent(let percent):
                Text(verbatim: "\(percent)%").font(.yak(.caption2, ring.tone == .normal ? .medium : .semibold))
            case .nearlyFull: Text("context.ring.nearlyFull").font(.yak(.caption2, .semibold))
            case .full: Text("context.ring.full").font(.yak(.caption2, .semibold))
            }
        }
        .foregroundStyle(color).lineLimit(1).fixedSize(horizontal: true, vertical: true)
        .accessibilityIdentifier("composer.context.caption")
    }

    private var spokenLabel: Text {
        if ring.isFromSteps { return Text("context.ring.spoken.steps \(ring.percent)") }
        switch ring.caption {
        case .percent(let percent): return Text("context.ring.spoken \(percent)")
        case .nearlyFull: return Text("context.ring.spoken.nearly")
        case .full: return Text("context.ring.spoken.full")
        }
    }
}

/// The ring: a track and an arc that starts at the top. The arc follows the fraction with the content motion, which
/// Reduce Motion turns into a cross-fade and test mode into none.
private struct RingShape: View {
    let fraction: Double
    let tone: ContextRing.Tone

    var body: some View {
        let color = tone == .normal ? Color.yakMuted : Color.yakWarningDot
        ZStack {
            Circle().stroke(color.opacity(Design.ringTrackOpacity), lineWidth: Design.Size.contextRingLine)
            Circle().trim(from: 0, to: fraction)
                .stroke(color, style: StrokeStyle(lineWidth: Design.Size.contextRingLine, lineCap: .round))
                .rotationEffect(.degrees(-90))
        }
        .frame(width: Design.Size.contextRing, height: Design.Size.contextRing)
        .motion(Motion.content, value: fraction)
        .accessibilityHidden(true)
    }
}
