import Foundation

@testable import QuickCore
@testable import YakKit

/// A clock the test steps by hand: sleepers wake, in order of their deadline, when `advance(by:)` reaches them.
final class SteppedClock: YakClock, @unchecked Sendable {
    private struct Sleeper {
        let identifier: Int
        let deadline: Duration
        let continuation: CheckedContinuation<Void, any Error>
    }

    private let lock = NSLock()
    private var elapsed: Duration = .zero
    private var sleepers: [Sleeper] = []
    private var next = 0

    func now() -> Date { Date(timeIntervalSince1970: 1_800_000_000 + Double(elapsed.components.seconds)) }
    var sleeperCount: Int { lock.withLock { sleepers.count } }

    func sleep(for duration: Duration) async throws {
        let identifier = lock.withLock {
            next += 1
            return next
        }
        try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Void, any Error>) in
                let isCancelled = lock.withLock {
                    if Task.isCancelled { return true }
                    sleepers.append(
                        Sleeper(identifier: identifier, deadline: elapsed + duration, continuation: continuation))
                    return false
                }
                if isCancelled { continuation.resume(throwing: CancellationError()) }
            }
        } onCancel: {
            let removed = lock.withLock { () -> Sleeper? in
                guard let index = sleepers.firstIndex(where: { $0.identifier == identifier }) else { return nil }
                return sleepers.remove(at: index)
            }
            removed?.continuation.resume(throwing: CancellationError())
        }
    }

    func advance(by duration: Duration) async {
        let target = lock.withLock { elapsed + duration }
        while true {
            let due = lock.withLock { () -> Sleeper? in
                guard let first = sleepers.filter({ $0.deadline <= target }).min(by: { $0.deadline < $1.deadline })
                else {
                    elapsed = target
                    return nil
                }
                sleepers.removeAll { $0.identifier == first.identifier }
                elapsed = max(elapsed, first.deadline)
                return first
            }
            guard let due else { return }
            due.continuation.resume()
            for _ in 0..<50 { await Task.yield() }
        }
    }
}
