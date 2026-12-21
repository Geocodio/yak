import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

/// Options with the given repositories, one usable default account unless `accounts` says otherwise.
func panelOptions(
    repos: [String] = ["example/web", "example/api"], accounts: [ClaudeAccount]? = nil, failedSetup: Set<String> = [],
    runningSetup: Set<String> = []
) -> NewThreadOptions {
    let work = ClaudeAccount(
        id: LenientID("1"), name: "Work", kind: "team", isDefault: true, defaultModel: "opus", usable: true,
        status: "ok")
    return NewThreadOptions(
        repos: repos.map {
            NewThreadRepository(
                slug: $0, name: $0,
                setupStatus: failedSetup.contains($0) ? "failed" : runningSetup.contains($0) ? "running" : "ready")
        },
        picker: AccountPicker(accounts: accounts ?? [work], defaultsByRepo: [:]), defaultRepo: repos.first, models: [])
}

func panelMeBody(_ host: String) -> String {
    """
    {"user":{"id":1,"name":"Sam Lee","email":"person@example.test","initials":"SL","isAdmin":false},
     "device":{"id":"d1","name":"Mac","kind":"mac"},
     "instance":{"name":"\(host)","url":"https://\(host)","version":"1"},
     "needsYouCount":0,"realtime":null,"terminal":{"wsUrl":"wss://\(host)/ws"},
     "attachments":{"maxFiles":4,"maxFileBytes":100},"push":{"apns":false,"bundleId":null,"environment":null},
     "features":{}}
    """
}

/// What the test transport answers to one kind of request.
enum PanelAnswer: Sendable {
    case json(Int, String)
    case reply(Int, String, [String: String])
    case fail(URLError.Code)
    case hang
    case gated(Gate, Int, String)
}

/// Answers `me`, the lists, the work lookup and the start of a task by what the request is.
final class PanelTransport: HTTPTransport, @unchecked Sendable {
    private let lock = NSLock()
    private var answers: [String: PanelAnswer] = ["start": .hang]
    private var queued: [String: [PanelAnswer]] = [:]
    private var counts: [String: Int] = [:]

    func set(_ key: String, _ answer: PanelAnswer) { lock.withLock { answers[key] = answer } }
    /// The next requests of this kind get these answers, one each, before `set`'s answer applies again.
    func queue(_ key: String, _ list: [PanelAnswer]) { lock.withLock { queued[key] = list } }
    func count(_ key: String) -> Int { lock.withLock { counts[key] ?? 0 } }

    func setOptions(_ options: NewThreadOptions) throws {
        set("options", .json(200, String(decoding: try JSONEncoder().encode(options), as: UTF8.self)))
    }

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        let url = try #require(request.url)
        let path = url.path
        let key =
            if path.hasSuffix("/me") {
                "me"
            } else if path.hasSuffix("/pull-requests/merge") {
                "merge"
            } else if path.hasSuffix("/pull-requests") {
                "panel"
            } else if path.hasSuffix("/repository-access") {
                "access"
            } else if path.hasSuffix("/threads/new/existing-work") {
                "work"
            } else if path.hasSuffix("/threads/new") {
                "options"
            } else if path.hasSuffix("/threads") && request.httpMethod == "POST" {
                "start"
            } else if path.hasSuffix("/threads") {
                "threads"
            } else {
                "other"
            }
        let host = url.host() ?? ""
        let answer = lock.withLock { () -> PanelAnswer in
            counts[key, default: 0] += 1
            if var list = queued[key], !list.isEmpty {
                let first = list.removeFirst()
                queued[key] = list
                return first
            }
            return answers[key] ?? (key == "me" ? .json(200, panelMeBody(host)) : .json(204, ""))
        }
        switch answer {
        case .json(let status, let body): return try reply(url, status, body)
        case .reply(let status, let body, let headers): return try reply(url, status, body, headers)
        case .fail(let code): throw URLError(code)
        case .hang:
            try await Task.sleep(for: .seconds(3600))
            throw URLError(.timedOut)
        case .gated(let gate, let status, let body):
            await gate.wait()
            return try reply(url, status, body)
        }
    }

    private func reply(_ url: URL, _ status: Int, _ body: String, _ headers: [String: String] = [:]) throws
        -> (Data, HTTPURLResponse)
    {
        let response = try #require(
            HTTPURLResponse(url: url, statusCode: status, httpVersion: nil, headerFields: headers))
        return (Data(body.utf8), response)
    }
}

/// Every sleep lasts a thousandth of what it asks for, so retries of the sessions do not hold a test up.
struct ScaledClock: YakClock {
    func now() -> Date { Date() }
    func sleep(for duration: Duration) async throws { try await Task.sleep(for: duration / 1000) }
}

@MainActor final class PanelHarness {
    let transport = PanelTransport()
    let instances: InstanceStore
    let tokens = InMemoryTokenStore()
    let defaults = Memory()
    let folder: URL
    let files: HeldFiles
    let modelClock = TickClock()
    let settingsDefaults: UserDefaults
    var settings: QuickSettings { QuickSettings(defaults: settingsDefaults) }
    let network = AsyncStream<Bool>.makeStream()
    let sessions: QuickSessions
    /// The background upload link of every instance, when the harness was made with uploads.
    let uploads: UploadRig?

    init(uploads hasUploads: Bool = false) {
        let suite = "panel-model-\(UUID().uuidString)"
        settingsDefaults = UserDefaults(suiteName: suite)!
        settingsDefaults.removePersistentDomain(forName: suite)
        instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
        folder = FileManager.default.temporaryDirectory.appending(path: "panel-model-\(UUID().uuidString)")
        files = HeldFiles(DiskFileStore(root: folder))
        let rig = hasUploads ? UploadRig(files: files) : nil
        uploads = rig
        let link: (@Sendable (UUID) -> UploadLink?)? = rig.map { rig in { @Sendable id in rig.link(for: id) } }
        let environment = SessionEnvironment(
            http: transport, webSockets: NoSockets(), files: files, clock: ScaledClock(), makeID: UUID.init,
            appVersion: "1.0", systemDescription: "test", allowsInsecureRealtime: false,
            uploads: link, keepsLocalDataWhenSignedOut: true)
        let updates = network.stream
        sessions = QuickSessions(
            instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
            networkUpdates: { updates })
    }

    deinit { try? FileManager.default.removeItem(at: folder) }

    @discardableResult
    func pair(_ host: String) async throws -> Instance {
        try await instances.add(url: URL(string: "https://\(host)")!, name: host, userName: "Sam", token: "secret")
    }

    /// The model of an installation that the sessions already know.
    func model(_ instance: Instance, settleTimeout: Duration = .seconds(5)) async -> TaskPanelModel {
        await sessions.loadInstallations()
        return TaskPanelModel(
            sessions: sessions, files: files, clock: modelClock, settings: settings, installation: instance,
            settleTimeout: settleTimeout)
    }

    /// The lists that an earlier run left on disk.
    func seedLists(_ instance: Instance, _ options: NewThreadOptions, lastRepo: String? = nil, age: Duration = .zero)
        throws
    {
        let context = ShareContext(
            instanceName: instance.name, limits: ShareLimits(maxFiles: 4, maxFileBytes: 100), options: options,
            lastRepo: lastRepo, updatedAt: Date().addingTimeInterval(-Double(age.components.seconds)))
        try ShareContextStore.write(context, instance: instance.id, files: files)
    }

    func draft(_ instance: Instance) async -> ComposerDraft? {
        await Cache(instance: instance.id, files: files, clock: modelClock).composerDraft(.newThread)
    }

    func saveDraft(_ instance: Instance, _ draft: ComposerDraft) async {
        await Cache(instance: instance.id, files: files, clock: modelClock).saveComposerDraft(draft, for: .newThread)
    }

    func outboxItems(_ instance: Instance) async -> [OutboxItem] {
        await sessions.session(instance.id)?.outbox()?.items() ?? []
    }

    /// The outbox list as it is on disk.
    func savedOutbox(_ instance: Instance) throws -> [OutboxItem] {
        guard let data = try files.read(OutboxInbox.itemsPath(instance.id)) else { return [] }
        return try JSONDecoder().decode([OutboxItem].self, from: data)
    }
}

/// A disk store that can hold the next write of a draft until the test lets it go.
final class HeldFiles: FileStore, @unchecked Sendable {
    private let disk: DiskFileStore
    private let lock = NSLock()
    private let release = DispatchSemaphore(value: 0)
    private var holdsNext = false
    private var isHolding = false
    private var observer: @Sendable (String) -> Void = { _ in }

    init(_ disk: DiskFileStore) { self.disk = disk }

    /// Called with the path before every write reaches the disk.
    var onWrite: (@Sendable (String) -> Void) {
        get { lock.withLock { observer } }
        set { lock.withLock { observer = newValue } }
    }

    func holdNextDraftWrite() { lock.withLock { holdsNext = true } }
    var isHoldingAWrite: Bool { lock.withLock { isHolding } }
    func letGo() { release.signal() }

    func read(_ path: String) throws(FileStoreError) -> Data? { try disk.read(path) }
    func write(_ data: Data, to path: String, protection: FileProtection) throws(FileStoreError) {
        onWrite(path)
        let mustHold = lock.withLock {
            let hold = holdsNext && path.hasSuffix("new-thread.json")
            if hold {
                holdsNext = false
                isHolding = true
            }
            return hold
        }
        if mustHold {
            release.wait()
            lock.withLock { isHolding = false }
        }
        try disk.write(data, to: path, protection: protection)
    }
    func remove(_ path: String) throws(FileStoreError) { try disk.remove(path) }
    func exists(_ path: String) throws(FileStoreError) -> Bool { try disk.exists(path) }
    func list(_ folder: String) throws(FileStoreError) -> [String] { try disk.list(folder) }
    func read(_ path: String, maximumBytes: Int) throws(FileStoreError) -> Data? {
        try disk.read(path, maximumBytes: maximumBytes)
    }
    func append(_ data: Data, to path: String, protection: FileProtection) throws(FileStoreError) {
        try disk.append(data, to: path, protection: protection)
    }
    func move(_ source: String, to destination: String) throws(FileStoreError) {
        try disk.move(source, to: destination)
    }
    func excludeFromBackup(_ path: String) throws(FileStoreError) { try disk.excludeFromBackup(path) }
}

/// A background session that only records what it was asked to start and cancel.
final class ScriptedUploadSession: UploadSession, @unchecked Sendable {
    let identifier = "test.upload"
    let reportsEveryByte = true
    private let lock = NSLock()
    private var startedTasks: [UploadTaskDescription] = []
    private var cancelledItems: [UUID] = []

    var started: [UploadTaskDescription] { lock.withLock { startedTasks } }
    var cancelled: [UUID] { lock.withLock { cancelledItems } }

    func start(_ request: URLRequest, bodyPath: String, description: UploadTaskDescription)
        async throws(UploadStartProblem) -> Int
    {
        lock.withLock {
            startedTasks.append(description)
            return startedTasks.count
        }
    }

    func liveTasks() async -> Set<UploadTaskDescription> { lock.withLock { Set(startedTasks) } }

    func cancel(item: UUID) async { lock.withLock { cancelledItems.append(item) } }
}

/// One ledger per installation over one scripted session, the way the app's upload sessions hand out links.
final class UploadRig: @unchecked Sendable {
    let session = ScriptedUploadSession()
    private let files: any FileStore
    private let lock = NSLock()
    private var links: [UUID: UploadLink] = [:]

    init(files: any FileStore) { self.files = files }

    func link(for instance: UUID) -> UploadLink {
        lock.withLock {
            if let existing = links[instance] { return existing }
            let link = UploadLink(
                ledger: UploadLedger(instance: instance, files: files, clock: ScaledClock()), session: session)
            links[instance] = link
            return link
        }
    }

    /// A new process: a ledger that reads the same files, with nothing it started itself.
    func relaunch(_ instance: UUID) {
        lock.withLock {
            links[instance] = UploadLink(
                ledger: UploadLedger(instance: instance, files: files, clock: ScaledClock()), session: session)
        }
    }

    /// The server's answer to the upload of an item: `status` and the body it sends.
    func answer(_ item: UUID, on instance: UUID, status: Int = 201, body: String = #"{"id":"t1"}"#) async {
        let description = UploadTaskDescription(item: item, attempt: 1)
        let ledger = link(for: instance).ledger
        await ledger.received(description, data: Data(body.utf8))
        await ledger.completed(
            description, session: session.identifier, task: 1, status: status, headers: [:], failed: false)
    }

    /// True once the ledger has saved that the task runs.
    func isUploading(_ item: UUID, on instance: UUID) async -> Bool {
        if case .uploading? = await link(for: instance).ledger.record(for: item)?.phase { true } else { false }
    }

    /// The bytes sent so far, for the progress of an item.
    func progress(_ item: UUID, on instance: UUID, attempt: Int = 1, bytes: Int64, of total: Int64) async {
        await link(for: instance).ledger.sent(
            UploadTaskDescription(item: item, attempt: attempt), bytes: bytes, of: total)
    }

    /// The system reports the task as failed in transport.
    func fail(_ item: UUID, on instance: UUID, attempt: Int = 1) async {
        await link(for: instance).ledger.completed(
            UploadTaskDescription(item: item, attempt: attempt), session: session.identifier, task: attempt,
            status: nil, headers: [:], failed: true)
    }
}
