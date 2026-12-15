import Foundation
import Testing

@testable import YakKit

@Test func oneTurnAtATimeAndTheNextOneWaits() async {
    let broker = EmbedSessionBroker()
    guard case .mint(let first) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    let order = Order()
    let waiting = Task {
        let turn = await broker.takeTurn(seenEpoch: nil)
        await order.add("second")
        return turn
    }
    await waitUntil { await broker.waitingCount == 1 }
    #expect(await order.items.isEmpty)
    await broker.finishTurn(token: first.token, established: true)
    guard case .mint(let second) = await waiting.value else {
        Issue.record("no second turn")
        return
    }
    #expect(second.epoch == 1 && second.token != first.token)
    await broker.finishTurn(token: second.token, established: false)
}

@Test func twoViewsWithOneExpiryMintOnceAndBothRecover() async {
    let broker = EmbedSessionBroker()
    // Both views loaded under epoch 0 and both see the session end.
    guard case .mint(let loaded) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    await broker.finishTurn(token: loaded.token, established: true)
    let seenByBoth = await broker.epoch
    let mints = Counter()
    func renew() async -> Bool {
        switch await broker.takeTurn(seenEpoch: seenByBoth) {
        case .mint(let grant):
            await mints.add()
            await broker.finishTurn(token: grant.token, established: true)
            return true
        case .renewedByAnother: return true
        case .cancelled: return false
        }
    }
    async let first = renew()
    async let second = renew()
    let (didFirst, didSecond) = await (first, second)
    #expect(didFirst && didSecond)
    #expect(await mints.count == 1)
}

@Test func aTurnThatIsNeverFinishedEndsByItselfAndTheNextViewMints() async {
    let broker = EmbedSessionBroker(holdLimit: .milliseconds(50))
    guard case .mint = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    guard case .mint(let next) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("blocked")
        return
    }
    #expect(next.epoch == 0)
    await broker.finishTurn(token: next.token, established: false)
}

@Test func aFinishWithAnOldTokenChangesNothing() async {
    let broker = EmbedSessionBroker(holdLimit: .milliseconds(30))
    guard case .mint(let old) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    guard case .mint(let current) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("blocked")
        return
    }
    await broker.finishTurn(token: old.token, established: true)
    #expect(await broker.epoch == 0)
    await broker.finishTurn(token: current.token, established: true)
    #expect(await broker.epoch == 1)
}

private actor Order {
    var items: [String] = []
    func add(_ item: String) { items.append(item) }
}

private actor Counter {
    var count = 0
    func add() { count += 1 }
}

@Test func threeWaitersOneCancelledOneStaleEveryLiveWaiterIsServedAtOnce() async {
    let broker = EmbedSessionBroker()
    guard case .mint(let holder) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    // The stale one lost its session at epoch 0; the live one needs a mint; the third is cancelled while it waits.
    let stale = Task { await broker.takeTurn(seenEpoch: 0) }
    let live = Task { await broker.takeTurn(seenEpoch: nil) }
    let cancelled = Task { await broker.takeTurn(seenEpoch: nil) }
    await waitUntil { await broker.waitingCount == 3 }
    cancelled.cancel()
    #expect(await cancelled.value == .cancelled)
    #expect(await broker.waitingCount == 2)
    await broker.finishTurn(token: holder.token, established: true)
    // Both waiters look again at once, in either order. The live one gets the turn; the stale one finds the session
    // renewed, whether it looks before the live one takes the turn or waits for it to end.
    guard case .mint(let next) = await live.value else {
        Issue.record("the live waiter got no turn")
        return
    }
    #expect(next.epoch == 1)
    await broker.finishTurn(token: next.token, established: false)
    #expect(await stale.value == .renewedByAnother)
    #expect(await broker.waitingCount == 0)
}

@Test func aTaskCancelledBeforeItWaitsHoldsNothing() async {
    let broker = EmbedSessionBroker()
    guard case .mint(let holder) = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("no turn")
        return
    }
    let task = Task {
        withUnsafeCurrentTask { $0?.cancel() }
        return await broker.takeTurn(seenEpoch: nil)
    }
    #expect(await task.value == .cancelled)
    await broker.finishTurn(token: holder.token, established: false)
    guard case .mint = await broker.takeTurn(seenEpoch: nil) else {
        Issue.record("the turn is blocked")
        return
    }
}
