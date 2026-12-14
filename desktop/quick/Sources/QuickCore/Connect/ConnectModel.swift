import Foundation
import Observation
import YakKit

/// What the Connect window shows. Every case but `empty`, `checking` and `connected` has a message of its own.
public enum ConnectState: Equatable, Sendable {
    case empty
    case checking
    case found(name: String)
    /// The address did not answer.
    case noAnswer
    case notYak
    /// The address starts with `http`, which is never sent.
    case insecureAddress
    /// The Yak is too old for this app.
    case tooOld
    /// This app is too old for the Yak.
    case appTooOld
    /// The code is requested and the browser is about to open.
    case opening
    case waiting(code: String)
    /// The token is here and is being stored.
    case finishing
    /// The sign-in was turned down, or its code ran out.
    case ended
    /// The sign-in stopped for another reason.
    case failed
    case connected(Instance)
}

/// The window that connects this Mac to a Yak: checks the address while the person types, then signs in with the
/// browser and hands the new sign-in on.
@MainActor @Observable
public final class ConnectModel {
    /// How long the field must be quiet before the address is asked.
    private static let quietTime = Duration.milliseconds(400)

    /// The text of the field. It cannot change while a sign-in is under way.
    public var address: String {
        get { text }
        set { typed(newValue) }
    }
    public private(set) var state = ConnectState.empty
    /// A sign-in is under way: the field is locked and the code is waited for.
    public var isSigningIn: Bool { signInTask != nil }
    public var isFieldLocked: Bool {
        if case .connected = state { return true }
        return isSigningIn
    }

    private var text = ""

    @ObservationIgnored private let pairing: Pairing
    @ObservationIgnored private let device: @Sendable () -> DeviceDescription
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let allowsLocalHTTP: Bool
    @ObservationIgnored private let openURL: @MainActor (URL) -> Void
    @ObservationIgnored private let connected: @MainActor (Instance) async -> Void
    @ObservationIgnored private var checkTask: Task<Void, Never>?
    @ObservationIgnored private var signInTask: Task<Void, Never>?
    /// The sign-in whose result may still change the window. A cancelled or replaced one has another id.
    @ObservationIgnored private var currentAttempt: UUID?
    @ObservationIgnored private var foundURL: URL?
    @ObservationIgnored private var foundName = ""
    @ObservationIgnored private var browserURL: URL?

    /// `allowsLocalHTTP` lets `localhost` be reached without TLS, for a Yak on this Mac while developing.
    /// `connected` stores the new sign-in with the app's sessions.
    public init(
        pairing: Pairing, device: @escaping @Sendable () -> DeviceDescription, clock: any YakClock = SystemClock(),
        allowsLocalHTTP: Bool = false, openURL: @escaping @MainActor (URL) -> Void,
        connected: @escaping @MainActor (Instance) async -> Void
    ) {
        self.pairing = pairing
        self.device = device
        self.clock = clock
        self.allowsLocalHTTP = allowsLocalHTTP
        self.openURL = openURL
        self.connected = connected
    }

    // MARK: Actions

    /// What the main button and the Return key do in the current state.
    public func primaryAction() {
        switch state {
        case .found: signIn()
        case .noAnswer, .tooOld, .appTooOld, .ended, .failed: retry()
        case .waiting: openBrowserAgain()
        case .empty, .checking, .notYak, .insecureAddress, .opening, .finishing, .connected: break
        }
    }

    /// Starts the sign-in for the address that was found: asks for a code, opens the browser with it and waits for the
    /// approval.
    public func signIn() {
        guard signInTask == nil, let url = foundURL else { return }
        let attempt = UUID()
        currentAttempt = attempt
        state = .opening
        signInTask = Task { await runSignIn(url, attempt: attempt) }
    }

    /// Opens the address of the same sign-in again, with the same code.
    public func openBrowserAgain() {
        guard case .waiting = state, let browserURL else { return }
        openURL(browserURL)
    }

    /// Ends a sign-in that is starting or waiting, and goes back to the address that was found. An approval that
    /// arrives before the polling stops still adds the installation, without touching the window. Once the token is
    /// here there is nothing to cancel: the sign-in finishes on its own.
    public func cancel() {
        guard let task = signInTask, state != .finishing else { return }
        task.cancel()
        signInTask = nil
        currentAttempt = nil
        state = foundURL == nil ? .empty : .found(name: foundName)
    }

    /// What Escape does: ends an attempt that has not got its token yet, and in every other state closes the window.
    public func escape(closeWindow: () -> Void) {
        switch state {
        case .opening, .waiting: cancel()
        default: closeWindow()
        }
    }

    /// The button after a state that asks again: the address is checked now, or the sign-in starts over.
    public func retry() {
        switch state {
        case .ended, .failed: signIn()
        case .noAnswer, .tooOld, .appTooOld, .notYak: startCheck(waiting: false)
        default: break
        }
    }

    // MARK: Checking the address

    private func typed(_ newValue: String) {
        guard newValue != text, !isFieldLocked else { return }
        text = newValue
        foundURL = nil
        startCheck(waiting: true)
    }

    private func startCheck(waiting: Bool) {
        checkTask?.cancel()
        checkTask = nil
        let parsed: URL?
        let verdict: ConnectState
        switch parse(address) {
        case .empty:
            state = .empty
            return
        case .insecure:
            parsed = nil
            verdict = .insecureAddress
        case .invalid:
            parsed = nil
            verdict = .notYak
        case .address(let value):
            parsed = value
            verdict = .checking
        }
        state = .checking
        checkTask = Task { [clock] in
            guard !Task.isCancelled else { return }
            if waiting {
                do { try await clock.sleep(for: Self.quietTime) } catch { return }
            }
            guard let url = parsed else {
                state = verdict
                return
            }
            await check(url)
        }
    }

    private func check(_ url: URL) async {
        let info: InstanceInfo
        do {
            info = try await pairing.check(url)
        } catch {
            guard !Task.isCancelled else { return }
            state = Self.state(for: error)
            return
        }
        guard !Task.isCancelled else { return }
        foundURL = url
        foundName = info.name
        state = .found(name: info.name)
    }

    private enum Parsed {
        case empty, insecure, invalid
        case address(URL)
    }

    private func parse(_ text: String) -> Parsed {
        let trimmed = text.trimmingCharacters(in: .whitespacesAndNewlines)
        if trimmed.isEmpty { return .empty }
        guard let normalized = InstanceAddress.normalize(trimmed) else { return .invalid }
        guard let separator = trimmed.range(of: "://"), trimmed[..<separator.lowerBound].lowercased() == "http" else {
            return .address(normalized)
        }
        guard allowsLocalHTTP, normalized.host == "localhost",
            var components = URLComponents(url: normalized, resolvingAgainstBaseURL: false)
        else { return .insecure }
        components.scheme = "http"
        return components.url.map(Parsed.address) ?? .invalid
    }

    private static func state(for problem: PairingProblem) -> ConnectState {
        switch problem {
        case .notYak, .invalidAddress: .notYak
        case .serverTooOld: .tooOld
        case .appTooOld: .appTooOld
        case .codeExpired, .denied: .ended
        case .unreachable, .other: .noAnswer
        case .codeInvalid, .codeMayBeUsed, .cancelled: .failed
        }
    }

    // MARK: Signing in

    private func runSignIn(_ url: URL, attempt: UUID) async {
        do {
            let flow = try await pairing.startDeviceFlow(address: url, device: device())
            guard currentAttempt == attempt else { return }
            let browser = Self.browserURL(for: url, code: flow.code.userCode)
            browserURL = browser
            state = .waiting(code: flow.code.userCode)
            if let browser { openURL(browser) }
            let instance = try await pairing.waitForApproval(
                flow,
                onTokenReceived: { [weak self] in
                    Task { @MainActor in self?.tokenArrived(attempt) }
                })
            finish(instance, attempt: attempt)
        } catch {
            guard currentAttempt == attempt else { return }
            end(with: error)
        }
    }

    private func tokenArrived(_ attempt: UUID) {
        if currentAttempt == attempt { state = .finishing }
    }

    /// The sign-in is stored. The installation is added whatever the window did meanwhile, on its own task so that
    /// neither a slow start of the session nor a closed window holds it back. The window changes only when this is
    /// still the current attempt.
    private func finish(_ instance: Instance, attempt: UUID) {
        let connected = connected
        Task { await connected(instance) }
        guard currentAttempt == attempt else { return }
        signInTask = nil
        currentAttempt = nil
        state = .connected(instance)
    }

    private func end(with problem: PairingProblem) {
        signInTask = nil
        currentAttempt = nil
        if case .other = problem { state = .failed } else { state = Self.state(for: problem) }
    }

    /// `<yak>/device?code=<code>` on the address that was checked, whatever address the answer names.
    private static func browserURL(for address: URL, code: String) -> URL? {
        guard var components = URLComponents(url: address, resolvingAgainstBaseURL: false) else { return nil }
        components.path = "/device"
        components.queryItems = [URLQueryItem(name: "code", value: code)]
        return components.url
    }
}
