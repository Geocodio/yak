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
    case waiting(code: String)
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
    /// True from the press of the button until the browser has the code.
    public private(set) var isStarting = false

    /// A sign-in is under way: the field is locked and the code is waited for.
    public var isSigningIn: Bool { signInTask != nil }
    public var isFieldLocked: Bool { isSigningIn }

    private var text = ""

    @ObservationIgnored private let pairing: Pairing
    @ObservationIgnored private let device: @Sendable () -> DeviceDescription
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let allowsLocalHTTP: Bool
    @ObservationIgnored private let openURL: @MainActor (URL) -> Void
    @ObservationIgnored private let connected: @MainActor (Instance) async -> Void
    @ObservationIgnored private var checkTask: Task<Void, Never>?
    @ObservationIgnored private var signInTask: Task<Void, Never>?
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
        case .empty, .checking, .notYak, .insecureAddress, .connected: break
        }
    }

    /// Starts the sign-in for the address that was found: asks for a code, opens the browser with it and waits for the
    /// approval.
    public func signIn() {
        guard signInTask == nil, let url = foundURL else { return }
        isStarting = true
        state = .found(name: foundName)
        signInTask = Task { await runSignIn(url) }
    }

    /// Opens the address of the same sign-in again, with the same code.
    public func openBrowserAgain() {
        guard case .waiting = state, let browserURL else { return }
        openURL(browserURL)
    }

    /// Ends a sign-in that is starting or waiting, and goes back to the address that was found. An approval that
    /// arrives before the polling stops still adds the installation.
    public func cancel() {
        guard let task = signInTask else { return }
        task.cancel()
        signInTask = nil
        isStarting = false
        state = foundURL == nil ? .empty : .found(name: foundName)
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
        let url: URL
        switch parse(address) {
        case .empty:
            state = .empty
            return
        case .insecure:
            state = .insecureAddress
            return
        case .invalid:
            state = .notYak
            return
        case .address(let parsed): url = parsed
        }
        state = .checking
        checkTask = Task { [clock] in
            guard !Task.isCancelled else { return }
            if waiting {
                do { try await clock.sleep(for: Self.quietTime) } catch { return }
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

    private func runSignIn(_ url: URL) async {
        do {
            let flow = try await pairing.startDeviceFlow(address: url, device: device())
            guard !Task.isCancelled else { return }
            let browser = Self.browserURL(for: url, code: flow.code.userCode)
            browserURL = browser
            isStarting = false
            state = .waiting(code: flow.code.userCode)
            if let browser { openURL(browser) }
            let instance = try await pairing.waitForApproval(flow)
            await finish(instance)
        } catch {
            guard !Task.isCancelled else { return }
            end(with: error)
        }
    }

    /// An approval that won against a cancel still counts: the sign-in is stored, so the installation is added.
    private func finish(_ instance: Instance) async {
        await connected(instance)
        if !Task.isCancelled { signInTask = nil }
        isStarting = false
        state = .connected(instance)
    }

    private func end(with problem: PairingProblem) {
        signInTask = nil
        isStarting = false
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
