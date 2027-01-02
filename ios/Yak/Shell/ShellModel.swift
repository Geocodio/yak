import CoreGraphics
import Foundation
import Observation
import YakKit

/// What the model asks of the web view that shows its page.
@MainActor
protocol ShellPage: AnyObject {
    func load(_ request: URLRequest)
    func reload()
    /// Waits until the page shows something, and tells where its mountains stand. Nil on a page without them.
    func landOfPage() async -> LandArrival?
}

extension ShellPage {
    func landOfPage() async -> LandArrival? { nil }
}

/// Why a Yak gave no sign-in code.
enum ShellCodeProblem: Error, Equatable {
    case signedOut, unreachable, yakTooOld, appTooOld, failed
}

/// One web view of a Yak: what it shows, and what covers it while it cannot show a page.
@MainActor @Observable
final class ShellModel: Identifiable {
    enum Notice: Equatable {
        case opening(isSlow: Bool)
        /// Seconds until the next try; nil while it tries.
        case doesNotAnswer(seconds: Int?)
        case offline
        case couldNotSignIn, signedOut, yakTooOld, appTooOld
        /// iOS ended the page twice in a short time.
        case stopped
    }

    nonisolated let id = UUID()
    let kind: ShellLinks.Page
    /// The pane that the window of this web view shows; nil in the main window.
    let pane: PaneWindow?
    var links: ShellLinks
    /// Nil while the page shows.
    private(set) var notice: Notice? = .opening(isSlow: false)
    /// How long the whole wait for the next try is, in seconds.
    private(set) var retryWait = 0
    /// The address of the page, for the bar of the screen over the Yak.
    private(set) var address: URL
    private(set) var isLoading = false
    /// How much of the page has loaded, from 0 to 1.
    private(set) var progress = 0.0
    /// The page that shows is the server's own page for an update. It opens the Yak by itself when the update is over.
    private(set) var showsUpdatePage = false
    /// The color the page gives itself, for the parts of the screen it leaves free.
    private(set) var pageColor: CGColor?
    /// The web view. The model keeps it, so the page and its history stay when SwiftUI makes the view again.
    @ObservationIgnored var page: (any ShellPage)? { didSet { load(address) } }
    /// Opens an address outside this web view.
    @ObservationIgnored var onRoute: (ShellLinks.Route, URL) -> Void = { _, _ in }
    @ObservationIgnored var onMessage: (ShellMessage) -> Void = { _ in }

    @ObservationIgnored private var signIn: ShellSignIn
    @ObservationIgnored private var retry = ShellRetry()
    @ObservationIgnored private var isOnline: Bool
    @ObservationIgnored private var isAppActive = true
    @ObservationIgnored private var reloadsWhenActive = false
    /// A code is on its way, its redeem is loading, or another web view of this Yak signs in first.
    @ObservationIgnored private(set) var isSigningIn = false
    @ObservationIgnored private var codeTask: Task<Void, Never>?
    @ObservationIgnored private var timer: Task<Void, Never>?
    private let turns: ShellSignInTurns
    private let sessionCode: @MainActor (String) async -> Result<DesktopSessionCode, ShellCodeProblem>
    private let now: () -> Date
    private let sleep: @Sendable (Duration) async throws -> Void

    init(
        links: ShellLinks, kind: ShellLinks.Page, start: URL, pane: PaneWindow? = nil, isOnline: Bool = true,
        turns: ShellSignInTurns = ShellSignInTurns(),
        sessionCode: @escaping @MainActor (String) async -> Result<DesktopSessionCode, ShellCodeProblem>,
        now: @escaping () -> Date = { Date() },
        sleep: @escaping @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }
    ) {
        self.links = links
        self.kind = kind
        self.pane = pane
        self.turns = turns
        self.isOnline = isOnline
        self.sessionCode = sessionCode
        self.now = now
        self.sleep = sleep
        address = start
        signIn = ShellSignIn(instanceURL: links.instanceURL)
        signIn.wants(start)
        turns.join(id)
        startSlowTimer()
    }

    isolated deinit {
        codeTask?.cancel()
        timer?.cancel()
        turns.leave(id)
    }

    // MARK: What the app asks

    /// Shows a page, from a link, a push or another web view.
    func open(_ url: URL) {
        guard signIn.landing(url) == .page || links.isPreview(url) else { return }
        load(url)
    }

    /// The person asked to try again, or the connection came back.
    func tryAgain() {
        signIn.allowRedeem()
        load(address)
    }

    func networkChanged(isOnline: Bool) {
        self.isOnline = isOnline
        switch notice {
        case .offline where isOnline, .doesNotAnswer where isOnline: tryAgain()
        case .doesNotAnswer: wait(with: .offline)
        default: break
        }
    }

    func appBecameActive() {
        isAppActive = true
        if reloadsWhenActive {
            reloadsWhenActive = false
            tryAgain()
            return
        }
        switch notice {
        case .doesNotAnswer, .yakTooOld: tryAgain()
        default: break
        }
    }

    func appResigned() { isAppActive = false }

    /// The Yak no longer knows this phone.
    func showSignedOut() { wait(with: .signedOut) }

    private func load(_ url: URL) {
        address = url
        signIn.wants(url)
        // The code on its way is dropped here, so the new page may ask for its own at once.
        if isSigningIn { signIn.allowRedeem() }
        endSignIn()
        codeTask?.cancel()
        guard let page else { return }
        switch notice {
        case nil: break
        case .doesNotAnswer: wait(with: .doesNotAnswer(seconds: nil))
        default: startSlowTimer()
        }
        page.load(URLRequest(url: url))
    }

    // MARK: What the web view reports

    /// The page's address changed, with or without a load. The web app moves between its pages without one. While a
    /// notice waits or a code is on its way, WebKit puts the address of the page before back, which nobody asked for.
    func addressChanged(_ url: URL?) {
        guard let url, !isSigningIn, !isWaiting else { return }
        note(url)
    }

    private var isWaiting: Bool {
        switch notice {
        case nil, .opening, .doesNotAnswer(nil): false
        default: true
        }
    }

    private func note(_ url: URL) {
        guard ["http", "https"].contains(url.scheme?.lowercased() ?? "") else { return }
        switch signIn.landing(url) {
        case .login: landedOnLogin()
        case .refusedRedeem: break
        case .page, nil:
            address = url
            signIn.wants(url)
        }
    }

    /// Whether the web view may load `url` in its main frame. The login page never shows: a new code replaces it.
    func mayShow(_ url: URL, method: String?) -> Bool {
        switch signIn.landing(url) {
        case .login:
            landedOnLogin()
            return false
        case .refusedRedeem: return isSigningIn && method?.uppercased() == "POST"
        case .page, nil: return true
        }
    }

    /// Whether the answer of the server may show. A proxy's error page during a release is a Yak that does not answer,
    /// unless the server sends its own page for the update.
    func mayShow(status: Int, of url: URL, isUpdating: Bool = false) -> Bool {
        showsUpdatePage = false
        if isUpdating {
            // The page loads itself again, which would send the code of a redeem twice.
            guard signIn.landing(url) == .page || links.isPreview(url) else {
                loadFailed()
                return false
            }
            showsUpdatePage = true
            return true
        }
        if signIn.landing(url) == .refusedRedeem, status >= 400 {
            endSignIn()
            wait(with: .couldNotSignIn)
            return false
        }
        if [502, 503, 504].contains(status) {
            loadFailed(url)
            return false
        }
        return true
    }

    func colorChanged(_ color: CGColor?) { pageColor = color }

    func loadingChanged(_ isLoading: Bool) { self.isLoading = isLoading }

    func progressChanged(_ progress: Double) { self.progress = progress }

    func pageShown(_ url: URL?) {
        endSignIn(signedIn: isSigningIn)
        retry.succeeded()
        timer?.cancel()
        notice = nil
        if let url { note(url) }
    }

    /// `url` is the address that did not load, which the next try loads.
    func loadFailed(_ url: URL? = nil) {
        endSignIn()
        if let url, signIn.landing(url) == .page || links.isPreview(url) {
            address = url
            signIn.wants(url)
        }
        guard isOnline else { return wait(with: .offline) }
        let seconds = retry.failed()
        retryWait = seconds
        wait(with: .doesNotAnswer(seconds: seconds))
        timer = Task { [weak self, sleep] in
            for left in stride(from: seconds - 1, through: 0, by: -1) {
                do { try await sleep(.seconds(1)) } catch { return }
                guard let self, !Task.isCancelled else { return }
                if left == 0 { tryAgain() } else { notice = .doesNotAnswer(seconds: left) }
            }
        }
    }

    /// iOS ended the page's process, which it does to save memory while the app is in the background. Without a new
    /// load the screen stays white.
    func pageEnded() {
        guard isAppActive else {
            reloadsWhenActive = true
            return
        }
        if retry.pageEnded(at: now()) {
            page?.reload()
        } else {
            wait(with: .stopped)
        }
    }

    // MARK: Sign-in

    private func landedOnLogin() {
        guard !isSigningIn else { return }
        let turn = turns.landedOnLogin(id) { [weak self] in
            self?.isSigningIn = false
            self?.landedOnLogin()
        }
        switch turn {
        case .signIn: break
        case .wait:
            isSigningIn = true
            return
        case .load:
            isSigningIn = true
            // The web view may still be deciding about the login page, so the new load waits until it has.
            codeTask = Task { [weak self] in
                guard let self, !Task.isCancelled else { return }
                load(signIn.wantedURL)
            }
            return
        }
        guard case .redeem(let path) = signIn.landedOnLogin(at: now()) else {
            endSignIn()
            return wait(with: .couldNotSignIn)
        }
        isSigningIn = true
        codeTask = Task { [weak self, sessionCode] in
            let result = await sessionCode(path)
            guard let self, !Task.isCancelled else { return }
            switch result {
            case .success(let code):
                if let request = signIn.redeemRequest(for: code) {
                    page?.load(request)
                } else {
                    endSignIn()
                    wait(with: .couldNotSignIn)
                }
            case .failure(.unreachable): loadFailed(signIn.wantedURL)
            case .failure(let problem):
                endSignIn()
                wait(with: Self.notice(for: problem))
            }
        }
    }

    /// Lets the next web view of this Yak sign in.
    private func endSignIn(signedIn: Bool = false) {
        isSigningIn = false
        turns.end(id, signedIn: signedIn)
    }

    private static func notice(for problem: ShellCodeProblem) -> Notice {
        switch problem {
        case .signedOut: .signedOut
        case .yakTooOld: .yakTooOld
        case .appTooOld: .appTooOld
        case .unreachable, .failed: .couldNotSignIn
        }
    }

    // MARK: Notices

    private func wait(with notice: Notice) {
        timer?.cancel()
        self.notice = notice
    }

    /// A server that takes the request and never answers fails only after a minute, so the wait gets a way out sooner.
    private func startSlowTimer() {
        wait(with: .opening(isSlow: false))
        timer = Task { [weak self, sleep] in
            do { try await sleep(.seconds(8)) } catch { return }
            guard let self, !Task.isCancelled, case .opening? = notice else { return }
            notice = .opening(isSlow: true)
        }
    }
}
