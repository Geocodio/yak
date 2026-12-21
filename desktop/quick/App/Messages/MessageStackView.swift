import AppKit
import QuickCore
import SwiftUI

/// The messages after Start, one card each (board "Messages after Start"). It draws plain values, so the gallery and the
/// renderer can show every state without a session.
struct MessageStackView: View {
    static let cardWidth: CGFloat = 480
    /// Room around the cards for their shadow; the window is this much larger than the cards on every side.
    static let shadowMargin: CGFloat = 28
    static let spacing: CGFloat = 10

    let messages: [TaskMessage]
    var perform: (TaskMessageAction) -> Void = { _ in }
    var hover: (String, Bool) -> Void = { _, _ in }

    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        VStack(spacing: Self.spacing) {
            ForEach(messages) { message in
                MessageCard(message: message, perform: perform, hover: hover)
                    .transition(.opacity)
            }
        }
        .frame(width: Self.cardWidth)
        .padding(Self.shadowMargin)
        .animation(reduceMotion ? nil : .easeOut(duration: 0.15), value: messages.map(\.id))
    }
}

private struct MessageCard: View {
    let message: TaskMessage
    let perform: (TaskMessageAction) -> Void
    let hover: (String, Bool) -> Void

    var body: some View {
        HStack(spacing: 12) {
            icon
            VStack(alignment: .leading, spacing: 0) {
                Text(verbatim: message.title)
                    .font(.system(size: 13.5, weight: .semibold))
                    .foregroundStyle(Color(nsColor: Theme.quickText))
                if !message.detail.isEmpty {
                    Text(verbatim: message.detail)
                        .font(.system(size: 13.5))
                        .foregroundStyle(Color(nsColor: Theme.quickMuted))
                }
            }
            .lineLimit(2)
            .truncationMode(.tail)
            .fixedSize(horizontal: false, vertical: true)
            .frame(maxWidth: .infinity, alignment: .leading)
            ForEach([message.secondaryAction, message.action].compactMap(\.self), id: \.title) { action in
                Button(action.title) { perform(action) }
                    .buttonStyle(PanelChipStyle())
                    .accessibilityLabel(action.title)
            }
        }
        .padding(EdgeInsets(top: 10, leading: 14, bottom: 10, trailing: 12))
        .frame(minHeight: 60)
        .background(RoundedRectangle(cornerRadius: 16).fill(Color(nsColor: Theme.quickCard)))
        .overlay(RoundedRectangle(cornerRadius: 16).strokeBorder(Color(nsColor: Theme.quickRing), lineWidth: 1))
        .shadow(color: Color(nsColor: Theme.quickShadow), radius: 24, y: 10)
        .background(HoverTracker { hover(message.id, $0) })
        .accessibilityElement(children: .contain)
        .accessibilityLabel(
            Text(verbatim: [message.title, message.detail].filter { !$0.isEmpty }.joined(separator: ". ")))
    }

    @ViewBuilder private var icon: some View {
        switch message.kind {
        case .starting, .sendingFiles:
            badge(fill: Color(nsColor: Theme.quickBadgeFill)) {
                SpinnerArc().foregroundStyle(Color(nsColor: Theme.quickAccentInk))
            }
        case .savedOffline: badge(fill: Color(nsColor: Theme.quickWarningFill)) { symbol("wifi.slash", Theme.warning) }
        case .savedNeedsUpdate:
            badge(fill: Color(nsColor: Theme.quickWarningFill)) { symbol("arrow.down.circle", Theme.warning) }
        case .savedSignedOut: badge(fill: Color(nsColor: Theme.quickWarningFill)) { symbol("key", Theme.warning) }
        case .refused, .uploadFailed:
            badge(fill: Color(nsColor: Theme.quickFailureFill)) { symbol("exclamationmark.triangle", Theme.failure) }
        case .started, .waitingForSetup, .backOnline:
            Image("mascot").resizable().frame(width: 42, height: 42).padding(.horizontal, -5).padding(.vertical, -2)
                .accessibilityHidden(true)
        }
    }

    private func badge<Content: View>(fill: Color, @ViewBuilder content: () -> Content) -> some View {
        content().frame(width: 17, height: 17)
            .frame(width: 32, height: 32)
            .background(RoundedRectangle(cornerRadius: 10).fill(fill))
            .accessibilityHidden(true)
    }

    private func symbol(_ name: String, _ color: Color) -> some View {
        Image(systemName: name).font(.system(size: 15)).foregroundStyle(color)
    }
}

/// Reports the pointer entering and leaving, also while the app is not active: the messages are on screen over other
/// apps, and SwiftUI's own hover waits for an active window.
private struct HoverTracker: NSViewRepresentable {
    let changed: (Bool) -> Void

    func makeNSView(context: Context) -> TrackingView {
        let view = TrackingView()
        view.changed = changed
        return view
    }

    func updateNSView(_ view: TrackingView, context: Context) { view.changed = changed }

    final class TrackingView: NSView {
        var changed: (Bool) -> Void = { _ in }

        override func updateTrackingAreas() {
            super.updateTrackingAreas()
            trackingAreas.forEach(removeTrackingArea)
            addTrackingArea(
                NSTrackingArea(
                    rect: .zero, options: [.mouseEnteredAndExited, .activeAlways, .inVisibleRect], owner: self))
        }

        override func mouseEntered(with event: NSEvent) { changed(true) }
        override func mouseExited(with event: NSEvent) { changed(false) }
        override func hitTest(_ point: NSPoint) -> NSView? { nil }
    }
}
