import Foundation
import Observation
import SwiftUI
import UIKit
import YakKit

#if canImport(os)
    import os
#endif

/// What the page asked the app to do, other than what the model handles itself. The pane that shows the conversation
/// carries each one out, because only it knows the thread model, the window's scene and the browser sheet.
enum WebConversationRequest: Equatable {
    case link(URL)
    /// A shared file's page of this instance, which opens in the app's file viewer.
    case file(URL)
    /// A link to a thread of this instance, which opens in the app.
    case openThread(String)
    case openPane(EmbedPane)
    /// The page moved to another thread by itself, for instance through a link inside it.
    case threadChanged(threadID: String)
    case cardAnswered(card: EmbedCard, action: String, isOK: Bool)
    case unsent(key: UUID, action: EmbedUnsentAction)
}

extension EnvironmentValues {
    /// The window's web conversation; nil where no window provides one.
    @Entry var webConversation: WebConversationModel?
}

/// The page's count of the running agents of a thread, and the fragment of the newest one's card.
struct AgentsReport: Equatable {
    let threadID: String
    let running: Int
    let newest: String?
}

/// The web view, as far as the model needs it.
@MainActor protocol WebConversationPage: AnyObject {
    /// Loads the POST that redeems a code; the server answers with a redirect to the page.
    func loadRedeem(_ request: URLRequest)
    func deliver(_ message: EmbedAppMessage)
    /// Downloads a same-origin file through the web view's session and shows it in Quick Look.
    func quickLook(url: URL, name: String)
    func setHidden(_ isHidden: Bool)
    /// Pauses every audio or video of the page.
    func pauseMedia()
    /// Starts an archive of the page as it is now and calls `completion` with it; nil when the web view cannot make
    /// one. The archive is requested before this returns, so a message sent right after it cannot change what it holds.
    func captureArchive(_ completion: @escaping @MainActor (Data?) -> Void)
    /// Loads the page the web view is on again, with the session its cookies hold.
    func reload()
}

extension WebConversationPage {
    func reload() {}
}

/// The last loaded copy of a thread's page, kept on the phone for reading offline.
struct SavedWebCopy: Equatable {
    let threadID: String
    let archive: Data
    let savedAt: Date
}

/// A request to scroll the saved copy to an element. `serial` tells two requests for the same element apart.
struct SavedCopyFocus: Equatable {
    let serial: Int
    let fragment: String
}

/// What the line above a saved copy says, from what the model is doing about the live page.
enum SavedCopyState: Equatable {
    /// There is no connection.
    case offline
    /// The connection is back and the live page is loading.
    case reconnecting
    /// The live page takes longer than usual.
    case slow
    /// The live page could not be loaded; Retry is offered.
    case failed
}

/// The web conversation of one instance in one window: the web view's session and what it shows. One model serves
/// every thread of the window, so a switch of thread is an `open` message to the page and no new session.
@MainActor @Observable
final class WebConversationModel {
    /// Whether the server offers the conversation as a page, does not (it is too old), or has not answered yet.
    enum Mode: Equatable { case undecided, web, unsupported }

    enum MintOutcome {
        case minted(WebSession)
        case failed(WebConversationMachine.MintFailure)
    }

    typealias Mint = @MainActor (String) async -> MintOutcome
    /// The instance's saved copies; nil when there is no store to keep them in.
    typealias Copies = @MainActor () async -> OfflineCopyStore?

    /// A thread switch that the page does not answer within this long starts the session over.
    static let switchTimeout: Duration = .seconds(12)
    /// The page must stay still this long before its copy is saved, so a page that is still settling is not saved.
    static let captureQuietPeriod: Duration = .seconds(2)
    /// How long a notice line stays.
    static let noticeLifetime: Duration = .seconds(6)
    /// A pane that goes away and is made again at once (a layout change) keeps the pending target; one that stays gone
    /// this long lets it go.
    static let focusReleaseGrace: Duration = .seconds(1)

    private(set) var mode: Mode = .undecided
    private(set) var machine: WebConversationMachine
    /// The thread the pane shows, which the page is asked to show.
    private(set) var threadID: String?
    /// The thread the page says it shows, from its last `ready` or `threadChanged`.
    private(set) var pageThreadID: String?
    /// The thread of the page's last `ready`: the cover over the page lifts only once this is the shown thread.
    private(set) var readyThreadID: String?
    private(set) var isOnline = true
    /// A redeem the app started is loading in the web view; a redeem POST that no request of the app asked for is refused.
    @ObservationIgnored private(set) var isRedeemPending = false
    /// A short line about something that went wrong beside the page, such as a file that could not be opened. It
    /// goes away by itself.
    private(set) var noticeLine: String?
    /// What the page last said about the agents of the thread it shows. Nil from a page load that has not reported yet:
    /// a new page load and a change of thread clear it.
    private(set) var agentsReport: AgentsReport?
    /// The saved copy of the shown thread, drawn instead of the live page while the live page is not there. It stays
    /// until the live page is ready, so the swap back has no empty moment.
    private(set) var savedCopy: SavedWebCopy? {
        didSet { if savedCopy == nil { copyFocus = nil } }
    }
    /// The element of the saved copy to scroll to; the copy view runs each request once.
    private(set) var copyFocus: SavedCopyFocus?

    let instanceURL: URL
    let allowsLoopbackHTTP: Bool
    let policy: EmbedNavigationPolicy

    @ObservationIgnored var handleRequest: @MainActor (WebConversationRequest) -> Void = { _ in }
    @ObservationIgnored private var requestOwner: ObjectIdentifier?
    /// The thread of a page that was prepared ahead and that no pane has shown yet. Its page is never saved as an
    /// offline copy: the person has not read it.
    @ObservationIgnored private var unseenThreadID: String?
    /// A pane that shows the conversation exists, so what the page holds was opened by the person.
    private var isShownByPane: Bool { requestOwner != nil }
    @ObservationIgnored private(set) var page: (any WebConversationPage)?
    @ObservationIgnored private let mint: Mint
    @ObservationIgnored private let turns: EmbedTurnKeeper
    @ObservationIgnored private let copies: Copies
    @ObservationIgnored private var copyThreadIDs: Set<String> = []
    @ObservationIgnored private var copyTask: Task<Void, Never>?
    @ObservationIgnored private var readTask: Task<Void, Never>?
    @ObservationIgnored private var clearedObserver: Task<Void, Never>?
    /// The store of the last lookup, so a capture that must start at once knows which store it began with.
    @ObservationIgnored private var knownStore: OfflineCopyStore?
    /// Keeps the app running a little longer while a copy is saved after it left the foreground. The returned closure
    /// ends it, and may be called more than once.
    @ObservationIgnored var holdBackgroundTime: @MainActor () -> @MainActor () -> Void = BackgroundTime.begin
    @ObservationIgnored private var captureTask: Task<Void, Never>?
    @ObservationIgnored private let now: () -> WebConversationInstant
    @ObservationIgnored private let sleep: @Sendable (Duration) async throws -> Void
    @ObservationIgnored private var tickTask: Task<Void, Never>?
    @ObservationIgnored private var mintTask: Task<Void, Never>?
    @ObservationIgnored private var switchTask: Task<Void, Never>?
    @ObservationIgnored private var redeemRequest: URLRequest?
    @ObservationIgnored private var openedThreadID: String?
    @ObservationIgnored private var lastOutbox: [String: EmbedAppMessage] = [:]
    @ObservationIgnored private var lastProcessEndAt: WebConversationInstant?
    @ObservationIgnored private var noticeTask: Task<Void, Never>?
    @ObservationIgnored private var pendingFocus = PendingFocusSlot()
    @ObservationIgnored private var focusSerial = 0
    /// The card the agents bar asked the page to scroll to; a `focusMissed` for it says so on screen.
    @ObservationIgnored private var barFocusFragment: String?
    @ObservationIgnored private var releaseTask: Task<Void, Never>?
    @ObservationIgnored private var hasBegun = false
    /// Makes the web view before a pane shows it; the window's shell sets it, and only a prepared page needs it.
    @ObservationIgnored var makePage: (@MainActor (WebConversationModel) -> any WebConversationPage)?
    @ObservationIgnored private var isPageHidden = false

    init(
        instanceURL: URL, allowsLoopbackHTTP: Bool, mint: @escaping Mint, copies: @escaping Copies = { nil },
        sessions: EmbedSessionBroker? = nil,
        now: @escaping () -> WebConversationInstant = { ContinuousClock.now },
        sleep: @escaping @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }
    ) {
        turns = EmbedTurnKeeper(broker: sessions)
        self.instanceURL = instanceURL
        self.allowsLoopbackHTTP = allowsLoopbackHTTP
        self.mint = mint
        self.copies = copies
        self.now = now
        self.sleep = sleep
        policy = EmbedNavigationPolicy(instanceURL: instanceURL, allowsLoopbackHTTP: allowsLoopbackHTTP)
        machine = WebConversationMachine(supportsEmbeddedThread: false)
        clearedObserver = Task { [weak self] in
            for await _ in NotificationCenter.default.notifications(named: .offlineCopiesCleared) {
                guard let self else { return }
                copiesWereCleared()
            }
        }
    }

    deinit { clearedObserver?.cancel() }

    /// A model that mints through the session's web-session endpoint.
    convenience init(session: InstanceSession) {
        let loopback = session.allowsLoopbackHTTP
        self.init(
            instanceURL: session.instance.url, allowsLoopbackHTTP: loopback,
            mint: { [weak session] path in
                guard let session else { return .failed(.network) }
                do throws(APIFailure) {
                    guard let minted = try await session.webSession(path: path) else { return .failed(.network) }
                    return .minted(minted)
                } catch {
                    return .failed(Self.mintFailure(of: error))
                }
            },
            copies: { [weak session] in await session?.offlineCopies() }, sessions: session.embedSessions)
    }

    nonisolated static func mintFailure(of failure: APIFailure) -> WebConversationMachine.MintFailure {
        switch failure {
        case .network: .network
        case .unauthorized: .unauthorized
        case .server(let error): error.status >= 500 || error.status == 429 ? .server(error.status) : .rejected
        default: .rejected
        }
    }

    // MARK: The pane that carries out requests

    /// The pane that shows the conversation now carries out what the page asks for.
    func takeRequests(owner: AnyObject, _ handler: @escaping @MainActor (WebConversationRequest) -> Void) {
        requestOwner = ObjectIdentifier(owner)
        handleRequest = handler
        releaseTask?.cancel()
    }

    /// A pane that goes away lets go of the requests, unless a newer pane has taken them over, so the window's model
    /// does not keep the old pane's thread alive or send a link tap to a pane that is gone.
    func releaseRequests(owner: AnyObject) {
        guard requestOwner == ObjectIdentifier(owner) else { return }
        requestOwner = nil
        handleRequest = { _ in }
        // The person left the thread, unless a new pane for it takes over at once: a target that never got its page
        // does not wait for a thread that is no longer shown.
        guard pendingFocus.target != nil else { return }
        releaseTask?.cancel()
        releaseTask = Task { [weak self, sleep] in
            do { try await sleep(Self.focusReleaseGrace) } catch { return }
            guard let self, requestOwner == nil else { return }
            pendingFocus.clear()
        }
    }

    // MARK: Decision

    /// Chooses the page or the server-too-old state from what the server offers, and follows a later change of the answer:
    /// the machine is built again for the new answer, because it is built for one `me.web` value.
    func configure(supportsEmbeddedThread: Bool) {
        let chosen: Mode = supportsEmbeddedThread ? .web : .unsupported
        guard mode != chosen else { return }
        mode = chosen
        if chosen == .unsupported { pendingFocus.clear() }
        mintTask?.cancel()
        turns.abandonAll()
        switchTask?.cancel()
        tickTask?.cancel()
        tickTask = nil
        pageThreadID = nil
        readyThreadID = nil
        openedThreadID = nil
        hasBegun = false
        machine = makeMachine(supportsEmbeddedThread: supportsEmbeddedThread)
        if supportsEmbeddedThread {
            // A thread shown before the mode was known still needs to learn whether it has a copy.
            refreshCopyAvailability()
            if threadID != nil { begin() }
        }
    }

    private func makeMachine(supportsEmbeddedThread: Bool) -> WebConversationMachine {
        WebConversationMachine(
            supportsEmbeddedThread: supportsEmbeddedThread,
            hasOfflineCopy: threadID.map(copyThreadIDs.contains) ?? false, threadID: threadID)
    }

    // MARK: Showing a thread

    /// The pane shows `threadID`: the first time this loads the page, later it asks the open page to switch.
    func show(thread id: String) {
        pendingFocus.drop(unlessForThread: id)
        guard threadID != id else {
            if unseenThreadID == id { unseenThreadID = nil }
            return
        }
        // The copy of the thread being left is as new as what the person last saw.
        if mode == .web, let old = threadID { saveOnLeaving(old) }
        if unseenThreadID != nil { unseenThreadID = nil }
        threadID = id
        guard mode == .web else { return }
        refreshCopyAvailability()
        if !hasBegun {
            begin()
        } else if case .failed(let failure) = machine.phase, failure != .deviceUnauthorized {
            restart()
        } else if !isOnline, machine.phase == .ready || machine.phase == .offline {
            // Without a connection the page cannot visit another thread: the saved copy of it, if any, shows instead.
            restart()
        } else if machine.phase == .offline {
            restart()
        } else {
            switchPageIfNeeded()
        }
    }

    /// A page exists or a thread is shown, so another page is not prepared.
    var hasPreparedPage: Bool { page != nil || threadID != nil }

    /// Prepares the page for the thread `WebPrewarmPolicy` names: the web view is made and the session minted, so the
    /// pane that shows the thread finds the page loading or ready. The policy decides; nothing is prepared once a page
    /// exists or a thread is shown, so one page at most is prepared. A pane that shows another thread asks the page to switch, as for any thread.
    func prewarm(_ conditions: WebPrewarmPolicy) {
        var policy = conditions
        policy.serverOffersPage = mode == .web
        policy.hasPreparedPage = hasPreparedPage
        guard let id = policy.threadToPrepare, let makePage else { return }
        attach(makePage(self))
        show(thread: id)
        unseenThreadID = id
    }

    private func begin() {
        hasBegun = true
        apply(.begin)
    }

    /// Starts a fresh session for the shown thread: a new code, a new load.
    private func restart() {
        guard mode == .web, threadID != nil else { return }
        machine = makeMachine(supportsEmbeddedThread: true)
        pageThreadID = nil
        readyThreadID = nil
        openedThreadID = nil
        switchTask?.cancel()
        hasBegun = true
        apply(.begin)
    }

    private func switchPageIfNeeded() {
        guard machine.phase == .ready, let threadID, pageThreadID != threadID, openedThreadID != threadID else {
            return
        }
        openedThreadID = threadID
        send(.open(threadID: threadID, fragment: nil))
        apply(.opened(threadID: threadID))
        switchTask?.cancel()
        switchTask = Task { [weak self, sleep] in
            do { try await sleep(Self.switchTimeout) } catch { return }
            guard !Task.isCancelled, let self, self.pageThreadID != self.threadID else { return }
            self.restart()
        }
    }

    /// How often `renewSession` looks at the page's phase.
    static let renewPollInterval: Duration = .milliseconds(100)

    /// A new session for the data store the page uses, which another web view of the same store (the file viewer) is
    /// signed in with. The page's own hand-off runs again, and this ends when the page is ready or has failed.
    func renewSession() async -> Bool {
        guard mode == .web, threadID != nil else { return false }
        restart()
        var waited = Duration.zero
        while waited < machine.timing.failAfter {
            switch machine.phase {
            case .ready: return true
            case .failed, .unsupported: return false
            default: break
            }
            do { try await sleep(Self.renewPollInterval) } catch { return false }
            waited += Self.renewPollInterval
        }
        return false
    }

    func retry() {
        switch machine.phase {
        case .slow: restart()
        default: apply(.retry)
        }
    }

    // MARK: Machine

    var phase: WebConversationMachine.Phase { machine.phase }

    private func apply(_ event: WebConversationMachine.Event) {
        switch event {
        case .navigation(.http(401)), .page(.authExpired): turns.sessionEnded()
        default: break
        }
        let effects = machine.handle(event, at: now())
        for effect in effects {
            switch effect {
            case .mint: startMint()
            case .redeem: redeem()
            case .reload: page?.reload()
            }
        }
        turns.settle(machine.phase)
        scheduleTick()
        updateSavedCopy()
        deliverPendingFocus()
    }

    private func startMint() {
        mintTask?.cancel()
        // A redeem of an earlier mint that the web view has not asked about yet is not wanted any more.
        isRedeemPending = false
        guard isOnline else { return apply(.mintFailed(.network)) }
        guard let threadID, let path = EmbedRedeem.threadPath(threadID) else {
            apply(.mintFailed(.rejected))
            return
        }
        mintTask = Task { [weak self] in
            guard let self else { return }
            let turn = await turns.takeTurn()
            guard case .mint(let grant) = turn else {
                guard turn == .renewed, !Task.isCancelled else { return }
                return apply(.mintSkipped)
            }
            guard !Task.isCancelled else { return turns.abandon(grant) }
            apply(.turnGranted)
            let result = await mint(path)
            guard !Task.isCancelled else { return turns.abandon(grant) }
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
        isRedeemPending = true
        pageThreadID = nil
        readyThreadID = nil
        openedThreadID = nil
        page.loadRedeem(request)
    }

    /// The web view is made; a request that waited for it loads now.
    func attach(_ page: any WebConversationPage) {
        self.page = page
        page.setHidden(isPageHidden)
        if machine.phase == .loading(.redeeming) { redeem() }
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

    /// The machine's next deadline is due: the page is slow, or has taken too long.
    func timePassed() { apply(.tick) }

    // MARK: From the web view

    func navigationCommitted() { apply(.navigation(.committed)) }

    func navigationFailed(_ outcome: WebConversationMachine.NavigationOutcome) { apply(.navigation(outcome)) }

    /// The web view asked whether its redeem POST may load: the one the app started is answered once.
    func consumeRedeemPending() { isRedeemPending = false }

    /// The web view's page process ended; a new session loads the page again, unless it also ended within the
    /// re-mint interval before, which fails with Retry instead of looping.
    func pageProcessEnded() {
        let at = now()
        let previous = lastProcessEndAt
        lastProcessEndAt = at
        guard mode == .web else { return }
        if let previous, previous.duration(to: at) < machine.timing.reMintInterval {
            mintTask?.cancel()
            switchTask?.cancel()
            apply(.pageCrashLoop)
        } else {
            restart()
        }
    }

    func connectivityChanged(isOnline: Bool) {
        guard self.isOnline != isOnline else { return }
        self.isOnline = isOnline
        guard mode == .web else { return }
        send(.connectivity(isOnline: isOnline))
        apply(.connectivity(isOnline: isOnline))
        if isOnline { scheduleCapture() }
    }

    /// A link of the page: a thread of this instance and a shared file's page open in the app, anything else in the
    /// browser sheet.
    func open(link url: URL) {
        if let id = policy.threadID(in: url) { return handleRequest(.openThread(id)) }
        handleRequest(policy.isSharedFilePage(url) ? .file(url) : .link(url))
    }

    /// A decoded message of the page. Messages that need the pane go to `handleRequest`.
    func receive(_ message: EmbedPageMessage) {
        switch message {
        case .ready(let readyThreadID, _, _, _):
            agentsReport = nil
            pageThreadID = readyThreadID
            self.readyThreadID = readyThreadID
            if threadID == readyThreadID {
                switchTask?.cancel()
                openedThreadID = nil
            }
            apply(.page(message))
            sendHeldMessages()
            switchPageIfNeeded()
            deliverPendingFocus()
            scheduleCapture()
        case .threadChanged(let changedThreadID, _):
            agentsReport = nil
            pageThreadID = changedThreadID
            apply(.opened(threadID: changedThreadID))
            scheduleCapture()
            if changedThreadID == threadID {
                openedThreadID = nil
            } else if openedThreadID == nil {
                // Nothing was asked of the page, so it moved by itself and the window follows it.
                handleRequest(.threadChanged(threadID: changedThreadID))
            }
        case .link(let url): open(link: url)
        case .openPane(let pane): handleRequest(.openPane(pane))
        case .quickLook(let url, let name, _): page?.quickLook(url: url, name: name)
        case .cardAnswered(let card, let action, let isOK):
            handleRequest(.cardAnswered(card: card, action: action, isOK: isOK))
            scheduleCapture()
        case .unsentAction(let key, let action): handleRequest(.unsent(key: key, action: action))
        case .authExpired, .error: apply(.page(message))
        case .focusMissed(let fragment):
            // The element is not on the page (an older message that is not loaded, a card that is gone): the page
            // stays where it is. A card the agents bar asked for says so; a push or link target stays quiet.
            Self.log("The page did not find the target of a push or link")
            if fragment == barFocusFragment {
                barFocusFragment = nil
                showNotice(String(localized: "agents.view.missed"))
            }
        case .agents(let running, let newest):
            // A report that comes before the page has named its thread belongs to no thread yet.
            if let id = pageThreadID { agentsReport = AgentsReport(threadID: id, running: running, newest: newest) }
        case .pageReady:
            // Nothing shows this yet; the decoder accepts it so a newer page is not reported as malformed.
            break
        case .unknown: break
        }
    }

    // MARK: To the page

    /// A push or link named an element of `target.threadID`. It is sent once, after the page reports that thread ready
    /// (at once when the page already shows it), and a later target replaces one that has not been sent.
    func focus(_ target: PendingFocus) {
        guard mode != .unsupported, target.threadID == threadID else { return }
        pendingFocus.set(target)
        deliverPendingFocus()
    }

    /// The agents bar's View: scrolls the page to the card of the newest running agent.
    func focusAgent(fragment: String, thread id: String) {
        guard let target = PendingFocus(threadID: id, fragment: fragment) else { return }
        barFocusFragment = fragment
        focus(target)
    }

    /// The target that has not been sent yet; nil once it was sent or dropped.
    var pendingFocusTarget: PendingFocus? { pendingFocus.target }

    /// Sends the pending target to the live page when that page shows its thread, or scrolls the saved copy while the
    /// copy is what the person reads. While the live page is still loading (or the copy only stands in for a moment)
    /// the target waits.
    private func deliverPendingFocus() {
        guard let target = pendingFocus.target, mode == .web, !isPageHidden, target.threadID == threadID else { return }
        if machine.phase == .ready, readyThreadID == target.threadID, pageThreadID == target.threadID {
            if let sent = pendingFocus.take(forThread: target.threadID) { send(.focus(fragment: sent.fragment)) }
        } else if let state = savedCopyState, state == .offline || state == .failed {
            guard let sent = pendingFocus.take(forThread: target.threadID) else { return }
            focusSerial += 1
            copyFocus = SavedCopyFocus(serial: focusSerial, fragment: sent.fragment)
        }
    }

    /// The saved copy ran the request with this serial: a view made later for the same copy gets no target.
    func copyFocusHandled(serial: Int) {
        if copyFocus?.serial == serial { copyFocus = nil }
    }

    /// The unsent messages of a thread, kept per thread so an update from a pane that is leaving cannot replace the
    /// list of the thread that is arriving. The page is told when the list changes; a list that the page has not
    /// seen yet is sent when it is ready.
    func outboxChanged(threadID: String, items: [OutboxItem], failedUploads: Set<UUID> = []) {
        let message = EmbedOutboxProjection.message(threadID: threadID, items: items, failedUploads: failedUploads)
        guard message != lastOutbox[threadID] else { return }
        lastOutbox[threadID] = message
        if machine.phase == .ready, pageThreadID == threadID { send(message) }
    }

    /// The server took a message of the shown thread, so the page reloads what it shows.
    func messageDelivered() {
        send(.refresh)
        scheduleCapture()
    }

    private func sendHeldMessages() {
        if !isOnline { send(.connectivity(isOnline: false)) }
        if let pageThreadID, let held = lastOutbox[pageThreadID] { send(held) }
    }

    private func send(_ message: EmbedAppMessage) {
        guard mode == .web else { return }
        page?.deliver(message)
    }

    /// Says `text` for a few seconds in the line beside the page.
    func showNotice(_ text: String) {
        noticeLine = text
        noticeTask?.cancel()
        noticeTask = Task { [weak self, sleep] in
            do { try await sleep(Self.noticeLifetime) } catch { return }
            self?.noticeLine = nil
        }
    }

    // MARK: Hiding

    /// The page is hidden while the app is locked or covered, so a web field cannot keep focus under the cover.
    func setPageHidden(_ isHidden: Bool) {
        isPageHidden = isHidden
        page?.setHidden(isHidden)
        if isHidden { page?.pauseMedia() }
        // A target that came in while the lock covered the page is sent now that the person can see it.
        if !isHidden { deliverPendingFocus() }
    }

    // MARK: What the pane draws

    /// The load state the pane draws over the page.
    var loadPresentation: ThreadLoadPresentation {
        if savedCopyState != nil { return .conversation }
        switch machine.phase {
        case .ready:
            return readyThreadID == threadID || threadID == nil ? .conversation : .loading
        case .loading, .signedOut: return .loading
        case .slow: return .slow
        // A copy that is still being read shows the loading state; a copy that cannot be read ends in `.failed(.network)`.
        case .offline: return .loading
        case .unsupported: return .serverNeedsUpdate
        case .failed(let failure): return Self.presentation(of: failure, isOnline: isOnline)
        }
    }

    nonisolated static func presentation(of failure: WebConversationMachine.Failure, isOnline: Bool)
        -> ThreadLoadPresentation
    {
        switch failure {
        case .notFound: .notFound
        case .network: isOnline ? .serverError(message: String(localized: "web.failed.network")) : .offlineWithoutCopy
        case .server: .serverError(message: String(localized: "web.failed.server"))
        case .timeout: .serverError(message: String(localized: "web.failed.timeout"))
        case .sessionExpired, .forbidden, .mintRejected:
            .serverError(message: String(localized: "web.failed.session"))
        case .deviceUnauthorized: .sessionOwns
        case .pageCrashed: .serverError(message: String(localized: "web.failed.crashed"))
        }
    }

    /// The page is up and the connection is gone: the offline line shows over the last page.
    var showsOfflineLine: Bool { machine.phase == .ready && !isOnline }
}

// MARK: Offline copies

extension WebConversationModel {
    /// What the line above the saved copy says; nil when no copy of the shown thread is drawn.
    var savedCopyState: SavedCopyState? {
        guard let savedCopy, savedCopy.threadID == threadID else { return nil }
        switch machine.phase {
        case .offline: return .offline
        case .loading, .signedOut: return .reconnecting
        case .slow: return .slow
        case .failed(let failure): return failure.isRetryable ? .failed : nil
        case .ready, .unsupported: return nil
        }
    }

    /// Learns which threads have a copy, so the machine can show one when the load fails for lack of a network.
    fileprivate func refreshCopyAvailability() {
        copyTask?.cancel()
        copyTask = Task { [weak self] in
            guard let self, let store = await copies() else { return }
            knownStore = store
            let known = Set(await store.entries().map(\.threadID))
            guard !Task.isCancelled else { return }
            copyThreadIDs = known
            if let threadID { apply(.offlineCopyChanged(isAvailable: known.contains(threadID))) }
        }
    }

    /// Keeps `savedCopy` in step with the machine: read when the machine shows the copy, kept while the live page
    /// loads again, dropped when the live page is ready or the thread is gone.
    fileprivate func updateSavedCopy() {
        guard let threadID else {
            savedCopy = nil
            return
        }
        if let savedCopy, savedCopy.threadID != threadID { self.savedCopy = nil }
        switch machine.phase {
        case .offline:
            if savedCopy == nil { readCopy(of: threadID) }
        case .ready:
            if readyThreadID == threadID { savedCopy = nil }
        case .failed(let failure):
            if !failure.isRetryable { savedCopy = nil }
            // A person who lost access, or whose thread is gone, must not keep reading the old copy.
            if failure == .notFound || failure == .forbidden || failure == .mintRejected {
                savedCopy = nil
                forgetCopy(of: threadID)
            }
        case .unsupported: savedCopy = nil
        case .loading, .slow, .signedOut: break
        }
    }

    private func readCopy(of id: String) {
        readTask?.cancel()
        readTask = Task { [weak self] in
            guard let self else { return }
            let copy = await copies()?.copy(thread: id)
            guard !Task.isCancelled, threadID == id, machine.phase == .offline else { return }
            if let copy {
                savedCopy = SavedWebCopy(threadID: id, archive: copy.archive, savedAt: copy.savedAt)
                deliverPendingFocus()
            } else {
                // The copy is gone or cannot be read now: the plain offline state shows.
                Self.log("A saved copy could not be read")
                copyThreadIDs.remove(id)
                apply(.offlineCopyChanged(isAvailable: false))
            }
        }
    }

    /// Whether a copy of the thread is saved. A copy exists only where the server offered the page.
    func hasSavedCopy(of id: String) async -> Bool {
        guard let store = await copies() else { return false }
        return await store.entries().contains { $0.threadID == id }
    }

    /// The thread is gone or hidden: its copy goes too.
    private func forgetCopy(of id: String) {
        copyThreadIDs.remove(id)
        Task { [copies] in await copies()?.remove(thread: id) }
    }

    // MARK: Saving

    /// Saves a copy once the page has been still for `captureQuietPeriod`.
    func scheduleCapture() {
        captureTask?.cancel()
        captureTask = Task { [weak self, sleep] in
            do { try await sleep(Self.captureQuietPeriod) } catch { return }
            await self?.saveCopy()
        }
    }

    /// The person cleared the saved copies in Settings: a copy on screen gives way to the plain offline state at once.
    /// The store keeps saving, so the next online visit saves the thread again.
    func copiesWereCleared() {
        readTask?.cancel()
        copyTask?.cancel()
        copyThreadIDs = []
        savedCopy = nil
        if mode == .web, threadID != nil { apply(.offlineCopyChanged(isAvailable: false)) }
    }

    /// The session ended (revoked, unpaired): nothing more is saved or read.
    func sessionEnded() {
        mintTask?.cancel()
        turns.abandonAll()
        isRedeemPending = false
        captureTask?.cancel()
        copyTask?.cancel()
        readTask?.cancel()
        savedCopy = nil
    }

    /// The app leaves the foreground: the copy is saved now, because the page may not live on.
    func appLeftForeground() {
        page?.pauseMedia()
        captureTask?.cancel()
        let endBackgroundTime = holdBackgroundTime()
        captureTask = Task { [weak self] in
            defer { endBackgroundTime() }
            await self?.saveCopy()
        }
    }

    /// The pane that showed the page goes away.
    func paneLeft() {
        if let pageThreadID { saveOnLeaving(pageThreadID) }
    }

    /// Asks for the archive of the page at once, before the page is told to show another thread, and saves it under
    /// the thread it was made for. A page that is not that thread's ready page, or moved on by the time the archive
    /// is back, is not saved.
    private func saveOnLeaving(_ id: String) {
        guard mode == .web, isOnline, isShownByPane, unseenThreadID != id, machine.phase == .ready,
            readyThreadID == id, pageThreadID == id, let page, let store = knownStore
        else { return }
        page.captureArchive { [weak self] archive in
            guard let self, let archive else { return }
            Task { await self.keep(archive, of: id, in: store) }
        }
    }

    /// Saves the page as it is, when it is the ready page of the shown thread. A page that moved on, failed or went
    /// offline while the archive was made is not saved.
    func saveCopy() async {
        guard !Task.isCancelled, mode == .web, isOnline, isShownByPane, machine.phase == .ready, let id = threadID,
            unseenThreadID != id, readyThreadID == id, pageThreadID == id, let page
        else { return }
        // The store is taken before the archive is made: an archive that finishes after the copies were erased meets
        // the erased store, which refuses it.
        guard let store = await copies() else { return }
        knownStore = store
        let archive = await withCheckedContinuation { continuation in
            page.captureArchive { continuation.resume(returning: $0) }
        }
        guard let archive else { return Self.log("A page archive could not be made") }
        guard !Task.isCancelled, machine.phase == .ready, isOnline, pageThreadID == id, threadID == id else { return }
        await keep(archive, of: id, in: store)
    }

    private func keep(_ archive: Data, of id: String, in store: OfflineCopyStore) async {
        guard let current = await copies(), current === store else { return }
        switch await store.save(archive, thread: id) {
        case .saved:
            copyThreadIDs.insert(id)
            if id == threadID { apply(.offlineCopyChanged(isAvailable: true)) }
        case .tooLarge: Self.log("A page archive was too large to keep")
        case .notSaved: Self.log("A page archive could not be saved")
        }
    }

    /// The saved copy could not be shown: it is dropped, forgotten and removed, and the plain offline state shows.
    func savedCopyFailed() {
        guard let id = savedCopy?.threadID ?? threadID else { return }
        Self.log("A saved copy could not be shown")
        copyThreadIDs.remove(id)
        apply(.offlineCopyChanged(isAvailable: false))
        savedCopy = nil
        Task { [copies] in await copies()?.remove(thread: id) }
    }

    fileprivate nonisolated static func log(_ message: String) {
        #if canImport(os)
            Logger(subsystem: "Yak", category: "WebConversation").error("\(message, privacy: .public)")
        #endif
    }
}

/// The app's background time while a copy is saved after the app left the foreground.
@MainActor
enum BackgroundTime {
    private final class Hold {
        var identifier = UIBackgroundTaskIdentifier.invalid
        func end() {
            guard identifier != .invalid else { return }
            UIApplication.shared.endBackgroundTask(identifier)
            identifier = .invalid
        }
    }

    static func begin() -> @MainActor () -> Void {
        let hold = Hold()
        hold.identifier = UIApplication.shared.beginBackgroundTask(withName: "SavedCopy") { hold.end() }
        return { hold.end() }
    }
}
