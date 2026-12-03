import Foundation
import Testing
import YakKit

@testable import Yak

private let instanceURL = URL(string: "https://yak.example.com")!

@MainActor private final class FakeFramePage: WebPageFramePage {
    var redeems: [URLRequest] = []
    var loads: [URL] = []
    var reloads = 0
    var stopLoadings = 0
    var messages: [EmbedAppMessage] = []
    var backs = 0

    func loadRedeem(_ request: URLRequest) { redeems.append(request) }
    func load(_ url: URL) { loads.append(url) }
    func reload() { reloads += 1 }
    func stopLoading() { stopLoadings += 1 }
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
    var instant = ContinuousClock.now

    init(
        area: WebPageArea = .deployments, isOffered: Bool = true, sessions: EmbedSessionBroker? = nil,
        gate: MintGate? = nil
    ) {
        let box = Box()
        model = WebPageFrameModel(
            area: area, isOffered: isOffered, instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { path in
                guard let harness = box.harness else { return .failed(.network) }
                harness.paths.append(path)
                await Task.yield()
                await gate?.wait()
                if !harness.outcomes.isEmpty { return harness.outcomes.removeFirst() }
                return .minted(
                    WebSession(
                        redeemUrl: "https://yak.example.com/app/embed/session", code: "yakweb_abc123",
                        expiresAt: "2026-11-20T10:00:00Z"))
            },
            sessions: sessions, now: { box.harness?.instant ?? ContinuousClock.now },
            sleep: { _ in try await Task.sleep(for: .seconds(3600)) })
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

    /// WebKit does not move the web view when the app cancels the 404: it stays on the page it showed.
    @Test func aGonePageOpenedFromTheListSaysSoAndBackReturnsToTheListWithoutNavigating() async {
        let harness = FrameHarness()
        await harness.openToReady()
        let gone = URL(string: "https://yak.example.com/app/embed/deployments/g0ne0001")!
        harness.model.navigationFailed(.http(404), url: gone)
        #expect(harness.model.presentation == .notFound)
        #expect(harness.model.route == .deployments)
        #expect(harness.model.canReturnToShownPage)
        harness.model.goBack()
        #expect(harness.page.backs == 0)
        #expect(harness.model.presentation == .page)
        #expect(harness.model.route == .deployments)
        // A refused page works the same, and refresh while it is shown loads the shown page again.
        harness.model.navigationFailed(.http(403), url: gone)
        #expect(harness.model.presentation == .refused)
        harness.model.refresh()
        #expect(await TestTimeScale.poll { harness.paths.count == 2 })
    }

    /// The order WebKit uses: the address names the gone page first, then the response is cancelled and the address falls back.
    @Test func theAddressNamingTheGonePageFirstDoesNotChangeThePageShown() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.receive(.pageReady(path: "/app/embed/deployments/a1B2c3D4", title: "Retry failed rows"))
        harness.model.receive(.pageReady(path: "/app/embed/deployments", title: "Deployments"))
        let gone = URL(string: "https://yak.example.com/app/embed/deployments/g0ne0001")!
        harness.model.addressChanged(gone)
        harness.model.navigationFailed(.http(404), url: gone)
        #expect(harness.model.presentation == .notFound)
        #expect(harness.model.route == .deployments)
        #expect(harness.model.detailTitle == nil)
        harness.model.goBack()
        #expect(harness.model.presentation == .page)
        #expect(harness.model.route == .deployments)
        #expect(harness.page.backs == 0)
        harness.model.addressChanged(URL(string: "https://yak.example.com/app/embed/deployments"))
        #expect(harness.model.route == .deployments)
    }

    @Test func aGoneListPageIsAPageTheServerDoesNotHaveAndNothingIsShownToReturnTo() async {
        let harness = FrameHarness()
        harness.model.begin()
        #expect(await harness.waitForRedeems(1))
        harness.model.navigationFailed(.http(404), url: URL(string: "https://yak.example.com/app/embed/deployments")!)
        #expect(harness.model.presentation == .updateNeeded)
        #expect(!harness.model.canReturnToShownPage)
    }

    @Test func aRefreshWhileTheCodeIsBeingMintedDoesNotLoseTheMint() async {
        let gate = MintGate()
        let harness = FrameHarness(gate: gate)
        harness.model.begin()
        #expect(await TestTimeScale.poll { harness.paths.count == 1 })
        harness.model.refresh()
        harness.model.refresh()
        await gate.open()
        #expect(await harness.waitForRedeems(1))
        #expect(harness.paths.count == 1)
        #expect(harness.model.phase == .loading(.redeeming))
    }

    @Test func closingWhileTheCodeIsBeingMintedGivesTheTurnBackAtOnceAndRedeemsNothing() async {
        let broker = EmbedSessionBroker()
        let gate = MintGate()
        let harness = FrameHarness(sessions: broker, gate: gate)
        harness.model.begin()
        #expect(await TestTimeScale.poll { harness.paths.count == 1 })
        // The thread's web view waits for its turn.
        let thread = Task { await broker.takeTurn(seenEpoch: nil) }
        #expect(await TestTimeScale.poll { await broker.waitingCount == 1 })
        harness.model.close()
        guard case .mint(let grant) = await thread.value else {
            Issue.record("the waiting view did not get the turn")
            return
        }
        await broker.finishTurn(token: grant.token, established: false)
        // The mint the closed frame had out answers late: nothing is redeemed.
        await gate.open()
        await harness.model.finishedMinting()
        #expect(harness.page.redeems.isEmpty)
        #expect(harness.page.stopLoadings == 1)
        #expect(harness.model.isClosed)
        harness.model.retry()
        harness.model.refresh()
        #expect(harness.paths.count == 1)
    }

    @Test func aLinkToAThreadNeedsNoTouchButOneThatLeavesTheAppDoes() {
        let model = WebPageFrameModel(
            area: .deployments, isOffered: true, instanceURL: instanceURL, allowsLoopbackHTTP: false,
            mint: { _ in .failed(.network) })
        model.receive(.link(URL(string: "https://yak.example.com/threads/d0e515ef")!))
        #expect(model.pendingRequest?.request == .openThread("d0e515ef"))
        model.receive(.link(URL(string: "https://example.com/docs")!))
        #expect(model.pendingRequest?.request == .openThread("d0e515ef"))
    }

    @Test func theRedeemPostIsAcceptedOnceAndOnlyWhileTheAppHasOnePending() async {
        let harness = FrameHarness()
        #expect(!harness.model.isRedeemPending)
        harness.model.begin()
        #expect(await harness.waitForRedeems(1))
        #expect(harness.model.isRedeemPending)
        // An unrelated commit or failure does not end the pending redeem; the web view's question does.
        harness.model.navigationFailed(.networkError)
        #expect(harness.model.isRedeemPending)
        harness.model.consumeRedeemPending()
        #expect(!harness.model.isRedeemPending)
    }

    @Test func aRetryFromSlowLeavesNoPendingRedeemOfTheOldMint() async {
        let gate = MintGate()
        await gate.open()
        let harness = FrameHarness(gate: gate)
        harness.model.begin()
        #expect(await harness.waitForRedeems(1))
        #expect(harness.model.isRedeemPending)
        // The server holds the redeem back: the frame turns slow, and Retry starts again.
        harness.instant = harness.instant.advanced(by: .seconds(9))
        harness.model.timePassed()
        #expect(harness.model.phase == .slow)
        await gate.close()
        harness.model.retry()
        #expect(await TestTimeScale.poll { harness.paths.count == 2 })
        #expect(!harness.model.isRedeemPending)
        await gate.open()
        #expect(await harness.waitForRedeems(2))
        #expect(harness.model.isRedeemPending)
    }

    @Test func aFrameTheServerWithdrewNeverMintsOrRedeemsAgain() async {
        let harness = FrameHarness()
        await harness.openToReady()
        harness.model.serverStoppedOffering()
        let mints = harness.paths.count
        let redeems = harness.page.redeems.count
        harness.model.connectivityChanged(isOnline: false)
        harness.model.connectivityChanged(isOnline: true)
        harness.model.navigationFailed(.networkError)
        harness.model.connectivityChanged(isOnline: false)
        harness.model.connectivityChanged(isOnline: true)
        await harness.model.finishedMinting()
        #expect(harness.paths.count == mints)
        #expect(harness.page.redeems.count == redeems)
        #expect(harness.model.presentation == .notOffered)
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

@MainActor @Suite struct TurnKeeperTests {
    private func openKeeper(_ broker: EmbedSessionBroker) -> EmbedTurnKeeper { EmbedTurnKeeper(broker: broker) }

    @Test func aTurnIsNotEstablishedUntilTheRedeemCommits() async {
        let broker = EmbedSessionBroker()
        let keeper = openKeeper(broker)
        guard case .mint = await keeper.takeTurn() else {
            Issue.record("no turn")
            return
        }
        keeper.settle(.loading(.minting))
        keeper.settle(.loading(.redeeming))
        // A slow answer to the redeem is still the redeem.
        keeper.settle(.slow)
        #expect(keeper.holdsTurn)
        #expect(keeper.epoch == nil)
        keeper.settle(.ready)
        #expect(!keeper.holdsTurn)
        #expect(keeper.epoch == 1)
        #expect(await TestTimeScale.poll { await broker.epoch == 1 })
    }

    @Test func aStaleTaskThatGivesBackItsTurnLeavesTheNewerTasksTurnAlone() async {
        let broker = EmbedSessionBroker()
        let keeper = openKeeper(broker)
        guard case .mint(let first) = await keeper.takeTurn() else {
            Issue.record("no first turn")
            return
        }
        // A newer task starts: it gives back what is held, then takes its own turn.
        guard case .mint(let second) = await keeper.takeTurn() else {
            Issue.record("no second turn")
            return
        }
        #expect(second.token != first.token)
        // The older task, cancelled late, gives its turn back: the newer turn stays.
        keeper.abandon(first)
        #expect(keeper.holdsTurn)
        let third = Task { await broker.takeTurn(seenEpoch: nil) }
        #expect(await TestTimeScale.poll { await broker.waitingCount == 1 })
        keeper.abandon(second)
        guard case .mint = await third.value else {
            Issue.record("the turn was not given back")
            return
        }
    }

    @Test func aPageFrameGivesTheTurnBackWhenItsRedeemTurnsSlowAndANewerOneWaitsNoLonger() async {
        let broker = EmbedSessionBroker()
        let keeper = EmbedTurnKeeper(broker: broker, releasesWhenSlow: true)
        guard case .mint = await keeper.takeTurn() else {
            Issue.record("no turn")
            return
        }
        let waiting = Task { await broker.takeTurn(seenEpoch: nil) }
        #expect(await TestTimeScale.poll { await broker.waitingCount == 1 })
        keeper.settle(.loading(.redeeming))
        #expect(keeper.holdsTurn)
        keeper.settle(.slow)
        #expect(!keeper.holdsTurn)
        // The session is not counted as established: the redeem has not committed.
        #expect(keeper.epoch == nil)
        guard case .mint = await waiting.value else {
            Issue.record("the turn was not given back")
            return
        }
    }

    @Test func aWaitThatIsCancelledKeepsTheNextTurnAsARenewal() async {
        let broker = EmbedSessionBroker()
        let keeper = openKeeper(broker)
        guard case .mint(let own) = await keeper.takeTurn() else {
            Issue.record("no turn")
            return
        }
        keeper.settle(.ready)
        #expect(await TestTimeScale.poll { await broker.epoch == 1 })
        // Another view makes a newer session; this one's ends; a third view holds the turn while this one waits.
        guard case .mint(let other) = await broker.takeTurn(seenEpoch: nil) else {
            Issue.record("no turn")
            return
        }
        await broker.finishTurn(token: other.token, established: true)
        guard case .mint(let blocker) = await broker.takeTurn(seenEpoch: nil) else {
            Issue.record("no turn")
            return
        }
        _ = own
        keeper.sessionEnded()
        let cancelled = Task { await keeper.takeTurn() }
        #expect(await TestTimeScale.poll { await broker.waitingCount == 1 })
        cancelled.cancel()
        #expect(await cancelled.value == .cancelled)
        await broker.finishTurn(token: blocker.token, established: false)
        // Still a renewal: another view already made the newer session, so nothing is minted.
        #expect(await keeper.takeTurn() == .renewed)
    }

    @Test func aKeeperThatGoesAwayGivesItsTurnBack() async {
        let broker = EmbedSessionBroker()
        var keeper: EmbedTurnKeeper? = openKeeper(broker)
        let turn = await keeper?.takeTurn()
        guard case .mint? = turn else {
            Issue.record("no turn")
            return
        }
        let waiting = Task { await broker.takeTurn(seenEpoch: nil) }
        #expect(await TestTimeScale.poll { await broker.waitingCount == 1 })
        keeper = nil
        guard case .mint = await waiting.value else {
            Issue.record("the turn was held after the keeper went away")
            return
        }
    }
}
