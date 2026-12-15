import Foundation

#if canImport(os)
    import os
#endif

public enum ConnectionState: Equatable, Sendable { case live, reconnecting, offline }

/// What one thread's stream delivers.
public enum ThreadChannelMessage: Equatable, Sendable {
    /// Every state change, current state first.
    case connection(ConnectionState)
    /// Both channels are subscribed on a new socket; the engine catches up.
    case subscribed
    /// Authorization or subscription was refused; nil when the server's `pusher:subscription_error` said so.
    case subscriptionFailed(APIFailure?)
    case event(ThreadEvent)
    case pointer(sequence: Int)
}

/// What the per-person channel delivers.
public enum PersonChannelMessage: Equatable, Sendable {
    /// Every state change, current state first.
    case connection(ConnectionState)
    /// The channel is subscribed on a new socket; the app catches up on what it missed.
    case subscribed
    /// Authorization or subscription was refused; nil when the server's `pusher:subscription_error` said so.
    case subscriptionFailed(APIFailure?)
    case notification(DesktopNotification)
    case needsYouChanged
}

public typealias ChannelAuthorizer =
    @Sendable (_ socketID: String, _ channelName: String) async throws(APIFailure) -> ChannelAuthorization

/// One Pusher connection to the instance's Reverb server: handshake, ping, and reconnects with backoff.
public actor RealtimeClient {
    public static let backoff: [Duration] = [.seconds(1), .seconds(2), .seconds(4), .seconds(8), .seconds(15)]

    private static let handshakeTimeout: Duration = .seconds(15)
    private static let pongTimeout: Duration = .seconds(10)

    private enum Phase { case handshake, quiet, awaitingPong }
    private enum Outcome { case dropped, permanent, immediate }

    private let configuration: RealtimeConfiguration?
    private let connector: any WebSocketConnector
    private let authorizer: ChannelAuthorizer
    private let clock: any YakClock
    private let stateBroadcast = Broadcast<ConnectionState>(.offline)

    private var generation = 0
    private var runTask: Task<Void, Never>?
    private var backoffTask: Task<Void, Never>?
    private var networkWaiter: CheckedContinuation<Void, Never>?
    private var connection: (any WebSocketConnection)?
    private var timerTask: Task<Void, Never>?
    private var phase = Phase.handshake
    private var activityTimeout: Duration = .seconds(30)
    private var attempt = 0
    private var hasNetwork = true
    private var currentSocketID: String?
    private var sessionOutcome: Outcome?
    private var subscriptions: [String: ThreadSubscription] = [:]
    private var pendingThreads: [String] = []
    private var threadInFlight: String?
    private var subscribeTask: Task<Void, Never>?
    private var isSuspended = false
    private var person: PersonSubscription?
    private var personTask: Task<Void, Never>?
    private var personAttempt = 0

    private struct PersonSubscription {
        let identifier = UUID()
        let name: String
        let continuation: AsyncStream<PersonChannelMessage>.Continuation
        var hasAnnounced = false
    }

    private struct ThreadSubscription {
        let continuation: AsyncStream<ThreadChannelMessage>.Continuation
        var confirmedChannels: Set<String> = []
        var hasAnnounced = false
    }

    public init(
        configuration: RealtimeConfiguration?, connector: any WebSocketConnector,
        authorizer: @escaping ChannelAuthorizer, clock: any YakClock
    ) {
        self.configuration = configuration
        self.connector = connector
        self.authorizer = authorizer
        self.clock = clock
    }

    /// Does nothing without a configuration (the engines then poll) and when already started.
    public func start() {
        guard configuration != nil, runTask == nil, !isSuspended else { return }
        generation += 1
        let current = generation
        attempt = 0
        runTask = Task { await self.run(generation: current) }
    }

    /// Closes the socket, sets `offline`, stops reconnecting and ends every thread stream and the person stream.
    public func stop() async {
        isSuspended = false
        let finished = subscriptions.values
        subscriptions = [:]
        for subscription in finished { subscription.continuation.finish() }
        person?.continuation.finish()
        person = nil
        await closeConnection()
    }

    private func closeConnection() async {
        subscribeTask?.cancel()
        subscribeTask = nil
        personTask?.cancel()
        personTask = nil
        pendingThreads = []
        threadInFlight = nil
        let task = runTask
        runTask = nil
        generation += 1
        task?.cancel()
        backoffTask?.cancel()
        timerTask?.cancel()
        wakeNetworkWaiter()
        // State is cleared before the first suspension so a start() that runs during the awaits owns
        // a clean slate.
        let closing = connection
        connection = nil
        currentSocketID = nil
        publish(.offline)
        await closing?.close()
        await task?.value
    }

    public func states() -> AsyncStream<ConnectionState> {
        stateBroadcast.stream()
    }

    public func socketID() -> String? { currentSocketID }

    /// Unsatisfied: stops the attempts and shows `offline`, closing nothing. Satisfied: skips any
    /// backoff wait and tries at once with the backoff restarted.
    public func networkPathChanged(isSatisfied: Bool) {
        hasNetwork = isSatisfied
        guard runTask != nil else { return }
        if !isSatisfied {
            backoffTask?.cancel()
            publish(.offline)
            return
        }
        attempt = 0
        backoffTask?.cancel()
        wakeNetworkWaiter()
        publish(currentSocketID != nil ? .live : .reconnecting)
    }

    // MARK: - Run loop

    /// Broadcasts only a change, so subscribers never see the same state twice in a row.
    private func publish(_ state: ConnectionState) {
        guard stateBroadcast.value != state else { return }
        stateBroadcast.send(state)
        for subscription in subscriptions.values { subscription.continuation.yield(.connection(state)) }
        person?.continuation.yield(.connection(state))
    }

    // MARK: - Person channel

    /// One stream per call; a second call ends the first stream. The channel is subscribed again after
    /// every reconnect and left on `suspend()` and `stop()`.
    public func subscribe(personChannel name: String) -> AsyncStream<PersonChannelMessage> {
        let (stream, continuation) = AsyncStream<PersonChannelMessage>.makeStream(bufferingPolicy: .unbounded)
        if let previous = person, previous.name != name {
            Task { await self.sendUnsubscribe(channels: [previous.name]) }
        }
        person?.continuation.finish()
        let subscription = PersonSubscription(name: name, continuation: continuation)
        person = subscription
        continuation.yield(.connection(stateBroadcast.value))
        continuation.onTermination = { [weak self] _ in
            Task { await self?.personStreamEnded(subscription.identifier) }
        }
        personAttempt = 0
        if let socketID = currentSocketID { startPersonSubscription(socketID: socketID) }
        return stream
    }

    /// The reader of the stream went away: the channel is left, so nothing keeps retrying for nobody.
    private func personStreamEnded(_ identifier: UUID) async {
        guard let subscription = person, subscription.identifier == identifier else { return }
        person = nil
        personTask?.cancel()
        personTask = nil
        await sendUnsubscribe(channels: [subscription.name])
    }

    public func unsubscribe(personChannel name: String) async {
        guard let subscription = person, subscription.name == name else { return }
        person = nil
        personTask?.cancel()
        personTask = nil
        await sendUnsubscribe(channels: [name])
        subscription.continuation.finish()
    }

    /// Pauses before the nth retry of a person subscription that failed.
    static let personRetryDelays: [Duration] = [.seconds(2), .seconds(10), .seconds(30), .seconds(60)]

    private func startPersonSubscription(socketID: String, afterDelay: Bool = false) {
        personTask?.cancel()
        personTask = Task { await self.subscribePersonChannel(socketID: socketID, afterDelay: afterDelay) }
    }

    /// Subscribes and, when that fails for a reason that can pass, tries again on the clock until it works, the socket
    /// goes (the next socket starts over) or the channel is left. A refused sign-in (401, 403) is not retried.
    private func subscribePersonChannel(socketID: String, afterDelay: Bool) async {
        var shouldWait = afterDelay
        while currentSocketID == socketID, !Task.isCancelled, let name = person?.name {
            if shouldWait {
                let delay = Self.personRetryDelays[min(personAttempt, Self.personRetryDelays.count - 1)]
                personAttempt += 1
                do { try await clock.sleep(for: delay) } catch { return }
                guard currentSocketID == socketID, !Task.isCancelled, person?.name == name else { return }
            }
            shouldWait = true
            let authorization: ChannelAuthorization
            do throws(APIFailure) {
                authorization = try await authorizer(socketID, name)
            } catch {
                guard currentSocketID == socketID, !Task.isCancelled else { return }
                person?.continuation.yield(.subscriptionFailed(error))
                if Self.isRefusal(error) { return }
                continue
            }
            guard currentSocketID == socketID, !Task.isCancelled, person?.name == name, let connection else { return }
            var data = ["auth": authorization.auth, "channel": name]
            if let channelData = authorization.channelData { data["channel_data"] = channelData }
            guard let payload = json(data) else {
                person?.continuation.yield(.subscriptionFailed(nil))
                return
            }
            do {
                try await connection.send(PusherFrame(event: "pusher:subscribe", data: payload).encoded())
                return
            } catch {
                log("person subscribe send failed: \(type(of: error))")
                guard currentSocketID == socketID, !Task.isCancelled else { return }
                person?.continuation.yield(.subscriptionFailed(nil))
            }
        }
    }

    private static func isRefusal(_ failure: APIFailure) -> Bool {
        switch failure {
        case .unauthorized: true
        case .server(let error): isRefusal(status: error.status)
        default: false
        }
    }

    private static func isRefusal(status: Int?) -> Bool { status == 401 || status == 403 }

    /// The `status` of a `pusher:subscription_error` frame's data, when it has one.
    private static func errorStatus(_ data: String?) -> Int? {
        guard let bytes = data?.data(using: .utf8),
            // Decode probe: a frame without a usable status is treated as a retryable error.
            let object = try? JSONSerialization.jsonObject(with: bytes) as? [String: Any]
        else { return nil }
        return (object["status"] as? NSNumber)?.intValue
    }

    private func handlePersonFrame(_ frame: PusherFrame) {
        guard var subscription = person else { return }
        switch frame.event {
        case "pusher_internal:subscription_succeeded":
            personAttempt = 0
            guard !subscription.hasAnnounced else { return }
            subscription.hasAnnounced = true
            person = subscription
            subscription.continuation.yield(.subscribed)
        case "pusher:subscription_error":
            subscription.continuation.yield(.subscriptionFailed(nil))
            // A refusal (401, 403) is final; any other error is tried again after a pause.
            guard !Self.isRefusal(status: Self.errorStatus(frame.data)) else { return }
            if let socketID = currentSocketID { startPersonSubscription(socketID: socketID, afterDelay: true) }
        case "desktop.notification":
            guard let notification = frame.data?.data(using: .utf8).flatMap(DesktopNotification.decode) else {
                return log("dropped a desktop notification that does not decode")
            }
            subscription.continuation.yield(.notification(notification))
        case "needs-you.changed":
            subscription.continuation.yield(.needsYouChanged)
        default:
            break
        }
    }

    // MARK: - Thread channels

    private static func channelNames(for thread: String) -> [String] {
        ["private-thread.\(thread)", "presence-thread-presence.\(thread)"]
    }

    private static func thread(forChannel channel: String) -> String? {
        for prefix in ["private-thread.", "presence-thread-presence."] where channel.hasPrefix(prefix) {
            let id = String(channel.dropFirst(prefix.count))
            return id.isEmpty ? nil : id
        }
        return nil
    }

    /// One stream per call; a second call for the same thread ends the first stream.
    public func subscribe(thread id: String) -> AsyncStream<ThreadChannelMessage> {
        let (stream, continuation) = AsyncStream<ThreadChannelMessage>.makeStream(bufferingPolicy: .unbounded)
        subscriptions[id]?.continuation.finish()
        subscriptions[id] = ThreadSubscription(continuation: continuation)
        continuation.yield(.connection(stateBroadcast.value))
        if let socketID = currentSocketID { enqueue([id], socketID: socketID) }
        return stream
    }

    public func unsubscribe(thread id: String) async {
        guard let subscription = subscriptions.removeValue(forKey: id) else { return }
        await sendUnsubscribe(for: [id])
        subscription.continuation.finish()
    }

    /// The app went to the background: leaves every channel, closes the socket and shows `offline`.
    /// The threads stay registered for `resume()`.
    public func suspend() async {
        isSuspended = true
        await sendUnsubscribe(for: Array(subscriptions.keys))
        if let name = person?.name { await sendUnsubscribe(channels: [name]) }
        await closeConnection()
    }

    /// The app is back: connects at once and subscribes every kept thread again.
    public func resume() {
        isSuspended = false
        start()
    }

    private func sendUnsubscribe(for threads: [String]) async {
        await sendUnsubscribe(channels: threads.flatMap(Self.channelNames(for:)))
    }

    private func sendUnsubscribe(channels: [String]) async {
        guard currentSocketID != nil, let connection else { return }
        for name in channels {
            guard let data = json(["channel": name]) else { continue }
            let frame = PusherFrame(event: "pusher:unsubscribe", data: data).encoded()
            do { try await connection.send(frame) } catch { log("unsubscribe send failed: \(type(of: error))") }
        }
    }

    private func json(_ object: [String: String]) -> String? {
        let encoder = JSONEncoder()
        encoder.outputFormatting = [.sortedKeys, .withoutEscapingSlashes]
        do {
            return String(decoding: try encoder.encode(object), as: UTF8.self)
        } catch {
            log("frame encoding failed: \(type(of: error))")
            return nil
        }
    }

    /// Queues threads for this socket. One task drains the queue, so only one authorization is in
    /// flight; a thread already queued or in flight is not queued twice.
    private func enqueue(_ threads: [String], socketID: String) {
        for thread in threads where thread != threadInFlight && !pendingThreads.contains(thread) {
            pendingThreads.append(thread)
        }
        guard subscribeTask == nil, !pendingThreads.isEmpty else { return }
        subscribeTask = Task { await self.drainQueue(socketID: socketID) }
    }

    /// Authorizes with this socket's id and subscribes, one channel at a time. Stops at once when the
    /// socket is gone, so the next socket starts over with its own id.
    private func drainQueue(socketID: String) async {
        while currentSocketID == socketID, !Task.isCancelled, !pendingThreads.isEmpty {
            let thread = pendingThreads.removeFirst()
            threadInFlight = thread
            await subscribeChannels(of: thread, socketID: socketID)
            if threadInFlight == thread { threadInFlight = nil }
        }
        if currentSocketID == socketID, !Task.isCancelled { subscribeTask = nil }
    }

    private func subscribeChannels(of thread: String, socketID: String) async {
        for name in Self.channelNames(for: thread) {
            guard currentSocketID == socketID, subscriptions[thread] != nil, let connection else { return }
            let authorization: ChannelAuthorization
            do throws(APIFailure) {
                authorization = try await authorizer(socketID, name)
            } catch {
                guard currentSocketID == socketID else { return }
                subscriptions[thread]?.continuation.yield(.subscriptionFailed(error))
                return
            }
            guard currentSocketID == socketID, subscriptions[thread] != nil else { return }
            var data = ["auth": authorization.auth, "channel": name]
            if let channelData = authorization.channelData { data["channel_data"] = channelData }
            guard let payload = json(data) else {
                subscriptions[thread]?.continuation.yield(.subscriptionFailed(nil))
                return
            }
            do {
                try await connection.send(PusherFrame(event: "pusher:subscribe", data: payload).encoded())
            } catch {
                log("subscribe send failed: \(type(of: error))")
                return
            }
        }
    }

    private func handleChannelFrame(_ frame: PusherFrame) {
        if let channel = frame.channel, channel == person?.name { return handlePersonFrame(frame) }
        guard let channel = frame.channel, let thread = Self.thread(forChannel: channel),
            var subscription = subscriptions[thread]
        else { return }
        switch frame.event {
        case "pusher_internal:subscription_succeeded":
            subscription.confirmedChannels.insert(channel)
            if !subscription.hasAnnounced, subscription.confirmedChannels.count == 2 {
                subscription.hasAnnounced = true
                subscription.continuation.yield(.subscribed)
            }
            subscriptions[thread] = subscription
        case "pusher:subscription_error":
            subscription.continuation.yield(.subscriptionFailed(nil))
        case "thread.event":
            guard channel == "private-thread.\(thread)" else { return }
            switch frame.data?.data(using: .utf8).flatMap(SocketEvent.decode) {
            case .event(let event): subscription.continuation.yield(.event(event))
            case .pointer(let sequence): subscription.continuation.yield(.pointer(sequence: sequence))
            case nil: log("dropped a thread event that does not decode")
            }
        default:
            break
        }
    }

    private func isCurrent(_ generation: Int) -> Bool {
        generation == self.generation && !Task.isCancelled
    }

    private func run(generation: Int) async {
        while isCurrent(generation) {
            if !hasNetwork {
                await withCheckedContinuation { networkWaiter = $0 }
                continue
            }
            publish(.reconnecting)
            let outcome = await attemptConnection(generation: generation)
            guard isCurrent(generation) else { break }
            switch outcome {
            case .permanent:
                publish(.offline)
                finish(generation: generation)
                return
            case .immediate:
                continue
            case .dropped:
                guard hasNetwork else {
                    publish(.offline)
                    continue
                }
                publish(.reconnecting)
                let wait = Self.backoff[min(attempt, Self.backoff.count - 1)]
                attempt += 1
                await backoffWait(wait)
            }
        }
        finish(generation: generation)
    }

    private func finish(generation: Int) {
        if generation == self.generation { runTask = nil }
    }

    private func wakeNetworkWaiter() {
        let waiter = networkWaiter
        networkWaiter = nil
        waiter?.resume()
    }

    private func backoffWait(_ duration: Duration) async {
        let clock = clock
        let task = Task {
            // A cancelled wait is how the network coming back or stop() cuts the wait short.
            do { try await clock.sleep(for: duration) } catch {}
        }
        backoffTask = task
        await task.value
        if backoffTask == task { backoffTask = nil }
    }

    // MARK: - One connection

    private func attemptConnection(generation: Int) async -> Outcome {
        guard let configuration else { return .permanent }
        phase = .handshake
        sessionOutcome = nil
        let opened: any WebSocketConnection
        do {
            opened = try await connector.connect(to: configuration.url)
        } catch {
            log("connect failed: \(type(of: error))")
            return .dropped
        }
        guard isCurrent(generation) else {
            await opened.close()
            return .dropped
        }
        connection = opened
        armTimer(Self.handshakeTimeout, generation: generation)
        while true {
            let text: String
            do {
                text = try await opened.receive()
            } catch {
                log("receive failed: \(type(of: error))")
                break
            }
            guard isCurrent(generation) else { break }
            await handle(text, on: opened, generation: generation)
            if sessionOutcome != nil { break }
        }
        let wasEstablished = currentSocketID != nil
        if generation == self.generation {
            timerTask?.cancel()
            currentSocketID = nil
            connection = nil
        }
        await opened.close()
        if wasEstablished, isCurrent(generation), hasNetwork { publish(.reconnecting) }
        return sessionOutcome ?? .dropped
    }

    private func handle(_ text: String, on opened: any WebSocketConnection, generation: Int) async {
        guard let frame = PusherFrame.decode(text) else { return }
        switch frame.event {
        case "pusher:connection_established":
            guard phase == .handshake, let established = Self.parseEstablished(frame.data) else {
                if phase == .handshake { sessionOutcome = .dropped }
                return
            }
            currentSocketID = established.socketID
            for key in subscriptions.keys {
                subscriptions[key]?.confirmedChannels = []
                subscriptions[key]?.hasAnnounced = false
            }
            let socketID = established.socketID
            subscribeTask?.cancel()
            subscribeTask = nil
            pendingThreads = []
            threadInFlight = nil
            enqueue(subscriptions.keys.sorted(), socketID: socketID)
            person?.hasAnnounced = false
            personAttempt = 0
            if person != nil { startPersonSubscription(socketID: socketID) }
            activityTimeout = .seconds(min(established.activityTimeout, 30))
            attempt = 0
            if hasNetwork { publish(.live) }
        case "pusher:ping":
            do { try await opened.send(PusherFrame(event: "pusher:pong").encoded()) } catch {
                log("pong send failed: \(type(of: error))")
                sessionOutcome = .dropped
                return
            }
        case "pusher:error":
            sessionOutcome = Self.outcome(forErrorData: frame.data)
            return
        default:
            handleChannelFrame(frame)
        }
        if currentSocketID != nil {
            phase = .quiet
            armTimer(activityTimeout, generation: generation)
        }
    }

    private static func parseEstablished(_ data: String?) -> (socketID: String, activityTimeout: Double)? {
        guard let bytes = data?.data(using: .utf8),
            // Decode probe: a malformed connection_established frame gives nil and the caller treats it as a protocol error.
            let object = try? JSONSerialization.jsonObject(with: bytes) as? [String: Any],
            let socketID = object["socket_id"] as? String, !socketID.isEmpty
        else { return nil }
        let reported = (object["activity_timeout"] as? NSNumber)?.doubleValue ?? 30
        return (socketID, reported.isFinite ? max(1, reported) : 30)
    }

    private static func outcome(forErrorData data: String?) -> Outcome {
        guard let bytes = data?.data(using: .utf8),
            // Decode probe: a pusher:error frame without a usable code is treated as a plain drop.
            let object = try? JSONSerialization.jsonObject(with: bytes) as? [String: Any],
            let code = (object["code"] as? NSNumber)?.doubleValue
        else { return .dropped }
        switch code {
        case 4000...4099: return .permanent
        case 4200...4299: return .immediate
        default: return .dropped
        }
    }

    // MARK: - Timers

    private func armTimer(_ duration: Duration, generation: Int) {
        timerTask?.cancel()
        let clock = clock
        timerTask = Task {
            do { try await clock.sleep(for: duration) } catch { return }
            await self.timerFired(generation: generation)
        }
    }

    private func timerFired(generation: Int) async {
        guard isCurrent(generation), let connection else { return }
        switch phase {
        case .handshake:
            sessionOutcome = .dropped
            await connection.close()
        case .quiet:
            phase = .awaitingPong
            armTimer(Self.pongTimeout, generation: generation)
            do { try await connection.send(PusherFrame(event: "pusher:ping").encoded()) } catch {
                log("ping send failed: \(type(of: error))")
                sessionOutcome = .dropped
                await connection.close()
            }
        case .awaitingPong:
            sessionOutcome = .dropped
            await connection.close()
        }
    }

    private func log(_ message: String) {
        #if canImport(os)
            Logger(subsystem: "YakKit", category: "RealtimeClient").error("\(message, privacy: .public)")
        #endif
    }
}
