import Foundation
import Testing
import YakKit

@testable import Yak

private let instanceURL = URL(string: "https://yak.example.com")!

@MainActor private final class FakeFramePage: WebPageFramePage {
    var redeems: [URLRequest] = []
    var loads: [URL] = []
    var reloads = 0
    var messages: [EmbedAppMessage] = []
    var backs = 0

    func loadRedeem(_ request: URLRequest) { redeems.append(request) }
    func load(_ url: URL) { loads.append(url) }
    func reload() { reloads += 1 }
    func deliver(_ message: EmbedAppMessage) { messages.append(message) }
    func goBack() { backs += 1 }
}

@MainActor private final class Box {
    var harness: FrameHarness?
}

@MainActor private final class FrameHarness {
    var paths: [String] = []
    var outcomes: [WebConversationModel.MintOutcome] = []
    let page = FakeFramePage()
    let model: WebPageFrameModel

    init(area: WebPageArea = .deployments, isOffered: Bool = true, sessions: EmbedSessionBroker? = nil) {
        let box = Box()
        model = WebPageFrameModel(
            area: area, isOffered: isOffered, instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { path in
                guard let harness = box.harness else { return .failed(.network) }
                harness.paths.append(path)
                await Task.yield()
                if !harness.outcomes.isEmpty { return harness.outcomes.removeFirst() }
                return .minted(
                    WebSession(
                        redeemUrl: "https://yak.example.com/app/embed/session", code: "yakweb_abc123",
                        expiresAt: "2026-11-20T10:00:00Z"))
            },
            sessions: sessions, sleep: { _ in try await Task.sleep(for: .seconds(3600)) })
        box.harness = self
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

    @Test func linksAreCarriedOutByKindAndTheViewCarriesOutTheRequests() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.open(link: URL(string: "https://yak.example.com/threads/d0e515ef")!)
        #expect(harness.model.pendingRequest?.request == .openThread("d0e515ef"))
        harness.model.open(link: URL(string: "https://yak.example.com/app/embed/threads/d0e515ef")!)
        #expect(harness.model.pendingRequest?.request == .openThread("d0e515ef"))
        harness.model.open(link: URL(string: "https://example.com/docs")!)
        guard let pending = harness.model.pendingRequest else {
            Issue.record("no request")
            return
        }
        #expect(pending.request == .openBrowser(URL(string: "https://example.com/docs")!))
        harness.model.requestHandled(serial: pending.serial)
        #expect(harness.model.pendingRequest == nil)
        // A page of the two areas, named by its web address, loads through its embed path.
        harness.model.open(link: URL(string: "https://yak.example.com/pr-reviews/example/web/2301")!)
        harness.model.open(link: URL(string: "http://example.com/docs")!)
        #expect(harness.page.loads == [URL(string: "https://yak.example.com/app/embed/pr-reviews/example/web/2301")!])
        #expect(harness.model.pendingRequest == nil)
    }

    @Test func aLinkMessageNeedsATouchJustBeforeIt() async {
        var instant = ContinuousClock.now
        let page = FakeFramePage()
        let model = WebPageFrameModel(
            area: .deployments, isOffered: true, instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { _ in .failed(.network) }, now: { instant })
        model.attach(page)
        let link = EmbedPageMessage.link(URL(string: "https://example.com/docs")!)
        model.receive(link)
        #expect(model.pendingRequest == nil)
        model.touched()
        model.receive(link)
        #expect(model.pendingRequest?.request == .openBrowser(URL(string: "https://example.com/docs")!))
        // One touch opens one request, and a touch that is old does not count.
        model.requestHandled(serial: model.pendingRequest?.serial ?? 0)
        model.receive(link)
        #expect(model.pendingRequest == nil)
        model.touched()
        instant = instant.advanced(by: .seconds(5))
        model.receive(link)
        #expect(model.pendingRequest == nil)
    }

    @Test func aGonePageTheFrameWasSentToDoesNotStickWhenTheShownPageIsReturnedTo() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.receive(.pageReady(path: "/app/embed/deployments/a1B2c3D4", title: "Retry failed rows"))
        harness.model.navigationFailed(.http(404))
        #expect(harness.model.presentation == .notFound)
        harness.model.goBack()
        #expect(harness.page.backs == 1)
        harness.model.addressChanged(URL(string: "https://yak.example.com/app/embed/deployments"))
        #expect(harness.model.presentation == .page)
        #expect(harness.model.route == .deployments)
        // The refresh of a page that stayed failed loads it again.
        harness.model.navigationFailed(.http(403))
        #expect(harness.model.presentation == .refused)
        harness.model.refresh()
        #expect(await TestTimeScale.poll { harness.paths.count == 2 })
    }

    @Test func aFrameThatTheServerStoppedOfferingSaysSoAndLoadsNothingMore() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.serverStoppedOffering()
        #expect(harness.model.presentation == .notOffered)
        harness.model.retry()
        harness.model.refresh()
        #expect(harness.paths.count == 1)
    }

    @Test func twoViewsOfOneInstanceWithOneExpiryMintOnceAndBothRecover() async {
        let broker = EmbedSessionBroker()
        let first = FrameHarness(area: .deployments, sessions: broker)
        let second = FrameHarness(area: .prReviews, sessions: broker)
        await first.openToReady()
        await second.openToReady("/app/embed/pr-reviews", title: "PR reviews")
        let mintsBefore = first.paths.count + second.paths.count
        // Another view's redeem ended both sessions, and both pages notice.
        first.model.receive(.authExpired)
        second.model.receive(.authExpired)
        #expect(
            await TestTimeScale.poll {
                first.page.redeems.count + second.page.redeems.count + first.page.reloads + second.page.reloads >= 4
            })
        let mintsAfter = first.paths.count + second.paths.count
        #expect(mintsAfter - mintsBefore == 1)
        #expect(first.page.redeems.count + second.page.redeems.count == 3)
        #expect(first.page.reloads + second.page.reloads == 1)
        // The view that reloaded recovers when its page says ready, and the one that redeemed when its own does.
        for harness in [first, second] {
            harness.model.navigationCommitted()
            harness.model.receive(.pageReady(path: harness.model.route.path, title: "t"))
            #expect(harness.model.presentation == .page)
        }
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

@MainActor private final class FakeThreadPage: WebConversationPage {
    var redeems = 0
    var reloads = 0
    func loadRedeem(_ request: URLRequest) { redeems += 1 }
    func reload() { reloads += 1 }
    func deliver(_ message: EmbedAppMessage) {}
    func quickLook(url: URL, name: String) {}
    func setHidden(_ isHidden: Bool) {}
    func pauseMedia() {}
    func captureArchive(_ completion: @escaping @MainActor (Data?) -> Void) { completion(nil) }
}

@MainActor @Suite struct ThreadSessionSharingTests {
    /// The thread's web view and a page frame share one session: when the frame's redeem ended the thread's session,
    /// the thread's page loads again with the new one and mints nothing.
    @Test func aThreadWhoseSessionAnotherViewRenewedLoadsAgainWithoutMinting() async {
        let broker = EmbedSessionBroker()
        let page = FakeThreadPage()
        final class Count: @unchecked Sendable { var mints = 0 }
        let count = Count()
        let model = WebConversationModel(
            instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { _ in
                count.mints += 1
                return .minted(
                    WebSession(
                        redeemUrl: "https://yak.example.com/app/embed/session", code: "yakweb_abc123",
                        expiresAt: "2026-11-20T10:00:00Z"))
            }, sessions: broker)
        model.attach(page)
        model.configure(supportsEmbeddedThread: true)
        model.show(thread: "d0e515ef")
        #expect(await TestTimeScale.poll { page.redeems == 1 })
        model.navigationCommitted()
        model.receive(.ready(threadID: "d0e515ef", path: "/app/embed/threads/d0e515ef", latestSequence: 1, title: "t"))
        // Another view of the instance makes a newer session.
        guard case .mint(let grant) = await broker.takeTurn(seenEpoch: nil) else {
            Issue.record("no turn")
            return
        }
        await broker.finishTurn(token: grant.token, established: true)
        model.receive(.authExpired)
        #expect(await TestTimeScale.poll { page.reloads == 1 })
        #expect(count.mints == 1)
        #expect(page.redeems == 1)
        model.navigationCommitted()
        model.receive(.ready(threadID: "d0e515ef", path: "/app/embed/threads/d0e515ef", latestSequence: 2, title: "t"))
        #expect(model.phase == .ready)
    }
}
