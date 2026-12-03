import Foundation

/// Turns for making the instance's embed session. Every web view of an instance (the thread's, a Deployments or PR
/// reviews frame, another window's) shares one cookie jar, and a redeem replaces the session the others hold. So one
/// view mints and redeems at a time, and a view whose session ended asks first whether another view has made a newer
/// one since: it then loads its page again instead of minting a second time.
public actor EmbedSessionBroker {
    /// A turn to mint and redeem. `epoch` is how many sessions had been established when it began.
    public struct Grant: Sendable, Equatable {
        public let token: Int
        public let epoch: Int

        public init(token: Int, epoch: Int) {
            self.token = token
            self.epoch = epoch
        }
    }

    public enum Turn: Sendable, Equatable {
        case mint(Grant)
        /// Another view established a newer session than the one this view had: load the page again, mint nothing.
        case renewedByAnother
        /// The waiting task was cancelled; it holds no turn.
        case cancelled
    }

    /// The most a view may keep the turn, so a view that goes away before it finishes cannot block the others.
    public static let defaultHoldLimit: Duration = .seconds(45)

    public private(set) var epoch = 0
    private var holder: Int?
    private var nextToken = 0
    private var waiters: [Int: CheckedContinuation<Void, Never>] = [:]
    private var nextWaiterID = 0
    private var holdTimer: Task<Void, Never>?
    private let holdLimit: Duration
    private let sleep: @Sendable (Duration) async throws -> Void

    public init(
        holdLimit: Duration = EmbedSessionBroker.defaultHoldLimit,
        sleep: @escaping @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }
    ) {
        self.holdLimit = holdLimit
        self.sleep = sleep
    }

    /// Waits for the turn. `seenEpoch` is the epoch of the session the view lost: when a newer one exists by the time
    /// the turn comes, the answer is `.renewedByAnother`. A view that has no session yet passes nil and always mints.
    public func takeTurn(seenEpoch: Int?) async -> Turn {
        while holder != nil {
            await waitForFinish()
            if Task.isCancelled { return .cancelled }
        }
        if Task.isCancelled { return .cancelled }
        if let seenEpoch, epoch > seenEpoch { return .renewedByAnother }
        nextToken += 1
        let token = nextToken
        holder = token
        holdTimer?.cancel()
        holdTimer = Task { [weak self, holdLimit, sleep] in
            do { try await sleep(holdLimit) } catch { return }
            await self?.finishTurn(token: token, established: false)
        }
        return .mint(Grant(token: token, epoch: epoch))
    }

    /// Gives the turn back. `established` is true when the redeem made a session, which newer than every older one.
    /// The turn of a token that already ended (it timed out) does nothing.
    public func finishTurn(token: Int, established: Bool) {
        guard holder == token else { return }
        holder = nil
        holdTimer?.cancel()
        holdTimer = nil
        if established { epoch += 1 }
        // Every waiter looks again: one takes the turn, the others see it taken, and a waiter that finds the session
        // renewed leaves the turn free for the next.
        let waiting = waiters
        waiters = [:]
        for continuation in waiting.values { continuation.resume() }
    }

    /// Waits until a turn finishes or the task is cancelled; a cancelled waiter is taken out of the queue at once.
    private func waitForFinish() async {
        nextWaiterID += 1
        let id = nextWaiterID
        await withTaskCancellationHandler {
            await withCheckedContinuation { (continuation: CheckedContinuation<Void, Never>) in
                if Task.isCancelled {
                    continuation.resume()
                } else {
                    waiters[id] = continuation
                }
            }
        } onCancel: {
            Task { await self.cancelWaiter(id) }
        }
    }

    private func cancelWaiter(_ id: Int) {
        waiters.removeValue(forKey: id)?.resume()
    }

    /// How many tasks wait for a turn.
    public var waitingCount: Int { waiters.count }
}
