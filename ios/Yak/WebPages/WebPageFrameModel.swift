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
    @ObservationIgnored private var isRecoveringFromBack = false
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
        turns = EmbedTurnKeeper(broker: sessions)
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
        return .make(phase: machine.phase, isOnline: isOnline, isList: route.isList)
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
        guard !hasBegun, !isWithdrawn else { return }
        hasBegun = true
        apply(.begin)
    }

    func attach(_ page: any WebPageFramePage) {
        self.page = page
        if machine.phase == .loading(.redeeming) { redeem() }
    }

    /// The server stopped offering the page: the frame says so and loads nothing more.
    func serverStoppedOffering() {
        guard !isWithdrawn else { return }
        isWithdrawn = true
        mintTask?.cancel()
        tickTask?.cancel()
        turns.abandon()
    }

    /// Retry: a new session and a new load of the page the person is on. The machine keeps its record of earlier
    /// re-mints, so Retry cannot start a loop of them.
    func retry() {
        guard !isWithdrawn, machine.phase != .unsupported else { return }
        mintTask?.cancel()
        hasBegun = true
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

    /// One step back in the frame's history. When the last page the frame was sent to was gone or refused, the page
    /// the step returns to is the one that works.
    func goBack() {
        isRecoveringFromBack = machine.phase == .failed(.notFound) || machine.phase == .failed(.forbidden)
        page?.goBack()
    }

    func timePassed() { apply(.tick) }

    private func apply(_ event: WebConversationMachine.Event) {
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
        guard isOnline else { return apply(.mintFailed(.network)) }
        let path = route.path
        mintTask = Task { [weak self] in
            guard let self else { return }
            guard await turns.takeTurn() else {
                guard !Task.isCancelled else { return }
                return apply(.mintSkipped)
            }
            guard !Task.isCancelled else { return turns.abandon() }
            let result = await mint(path)
            guard !Task.isCancelled else { return turns.abandon() }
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
        guard let request = redeemRequest, let page else { return }
        redeemRequest = nil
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

    func navigationFailed(_ outcome: WebConversationMachine.NavigationOutcome) { apply(.navigation(outcome)) }

    /// The web view's address changed, by the page's own navigation or by a step back.
    func addressChanged(_ url: URL?) {
        guard let url, let changed = WebPageRoute.route(for: url, policy: policy) else { return }
        route = changed
        if isRecoveringFromBack {
            isRecoveringFromBack = false
            apply(.page(.pageReady(path: changed.path, title: titles[changed] ?? "")))
        }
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
            apply(.page(message))
        case .link(let url):
            guard touches.takesAction(at: now()) else { return Self.log("A page link without a touch was ignored") }
            open(link: url)
        case .authExpired, .error: apply(.page(message))
        default: break
        }
    }

    /// A link the page or a tap named: a thread opens natively, a page of the two areas stays in the frame, and an
    /// outside address that passed the link rule opens in the browser sheet.
    func open(link url: URL) {
        switch WebPageLink.decide(url, policy: policy) {
        case .openThread(let id): request(.openThread(id))
        case .samePage(let target): open(route: target)
        case .openBrowser(let link): request(.openBrowser(link))
        case .refuse: Self.log("A page link was refused")
        }
    }

    /// Opens a page of the two areas in the frame, always through its embed path.
    func open(route target: WebPageRoute) {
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
