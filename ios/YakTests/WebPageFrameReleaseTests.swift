import Foundation
import Testing
import WebKit
import YakKit

@testable import Yak

private final class FrameDefaults: KeyValueStore, @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String: Data] = [:]
    func data(forKey key: String) -> Data? { lock.withLock { values[key] } }
    func set(_ value: Data?, forKey key: String) { lock.withLock { values[key] = value } }
}

extension WebKitTests {
    /// A frame that is closed (or whose instance is unpaired or revoked while it is open) must let go of its web view,
    /// or the embed data store is in use and its erase fails.
    @MainActor @Suite struct WebPageFrameReleaseTests {
        private final class Weak {
            weak var model: WebPageFrameModel?
            weak var page: WebPageFramePageView?
        }

        private func openFrame(instance: UUID, defaults: FrameDefaults, into references: Weak) {
            let model = WebPageFrameModel(
                area: .deployments, isOffered: true, instanceURL: URL(string: "https://yak.example.com")!,
                allowsLoopbackHTTP: false, mint: { _ in .failed(.network) })
            let page = WebPageFramePageView(
                model: model, dataStore: PreviewWebData.store(for: instance, purpose: .embed, defaults: defaults),
                version: "1")
            model.attach(page)
            model.begin()
            model.request(.openThread("d0e515ef"))
            references.model = model
            references.page = page
        }

        @Test func aFrameLetsGoOfItsWebViewSoTheEmbedStoreCanBeErasedAfterAnUnpair() async {
            let defaults = FrameDefaults()
            let instance = UUID()
            let references = Weak()
            openFrame(instance: instance, defaults: defaults, into: references)
            #expect(await TestTimeScale.poll { references.model == nil && references.page == nil })
            let erased = await TestTimeScale.poll {
                await PreviewWebData.erase(instanceID: instance, defaults: defaults)
            }
            #expect(erased)
            #expect(defaults.data(forKey: PreviewWebData.pendingKey) == nil)
        }
    }
}
