import Foundation
import Testing
import YakKit

@testable import Yak

@MainActor
private final class FakePage: ShellPage {
    var requests: [URLRequest] = []
    var reloads = 0
    func load(_ request: URLRequest) { requests.append(request) }
    func reload() { reloads += 1 }
}

/// Sleeps end when the test says so.
private actor Sleeps {
    private var waiting: [CheckedContinuation<Void, any Error>] = []
    func sleep() async throws { try await withCheckedThrowingContinuation { waiting.append($0) } }
    func endAll() {
        let ended = waiting
        waiting = []
        for sleep in ended { sleep.resume() }
    }
    var count: Int { waiting.count }
}

@MainActor
struct ShellModelTests {
    private let yak = URL(string: "https://yak.example.test")!
    private let page = FakePage()
    private let sleeps = Sleeps()
    private final class Clock { var now = Date(timeIntervalSince1970: 1_000) }
    private let clock = Clock()

    private func address(_ path: String) -> URL { URL(string: path, relativeTo: yak)!.absoluteURL }

    private func model(
        start: String = "/", kind: ShellLinks.Page = .yak, isOnline: Bool = true, on page: FakePage? = nil,
        turns: ShellSignInTurns = ShellSignInTurns(),
        code: @escaping @MainActor (String) async -> Result<DesktopSessionCode, ShellCodeProblem> = { _ in
            .failure(.failed)
        }
    ) -> ShellModel {
        let model = ShellModel(
            links: ShellLinks(instanceURL: yak, previewHostSuffix: "preview.example.test"), kind: kind,
            start: address(start), isOnline: isOnline, turns: turns, sessionCode: code, now: { [clock] in clock.now },
            sleep: { [sleeps] _ in try await sleeps.sleep() })
        model.page = page ?? self.page
        return model
    }

    private func settle(_ condition: () async -> Bool) async {
        for _ in 0..<1_000 where !(await condition()) { await Task.yield() }
    }

    private var redeemCode: DesktopSessionCode {
        DesktopSessionCode(redeemUrl: address("/desktop/session"), code: "secret", expiresAt: .distantFuture)
    }

    @Test func theRingKnowsTheWholeWait() async {
        let model = model()
        model.loadFailed()
        #expect(model.notice == .doesNotAnswer(seconds: 2) && model.retryWait == 2)
        await settle { await sleeps.count == 1 }
        await sleeps.endAll()
        await settle { model.notice == .doesNotAnswer(seconds: 1) }
        #expect(model.retryWait == 2)
        model.loadFailed()
        #expect(model.notice == .doesNotAnswer(seconds: model.retryWait) && model.retryWait > 2)
    }

    @Test func aLoginPageIsReplacedByACodeForTheWantedPage() async {
        var asked: [String] = []
        let model = model(start: "/threads/7") { path in
            asked.append(path)
            return .success(self.redeemCode)
        }
        #expect(page.requests.map(\.url) == [address("/threads/7")])
        #expect(!model.mayShow(address("/login"), method: "GET"))
        #expect(!model.mayShow(address("/login"), method: "GET"))
        await settle { page.requests.count == 2 }
        #expect(asked == ["/threads/7"])
        #expect(page.requests.last?.httpMethod == "POST")
        #expect(model.mayShow(address("/desktop/session"), method: "POST"))
        #expect(model.mayShow(address("/threads/7"), method: "GET"))
        model.pageShown(address("/threads/7"))
        #expect(model.notice == nil)
        #expect(!model.mayShow(address("/desktop/session"), method: "POST"))
    }

    @Test func aLoginPageRightAfterACodeSaysThatItCouldNotSignIn() async {
        let model = model { _ in .success(self.redeemCode) }
        _ = model.mayShow(address("/login"), method: "GET")
        await settle { page.requests.count == 2 }
        model.pageShown(address("/"))
        model.addressChanged(address("/login"))
        #expect(model.notice == .couldNotSignIn)
    }

    @Test func twoWindowsOfAYakSignInOnce() async {
        var asked: [String] = []
        let turns = ShellSignInTurns()
        let code: @MainActor (String) async -> Result<DesktopSessionCode, ShellCodeProblem> = { path in
            asked.append(path)
            return .success(self.redeemCode)
        }
        let panePage = FakePage()
        let main = model(turns: turns, code: code)
        let pane = model(start: "/threads/abc12345#panel=preview", on: panePage, turns: turns, code: code)
        #expect(!main.mayShow(address("/login"), method: "GET"))
        #expect(!pane.mayShow(address("/login"), method: "GET"))
        await settle { page.requests.count == 2 }
        #expect(asked == ["/"])
        #expect(panePage.requests.count == 1)
        main.pageShown(address("/"))
        await settle { panePage.requests.count == 2 }
        #expect(panePage.requests.last?.httpMethod == "GET")
        #expect(panePage.requests.last?.url == address("/threads/abc12345#panel=preview"))
        #expect(asked == ["/"])
        pane.pageShown(address("/threads/abc12345#panel=preview"))
        #expect(pane.notice == nil)
    }

    @Test func aWindowSignsInItselfWhenTheOtherOneCouldNot() async {
        let turns = ShellSignInTurns()
        let panePage = FakePage()
        let main = model(turns: turns) { _ in .success(self.redeemCode) }
        let pane = model(on: panePage, turns: turns) { _ in .success(self.redeemCode) }
        _ = main.mayShow(address("/login"), method: "GET")
        _ = pane.mayShow(address("/login"), method: "GET")
        await settle { page.requests.count == 2 }
        #expect(!main.mayShow(status: 403, of: address("/desktop/session")))
        await settle { panePage.requests.count == 2 }
        #expect(panePage.requests.last?.httpMethod == "POST")
    }

    @Test func aWindowThatClosesDuringItsSignInLetsTheOtherOneSignIn() async {
        let turns = ShellSignInTurns()
        let panePage = FakePage()
        var hasAsked = false
        var main: ShellModel? = model(turns: turns) { _ in
            hasAsked = true
            try? await self.sleeps.sleep()
            return .success(self.redeemCode)
        }
        let pane = model(on: panePage, turns: turns) { _ in .success(self.redeemCode) }
        _ = main?.mayShow(address("/login"), method: "GET")
        _ = pane.mayShow(address("/login"), method: "GET")
        await settle { hasAsked }
        #expect(panePage.requests.count == 1)
        main = nil
        await settle { panePage.requests.count == 2 }
        #expect(panePage.requests.last?.httpMethod == "POST")
        await sleeps.endAll()
    }

    @Test func aLinkDuringASignInGetsACodeOfItsOwn() async {
        var asked: [String] = []
        let model = model { path in
            asked.append(path)
            if asked.count == 1 { try? await self.sleeps.sleep() }
            return .success(self.redeemCode)
        }
        _ = model.mayShow(address("/login"), method: "GET")
        await settle { asked.count == 1 }
        model.open(address("/threads/7"))
        #expect(!model.mayShow(address("/login"), method: "GET"))
        await settle { page.requests.last?.httpMethod == "POST" }
        #expect(asked == ["/", "/threads/7"])
        #expect(model.notice != .couldNotSignIn)
        await sleeps.endAll()
    }

    @Test func aYakThatWasTooOldIsAskedAgainWhenTheAppIsBack() async {
        let model = model { _ in .failure(.yakTooOld) }
        _ = model.mayShow(address("/login"), method: "GET")
        await settle { model.notice == .yakTooOld }
        model.appResigned()
        model.appBecameActive()
        #expect(page.requests.count == 2)
        #expect(model.notice == .opening(isSlow: false))
    }

    @Test func aRefusedCodeSaysThatItCouldNotSignIn() async {
        let model = model { _ in .success(self.redeemCode) }
        _ = model.mayShow(address("/login"), method: "GET")
        await settle { page.requests.count == 2 }
        #expect(!model.mayShow(status: 403, of: address("/desktop/session")))
        #expect(model.notice == .couldNotSignIn)
    }

    @Test(arguments: [
        (ShellCodeProblem.signedOut, ShellModel.Notice.signedOut), (.yakTooOld, .yakTooOld), (.appTooOld, .appTooOld),
        (.failed, .couldNotSignIn), (.unreachable, .doesNotAnswer(seconds: 2)),
    ])
    func eachReasonForNoCodeHasItsNotice(_ problem: ShellCodeProblem, _ notice: ShellModel.Notice) async {
        let model = model { _ in .failure(problem) }
        _ = model.mayShow(address("/login"), method: "GET")
        await settle { model.notice == notice }
        #expect(model.notice == notice)
    }

    @Test func aYakThatDoesNotAnswerIsAskedAgainForThePageThatFailed() async {
        let model = model()
        model.pageShown(address("/threads/1"))
        model.loadFailed(address("/threads/2"))
        // WebKit puts the address of the page before back.
        model.addressChanged(address("/threads/1"))
        #expect(model.notice == .doesNotAnswer(seconds: 2))
        await settle { await sleeps.count > 0 }
        await sleeps.endAll()
        await settle { model.notice == .doesNotAnswer(seconds: 1) }
        await settle { await sleeps.count > 0 }
        await sleeps.endAll()
        await settle { page.requests.count == 2 }
        #expect(model.notice == .doesNotAnswer(seconds: nil))
        #expect(page.requests.last?.url == address("/threads/2"))
    }

    @Test func aProxyErrorDuringAReleaseIsAYakThatDoesNotAnswer() {
        let model = model()
        #expect(!model.mayShow(status: 502, of: address("/")))
        #expect(model.notice == .doesNotAnswer(seconds: 2))
        #expect(model.mayShow(status: 404, of: address("/threads/x")))
    }

    @Test func theServersPageForAnUpdateShows() {
        let model = model()
        #expect(model.mayShow(status: 503, of: address("/threads/1"), isUpdating: true))
        model.pageShown(address("/threads/1"))
        #expect(model.notice == nil)
        #expect(model.showsUpdatePage)
        #expect(model.mayShow(status: 200, of: address("/threads/1")))
        #expect(!model.showsUpdatePage)
    }

    @Test func anUpdateDuringTheSignInIsTriedAgain() {
        let model = model()
        #expect(!model.mayShow(status: 503, of: address("/desktop/session"), isUpdating: true))
        #expect(model.notice == .doesNotAnswer(seconds: 2))
        #expect(!model.showsUpdatePage)
    }

    @Test func theConnectionComingBackLoadsThePage() {
        let model = model(isOnline: false)
        model.loadFailed(address("/"))
        #expect(model.notice == .offline)
        model.networkChanged(isOnline: true)
        #expect(page.requests.count == 2)
    }

    @Test func aPageThatShowsStaysWhenTheConnectionGoes() {
        let model = model()
        model.pageShown(address("/"))
        model.networkChanged(isOnline: false)
        model.networkChanged(isOnline: true)
        #expect(model.notice == nil)
        #expect(page.requests.count == 1)
    }

    @Test func aPageThatIosEndedLoadsAgain() {
        let model = model()
        model.pageShown(address("/threads/3"))
        model.pageEnded()
        #expect(page.reloads == 1)
        model.pageEnded()
        #expect(model.notice == .stopped)
    }

    @Test func aPageThatIosEndedInTheBackgroundLoadsWhenTheAppReturns() {
        let model = model()
        model.pageShown(address("/threads/3"))
        model.appResigned()
        model.pageEnded()
        #expect(page.requests.count == 1)
        model.appBecameActive()
        #expect(page.requests.last?.url == address("/threads/3"))
    }

    @Test func openingForLongOffersATryAgain() async {
        let model = model()
        await settle { await sleeps.count > 0 }
        await sleeps.endAll()
        await settle { model.notice == .opening(isSlow: true) }
        #expect(model.notice == .opening(isSlow: true))
    }

    @Test func aLinkOpensOnlyThisYak() {
        let model = model()
        model.open(URL(string: "https://other.example.test/threads/7")!)
        model.open(address("/login"))
        #expect(page.requests.count == 1)
        model.open(address("/threads/7"))
        #expect(page.requests.last?.url == address("/threads/7"))
    }
}
