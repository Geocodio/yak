import SwiftUI
import YakKit

/// One screen per pairing problem. The typed address stays visible so nothing is lost.
struct PairingProblemView<Actions: View>: View {
    let problem: PairingProblem
    let address: String
    /// The typed-address flow has no code from a computer, so an expiry there has its own wording.
    var isTypedAddress = false
    @ViewBuilder let actions: Actions
    @Environment(\.openURL) private var openURL

    var body: some View {
        LandPage(isHazy: problem == .unreachable) {
            VStack(spacing: 22) {
                VStack(spacing: 10) {
                    LandMessage(title: LocalizedStringKey(titleKey), detail: LocalizedStringKey(bodyKey))
                    if !address.isEmpty {
                        Text(address)
                            .font(.yak(.subheadline, isMonospaced: true))
                            .lineLimit(1).truncationMode(.middle)
                            .accessibilityLabel(Text("problem.address \(address)"))
                    }
                }
                VStack(spacing: 10) {
                    if problem == .appTooOld {
                        Button("notice.getUpdate") { AppUpdate.open(with: openURL) }.buttonStyle(LandButtonStyle())
                    }
                    actions
                }
            }
        }
        .accessibilityElement(children: .contain)
    }

    private var usesApprovalWording: Bool { isTypedAddress && problem == .codeExpired }
    private var titleKey: String { usesApprovalWording ? "problem.approvalExpired.title" : problem.titleKey }
    private var bodyKey: String { usesApprovalWording ? "problem.approvalExpired.body" : problem.bodyKey }
}
