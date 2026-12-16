import Foundation
import OSLog
import Observation
import YakKit

/// One `InstanceSession` per Yak installation, with the health of each and which one new tasks go to.
/// Each session starts and fails alone: a Yak that is down changes nothing for another.
@MainActor @Observable
public final class QuickSessions {
    /// How often an installation that is too old (the app or the server) is asked again.
    private static let recheckInterval = Duration.seconds(30 * 60)
    private static let defaultKey = "quick.defaultInstallation"

    public private(set) var installations: [Instance] = []

    @ObservationIgnored private let instances: InstanceStore
    @ObservationIgnored private let tokens: any TokenStore
    @ObservationIgnored private let defaults: any KeyValueStore
    @ObservationIgnored private let makeEnvironment: @Sendable () -> SessionEnvironment
    @ObservationIgnored private let networkUpdates: @Sendable () -> AsyncStream<Bool>
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private var recheckWatcher: Task<Void, Never>?
    @ObservationIgnored private var rechecking: Set<UUID> = []
    @ObservationIgnored private var sessions: [UUID: InstanceSession] = [:]
    @ObservationIgnored private var watchers: [UUID: Task<Void, Never>] = [:]
    @ObservationIgnored private var networkWatcher: Task<Void, Never>?
    @ObservationIgnored private var networkReaction: Task<Void, Never>?
    @ObservationIgnored private var changeReceivers: [Int: AsyncStream<UUID>.Continuation] = [:]
    @ObservationIgnored private var nextReceiver = 0
    private var statuses: [UUID: SessionStatus] = [:]
    private var failedRequests: Set<UUID> = []
    private var hasNetwork = true
    @ObservationIgnored private var hasLoadedInstallations = false
    @ObservationIgnored private var loadWaiters: [CheckedContinuation<Void, Never>] = []
    private var defaultID: UUID?

    public init(
        instances: InstanceStore, tokens: any TokenStore, defaults: any KeyValueStore,
        makeEnvironment: @escaping @Sendable () -> SessionEnvironment,
        networkUpdates: @escaping @Sendable () -> AsyncStream<Bool>, clock: any YakClock = SystemClock()
    ) {
        self.instances = instances
        self.tokens = tokens
        self.defaults = defaults
        self.makeEnvironment = makeEnvironment
        self.networkUpdates = networkUpdates
        self.clock = clock
        defaultID = defaults.data(forKey: Self.defaultKey)
            .flatMap { String(data: $0, encoding: .utf8) }
            .flatMap(UUID.init(uuidString:))
    }

    public var defaultInstallation: Instance? {
        installations.first { $0.id == defaultID } ?? installations.first
    }

    /// True once the stored installations are read, so an empty `installations` means there are none.
    public var isLoaded: Bool { hasLoadedInstallations }

    public func session(_ id: UUID) -> InstanceSession? { sessions[id] }

    /// Returns once the stored installations are read.
    public func waitUntilLoaded() async {
        guard !hasLoadedInstallations else { return }
        await withCheckedContinuation { loadWaiters.append($0) }
    }

    /// Called after an installation was removed, for what lives outside the sessions: its background uploads.
    @ObservationIgnored public var removed: (@MainActor (UUID) async -> Void)?

    /// Returns once the session of `id` has an answer (any status but `starting`), or after `limit`. A request right
    /// after launch would otherwise find no signed-in client yet.
    public func waitUntilSettled(_ id: UUID, limit: Duration) async {
        let changes = sessionChanges()
        guard statuses[id] == .starting else { return }
        let clock = clock
        let (done, finish) = AsyncStream<Void>.makeStream()
        let watcher = Task { @MainActor [weak self] in
            for await changed in changes where changed == id && self?.statuses[id] != .starting { break }
            finish.yield()
        }
        let timer = Task {
            try? await clock.sleep(for: limit)
            finish.yield()
        }
        for await _ in done { break }
        watcher.cancel()
        timer.cancel()
    }

    /// The id of an installation each time its session was replaced or its status changed, so a reader of the
    /// session's outbox knows when to look again.
    public func sessionChanges() -> AsyncStream<UUID> {
        let (stream, continuation) = AsyncStream.makeStream(of: UUID.self)
        nextReceiver += 1
        let identifier = nextReceiver
        changeReceivers[identifier] = continuation
        continuation.onTermination = { [weak self] _ in
            Task { @MainActor in self?.changeReceivers[identifier] = nil }
        }
        return stream
    }

    private func announceChange(_ id: UUID) {
        for receiver in changeReceivers.values { receiver.yield(id) }
    }

    public func health(_ id: UUID) -> InstallationHealth {
        InstallationHealth.resolve(
            status: statuses[id] ?? .starting, hasNetwork: hasNetwork, lastRequestFailed: failedRequests.contains(id))
    }

    public func setDefault(_ id: UUID) {
        guard installations.contains(where: { $0.id == id }) else { return }
        let changed = defaultID != id
        defaultID = id
        defaults.set(Data(id.uuidString.utf8), forKey: Self.defaultKey)
        if changed { announceChange(id) }
    }

    /// A request to this installation answered, or did not. Only a request the person made counts.
    public func noteRequest(_ id: UUID, failed: Bool) {
        if failed {
            if failedRequests.insert(id).inserted { announceChange(id) }
        } else if failedRequests.remove(id) != nil {
            announceChange(id)
            // The installation answers again: the uploads that failed meanwhile start again.
            let session = sessions[id]
            Task { await session?.retryFailedUploads() }
        }
    }

    /// Reads the stored installations from disk and erases the folders of replaced sign-ins; no network, no session.
    /// After this `installations`
    /// is complete, so the hotkey can work while the Yaks still have to answer.
    public func loadInstallations() async {
        installations = Self.ordered(await instances.all())
        hasLoadedInstallations = true
        let waiters = loadWaiters
        loadWaiters = []
        for waiter in waiters { waiter.resume() }
        await eraseReplaced()
    }

    /// False when the stored installation list could not be decoded: `installations` is then empty without any being unpaired.
    public func isStoreReadable() async -> Bool { await instances.isListReadable }

    /// Starts a session for every stored installation at the same time, watches the network and asks the installations
    /// that are too old again every half hour.
    public func start() async {
        if !hasLoadedInstallations { await loadInstallations() }
        if networkWatcher == nil {
            let updates = networkUpdates()
            networkWatcher = Task { [weak self] in
                for await isOnline in updates { self?.networkUpdated(isOnline) }
            }
        }
        if recheckWatcher == nil {
            let clock = clock
            recheckWatcher = Task { [weak self] in
                while !Task.isCancelled {
                    do { try await clock.sleep(for: Self.recheckInterval) } catch { return }
                    await self?.recheckTooOld()
                }
            }
        }
        await forEachInstallation { instance in
            guard self.sessions[instance.id] == nil else { return }
            await self.startSession(for: instance)
        }
    }

    /// Adds an installation the sign-in just stored, or replaces the sign-in of one that is already here. The same
    /// person keeps the id, so drafts and waiting tasks stay where they are. Another person arrives with a new id: the
    /// old session ends and the old id's folder is erased, and the default moves to the new id.
    public func add(_ instance: Instance) async {
        // A late answer of an older sign-in at the same address: the store already holds another id for it.
        guard await instances.all().contains(where: { $0.id == instance.id }) else { return }
        let existing = installations.first { $0.url == instance.url }
        if let existing {
            await endSession(existing.id)
            failedRequests.remove(existing.id)
        }
        failedRequests.remove(instance.id)
        installations = Self.ordered(installations.filter { $0.url != instance.url } + [instance])
        if let existing, existing.id != instance.id {
            statuses[existing.id] = nil
            await removed?(existing.id)
            await eraseReplaced()
        }
        if defaultID == nil || defaultInstallation == nil { setDefault(instance.id) }
        await startSession(for: instance)
    }

    /// Signs the Mac out of the installation: the local record goes first, then the server is told. The row leaves the
    /// list at once and comes back, with the error thrown, when the stored sign-in cannot be removed.
    public func remove(_ id: UUID) async throws {
        _ = try await removeReportingServer(id)
    }

    /// Like `remove`, and says whether Yak no longer lists this Mac (see `InstanceSession.unpairLocalFirstReportingServer`).
    public func removeReportingServer(_ id: UUID) async throws -> Bool {
        var row = installations.first { $0.id == id }
        installations.removeAll { $0.id == id }
        if row == nil { row = await instances.all().first { $0.id == id } }
        guard let row else { return true }
        let session = sessions[id] ?? makeSession(for: row)
        let didServerRemove: Bool
        do { didServerRemove = try await session.unpairLocalFirstReportingServer() } catch {
            if !installations.contains(where: { $0.id == id }) { installations = Self.ordered(installations + [row]) }
            throw error
        }
        stopWatching(id)
        sessions[id] = nil
        statuses[id] = nil
        failedRequests.remove(id)
        announceChange(id)
        if defaultID == id {
            defaultID = nil
            defaults.set(nil, forKey: Self.defaultKey)
            if let next = installations.first { setDefault(next.id) }
        }
        await removed?(id)
        return didServerRemove
    }

    /// How many tasks of the installation have not started: those in its outbox, or, with no outbox in memory, those
    /// stored on disk. Nil when the stored list cannot be read.
    public func waitingTaskCount(_ id: UUID) async -> Int? {
        if let items = await sessions[id]?.outbox()?.items() { return items.count }
        return OutboxInbox.storedItemCount(instance: id, files: makeEnvironment().files)
    }

    /// The tasks of the installation that have not started: those in its outbox, or, for an installation that has no
    /// sign-in (so no outbox will be built), those stored on disk. Nil while the outbox is not built yet and when the
    /// stored list cannot be read: nothing is known, and the outbox says so when it is ready.
    public func waitingTasks(_ id: UUID) async -> [OutboxItem]? {
        if let items = await sessions[id]?.outbox()?.items() { return items }
        // A token that cannot be read is not a missing one: the session may still sign in.
        let token: String?
        do { token = try tokens.token(for: id) } catch { return nil }
        guard token?.isEmpty ?? true else { return nil }
        return OutboxInbox.storedItems(instance: id, files: makeEnvironment().files)
    }

    /// True when the installation holds text that was typed or set aside, or files that were added, and not started.
    public func hasDraft(_ id: UUID) async -> Bool {
        let cache = Cache(instance: id, files: makeEnvironment().files, clock: clock)
        for key in [ComposerDraftKey.newThread, .setAside] {
            guard let draft = await cache.composerDraft(key) else { continue }
            if !draft.text.allSatisfy(\.isWhitespace) || !draft.attachments.isEmpty { return true }
        }
        return false
    }

    /// After the Mac wakes: a session that is too old starts again, the others catch up and send what waits. Each
    /// installation goes on by itself.
    public func wake() async {
        await forEachSession { id, session in
            if self.isTooOld(id) {
                await self.restart(id, session)
            } else {
                await session.start()
                await session.enterForeground()
                await session.outbox()?.networkReturned()
                await session.retryFailedUploads()
            }
        }
        await refreshNames()
    }

    /// Asks the installation again, the way the "Check again" button does: its session stops and starts.
    public func recheck(_ id: UUID) async {
        guard let session = sessions[id] else { return }
        await restart(id, session)
    }

    /// One path change: the state is set at once, and what follows (restarting sessions that are too old) runs in a task
    /// that the next change cancels, so an installation that does not answer never delays the next change.
    private func networkUpdated(_ isOnline: Bool) {
        setNetwork(isOnline)
        networkReaction?.cancel()
        networkReaction = Task { [weak self] in await self?.reactToNetwork(isOnline) }
    }

    func networkChanged(isOnline: Bool) async {
        setNetwork(isOnline)
        await reactToNetwork(isOnline)
    }

    private func setNetwork(_ isOnline: Bool) {
        let changed = hasNetwork != isOnline || (isOnline && !failedRequests.isEmpty)
        hasNetwork = isOnline
        if isOnline { failedRequests.removeAll() }
        if changed { for instance in installations { announceChange(instance.id) } }
    }

    private func reactToNetwork(_ isOnline: Bool) async {
        await forEachSession { id, session in
            if isOnline, self.isTooOld(id) {
                await self.restart(id, session)
            } else {
                await session.networkPathChanged(isSatisfied: isOnline)
                if isOnline { await session.retryFailedUploads() }
            }
        }
    }

    private func recheckTooOld() async {
        await forEachSession { id, session in
            if self.isTooOld(id) { await self.restart(id, session) }
        }
    }

    private func isTooOld(_ id: UUID) -> Bool {
        switch statuses[id] {
        case .appTooOld?, .serverTooOld?: true
        default: false
        }
    }

    private func forEachSession(_ work: @escaping @MainActor @Sendable (UUID, InstanceSession) async -> Void) async {
        await withTaskGroup(of: Void.self) { group in
            for (id, session) in sessions { group.addTask { await work(id, session) } }
        }
    }

    private func forEachInstallation(_ work: @escaping @MainActor @Sendable (Instance) async -> Void) async {
        await withTaskGroup(of: Void.self) { group in
            for instance in installations { group.addTask { await work(instance) } }
        }
    }

    /// Moves the default away from every replaced instance and erases the replaced folders, so what another person left
    /// is gone and nothing can send from it. Only an id the store recorded is erased, never one that is merely unknown.
    /// A folder that cannot be erased is logged and keeps its record for the next start.
    private func eraseReplaced() async {
        let replaced = await instances.replacedInstances()
        // Oldest first, so a default that was replaced more than once ends at the last one.
        if let defaultID { setDefault(replaced.reduce(defaultID) { $1.old == $0 ? $1.new : $0 }) }
        let files = makeEnvironment().files
        // An open session still writes to its folder; `add` ends it first.
        for entry in replaced where sessions[entry.old] == nil {
            do { try files.remove(InstanceFolders.folder(entry.old)) } catch {
                Logger(subsystem: "QuickCore", category: "QuickSessions")
                    .error("folder not erased: \(String(describing: type(of: error)), privacy: .public)")
                continue
            }
            await instances.forgetReplaced(entry.old)
        }
    }

    private func makeSession(for instance: Instance) -> InstanceSession {
        InstanceSession(instance: instance, instances: instances, tokens: tokens, environment: makeEnvironment())
    }

    private func startSession(for instance: Instance) async {
        let session = makeSession(for: instance)
        sessions[instance.id] = session
        statuses[instance.id] = .starting
        announceChange(instance.id)
        let settled = await watch(instance.id, session, awaitingChange: false)
        await session.start()
        // The caller sees the answer of the start, not the status before it.
        for await _ in settled { break }
        guard sessions[instance.id] === session else { return }
        await refreshNames()
    }

    /// Stops and starts a session whose answer may have changed, for example one that is too old.
    private func restart(_ id: UUID, _ session: InstanceSession) async {
        guard rechecking.insert(id).inserted else { return }
        defer { rechecking.remove(id) }
        let settled = await watch(id, session, awaitingChange: true)
        await session.stop()
        guard sessions[id] === session else { return }
        await session.start()
        for await _ in settled { break }
        guard sessions[id] === session else { return }
        await refreshNames()
    }

    /// The one writer of an installation's status. The stream it returns yields once the status has left `starting`
    /// after the first value, or at once for a new session, so a caller can wait for the answer to a start.
    private func watch(_ id: UUID, _ session: InstanceSession, awaitingChange: Bool) async -> AsyncStream<Void> {
        watchers[id]?.cancel()
        let stream = await session.statuses()
        let settled = AsyncStream<Void>.makeStream()
        watchers[id] = Task { [weak self] in
            defer { settled.continuation.finish() }
            var isCurrentValue = awaitingChange
            for await status in stream {
                guard let self, self.sessions[id] === session else { return }
                self.statuses[id] = status
                if status == .active { Task { await session.retryFailedUploads() } }
                self.announceChange(id)
                if isCurrentValue {
                    isCurrentValue = false
                    continue
                }
                if status != .starting { settled.continuation.yield() }
            }
        }
        return settled.stream
    }

    /// Names and counts that `me` changed, from the store.
    private func refreshNames() async {
        let stored = await instances.all()
        installations = Self.ordered(installations.map { current in stored.first { $0.id == current.id } ?? current })
        // A name, a count or the preview host may have changed with `me`; a reader compares what it shows.
        for instance in installations { announceChange(instance.id) }
    }

    private func endSession(_ id: UUID) async {
        stopWatching(id)
        let session = sessions.removeValue(forKey: id)
        await session?.stop()
    }

    private func stopWatching(_ id: UUID) {
        watchers.removeValue(forKey: id)?.cancel()
    }

    private static func ordered(_ list: [Instance]) -> [Instance] {
        list.sorted { ($0.name.lowercased(), $0.id.uuidString) < ($1.name.lowercased(), $1.id.uuidString) }
    }
}
