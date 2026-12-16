import Foundation

#if canImport(os)
    import os
#endif

/// The case and code of a failure, never the server's message or details.
private func describe(_ failure: any Error) -> String {
    switch failure as? APIFailure {
    case .server(let error)?: "server \(error.code)"
    case .network(let code)?: "network \(code.rawValue)"
    case .notYak?: "notYak"
    case .some: "api failure"
    case nil: "\(type(of: failure))"
    }
}

private func logFailure(_ message: String) {
    #if canImport(os)
        Logger(subsystem: "YakKit", category: "InstanceSession").error("\(message, privacy: .public)")
    #endif
}

/// Everything a session takes from outside: the network, the files, time and ids.
public struct SessionEnvironment: Sendable {
    public let http: any HTTPTransport
    public let webSockets: any WebSocketConnector
    public let files: any FileStore
    public let clock: any YakClock
    public let makeID: @Sendable () -> UUID
    public let appVersion: String
    public let systemDescription: String
    /// True only in the app's Debug test mode: the realtime socket and the terminal socket may then use `ws`.
    public let allowsInsecureRealtime: Bool
    /// The background upload link of an instance; nil sends files with foreground requests. The closure runs on every
    /// use (the outbox and the upload summaries each call it) and must return the same link, and so the same ledger,
    /// for one instance every time. The background session's delegate must report to that same ledger. A new ledger
    /// per call would never hear completions or progress of the other.
    public let uploads: (@Sendable (UUID) -> UploadLink?)?
    /// When true, a revoked sign-in keeps the instance's composer drafts and cached lists on disk, along with the outbox,
    /// so the text a person wrote is still there after they sign in again. The phone app wipes them on purpose.
    public let keepsLocalDataWhenSignedOut: Bool

    public init(
        http: any HTTPTransport, webSockets: any WebSocketConnector, files: any FileStore, clock: any YakClock,
        makeID: @escaping @Sendable () -> UUID, appVersion: String, systemDescription: String,
        allowsInsecureRealtime: Bool, uploads: (@Sendable (UUID) -> UploadLink?)? = nil,
        keepsLocalDataWhenSignedOut: Bool = false
    ) {
        self.keepsLocalDataWhenSignedOut = keepsLocalDataWhenSignedOut
        self.http = http
        self.webSockets = webSockets
        self.files = files
        self.clock = clock
        self.makeID = makeID
        self.appVersion = appVersion
        self.systemDescription = systemDescription
        self.allowsInsecureRealtime = allowsInsecureRealtime
        self.uploads = uploads
    }
}

public enum SessionStatus: Equatable, Sendable {
    case starting, active, needsPairing, tokenUnreadable
    case appTooOld(minimum: Int)
    case serverTooOld
}

public enum SendProblem: Error, Equatable, Sendable {
    /// The session is not signed in, or has stopped.
    case notActive
    /// The outbox could not write the message to the disk.
    case notSaved
}

/// One paired instance at run time: the client, realtime connection, thread list, open threads, outbox
/// and cache, with the rules for what ends or pauses them.
public actor InstanceSession {
    private struct OpenThread {
        let engine: ThreadEngine
        let token: Int
        var callers: Int
        var forwarders: [Task<Void, Never>] = []
        var realtimeForwarder: Task<Void, Never>?
    }

    public nonisolated let instance: Instance
    nonisolated let embedSessionBroker = EmbedSessionBroker()

    private let instances: InstanceStore
    private let tokens: any TokenStore
    let environment: SessionEnvironment
    private let statusBroadcast = Broadcast(SessionStatus.starting)
    private let connectionBroadcast = Broadcast(ConnectionState.offline)

    private var isStarted = false
    /// A running stop; a start that arrives meanwhile waits for it instead of being undone by it.
    private var stopping: Task<Void, Never>?
    /// A running revoke. A start that arrives meanwhile waits for it, or the revoke would release the parts of the new
    /// run under it and leave its realtime socket open with nothing to close it.
    private var revoking: Task<Void, Never>?
    /// Counts starts and stops, so an answer that arrives after a stop is dropped.
    private var runID = 0
    private(set) var hasEnded = false
    private(set) var isUnpairing = false
    private var runningUnpair: Task<Bool, any Error>?
    /// Awaited before each outbox update reaches a thread engine; a test holds an update here.
    private var forwardingGate: (@Sendable (OutboxUpdate) async -> Void)?
    private var nextToken = 0

    private var client: APIClient?
    private var meRequester: APIClient?
    private var currentMe: Me?
    private var cache: Cache?
    private var offlineCopyStore: OfflineCopyStore?
    /// Set when the copies were erased (revoked, unpaired); the store stays invalidated until `start()` runs again with
    /// a token, so a capture that finishes late writes nothing.
    private var hasErasedOfflineCopies = false
    private var overview: OverviewActions?
    private var lifecycle: ThreadLifecycle?
    private var currentOutbox: Outbox?
    private var outboxRelay: Task<Void, Never>?
    private var outboxUpdateReceivers: [Int: AsyncStream<OutboxUpdate>.Continuation] = [:]
    private var nextOutboxUpdateReceiver = 0
    private var feed: ThreadListFeed?
    private var realtime: RealtimeClient?
    private var desktopContinuation: AsyncStream<PersonChannelMessage>.Continuation?
    private var desktopForwarder: Task<Void, Never>?
    private(set) var desktopSubscribed: (name: String, client: RealtimeClient)?
    private var connectionForwarder: Task<Void, Never>?
    private var meRetryTask: Task<Void, Never>?
    private var desktopChannelWatcher: Task<Void, Never>?
    /// How often a Mac without a desktop channel asks `me` again; a server that gains the channel is found within it.
    static let desktopChannelRecheckInterval: Duration = .seconds(600)
    private var lastDesktopConnection: ConnectionState?
    private var isDesktopSubscribed = false
    private var threads: [String: OpenThread] = [:]
    private var overviewFeeds: [String: (feed: OverviewFeed, callers: Int)] = [:]

    public init(instance: Instance, instances: InstanceStore, tokens: any TokenStore, environment: SessionEnvironment) {
        self.instance = instance
        self.instances = instances
        self.tokens = tokens
        self.environment = environment
    }

    // MARK: Reading

    public func statuses() -> AsyncStream<SessionStatus> { statusBroadcast.stream() }
    public func me() -> Me? { currentMe }
    public func threadList() -> ThreadListFeed? { feed }
    /// The filter words the server accepts: this session's `me`, else the last answer kept on the disk. Nil on an
    /// older server, and before any answer was ever stored.
    public func threadFilters() async -> [String]? {
        if let currentMe { return currentMe.threadFilterWords }
        return await cache?.threadFilters()
    }
    public func outbox() -> Outbox? { currentOutbox }

    /// Every change of this session's outbox, whichever outbox it holds at the time, in the order it happened. The
    /// outbox of a later start is covered too. A receiver hears the list an outbox holds when the session begins to
    /// follow it, then every change; what happened before the receiver subscribed is not replayed.
    public func outboxUpdates() -> AsyncStream<OutboxUpdate> {
        let (stream, continuation) = AsyncStream.makeStream(of: OutboxUpdate.self)
        nextOutboxUpdateReceiver += 1
        let identifier = nextOutboxUpdateReceiver
        outboxUpdateReceivers[identifier] = continuation
        continuation.onTermination = { [weak self] _ in
            Task { await self?.dropOutboxUpdateReceiver(identifier) }
        }
        return stream
    }

    private func dropOutboxUpdateReceiver(_ identifier: Int) { outboxUpdateReceivers[identifier] = nil }

    /// Forwards what `outbox` announces to the receivers of `outboxUpdates()`; the outbox it replaces is no longer
    /// listened to.
    private func relayUpdates(of outbox: Outbox) async {
        let updates = await outbox.updates()
        // A stop and start while the stream was being taken has put a newer outbox in place; that one is followed.
        if let currentOutbox, currentOutbox !== outbox { return }
        outboxRelay?.cancel()
        outboxRelay = Task { [weak self] in
            for await update in updates { await self?.relay(update) }
        }
    }

    private func relay(_ update: OutboxUpdate) {
        for receiver in outboxUpdateReceivers.values { receiver.yield(update) }
    }
    public func connectionStates() -> AsyncStream<ConnectionState> { connectionBroadcast.stream() }
    /// The signed-in client for a feature's requests. Nil unless the session is active. Fetch it again for each
    /// request; a client kept past `stop()` or a revoke still carries the old token.
    public func apiClient() -> APIClient? { isActive ? client : nil }
    /// The instance's cache, erased on unpair and revoke. Nil unless the session is active.
    public func instanceCache() -> Cache? { isActive ? cache : nil }
    /// The Overview's actions, made with the client and cache at start. Nil unless the session is active.
    public func overviewActions() -> OverviewActions? { isActive ? overview : nil }
    /// Star, close and delete a thread; nil unless the session is active.
    public func threadLifecycle() -> ThreadLifecycle? { isActive ? lifecycle : nil }
    public nonisolated var clock: any YakClock { environment.clock }

    private var isActive: Bool { isStarted && !hasEnded && statusBroadcast.value == .active }

    // MARK: Start and stop

    /// Reads the token and asks `me`. Repeating it while started changes nothing.
    public func start() async {
        await stopping?.value
        await revoking?.value
        guard !isStarted else { return }
        isStarted = true
        hasEnded = false
        isUnpairing = false
        runID += 1
        let current = runID
        let token: String?
        do { token = try tokens.token(for: instance.id) } catch {
            logFailure("token read failed: \(type(of: error))")
            isStarted = false
            statusBroadcast.send(.tokenUnreadable)
            return
        }
        guard let token, !token.isEmpty else {
            isStarted = false
            statusBroadcast.send(.needsPairing)
            return
        }
        currentOutbox = nil
        if hasErasedOfflineCopies {
            offlineCopyStore = nil
            hasErasedOfflineCopies = false
        }
        statusBroadcast.send(.starting)
        let transport = SessionTransport(wrapping: environment.http) { [weak self] signal in
            Task { await self?.handle(signal, run: current, token: token) }
        }
        let clock = environment.clock
        client = makeClient(token: token, transport: transport) { try await clock.sleep(for: $0) }
        // `me` is retried by the session's own schedule, so its client does not retry inside.
        let meClient = makeClient(token: token, transport: transport) { _ in throw CancellationError() }
        meRequester = meClient
        do {
            let me = try await meClient.send(.me())
            guard runID == current, isStarted, !hasEnded else { return }
            buildLocalParts()
            await connect(me, run: current)
            guard runID == current, !hasEnded else { return }
            statusBroadcast.send(.active)
        } catch {
            guard runID == current, !hasEnded else { return }
            if let signal = Self.signal(for: error) {
                await handle(signal, run: current, token: token)
                return
            }
            logFailure("me failed at start: \(describe(error))")
            buildLocalParts()
            statusBroadcast.send(.active)
            retryMe(run: current, token: token)
        }
    }

    private func makeClient(
        token: String, transport: any HTTPTransport, sleep: @escaping @Sendable (Duration) async throws -> Void
    ) -> APIClient {
        APIClient(
            baseURL: instance.url, token: token, transport: transport, appVersion: environment.appVersion,
            systemDescription: environment.systemDescription, sleep: sleep)
    }

    private static func signal(for failure: any Error) -> SessionTransport.Signal? {
        switch failure as? APIFailure {
        case .unauthorized(let code): .unauthorized(code: code)
        case .appTooOld(let minimum): .appTooOld(minimum: minimum)
        case .serverTooOld: .serverTooOld
        default: nil
        }
    }

    /// The cache, outbox and thread list work without the network, so they exist as soon as the session is active.
    private func buildLocalParts() {
        guard let client, cache == nil else { return }
        let newCache = Cache(instance: instance.id, files: environment.files, clock: environment.clock)
        cache = newCache
        overview = OverviewActions(
            client: client, cache: newCache, clock: environment.clock, makeID: environment.makeID)
        let newOutbox = Outbox(
            instance: instance.id, client: client, files: environment.files, clock: environment.clock,
            makeID: environment.makeID, uploads: environment.uploads?(instance.id))
        currentOutbox = newOutbox
        let newFeed = ThreadListFeed(
            instance: instance, client: client, cache: newCache, instances: instances, clock: environment.clock)
        feed = newFeed
        lifecycle = ThreadLifecycle(
            client: client, cache: newCache, feed: newFeed, offlineCopies: offlineCopies(), outbox: newOutbox)
        Task {
            // The relay listens before the outbox loads, so no delivery of the run goes unheard.
            await relayUpdates(of: newOutbox)
            await newCache.removeRemovedFeatureData()
            await newOutbox.load()
            await newOutbox.sweepAttachmentFolders(keeping: await newCache.composerAttachmentFolders())
        }
    }

    /// Stores what `me` says, then starts realtime and puts every open thread on it.
    private func connect(_ me: Me, run: Int) async {
        currentMe = me
        await cache?.saveThreadFilters(me.threadFilterWords)
        do { try await instances.update(instance.id, from: me) } catch {
            logFailure("instance not updated: \(type(of: error))")
        }
        guard isCurrent(run), let client else { return }
        let configuration = RealtimeConfiguration(
            me.realtime, appVersion: environment.appVersion, allowsInsecure: environment.allowsInsecureRealtime)
        let newRealtime = RealtimeClient(
            configuration: configuration, connector: environment.webSockets,
            authorizer: { socketID, channelName throws(APIFailure) in
                try await client.send(.authorizeChannel(socketID: socketID, channelName: channelName))
            }, clock: environment.clock)
        realtime = newRealtime
        let states = await newRealtime.states()
        guard isCurrent(run) else { return await abandon(newRealtime) }
        let broadcast = connectionBroadcast
        connectionForwarder = Task {
            for await state in states { broadcast.send(state) }
        }
        for id in threads.keys {
            let forwarder = await realtimeForwarder(thread: id, realtime: newRealtime)
            guard isCurrent(run), var entry = threads[id] else {
                forwarder.cancel()
                continue
            }
            entry.realtimeForwarder?.cancel()
            entry.realtimeForwarder = forwarder
            threads[id] = entry
        }
        // A stop or a revoke during the awaits above has already cleared `realtime` and the forwarders, so
        // nothing owns this client any more and it must not run.
        guard isCurrent(run) else { return await abandon(newRealtime) }
        await bindDesktopChannel(me.desktopChannel, on: newRealtime, run: run)
        guard isCurrent(run) else { return await abandon(newRealtime) }
        watchForDesktopChannel(me, run: run)
        await newRealtime.start()
        if !isCurrent(run) { await abandon(newRealtime) }
    }

    /// This Mac's desktop channel as one stream. The session subscribes when `me` names a channel, moves to a new name,
    /// leaves when `me` has none, and subscribes again on a new realtime client, so the stream stays valid until the
    /// session stops (it then ends; a later call makes a new one). A second call ends the stream of the first.
    /// A new reader first gets the connection state and the subscribed signal the session last saw, so a restart of the
    /// reader does not lose them.
    public func desktopEvents() -> AsyncStream<PersonChannelMessage> {
        desktopContinuation?.finish()
        let (stream, continuation) = AsyncStream<PersonChannelMessage>.makeStream(bufferingPolicy: .unbounded)
        desktopContinuation = continuation
        if let lastDesktopConnection { continuation.yield(.connection(lastDesktopConnection)) }
        if isDesktopSubscribed { continuation.yield(.subscribed) }
        return stream
    }

    /// A Mac whose `me` named no desktop channel asks again when it wakes and on a slow timer, so a server that
    /// gains the channel later is followed without restarting the app.
    private func watchForDesktopChannel(_ me: Me, run: Int) {
        desktopChannelWatcher?.cancel()
        desktopChannelWatcher = nil
        guard me.device.kind == "mac", me.desktopChannel == nil else { return }
        let clock = environment.clock
        desktopChannelWatcher = Task { [weak self] in
            while !Task.isCancelled {
                do { try await clock.sleep(for: Self.desktopChannelRecheckInterval) } catch { return }
                guard let self else { return }
                if await self.recheckDesktopChannel(run: run) { return }
            }
        }
    }

    /// Asks `me` once more and binds the channel it names; true once a channel is bound.
    @discardableResult
    private func recheckDesktopChannel(run: Int) async -> Bool {
        guard isCurrent(run), let currentMe, currentMe.device.kind == "mac" else { return false }
        if currentMe.desktopChannel != nil { return true }
        guard let realtime, let requester = meRequester, let me = try? await requester.send(.me()) else { return false }
        // `currentMe` changes before the bind's await, so a second recheck that was waiting on `me` stops here.
        guard isCurrent(run), self.currentMe?.desktopChannel == nil, me.desktopChannel != nil else { return false }
        self.currentMe = me
        await bindDesktopChannel(me.desktopChannel, on: realtime, run: run)
        return true
    }

    /// Follows `me.desktopChannel` on `client`: unsubscribes the old name and subscribes the new one.
    func bindDesktopChannel(_ name: String?, on client: RealtimeClient, run: Int? = nil) async {
        desktopForwarder?.cancel()
        desktopForwarder = nil
        if let previous = desktopSubscribed, previous.name != name || previous.client !== client {
            await previous.client.unsubscribe(personChannel: previous.name)
            desktopSubscribed = nil
            lastDesktopConnection = nil
            isDesktopSubscribed = false
        }
        guard let name else { return }
        let stream = await client.subscribe(personChannel: name)
        // A stop or a revoke during the await has ended the run: nothing may keep this subscription.
        if let run, !isCurrent(run) {
            await client.unsubscribe(personChannel: name)
            return
        }
        desktopSubscribed = (name, client)
        desktopForwarder = Task { [weak self] in
            for await message in stream {
                guard let self, !Task.isCancelled else { return }
                await self.forwardDesktop(message)
            }
        }
    }

    private func forwardDesktop(_ message: PersonChannelMessage) {
        switch message {
        case .connection(let state):
            lastDesktopConnection = state
            if state != .live { isDesktopSubscribed = false }
        case .subscribed: isDesktopSubscribed = true
        default: break
        }
        desktopContinuation?.yield(message)
    }

    private func endDesktopEvents() {
        desktopChannelWatcher?.cancel()
        desktopChannelWatcher = nil
        desktopForwarder?.cancel()
        desktopForwarder = nil
        desktopSubscribed = nil
        lastDesktopConnection = nil
        isDesktopSubscribed = false
        desktopContinuation?.finish()
        desktopContinuation = nil
    }

    /// False once a stop, a start or an ending (a revoke included) has replaced the run.
    private func isCurrent(_ run: Int) -> Bool { runID == run && !hasEnded }

    private func abandon(_ client: RealtimeClient) async {
        if realtime === client { realtime = nil }
        await client.stop()
    }

    /// Asks `me` again by the outbox's schedule until it answers.
    private func retryMe(run: Int, token: String) {
        let clock = environment.clock
        meRetryTask = Task {
            var attempt = 0
            while !Task.isCancelled {
                let delays = OutboxRetryPolicy.delays
                let delay = attempt < delays.count ? delays[attempt] : OutboxRetryPolicy.laterDelay
                attempt += 1
                do { try await clock.sleep(for: delay) } catch { return }
                guard let requester = self.meRequester else { return }
                do {
                    let me = try await requester.send(.me())
                    guard self.runID == run, !self.hasEnded else { return }
                    await self.connect(me, run: run)
                    return
                } catch {
                    if let signal = Self.signal(for: error) {
                        await self.handle(signal, run: run, token: token)
                        return
                    }
                    logFailure("me retry failed: \(describe(error))")
                }
            }
        }
    }

    public func stop() async {
        if let stopping { return await stopping.value }
        runID += 1
        isStarted = false
        let work = Task {
            await self.tearDown(closingThreads: true)
            await self.releaseParts()
        }
        stopping = work
        await work.value
        stopping = nil
    }

    /// Stops the outbox's work and drops everything the session built; the outbox items stay on disk.
    /// After a revoke the shut-down outbox stays readable, so the pairing screen can say why messages are
    /// held, until the next `start()` replaces it.
    private func releaseParts(keepingOutbox: Bool = false) async {
        await currentOutbox?.shutDown()
        if !keepingOutbox {
            outboxRelay?.cancel()
            outboxRelay = nil
        }
        cache = nil
        overview = nil
        lifecycle = nil
        if !keepingOutbox { currentOutbox = nil }
        feed = nil
        realtime = nil
        client = nil
        meRequester = nil
        currentMe = nil
    }

    private func tearDown(closingThreads: Bool) async {
        meRetryTask?.cancel()
        meRetryTask = nil
        connectionForwarder?.cancel()
        connectionForwarder = nil
        endDesktopEvents()
        await realtime?.stop()
        connectionBroadcast.send(.offline)
        await feed?.setVisible(false)
        guard closingThreads else { return }
        let openFeeds = overviewFeeds
        overviewFeeds = [:]
        for entry in openFeeds.values { await entry.feed.close() }
        let open = threads
        threads = [:]
        for entry in open.values {
            for task in entry.forwarders { task.cancel() }
            entry.realtimeForwarder?.cancel()
            await entry.engine.close()
        }
    }

    // MARK: Signals

    /// Each ending is handled once, whichever request reported it.
    /// A signal from a run that has since stopped, or sent with a token that is no longer the stored one, is the answer
    /// to an old sign-in and must not end the new one.
    func handle(_ signal: SessionTransport.Signal, run: Int? = nil, token: String? = nil) async {
        if let run, run != runID { return }
        guard !hasEnded, !isUnpairing else { return }
        hasEnded = true
        switch signal {
        case .unauthorized(let code):
            let work = Task { await self.revoke(code: code, token: token) }
            revoking = work
            await work.value
            revoking = nil
        case .appTooOld(let minimum):
            await stopCalling(.appTooOld(minimum: minimum))
            statusBroadcast.send(.appTooOld(minimum: minimum))
        case .serverTooOld:
            await stopCalling(.serverTooOld)
            statusBroadcast.send(.serverTooOld)
        }
    }

    private func revoke(code: String, token: String?) async {
        do {
            if let token {
                guard try await instances.markRevoked(instance.id, ifTokenIs: token) else {
                    hasEnded = false
                    return
                }
            } else {
                try await instances.markRevoked(instance.id)
            }
        } catch {
            logFailure("instance not marked revoked: \(type(of: error))")
        }
        await pauseOutboxForRevoke(code: code)
        await tearDown(closingThreads: true)
        await eraseCache(keepingDrafts: environment.keepsLocalDataWhenSignedOut)
        await releaseParts(keepingOutbox: true)
        isStarted = false
        statusBroadcast.send(.needsPairing)
    }

    /// A revoke at start finds no outbox yet; one is built and paused so its held items stay readable.
    private func pauseOutboxForRevoke(code: String) async {
        let reason = OutboxPause.unauthorized(code: code)
        if let currentOutbox {
            await currentOutbox.pause(reason)
        } else if let client {
            let held = Outbox(
                instance: instance.id, client: client, files: environment.files, clock: environment.clock,
                makeID: environment.makeID, uploads: environment.uploads?(instance.id))
            await held.pause(reason)
            await relayUpdates(of: held)
            await held.load()
            currentOutbox = held
        }
    }

    /// Realtime, the list's polling and every thread's polling stop; the outbox keeps its items.
    private func stopCalling(_ reason: OutboxPause) async {
        await currentOutbox?.pause(reason)
        await tearDown(closingThreads: false)
        for entry in threads.values { await entry.engine.setVisible(false) }
    }

    private func eraseCache(keepingDrafts: Bool = false) async {
        let target = cache ?? Cache(instance: instance.id, files: environment.files, clock: environment.clock)
        if keepingDrafts { await target.eraseKeepingComposerDrafts() } else { await target.eraseAll() }
        await eraseOfflineCopies()
    }

    /// Stops the session, which closes the open threads and so saves them one last time, then erases the cached copies of
    /// the instance the way a revoke does: all of them, or all but the composer drafts when the environment keeps local
    /// data. For an app that learns of the revoke from the token and not from a request.
    public func eraseCachedContent() async {
        await stop()
        await eraseCache(keepingDrafts: environment.keepsLocalDataWhenSignedOut)
    }

    /// The saved web archives of the instance's threads. One store serves every scene. After the copies were erased
    /// the store refuses every write until the session starts again.
    public func offlineCopies() -> OfflineCopyStore {
        if let offlineCopyStore { return offlineCopyStore }
        let store = OfflineCopyStore(instance: instance.id, files: environment.files, clock: environment.clock)
        offlineCopyStore = store
        return store
    }

    /// Removes every saved copy and stops the store that held them from writing into the erased folder. Called when
    /// the device is revoked, unpaired or the instance is removed.
    public func eraseOfflineCopies() async {
        let store = offlineCopies()
        hasErasedOfflineCopies = true
        await store.invalidate()
    }

    // MARK: Threads

    /// One engine per thread, however many scenes open it. Nil unless the session is active.
    public func openThread(_ id: String) async -> ThreadEngine? {
        guard isActive, let client, let cache else { return nil }
        if var entry = threads[id] {
            entry.callers += 1
            threads[id] = entry
            return entry.engine
        }
        let engine = ThreadEngine(threadID: id, client: client, cache: cache, clock: environment.clock)
        nextToken += 1
        let token = nextToken
        // Registered before the first await, so a second scene finds this engine instead of making another.
        threads[id] = OpenThread(engine: engine, token: token, callers: 1)
        let forwarders = await outboxForwarders(thread: id, engine: engine)
        var realtimeForwarder: Task<Void, Never>?
        if let realtime { realtimeForwarder = await self.realtimeForwarder(thread: id, realtime: realtime) }
        guard var entry = threads[id], entry.token == token else {
            for task in forwarders { task.cancel() }
            realtimeForwarder?.cancel()
            return nil
        }
        entry.forwarders = forwarders
        entry.realtimeForwarder = realtimeForwarder
        threads[id] = entry
        await engine.open()
        return engine
    }

    /// Closes the engine when the last scene leaves.
    public func closeThread(_ id: String) async {
        guard var entry = threads[id] else { return }
        entry.callers -= 1
        guard entry.callers <= 0 else {
            threads[id] = entry
            return
        }
        threads[id] = nil
        if let feed = overviewFeeds.removeValue(forKey: id) { await feed.feed.close() }
        for task in entry.forwarders { task.cancel() }
        entry.realtimeForwarder?.cancel()
        await realtime?.unsubscribe(thread: id)
        await entry.engine.close()
    }

    /// One Overview feed per open thread, however many scenes show it. Nil unless the session is active and the thread is open.
    public func openOverview(_ threadID: String) async -> OverviewFeed? {
        if var existing = overviewFeeds[threadID] {
            existing.callers += 1
            overviewFeeds[threadID] = existing
            return existing.feed
        }
        guard isActive, let client, let overview, let engine = threads[threadID]?.engine else { return nil }
        let feed = OverviewFeed(
            threadID: threadID, client: client, clock: environment.clock, snapshots: await engine.snapshots(),
            changes: await overview.changes())
        // Another scene may have opened the feed, or the thread may have closed, during the awaits above.
        if var existing = overviewFeeds[threadID] {
            await feed.close()
            existing.callers += 1
            overviewFeeds[threadID] = existing
            return existing.feed
        }
        guard isActive, threads[threadID] != nil else {
            await feed.close()
            return nil
        }
        overviewFeeds[threadID] = (feed, 1)
        return feed
    }

    /// Closes the feed when the last caller leaves.
    public func closeOverview(_ threadID: String) async {
        guard var entry = overviewFeeds[threadID] else { return }
        entry.callers -= 1
        guard entry.callers <= 0 else {
            overviewFeeds[threadID] = entry
            return
        }
        overviewFeeds[threadID] = nil
        await entry.feed.close()
    }

    private func realtimeForwarder(thread id: String, realtime: RealtimeClient) async -> Task<Void, Never> {
        let stream = await realtime.subscribe(thread: id)
        let engine = threads[id]?.engine
        return Task {
            for await message in stream { await engine?.receive(message) }
        }
    }

    func setForwardingGate(_ gate: (@Sendable (OutboxUpdate) async -> Void)?) { forwardingGate = gate }

    /// One task reads the outbox's changes and deliveries from a single stream, so the engine hears of a
    /// delivery before the list that no longer holds the delivered item.
    private func outboxForwarders(thread id: String, engine: ThreadEngine) async -> [Task<Void, Never>] {
        guard let currentOutbox else { return [] }
        let updates = await currentOutbox.updates()
        let target = OutboxTarget.thread(id)
        let gate = forwardingGate
        return [
            Task {
                for await update in updates {
                    await gate?(update)
                    switch update {
                    case .items(let items): await engine.outboxChanged(items.filter { $0.target == target })
                    case .delivery(let delivery) where delivery.target == target: await engine.delivered(delivery)
                    case .delivery: break
                    }
                }
            }
        ]
    }

    // MARK: Sending

    /// Saves the draft in the outbox, which sends it as soon as it can.
    public func send(_ draft: OutboxDraft) async throws(SendProblem) -> OutboxItem {
        guard isActive, let currentOutbox else { throw .notActive }
        do { return try await currentOutbox.enqueue(draft) } catch { throw .notSaved }
    }

    /// Edit on a refused or waiting item: the item leaves the outbox and its files stay for the caller. Unavailable
    /// when the item is not there, is sending or may already be on the server; not saved when the disk refused the
    /// change, so the item is still in the outbox.
    public func takeOutboxItem(_ id: UUID) async -> OutboxTakeOutcome {
        guard let currentOutbox else { return .unavailable }
        do { return .taken(try await currentOutbox.take(id)) } catch {
            if error == .notSaved {
                logFailure("outbox item not taken, list not saved")
                return .notSaved
            }
            return .unavailable
        }
    }

    /// Cancel on a task that is being sent: it leaves the outbox with its files unless the answer came first.
    public func cancelSendingOutboxItem(_ id: UUID) async -> OutboxTakeOutcome {
        let outcome = await currentOutbox?.cancelSending(id) ?? .unavailable
        if outcome == .notSaved { logFailure("outbox item not cancelled, list not saved") }
        return outcome
    }

    // MARK: Composer drafts and new threads

    /// Drafts and stored attachments are local files, so they work before the session is active and offline.
    private func draftCache() -> Cache {
        cache ?? Cache(instance: instance.id, files: environment.files, clock: environment.clock)
    }

    public func composerDraft(_ key: ComposerDraftKey) async -> ComposerDraft? {
        await draftCache().composerDraft(key)
    }

    public func saveComposerDraft(_ draft: ComposerDraft?, for key: ComposerDraftKey) async {
        await draftCache().saveComposerDraft(draft, for: key)
    }

    /// Saves the reply being written in a thread on the server so another device can finish it. False when the
    /// session has no connection yet or the request failed (offline, thread gone, throttled); the caller retries
    /// with its next save.
    public func saveThreadDraft(_ text: String, threadID: String) async -> Bool {
        guard isActive, let client else { return false }
        do {
            _ = try await client.send(.saveThreadDraft(threadID, body: text))
            return true
        } catch {
            return false
        }
    }

    /// Writes the bytes where the outbox item with id `sendKey` keeps its attachments.
    public func storeAttachment(
        _ data: Data, fileName: String, contentType: String, reference: String, sendKey: UUID
    ) async throws(FileStoreError) -> OutboxAttachment {
        let safeName = ComposerAttachments.safeFileName(fileName)
        var path = OutboxInbox.attachmentPath(instance: instance.id, item: sendKey, fileName: safeName)
        // A name already taken in this draft's folder gets "-2", "-3" and so on before the extension.
        var counter = 2
        while try environment.files.read(path) != nil {
            path = OutboxInbox.attachmentPath(
                instance: instance.id, item: sendKey,
                fileName: ComposerAttachments.numberedFileName(safeName, counter: counter))
            counter += 1
        }
        try environment.files.write(data, to: path, protection: .untilFirstUnlock)
        return OutboxAttachment(reference: reference, fileName: fileName, contentType: contentType, path: path)
    }

    /// The stored bytes of a draft's attachment, or nil when the file is gone or cannot be read now.
    public func attachmentData(_ attachment: OutboxAttachment) async -> Data? {
        do { return try environment.files.read(attachment.path) } catch {
            logFailure("attachment not read: \(type(of: error))")
            return nil
        }
    }

    /// Whether the stored file of a draft's attachment is there, without reading it. A file that cannot be checked
    /// counts as there, so a draft is not trimmed on a failure that may pass.
    public func attachmentExists(_ attachment: OutboxAttachment) async -> Bool {
        do { return try environment.files.exists(attachment.path) } catch {
            logFailure("attachment not checked: \(type(of: error))")
            return true
        }
    }

    public func discardAttachment(_ attachment: OutboxAttachment) async {
        do { try environment.files.remove(attachment.path) } catch {
            logFailure("attachment not removed: \(type(of: error))")
        }
    }

    public func newThreadOptions() async throws(APIFailure) -> NewThreadOptions {
        guard let client else { throw .network(.notConnectedToInternet) }
        return try await client.send(.newThreadOptions())
    }

    public func openWork(repo: String, search: String, number: Int?) async throws(APIFailure) -> OpenWorkList {
        guard let client else { throw .network(.notConnectedToInternet) }
        return try await client.send(.openWork(repo: repo, search: search, number: number))
    }

    public func repositoryAccess(_ repo: String) async throws(APIFailure) -> RepositoryAccess {
        guard let client else { throw .network(.notConnectedToInternet) }
        return try await client.send(.repositoryAccess(repo: repo))
    }

    // MARK: App state

    public func enterBackground() async {
        guard isActive else { return }
        await realtime?.suspend()
        for entry in threads.values { await entry.engine.flush() }
        await feed?.setVisible(false)
    }

    public func enterForeground() async {
        guard isActive else { return }
        await realtime?.resume()
        await recheckDesktopChannel(run: runID)
        await currentOutbox?.importIncoming()
        for entry in threads.values { await entry.engine.requestCatchUp() }
    }

    public func networkPathChanged(isSatisfied: Bool) async {
        guard isActive else { return }
        await realtime?.networkPathChanged(isSatisfied: isSatisfied)
        if isSatisfied { await currentOutbox?.networkReturned() }
    }

    // MARK: Unpairing

    /// A client for a session that is not started, so `DELETE device` still goes out first.
    private func oneOffClient() -> APIClient? {
        do {
            guard let token = try tokens.token(for: instance.id), !token.isEmpty else { return nil }
            return makeClient(token: token, transport: environment.http) { _ in throw CancellationError() }
        } catch {
            logFailure("token read failed: \(type(of: error))")
            return nil
        }
    }

    /// Forgets the instance on this Mac first, so quitting during the server call leaves nothing behind, then tells the
    /// server. Throws, with nothing else changed, when the stored sign-in cannot be removed.
    public func unpairLocalFirst() async throws {
        _ = try await unpairLocalFirstReportingServer()
    }

    /// Like `unpairLocalFirst`, and says whether Yak no longer lists this device: true when the server answered the
    /// removal or no longer knows the sign-in, false when it could not be reached or the call was skipped.
    public func unpairLocalFirstReportingServer() async throws -> Bool {
        if let runningUnpair { return try await runningUnpair.value }
        let task = Task { try await self.unpairLocalFirstOnce() }
        runningUnpair = task
        defer { runningUnpair = nil }
        // Cancelling the caller that started the unpair cancels its server call; a caller that only waits does not.
        return try await withTaskCancellationHandler {
            try await task.value
        } onCancel: {
            task.cancel()
        }
    }

    private func unpairLocalFirstOnce() async throws -> Bool {
        guard !isUnpairing else { return false }
        isUnpairing = true
        let deviceClient = client ?? oneOffClient()
        do { try await instances.remove(instance.id) } catch {
            isUnpairing = false
            throw error
        }
        await eraseLocalCopies()
        guard let deviceClient else { return false }
        do {
            _ = try await deviceClient.send(.unpair())
            return true
        } catch {
            logFailure("device not removed on the server: \(describe(error))")
            if case APIFailure.unauthorized = error { return true }
            return false
        }
    }

    private func eraseLocalCopies() async {
        hasEnded = true
        runID += 1
        await tearDown(closingThreads: true)
        await eraseCache()
        await currentOutbox?.eraseAll()
        do { try environment.files.remove(InstanceFolders.outbox(instance.id)) } catch {
            logFailure("outbox not erased: \(type(of: error))")
        }
        await releaseParts()
        isStarted = false
        statusBroadcast.send(.needsPairing)
    }

    /// Tells the server, then erases every copy this phone holds of the instance and forgets it.
    public func unpair() async {
        guard !isUnpairing else { return }
        isUnpairing = true
        if let deviceClient = client ?? oneOffClient() {
            do { _ = try await deviceClient.send(.unpair()) } catch {
                logFailure("device not removed on the server: \(describe(error))")
            }
        }
        hasEnded = true
        runID += 1
        await tearDown(closingThreads: true)
        await eraseCache()
        // A shut-down outbox ignores eraseAll, so the folder is removed here whatever the outbox says.
        await currentOutbox?.eraseAll()
        do { try environment.files.remove(InstanceFolders.outbox(instance.id)) } catch {
            logFailure("outbox not erased: \(type(of: error))")
        }
        do { try await instances.remove(instance.id) } catch {
            logFailure("instance not removed: \(type(of: error))")
        }
        await releaseParts()
        isStarted = false
        statusBroadcast.send(.needsPairing)
    }
}

extension InstanceSession: SandboxWarmupService {
    public func askForWarmSandbox(repo: String, holder: String) async -> SandboxWarmupAnswer {
        guard let client else { return .other }
        do {
            let answer = try await client.send(.askForWarmSandbox(repo: repo, holder: holder))
            return answer.state == "off" ? .off : .other
        } catch {
            // A validation error will repeat for this repository; a busy server (429) and the rest may pass.
            if case .server(let failure) = error, (400..<500).contains(failure.status), failure.status != 429 {
                return .rejected
            }
            return .other
        }
    }

    public func releaseWarmSandbox(holder: String) async {
        guard let client else { return }
        _ = try? await client.send(.releaseWarmSandbox(holder: holder))
    }
}
