import SwiftUI
import YakKit

extension View {
    /// Covers the whole screen while a scanned or opened pairing link is being paired, and shows why it failed.
    /// A full-screen cover keeps what is under it alive, so typed text and a running sign-in survive a
    /// cancelled link, and the system takes the covered screen out of VoiceOver and the audit tree (hiding
    /// it by modifier does not work on a wide screen). The screen under every sheet presents at depth 0; a sheet
    /// presents at its own depth (1 for a sheet on the screen, 2 for a sheet on that sheet), so only the topmost
    /// one shows the cover.
    func linkPairingStatus(_ model: AppModel, sheetDepth: Int = 0) -> some View {
        fullScreenCover(
            isPresented: Binding(
                get: { model.linkPairing != nil && model.openSheetCount == sheetDepth }, set: { _ in })
        ) {
            LinkPairingOverlay(model: model)
        }
        // The card of the question moves in by itself.
        .transaction(value: model.linkPairing == nil) { $0.disablesAnimations = true }
    }

    /// Counts this view as an open sheet while it is on screen.
    func countsAsOpenSheet(_ model: AppModel) -> some View {
        onAppear { model.openSheetCount += 1 }.onDisappear { model.openSheetCount -= 1 }
    }
}

private struct LinkPairingOverlay: View {
    let model: AppModel
    @State private var showsChecking = false
    @State private var isShown = false
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        // The container stays when there is nothing to show, so the timer below keeps running.
        ZStack(alignment: .bottom) {
            Color.black.opacity(isShown ? 0.45 : 0).ignoresSafeArea().accessibilityHidden(true)
            if let pairingModel = model.linkPairing, isShown { content(pairingModel.state) }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .bottom)
        .accessibilityAddTraits(.isModal)
        .presentationBackground(.clear)
        .onAppear {
            withAnimation(reduceMotion ? .easeOut(duration: 0.15) : .snappy(duration: 0.35)) { isShown = true }
        }
        .animation(reduceMotion ? .easeOut(duration: 0.15) : .snappy(duration: 0.35), value: model.linkPairing?.state)
        .task(id: model.linkPairing?.state) {
            showsChecking = false
            guard model.linkPairing?.state == .checking else { return }
            // Nothing for the first 300 ms, then the progress state.
            do { try await Task.sleep(for: .milliseconds(300)) } catch { return }
            withAnimation(.snappy(duration: 0.35)) { showsChecking = true }
        }
        .sensoryFeedback(.warning, trigger: model.linkPairing?.state) { _, new in
            if case .problem = new { return true }
            return false
        }
    }

    /// A card at the bottom, over the camera or the page. It scrolls when the text is larger than the screen.
    private func card<Content: View>(@ViewBuilder _ content: () -> Content) -> some View {
        ViewThatFits(in: .vertical) {
            VStack(alignment: .leading, spacing: 14, content: content).padding(24)
            ScrollView { VStack(alignment: .leading, spacing: 14, content: content).padding(24) }
        }
        .frame(maxWidth: 520, alignment: .leading)
        .background(Color.yakBackground, in: .rect(cornerRadius: 34, style: .continuous))
        .padding(10)
        .transition(reduceMotion ? .opacity : .move(edge: .bottom).combined(with: .opacity))
    }

    /// The code in a link works once and for two minutes, so sending it again cannot succeed.
    private func oneTimeCodeIsSpent(_ problem: PairingProblem) -> Bool {
        problem == .codeExpired || problem == .codeInvalid || problem == .codeMayBeUsed
    }

    @ViewBuilder
    private func content(_ state: PairingModel.State) -> some View {
        switch state {
        case .problem(let problem):
            PairingProblemView(problem: problem, address: model.linkHost ?? "") {
                if oneTimeCodeIsSpent(problem) {
                    Button("pairLink.scanAgain") { model.scanAgain() }.buttonStyle(PrimaryButtonStyle())
                } else {
                    Button("problem.tryAgain") { Task { await model.retryLinkPairing() } }
                        .buttonStyle(PrimaryButtonStyle())
                }
                Button("common.close") { model.dismissLinkPairing() }.buttonStyle(LandButtonStyle())
            }
            .transition(.opacity)
        case .confirming(let link, let instance, let replaces):
            question(link: link, instance: instance, replaces: replaces, isRedeeming: false)
        case .redeeming(let link, let instance, let replaces):
            question(link: link, instance: instance, replaces: replaces, isRedeeming: true)
        case .checking where showsChecking:
            card {
                HStack(spacing: 10) {
                    ProgressView().accessibilityHidden(true)
                    Text("pairLink.checking").font(.yak(.headline))
                }
                SlowHint { Task { await model.retryLinkPairing() } }
                Button("common.close") { model.dismissLinkPairing() }.buttonStyle(SecondaryButtonStyle())
            }
        default:
            EmptyView()
        }
    }

    /// The question, which stays as it is while the code is redeemed: "Pair" shows its progress and ignores taps,
    /// "Cancel" is disabled, and a slow connection offers to stop waiting.
    private func question(link: PairingLink, instance: InstanceInfo, replaces: Instance?, isRedeeming: Bool)
        -> some View
    {
        let host = link.instance.host() ?? link.instance.absoluteString
        return card {
            Text("pairLink.confirm.title").font(.yak(.title2, .bold)).accessibilityAddTraits(.isHeader)
            YakCard(name: instance.name, url: link.instance, detail: host) {}
            Text("pairLink.confirm.warning").foregroundStyle(Color.yakMuted)
            if replaces != nil { Text("pairLink.confirm.replaces").foregroundStyle(Color.yakMuted) }
            Button {
                Task { await model.confirmLinkPairing() }
            } label: {
                if isRedeeming {
                    HStack(spacing: 10) {
                        ProgressView().tint(Color.yakOnRust).accessibilityHidden(true)
                        Text("pairLink.confirm.pairing")
                    }
                } else {
                    Text("pairLink.confirm.pair")
                }
            }
            .buttonStyle(PrimaryButtonStyle())
            .accessibilityLabel(Text(isRedeeming ? "pairLink.confirm.pairing" : "pairLink.confirm.pairLabel \(host)"))
            Button("pairLink.confirm.cancel") { model.dismissLinkPairing() }
                .buttonStyle(SecondaryButtonStyle())
                .disabled(isRedeeming)
                .accessibilityLabel(Text("pairLink.confirm.cancelLabel"))
            if isRedeeming { SlowHint(actionTitle: "pairLink.giveUp") { model.abandonLinkRedeem() } }
        }
    }
}

/// After a pairing with a Yak that can push, on a phone that iOS has not asked yet.
struct PairedOffer: View {
    let model: AppModel
    let yak: Instance
    @State private var isAsking = false

    var body: some View {
        LandPage {
            VStack(spacing: 22) {
                LandMessage(title: "paired.title \(yak.name)", detail: "paired.detail")
                VStack(spacing: 10) {
                    Button {
                        isAsking = true
                        Task { await model.acceptNotificationOffer() }
                    } label: {
                        Label("settings.notify.turnOn", systemImage: "bell")
                    }
                    .buttonStyle(PrimaryButtonStyle())
                    .disabled(isAsking)
                    Button("paired.later") { model.declineNotificationOffer() }.buttonStyle(LandButtonStyle())
                }
            }
        }
        .accessibilityElement(children: .contain)
        .accessibilityAddTraits(.isModal)
    }
}
