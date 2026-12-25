import Foundation
import Observation
import UIKit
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
    private let tokens: any TokenStore
    private let makeClient: @Sendable (URL) -> APIClient
    /// Runs before the first Yak is read.
    private let prepare: () async -> Void
    /// A link that arrived before the first Yak was read.
    @ObservationIgnored private var launchLink: URL?

    init(
        instances: InstanceStore, tokens: any TokenStore, makeClient: @escaping @Sendable (URL) -> APIClient,
        network: NetworkMonitor = NetworkMonitor(), prepare: @escaping () async -> Void = {}
    ) {
        self.instances = instances
        self.tokens = tokens
        self.makeClient = makeClient
        self.network = network
        self.prepare = prepare
        pairing = Pairing(makeClient: makeClient, instances: instances, sleep: { try await Task.sleep(for: $0) })
    }

    // MARK: Yaks

    func start() async {
        guard route == .loading else { return }
        await prepare()
        do { try await instances.persistMissingTints() } catch { log("Yak tints were not saved") }
        await eraseReplaced()
        await showActiveYak()
        if let launchLink {
            self.launchLink = nil
            await open(launchLink)
        }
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
        Task { await refresh(active) }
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
        case .otherApp: UIApplication.shared.open(url)
        case .yak:
            over = nil
            shell?.open(url)
        case .over: over = makeShell(for: yak, kind: .over, start: url)
        }
    }

    private func client(for yak: Instance) async throws -> APIClient? {
        guard let token = try tokens.token(for: yak.id), !token.isEmpty else { return nil }
        return await makeClient(yak.url).authenticated(token: token)
    }

    private func sessionCode(for yak: Instance, path: String) async -> Result<DesktopSessionCode, ShellCodeProblem> {
        let client: APIClient
        do {
            guard let known = try await self.client(for: yak) else { return .failure(.signedOut) }
            client = known
        } catch {
            // The Keychain is locked, for example before the first unlock after a restart.
            log("Reading a token failed")
            return .failure(.failed)
        }
        do { return .success(try await client.send(.desktopSession(path: path))) } catch {
            switch error {
            case .unauthorized(let code) where Self.isRevoked(code):
                await revoked(yak)
                return .failure(.signedOut)
            case .network, .notYak: return .failure(.unreachable)
            case .appTooOld: return .failure(.appTooOld)
            case .serverTooOld: return .failure(.yakTooOld)
            case .server(let problem) where problem.status == 404: return .failure(.yakTooOld)
            case .server(let problem) where problem.status >= 500: return .failure(.unreachable)
            case .unauthorized, .server, .encodingFailed: return .failure(.failed)
            }
        }
    }

    /// Asks the Yak for its name, its previews and who this phone belongs to.
    private func refresh(_ yak: Instance) async {
        do {
            guard let client = try await client(for: yak) else { return }
            try await instances.update(yak.id, from: try await client.send(.me()))
        } catch APIFailure.unauthorized(let code) where Self.isRevoked(code) {
            return await revoked(yak)
        } catch { return }
        yaks = await instances.all()
        guard case .yak(let shown) = route, shown.id == yak.id, let updated = yaks.first(where: { $0.id == yak.id })
        else { return }
        route = .yak(updated)
        shell?.links = ShellLinks(instanceURL: updated.url, previewHostSuffix: updated.previewHostSuffix)
    }

    private static func isRevoked(_ code: String) -> Bool { code == "device_revoked" || code == "invalid_token" }

    /// Someone removed this phone in Yak. Its pages and drafts leave the phone too.
    private func revoked(_ yak: Instance) async {
        do { try await instances.markRevoked(yak.id) } catch { log("Marking a Yak as signed out failed") }
        await WebStorage.erase(yak.id)
        guard case .yak(let shown) = route, shown.id == yak.id else { return }
        over = nil
        shell?.showSignedOut()
    }

    /// Tells the Yak that this phone is gone, then erases what the phone holds of it. A Yak that does not answer does
    /// not keep the phone from forgetting it.
    func remove(_ yak: Instance) async {
        guard removing.insert(yak.id).inserted else { return }
        defer { removing.remove(yak.id) }
        if let client = try? await client(for: yak) {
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
    }

    /// Another person signed in to the same Yak: nothing of the person before stays.
    private func eraseReplaced() async {
        for replaced in await instances.replacedInstances() {
            await WebStorage.erase(replaced.old)
            await instances.forgetReplaced(replaced.old)
        }
    }

    // MARK: The app and the network

    func networkChanged(isOnline: Bool) {
        shell?.networkChanged(isOnline: isOnline)
        over?.networkChanged(isOnline: isOnline)
    }

    func becameActive() {
        shell?.appBecameActive()
        over?.appBecameActive()
    }

    func resigned() {
        shell?.appResigned()
        over?.appResigned()
    }

    // MARK: Links

    /// A `yak://` link: a pairing code, a thread, a task or a new thread.
    func open(_ url: URL) async {
        guard route != .loading else {
            launchLink = url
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

    private func open(path: String, on address: URL) async {
        guard let yak = yaks.first(where: { $0.url == address }) else {
            addressToConnect = address
            if route != .connect { showsConnect = true }
            return
        }
        showsSettings = false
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
