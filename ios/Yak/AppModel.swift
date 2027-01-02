import CoreSpotlight
import Foundation
import Observation
import UIKit
import WidgetKit
import YakKit
import os

/// Which Yak the app shows, and the pairing, switching and removing of Yaks.
@MainActor @Observable
final class AppModel {
    enum Route: Equatable {
        case loading, connect
        case yak(Instance)
    }

    private(set) var route: Route = .loading
    /// The web view of the active Yak.
    private(set) var shell: ShellModel?
    /// A preview or another page over the Yak.
    var over: ShellModel?
    private(set) var yaks: [Instance] = []
    private(set) var removing: Set<UUID> = []
    /// The Yaks that said since the app started whether they have previews.
    @ObservationIgnored private var answered: Set<UUID> = []
    /// The Yaks that no longer know this phone.
    private(set) var signedOut: Set<UUID> = []
    /// The Yak that was just paired, while the app offers its notifications.
    private(set) var notificationOffer: Instance?
    var showsSettings = false

    /// The pairing in progress for a scanned or opened link, kept while it shows a problem.
    private(set) var linkPairing: PairingModel?
    private var linkToPair: PairingLink?
    var linkHost: String? { linkToPair?.instance.host() }
    /// Set when the person asks to scan again after a pairing problem; `ConnectView` takes it and opens the scanner.
    var wantsScanner = false
    /// A Yak to pair whose address is known; `ConnectView` takes it and fills it in.
    var addressToConnect: URL?
    /// Shows the pairing screens over a Yak that is already there.
    var showsConnect = false
    /// How many sheets are open. The topmost one presents the pairing link screen.
    var openSheetCount = 0
    private(set) var pairingCount = 0

    /// The window that shows the app. Its web view can be in one window only, so a second main window takes its place.
    var mainWindow: UUID?
    /// The main window that is in front; nil while none is.
    @ObservationIgnored var activeMainWindow: UUID?
    private var isMainWindowActive: Bool { mainWindow != nil && activeMainWindow == mainWindow }
    /// Opens the main window, or brings it to the front. Nil where the app has one window.
    @ObservationIgnored var showMainWindow: (() -> Void)?
    /// Opens a pane in a window of its own.
    @ObservationIgnored var showPane: ((PaneWindow) -> Void)?
    /// The models of the pane windows that are open.
    @ObservationIgnored private let panes = NSHashTable<PaneModel>.weakObjects()
    /// The web views of one Yak share their session, so they sign in one after another.
    @ObservationIgnored private var signInTurns: [UUID: ShellSignInTurns] = [:]
    @ObservationIgnored private var starting: Task<Void, Never>?
    /// The part of the start that may wait for a server.
    @ObservationIgnored private(set) var finishingStart: Task<Void, Never>?

    let instances: InstanceStore
    let network: NetworkMonitor
    let pairing: Pairing
    let push: PushController
    /// The files the widgets and the share sheet read too.
    private let files: any FileStore
    private let tokens: any TokenStore
    private let makeClient: @Sendable (URL) -> APIClient
    /// Runs before the first Yak is read.
    private let prepare: () async -> Void
    /// A link or a tap that arrived before the first Yak was read.
    @ObservationIgnored private var afterLaunch: (() async -> Void)?

    init(
        instances: InstanceStore, tokens: any TokenStore, makeClient: @escaping @Sendable (URL) -> APIClient,
        push: PushController, files: any FileStore, network: NetworkMonitor = NetworkMonitor(),
        prepare: @escaping () async -> Void = {}
    ) {
        self.instances = instances
        self.tokens = tokens
        self.makeClient = makeClient
        self.network = network
        self.prepare = prepare
        self.push = push
        self.files = files
        pairing = Pairing(makeClient: makeClient, instances: instances, sleep: { try await Task.sleep(for: $0) })
        push.open = { [weak self] in await self?.open($0) }
        push.visibleThread = { [weak self] in self?.visibleThread }
    }

    // MARK: Yaks

    /// Every window starts the app, and the first one does the work. It returns once the app can show a Yak.
    func start() async {
        let task = starting ?? Task { await self.launch() }
        starting = task
        await task.value
    }

    private func launch() async {
        await prepare()
        do { try await instances.persistMissingTints() } catch { log("Yak tints were not saved") }
        await eraseReplaced()
        await showActiveYak()
        finishingStart = Task { await self.finishStart() }
    }

    private func finishStart() async {
        if let afterLaunch {
            self.afterLaunch = nil
            await afterLaunch()
        }
        await push.start()
        // Before the cleanup, which takes seconds: until a Yak answers, its previews open in Safari.
        await refreshYaks()
        removeOldShares()
        await eraseOldApp()
    }

    private func reloadYaks() async {
        yaks = await instances.all()
        var signedOut: Set<UUID> = []
        for yak in yaks where await instances.state(of: yak.id) == .needsPairing { signedOut.insert(yak.id) }
        self.signedOut = signedOut
    }

    private func showActiveYak(at path: String? = nil) async {
        await reloadYaks()
        guard let active = await instances.active() else {
            shell = nil
            over = nil
            route = .connect
            return
        }
        if case .yak(let shown) = route, shown.id == active.id, let shell {
            route = .yak(active)
            if let path { shell.open(ShellSignIn.url(path: path, on: active.url)) }
            return
        }
        over = nil
        let shell = makeShell(for: active, kind: .yak, start: ShellSignIn.url(path: path ?? "/", on: active.url))
        shell.onRoute = { [weak self] route, url in self?.follow(route, to: url, from: active) }
        self.shell = shell
        route = .yak(active)
        if await instances.state(of: active.id) == .needsPairing { shell.showSignedOut() }
    }

    /// True when the app now shows `yak`.
    func show(_ yak: Instance, at path: String? = nil) async {
        do { try await instances.setActive(yak.id) } catch { return log("Switching to another Yak failed") }
        await showActiveYak(at: path)
    }

    private func makeShell(for yak: Instance, kind: ShellLinks.Page, start: URL, pane: PaneWindow? = nil)
        -> ShellModel
    {
        let turns = signInTurns[yak.id] ?? ShellSignInTurns()
        signInTurns[yak.id] = turns
        let links = ShellLinks(instanceURL: yak.url, previewHostSuffix: yak.previewHostSuffix)
        let shell = ShellModel(
            links: links, kind: kind, start: start, pane: pane, isOnline: network.isOnline, turns: turns,
            sessionCode: { [weak self] path in await self?.sessionCode(for: yak, path: path) ?? .failure(.failed) })
        shell.onMessage = { [weak self] in self?.follow($0, from: yak) }
        return shell
    }

    private func follow(_ message: ShellMessage, from yak: Instance) {
        switch message {
        case .openSettings: showsSettings = true
        case .openPane(let thread, let pane):
            guard let window = PaneWindow(yak: yak.id, threadID: thread, pane: pane) else { return }
            showPane?(window)
        case .openInMain(let path):
            showMainWindow?()
            Task { await open(path: path, on: yak.url) }
        case .closeWindow: break
        }
    }

    /// The model of a pane window; nil when its Yak is not on this device any more.
    func makePane(_ window: PaneWindow) -> PaneModel? {
        guard let yak = yaks.first(where: { $0.id == window.yak }) else { return nil }
        let shell = makeShell(
            for: yak, kind: .yak, start: ShellSignIn.url(path: window.path, on: yak.url), pane: window)
        let pane = PaneModel(shell: shell)
        shell.onRoute = { [weak self, weak pane] route, url in
            guard let self, let pane else { return }
            follow(route, to: url, from: yak, pane: pane)
        }
        shell.onMessage = { [weak self, weak pane] message in
            if message == .closeWindow { pane?.isClosed = true } else { self?.follow(message, from: yak) }
        }
        panes.add(pane)
        Task { if await instances.state(of: yak.id) == .needsPairing { shell.showSignedOut() } }
        return pane
    }

    /// What opens over a page. In a pane's window it stays there.
    private func makeOver(_ url: URL, on yak: Instance, pane: PaneModel? = nil) -> ShellModel {
        // The web view can be older than what the server said about its previews.
        let current = yaks.first { $0.id == yak.id } ?? yak
        let over = makeShell(for: current, kind: .over, start: url)
        over.onRoute = { [weak self, weak pane] route, url in
            if route == .yak, let pane {
                pane.over = nil
                self?.showMainWindow?()
            }
            self?.follow(route, to: url, from: yak, pane: pane)
        }
        return over
    }

    private func follow(_ route: ShellLinks.Route, to url: URL, from yak: Instance, pane: PaneModel? = nil) {
        switch route {
        case .stay, .ignore: break
        case .otherApp:
            guard !answered.contains(yak.id), links(of: yak).previewHostSuffix == nil else {
                UIApplication.shared.open(url)
                return
            }
            Task { await askAndOpen(url, from: yak, pane: pane) }
        case .yak:
            guard case .yak(let shown) = self.route, shown.id == yak.id else {
                Task { await open(url: url, on: yak) }
                return
            }
            over = nil
            shell?.open(url)
        case .over:
            if let pane {
                pane.over = makeOver(url, on: yak, pane: pane)
            } else {
                over = makeOver(url, on: yak)
            }
        }
    }

    /// The page can show before the Yak said where its previews are, and until then a preview looks like another site.
    private func askAndOpen(_ url: URL, from yak: Instance, pane: PaneModel?) async {
        await refresh(yak)
        guard links(of: yak).isPreview(url) else {
            await UIApplication.shared.open(url)
            return
        }
        if pane == nil {
            // The person went to another Yak while this one answered.
            guard case .yak(let shown) = route, shown.id == yak.id else { return }
        }
        follow(.over, to: url, from: yak, pane: pane)
    }

    /// The links of a Yak with what its server said last.
    private func links(of yak: Instance) -> ShellLinks {
        let current = yaks.first { $0.id == yak.id } ?? yak
        return ShellLinks(instanceURL: current.url, previewHostSuffix: current.previewHostSuffix)
    }

    private func client(for yak: Instance) async throws -> (client: APIClient, token: String)? {
        guard let token = try tokens.token(for: yak.id), !token.isEmpty else { return nil }
        return (await makeClient(yak.url).authenticated(token: token), token)
    }

    private func sessionCode(for yak: Instance, path: String) async -> Result<DesktopSessionCode, ShellCodeProblem> {
        let client: APIClient
        let token: String
        do {
            guard let known = try await self.client(for: yak) else { return .failure(.signedOut) }
            (client, token) = known
        } catch {
            // The Keychain is locked, for example before the first unlock after a restart.
            log("Reading a token failed")
            return .failure(.failed)
        }
        do { return .success(try await client.send(.desktopSession(path: path))) } catch {
            switch error {
            case .unauthorized(let code) where Self.isRevoked(code):
                // A new sign-in took the place of the refused one, so the next try works.
                return .failure(await revoked(yak, token: token) ? .signedOut : .unreachable)
            case .network, .notYak: return .failure(.unreachable)
            case .appTooOld: return .failure(.appTooOld)
            case .serverTooOld: return .failure(.yakTooOld)
            case .server(let problem) where problem.status == 404: return .failure(.yakTooOld)
            case .server(let problem) where problem.status >= 500: return .failure(.unreachable)
            case .unauthorized, .server, .encodingFailed: return .failure(.failed)
            }
        }
    }

    /// Asks every Yak for its state, for the badge, the widgets, push and the share sheet.
    func refreshYaks() async {
        await withDiscardingTaskGroup { group in
            for yak in await instances.all() { group.addTask { await self.refresh(yak) } }
        }
        await push.yaksRefreshed()
        WidgetCenter.shared.reloadAllTimelines()
    }

    /// Asks the Yak for its name, its previews and who this phone belongs to.
    private func refresh(_ yak: Instance) async {
        guard let (client, token) = try? await client(for: yak) else { return }
        do {
            let me = try await client.send(.me())
            try await instances.update(yak.id, from: me)
            answered.insert(yak.id)
            await updateShareSheet(for: yak, limits: ShareLimits(me.attachments), client: client)
        } catch APIFailure.unauthorized(let code) where Self.isRevoked(code) {
            _ = await revoked(yak, token: token)
            return
        } catch { return }
        await reloadYaks()
        guard let updated = yaks.first(where: { $0.id == yak.id }) else { return }
        let links = ShellLinks(instanceURL: updated.url, previewHostSuffix: updated.previewHostSuffix)
        for pane in openPanes(of: yak) { pane.shell.links = links }
        guard case .yak(let shown) = route, shown.id == yak.id else { return }
        route = .yak(updated)
        shell?.links = links
    }

    /// The share sheet offers the thread that the person last had open.
    private func updateShareSheet(for yak: Instance, limits: ShareLimits, client: APIClient) async {
        let saved = ShareContextStore.read(instance: yak.id, files: files)
        var context = ShareContext(
            instanceName: yak.name, limits: limits, lastThread: saved?.lastThread, options: saved?.options,
            lastRepo: saved?.lastRepo, updatedAt: Date())
        if let thread = openThread(of: yak), let show = try? await client.send(.thread(thread)) {
            context.lastThread = ShareContextStore.lastThread(from: show)
        }
        // A Yak that left the phone while its server answered must not get its files back.
        guard await instances.state(of: yak.id) == .ready else { return }
        do { try ShareContextStore.write(context, instance: yak.id, files: files) } catch {
            log("The share sheet's data was not saved")
        }
    }

    /// Pictures of a share that iOS ended before it was sent.
    private func removeOldShares() {
        let names = (try? files.list(InstanceFolders.shareStaging)) ?? []
        for name in ShareStaging.expired(names, now: Date()) {
            try? files.remove("\(InstanceFolders.shareStaging)/\(name)")
        }
    }

    private func openThread(of yak: Instance) -> String? {
        guard case .yak(let shown) = route, shown.id == yak.id, let shell else { return nil }
        let parts = shell.address.pathComponents
        guard parts.count == 3, parts[1] == "threads", ThreadIdentifier.isValid(parts[2]) else { return nil }
        return parts[2]
    }

    private var visibleThread: VisibleThread? {
        guard isMainWindowActive, case .yak(let yak) = route, over == nil, !showsSettings, !showsConnect,
            shell?.notice == nil, let thread = openThread(of: yak)
        else { return nil }
        return VisibleThread(instance: yak.url, id: thread)
    }

    private static func isRevoked(_ code: String) -> Bool { code == "device_revoked" || code == "invalid_token" }

    /// Someone removed this phone in Yak. Its pages and drafts leave the phone too. False when the phone was paired
    /// again while the Yak refused `token`: the new sign-in stays.
    private func revoked(_ yak: Instance, token: String) async -> Bool {
        do {
            guard try await instances.markRevoked(yak.id, ifTokenIs: token) else { return false }
        } catch { log("Marking a Yak as signed out failed") }
        await WebStorage.erase(yak.id)
        await push.forget(yak)
        eraseFiles(of: yak.id)
        WidgetCenter.shared.reloadAllTimelines()
        await reloadYaks()
        for pane in openPanes(of: yak) {
            pane.over = nil
            pane.shell.showSignedOut()
        }
        guard case .yak(let shown) = route, shown.id == yak.id else { return true }
        over = nil
        shell?.showSignedOut()
        return true
    }

    /// Tells the Yak that this phone is gone, then erases what the phone holds of it. A Yak that does not answer does
    /// not keep the phone from forgetting it.
    func remove(_ yak: Instance) async {
        guard removing.insert(yak.id).inserted else { return }
        defer { removing.remove(yak.id) }
        if let client = try? await client(for: yak)?.client {
            do { _ = try await client.send(.unpair()) } catch { log("A Yak was not told that this phone is gone") }
        }
        do { try await instances.remove(yak.id) } catch { return log("Removing a Yak failed") }
        if case .yak(let shown) = route, shown.id == yak.id {
            shell = nil
            over = nil
            showsSettings = false
            route = .loading
        }
        await showActiveYak()
        await WebStorage.erase(yak.id)
        await push.forget(yak)
        eraseFiles(of: yak.id)
        WidgetCenter.shared.reloadAllTimelines()
    }

    private func openPanes(of yak: Instance) -> [PaneModel] {
        panes.allObjects.filter { $0.shell.pane?.yak == yak.id }
    }

    private func eraseFiles(of yak: UUID) {
        do { try files.remove(InstanceFolders.folder(yak)) } catch { log("The files of a Yak were not removed") }
    }

    /// Another person signed in to the same Yak: nothing of the person before stays.
    private func eraseReplaced() async {
        for replaced in await instances.replacedInstances() {
            await WebStorage.erase(replaced.old)
            if let yak = await instances.all().first(where: { $0.id == replaced.new }) {
                await push.forget(yak, id: replaced.old)
            }
            eraseFiles(of: replaced.old)
            await instances.forgetReplaced(replaced.old)
        }
    }

    /// Takes what the native versions of the app left behind off the phone: thread titles in the phone's search and in
    /// the menu of the app icon, saved conversations, unsent messages, and the web data of previews.
    private func eraseOldApp() async {
        UIApplication.shared.shortcutItems = []
        let index = CSSearchableIndex(name: "threads", protectionClass: .completeUntilFirstUserAuthentication)
        do { try await index.deleteAllSearchableItems() } catch { log("Old search entries were not removed") }
        for yak in await instances.all() {
            let names = [
                "file-drafts", "index.json", "lists", "new-thread.json", "offline-copies", "task-lists",
                "thread-filters.json", "threads",
            ]
            for path in names.map({ "\(InstanceFolders.cache(yak.id))/\($0)" }) + [InstanceFolders.outbox(yak.id)] {
                do { try files.remove(path) } catch { log("Old conversations were not removed") }
            }
            await WebStorage.eraseOldStores(of: yak.id)
        }
    }

    // MARK: The app and the network

    func networkChanged(isOnline: Bool) {
        Task { await push.registrar.networkChanged(isOnline: isOnline) }
        shell?.networkChanged(isOnline: isOnline)
        over?.networkChanged(isOnline: isOnline)
        for pane in panes.allObjects {
            pane.shell.networkChanged(isOnline: isOnline)
            pane.over?.networkChanged(isOnline: isOnline)
        }
    }

    func mainWindowBecameActive() {
        shell?.appBecameActive()
        over?.appBecameActive()
    }

    func mainWindowResigned() {
        shell?.appResigned()
        over?.appResigned()
    }

    /// Any window of the app came to the front.
    func becameActive() {
        guard route != .loading else { return }
        Task {
            await push.registerIfAllowed()
            await refreshYaks()
        }
    }

    /// The last window of the app left the screen.
    func resigned() {
        BackgroundRefresh.schedule()
        // What the person did in the app changes the badge and the widgets.
        let task = Task { await refreshYaks() }
        let assertion = UIApplication.shared.beginBackgroundTask { task.cancel() }
        Task {
            await task.value
            UIApplication.shared.endBackgroundTask(assertion)
        }
    }

    // MARK: Links

    /// A `yak://` link: a pairing code, a thread, a task or a new thread.
    func open(_ url: URL) async {
        guard route != .loading else {
            afterLaunch = { [weak self] in await self?.open(url) }
            return
        }
        guard let link = DeepLink(url: InstanceMatch.pairedLink(url, instances: yaks)) else { return }
        switch link {
        case .pair(let link): await pair(link: link)
        case .thread(let address, let id, let fragment):
            // Widgets and Live Activities can be older than the close of their thread, so the Yak opens only an open one.
            await open(path: "/threads/\(id)?if_open=1" + (fragment.map { "#\($0)" } ?? ""), on: address)
        case .task(let address, let id): await open(path: "/tasks/\(id)?if_open=1", on: address)
        case .newThread(let address, _, _): await open(path: "/threads/new", on: address)
        }
    }

    /// What a push points at.
    private func open(_ destination: PushDestination) async {
        guard route != .loading else {
            afterLaunch = { [weak self] in await self?.open(destination) }
            return
        }
        switch destination {
        case .thread(let yak, let id, let fragment):
            await open(path: "/threads/\(id)" + (fragment.map { "#\($0)" } ?? ""), on: yak.url)
        case .task(let yak, let id): await open(path: "/tasks/\(id)", on: yak.url)
        case .webPage(let yak, let url):
            await open(url: url, on: yak)
        case .instance(let yak): await open(path: nil, on: yak.url)
        case .unknownInstance(let address): await open(path: nil, on: address)
        }
    }

    private func open(url: URL, on yak: Instance) async {
        await open(path: url.path() + (url.query().map { "?\($0)" } ?? ""), on: yak.url)
    }

    private func open(path: String?, on address: URL) async {
        if !isMainWindowActive { showMainWindow?() }
        guard let yak = yaks.first(where: { $0.url == address }) else {
            addressToConnect = address
            if route != .connect { showsConnect = true }
            return
        }
        showsSettings = false
        showsConnect = false
        over = nil
        await show(yak, at: path)
    }

    // MARK: Pairing

    /// The model for a pairing screen; the app shows the Yak once pairing succeeds.
    func makePairingModel() -> PairingModel {
        PairingModel(
            pairing: pairing, device: { DeviceDescription.current() },
            onPaired: { [weak self] in await self?.paired($0) },
            pairedInstances: { [weak self] in await self?.instances.all() ?? [] })
    }

    private func paired(_ yak: Instance) async {
        await eraseReplaced()
        showsConnect = false
        showsSettings = false
        // The same Yak again starts a new page, because the old one shows that the phone was signed out.
        route = .loading
        shell = nil
        await showActiveYak()
        for pane in openPanes(of: yak) { pane.shell.tryAgain() }
        pairingCount += 1
        // The pairing screen closes when this returns, so nothing here waits for a server or for the person.
        Task {
            await offerNotifications(for: yak)
            await refreshYaks()
        }
    }

    func offerNotifications(for yak: Instance) async {
        // The Yak says with its first answer whether it can push. One that did not answer yet is asked again.
        var current = await instances.all().first { $0.id == yak.id } ?? yak
        if current.push == nil {
            await refresh(yak)
            current = await instances.all().first { $0.id == yak.id } ?? yak
        }
        if await push.paired(current) { notificationOffer = yak }
    }

    func acceptNotificationOffer() async {
        await push.turnOn()
        notificationOffer = nil
    }

    func declineNotificationOffer() { notificationOffer = nil }

    func pairAgain(_ yak: Instance) {
        addressToConnect = yak.url
        showsConnect = true
        if !isMainWindowActive { showMainWindow?() }
    }

    func pair(link: PairingLink) async {
        linkPairing?.cancel()
        wantsScanner = false
        linkToPair = link
        let model = makePairingModel()
        linkPairing = model
        await model.pair(link: link)
    }

    /// Redeems the code once the person confirmed the Yak on the confirmation screen.
    func confirmLinkPairing() async {
        guard let model = linkPairing else { return }
        await model.confirm()
        if case .paired = model.state, linkPairing === model { linkPairing = nil }
    }

    func scanAgain() {
        dismissLinkPairing()
        wantsScanner = true
        // The settings open the scanner in their own pairing sheet. A second sheet would wait behind them.
        if route != .connect, !showsSettings { showsConnect = true }
    }

    /// Gives up on a redeem that takes too long without asking the Yak anything else.
    func abandonLinkRedeem() { linkPairing?.abandonRedeem() }

    func retryLinkPairing() async {
        guard let link = linkToPair else { return }
        await pair(link: link)
    }

    func dismissLinkPairing() {
        linkPairing?.cancel()
        linkPairing = nil
        linkToPair = nil
    }

    private func log(_ message: String) {
        Logger(subsystem: "Yak", category: "AppModel").error("\(message, privacy: .public)")
    }
}
