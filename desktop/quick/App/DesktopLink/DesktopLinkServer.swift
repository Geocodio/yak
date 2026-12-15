import Darwin
import Dispatch
import Foundation
import OSLog
import QuickCore

/// One accepted connection of the desktop socket. Everything that touches the descriptor runs on `queue`, so the
/// descriptor is closed once, after the writes that were queued before it.
private final class DesktopLinkConnection: @unchecked Sendable {
    private let descriptor: Int32
    private let queue: DispatchQueue
    private var source: (any DispatchSourceRead)?
    private var reader = DesktopLinkLineReader()
    private var isClosed = false
    private var isSuspended = false
    private let lines: AsyncStream<DesktopLinkLineReader.Output>
    private let continuation: AsyncStream<DesktopLinkLineReader.Output>.Continuation
    private let pending = OSAllocatedUnfairLock(initialState: 0)
    private let onClose: @Sendable (UUID) -> Void
    let identifier = UUID()

    /// More requests than this waiting for an answer end the connection: a peer that writes faster than it reads.
    private static let maxPending = 64
    private static let writeTimeoutSeconds = 5

    init(descriptor: Int32, onClose: @escaping @Sendable (UUID) -> Void) {
        self.descriptor = descriptor
        self.onClose = onClose
        queue = DispatchQueue(label: "desktop-link.connection")
        (lines, continuation) = AsyncStream.makeStream(of: DesktopLinkLineReader.Output.self)
        var on: Int32 = 1
        setsockopt(descriptor, SOL_SOCKET, SO_NOSIGPIPE, &on, socklen_t(MemoryLayout<Int32>.size))
        var timeout = timeval(tv_sec: Self.writeTimeoutSeconds, tv_usec: 0)
        setsockopt(descriptor, SOL_SOCKET, SO_SNDTIMEO, &timeout, socklen_t(MemoryLayout<timeval>.size))
    }

    /// The requests, in order. The stream ends when the connection closes.
    var requests: AsyncStream<DesktopLinkLineReader.Output> { lines }

    func start() {
        let source = DispatchSource.makeReadSource(fileDescriptor: descriptor, queue: queue)
        source.setEventHandler { [self] in readAvailable() }
        source.setCancelHandler { [descriptor] in Darwin.close(descriptor) }
        self.source = source
        source.resume()
    }

    /// Called after a request was answered.
    func finishedOne() { pending.withLock { $0 -= 1 } }

    func send(_ data: Data) {
        queue.async { [self] in
            guard !isClosed else { return }
            var offset = 0
            while offset < data.count {
                let written = data.withUnsafeBytes {
                    Darwin.write(descriptor, $0.baseAddress! + offset, data.count - offset)
                }
                if written <= 0 {
                    if written < 0 && errno == EINTR { continue }
                    closeNow()
                    return
                }
                offset += written
            }
        }
    }

    /// Closes after the answers that are already queued.
    func close() { queue.async { [self] in closeNow() } }

    private func readAvailable() {
        var buffer = [UInt8](repeating: 0, count: 16 * 1024)
        let count = Darwin.read(descriptor, &buffer, buffer.count)
        guard count > 0 else {
            if count < 0 && (errno == EINTR || errno == EAGAIN) { return }
            if count < 0 {
                closeNow()
            } else {
                // The peer finished writing: stop reading, let the answers still being made go out, then close.
                source?.suspend()
                isSuspended = true
                continuation.finish()
            }
            return
        }
        for output in reader.append(Data(buffer[0..<count])) {
            let waiting = pending.withLock {
                $0 += 1
                return $0
            }
            if waiting > Self.maxPending {
                closeNow()
                return
            }
            continuation.yield(output)
        }
        if reader.isClosed { continuation.finish() }
    }

    private func closeNow() {
        guard !isClosed else { return }
        isClosed = true
        continuation.finish()
        if isSuspended { source?.resume() }
        source?.cancel()
        source = nil
        onClose(identifier)
    }
}

/// Answers the main window app on a Unix socket in the app's folder: one JSON object per line. Only a peer that the
/// `PeerChecking` policy accepts is ever read; a refused one is closed without an answer. Reading, writing and the
/// accept loop run on dispatch queues, never on the main thread; the handler runs on the main actor.
@MainActor
final class DesktopLinkServer {
    private static let maxConnections = 8

    private let handler: DesktopLinkHandler
    private let peerCheck: (any PeerChecking)?
    private let socketURL: URL
    private let logger: Logger
    private let acceptQueue = DispatchQueue(label: "desktop-link.accept")
    private var acceptSource: (any DispatchSourceRead)?
    private var connections: [UUID: DesktopLinkConnection] = [:]
    private var lastSnapshot = Data()
    private var hasLoggedRefusal = false

    /// `peerCheck` is nil when the build lacks the main window's identity: the server then does not start.
    init(handler: DesktopLinkHandler, peerCheck: (any PeerChecking)?, folder: URL, logger: Logger) {
        self.handler = handler
        self.peerCheck = peerCheck
        socketURL = folder.appending(path: "desktop.sock")
        self.logger = logger
    }

    func start() async {
        guard let peerCheck else {
            logger.error("not started: no main window identity in this build")
            return
        }
        do {
            let descriptor = try bindSocket()
            lastSnapshot = await handler.listSnapshot()
            let source = Self.makeAcceptSource(
                descriptor: descriptor, queue: acceptQueue, peerCheck: peerCheck, server: self)
            acceptSource = source
            source.resume()
        } catch {
            logger.error("not started: \(String(describing: error), privacy: .public)")
        }
    }

    func stop() {
        acceptSource?.cancel()
        acceptSource = nil
        for connection in connections.values { connection.close() }
        connections = [:]
        unlink(socketURL.path)
    }

    /// Tells every connected main window to ask for the list again, when the list is not the one it last had.
    func announceIfListChanged() async {
        let snapshot = await handler.listSnapshot()
        guard snapshot != lastSnapshot else { return }
        lastSnapshot = snapshot
        announce()
    }

    /// Tells every connected main window to ask again, even when the list looks the same: a sign-in that kept its id
    /// still changes what a tab that shows "Signed out" should do.
    func announceAfterConnect() async {
        lastSnapshot = await handler.listSnapshot()
        announce()
    }

    private func announce() {
        for connection in connections.values { connection.send(DesktopLinkAnswer.installationsChanged.line) }
    }

    // MARK: Socket

    private enum StartFailure: Error {
        case pathTooLong, notASocket
        case system(String)
    }

    /// Makes the folder (mode 0700), removes a socket left by a run that did not clean up, binds, sets mode 0600 and
    /// listens. Returns the listening descriptor.
    private func bindSocket() throws -> Int32 {
        let folder = socketURL.deletingLastPathComponent()
        try FileManager.default.createDirectory(
            at: folder, withIntermediateDirectories: true, attributes: [.posixPermissions: 0o700])
        guard chmod(folder.path, 0o700) == 0 else { throw StartFailure.system("folder mode") }
        var info = stat()
        if lstat(socketURL.path, &info) == 0 {
            guard (info.st_mode & S_IFMT) == S_IFSOCK else { throw StartFailure.notASocket }
            unlink(socketURL.path)
        }
        var address = sockaddr_un()
        address.sun_family = sa_family_t(AF_UNIX)
        let path = Array(socketURL.path.utf8CString)
        guard path.count <= MemoryLayout.size(ofValue: address.sun_path) else { throw StartFailure.pathTooLong }
        withUnsafeMutableBytes(of: &address.sun_path) { target in
            for (index, byte) in path.enumerated() { target[index] = UInt8(bitPattern: byte) }
        }
        let descriptor = socket(AF_UNIX, SOCK_STREAM, 0)
        guard descriptor >= 0 else { throw StartFailure.system("socket") }
        let bound = withUnsafePointer(to: &address) {
            $0.withMemoryRebound(to: sockaddr.self, capacity: 1) {
                bind(descriptor, $0, socklen_t(MemoryLayout<sockaddr_un>.size))
            }
        }
        guard bound == 0, chmod(socketURL.path, 0o600) == 0, listen(descriptor, 8) == 0 else {
            Darwin.close(descriptor)
            unlink(socketURL.path)
            throw StartFailure.system("bind")
        }
        return descriptor
    }

    /// Built outside the main actor: the handlers run on the accept queue, and a closure made in a main-actor method
    /// would assert that it runs on the main queue.
    private nonisolated static func makeAcceptSource(
        descriptor: Int32, queue: DispatchQueue, peerCheck: any PeerChecking, server: DesktopLinkServer
    ) -> any DispatchSourceRead {
        let source = DispatchSource.makeReadSource(fileDescriptor: descriptor, queue: queue)
        source.setEventHandler { [weak server] in accept(on: descriptor, peerCheck: peerCheck, server: server) }
        source.setCancelHandler { Darwin.close(descriptor) }
        return source
    }

    /// Runs on the accept queue. The peer is checked before a single byte is read from it.
    private nonisolated static func accept(on listener: Int32, peerCheck: any PeerChecking, server: DesktopLinkServer?)
    {
        let descriptor = Darwin.accept(listener, nil, nil)
        guard descriptor >= 0 else { return }
        guard peerCheck.isAllowed(socket: descriptor) else {
            Darwin.close(descriptor)
            Task { @MainActor in server?.noteRefusedPeer() }
            return
        }
        Task { @MainActor in
            guard let server, server.connections.count < maxConnections else {
                Darwin.close(descriptor)
                return
            }
            server.adopt(descriptor)
        }
    }

    private func noteRefusedPeer() {
        guard !hasLoggedRefusal else { return }
        hasLoggedRefusal = true
        logger.notice("a peer was refused (later refusals are not logged)")
    }

    private func adopt(_ descriptor: Int32) {
        let connection = DesktopLinkConnection(descriptor: descriptor) { [weak self] identifier in
            Task { @MainActor in self?.connections[identifier] = nil }
        }
        connections[connection.identifier] = connection
        connection.start()
        Task { [handler] in
            for await output in connection.requests {
                switch output {
                case .line(let line):
                    connection.send(await handler.answer(line: line))
                    connection.finishedOne()
                case .tooLong:
                    connection.send(DesktopLinkAnswer.error(id: nil, .lineTooLong).line)
                    connection.close()
                }
            }
            // The requests ended (the peer closed its side): every answer is queued, so close after them.
            connection.close()
        }
    }
}
