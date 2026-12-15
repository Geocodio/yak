import QuickCore
import SwiftUI

/// The one line between the text and the buttons. A notice that the app solves alone is plain muted text; one that
/// needs the person is on a tinted background and may carry one button.
struct NoticeLine: View {
    let notice: PanelNotice
    let focus: FocusState<PanelFocus?>.Binding
    let ui: PanelUIState

    private var isFailure: Bool { notice == .notSaved }

    private var ink: Color {
        guard notice.isProblem else { return Color(nsColor: Theme.quickMuted) }
        return isFailure ? Theme.failure : Theme.warning
    }

    var body: some View {
        HStack(spacing: 9) {
            icon.frame(width: 16, height: 16)
            Text(verbatim: notice.text)
                .font(.system(size: 13.5))
                .lineSpacing(2)
                .foregroundStyle(notice.isProblem ? Color(nsColor: Theme.quickText) : Color(nsColor: Theme.quickMuted))
                .frame(maxWidth: .infinity, alignment: .leading)
            if notice.isProblem, let action = notice.action, let title = Self.title(of: action) {
                Button(title) {
                    ui.onNoticeAction(action)
                    ui.focusText()
                }
                .buttonStyle(PanelChipStyle())
                .panelFocus(.notice, in: focus, ui: ui, action: { ui.onNoticeAction(action) })
            }
        }
        .padding(
            notice.isProblem
                ? EdgeInsets(top: 9, leading: 12, bottom: 9, trailing: 9)
                : EdgeInsets(top: 4, leading: 6, bottom: 4, trailing: 6)
        )
        .background {
            if notice.isProblem {
                RoundedRectangle(cornerRadius: 10)
                    .fill(Color(nsColor: isFailure ? Theme.quickFailureFill : Theme.quickWarningFill))
            }
        }
        .padding(.horizontal, 12)
        .padding(.top, 2)
        .padding(.bottom, 10)
        .accessibilityElement(children: .contain)
        .onAppear { announce() }
        .onChange(of: notice.text) { announce() }
    }

    @ViewBuilder private var icon: some View {
        switch notice {
        case .stillLoading: SpinnerArc().foregroundStyle(ink)
        case .offline, .noLists: symbol("wifi.slash")
        case .notAnswering, .noListsNotAnswering: symbol("clock")
        case .signedOut: symbol("key")
        default: symbol("exclamationmark.triangle")
        }
    }

    private func symbol(_ name: String) -> some View {
        Image(systemName: name).font(.system(size: 15)).foregroundStyle(ink).accessibilityHidden(true)
    }

    private func announce() {
        guard ui.isVisible else { return }
        AccessibilityNotification.Announcement(notice.text).post()
    }

    static func title(of action: PanelAction) -> LocalizedStringKey? {
        switch action {
        case .pick: "Pick"
        case .signIn: "Sign in"
        case .tryAgain: "Try again"
        case .checkAgain: "Check again"
        case .copyText: "Copy text"
        case .updateApp: "Update and restart"
        }
    }
}
