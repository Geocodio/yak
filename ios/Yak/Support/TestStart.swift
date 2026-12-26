#if DEBUG
    import Foundation
    import YakKit

    /// Starts the app with Yaks that are paired already and kept in memory only, for the UI tests and a server on this
    /// Mac: `YAK_TEST_YAKS` holds one `name|address|token` for each Yak, with a line break between them. An empty value
    /// starts the app with no Yak. Pairing takes only https addresses, so the server at `YAK_TEST_SERVER` answers the
    /// API of `https://yak.test`.
    struct TestStart {
        private let yaks: [(name: String, url: URL, token: String)]
        private let server: URL?

        init?(environment: [String: String]) {
            guard let list = environment["YAK_TEST_YAKS"] else { return nil }
            server = environment["YAK_TEST_SERVER"].flatMap(URL.init(string:))
            yaks = list.split(separator: "\n").compactMap { line in
                let parts = line.split(separator: "|", omittingEmptySubsequences: false).map(String.init)
                guard parts.count == 3, let url = URL(string: parts[1]) else { return nil }
                return (parts[0], url, parts[2])
            }
        }

        @MainActor
        func makeModel(version: String, system: String) -> AppModel {
            let tokens = InMemoryTokenStore()
            let suite = "yak.test"
            UserDefaults.standard.removePersistentDomain(forName: suite)
            let instances = InstanceStore(
                defaults: UserDefaults(suiteName: suite) ?? .standard, tokens: tokens, now: { Date() })
            let yaks = yaks
            let server = server
            let files = InMemoryFileStore()
            return AppModel(
                instances: instances, tokens: tokens,
                makeClient: { url in
                    APIClient(
                        baseURL: url.host() == "yak.test" ? server ?? url : url, token: nil,
                        transport: URLSessionTransport(), appVersion: version,
                        systemDescription: system)
                },
                push: PushController(
                    instances: instances,
                    registrar: PushRegistrar(
                        instances: instances, tokens: tokens,
                        environment: .app(version: version, system: system, files: files))),
                files: files,
                prepare: {
                    for yak in yaks.reversed() {
                        _ = try? await instances.add(url: yak.url, name: yak.name, userName: "Test", token: yak.token)
                    }
                })
        }
    }
#endif
