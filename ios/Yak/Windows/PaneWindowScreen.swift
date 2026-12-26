import SwiftUI
import YakKit

/// A window with one pane of one thread, such as its preview. It stays on that thread, whatever the main window shows.
struct PaneWindowScreen: View {
    static let id = "pane"

    let app: AppModel
    /// Nil when the system opens an empty window.
    let window: PaneWindow?

    @State private var pane: PaneModel?
    @State private var hasStarted = false
    @Environment(\.dismiss) private var dismiss
    @Environment(\.scenePhase) private var scenePhase

    private var yak: Instance? { app.yaks.first { $0.id == window?.yak } }

    var body: some View {
        Group {
            if let yak, let pane {
                PanePage(app: app, pane: pane, yak: yak)
                    .onChange(of: pane.isClosed) { if pane.isClosed { dismiss() } }
                    .onChange(of: app.network.isOnline) { _, isOnline in
                        pane.shell.networkChanged(isOnline: isOnline)
                        pane.over?.networkChanged(isOnline: isOnline)
                    }
                    .onChange(of: scenePhase) { _, phase in phaseChanged(phase, of: pane) }
            } else if hasStarted, yak == nil {
                gone
            } else {
                Color.yakBackground.ignoresSafeArea()
            }
        }
        .yakRootFont()
        .opensWindows(of: app)
        .task(id: yak?.id) {
            await app.start()
            if let window, yak != nil, pane == nil { pane = app.makePane(window) }
            if yak == nil { pane = nil }
            hasStarted = true
        }
    }

    private func phaseChanged(_ phase: ScenePhase, of pane: PaneModel) {
        switch phase {
        case .active:
            pane.shell.appBecameActive()
            pane.over?.appBecameActive()
        case .background:
            pane.shell.appResigned()
            pane.over?.appResigned()
        default: break
        }
    }

    /// The Yak of this window left the device.
    private var gone: some View {
        VStack(spacing: 24) {
            VStack(spacing: 8) {
                Text("pane.gone").font(.yak(.title2, .bold)).accessibilityAddTraits(.isHeader)
                Text("pane.gone.detail").foregroundStyle(Color.yakMuted)
            }
            .multilineTextAlignment(.center)
            Button("pane.close") { dismiss() }.buttonStyle(PrimaryButtonStyle())
        }
        .frame(maxWidth: 320)
        .padding(24)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(Color.yakBackground.ignoresSafeArea())
    }
}

private struct PanePage: View {
    let app: AppModel
    @Bindable var pane: PaneModel
    let yak: Instance

    var body: some View {
        ShellScreen(app: app, model: pane.shell, instance: yak)
            .fullScreenCover(item: $pane.over) { over in
                OverScreen(app: app, model: over, instance: yak, onClose: { pane.over = nil }).yakRootFont()
            }
    }
}
