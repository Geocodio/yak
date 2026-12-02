import Foundation
import Testing
import YakKit

@testable import Yak

private let instanceURL = URL(string: "https://yak.example.com")!

@MainActor private final class FakeFramePage: WebPageFramePage {
    var redeems: [URLRequest] = []
    var loads: [URL] = []
    var messages: [EmbedAppMessage] = []
    var backs = 0

    func loadRedeem(_ request: URLRequest) { redeems.append(request) }
    func load(_ url: URL) { loads.append(url) }
    func deliver(_ message: EmbedAppMessage) { messages.append(message) }
    func goBack() { backs += 1 }
}

@MainActor private final class Box {
    var harness: FrameHarness?
}

@MainActor private final class FrameHarness {
    var paths: [String] = []
    var outcomes: [WebConversationModel.MintOutcome] = []
    var threads: [String] = []
    var links: [URL] = []
    let page = FakeFramePage()
    let model: WebPageFrameModel

    init(area: WebPageArea = .deployments, isOffered: Bool = true) {
        let box = Box()
        model = WebPageFrameModel(
            area: area, isOffered: isOffered, instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { path in
                guard let harness = box.harness else { return .failed(.network) }
                harness.paths.append(path)
                if !harness.outcomes.isEmpty { return harness.outcomes.removeFirst() }
                return .minted(
                    WebSession(
                        redeemUrl: "https://yak.example.com/app/embed/session", code: "yakweb_abc123",
                        expiresAt: "2026-11-20T10:00:00Z"))
            },
            sleep: { _ in try await Task.sleep(for: .seconds(3600)) })
        box.harness = self
        model.openThread = { [unowned self] in threads.append($0) }
        model.openBrowser = { [unowned self] in links.append($0) }
        model.attach(page)
    }

    func waitForRedeems(_ count: Int) async -> Bool { await TestTimeScale.poll { page.redeems.count >= count } }

    func openToReady(_ path: String = "/app/embed/deployments", title: String = "Deployments") async {
        model.begin()
        #expect(await waitForRedeems(page.redeems.count + 1))
        model.navigationCommitted()
        model.receive(.pageReady(path: path, title: title))
    }
}

@MainActor @Suite struct WebPageFrameModelTests {
    @Test func theFirstLoadMintsForTheListPageAndRedeemsOnTheInstancesOwnAddress() async {
        let harness = FrameHarness(area: .prReviews)
        await harness.openToReady("/app/embed/pr-reviews", title: "PR reviews")
        #expect(harness.paths == ["/app/embed/pr-reviews"])
        #expect(harness.page.redeems.first?.url?.absoluteString == "https://yak.example.com/app/embed/session")
        #expect(harness.model.presentation == .page)
    }

    @Test func aPageNotOfferedIsUpdateNeededAndMintsNothing() {
        let harness = FrameHarness(isOffered: false)
        harness.model.begin()
        #expect(harness.model.presentation == .updateNeeded)
        #expect(harness.paths.isEmpty)
    }

    @Test func theHeaderFollowsThePageAndAStepBackFindsTheTitleAgain() async {
        let harness = FrameHarness()
        await harness.openToReady()
        #expect(harness.model.detailTitle == nil)
        harness.model.receive(.pageReady(path: "/app/embed/deployments/a1B2c3D4", title: "Retry failed rows"))
        #expect(harness.model.route == .deployment(id: "a1B2c3D4") && harness.model.detailTitle == "Retry failed rows")
        harness.model.addressChanged(URL(string: "https://yak.example.com/app/embed/deployments"))
        #expect(harness.model.route == .deployments && harness.model.detailTitle == nil)
        harness.model.addressChanged(URL(string: "https://yak.example.com/app/embed/deployments/a1B2c3D4"))
        #expect(harness.model.detailTitle == "Retry failed rows")
        harness.model.addressChanged(URL(string: "https://evil.example.com/app/embed/deployments"))
        #expect(harness.model.route == .deployment(id: "a1B2c3D4"))
    }

    @Test func linksAreCarriedOutByKind() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.open(link: URL(string: "https://yak.example.com/threads/d0e515ef")!)
        harness.model.open(link: URL(string: "https://example.com/docs")!)
        harness.model.open(link: URL(string: "https://yak.example.com/pr-reviews/example/web/2301")!)
        harness.model.open(link: URL(string: "http://example.com/docs")!)
        #expect(harness.threads == ["d0e515ef"])
        #expect(harness.links == [URL(string: "https://example.com/docs")!])
        #expect(harness.page.loads == [URL(string: "https://yak.example.com/app/embed/pr-reviews/example/web/2301")!])
    }

    @Test func anExpiredSessionMintsForThePageTheFrameIsOnAndOnlyOnce() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.receive(.pageReady(path: "/app/embed/deployments/a1B2c3D4", title: "Retry failed rows"))
        harness.model.receive(.authExpired)
        #expect(await TestTimeScale.poll { harness.paths.count == 2 })
        #expect(harness.paths.last == "/app/embed/deployments/a1B2c3D4")
        #expect(await harness.waitForRedeems(2))
        harness.model.navigationCommitted()
        harness.model.receive(.pageReady(path: "/app/embed/deployments/a1B2c3D4", title: "Retry failed rows"))
        harness.model.receive(.authExpired)
        #expect(harness.model.presentation == .signedOut)
        #expect(harness.paths.count == 2)
    }

    @Test func aRefreshAsksAReadyPageToReloadAndLoadsAnUnreadyOneAgain() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.refresh()
        #expect(harness.page.messages == [.refresh])
        harness.model.navigationFailed(.http(500))
        #expect(harness.model.presentation == .couldNotOpen)
        harness.model.refresh()
        #expect(await TestTimeScale.poll { harness.paths.count == 2 })
    }

    @Test func aMintTheServerRefusesIsUpdateNeededAndALostNetworkRecoversByItself() async {
        let refused = FrameHarness()
        refused.outcomes = [.failed(.rejected)]
        refused.model.begin()
        #expect(await TestTimeScale.poll { refused.model.presentation == .updateNeeded })

        let offline = FrameHarness()
        offline.model.connectivityChanged(isOnline: false)
        offline.model.begin()
        #expect(offline.model.presentation == .offline)
        offline.model.connectivityChanged(isOnline: true)
        #expect(await offline.waitForRedeems(1))
    }
}
