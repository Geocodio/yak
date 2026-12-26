import SwiftUI
import UIKit
import YakKit

@main
struct YakApp: App {
    @UIApplicationDelegateAdaptor(PushAppDelegate.self) private var delegate
    @State private var model: AppModel
    /// Of all windows together, because the main one may be closed while a pane's window is open.
    @Environment(\.scenePhase) private var scenePhase

    init() {
        let version = DeviceDescription.appVersion()
        #if os(visionOS)
            let system = "visionOS \(UIDevice.current.systemVersion)"
        #else
            let system = "iOS \(UIDevice.current.systemVersion)"
        #endif
        #if DEBUG
            if let test = TestStart(environment: ProcessInfo.processInfo.environment) {
                let model = test.makeModel(version: version, system: system)
                PushAppDelegate.push = model.push
                _model = State(initialValue: model)
                return
            }
        #endif
        let storage = SharedStorage.open()
        _ = storage?.migrateFromStandardStores()
        let tokens = storage?.tokens ?? KeychainTokenStore(accessGroup: nil)
        let defaults: any KeyValueStore = storage?.defaults ?? UserDefaults.standard
        let instances = InstanceStore(
            defaults: defaults, tokens: tokens, now: { Date() }, build: PushBuild.current())
        let files: any FileStore = storage?.files ?? InMemoryFileStore()
        let model = AppModel(
            instances: instances, tokens: tokens,
            makeClient: { url in
                APIClient(
                    baseURL: url, token: nil, transport: URLSessionTransport(), appVersion: version,
                    systemDescription: system)
            },
            push: PushController(
                instances: instances,
                registrar: PushRegistrar(
                    instances: instances, tokens: tokens,
                    environment: .app(version: version, system: system, files: files))), files: files)
        PushAppDelegate.push = model.push
        _model = State(initialValue: model)
    }

    var body: some Scene {
        // The value makes the system bring the main window to the front instead of opening a second one.
        WindowGroup(id: MainWindow.id, for: String.self) { _ in
            MainWindow(model: model)
        } defaultValue: {
            MainWindow.id
        }
        .backgroundTask(.appRefresh(BackgroundRefresh.identifier)) {
            BackgroundRefresh.schedule()
            await model.refreshYaks()
        }
        .onChange(of: model.network.isOnline) { _, isOnline in model.networkChanged(isOnline: isOnline) }
        .onChange(of: scenePhase) { _, phase in
            switch phase {
            case .active: model.becameActive()
            case .background: model.resigned()
            default: break
            }
        }
        WindowGroup(id: PaneWindowScreen.id, for: PaneWindow.self) { window in
            PaneWindowScreen(app: model, window: window.wrappedValue)
        }
        .defaultSize(width: 1100, height: 780)
        // Links from outside open in the main window.
        .handlesExternalEvents(matching: [])
    }
}
