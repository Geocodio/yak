import Foundation
import Testing
import YakKit

@testable import Yak

private final class RecordingSender: ShareSending, @unchecked Sendable {
    private let lock = NSLock()
    private(set) var sent: [(draft: OutboxDraft, staging: String, instance: UUID)] = []
    private(set) var attempts: [OutboxDraft] = []
    var failure: APIFailure?

    func send(_ draft: OutboxDraft, stagingFolder: String, to instance: Instance, token: String)
        async throws(APIFailure)
    {
        lock.withLock { attempts.append(draft) }
        if let failure { throw failure }
        lock.withLock { sent.append((draft, stagingFolder, instance.id)) }
    }
}

private struct TextProvider: ShareItemProvider {
    var kind: ShareItemKind { .text }
    var suggestedName: String? { nil }
    func loadImage(maximumBytes: Int) async throws -> PreparedAttachment { throw URLError(.badURL) }
    func loadURL() async throws -> URL { throw URLError(.badURL) }
    func loadText(maximumBytes: Int) async throws -> Data { Data("The overlap shows on small screens.".utf8) }
}

private struct ImageProvider: ShareItemProvider {
    let name: String
    var kind: ShareItemKind { .image }
    var suggestedName: String? { name }
    func loadImage(maximumBytes: Int) async throws -> PreparedAttachment {
        PreparedAttachment(data: Data(name.utf8), fileName: name, contentType: "image/jpeg", isImage: true)
    }
    func loadURL() async throws -> URL { throw URLError(.badURL) }
    func loadText(maximumBytes: Int) async throws -> Data { Data() }
}

private final class LockableTokenStore: TokenStore, @unchecked Sendable {
    private let base = InMemoryTokenStore()
    private let lock = NSLock()
    private var isLocked = false
    func lock(_ value: Bool) { lock.withLock { isLocked = value } }
    func token(for instance: UUID) throws -> String? {
        if lock.withLock({ isLocked }) { throw CocoaError(.fileReadNoPermission) }
        return try base.token(for: instance)
    }
    func setToken(_ token: String, for instance: UUID) throws { try base.setToken(token, for: instance) }
    func removeToken(for instance: UUID) throws { try base.removeToken(for: instance) }
}

@MainActor
private struct Rig {
    let model: ShareExtensionModel
    let sender = RecordingSender()
    let transport = RecordingTransport()
    let files: DiskFileStore
    let instances: InstanceStore
    let tokens = InMemoryTokenStore()

    init(
        withInstance: Bool = true, withToken: Bool = true, withContext: Bool = true, realSender: Bool = false,
        options: NewThreadOptions? = nil
    ) async throws {
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        files = DiskFileStore(root: folder)
        instances = InstanceStore(
            defaults: UserDefaults(suiteName: UUID().uuidString)!, tokens: tokens, now: { Date() })
        let sender = sender
        if withInstance {
            let instance = try await instances.add(
                url: URL(string: "https://yak.example.com")!, name: "Example Yak", userName: "Test person",
                token: "test-token")
            if !withToken { try tokens.removeToken(for: instance.id) }
            if withContext {
                let json = """
                    {"instanceName":"Example Yak","limits":{"maxFiles":8,"maxFileBytes":10485760},
                     "options":{"repos":[{"slug":"example/api","name":"api","setupStatus":"ready","setupStep":null}],
                      "picker":{"accounts":[],"defaultsByRepo":{},"models":[]},"defaultRepo":"example/api","models":[]},
                     "lastRepo":"example/api","updatedAt":800000000}
                    """
                let context = try JSONDecoder().decode(ShareContext.self, from: Data(json.utf8))
                try ShareContextStore.write(context, instance: instance.id, files: files)
            }
        }
        let tokens = tokens
        let used: any ShareSending =
            realSender
            ? ShareSender(files: files) { [transport] instance, token in
                APIClient(
                    baseURL: instance.url, token: token, transport: transport, appVersion: "1",
                    systemDescription: "test")
            } : sender
        model = ShareExtensionModel(
            instances: instances, tokens: tokens, files: files, sender: used, clock: SystemClock(),
            fetchOptions: { _, _ in
                guard let options else { throw APIFailure.network(.notConnectedToInternet) }
                return options
            })
    }
}

@MainActor
struct ShareExtensionModelTests {
    @Test func noInstanceAndSignedOut() async throws {
        let none = try await Rig(withInstance: false)
        await none.model.start([])
        #expect(none.model.phase == .noInstance)
        let out = try await Rig(withToken: false)
        await out.model.start([])
        #expect(out.model.phase == .signedOut("Example Yak"))
        #expect(!out.model.canSend)
    }

    @Test func anUnreadableKeychainIsNotSignedOutAndRetryRecovers() async throws {
        let tokens = LockableTokenStore()
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let instances = InstanceStore(
            defaults: UserDefaults(suiteName: UUID().uuidString)!, tokens: tokens, now: { Date() })
        _ = try await instances.add(
            url: URL(string: "https://yak.example.com")!, name: "Example Yak", userName: "Test person", token: "t")
        tokens.lock(true)
        let model = ShareExtensionModel(
            instances: instances, tokens: tokens, files: DiskFileStore(root: folder), sender: RecordingSender(),
            clock: SystemClock(), fetchOptions: { _, _ in throw APIFailure.network(.notConnectedToInternet) })
        await model.start([])
        #expect(model.phase == .unreadable)
        tokens.lock(false)
        await model.retry()
        #expect(model.phase == .ready)
    }

    @Test func severalReadyInstancesAreOfferedAndTheChoiceIsUsed() async throws {
        let rig = try await Rig()
        let second = try await rig.instances.add(
            url: URL(string: "https://other.example.com")!, name: "Other Yak", userName: "Test person", token: "t2")
        await rig.model.start([])
        #expect(rig.model.readyInstances.count == 2)
        let current = try #require(rig.model.instance)
        let other = try #require(rig.model.readyInstances.first { $0.id != current.id })
        await rig.model.choose(other)
        #expect(rig.model.instance?.id == other.id)
        _ = second
        #expect(rig.model.phase == .ready)
    }

    @Test func theContextShowsAtOnceAndOfflineIsNoted() async throws {
        let rig = try await Rig()
        await rig.model.start([TextProvider()])
        #expect(rig.model.phase == .ready)
        #expect(rig.model.context?.instanceName == "Example Yak")
        #expect(rig.model.form?.repo == "example/api")
        #expect(rig.model.isOffline)
        #expect(rig.model.canSend)
    }

    @Test func sendHandsOverOneDraftWithItsKey() async throws {
        let rig = try await Rig()
        await rig.model.start([TextProvider()])
        rig.model.typed = "Look at this"
        let closes = await rig.model.send()
        #expect(closes)
        #expect(rig.sender.sent.count == 1)
        #expect(rig.sender.sent.first?.draft.text.hasPrefix("Look at this") == true)
    }

    @Test func aFailedSendIsReadyAgainWithTheSameKey() async throws {
        let rig = try await Rig()
        rig.sender.failure = .network(.timedOut)
        await rig.model.start([TextProvider()])
        rig.model.typed = "Keep me"
        #expect(await rig.model.send() == false)
        #expect(rig.model.phase == .ready)
        #expect(rig.model.failure == .network(.timedOut))
        #expect(rig.model.canSend)
        #expect(rig.model.typed == "Keep me")
        #expect(await rig.model.send() == false)
        #expect(rig.model.failureCount == 2)
        rig.sender.failure = nil
        #expect(await rig.model.send())
        #expect(rig.model.failure == nil)
        let keys = Set(rig.sender.attempts.compactMap(\.sendKey))
        #expect(rig.sender.attempts.count == 3)
        #expect(keys.count == 1)
    }

    @Test func aRefusedSendKeepsThePicturesForAnotherTry() async throws {
        let rig = try await Rig(realSender: true)
        await rig.model.start([ImageProvider(name: "a.jpg")])
        let folder = try #require(try rig.files.list(InstanceFolders.shareStaging).first)
        let staging = "\(InstanceFolders.shareStaging)/\(folder)"
        rig.model.typed = "Look at this"
        #expect(await rig.model.send() == false)
        #expect(rig.model.phase == .ready)
        #expect(rig.model.failure != nil)
        #expect(try rig.files.list(staging) == ["1-a.jpg"])
    }

    @Test func onlyThePicturesThatAreSentShow() async throws {
        let rig = try await Rig()
        await rig.model.start((1...10).map { ImageProvider(name: "\($0).jpg") })
        #expect(rig.model.pictures.count == 8)
        #expect(rig.model.pictures.first?.lastPathComponent == "1-1.jpg")
    }

    @Test func aSentShareLeavesNoPicturesBehind() async throws {
        let rig = try await Rig()
        await rig.model.start([ImageProvider(name: "a.jpg")])
        #expect(rig.model.pictures.map(\.lastPathComponent) == ["1-a.jpg"])
        #expect(try Data(contentsOf: #require(rig.model.pictures.first)) == Data("a.jpg".utf8))
        rig.model.typed = "Look at this"
        #expect(await rig.model.send())
        #expect(rig.model.phase == .sent)
        #expect(rig.model.canSend == false)
        #expect(try rig.files.list(InstanceFolders.shareStaging).isEmpty)
    }

    @Test func theTooManyFilesNoticeResolvesWithItsArguments() {
        let text = String(localized: ShareText.resource("share.notice.tooMany \(8) \(8)"))
        #expect(text == "Yak takes up to 8 files. The first 8 are attached.")
    }

    @Test func noContextAndOfflineCannotStartAThread() async throws {
        let rig = try await Rig(withContext: false)
        await rig.model.start([TextProvider()])
        #expect(rig.model.problem == .noContext)
        #expect(!rig.model.canSend)
    }

    @Test func cancelRemovesTheStaging() async throws {
        let rig = try await Rig()
        await rig.model.start([ImageProvider(name: "a.jpg")])
        let folder = try #require(try rig.files.list(InstanceFolders.shareStaging).first)
        #expect(try rig.files.list("\(InstanceFolders.shareStaging)/\(folder)") == ["1-a.jpg"])
        rig.model.cancel()
        #expect(try rig.files.list(InstanceFolders.shareStaging).isEmpty)
    }

    @Test func aFirstShareWithoutAContextUsesTheFetchedRepositories() async throws {
        let rig = try await Rig(withContext: false, options: Self.options())
        await rig.model.start([TextProvider()])
        #expect(rig.model.problem == nil)
        #expect(rig.model.form?.repo == "example/api")
        #expect(rig.model.canSend)
        #expect(!rig.model.isOffline)
    }

    private static func options() throws -> NewThreadOptions {
        let json = """
            {"repos":[{"slug":"example/api","name":"api","setupStatus":"ready","setupStep":null}],
             "picker":{"accounts":[],"defaultsByRepo":{},"models":[]},"defaultRepo":"example/api","models":[]}
            """
        return try JSONDecoder().decode(NewThreadOptions.self, from: Data(json.utf8))
    }
}
