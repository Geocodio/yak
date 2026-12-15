import Foundation
import Observation
import YakKit

/// Keeps the tasks of every installation fresh for the menu bar. One request at a time per installation: at the open
/// rate while the menu is open, at the closed rate otherwise, and at once after a start, a wake or the network
/// returning. A result without data pauses the installation (see `MenuRefresh`).
@MainActor @Observable
public final class MenuTasksModel {
    public private(set) var tasks = ActiveTasks.make(sources: [], now: Date())

    private struct Known {
        var list: ThreadList?
        var listAsOf: Date?
        var outbox: [OutboxItem] = []
        var nextAttempt: Date?
        var session: InstanceSession?
        var loop: Task<Void, Never>?
        var outboxTask: Task<Void, Never>?
    }

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private var known: [UUID: Known] = [:]
    @ObservationIgnored private var isMenuOpen = false
    @ObservationIgnored private var watcher: Task<Void, Never>?
    @ObservationIgnored private var healths: [UUID: InstallationHealth] = [:]

    public init(sessions: QuickSessions, clock: any YakClock = SystemClock()) {
        self.sessions = sessions
        self.clock = clock
    }

    public func start() {
        guard watcher == nil else { return }
        let changes = sessions.sessionChanges()
        watcher = Task { [weak self] in
            guard let self else { return }
            await self.reconcile()
            for await id in changes {
                await self.reconcile()
                self.refreshNow(id)
            }
        }
        observeHealth()
    }

    public func stop() {
        watcher?.cancel()
        watcher = nil
        for id in Array(known.keys) { forget(id) }
    }

    /// The menu opened or closed: open polls fast, closed polls slowly.
    public func setMenuOpen(_ isOpen: Bool) {
        guard isOpen != isMenuOpen else { return }
        isMenuOpen = isOpen
        if isOpen { refreshNow() }
        recompute()
    }

    /// Asks one installation, or all of them, now.
    public func refreshNow(_ id: UUID? = nil) {
        for key in Array(known.keys) where id == nil || key == id { restartLoop(key) }
    }

    // MARK: Following the installations

    /// Looks again whenever the health of an installation changes, because "Try now" and the faded icon follow it, and
    /// asks again when an installation that did not answer is back.
    private func observeHealth() {
        withObservationTracking {
            let current = Dictionary(
                uniqueKeysWithValues: sessions.installations.map { ($0.id, sessions.health($0.id)) })
            for (id, health) in current where healths[id] != health {
                let wasDown = healths[id] == .offline || healths[id] == .notAnswering
                healths[id] = health
                if wasDown, health == .ready { refreshNow(id) }
            }
            healths = healths.filter { current[$0.key] != nil }
        } onChange: { [weak self] in
            DispatchQueue.main.async {
                MainActor.assumeIsolated {
                    guard let self, self.watcher != nil else { return }
                    Task { await self.reconcile() }
                    self.observeHealth()
                }
            }
        }
        recompute()
    }

    private func reconcile() async {
        let present = Set(sessions.installations.map(\.id))
        for id in Array(known.keys) where !present.contains(id) { forget(id) }
        for installation in sessions.installations {
            let session = sessions.session(installation.id)
            if known[installation.id] == nil { known[installation.id] = Known() }
            guard known[installation.id]?.session !== session else { continue }
            await adopt(session, for: installation.id)
        }
        recompute()
    }

    private func forget(_ id: UUID) {
        known[id]?.loop?.cancel()
        known[id]?.outboxTask?.cancel()
        known[id] = nil
        recompute()
    }

    /// A new session (or none) for an installation: its saved list is shown at once, its outbox is followed and its
    /// loop starts again.
    private func adopt(_ session: InstanceSession?, for id: UUID) async {
        known[id]?.outboxTask?.cancel()
        known[id]?.outboxTask = nil
        known[id]?.session = session
        guard let session else { return }
        if known[id]?.list == nil, let cache = await session.instanceCache() {
            known[id]?.list = await cache.threadList(.mine)
            known[id]?.listAsOf = await cache.threadListSavedAt(.mine)
        }
        // The stream is taken before the list is read, so nothing falls between them.
        let updates = await session.outboxUpdates()
        known[id]?.outbox = await session.outbox()?.items() ?? []
        known[id]?.outboxTask = Task { [weak self] in
            for await update in updates {
                guard let self else { return }
                switch update {
                case .items(let items): self.known[id]?.outbox = items
                case .delivery: self.refreshNow(id)
                }
                self.recompute()
            }
        }
        restartLoop(id)
    }

    // MARK: The loop

    private func restartLoop(_ id: UUID) {
        guard known[id] != nil else { return }
        let previous = known[id]?.loop
        previous?.cancel()
        known[id]?.loop = Task { [weak self] in
            // Only one request at a time: the cancelled loop finishes first.
            await previous?.value
            while !Task.isCancelled {
                guard let self, let session = self.known[id]?.session else { return }
                let result = await self.fetch(id, session)
                guard !Task.isCancelled else { return }
                let delay = MenuRefresh.delay(after: result, isMenuOpen: self.isMenuOpen)
                self.known[id]?.nextAttempt = self.clock.now().addingTimeInterval(Double(delay.components.seconds))
                self.recompute()
                do { try await self.clock.sleep(for: delay) } catch { return }
            }
        }
    }

    private func fetch(_ id: UUID, _ session: InstanceSession) async -> MenuRefresh.Result {
        guard let client = await session.apiClient() else { return .failed(status: 0, retryAfter: nil) }
        let result: MenuRefresh.Result
        do {
            let list = try await client.send(.threads(filter: .mine))
            guard !Task.isCancelled else { return .cancelled }
            let answeredAt = clock.now()
            known[id]?.list = list
            known[id]?.listAsOf = answeredAt
            await session.instanceCache()?.saveThreadList(list, filter: .mine, savedAt: answeredAt)
            result = .answered
        } catch {
            guard !Task.isCancelled else { return .cancelled }
            switch error {
            case .server(let failure): result = .failed(status: failure.status, retryAfter: failure.retryAfterSeconds)
            case .network: result = .failed(status: nil, retryAfter: nil)
            case .unauthorized: result = .failed(status: 401, retryAfter: nil)
            case .appTooOld, .serverTooOld: result = .failed(status: 426, retryAfter: nil)
            case .notYak, .encodingFailed: result = .failed(status: 0, retryAfter: nil)
            }
        }
        sessions.noteRequest(id, failed: MenuRefresh.countsAsFailedRequest(result))
        return result
    }

    // MARK: What the menu shows

    private func recompute() {
        let now = clock.now()
        let sources = sessions.installations.map { installation -> InstallationTasks in
            let state = known[installation.id]
            return InstallationTasks(
                id: installation.id, name: installation.name, host: installation.url.host(),
                health: sessions.health(installation.id), list: state?.list, listAsOf: state?.listAsOf,
                outbox: state?.outbox ?? [],
                retryInSeconds: state?.nextAttempt.map { max(Int($0.timeIntervalSince(now).rounded(.up)), 1) })
        }
        let next = ActiveTasks.make(sources: sources, now: now)
        if next != tasks { tasks = next }
    }
}
