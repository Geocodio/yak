import SwiftUI
import YakKit

struct RootView: View {
    @Bindable var model: AppModel
    @Environment(\.scenePhase) private var scenePhase

    var body: some View {
        Group {
            switch model.route {
            case .loading: Color.yakBackground.ignoresSafeArea()
            case .connect: NavigationStack { ConnectView(model: model) }
            case .yak(let yak):
                if let shell = model.shell {
                    ShellScreen(app: model, model: shell, instance: yak).id(shell.id)
                }
            }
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
        .onChange(of: model.network.isOnline) { _, isOnline in model.networkChanged(isOnline: isOnline) }
        .onChange(of: scenePhase, initial: true) { _, phase in model.isMainWindowActive = phase == .active }
        .onDisappear { model.isMainWindowActive = false }
        .onChange(of: scenePhase) { _, phase in
            switch phase {
            case .active: model.becameActive()
            case .background: model.resigned()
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
