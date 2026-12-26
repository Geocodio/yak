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

    func start() async {
        guard route == .loading else { return }
        await prepare()
        do { try await instances.persistMissingTints() } catch { log("Yak tints were not saved") }
        await eraseReplaced()
        await showActiveYak()
        if let afterLaunch {
            self.afterLaunch = nil
            await afterLaunch()
        }
        removeOldShares()
        await eraseOldApp()
        await push.start()
        await refreshYaks()
    }

    private func showActiveYak(at path: String? = nil) async {
        yaks = await instances.all()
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
        shell = makeShell(for: active, kind: .yak, start: ShellSignIn.url(path: path ?? "/", on: active.url))
        route = .yak(active)
        if await instances.state(of: active.id) == .needsPairing { shell?.showSignedOut() }
    }

    /// True when the app now shows `yak`.
    func show(_ yak: Instance, at path: String? = nil) async {
        do { try await instances.setActive(yak.id) } catch { return log("Switching to another Yak failed") }
        await showActiveYak(at: path)
    }

    private func makeShell(for yak: Instance, kind: ShellLinks.Page, start: URL) -> ShellModel {
        let links = ShellLinks(instanceURL: yak.url, previewHostSuffix: yak.previewHostSuffix)
        let shell = ShellModel(
            links: links, kind: kind, start: start, isOnline: network.isOnline,
            sessionCode: { [weak self] path in await self?.sessionCode(for: yak, path: path) ?? .failure(.failed) })
        shell.onOpenSettings = { [weak self] in self?.showsSettings = true }
        shell.onRoute = { [weak self] route, url in self?.follow(route, to: url, from: yak) }
        return shell
    }

    private func follow(_ route: ShellLinks.Route, to url: URL, from yak: Instance) {
        switch route {
        case .stay, .ignore: break
        case .otherApp:
            guard !answered.contains(yak.id), shell?.links.previewHostSuffix == nil else {
                UIApplication.shared.open(url)
                return
            }
            Task { await askAndOpen(url, from: yak) }
        case .yak:
            over = nil
            shell?.open(url)
        case .over:
            // The web view can be older than what the server said about its previews.
            over = makeShell(for: yaks.first { $0.id == yak.id } ?? yak, kind: .over, start: url)
        }
    }

    /// The page can show before the Yak said where its previews are, and until then a preview looks like another site.
    private func askAndOpen(_ url: URL, from yak: Instance) async {
        await refresh(yak)
        guard case .yak(let shown) = route, shown.id == yak.id else { return }
        if shell?.links.isPreview(url) == true {
            follow(.over, to: url, from: yak)
        } else {
            await UIApplication.shared.open(url)
        }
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
        yaks = await instances.all()
        guard case .yak(let shown) = route, shown.id == yak.id, let updated = yaks.first(where: { $0.id == yak.id })
        else { return }
        route = .yak(updated)
        shell?.links = ShellLinks(instanceURL: updated.url, previewHostSuffix: updated.previewHostSuffix)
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
        guard case .yak(let yak) = route, over == nil, !showsSettings, !showsConnect, shell?.notice == nil,
            let thread = openThread(of: yak)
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
    }

    func becameActive() {
        shell?.appBecameActive()
        over?.appBecameActive()
        guard route != .loading else { return }
        Task {
            await push.registerIfAllowed()
            await refreshYaks()
        }
    }

    func resigned() {
        shell?.appResigned()
        over?.appResigned()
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
            await open(path: "/threads/\(id)" + (fragment.map { "#\($0)" } ?? ""), on: address)
        case .task(let address, let id): await open(path: "/tasks/\(id)", on: address)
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
            await open(path: url.path() + (url.query().map { "?\($0)" } ?? ""), on: yak.url)
        case .instance(let yak): await open(path: nil, on: yak.url)
        case .unknownInstance(let address): await open(path: nil, on: address)
        }
    }

    private func open(path: String?, on address: URL) async {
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
        pairingCount += 1
        // The pairing screen closes when this returns, so nothing here waits for a server or for the person.
        Task {
            await push.paired(yak)
            await refreshYaks()
        }
    }

    func pairAgain(_ yak: Instance) {
        addressToConnect = yak.url
        showsConnect = true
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
        if route != .connect { showsConnect = true }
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
