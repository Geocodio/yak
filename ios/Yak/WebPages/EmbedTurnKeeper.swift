import Foundation
import YakKit

/// What a keeper holds of the broker's turn, in a box that is safe to release from anywhere, so the turn is given back
/// even when the keeper goes away without finishing.
private final class TurnHold: @unchecked Sendable {
    private let lock = NSLock()
    private var grant: EmbedSessionBroker.Grant?
    let broker: EmbedSessionBroker?

    init(broker: EmbedSessionBroker?) { self.broker = broker }

    var current: EmbedSessionBroker.Grant? { lock.withLock { grant } }

    func hold(_ granted: EmbedSessionBroker.Grant) { lock.withLock { grant = granted } }

    /// Takes the held grant out, if it is `token` (or any grant when `token` is nil).
    func release(token: Int? = nil) -> EmbedSessionBroker.Grant? {
        lock.withLock {
            guard let held = grant, token == nil || held.token == token else { return nil }
            grant = nil
            return held
        }
    }

    func giveBack(_ held: EmbedSessionBroker.Grant, established: Bool) {
        guard let broker else { return }
        Task { await broker.finishTurn(token: held.token, established: established) }
    }
}

/// One web view's side of `EmbedSessionBroker`: it takes the turn to mint, keeps it while the code is redeemed, and
/// hands it back once the redeem has made a session or failed. It also remembers which session the view holds, so a view
/// whose session ended can tell that another view of the instance already made a newer one.
@MainActor
final class EmbedTurnKeeper {
    enum Turn: Equatable {
        /// The view may mint now; `abandon` gives this turn back if the view does not go on.
        case mint(EmbedSessionBroker.Grant)
        /// Another view already made a newer session: the page only needs to load again.
        case renewed
        /// The task was cancelled while it waited.
        case cancelled
    }

    private let hold: TurnHold
    /// A page frame gives the turn back when its redeem turns slow, so a thread behind it is not held up for the whole
    /// time the server takes. (The session then counts as established only when the page says so itself.)
    private let releasesWhenSlow: Bool
    /// How many sessions the instance had established when this view's session was made.
    private(set) var epoch: Int?
    private var isRenewal = false

    init(broker: EmbedSessionBroker?, releasesWhenSlow: Bool = false) {
        hold = TurnHold(broker: broker)
        self.releasesWhenSlow = releasesWhenSlow
    }

    /// A view that goes away holds no turn.
    deinit { Self.giveBackWhenGone(hold) }

    private nonisolated static func giveBackWhenGone(_ hold: TurnHold) {
        if let held = hold.release() { hold.giveBack(held, established: false) }
    }

    /// The view's session ended: the next turn asks whether another view has renewed it already.
    func sessionEnded() { isRenewal = true }

    var holdsTurn: Bool { hold.current != nil }

    /// Waits for the turn. Without a broker the view always may mint.
    func takeTurn() async -> Turn {
        guard let broker = hold.broker else { return .mint(.init(token: 0, epoch: 0)) }
        let wasRenewal = isRenewal
        let seen = wasRenewal ? epoch : nil
        isRenewal = false
        abandonAll()
        switch await broker.takeTurn(seenEpoch: seen) {
        case .cancelled:
            // The wait ended without a session made: the next turn is still for a renewal.
            isRenewal = wasRenewal
            return .cancelled
        case .renewedByAnother:
            epoch = await broker.epoch
            return .renewed
        case .mint(let granted):
            hold.hold(granted)
            return .mint(granted)
        }
    }

    /// Call after every machine event: the turn ends when the machine is no longer minting or redeeming. A session was
    /// made when the page is loading or loaded; a failure made none. A slow page that has not committed yet keeps the
    /// turn: the redeem is not over.
    func settle(_ phase: WebConversationMachine.Phase) {
        guard hold.current != nil else { return }
        switch phase {
        case .slow:
            if releasesWhenSlow { finish(established: false) }
        case .loading(.minting), .loading(.redeeming), .signedOut: return
        case .loading(.waitingForReady), .ready: finish(established: true)
        default: finish(established: false)
        }
    }

    /// Gives back `granted`, and only that turn: a task that was cancelled after a newer task took the turn leaves the
    /// newer one alone.
    func abandon(_ granted: EmbedSessionBroker.Grant) {
        if let held = hold.release(token: granted.token) { hold.giveBack(held, established: false) }
    }

    /// Gives back whatever turn is held (the view closes or starts over).
    func abandonAll() {
        if let held = hold.release() { hold.giveBack(held, established: false) }
    }

    private func finish(established: Bool) {
        guard let held = hold.release() else { return }
        if established { epoch = held.epoch + 1 }
        hold.giveBack(held, established: established)
    }
}
