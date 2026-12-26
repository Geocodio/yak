import SwiftUI
import UIKit
import YakKit

@main
struct YakApp: App {
    @UIApplicationDelegateAdaptor(PushAppDelegate.self) private var delegate
    @State private var model: AppModel

    init() {
        let version = DeviceDescription.appVersion()
        let system = "iOS \(UIDevice.current.systemVersion)"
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
        WindowGroup { RootView(model: model) }
            .backgroundTask(.appRefresh(BackgroundRefresh.identifier)) {
                BackgroundRefresh.schedule()
                await model.refreshYaks()
            }
    }
}
