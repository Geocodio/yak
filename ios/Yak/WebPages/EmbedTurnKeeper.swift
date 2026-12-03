import Foundation
import YakKit

/// One web view's side of `EmbedSessionBroker`: it takes the turn to mint, keeps it while the code is redeemed, and
/// hands it back once the redeem has made a session or failed. It also remembers which session the view holds, so a view
/// whose session ended can tell that another view of the instance already made a newer one.
@MainActor
final class EmbedTurnKeeper {
    private let broker: EmbedSessionBroker?
    /// How many sessions the instance had established when this view's session was made.
    private(set) var epoch: Int?
    private var grant: EmbedSessionBroker.Grant?
    private var isRenewal = false

    init(broker: EmbedSessionBroker?) { self.broker = broker }

    /// The view's session ended: the next turn asks whether another view has renewed it already.
    func sessionEnded() { isRenewal = true }

    /// True when this view may mint now; false when another view already made a newer session, and the page only needs
    /// to load again.
    func takeTurn() async -> Bool {
        guard let broker else { return true }
        let seen = isRenewal ? epoch : nil
        isRenewal = false
        release(established: false)
        switch await broker.takeTurn(seenEpoch: seen) {
        case .renewedByAnother:
            epoch = await broker.epoch
            return false
        case .mint(let granted):
            grant = granted
            return true
        }
    }

    /// Call after every machine event: the turn ends when the machine is no longer minting or redeeming. A session was
    /// made when the page is loading or loaded; a failure made none.
    func settle(_ phase: WebConversationMachine.Phase) {
        guard grant != nil else { return }
        switch phase {
        case .loading(.minting), .loading(.redeeming), .signedOut: return
        case .loading(.waitingForReady), .slow, .ready: release(established: true)
        default: release(established: false)
        }
    }

    /// The view goes away or starts over with its turn in hand.
    func abandon() { release(established: false) }

    private func release(established: Bool) {
        guard let held = grant, let broker else { return }
        grant = nil
        if established { epoch = held.epoch + 1 }
        Task { await broker.finishTurn(token: held.token, established: established) }
    }
}
