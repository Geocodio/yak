import Foundation
import Testing
import WebKit
import YakKit

@testable import Yak

@MainActor
struct AppModelTests {
    private let files = InMemoryFileStore()

    private func makeModel(_ rig: PushRig) -> AppModel {
        let transport = rig.transport
        return AppModel(
            instances: rig.instances, tokens: rig.tokens,
            makeClient: {
                APIClient(baseURL: $0, token: nil, transport: transport, appVersion: "1", systemDescription: "Test")
            },
            push: rig.push, files: files)
    }

    /// Shows the Yak named "other", the last one that was paired.
    private func start(_ rig: PushRig) async throws -> AppModel {
        for yak in [rig.home, rig.other] {
            try files.write(
                Data("x".utf8), to: "\(InstanceFolders.offlineCopies(yak.id))/thread", protection: .untilFirstUnlock)
            for old in ["cache/threads/a", "cache/lists/a", "cache/new-thread.json", "outbox/items.json"] {
                try files.write(
                    Data("x".utf8), to: "\(InstanceFolders.folder(yak.id))/\(old)", protection: .untilFirstUnlock)
            }
            try files.write(Data("x".utf8), to: "\(InstanceFolders.folder(yak.id))/note", protection: .untilFirstUnlock)
        }
        let model = makeModel(rig)
        await model.start()
        await model.finishingStart?.value
        #expect(model.route == .yak(try #require(model.yaks.first { $0.id == rig.other.id })))
        return model
    }

    private var meWithPreviews: String {
        PushRig.me.replacingOccurrences(
            of: #""needsYouCount":0,"#, with: #""needsYouCount":0,"previews":{"hostSuffix":"preview.example.com"},"#)
    }

    private func holdsNote(of yak: Instance) -> Bool {
        (try? files.read("\(InstanceFolders.folder(yak.id))/note")) != nil
    }

    @Test func aStartErasesTheConversationsThatTheOldAppSaved() async throws {
        let rig = try await PushRig()
        _ = try await start(rig)
        #expect((try? files.read("\(InstanceFolders.offlineCopies(rig.home.id))/thread")) == nil)
        for old in ["cache/threads/a", "cache/lists/a", "cache/new-thread.json", "outbox/items.json"] {
            #expect((try? files.read("\(InstanceFolders.folder(rig.home.id))/\(old)")) == nil)
        }
        #expect(holdsNote(of: rig.home))
    }

    @Test func aPaneWindowOpensBeforeTheYaksAnswer() async throws {
        let rig = try await PushRig()
        // The Yaks answer only once the test lets them.
        let (answers, letAnswer) = AsyncStream.makeStream(of: Void.self)
        await rig.transport.beforeAnswer(to: "GET me") { _ in for await _ in answers {} }
        Task {
            try? await Task.sleep(for: .seconds(20))
            letAnswer.finish()
        }
        let model = makeModel(rig)
        let started = ContinuousClock.now
        await model.start()
        #expect(started.duration(to: .now) < .seconds(15))
        #expect(model.makePane(try #require(PaneWindow(yak: rig.home.id, threadID: "abc12345", pane: "files"))) != nil)
        letAnswer.finish()
        await model.finishingStart?.value
    }

    @Test func aRemovedYakLeavesNothingAndTheNextOneShows() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await model.remove(rig.other)
        #expect(
            await rig.transport.recorded.contains { $0.route.hasPrefix("DELETE") && $0.host == "other.example.com" })
        #expect(try rig.tokens.token(for: rig.other.id) == nil)
        #expect(!holdsNote(of: rig.other))
        #expect(holdsNote(of: rig.home))
        #expect(model.yaks.map(\.id) == [rig.home.id])
        #expect(model.route == .yak(try #require(model.yaks.first)))
    }

    @Test func aYakThatForgotThisPhoneIsSignedOutAndStaysInTheList() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await rig.transport.on("GET me", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await model.refreshYaks()
        #expect(try rig.tokens.token(for: rig.other.id) == nil)
        #expect(!holdsNote(of: rig.other))
        #expect(model.shell?.notice == .signedOut)
        #expect(model.yaks.count == 2)
        #expect(model.signedOut == [rig.home.id, rig.other.id])
    }

    @Test func theOfferOfNotificationsEndsWithEitherAnswer() async throws {
        let rig = try await PushRig(.notDetermined)
        let model = try await start(rig)
        #expect(model.notificationOffer == nil)
        await model.offerNotifications(for: rig.home)
        #expect(model.notificationOffer?.id == rig.home.id)
        model.declineNotificationOffer()
        #expect(model.notificationOffer == nil)
        #expect(rig.permission.requests == 0)
        await model.offerNotifications(for: rig.home)
        await model.acceptNotificationOffer()
        #expect(model.notificationOffer == nil)
        #expect(rig.permission.requests == 1)
        // iOS asks a person only one time, so there is nothing left to offer.
        await model.offerNotifications(for: rig.other)
        #expect(model.notificationOffer == nil)
    }

    @Test func aFinishedPairingOffersNotifications() async throws {
        let rig = try await PushRig(.notDetermined)
        let model = try await start(rig)
        await rig.transport.on(
            "GET instance", status: 200,
            body: #"{"yak":true,"name":"New Yak","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true}}"#)
        await rig.transport.on(
            "POST device/pair", status: 200,
            body: """
                {"device":{"id":1,"kind":"phone","name":"Test phone"},"token":"paired",
                 "user":{"email":"person@example.test","id":1,"name":"Test Person"}}
                """)
        await rig.transport.on(
            "GET me", status: 200, body: PushRig.me.replacingOccurrences(of: "yak.example.com", with: "new.example.com")
        )
        await model.open(try #require(URL(string: "yak://pair?url=https://new.example.com&code=ABCD1234")))
        #expect(model.notificationOffer == nil)
        await model.confirmLinkPairing()
        try await wait { model.notificationOffer?.url.host() == "new.example.com" }
    }

    @Test func aYakThatDidNotSayWhetherItCanPushIsAskedBeforeTheOffer() async throws {
        let rig = try await PushRig(.notDetermined)
        let model = try await start(rig)
        let new = try await rig.instances.add(
            url: try #require(URL(string: "https://new.example.com")), name: "New Yak", userName: "Test person",
            token: "new")
        #expect(new.push == nil)
        await model.offerNotifications(for: new)
        #expect(model.notificationOffer == nil)
        await rig.transport.on(
            "GET me", status: 200, body: PushRig.me.replacingOccurrences(of: "yak.example.com", with: "new.example.com")
        )
        await model.offerNotifications(for: new)
        #expect(model.notificationOffer?.id == new.id)
    }

    @Test func scanningAgainFromTheSettingsOpensNoSecondSheetBehindThem() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        model.showsSettings = true
        model.scanAgain()
        #expect(model.wantsScanner)
        #expect(model.showsConnect == false)
        model.showsSettings = false
        model.scanAgain()
        #expect(model.showsConnect)
    }

    @Test func aPreviewTappedBeforeTheYakNamedItsPreviewsOpensOverTheYak() async throws {
        let rig = try await PushRig()
        await rig.transport.on("GET me", status: 503, body: "{}")
        let model = try await start(rig)
        let shell = try #require(model.shell)
        #expect(shell.links.previewHostSuffix == nil)
        await rig.transport.on("GET me", status: 200, body: meWithPreviews)
        let preview = try #require(URL(string: "https://branch.preview.example.com/"))
        shell.onRoute(.otherApp, preview)
        try await wait { model.over != nil }
        #expect(model.over?.address == preview)
    }

    @Test func aPreviewTappedEarlyInAPaneWindowOpensThereAlsoWhenAnotherYakShows() async throws {
        let rig = try await PushRig()
        await rig.transport.on("GET me", status: 503, body: "{}")
        let model = try await start(rig)
        let window = try #require(PaneWindow(yak: rig.home.id, threadID: "abc12345", pane: "files"))
        let pane = try #require(model.makePane(window))
        await rig.transport.on("GET me", status: 200, body: meWithPreviews)
        let preview = try #require(URL(string: "https://branch.preview.example.com/"))
        pane.shell.onRoute(.otherApp, preview)
        try await wait { pane.over != nil }
        #expect(pane.over?.address == preview && model.over == nil)
    }

    @Test func aPaneWindowStaysOnItsThreadAndSendsTheRestToTheMainWindow() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        var opened: [PaneWindow] = []
        var mainWindowCount = 0
        model.showPane = { opened.append($0) }
        model.showMainWindow = { mainWindowCount += 1 }
        let main = try #require(model.shell)
        main.onMessage(.openPane(threadID: "abc12345", pane: "preview"))
        main.onMessage(.openPane(threadID: "../login", pane: "preview"))
        #expect(opened.map(\.path) == ["/threads/abc12345#panel=preview"])

        let window = try #require(opened.first)
        let pane = try #require(model.makePane(window))
        #expect(pane.shell.address.path() == "/threads/abc12345")
        await model.show(rig.home)
        #expect(pane.shell.address.path() == "/threads/abc12345")
        pane.shell.onRoute(.over, rig.other.url.appending(path: "files/1"))
        #expect(pane.over != nil && model.over == nil)
        pane.shell.onMessage(.closeWindow)
        #expect(pane.isClosed)
        pane.shell.onMessage(.openInMain(path: "/threads/new"))
        try await wait { model.shell?.address.path() == "/threads/new" }
        #expect(model.route == .yak(try #require(model.yaks.first { $0.id == rig.other.id })))
        #expect(mainWindowCount > 0)
    }

    @Test func aThreadHoldsItsNotificationsBackOnlyWhileTheMainWindowIsInFront() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let page = rig.other.url.appending(path: "threads/abc12345")
        model.shell?.open(page)
        model.shell?.pageShown(page)
        #expect(rig.push.visibleThread() == nil)
        let window = UUID()
        model.mainWindow = window
        model.activeMainWindow = window
        #expect(rig.push.visibleThread() == VisibleThread(instance: rig.other.url, id: "abc12345"))
        model.activeMainWindow = nil
        #expect(rig.push.visibleThread() == nil)
    }

    @Test func theMainWindowAndAPaneWindowOfAYakSignInOnce() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await rig.transport.on(
            "POST desktop-session", status: 200,
            body: #"""
                {"redeemUrl":"https://other.example.com/desktop/session","code":"secret",
                 "expiresAt":"2099-12-15T10:00:00+00:00"}
                """#)
        let main = try #require(model.shell)
        let window = try #require(PaneWindow(yak: rig.other.id, threadID: "abc12345", pane: "files"))
        let pane = try #require(model.makePane(window))
        let login = rig.other.url.appending(path: "login")
        #expect(!main.mayShow(login, method: "GET"))
        #expect(!pane.shell.mayShow(login, method: "GET"))
        var codeCount = 0
        for _ in 0..<1_000 where codeCount == 0 {
            try await Task.sleep(for: .milliseconds(5))
            codeCount = await rig.transport.bodies(of: "POST desktop-session").count
        }
        #expect(main.isSigningIn && pane.shell.isSigningIn)
        main.pageShown(rig.other.url)
        try await wait { !pane.shell.isSigningIn }
        #expect(await rig.transport.bodies(of: "POST desktop-session").count == 1)
    }

    @Test func aPaneWindowHearsOfTheNetworkWithoutTheMainWindow() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let window = try #require(PaneWindow(yak: rig.other.id, threadID: "abc12345", pane: "files"))
        let pane = try #require(model.makePane(window))
        pane.shell.loadFailed()
        model.networkChanged(isOnline: false)
        #expect(pane.shell.notice == .offline)
        model.networkChanged(isOnline: true)
        pane.shell.loadFailed()
        #expect(pane.shell.notice != .offline)
    }

    @Test func aPaneWindowOfAForgottenPhoneIsSignedOutAndOneOfARemovedYakIsGone() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let window = try #require(PaneWindow(yak: rig.other.id, threadID: "abc12345", pane: "files"))
        let pane = try #require(model.makePane(window))
        await rig.transport.on("GET me", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await model.refreshYaks()
        #expect(pane.shell.notice == .signedOut)
        await model.remove(rig.other)
        #expect(model.makePane(window) == nil)
    }

    @Test func aLateRefusalOfTheOldSignInKeepsTheNewOne() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let (tokens, yak) = (rig.tokens, rig.other.id)
        await rig.transport.on("GET me", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await rig.transport.beforeAnswer(to: "GET me") { _ in try? tokens.setToken("new", for: yak) }
        await model.refreshYaks()
        #expect(try rig.tokens.token(for: yak) == "new")
        #expect(holdsNote(of: rig.other))
        #expect(model.shell?.notice != .signedOut)
    }

    @Test func aLateRefusalOfACodeKeepsTheNewSignIn() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let (tokens, yak) = (rig.tokens, rig.other.id)
        await rig.transport.on(
            "POST desktop-session", status: 401, body: #"{"error":"device_revoked","message":"Removed."}"#)
        await rig.transport.beforeAnswer(to: "POST desktop-session") { _ in try? tokens.setToken("new", for: yak) }
        let shell = try #require(model.shell)
        #expect(!shell.mayShow(rig.other.url.appending(path: "login"), method: "GET"))
        try await wait { if case .doesNotAnswer = shell.notice { true } else { false } }
        #expect(try rig.tokens.token(for: yak) == "new")
        #expect(holdsNote(of: rig.other))
    }

    @Test func pairingFromALinkClosesItsScreenBeforeTheOtherYaksAnswer() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        await rig.transport.on(
            "GET instance", status: 200,
            body: #"{"yak":true,"name":"New Yak","api":{"current":1,"min":1},"pairing":{"qr":true,"address":true}}"#)
        await rig.transport.on(
            "POST device/pair", status: 200,
            body: """
                {"device":{"id":1,"kind":"phone","name":"Test phone"},"token":"paired",
                 "user":{"email":"person@example.test","id":1,"name":"Test Person"}}
                """)
        // The Yaks that were there already answer only once the test lets them.
        let (answers, letAnswer) = AsyncStream.makeStream(of: Void.self)
        await rig.transport.beforeAnswer(to: "GET me") { host in
            if host != "new.example.com" { for await _ in answers {} }
        }
        Task {
            try? await Task.sleep(for: .seconds(20))
            letAnswer.finish()
        }
        await model.open(try #require(URL(string: "yak://pair?url=https://new.example.com&code=ABCD1234")))
        let started = ContinuousClock.now
        await model.confirmLinkPairing()
        #expect(model.linkPairing == nil)
        #expect(started.duration(to: .now) < .seconds(15))
        #expect(model.yaks.count == 3)
        letAnswer.finish()
    }

    @Test func aRemovedYakTakesTheWebDataOfTheOldAppAlong() async throws {
        let rig = try await PushRig()
        let model = try await start(rig)
        let stores = [rig.other.id] + PreviewDataStoreID.allStores(for: rig.other.id)
        let cookie = try #require(
            HTTPCookie(properties: [
                .domain: "example.com", .path: "/", .name: "session", .value: "x", .expires: Date.distantFuture,
            ]))
        for store in stores { await WebStorage.store(for: store).httpCookieStore.setCookie(cookie) }
        await model.remove(rig.other)
        for store in stores { #expect(await WebStorage.store(for: store).httpCookieStore.allCookies().isEmpty) }
    }

    private func wait(_ condition: () -> Bool) async throws {
        let deadline = ContinuousClock.now.advanced(by: .seconds(30))
        while !condition(), ContinuousClock.now < deadline { try await Task.sleep(for: .milliseconds(5)) }
        #expect(condition())
    }
}
