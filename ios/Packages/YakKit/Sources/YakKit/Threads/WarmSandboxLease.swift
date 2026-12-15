import Foundation

/// What the server said to a request for a warm sandbox. `off` means the instance has the feature switched off, so
/// the composer stops asking. Every other answer, and every failure, is `other`: the thread then starts its own sandbox.
public enum SandboxWarmupAnswer: Sendable, Equatable {
    case off
    case other
}

/// The two calls a new-thread composer makes. Neither throws: a failure only means the thread starts its own sandbox.
public protocol SandboxWarmupService: Sendable {
    func askForWarmSandbox(repo: String, holder: String) async -> SandboxWarmupAnswer
    func releaseWarmSandbox(holder: String) async
}

/// The rules for the warm sandbox a new-thread composer asks for while a person types, so the thread they send
/// starts faster. The server keeps the sandbox for 60 seconds after the last ask.
///
/// - A first ask comes after a pause in typing, once there is text and a repository.
/// - An ask is renewed every 20 seconds while the composer is on screen.
/// - The lease is released at once when the text is cleared, the repository changes, the composer is dismissed or the
///   app leaves the foreground. A new repository is asked for after the pause; coming back asks again at once.
/// - A thread that was sent takes the sandbox, so `markSent()` lets go without a word.
/// - When the server answers `off`, nothing more is asked.
///
/// Requests run one after the other, so a release never overtakes the ask before it.
@MainActor
public final class WarmSandboxLease {
    /// How long typing must pause before the first ask.
    public static let debounce: Duration = .milliseconds(400)
    /// How often a held lease is asked for again.
    public static let renewInterval: Duration = .seconds(20)

    private let service: any SandboxWarmupService
    private let clock: any YakClock
    private let holder: String
    private var repo: String?
    private var hasText = false
    private var isVisible = true
    private var isOff = false
    private var isFinished = false
    /// The repository a lease was asked for and not released since.
    private var held: String?
    private var debounceTask: Task<Void, Never>?
    private var renewTask: Task<Void, Never>?
    private var requests: Task<Void, Never>?

    /// `holder` is this composer's own share of the lease, one per composer instance.
    public init(service: any SandboxWarmupService, clock: any YakClock = SystemClock(), holder: UUID = UUID()) {
        self.service = service
        self.clock = clock
        self.holder = holder.uuidString
    }

    /// The text or the repository changed. `repo` is nil when there is nothing to warm.
    public func update(repo: String?, hasText: Bool) {
        self.repo = repo
        self.hasText = hasText
        reconcile(immediately: false)
    }

    /// False when the app leaves the foreground (the lease is released); true when it comes back.
    public func setVisible(_ visible: Bool) {
        guard visible != isVisible else { return }
        isVisible = visible
        reconcile(immediately: true)
    }

    /// The composer is dismissed. Releases what it holds and ignores everything after.
    public func stop() {
        isFinished = true
        letGo(release: true)
    }

    /// The thread was sent: the server hands the sandbox to it, so nothing is released.
    public func markSent() {
        isFinished = true
        letGo(release: false)
    }

    private var isWanted: Bool { repo != nil && hasText && isVisible }

    private func reconcile(immediately: Bool) {
        guard !isFinished, !isOff else { return }
        guard isWanted, let repo else {
            letGo(release: true)
            return
        }
        if held == repo { return }
        // A change of repository gives the old sandbox back before the new one is asked for.
        letGo(release: true)
        schedule(repo, immediately: immediately)
    }

    private func schedule(_ repo: String, immediately: Bool) {
        debounceTask = Task { [weak self, clock] in
            if !immediately {
                do { try await clock.sleep(for: Self.debounce) } catch { return }
            }
            self?.ask(repo)
        }
    }

    private func ask(_ repo: String) {
        guard !isFinished, !isOff, self.repo == repo, isWanted else { return }
        held = repo
        enqueueAsk(repo)
        renewTask?.cancel()
        renewTask = Task { [weak self, clock] in
            while !Task.isCancelled {
                do { try await clock.sleep(for: Self.renewInterval) } catch { return }
                guard let self, held == repo, isWanted else { return }
                enqueueAsk(repo)
            }
        }
    }

    private func letGo(release: Bool) {
        debounceTask?.cancel()
        debounceTask = nil
        renewTask?.cancel()
        renewTask = nil
        guard held != nil else { return }
        held = nil
        guard release, !isOff else { return }
        enqueue { [service, holder] in await service.releaseWarmSandbox(holder: holder) }
    }

    private func enqueueAsk(_ repo: String) {
        enqueue { [service, holder, weak self] in
            let answer = await service.askForWarmSandbox(repo: repo, holder: holder)
            if answer == .off { await self?.turnOff() }
        }
    }

    private func turnOff() {
        isOff = true
        letGo(release: false)
    }

    private func enqueue(_ operation: @escaping @Sendable () async -> Void) {
        let previous = requests
        requests = Task {
            await previous?.value
            await operation()
        }
    }
}
