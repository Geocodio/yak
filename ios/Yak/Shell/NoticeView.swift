import SwiftUI
import YakKit

/// Why the page does not show, and what the person can do.
struct NoticeView: View {
    let notice: ShellModel.Notice
    /// How long the whole wait for the next try is, in seconds.
    let retryWait: Int
    let name: String
    /// Where the land of the page below stands, once the notice hands over to it.
    let arrival: LandArrival?
    let isLeaving: Bool
    let onTryAgain: () -> Void
    let onPairAgain: () -> Void
    let onRemove: () -> Void

    @State private var isConfirmingRemoval = false
    @State private var showsWords = false
    @State private var isPassing = false
    @Environment(\.openURL) private var openURL

    private var isTrying: Bool {
        switch notice {
        case .opening, .doesNotAnswer(nil): true
        default: false
        }
    }

    /// The ring runs toward the end of the second that is being counted.
    private var countdown: Double? {
        guard case .doesNotAnswer(let seconds?) = notice, retryWait > 0 else { return nil }
        return Double(seconds - 1) / Double(retryWait)
    }

    /// A page that opens at once shows no words on the way.
    private var hidesWords: Bool { notice == .opening(isSlow: false) && !showsWords }

    var body: some View {
        LandPage(
            isPassing: isTrying && isPassing, isHazy: notice == .offline, countdown: countdown, arrival: arrival,
            isLeaving: isLeaving
        ) {
            VStack(spacing: 22) {
                VStack(spacing: 6) {
                    Text(title).font(.yak(.title2, .bold)).accessibilityAddTraits(.isHeader)
                        .contentTransition(.opacity)
                    if let detail {
                        Text(detail).foregroundStyle(Color.onLandMuted).monospacedDigit()
                            .contentTransition(.numericText(countsDown: true))
                    }
                }
                .multilineTextAlignment(.center)
                VStack(spacing: 10) { actions }
            }
            .opacity(hidesWords ? 0 : 1)
            .accessibilityHidden(hidesWords)
            .animation(.smooth(duration: 0.35), value: notice)
            .animation(.smooth(duration: 0.35), value: hidesWords)
        }
        .background(Color.yakBackground.opacity(isLeaving ? 0 : 1).ignoresSafeArea())
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("shell.notice")
        .sensoryFeedback(.warning, trigger: failure) { _, failure in failure != nil }
        .onChange(of: failure) { _, failure in
            if failure != nil { AccessibilityNotification.Announcement(AttributedString(localized: title)).post() }
        }
        .onChange(of: notice == .opening(isSlow: true)) { _, isSlow in
            if isSlow { AccessibilityNotification.Announcement(AttributedString(localized: "notice.slow")).post() }
        }
        .task(id: isTrying) {
            isPassing = false
            guard isTrying else { return }
            do {
                try await Task.sleep(for: .milliseconds(400))
                isPassing = true
                try await Task.sleep(for: .milliseconds(800))
                showsWords = true
            } catch {}
        }
    }

    /// What went wrong, without the seconds of a wait, so each problem is felt and read once.
    private var failure: ShellModel.Notice? {
        switch notice {
        case .opening: nil
        case .doesNotAnswer: .doesNotAnswer(seconds: nil)
        default: notice
        }
    }

    private var title: LocalizedStringResource {
        switch notice {
        case .opening: "notice.opening \(name)"
        case .doesNotAnswer: "notice.doesNotAnswer \(name)"
        case .offline: "notice.offline"
        case .couldNotSignIn: "notice.couldNotSignIn \(name)"
        case .signedOut: "notice.signedOut \(name)"
        case .yakTooOld: "notice.yakTooOld \(name)"
        case .appTooOld: "notice.appTooOld \(name)"
        case .stopped: "notice.stopped \(name)"
        }
    }

    private var detail: LocalizedStringResource? {
        switch notice {
        case .opening(isSlow: true): "notice.slow"
        case .doesNotAnswer(let seconds?): "notice.tryingIn \(seconds)"
        case .doesNotAnswer(nil): "notice.trying"
        case .offline: "notice.offline.detail \(name)"
        case .yakTooOld: "notice.yakTooOld.detail"
        case .appTooOld: "notice.appTooOld.detail"
        default: nil
        }
    }

    @ViewBuilder private var actions: some View {
        switch notice {
        case .doesNotAnswer(let seconds):
            Button("notice.tryNow", action: onTryAgain).buttonStyle(PrimaryButtonStyle()).disabled(seconds == nil)
        case .opening(isSlow: true), .couldNotSignIn, .stopped, .yakTooOld:
            Button("notice.tryAgain", action: onTryAgain).buttonStyle(PrimaryButtonStyle())
        case .signedOut:
            Button("notice.pairAgain", action: onPairAgain).buttonStyle(PrimaryButtonStyle())
            Button("notice.remove \(name)") { isConfirmingRemoval = true }.buttonStyle(LandButtonStyle())
                .removalConfirmation(name: name, isPresented: $isConfirmingRemoval, onRemove: onRemove)
        case .appTooOld:
            Button("notice.getUpdate") { AppUpdate.open(with: openURL) }.buttonStyle(PrimaryButtonStyle())
        case .opening(isSlow: false), .offline: EmptyView()
        }
    }
}
