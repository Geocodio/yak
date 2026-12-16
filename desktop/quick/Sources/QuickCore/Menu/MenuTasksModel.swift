import Foundation
import Observation
import YakKit

/// Keeps the tasks of every installation fresh for the menu bar. One request at a time per installation: at the open
/// rate while the menu is open, at the closed rate otherwise, and at once after a start, a wake or the network
/// returning. A result without data pauses the installation (see `MenuRefresh`).
@MainActor @Observable
public final class MenuTasksModel {
    public private(set) var tasks = ActiveTasks.make(sources: [], now: Date())
    /// The ids of the rows whose merge was accepted and that have not left the list yet.
    public private(set) var mergingRows: Set<String> = []

    private struct Known {
        var list: ThreadList?
        /// The count a push brought; the next answered list replaces it.
        var pushedNeedsYouCount: Int?
        var listAsOf: Date?
        var outbox: [OutboxItem] = []
        var sentBodies: Set<UUID> = []
        var nextAttempt: Date?
        /// No request before this time: the last answer had no data, or asked to wait.
        var pausedUntil: Date?
        /// Counts pushes, so a fetch that started before one does not replace its count with an older one.
        var pushSequence = 0
        var session: InstanceSession?
        var loop: Task<Void, Never>?
        var outboxTask: Task<Void, Never>?
    }

    /// Opens the thread of a row whose accepted merge ended without merging (the job stopped, needed a token or failed).
    @ObservationIgnored public var onMergeStopped: (@MainActor (ActiveTaskRow) -> Void)?
    @ObservationIgnored private var mergeWatchers: [String: Task<Void, Never>] = [:]
    /// When each merge was accepted. A merge whose row is still "Ready to merge" after two minutes has failed.
    @ObservationIgnored private var mergeStarted: [String: Date] = [:]
    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private var known: [UUID: Known] = [:]
    /// The installations whose desktop channel is subscribed, so the closed poll is only a fallback. Kept apart from
    /// `known`: a channel can be subscribed before the model has met the installation.
    @ObservationIgnored private var liveChannels: Set<UUID> = []
    @ObservationIgnored private var isMenuOpen = false
    @ObservationIgnored private var watcher: Task<Void, Never>?
    @ObservationIgnored private var ticker: Task<Void, Never>?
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
        ticker?.cancel()
        ticker = nil
        for watcher in mergeWatchers.values { watcher.cancel() }
        mergeWatchers = [:]
        for id in Array(known.keys) { forget(id) }
    }

    /// The menu opened or closed: open polls fast, closed polls slowly.
    public func setMenuOpen(_ isOpen: Bool) {
        guard isOpen != isMenuOpen else { return }
        isMenuOpen = isOpen
        ticker?.cancel()
        ticker = nil
        if isOpen {
            refreshNow()
            // The line "Trying again in N seconds" counts down while the menu is open.
            let clock = clock
            ticker = Task { [weak self] in
                while !Task.isCancelled {
                    do { try await clock.sleep(for: .seconds(1)) } catch { return }
                    self?.recompute()
                }
            }
        }
        recompute()
    }

    /// Asks one installation, or all of them, now. An installation that is paused (its last answer had no data, or asked
    /// to wait) is left alone unless `ignoringPause` is set, which only a "Try now" of the person does.
    public func refreshNow(_ id: UUID? = nil, ignoringPause: Bool = false) {
        let now = clock.now()
        for key in Array(known.keys) where id == nil || key == id {
            if !ignoringPause, let until = known[key]?.pausedUntil, until > now { continue }
            restartLoop(key)
        }
    }

    /// The server pushed a new needs-you count: the menu bar shows it now, and the next list answer replaces it.
    public func setNeedsYouCount(_ id: UUID, _ count: Int) {
        if known[id] == nil {
            guard sessions.installations.contains(where: { $0.id == id }) else { return }
            known[id] = Known()
        }
        known[id]?.pushedNeedsYouCount = count
        known[id]?.pushSequence += 1
        recompute()
    }

    /// The desktop channel of an installation is subscribed or not. Losing it asks again at once, so the slow wait of a
    /// live channel does not outlast it.
    public func setChannelLive(_ id: UUID, _ isLive: Bool) {
        guard liveChannels.contains(id) != isLive else { return }
        if isLive { liveChannels.insert(id) } else { liveChannels.remove(id) }
        if !isLive { refreshNow(id) }
    }

    /// Merges the pull requests of a "Ready to merge" row. `.merging` keeps the row in its spinner state until a list
    /// answer no longer has it there; `.openThread` means the caller opens the thread instead.
    public func merge(_ row: ActiveTaskRow) async -> PullRequestMergeOutcome {
        guard let threadID = row.mergeThreadID, !mergingRows.contains(row.id),
            let client = await known[row.installation]?.session?.apiClient()
        else { return .openThread }
        mergingRows.insert(row.id)
        mergeStarted[row.id] = clock.now()
        let outcome = await PullRequestActions(threadID: threadID, client: client).merge()
        if outcome == .merging {
            refreshNow(row.installation, ignoringPause: true)
            watchMerge(row, threadID: threadID, client: client)
        } else {
            endMerge(row)
        }
        return outcome
    }

    private func endMerge(_ row: ActiveTaskRow) {
        mergingRows.remove(row.id)
        mergeStarted[row.id] = nil
        mergeWatchers[row.id]?.cancel()
        mergeWatchers[row.id] = nil
    }

    /// Follows the run of an accepted merge. A run that ends without merging never takes the row off the list, so its
    /// spinner would run for two minutes: it ends at once and the thread opens, where the reason is shown.
    private func watchMerge(_ row: ActiveTaskRow, threadID: String, client: APIClient) {
        mergeWatchers[row.id]?.cancel()
        let clock = clock
        mergeWatchers[row.id] = Task { [weak self] in
            while !Task.isCancelled {
                do { try await clock.sleep(for: .seconds(2)) } catch { return }
                guard let self, self.mergingRows.contains(row.id) else { return }
                guard let run = (try? await client.send(.pullRequests(threadID)))?.mergeAllRun, run.status != "pending"
                else { continue }
                if run.status == "done", run.outcome == "merged" {
                    self.refreshNow(row.installation, ignoringPause: true)
                } else {
                    self.endMerge(row)
                    self.onMergeStopped?(row)
                }
                return
            }
        }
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
        liveChannels.remove(id)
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
        let items = await sessions.waitingTasks(id) ?? []
        known[id]?.outbox = items
        known[id]?.sentBodies = await Self.sentBodies(of: items, session)
        known[id]?.outboxTask = Task { [weak self] in
            for await update in updates {
                guard let self else { return }
                switch update {
                case .items(let items):
                    let sent = await Self.sentBodies(of: items, session)
                    guard !Task.isCancelled else { return }
                    self.known[id]?.outbox = items
                    self.known[id]?.sentBodies = sent
                case .delivery: self.refreshNow(id)
                }
                self.recompute()
            }
        }
        restartLoop(id)
    }

    /// The tasks with files whose upload may have sent the whole body; the rest need no ledger.
    private static func sentBodies(of items: [OutboxItem], _ session: InstanceSession) async -> Set<UUID> {
        var sent: Set<UUID> = []
        for item in items where !item.attachments.isEmpty {
            if await session.uploadMayHaveBeenSent(item.id) { sent.insert(item.id) }
        }
        return sent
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
                // Without a client nothing is asked; the loop waits for a session change to start it again.
                guard let result = await self.fetch(id, session) else { return }
                guard !Task.isCancelled else { return }
                let delay = MenuRefresh.delay(
                    after: result, isMenuOpen: self.isMenuOpen, isChannelLive: self.liveChannels.contains(id))
                let next = self.clock.now().addingTimeInterval(Double(delay.components.seconds))
                self.known[id]?.nextAttempt = next
                self.known[id]?.pausedUntil = MenuRefresh.pauses(result) ? next : nil
                self.recompute()
                do { try await self.clock.sleep(for: delay) } catch { return }
            }
        }
    }

    /// One request for the list of an installation. The menu has its own loop and does not use `ThreadListFeed`: the
    /// feed has no slow rate for a closed menu and ignores Retry-After, and the menu must never ask a server again
    /// faster than it said it may. Nil when the installation has no client (signed out, too old, stopped).
    private func fetch(_ id: UUID, _ session: InstanceSession) async -> MenuRefresh.Result? {
        guard let client = await session.apiClient() else { return nil }
        let result: MenuRefresh.Result
        let sequenceAtStart = known[id]?.pushSequence
        do {
            let list = try await client.send(.threads(filter: .mine))
            guard !Task.isCancelled else { return .cancelled }
            let answeredAt = clock.now()
            known[id]?.list = list
            if known[id]?.pushSequence == sequenceAtStart { known[id]?.pushedNeedsYouCount = nil }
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

    /// The countdown of "Trying again in N seconds"; only an installation that is offline or does not answer has one, so
    /// a healthy installation never changes the menu with the clock.
    static func retrySeconds(health: InstallationHealth, nextAttempt: Date?, now: Date) -> Int? {
        guard health == .offline || health == .notAnswering, let nextAttempt else { return nil }
        return max(Int(nextAttempt.timeIntervalSince(now).rounded(.up)), 1)
    }

    private func recompute() {
        let now = clock.now()
        let sources = sessions.installations.map { installation -> InstallationTasks in
            let state = known[installation.id]
            return InstallationTasks(
                id: installation.id, name: installation.name, host: installation.url.host(),
                health: sessions.health(installation.id), list: state?.list, listAsOf: state?.listAsOf,
                outbox: state?.outbox ?? [],
                retryInSeconds: Self.retrySeconds(
                    health: sessions.health(installation.id), nextAttempt: state?.nextAttempt, now: now),
                sentBodies: state?.sentBodies ?? [], needsYouCount: state?.pushedNeedsYouCount)
        }
        let next = ActiveTasks.make(sources: sources, now: now)
        // A merging row that left the Ready to merge section is done (or changed state); its spinner ends.
        let ready = Set(next.readyToMerge.rows.map(\.id))
        let stillMerging = mergingRows.filter { id in
            ready.contains(id) && mergeStarted[id].map { now.timeIntervalSince($0) < 120 } == true
        }
        if stillMerging != mergingRows {
            mergingRows = stillMerging
            mergeStarted = mergeStarted.filter { stillMerging.contains($0.key) }
        }
        if next != tasks { tasks = next }
    }
}
