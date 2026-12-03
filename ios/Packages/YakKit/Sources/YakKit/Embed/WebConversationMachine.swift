import Foundation

/// A point on the monotonic clock, so a change of the wall clock cannot stretch or shrink a deadline.
public typealias WebConversationInstant = ContinuousClock.Instant

/// What the web conversation of a thread is doing, as pure logic. The view feeds it events (a mint result, what the
/// web view's navigation did, messages from the page, connectivity, time) and carries out the effects it returns.
///
/// The machine is built for one `me.web` answer: whether the server supports the embedded thread is fixed at
/// construction, so the owner builds a new machine when `me.web` changes. Every phase that waits has a deadline on
/// the monotonic clock: the clock starts when a load starts (the mint) and runs until `ready`, so minting, redeeming
/// and waiting for the page share one budget.
public struct WebConversationMachine: Equatable, Sendable {
    public enum LoadingStep: Equatable, Sendable {
        /// Asking the server for a code.
        case minting
        /// The redeem request is loading in the web view.
        case redeeming
        /// The page loaded; waiting for its `ready` message.
        case waitingForReady
    }

    public enum Failure: Equatable, Sendable {
        case network
        /// A 5xx, or another status the page should not answer with.
        case server(Int)
        /// No `ready` within `Timing.failAfter`.
        case timeout
        /// The session ended and a new one was already made within `Timing.reMintInterval`.
        case sessionExpired
        case forbidden
        /// The thread is gone or hidden; the view removes its offline copy.
        case notFound
        /// The phone is no longer signed in; the session's own handling takes over.
        case deviceUnauthorized
        /// The server refused to mint a code.
        case mintRejected
        /// The page's process ended again within `Timing.reMintInterval` of the last time.
        case pageCrashed

        public var isRetryable: Bool {
            switch self {
            case .notFound, .deviceUnauthorized: false
            default: true
            }
        }
    }

    public enum Phase: Equatable, Sendable {
        case loading(LoadingStep)
        case ready
        /// No `ready` after `Timing.slowAfter`; still waiting.
        case slow
        case failed(Failure)
        /// The page said the session expired; a new code is being minted.
        case signedOut
        /// Showing the last copy because the network is not there.
        case offline
        /// The server has no `me.web`.
        case unsupported
    }

    public enum MintFailure: Equatable, Sendable {
        case network
        case unauthorized
        case rejected
        case server(Int)
    }

    public enum NavigationOutcome: Equatable, Sendable {
        /// The main frame committed with a success status.
        case committed
        case http(Int)
        case networkError
    }

    public enum Event: Equatable, Sendable {
        case begin
        case mintSucceeded
        case mintFailed(MintFailure)
        case navigation(NavigationOutcome)
        case page(EmbedPageMessage)
        case connectivity(isOnline: Bool)
        case offlineCopyChanged(isAvailable: Bool)
        /// Time passed; the view sends it at `nextDeadline`.
        case tick
        /// The person asked to try again.
        case retry
        /// The web view's process ended a second time within `Timing.reMintInterval`: loading again would loop.
        case pageCrashLoop
        /// The page switched to another thread by itself (its `open` message). The loaded page stays; the machine
        /// waits for that thread's `ready`. No new code is minted.
        case opened(threadID: String)
        /// Another view of the same instance already made the new session this view needed, so no code is minted: the
        /// page loads again with the session the web view's cookies hold.
        case mintSkipped
        /// This view got its turn to mint after waiting for another view's. The time spent waiting for the turn is not a
        /// load that is slow: the clock starts again.
        case turnGranted
    }

    public enum Effect: Equatable, Sendable {
        /// Ask the server for a code, then send `mintSucceeded` or `mintFailed`.
        case mint
        /// Load the redeem request in the web view.
        case redeem
        /// Load the page the web view is on again, without a new code.
        case reload
    }

    public struct Timing: Equatable, Sendable {
        public var slowAfter: Duration
        public var failAfter: Duration
        /// A session that ends again within this long after a re-mint is not minted for again.
        public var reMintInterval: Duration
        /// How many times a page's machine mints again for an ended session before it says the person is signed out.
        public var maximumReMints: Int

        public init(
            slowAfter: Duration = .seconds(8), failAfter: Duration = .seconds(30),
            reMintInterval: Duration = .seconds(30), maximumReMints: Int = 3
        ) {
            self.slowAfter = slowAfter
            self.failAfter = failAfter
            self.reMintInterval = reMintInterval
            self.maximumReMints = maximumReMints
        }
    }

    public private(set) var phase: Phase
    public let timing: Timing
    /// The thread whose `ready` ends the load; a `ready` for another thread is ignored. Nil accepts any thread.
    public private(set) var threadID: String?
    /// Whether the machine loads one of the two admin pages, whose `ready` names no thread, instead of a thread.
    public let isPage: Bool
    private var hasOfflineCopy: Bool
    private var isOnline = true
    private var waitingSince: WebConversationInstant?
    private var lastReMintAt: WebConversationInstant?
    private var reMintCount = 0

    public init(
        supportsEmbeddedThread: Bool, hasOfflineCopy: Bool = false, threadID: String? = nil,
        timing: Timing = Timing()
    ) {
        self.threadID = threadID
        isPage = false
        phase = supportsEmbeddedThread ? .loading(.minting) : .unsupported
        self.hasOfflineCopy = hasOfflineCopy
        self.timing = timing
    }

    /// A machine for a Deployments or PR reviews page: the same load, timing and recovery, ended by the page's own
    /// `ready` (`pageReady`) instead of a thread's. A page has no saved copy, so a lost network is a failure the person
    /// can retry, and the machine loads again by itself when the connection returns.
    public init(page isOffered: Bool, timing: Timing = Timing()) {
        threadID = nil
        isPage = true
        phase = isOffered ? .loading(.minting) : .unsupported
        hasOfflineCopy = false
        self.timing = timing
    }

    /// When the view should send `tick` next; nil when time changes nothing.
    public var nextDeadline: WebConversationInstant? {
        guard let waitingSince else { return nil }
        switch phase {
        case .loading(.waitingForReady): return waitingSince + timing.slowAfter
        // A page the server holds back is slow too, not only one that loaded and has not said `ready`.
        case .loading(.redeeming) where isPage: return waitingSince + timing.slowAfter
        case .loading, .slow, .signedOut: return waitingSince + timing.failAfter
        default: return nil
        }
    }

    public mutating func handle(_ event: Event, at now: WebConversationInstant) -> [Effect] {
        switch event {
        case .begin:
            guard phase != .unsupported else { return [] }
            return startMinting(at: now)
        case .mintSucceeded:
            guard isMintInFlight else { return [] }
            phase = .loading(.redeeming)
            return [.redeem]
        case .mintFailed(let failure):
            guard isMintInFlight else { return [] }
            switch failure {
            case .network: failOrShowCopy()
            case .unauthorized: phase = .failed(.deviceUnauthorized)
            case .rejected: phase = .failed(.mintRejected)
            case .server(let status): phase = .failed(.server(status))
            }
            return []
        case .navigation(let outcome):
            return navigated(outcome, at: now)
        case .page(let message):
            return received(message, at: now)
        case .connectivity(let isOnline):
            self.isOnline = isOnline
            guard isOnline, phase == .offline || phase == .failed(.network) else { return [] }
            return startMinting(at: now)
        case .offlineCopyChanged(let isAvailable):
            hasOfflineCopy = isAvailable
            // A copy that is found after the load already failed for lack of a network is shown now.
            if isAvailable, phase == .failed(.network) {
                phase = .offline
            } else if !isAvailable, phase == .offline {
                phase = .failed(.network)
            }
            return []
        case .tick:
            guard let waitingSince else { return [] }
            let waited = waitingSince.duration(to: now)
            switch phase {
            case .loading(.waitingForReady), .slow, .loading(.minting), .loading(.redeeming), .signedOut:
                if waited >= timing.failAfter {
                    phase = .failed(.timeout)
                } else if waited >= timing.slowAfter,
                    phase == .loading(.waitingForReady) || (isPage && phase == .loading(.redeeming))
                {
                    phase = .slow
                }
            default: break
            }
            return []
        case .retry:
            switch phase {
            case .failed(let failure):
                // A page can be loaded again after a 404 or 403 of another page it was sent to; the thread's cannot.
                guard failure.isRetryable || (isPage && failure != .deviceUnauthorized) else { return [] }
                // A page's machine keeps its record of re-mints, so Retry cannot start a loop of them.
                if !isPage { lastReMintAt = nil }
                return startMinting(at: now)
            case .offline:
                if !isPage { lastReMintAt = nil }
                return startMinting(at: now)
            case .slow where isPage: return startMinting(at: now)
            default: return []
            }
        case .pageCrashLoop:
            guard phase != .unsupported else { return [] }
            phase = .failed(.pageCrashed)
            waitingSince = nil
            return []
        case .mintSkipped:
            guard isMintInFlight else { return [] }
            phase = .loading(.redeeming)
            waitingSince = now
            return [.reload]
        case .turnGranted:
            guard isMintInFlight, waitingSince != nil else { return [] }
            waitingSince = now
            return []
        case .opened(let newThreadID):
            guard !isPage else { return [] }
            switch phase {
            case .ready, .slow, .loading(.waitingForReady):
                threadID = newThreadID
                phase = .loading(.waitingForReady)
                waitingSince = now
            default: break
            }
            return []
        }
    }

    // MARK: Transitions

    private var isMintInFlight: Bool { phase == .loading(.minting) || phase == .signedOut }

    private mutating func startMinting(at now: WebConversationInstant) -> [Effect] {
        phase = .loading(.minting)
        waitingSince = now
        return [.mint]
    }

    private mutating func failOrShowCopy() {
        phase = hasOfflineCopy ? .offline : .failed(.network)
        waitingSince = nil
    }

    /// The session ended, as a 401 on a navigation or an `auth` message from the page. One new code is minted, and none
    /// again within `Timing.reMintInterval`, so a server that keeps refusing the session cannot start a loop.
    private mutating func sessionExpired(at now: WebConversationInstant, fromPage: Bool) -> [Effect] {
        if let lastReMintAt, lastReMintAt.duration(to: now) < timing.reMintInterval {
            phase = .failed(.sessionExpired)
            waitingSince = nil
            return []
        }
        if isPage, reMintCount >= timing.maximumReMints {
            phase = .failed(.sessionExpired)
            waitingSince = nil
            return []
        }
        reMintCount += 1
        lastReMintAt = now
        waitingSince = now
        phase = fromPage ? .signedOut : .loading(.minting)
        return [.mint]
    }

    private var isLoadingPage: Bool {
        switch phase {
        case .loading(.redeeming), .loading(.waitingForReady), .slow: true
        default: false
        }
    }

    private mutating func navigated(_ outcome: NavigationOutcome, at now: WebConversationInstant) -> [Effect] {
        switch outcome {
        case .committed:
            guard phase == .loading(.redeeming) else { return [] }
            phase = .loading(.waitingForReady)
            return []
        case .networkError:
            guard isLoadingPage || phase == .ready else { return [] }
            failOrShowCopy()
            return []
        case .http(let status):
            guard isLoadingPage || phase == .ready, status >= 400 else { return [] }
            switch status {
            case 401: return sessionExpired(at: now, fromPage: false)
            case 403: phase = .failed(.forbidden)
            case 404: phase = .failed(.notFound)
            default: phase = .failed(.server(status))
            }
            waitingSince = nil
            return []
        }
    }

    private mutating func becameReady() -> [Effect] {
        // While a code is minted or redeemed, the page that is still shown is the old one.
        switch phase {
        case .loading(.waitingForReady), .slow, .failed(.timeout), .failed(.network), .failed(.server), .offline,
            .ready:
            phase = .ready
            waitingSince = nil
        case .failed(.notFound), .failed(.forbidden):
            // The answer was for another page the frame was sent to; the page that is shown works.
            guard isPage else { break }
            phase = .ready
            waitingSince = nil
        default: break
        }
        return []
    }

    /// `auth` can arrive at any time (a background fetch or a live reload that got 401 or 419); it is ignored while a
    /// new code is being minted or redeemed and while nothing is shown. `error` is acted on only before the page
    /// is ready, because a ready page shows its own errors.
    private mutating func received(_ message: EmbedPageMessage, at now: WebConversationInstant) -> [Effect] {
        switch message {
        case .ready(let readyThreadID, _, _, _):
            guard !isPage, threadID == nil || threadID == readyThreadID else { return [] }
            return becameReady()
        case .pageReady:
            // A thread's machine ignores the admin pages' `ready`, which can only come from a page it did not load.
            guard isPage else { return [] }
            return becameReady()
        case .authExpired:
            // While the redeem request loads, the page that is still shown is the old one: its message is stale.
            guard phase == .loading(.waitingForReady) || phase == .slow || phase == .ready else { return [] }
            return sessionExpired(at: now, fromPage: true)
        case .error(let kind, let status):
            guard isLoadingPage else { return [] }
            switch kind {
            case .http where (status ?? 0) >= 500: phase = .failed(.server(status ?? 0))
            case .network: failOrShowCopy()
            default: return []
            }
            waitingSince = nil
            return []
        default:
            return []
        }
    }
}
