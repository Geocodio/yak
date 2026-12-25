import SwiftUI
import UIKit
import YakKit

@main
struct YakApp: App {
    @State private var model: AppModel

    init() {
        let version = DeviceDescription.appVersion()
        let system = "iOS \(UIDevice.current.systemVersion)"
        #if DEBUG
            if let test = TestStart(environment: ProcessInfo.processInfo.environment) {
                _model = State(initialValue: test.makeModel(version: version, system: system))
                return
            }
        #endif
        let storage = SharedStorage.open()
        _ = storage?.migrateFromStandardStores()
        let tokens = storage?.tokens ?? KeychainTokenStore(accessGroup: nil)
        let defaults: any KeyValueStore = storage?.defaults ?? UserDefaults.standard
        let instances = InstanceStore(
            defaults: defaults, tokens: tokens, now: { Date() }, build: PushBuild.current())
        _model = State(
            initialValue: AppModel(
                instances: instances, tokens: tokens,
                makeClient: { url in
                    APIClient(
                        baseURL: url, token: nil, transport: URLSessionTransport(), appVersion: version,
                        systemDescription: system)
                }))
    }

    var body: some Scene {
        WindowGroup { RootView(model: model) }
    }
}
