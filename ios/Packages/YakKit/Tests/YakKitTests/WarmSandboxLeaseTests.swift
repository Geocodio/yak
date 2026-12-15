import Foundation
import Testing

@testable import YakKit

private actor FakeWarmupService: SandboxWarmupService {
    enum Call: Equatable {
        case ask(String, String)
        case release(String)
    }

    private(set) var calls: [Call] = []
    var answer: SandboxWarmupAnswer = .other
    var answers: [String: SandboxWarmupAnswer] = [:]

    func setAnswer(_ answer: SandboxWarmupAnswer) { self.answer = answer }
    func setAnswer(_ answer: SandboxWarmupAnswer, for repo: String) { answers[repo] = answer }

    func askForWarmSandbox(repo: String, holder: String) async -> SandboxWarmupAnswer {
        calls.append(.ask(repo, holder))
        return answers[repo] ?? answer
    }

    func releaseWarmSandbox(holder: String) async { calls.append(.release(holder)) }
}

@MainActor
private struct Rig {
    let service = FakeWarmupService()
    let clock = ManualClock()
    let holder = UUID()
    let lease: WarmSandboxLease

    init() {
        lease = WarmSandboxLease(service: service, clock: clock, holder: holder)
    }

    var id: String { holder.uuidString }

    /// Lets the queued requests run: yields until the number of calls stops changing for a while, up to a bound.
    func settle() async {
        var last = -1
        var stableRounds = 0
        let deadline = ContinuousClock.now + TestTiming.defaultTimeout
        while stableRounds < 30, ContinuousClock.now < deadline {
            await Task.yield()
            let count = await service.calls.count
            if count == last { stableRounds += 1 } else { stableRounds = 0 }
            last = count
        }
    }

    func calls() async -> [FakeWarmupService.Call] {
        await settle()
        return await service.calls
    }

    /// Types, waits out the pause and returns once the first ask went out.
    func holdLease(repo: String = "a/b") async {
        lease.update(repo: repo, hasText: true)
        await clock.waitForSleepers(1)
        await clock.advance(by: WarmSandboxLease.debounce)
        _ = await calls()
    }
}

@MainActor @Test func asksAfterAPauseInTyping() async {
    let rig = Rig()
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    await rig.clock.advance(by: .milliseconds(399))
    #expect(await rig.calls().isEmpty)
    await rig.clock.advance(by: .milliseconds(1))
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
}

@MainActor @Test func typingAgainRestartsThePause() async {
    let rig = Rig()
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    await rig.clock.advance(by: .milliseconds(300))
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.settle()
    await rig.clock.advance(by: .milliseconds(300))
    #expect(await rig.calls().isEmpty)
    await rig.clock.advance(by: .milliseconds(100))
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
}

@MainActor @Test func asksNothingWithoutTextOrRepository() async {
    let rig = Rig()
    rig.lease.update(repo: "a/b", hasText: false)
    rig.lease.update(repo: nil, hasText: true)
    await rig.clock.advance(by: .seconds(5))
    #expect(await rig.calls().isEmpty)
}

@MainActor @Test func renewsEveryTwentySecondsAndNoSoonerNorTwiceForTyping() async {
    let rig = Rig()
    await rig.holdLease()
    // More typing while the lease is held asks nothing new.
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    await rig.clock.advance(by: .seconds(19))
    #expect(await rig.calls().count == 1)
    await rig.clock.advance(by: .seconds(1))
    #expect(await rig.calls().count == 2)
    await rig.clock.advance(by: .seconds(20))
    #expect(await rig.calls() == Array(repeating: .ask("a/b", rig.id), count: 3))
}

@MainActor @Test func clearingTheTextReleasesAtOnceAndStopsRenewing() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.update(repo: "a/b", hasText: false)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id)])
    await rig.clock.advance(by: .seconds(60))
    #expect(await rig.calls().count == 2)
}

@MainActor @Test func changingTheRepositoryReleasesThenAsksForTheNewOneAfterThePause() async {
    let rig = Rig()
    await rig.holdLease(repo: "a/b")
    rig.lease.update(repo: "c/d", hasText: true)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id)])
    await rig.clock.waitForSleepers(1)
    await rig.clock.advance(by: WarmSandboxLease.debounce)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id), .ask("c/d", rig.id)])
}

@MainActor @Test func dismissingReleasesAndCancelsEveryTimer() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.stop()
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id)])
    await rig.clock.advance(by: .seconds(120))
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.advance(by: .seconds(120))
    #expect(await rig.calls().count == 2)
    #expect(rig.clock.sleeperDeadlines.isEmpty)
}

@MainActor @Test func dismissingBeforeThePauseEndsAsksAndReleasesNothing() async {
    let rig = Rig()
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    rig.lease.stop()
    await rig.clock.advance(by: .seconds(5))
    #expect(await rig.calls().isEmpty)
}

@MainActor @Test func sendingReleasesNothingAndStopsRenewing() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.markSent()
    rig.lease.stop()
    await rig.clock.advance(by: .seconds(120))
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
    #expect(rig.clock.sleeperDeadlines.isEmpty)
}

@MainActor @Test func backgroundReleasesAndComingBackAsksAtOnce() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.setVisible(false)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id)])
    // Typing in the background asks nothing.
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.advance(by: .seconds(60))
    #expect(await rig.calls().count == 2)
    rig.lease.setVisible(true)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .release(rig.id), .ask("a/b", rig.id)])
}

@MainActor @Test func comingBackWithoutTextAsksNothing() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.setVisible(false)
    rig.lease.update(repo: "a/b", hasText: false)
    rig.lease.setVisible(true)
    #expect(await rig.calls().count == 2)
}

@MainActor @Test func offStopsAskingForTheLifeOfTheComposer() async {
    let rig = Rig()
    await rig.service.setAnswer(.off)
    await rig.holdLease()
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
    await rig.clock.advance(by: .seconds(60))
    rig.lease.update(repo: "c/d", hasText: true)
    rig.lease.setVisible(false)
    rig.lease.setVisible(true)
    rig.lease.update(repo: "a/b", hasText: false)
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.advance(by: .seconds(60))
    rig.lease.stop()
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
}

@MainActor @Test func aRefusedRepositoryIsNotRenewedUntilTheRepositoryChanges() async {
    let rig = Rig()
    await rig.service.setAnswer(.rejected, for: "a/b")
    await rig.holdLease(repo: "a/b")
    await rig.clock.advance(by: .seconds(60))
    rig.lease.update(repo: "a/b", hasText: true)
    rig.lease.setVisible(false)
    rig.lease.setVisible(true)
    await rig.clock.advance(by: .seconds(60))
    #expect(await rig.calls() == [.ask("a/b", rig.id)])
    rig.lease.update(repo: "c/d", hasText: true)
    await rig.settle()
    await rig.clock.advance(by: WarmSandboxLease.debounce)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .ask("c/d", rig.id)])
}

@MainActor @Test func aPendingAskIsDroppedWhileSendingButAHeldLeaseStays() async {
    let rig = Rig()
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    rig.lease.cancelPendingAsk()
    await rig.clock.advance(by: .seconds(5))
    #expect(await rig.calls().isEmpty)
    await rig.holdLease(repo: "a/b")
    rig.lease.cancelPendingAsk()
    await rig.clock.advance(by: .seconds(20))
    #expect(await rig.calls() == [.ask("a/b", rig.id), .ask("a/b", rig.id)])
}

@MainActor @Test func aLeaseResumesAfterASendThatDidNotStand() async {
    let rig = Rig()
    await rig.holdLease()
    rig.lease.markSent()
    rig.lease.resume()
    rig.lease.update(repo: "a/b", hasText: true)
    await rig.clock.waitForSleepers(1)
    await rig.clock.advance(by: WarmSandboxLease.debounce)
    #expect(await rig.calls() == [.ask("a/b", rig.id), .ask("a/b", rig.id)])
}
