import SwiftUI
import YakKit

/// The window with the whole app. The newest one shows it, and an older one closes.
struct MainWindow: View {
    static let id = "main"

    let model: AppModel
    @State private var window = UUID()
    @Environment(\.dismiss) private var dismiss
    @Environment(\.scenePhase) private var scenePhase

    var body: some View {
        Group {
            if model.mainWindow == window {
                RootView(model: model)
            } else {
                Color.yakBackground.ignoresSafeArea()
            }
        }
        .onAppear { model.mainWindow = window }
        .onChange(of: model.mainWindow) { if model.mainWindow != window { dismiss() } }
        .onChange(of: scenePhase, initial: true) { _, phase in isActive(phase == .active) }
        .onDisappear { isActive(false) }
        .opensWindows(of: model)
    }

    /// An older window that closes says nothing about the one that took its place.
    private func isActive(_ isActive: Bool) {
        if isActive {
            model.activeMainWindow = window
        } else if model.activeMainWindow == window {
            model.activeMainWindow = nil
        }
    }
}

extension View {
    /// Lets the app open its windows from here. Any open window can, because the main one may be closed.
    func opensWindows(of app: AppModel) -> some View { modifier(WindowOpener(app: app)) }
}

private struct WindowOpener: ViewModifier {
    let app: AppModel
    @Environment(\.openWindow) private var openWindow
    @Environment(\.supportsMultipleWindows) private var supportsMultipleWindows

    func body(content: Content) -> some View {
        content.onAppear {
            guard supportsMultipleWindows else { return }
            app.showMainWindow = { openWindow(id: MainWindow.id, value: MainWindow.id) }
            app.showPane = { openWindow(id: PaneWindowScreen.id, value: $0) }
        }
    }
}
