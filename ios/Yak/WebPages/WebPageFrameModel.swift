import Foundation
import Observation
import YakKit

#if canImport(os)
    import os
#endif

/// The web view of a page frame, as far as the model needs it.
@MainActor protocol WebPageFramePage: AnyObject {
    /// Loads the POST that redeems a code; the server answers with a redirect to the page.
    func loadRedeem(_ request: URLRequest)
    /// Loads an `/app/embed/` page of the two areas with a GET in the same web view.
    func load(_ url: URL)
    /// Loads the page the web view is on again, with the session its cookies hold.
    func reload()
    /// Stops whatever the web view is loading.
    func stopLoading()
    func deliver(_ message: EmbedAppMessage)
    /// One step back in the frame's own history.
    func goBack()
}

/// One Deployments or PR reviews page of an instance, shown in the app's own frame: the same hand-off and bridge as the
/// thread's conversation, driven by the page mode of `WebConversationMachine`. Nothing of these pages is saved for
/// offline reading, so a lost network is a state the person can retry, and the page loads again by itself when the
/// connection returns.
///
/// The model holds no closure of the screen that shows it: what the page asks for (a thread, the browser sheet) is a
/// value in `pendingRequest` that the view carries out. A model that kept the shell alive through a closure would keep
/// its web view, and the web view keeps the embed data store from being erased.
@MainActor @Observable
final class WebPageFrameModel {
    enum Request: Equatable {
        case openThread(String)
        case openBrowser(URL)
    }

    struct PendingRequest: Equatable {
        let serial: Int
        let request: Request
    }

    let area: WebPageArea
    /// The page the web view shows now; it follows the page's own `ready` and the web view's address.
    private(set) var route: WebPageRoute
    private(set) var machine: WebConversationMachine
    private(set) var canGoBack = false
    private(set) var isOnline = true
    /// The server stopped offering the page while the frame was open.
    private(set) var isWithdrawn = false
    /// The frame was closed: it loads and redeems nothing more.
    private(set) var isClosed = false
    private(set) var pendingRequest: PendingRequest?
    let instanceURL: URL
    let policy: EmbedNavigationPolicy

    @ObservationIgnored private(set) var page: (any WebPageFramePage)?
    @ObservationIgnored private let allowsLoopbackHTTP: Bool
    @ObservationIgnored private let mint: WebConversationModel.Mint
    @ObservationIgnored private let isOffered: Bool
    @ObservationIgnored private let timing: WebConversationMachine.Timing
    @ObservationIgnored private let turns: EmbedTurnKeeper
    @ObservationIgnored private let now: () -> WebConversationInstant
    @ObservationIgnored private let sleep: @Sendable (Duration) async throws -> Void
    @ObservationIgnored private var tickTask: Task<Void, Never>?
    @ObservationIgnored private var mintTask: Task<Void, Never>?
    @ObservationIgnored private var redeemRequest: URLRequest?
    @ObservationIgnored private var lastProcessEndAt: WebConversationInstant?
    @ObservationIgnored private var hasBegun = false
    @ObservationIgnored private var requestSerial = 0
    /// A redeem the app started is loading; a redeem POST that no request of the app asked for is refused.
    @ObservationIgnored private(set) var isRedeemPending = false
    /// The page the web view shows has said ready at least once, so there is a page to return to.
    @ObservationIgnored private var hasShownPage = false
    /// The route of the last `ready` of the page: the page shown, whatever address WebKit names while it loads another.
    @ObservationIgnored private var lastReadyRoute: WebPageRoute?
    /// The page a failed navigation (404 or 403) was for. The web view stays on the page that was shown, because the
    /// app cancels that response.
    @ObservationIgnored private var failedRoute: WebPageRoute?
    /// A `link` message of the page counts only right after a touch of the person: script in a page can post one on a timer.
    @ObservationIgnored private var touches = RecentTouchGate()
    /// The titles the pages gave, by route, so a step back in the frame's history finds its title again.
    @ObservationIgnored private var titles: [WebPageRoute: String] = [:]

    init(
        area: WebPageArea, isOffered: Bool, instanceURL: URL, allowsLoopbackHTTP: Bool,
        mint: @escaping WebConversationModel.Mint, sessions: EmbedSessionBroker? = nil,
        timing: WebConversationMachine.Timing = .init(),
        now: @escaping () -> WebConversationInstant = { ContinuousClock.now },
        sleep: @escaping @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }
    ) {
        self.area = area
        self.isOffered = isOffered
        self.instanceURL = instanceURL
        self.allowsLoopbackHTTP = allowsLoopbackHTTP
        self.mint = mint
        self.timing = timing
        self.now = now
        self.sleep = sleep
        turns = EmbedTurnKeeper(broker: sessions, releasesWhenSlow: true)
        route = area.listRoute
        policy = EmbedNavigationPolicy(instanceURL: instanceURL, allowsLoopbackHTTP: allowsLoopbackHTTP)
        machine = WebConversationMachine(page: isOffered, timing: timing)
    }

    /// A model that mints through the session's web-session endpoint.
    convenience init(session: InstanceSession, area: WebPageArea, isOffered: Bool) {
        var timing = WebConversationMachine.Timing()
        #if DEBUG
            if let failAfter = TestMode.pageFailAfter() { timing.failAfter = failAfter }
        #endif
        self.init(
            area: area, isOffered: isOffered,
            instanceURL: session.instance.url, allowsLoopbackHTTP: session.allowsLoopbackHTTP,
            mint: { [weak session] path in
                guard let session else { return .failed(.network) }
                do throws(APIFailure) {
                    guard let minted = try await session.webSession(path: path) else { return .failed(.network) }
                    return .minted(minted)
                } catch {
                    return .failed(WebConversationModel.mintFailure(of: error))
                }
            }, sessions: session.embedSessions, timing: timing)
    }

    // MARK: What the frame draws

    var phase: WebConversationMachine.Phase { machine.phase }

    var presentation: WebPageFramePresentation {
        if isWithdrawn { return .notOffered }
        let isFailedForAnotherPage = machine.phase == .failed(.notFound) || machine.phase == .failed(.forbidden)
        let answered = isFailedForAnotherPage ? (failedRoute ?? route) : route
        return .make(phase: machine.phase, isOnline: isOnline, isList: answered.isList)
    }

    /// The title the header shows: the area's name on a list page, the page's own title on a page inside it.
    var detailTitle: String? { route.isList ? nil : titles[route] }

    /// The same page on the web, for the browser sheet.
    var webURL: URL? {
        let url = instanceURL.appending(path: route.webPath)
        // Plain http is only the test server on this device, and only in the Debug test mode.
        return WebLinkRule.safeURL(url.absoluteString) ?? (allowsLoopbackHTTP ? url : nil)
    }

    // MARK: Loading

    /// Starts the first load; later calls do nothing.
    func begin() {
        guard !hasBegun, !isWithdrawn, !isClosed else { return }
        hasBegun = true
        apply(.begin)
    }

    func attach(_ page: any WebPageFramePage) {
        self.page = page
        if machine.phase == .loading(.redeeming) { redeem() }
    }

    /// The frame is closed: its work stops, its turn at the shared session is given back, and nothing is redeemed in its
    /// web view any more.
    func close() {
        guard !isClosed else { return }
        isClosed = true
        isRedeemPending = false
        mintTask?.cancel()
        tickTask?.cancel()
        turns.abandonAll()
        page?.stopLoading()
        page = nil
    }

    /// The server stopped offering the page: the frame says so and loads nothing more.
    func serverStoppedOffering() {
        guard !isWithdrawn else { return }
        isWithdrawn = true
        mintTask?.cancel()
        tickTask?.cancel()
        turns.abandonAll()
    }

    /// Retry: a new session and a new load of the page the person is on. The machine keeps its record of earlier
    /// re-mints, so Retry cannot start a loop of them.
    func retry() {
        guard !isWithdrawn, !isClosed, machine.phase != .unsupported else { return }
        hasBegun = true
        failedRoute = nil
        // The machine says when a new mint replaces the one in flight; a refresh while one is under way changes nothing.
        apply(.retry)
    }

    /// The page reloads its data in place; a page that is not ready loads again instead.
    func refresh() {
        if machine.phase == .ready {
            page?.deliver(.refresh)
        } else {
            retry()
        }
    }

    /// Whether the last navigation the frame was sent to was gone or refused while the page before it is still shown.
    var canReturnToShownPage: Bool {
        hasShownPage && (machine.phase == .failed(.notFound) || machine.phase == .failed(.forbidden))
    }

    /// Back from the answer for a page that is gone: the web view never left the page it shows, so nothing navigates.
    func returnToShownPage() {
        guard canReturnToShownPage else { return }
        failedRoute = nil
        apply(.page(.pageReady(path: route.path, title: titles[route] ?? "")))
    }

    /// One step back in the frame's history, or back to the page that is still shown after a failed navigation.
    func goBack() {
        if canReturnToShownPage {
            returnToShownPage()
        } else {
            page?.goBack()
        }
    }

    func timePassed() { apply(.tick) }

    /// Waits until the mint task that is out has ended. Tests use it to know that nothing is left to happen.
    func finishedMinting() async { await mintTask?.value }

    private func apply(_ event: WebConversationMachine.Event) {
        guard !isClosed, !isWithdrawn else { return }
        switch event {
        case .navigation(.http(401)), .page(.authExpired): turns.sessionEnded()
        default: break
        }
        for effect in machine.handle(event, at: now()) {
            switch effect {
            case .mint: startMint()
            case .redeem: redeem()
            case .reload: page?.reload()
            }
        }
        turns.settle(machine.phase)
        scheduleTick()
    }

    private func startMint() {
        mintTask?.cancel()
        failedRoute = nil
        // A redeem of an earlier mint that the web view has not asked about yet is not wanted any more.
        isRedeemPending = false
        guard isOnline else { return apply(.mintFailed(.network)) }
        let path = route.path
        mintTask = Task { [weak self] in
            guard let self else { return }
            let turn = await turns.takeTurn()
            guard case .mint(let grant) = turn else {
                guard turn == .renewed, !Task.isCancelled, !isClosed else { return }
                return apply(.mintSkipped)
            }
            guard !Task.isCancelled, !isClosed else { return turns.abandon(grant) }
            apply(.turnGranted)
            let result = await mint(path)
            guard !Task.isCancelled, !isClosed else { return turns.abandon(grant) }
            switch result {
            case .failed(let failure): apply(.mintFailed(failure))
            case .minted(let session):
                // The code is checked before the machine hears of it: a refused one is a refused mint.
                guard
                    let request = EmbedRedeem.redeemRequest(
                        for: session, instanceURL: instanceURL, allowsLoopbackHTTP: allowsLoopbackHTTP)
                else { return apply(.mintFailed(.rejected)) }
                redeemRequest = request
                apply(.mintSucceeded)
            }
        }
    }

    private func redeem() {
        guard !isClosed, let request = redeemRequest, let page else { return }
        redeemRequest = nil
        isRedeemPending = true
        page.loadRedeem(request)
    }

    private func scheduleTick() {
        tickTask?.cancel()
        tickTask = nil
        guard let deadline = machine.nextDeadline else { return }
        let wait = max(.zero, now().duration(to: deadline))
        tickTask = Task { [weak self, sleep] in
            do { try await sleep(wait) } catch { return }
            guard !Task.isCancelled else { return }
            self?.timePassed()
        }
    }

    // MARK: From the web view

    func navigationCommitted() { apply(.navigation(.committed)) }

    /// The web view asked whether its redeem POST may load: the one the app started is answered once.
    func consumeRedeemPending() { isRedeemPending = false }

    /// A navigation of the main frame failed. `url` is what the answer was for, when the web view knows it.
    func navigationFailed(_ outcome: WebConversationMachine.NavigationOutcome, url: URL? = nil) {
        if case .http(let status) = outcome, status == 404 || status == 403, let url {
            failedRoute = WebPageRoute.route(for: url, policy: policy)
            // WebKit names the page of the cancelled navigation as the address first: the page shown is the last that said ready.
            if let failedRoute, route == failedRoute, let lastReadyRoute { route = lastReadyRoute }
        }
        apply(.navigation(outcome))
    }

    /// The web view's address changed, by the page's own navigation or by a step back.
    func addressChanged(_ url: URL?) {
        guard let url, let changed = WebPageRoute.route(for: url, policy: policy) else { return }
        // WebKit names the page of a navigation the app cancels (a 404) as the address until it falls back: that address
        // is not the page shown.
        if changed == failedRoute, canReturnToShownPage { return }
        route = changed
    }

    func backStateChanged(canGoBack: Bool) {
        if self.canGoBack != canGoBack { self.canGoBack = canGoBack }
    }

    /// A finger went down on the page.
    func touched() { touches.touched(at: now()) }

    func pageProcessEnded() {
        let at = now()
        let previous = lastProcessEndAt
        lastProcessEndAt = at
        if let previous, previous.duration(to: at) < timing.reMintInterval {
            mintTask?.cancel()
            apply(.pageCrashLoop)
        } else {
            machine = WebConversationMachine(page: isOffered, timing: timing)
            mintTask?.cancel()
            apply(.begin)
        }
    }

    func connectivityChanged(isOnline: Bool) {
        guard self.isOnline != isOnline else { return }
        self.isOnline = isOnline
        if machine.phase == .ready { page?.deliver(.connectivity(isOnline: isOnline)) }
        apply(.connectivity(isOnline: isOnline))
    }

    func receive(_ message: EmbedPageMessage) {
        switch message {
        case .pageReady(let path, let title):
            if let readyRoute = WebPageRoute(path: path) {
                route = readyRoute
                titles[readyRoute] = title
            }
            hasShownPage = true
            lastReadyRoute = WebPageRoute(path: path)
            failedRoute = nil
            apply(.page(message))
        case .link(let url): open(link: url, isFromPage: true)
        case .authExpired, .error: apply(.page(message))
        default: break
        }
    }

    /// A link the page or a tap named: a thread opens natively, a page of the two areas stays in the frame, and an
    /// outside address that passed the link rule opens in the browser sheet.
    /// An address that leaves the app, from a message of the page, needs a touch just before it: script in a page can
    /// post one on a timer. A thread and a page of the two areas stay inside the app, so a link to them needs none (a
    /// VoiceOver activation or a key press has no touch).
    func open(link url: URL, isFromPage: Bool = false) {
        switch WebPageLink.decide(url, policy: policy) {
        case .openThread(let id): request(.openThread(id))
        case .samePage(let target): open(route: target)
        case .openBrowser(let link):
            if isFromPage, !touches.takesAction(at: now()) {
                return Self.log("A page link without a touch was ignored")
            }
            request(.openBrowser(link))
        case .refuse: Self.log("A page link was refused")
        }
    }

    /// Opens a page of the two areas in the frame, always through its embed path.
    func open(route target: WebPageRoute) {
        guard !isClosed else { return }
        page?.load(instanceURL.appending(path: target.path))
    }

    func request(_ request: Request) {
        requestSerial += 1
        pendingRequest = PendingRequest(serial: requestSerial, request: request)
    }

    /// The view carried the request out.
    func requestHandled(serial: Int) {
        if pendingRequest?.serial == serial { pendingRequest = nil }
    }

    private static func log(_ message: String) {
        #if canImport(os)
            Logger(subsystem: "Yak", category: "WebPageFrame").error("\(message, privacy: .public)")
        #endif
    }
}
