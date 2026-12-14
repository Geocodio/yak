import Foundation
import Observation
import YakKit

/// One `InstanceSession` per Yak installation, with the health of each and which one new tasks go to.
/// Each session starts and fails alone: a Yak that is down changes nothing for another.
@MainActor @Observable
public final class QuickSessions {
    private static let defaultKey = "quick.defaultInstallation"

    public private(set) var installations: [Instance] = []

    @ObservationIgnored private let instances: InstanceStore
    @ObservationIgnored private let tokens: any TokenStore
    @ObservationIgnored private let defaults: any KeyValueStore
    @ObservationIgnored private let makeEnvironment: @Sendable () -> SessionEnvironment
    @ObservationIgnored private let networkUpdates: @Sendable () -> AsyncStream<Bool>
    @ObservationIgnored private var sessions: [UUID: InstanceSession] = [:]
    @ObservationIgnored private var watchers: [UUID: Task<Void, Never>] = [:]
    @ObservationIgnored private var networkWatcher: Task<Void, Never>?
    private var statuses: [UUID: SessionStatus] = [:]
    private var failedRequests: Set<UUID> = []
    private var hasNetwork = true
    private var defaultID: UUID?

    public init(
        instances: InstanceStore, tokens: any TokenStore, defaults: any KeyValueStore,
        makeEnvironment: @escaping @Sendable () -> SessionEnvironment,
        networkUpdates: @escaping @Sendable () -> AsyncStream<Bool>
    ) {
        self.instances = instances
        self.tokens = tokens
        self.defaults = defaults
        self.makeEnvironment = makeEnvironment
        self.networkUpdates = networkUpdates
        defaultID = defaults.data(forKey: Self.defaultKey)
            .flatMap { String(data: $0, encoding: .utf8) }
            .flatMap(UUID.init(uuidString:))
    }

    public var defaultInstallation: Instance? {
        installations.first { $0.id == defaultID } ?? installations.first
    }

    public func session(_ id: UUID) -> InstanceSession? { sessions[id] }

    public func health(_ id: UUID) -> InstallationHealth {
        InstallationHealth.resolve(
            status: statuses[id] ?? .starting, hasNetwork: hasNetwork, lastRequestFailed: failedRequests.contains(id))
    }

    public func setDefault(_ id: UUID) {
        guard installations.contains(where: { $0.id == id }) else { return }
        defaultID = id
        defaults.set(Data(id.uuidString.utf8), forKey: Self.defaultKey)
    }

    /// A request to this installation answered, or did not. Only a request the person made counts.
    public func noteRequest(_ id: UUID, failed: Bool) {
        if failed { failedRequests.insert(id) } else { failedRequests.remove(id) }
    }

    /// Starts a session for every stored installation at the same time and watches the network.
    public func start() async {
        installations = Self.ordered(await instances.all())
        if networkWatcher == nil {
            let updates = networkUpdates()
            networkWatcher = Task { [weak self] in
                for await isOnline in updates { await self?.networkChanged(isOnline: isOnline) }
            }
        }
        await withTaskGroup(of: Void.self) { group in
            for instance in installations where sessions[instance.id] == nil {
                group.addTask { await self.startSession(for: instance) }
            }
        }
    }

    /// Adds an installation the sign-in just stored, or replaces the sign-in of one that is already here. The
    /// installation keeps its id, so its drafts and waiting tasks stay where they are.
    public func add(_ instance: Instance) async {
        let existing = installations.first { $0.url == instance.url }
        if let existing { await endSession(existing.id) }
        installations = Self.ordered(installations.filter { $0.url != instance.url } + [instance])
        if defaultID == nil || defaultInstallation == nil { setDefault(instance.id) }
        await startSession(for: instance)
    }

    /// Signs the Mac out of the installation, here and on the server, and forgets it.
    public func remove(_ id: UUID) async {
        if let session = sessions[id] {
            stopWatching(id)
            sessions[id] = nil
            await session.unpair()
        } else {
            try? await instances.remove(id)
        }
        statuses[id] = nil
        failedRequests.remove(id)
        installations.removeAll { $0.id == id }
        if defaultID == id {
            defaultID = nil
            defaults.set(nil, forKey: Self.defaultKey)
            if let next = installations.first { setDefault(next.id) }
        }
    }

    /// After the Mac wakes: a session that could not read its token tries again, and every session catches up.
    public func wake() async {
        for session in Array(sessions.values) {
            await session.start()
            await session.enterForeground()
        }
    }

    func networkChanged(isOnline: Bool) async {
        hasNetwork = isOnline
        for session in Array(sessions.values) { await session.networkPathChanged(isSatisfied: isOnline) }
    }

    private func startSession(for instance: Instance) async {
        let session = InstanceSession(
            instance: instance, instances: instances, tokens: tokens, environment: makeEnvironment())
        sessions[instance.id] = session
        statuses[instance.id] = .starting
        let stream = await session.statuses()
        let settled = AsyncStream<Void>.makeStream()
        watchers[instance.id] = Task { [weak self] in
            defer { settled.continuation.finish() }
            for await status in stream {
                self?.statuses[instance.id] = status
                if status != .starting { settled.continuation.yield() }
            }
        }
        await session.start()
        // The caller sees the answer of the start, not the status before it.
        for await _ in settled.stream { break }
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
