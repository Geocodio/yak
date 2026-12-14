import Foundation
import Observation
import YakKit

public enum StartLabel: Equatable, Sendable { case start, startLater }

public enum StartResult: Equatable, Sendable {
    /// The task is on disk, with this `send_key`; the window may close.
    case started(UUID)
    /// Nothing was started; the text is still in the window and `notice` says why.
    case stayedOpen
}

/// The state behind the hotkey window: the text, the choices, the draft on disk, the last known lists and Start.
/// It works before the sessions have started (the draft and the lists come from disk) and it never blocks typing.
/// Each installation has its own draft; a new opening starts at the default installation unless a text waits.
@MainActor @Observable
public final class TaskPanelModel {
    /// How long the lists may take before the window says so.
    public static let slowAfter: Duration = .seconds(8)
    /// How long the typing must stop before the draft is saved.
    public static let saveDelay: Duration = .milliseconds(500)
    /// Lists younger than this are not asked for again when the window opens.
    static let freshFor: TimeInterval = 30

    public private(set) var installation: Instance
    public var text: String {
        didSet {
            guard text != oldValue else { return }
            saveFailed = false
            scheduleSave()
        }
    }
    public var form: NewThreadForm {
        didSet {
            guard !isApplying, form != oldValue else { return }
            if form.repo != oldValue.repo || form.work != oldValue.work || form.accountID != oldValue.accountID {
                pinned = nil
            }
            scheduleSave()
        }
    }
    public var attachments: [OutboxAttachment] = [] {
        didSet { if attachments != oldValue { scheduleSave() } }
    }
    public private(set) var options: NewThreadOptions?
    /// True from Start until the answer: the fields wait.
    public private(set) var isLocked = false

    private var hasWaitedLong = false
    private var startWasPressed = false
    private var saveFailed = false
    /// A choice that is gone or was refused. It stays until the person changes the repository, the work or the account.
    private var pinned: PanelNotice?

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let files: any FileStore
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let settleTimeout: Duration
    @ObservationIgnored private var sendKey: UUID?
    @ObservationIgnored private var hasLoadedDraft = false
    @ObservationIgnored private var isApplying = false
    @ObservationIgnored private var isStarting = false
    @ObservationIgnored private var listsLoadedAt: Date?
    @ObservationIgnored private var lastRepositories: [UUID: String] = [:]
    @ObservationIgnored private var refreshGeneration = 0
    @ObservationIgnored private var saveTask: Task<Void, Never>?
    @ObservationIgnored private var slowTask: Task<Void, Never>?

    public init(
        sessions: QuickSessions, files: any FileStore, clock: any YakClock = SystemClock(), installation: Instance,
        settleTimeout: Duration = .seconds(5)
    ) {
        self.sessions = sessions
        self.files = files
        self.clock = clock
        self.installation = installation
        self.settleTimeout = settleTimeout
        text = ""
        form = NewThreadForm(options: nil, saved: nil, lastUsedRepo: nil, linkRepo: nil)
        loadSavedLists()
        buildForm(saved: nil)
    }

    // MARK: What the window shows

    private var health: InstallationHealth { sessions.health(installation.id) }
    private var isTextBlank: Bool { text.allSatisfy(\.isWhitespace) }
    private var isWindowEmpty: Bool { isTextBlank && attachments.isEmpty }

    public var notice: PanelNotice? {
        PanelNotice.resolve(
            health: health, installationName: installation.name, options: options, hasWaitedLong: hasWaitedLong,
            form: form, hasText: !isTextBlank, startWasPressed: startWasPressed, saveFailed: saveFailed,
            pinned: pinned)
    }

    /// "Start later" when the task goes to the outbox because the Yak cannot be reached now.
    public var startLabel: StartLabel {
        switch health {
        case .offline, .notAnswering: .startLater
        default: .start
        }
    }

    /// A task needs a repository, so Start is off without lists, and for an installation that must act first.
    public var canStart: Bool {
        guard options != nil, !isLocked else { return false }
        switch health {
        case .signedOut, .appTooOld, .serverTooOld: return false
        default: return true
        }
    }

    // MARK: Opening and closing

    /// The window is shown. An empty window starts at the default installation (or the one with a waiting text) and
    /// shows what is on disk at once; then the lists are asked for again when they are old.
    public func opened() async {
        startWasPressed = false
        hasWaitedLong = false
        if isWindowEmpty { await show(await installationToOpen()) }
        startSlowTimer()
        await refreshWhenStale()
    }

    /// The window is hidden. The text is on disk before this returns.
    public func closed() async {
        slowTask?.cancel()
        startWasPressed = false
        await saveDraftNow()
    }

    /// Asks for the lists again now, for "Try again".
    public func retry() async { await refresh() }

    private func startSlowTimer() {
        slowTask?.cancel()
        guard options == nil else { return }
        let clock = clock
        slowTask = Task { [weak self] in
            do { try await clock.sleep(for: Self.slowAfter) } catch { return }
            self?.hasWaitedLong = true
        }
    }

    private func installationToOpen() async -> Instance {
        let known = sessions.installations
        guard let preferred = sessions.defaultInstallation else { return installation }
        for candidate in [preferred] + known.filter({ $0.id != preferred.id }) where await hasWaitingDraft(candidate) {
            return candidate
        }
        return preferred
    }

    private func hasWaitingDraft(_ candidate: Instance) async -> Bool {
        guard let draft = await draftCache(candidate).composerDraft(.newThread) else { return false }
        return !draft.text.allSatisfy(\.isWhitespace) || !draft.attachments.isEmpty
    }

    // MARK: Installations

    /// Moves to another installation. The text and files go along when the other draft is empty; otherwise each draft
    /// stays where it is and the other one is shown.
    public func choose(installation target: Instance) async {
        guard target.id != installation.id else { return }
        await saveDraftNow()
        let previous = installation
        var carried: Carried?
        if !isWindowEmpty, !(await hasWaitingDraft(target)) { carried = await carry(to: target) }
        if carried != nil { await draftCache(previous).saveComposerDraft(nil, for: .newThread) }
        await show(target, carrying: carried)
        if carried != nil { await saveDraftNow() }
        startSlowTimer()
        await refreshWhenStale()
    }

    private struct Carried {
        var text: String
        var attachments: [OutboxAttachment]
        var sendKey: UUID?
        var mode: NewThreadMode
    }

    /// Copies the files to the other installation first; nil when one cannot be copied, so nothing moves.
    private func carry(to target: Instance) async -> Carried? {
        var moved: [OutboxAttachment] = []
        let key = UUID()
        if !attachments.isEmpty {
            guard let from = sessions.session(installation.id), let into = sessions.session(target.id) else {
                return nil
            }
            for attachment in attachments {
                guard let data = await from.attachmentData(attachment),
                    let stored = try? await into.storeAttachment(
                        data, fileName: attachment.fileName, contentType: attachment.contentType,
                        reference: attachment.reference, sendKey: key)
                else {
                    for copy in moved { await into.discardAttachment(copy) }
                    return nil
                }
                moved.append(stored)
            }
            for attachment in attachments { await from.discardAttachment(attachment) }
        }
        return Carried(text: text, attachments: moved, sendKey: moved.isEmpty ? nil : key, mode: form.mode)
    }

    /// Shows `target` with its draft from disk, or with what was carried over from the other installation.
    private func show(_ target: Instance, carrying carried: Carried? = nil) async {
        refreshGeneration += 1
        hasLoadedDraft = false
        installation = target
        pinned = nil
        loadSavedLists()
        let draft = await draftCache(target).composerDraft(.newThread)
        isApplying = true
        defer { isApplying = false }
        if let carried {
            text = carried.text
            attachments = carried.attachments
            sendKey = carried.sendKey
        } else {
            // Text typed while the draft was read is never dropped.
            let typed = isWindowEmpty ? text : ""
            let saved = draft?.text ?? ""
            text =
                typed.isEmpty || saved.isEmpty || typed == saved
                ? (saved.isEmpty ? typed : saved) : saved + "\n\n" + typed
            attachments = draft?.attachments ?? []
            sendKey = draft?.sendKey
        }
        buildForm(saved: draft?.newThread)
        if let carried { form.mode = carried.mode }
        hasLoadedDraft = true
        if !isWindowEmpty { scheduleSave() }
    }

    // MARK: Lists

    private var lastRepository: String? {
        lastRepositories[installation.id] ?? ShareContextStore.read(instance: installation.id, files: files)?.lastRepo
    }

    private func loadSavedLists() {
        let context = ShareContextStore.read(instance: installation.id, files: files)
        options = context?.options
        listsLoadedAt = context?.options == nil ? nil : context?.updatedAt
    }

    /// The form of the saved choices over the current lists. A picked repository or account that the lists no longer
    /// hold is not replaced by another one: the repository stays and is named, the account is cleared and named.
    private func buildForm(saved: NewThreadDraft?) {
        let wasApplying = isApplying
        isApplying = true
        defer { isApplying = wasApplying }
        form = NewThreadForm(options: options, saved: saved, lastUsedRepo: lastRepository, linkRepo: nil)
        guard let options, let saved else { return }
        if !options.repos.contains(where: { $0.slug == saved.repo }) {
            form.selectRepository(saved.repo, options: options)
        }
        if let id = saved.claudeAccountId.map({ LenientID(String($0)) }),
            !options.picker.accounts.contains(where: { $0.id == id })
        {
            form.selectAccount(nil)
            pinned = .accountGone
        }
    }

    private func refreshWhenStale() async {
        let isStale = listsLoadedAt.map { clock.now().timeIntervalSince($0) > Self.freshFor } ?? true
        if options == nil || isStale { await refresh() }
        await lookUpWork()
    }

    private func isCurrent(_ generation: Int, _ id: UUID) -> Bool {
        generation == refreshGeneration && id == installation.id
    }

    /// The session of the installation, once it exists; nil when it does not within `settleTimeout`.
    private func waitForSession(_ id: UUID) async -> InstanceSession? {
        let deadline = ContinuousClock.now + settleTimeout
        while sessions.session(id) == nil, ContinuousClock.now < deadline {
            try? await Task.sleep(for: .milliseconds(20))
        }
        return sessions.session(id)
    }

    private func refresh() async {
        let id = installation.id
        refreshGeneration += 1
        let generation = refreshGeneration
        guard let session = await waitForSession(id), isCurrent(generation, id) else { return }
        do {
            let fresh = try await session.newThreadOptions()
            guard isCurrent(generation, id) else { return }
            sessions.noteRequest(id, failed: false)
            apply(fresh)
            await session.noteNewThreadOptions(fresh, lastRepo: lastRepository)
        } catch {
            guard isCurrent(generation, id) else { return }
            sessions.noteRequest(id, failed: Self.isUnanswered(error))
        }
    }

    /// Only a request that got no answer, or a server error, says the Yak is down; a 401 is the session's business.
    private static func isUnanswered(_ failure: APIFailure) -> Bool {
        switch failure {
        case .network, .notYak: true
        case .server(let error): error.status >= 500
        default: false
        }
    }

    /// Takes the new lists in and keeps what the person picked. A picked repository or account that is gone is not
    /// replaced by another one: it is named, and Start waits for the person.
    private func apply(_ fresh: NewThreadOptions) {
        options = fresh
        listsLoadedAt = clock.now()
        hasWaitedLong = false
        slowTask?.cancel()
        buildForm(saved: form.draft)
    }

    /// Asks Yak whether the picked pull request or branch is still open.
    private func lookUpWork() async {
        guard let work = form.work, let repo = form.repo, options?.repos.contains(where: { $0.slug == repo }) == true,
            let session = sessions.session(installation.id)
        else { return }
        let id = installation.id
        let isSame = { [self] in installation.id == id && form.repo == repo && form.work == work }
        do {
            let list = try await session.openWork(
                repo: repo, search: work.pullRequest == nil ? work.branch : "", number: work.pullRequest)
            guard isSame() else { return }
            sessions.noteRequest(id, failed: false)
            let isOpen =
                if let number = work.pullRequest {
                    list.pullRequests.contains { $0.number == number }
                } else {
                    list.branches.contains { $0.name == work.branch }
                        || list.pullRequests.contains { $0.branch == work.branch }
                }
            if !isOpen {
                isApplying = true
                form.selectWork(nil)
                isApplying = false
                pinned = .branchGone(work.title ?? work.branch)
            }
        } catch {
            guard isSame() else { return }
            if case .server(let refusal) = error {
                if refusal.status == 422 {
                    pinned = .refusedRepository(repo, reason: Self.reason(of: refusal))
                    return
                }
                // Yak cannot reach GitHub: the choice is kept and nothing is said about it.
                if refusal.code == "github_unavailable" { return }
            }
            sessions.noteRequest(id, failed: Self.isUnanswered(error))
        }
    }

    private static func reason(of refusal: APIError) -> String? {
        guard case .object(let errors)? = refusal.details["errors"] else { return nil }
        for field in ["pull_request", "branch"] {
            if case .array(let reasons)? = errors[field], let first = reasons.first?.stringValue { return first }
        }
        return nil
    }

    // MARK: Draft

    private func draftCache(_ target: Instance) -> Cache {
        Cache(instance: target.id, files: files, clock: clock)
    }

    private func scheduleSave() {
        guard hasLoadedDraft, !isApplying else { return }
        saveTask?.cancel()
        let clock = clock
        saveTask = Task { [weak self] in
            do { try await clock.sleep(for: Self.saveDelay) } catch { return }
            await self?.saveDraftNow()
        }
    }

    private func saveDraftNow() async {
        saveTask?.cancel()
        saveTask = nil
        guard hasLoadedDraft else { return }
        let fresh = NewThreadForm(options: options, saved: nil, lastUsedRepo: lastRepository, linkRepo: nil)
        let hasContent = !isWindowEmpty || form.draft != fresh.draft
        let draft =
            hasContent
            ? ComposerDraft(
                text: text, model: form.model, sendKey: sendKey, attachments: attachments, newThread: form.draft)
            : nil
        await draftCache(installation).saveComposerDraft(draft, for: .newThread)
    }

    // MARK: Start

    /// Writes the task to the outbox on disk and reports only then. It waits at most `settleTimeout` for a session that
    /// is still starting, with the window locked. The `send_key` is in the draft before the send, so a start repeated
    /// after a crash uses the same key and the server takes the task once.
    public func start() async -> StartResult {
        guard !isStarting else { return .stayedOpen }
        isStarting = true
        isLocked = true
        defer {
            isStarting = false
            isLocked = false
        }
        startWasPressed = true
        saveFailed = false
        saveTask?.cancel()
        let id = installation.id
        if health == .starting, await settle(id) == .starting {
            hasWaitedLong = true
            return .stayedOpen
        }
        if notice?.blocksStart == true { return .stayedOpen }
        guard let options, let target = form.draft, let session = sessions.session(id),
            form.problem(text: text, options: options, access: [:]) == nil
        else { return .stayedOpen }
        let key = sendKey ?? UUID()
        sendKey = key
        await saveDraftNow()
        do {
            let item = try await session.send(
                OutboxDraft(
                    target: .newThread(target), text: text.trimmingCharacters(in: .whitespacesAndNewlines),
                    model: form.model, delivery: .steer, attachments: attachments, sendKey: key))
            await finishStart(item, repo: target.repo, session: session, options: options)
            return .started(item.id)
        } catch {
            if error == .notSaved { saveFailed = true }
            return .stayedOpen
        }
    }

    private func settle(_ id: UUID) async -> InstallationHealth {
        let deadline = ContinuousClock.now + settleTimeout
        while sessions.health(id) == .starting, ContinuousClock.now < deadline {
            try? await Task.sleep(for: .milliseconds(20))
        }
        return sessions.health(id)
    }

    /// The item is on disk: the draft goes, and the next window is empty with the same repository.
    private func finishStart(_ item: OutboxItem, repo: String, session: InstanceSession, options: NewThreadOptions)
        async
    {
        lastRepositories[installation.id] = repo
        await draftCache(installation).saveComposerDraft(nil, for: .newThread)
        await session.noteNewThreadOptions(options, lastRepo: repo)
        isApplying = true
        text = ""
        attachments = []
        sendKey = nil
        startWasPressed = false
        pinned = nil
        buildForm(saved: nil)
        isApplying = false
        saveTask?.cancel()
        saveTask = nil
    }

    // MARK: Restore

    /// Puts a waiting or refused task of the current installation back into the window. Nothing happens when the
    /// window holds a text already, or when the item cannot leave the outbox (it may already be on the server).
    @discardableResult
    public func restore(_ item: OutboxItem) async -> Bool {
        guard isWindowEmpty, !isStarting, case .newThread(let draft) = item.target,
            let session = sessions.session(installation.id),
            case .taken(let taken) = await session.takeOutboxItem(item.id)
        else { return false }
        isApplying = true
        text = taken.text
        attachments = taken.attachments
        sendKey = taken.id
        buildForm(saved: draft)
        isApplying = false
        hasLoadedDraft = true
        pinned = nil
        if case .refused(let refusal) = taken.state, refusal.code == "validation_failed" {
            pinned = .refusedRepository(draft.repo, reason: nil)
        }
        await saveDraftNow()
        return true
    }
}
