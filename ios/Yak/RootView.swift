import SwiftUI
import YakKit

struct RootView: View {
    @Bindable var model: AppModel
    @Environment(\.scenePhase) private var scenePhase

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
            // Above every route, so a new route does not cut the fade.
            LaunchFade().ignoresSafeArea().allowsHitTesting(false).accessibilityHidden(true)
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

/// The plain color of the launch screen, which fades from the first frame. Making the first web view holds up the app for
/// a moment. Core Animation runs outside the app, so that does not stop the fade.
private struct LaunchFade: UIViewRepresentable {
    func makeUIView(context: Context) -> UIView { FadingView() }
    func updateUIView(_ view: UIView, context: Context) {}

    private final class FadingView: UIView {
        /// iOS can build the window twice while the app opens. The second one goes on with the same fade.
        private static let start = CACurrentMediaTime()

        override func didMoveToWindow() {
            super.didMoveToWindow()
            guard window != nil, layer.opacity == 1 else { return }
            backgroundColor = UIColor(Color.yakBackground)
            let fade = CABasicAnimation(keyPath: "opacity")
            fade.fromValue = 1
            fade.beginTime = layer.convertTime(Self.start, from: nil)
            fade.duration = 0.3
            fade.timingFunction = CAMediaTimingFunction(name: .easeOut)
            layer.add(fade, forKey: "fade")
            layer.opacity = 0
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
