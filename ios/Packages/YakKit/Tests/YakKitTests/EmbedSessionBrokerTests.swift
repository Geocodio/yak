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
    try? await Task.sleep(for: .milliseconds(50))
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
