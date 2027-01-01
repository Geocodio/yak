import SwiftUI
import YakKit

struct RootView: View {
    @Bindable var model: AppModel
    @Environment(\.scenePhase) private var scenePhase
    @State private var isLaunched = false

    var body: some View {
        Group {
            switch model.route {
            case .loading: LandPage { EmptyView() }
            case .connect: NavigationStack { ConnectView(model: model) }
            case .yak(let yak):
                if let shell = model.shell {
                    ShellScreen(app: model, model: shell, instance: yak).id(shell.id)
                }
            }
        }
        .overlay {
            if let yak = model.notificationOffer { PairedOffer(model: model, yak: yak).transition(.opacity) }
        }
        .animation(.easeOut(duration: 0.25), value: model.notificationOffer?.id)
        .overlay {
            // The plain color of the launch screen. It fades above every route, so a new route does not cut the fade.
            Color.yakBackground.ignoresSafeArea()
                .opacity(isLaunched ? 0 : 1)
                .allowsHitTesting(false)
                .accessibilityHidden(true)
        }
        .task(id: model.route == .loading) {
            // The first web view holds up the app for a moment, which would stop the fade halfway.
            let wait: Duration = model.route == .loading ? .milliseconds(400) : .milliseconds(50)
            guard (try? await Task.sleep(for: wait)) != nil else { return }
            withAnimation(.easeOut(duration: 0.25)) { isLaunched = true }
        }
        .fullScreenCover(item: $model.over) { over in
            if case .yak(let yak) = model.route {
                OverScreen(app: model, model: over, instance: yak, onClose: { model.over = nil }).yakRootFont()
            }
        }
        .sheet(isPresented: $model.showsSettings) {
            SettingsScreen(app: model).yakRootFont().countsAsOpenSheet(model).linkPairingStatus(model, sheetDepth: 1)
        }
        .sheet(isPresented: $model.showsConnect) {
            ConnectSheet(app: model, sheetDepth: 1, onClose: { model.showsConnect = false })
        }
        .linkPairingStatus(model)
        .yakRootFont()
        .sensoryFeedback(.success, trigger: model.pairingCount)
        .task { await model.start() }
        .onOpenURL { url in Task { await model.open(url) } }
        .onChange(of: scenePhase) { _, phase in
            switch phase {
            case .active: model.mainWindowBecameActive()
            case .background: model.mainWindowResigned()
            default: break
            }
        }
    }
}

/// The pairing screens over a Yak that is already there.
struct ConnectSheet: View {
    let app: AppModel
    let sheetDepth: Int
    let onClose: () -> Void

    var body: some View {
        NavigationStack {
            ConnectView(model: app, onDone: onClose)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) { Button("address.cancel", action: onClose) }
                }
        }
        .yakRootFont()
        .presentationBackground(Color.yakBackground)
        .countsAsOpenSheet(app)
        .linkPairingStatus(app, sheetDepth: sheetDepth)
    }
}
