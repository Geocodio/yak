import Foundation
import Observation
import YakKit

public enum StartLabel: Equatable, Sendable { case start, startLater }

/// What putting a task back into the window came to.
public enum RestoreOutcome: Equatable, Sendable {
    case restored
    /// The server may hold the task already, so it stays where it is.
    case mayHaveStarted
    /// The task is gone from the outbox, is being sent, or the window is busy.
    case unavailable
    /// The disk refused a write; nothing changed.
    case notSaved
}

extension ComposerDraftKey {
    /// The text that a restored task pushed out of the window, kept on disk until the window is empty again.
    static let setAside = ComposerDraftKey.thread("quick-set-aside")
}

/// What `TaskMessages` asks of the window when the person acts on a message.
@MainActor
public protocol TaskRestoring: AnyObject {
    /// Puts the task of `installation` back into the window, after moving the window to that installation.
    func bringBack(_ item: OutboxItem, in installation: UUID, cancelling: Bool) async -> RestoreOutcome
}

extension TaskPanelModel: TaskRestoring {
    public func bringBack(_ item: OutboxItem, in installation: UUID, cancelling: Bool) async -> RestoreOutcome {
        if installation != self.installation.id {
            guard let target = installations.first(where: { $0.id == installation }) else { return .unavailable }
            await choose(installation: target)
            guard self.installation.id == installation else { return .unavailable }
        }
        return await bringBack(item, cancelling: cancelling)
    }
}

public enum StartResult: Equatable, Sendable {
    /// The task is on disk, with this `send_key`; the window may close.
    case started(UUID)
    /// Nothing was started; the text is still in the window and `notice` says why.
    case stayedOpen
}

/// The state behind the hotkey window: the text, the choices, the draft on disk, the last known lists and Start.
/// It works before the sessions have started (the draft and the lists come from disk) and it never blocks typing.
///
/// Everything that reads or writes the window's content on disk or moves it (load, save, choose, start, restore,
/// close, flush) runs one after the other, each waiting for the one before, and reads the window again when its turn
/// comes. Typing is a plain assignment and never waits. Network requests for the lists are not part of that line.
@MainActor @Observable
public final class TaskPanelModel {
    /// How long the lists may take before the window says so.
    public static let slowAfter: Duration = .seconds(8)
    /// How long the typing must stop before the draft is saved.
    public static let saveDelay: Duration = .milliseconds(500)
    /// The pauses before a failed request for the lists is repeated; the last one repeats.
    static let retryDelays: [Duration] = [.seconds(5), .seconds(10), .seconds(20), .seconds(30)]
    /// Lists younger than this are not asked for again when the window opens.
    static let freshFor: TimeInterval = 30

    public private(set) var installation: Instance
    public var text: String {
        didSet {
            if isLocked && !isApplying {
                revert { text = oldValue }
                return
            }
            guard text != oldValue else { return }
            saveFailed = false
            startFailure = nil
            forgetRefusalByYak()
            scheduleSave()
        }
    }
    public var form: NewThreadForm {
        didSet {
            if isLocked && !isApplying {
                revert { form = oldValue }
                return
            }
            guard !isApplying, form != oldValue else { return }
            forgetRefusalByYak()
            if form.repo != oldValue.repo || form.work != oldValue.work || form.accountID != oldValue.accountID
                || form.extraRepositories != oldValue.extraRepositories
            {
                pinned = nil
                lookupRefusal = nil
            }
            scheduleSave()
        }
    }
    public var attachments: [OutboxAttachment] = [] {
        didSet {
            if isLocked && !isApplying {
                revert { attachments = oldValue }
            } else if attachments != oldValue {
                forgetRefusalByYak()
                scheduleSave()
            }
        }
    }
    public private(set) var options: NewThreadOptions?
    /// Every installation the window may start on, for the menu that switches between them.
    public var installations: [Instance] { sessions.installations }
    /// True from Start until the answer: the fields wait.
    public private(set) var isLocked = false

    private var waitedLong = false
    private var isRequesting = false
    private var startWasPressed = false
    private var saveFailed = false
    private var startFailure: PanelNotice?
    /// A choice that Yak refused. It stays until the person changes a choice.
    private var pinned: PanelNotice?
    private var lookupRefusal: PanelNotice?
    /// The picked pull request or branch that Yak no longer lists as open.
    private var goneWork: ContinuedWork?
    /// True when the lists in `options` are Yak's answer of this run, not the ones from disk.
    private var listsAreFresh = false
    /// True while the draft of the installation of the window holds a text that a restored task pushed aside.
    @ObservationIgnored private var hasSetAside = false

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let files: any FileStore
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let settings: QuickSettings
    @ObservationIgnored private let settleTimeout: Duration
    @ObservationIgnored private var caches: [UUID: Cache] = [:]
    @ObservationIgnored private var sendKey: UUID?
    /// The installation whose draft is in the window.
    @ObservationIgnored private var loadedFor: UUID?
    /// The digest of the content that was handed to the outbox under `sendKey`: the key belongs to that content, so
    /// anything else gets a new key.
    @ObservationIgnored private var submittedDigest: String?
    @ObservationIgnored private var isApplying = false
    @ObservationIgnored private var isStarting = false
    @ObservationIgnored private var isOpen = false
    /// Why the last request for the lists gave none; nil once Yak answered with lists.
    @ObservationIgnored private var lastFailure: APIFailure?
    @ObservationIgnored private var inFlight: (id: UUID, token: Int, task: Task<ListsOutcome, Never>)?
    @ObservationIgnored private var nextToken = 0
    @ObservationIgnored private var listsLoadedAt: Date?
    @ObservationIgnored private var lastRepositories: [UUID: String] = [:]
    @ObservationIgnored private var refreshGeneration = 0
    @ObservationIgnored private var lastOperation: Task<Void, Never>?
    @ObservationIgnored private var saveTask: Task<Void, Never>?
    @ObservationIgnored private var slowTask: Task<Void, Never>?
    @ObservationIgnored private var watchTask: Task<Void, Never>?

    public init(
        sessions: QuickSessions, files: any FileStore, clock: any YakClock = SystemClock(),
        settings: QuickSettings = QuickSettings(), installation: Instance, settleTimeout: Duration = .seconds(5)
    ) {
        self.sessions = sessions
        self.files = files
        self.clock = clock
        self.settings = settings
        self.installation = installation
        self.settleTimeout = settleTimeout
        text = ""
        form = NewThreadForm(options: nil, saved: nil, lastUsedRepo: nil, linkRepo: nil)
        loadSavedLists()
        buildForm(saved: nil)
        Task { [weak self] in await self?.run { await $0.ensureLoaded() } }
    }

    /// A refusal that Yak gave to a task goes when the person changes the text, a choice or a file.
    private func forgetRefusalByYak() {
        if case .refusedByYak? = pinned { pinned = nil }
    }

    /// A change that the window refuses while it is locked is undone without the observers running again.
    private func revert(_ undo: () -> Void) {
        isApplying = true
        undo()
        isApplying = false
    }

    // MARK: What the window shows

    private var health: InstallationHealth { sessions.health(installation.id) }
    private var isTextBlank: Bool { text.allSatisfy(\.isWhitespace) }
    private var isWindowEmpty: Bool { isTextBlank && attachments.isEmpty }

    /// The installation was removed or replaced by a sign-in of another person.
    private var isRemoved: Bool {
        sessions.isLoaded && !sessions.installations.contains { $0.id == installation.id }
    }

    public var notice: PanelNotice? {
        if isRemoved { return .signedOut(installation.name) }
        let isWaiting = waitedLong && (isRequesting || health == .starting)
        return PanelNotice.resolve(
            health: health, installationName: installation.name, options: options, hasWaitedLong: isWaiting,
            form: form, hasText: !isTextBlank, startWasPressed: startWasPressed, saveFailed: saveFailed,
            pinned: pinned ?? lookupRefusal, listsAreFresh: listsAreFresh, goneWork: goneWorkNotice) ?? startFailure
    }

    private var goneWorkNotice: PanelNotice? {
        guard let goneWork, form.work == goneWork else { return nil }
        return .branchGone(goneWork.title ?? goneWork.branch)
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
        guard options != nil, !isLocked, !isRemoved else { return false }
        switch health {
        case .signedOut, .appTooOld, .serverTooOld: return false
        default: return true
        }
    }

    // MARK: The line of operations

    private func run<T: Sendable>(_ work: @escaping @MainActor (TaskPanelModel) async -> T) async -> T {
        let previous = lastOperation
        let task = Task { @MainActor [self] () -> T in
            await previous?.value
            return await work(self)
        }
        lastOperation = Task { _ = await task.value }
        return await task.value
    }

    /// Writes the content now, for the moment the app quits.
    public func flush() async {
        settings.lastShownInstallation = installation.id
        await run {
            await $0.ensureLoaded()
            if !(await $0.writeDraft()) { $0.saveFailed = true }
        }
    }

    // MARK: Opening and closing

    /// The window is shown. An empty window opens on the default installation (or on the last shown one while a text
    /// or file waits there) with its draft from disk; then the lists are asked for again when they are old.
    public func opened() async {
        isOpen = true
        startWasPressed = false
        startFailure = nil
        await run { model in
            if model.isWindowEmpty {
                await model.show(await model.installationToOpen())
            } else {
                await model.ensureLoaded()
            }
            await model.dropLeftoverDraft()
        }
        startSlowTimer()
        await refreshWhenStale()
        startWatching()
    }

    /// The window is hidden. The text is on disk before this returns, also when a load or a start is still running.
    public func closed() async {
        isOpen = false
        startWasPressed = false
        slowTask?.cancel()
        slowTask = nil
        watchTask?.cancel()
        watchTask = nil
        settings.lastShownInstallation = installation.id
        await run {
            await $0.ensureLoaded()
            if !(await $0.writeDraft()) { $0.saveFailed = true }
        }
    }

    /// Asks the installation about its version again, then for the lists, for "Check again".
    public func checkAgain() async {
        await sessions.recheck(installation.id)
        await retry()
    }

    /// Asks for the lists again now, for "Try again".
    public func retry() async {
        await refresh()
        await lookUpWork()
        startWatching()
    }

    private func installationToOpen() async -> Instance {
        guard let preferred = sessions.defaultInstallation else { return installation }
        if let last = settings.lastShownInstallation, last != preferred.id,
            let shown = sessions.installations.first(where: { $0.id == last }), await hasWaitingDraft(shown)
        {
            return shown
        }
        return preferred
    }

    private func hasWaitingDraft(_ candidate: Instance) async -> Bool {
        guard let draft = await cache(candidate.id).composerDraft(.newThread) else { return false }
        return !draft.text.allSatisfy(\.isWhitespace) || !draft.attachments.isEmpty
    }

    // MARK: Installations

    /// Moves to another installation. The text and files go along when the other draft is empty; otherwise each draft
    /// stays where it is and the other one is shown. Does nothing while a start runs.
    public func choose(installation target: Instance) async {
        guard !isStarting, target.id != installation.id else { return }
        await run { model in
            guard !model.isStarting, target.id != model.installation.id else { return }
            await model.ensureLoaded()
            model.saveFailed = false
            model.startFailure = nil
            model.startWasPressed = false
            await model.switchTo(target, sourceRemains: true)
        }
        restartWatching()
        await refreshWhenStale()
    }

    private struct Content: Equatable {
        var text: String
        var newThread: NewThreadDraft?
        var attachments: [OutboxAttachment]
    }

    /// Makes `target` the installation of the window. The content moves along when the window holds something and the
    /// target holds no draft: the target's draft is written first, with its files, and only then does the source lose
    /// it. Whatever has to be written must be confirmed on disk and equal to the window after the write; when it
    /// cannot be written nothing changes and `notice` says the task could not be saved.
    private func switchTo(_ target: Instance, sourceRemains: Bool) async {
        let source = installation
        let targetHasDraft = await hasWaitingDraft(target)
        if isWindowEmpty || targetHasDraft {
            if sourceRemains {
                guard await writeDraft() else {
                    saveFailed = true
                    return
                }
                isApplying = true
                text = ""
                attachments = []
                isApplying = false
            } else if !attachments.isEmpty {
                // The files went with the folder of the removed installation; the text goes on.
                isApplying = true
                attachments = []
                isApplying = false
                startFailure = .filesNotMoved
            }
            sendKey = nil
            submittedDigest = nil
            enter(target)
            await loadDraft()
            return
        }
        if !sourceRemains, !attachments.isEmpty {
            isApplying = true
            attachments = []
            isApplying = false
            startFailure = .filesNotMoved
        }
        var copies: [String: OutboxAttachment] = [:]
        var key: UUID?
        repeat {
            // A file added while the others are copied is copied too.
            for attachment in attachments where copies[attachment.path] == nil {
                let fileKey = key ?? UUID()
                key = fileKey
                guard let copy = await copy(attachment, to: target, as: fileKey) else {
                    for stored in copies.values { try? files.remove(stored.path) }
                    saveFailed = true
                    return
                }
                copies[attachment.path] = copy
            }
            let draftKey = key
            let wasWritten = await write(target.id) { [self] in
                ComposerDraft(
                    text: text, model: nil, effort: nil, sendKey: draftKey,
                    attachments: attachments.compactMap { copies[$0.path] }, newThread: nil, submittedDigest: nil)
            }
            guard wasWritten else {
                for stored in copies.values { try? files.remove(stored.path) }
                saveFailed = true
                return
            }
        } while attachments.contains { copies[$0.path] == nil }
        // From here to the end of this block nothing awaits: the text is what it is at this moment.
        let mode = form.mode
        let oldFiles = attachments
        let ownsOldFiles = submittedDigest == nil
        isApplying = true
        attachments = attachments.compactMap { copies[$0.path] }
        isApplying = false
        sendKey = key
        submittedDigest = nil
        enter(target)
        loadedFor = target.id
        buildForm(saved: nil)
        form.mode = mode
        scheduleSave()
        // The files of a draft that was submitted may belong to the outbox; the sweep removes them when nobody does.
        if sourceRemains, await write(source.id, { nil }), ownsOldFiles {
            for attachment in oldFiles { try? files.remove(attachment.path) }
        }
        if !(await writeDraft()) { saveFailed = true }
    }

    private func enter(_ target: Instance) {
        installation = target
        loadedFor = nil
        hasSetAside = false
        refreshGeneration += 1
        isRequesting = false
        waitedLong = false
        listsAreFresh = false
        pinned = nil
        lookupRefusal = nil
        goneWork = nil
        loadSavedLists()
        buildForm(saved: nil)
    }

    /// Copies one file into the folder of `target`; nil when it cannot be read or stored.
    private func copy(_ attachment: OutboxAttachment, to target: Instance, as key: UUID) async -> OutboxAttachment? {
        guard let session = sessions.session(target.id), let data = (try? files.read(attachment.path)) ?? nil else {
            return nil
        }
        return try? await session.storeAttachment(
            data, fileName: attachment.fileName, contentType: attachment.contentType, reference: attachment.reference,
            sendKey: key)
    }

    /// Moves the window to the default installation when its own was removed or replaced; with none left the content
    /// stays in memory and nothing is written to the removed folder.
    private func reconcile() async {
        guard isRemoved, let target = sessions.defaultInstallation else { return }
        await switchTo(target, sourceRemains: false)
        restartWatching()
    }

    // MARK: Lists

    private var lastRepository: String? {
        lastRepositories[installation.id] ?? ShareContextStore.read(instance: installation.id, files: files)?.lastRepo
    }

    private func loadSavedLists() {
        let context = ShareContextStore.read(instance: installation.id, files: files)
        options = context?.options
        listsAreFresh = false
        listsLoadedAt = context?.options == nil ? nil : context?.updatedAt
    }

    /// The form of the saved choices over the current lists. A picked repository, account, pull request or branch that
    /// the lists no longer hold is not replaced by another one: it stays in the form, and the notice names it.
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
            form.selectAccount(id)
        }
        if let branch = saved.branch, form.work == nil, form.repo == saved.repo {
            form.selectWork(ContinuedWork(pullRequest: saved.pullRequest, branch: branch, title: saved.workTitle))
        }
    }

    private var selectionIsMissing: Bool {
        guard let options else { return false }
        if let repo = form.repo, !options.repos.contains(where: { $0.slug == repo }) { return true }
        if let id = form.accountID, !options.picker.accounts.contains(where: { $0.id == id }) { return true }
        return form.extraRepositories.contains { extra in !options.repos.contains { $0.slug == extra.repo } }
    }

    private func refreshWhenStale() async {
        let isStale = listsLoadedAt.map { clock.now().timeIntervalSince($0) > Self.freshFor } ?? true
        if health != .starting, options == nil || isStale || (!listsAreFresh && selectionIsMissing) {
            await refresh()
        }
        await lookUpWork()
    }

    private func isCurrent(_ generation: Int, _ id: UUID) -> Bool {
        generation == refreshGeneration && id == installation.id
    }

    private func startSlowTimer() {
        guard options == nil, slowTask == nil else { return }
        let clock = clock
        slowTask = Task { [weak self] in
            do { try await clock.sleep(for: Self.slowAfter) } catch { return }
            self?.waitedLong = true
        }
    }

    /// What a request for the lists came to.
    enum ListsOutcome: Equatable, Sendable {
        case lists
        /// Yak gave no lists: this is why.
        case none(APIFailure)
        /// The answer no longer matters: the window moved on, or the request was cancelled.
        case dropped
    }

    /// Asks for the lists once; a request that is running already is waited for, not repeated.
    @discardableResult
    private func refresh() async -> ListsOutcome {
        await requestLists().value
    }

    private func requestLists() -> Task<ListsOutcome, Never> {
        let id = installation.id
        if let inFlight, inFlight.id == id { return inFlight.task }
        nextToken += 1
        let token = nextToken
        let task = Task { @MainActor [self] () -> ListsOutcome in
            let outcome = await fetchLists()
            if inFlight?.token == token { inFlight = nil }
            return outcome
        }
        inFlight = (id, token, task)
        return task
    }

    private func fetchLists() async -> ListsOutcome {
        let id = installation.id
        guard let session = sessions.session(id) else { return .dropped }
        refreshGeneration += 1
        let generation = refreshGeneration
        isRequesting = true
        startSlowTimer()
        defer {
            if generation == refreshGeneration {
                isRequesting = false
                waitedLong = false
                slowTask?.cancel()
                slowTask = nil
            }
        }
        do {
            let fresh = try await session.newThreadOptions()
            guard isCurrent(generation, id) else { return .dropped }
            sessions.noteRequest(id, failed: false)
            lastFailure = nil
            apply(fresh)
            await session.noteNewThreadOptions(fresh, lastRepo: lastRepository)
            return .lists
        } catch {
            guard isCurrent(generation, id), error != .network(.cancelled) else { return .dropped }
            // A session that has no client yet cannot answer; that is not a Yak that does not answer. With no lists at
            // all, any other answer than a sign-in problem is a Yak that gives the window nothing to work with.
            let isDown = Self.isUnanswered(error) || (options == nil && Self.isRefusal(error))
            sessions.noteRequest(id, failed: isDown && sessions.health(id) != .starting)
            lastFailure = error
            return .none(error)
        }
    }

    /// Only a request that got no answer, or a server error, says the Yak is down; a 401 is the session's business.
    /// A request that was cancelled says nothing.
    static func isUnanswered(_ failure: APIFailure) -> Bool {
        switch failure {
        case .network(let code): code != .cancelled
        case .notYak: true
        case .server(let error): error.status >= 500
        default: false
        }
    }

    /// Yak answered with a refusal that is not about the sign-in or the version (429, 403, 404 and the like).
    private static func isRefusal(_ failure: APIFailure) -> Bool {
        if case .server = failure { return true }
        return false
    }

    /// The pause before the next request after one that gave no lists: what Yak asked for, else a growing pause (5, 10,
    /// 20, then 30 seconds).
    static func retryDelay(after failure: APIFailure, failures: Int) -> Duration {
        if case .server(let error) = failure, let seconds = error.retryAfterSeconds { return .seconds(max(seconds, 1)) }
        return retryDelays[min(failures, retryDelays.count - 1)]
    }

    private func apply(_ fresh: NewThreadOptions) {
        options = fresh
        listsAreFresh = true
        listsLoadedAt = clock.now()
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
            lookupRefusal = nil
            let isOpen =
                if let number = work.pullRequest {
                    list.pullRequests.contains { $0.number == number }
                } else {
                    list.branches.contains { $0.name == work.branch }
                        || list.pullRequests.contains { $0.branch == work.branch }
                }
            // A list that has more entries may hold it on a page that was not asked for.
            goneWork = isOpen || list.hasMore ? nil : work
        } catch {
            guard isSame(), error != .network(.cancelled) else { return }
            if case .server(let refusal) = error {
                if refusal.status == 422 {
                    lookupRefusal = .refusedRepository(repo, reason: Self.reason(of: refusal))
                    return
                }
                // Yak cannot reach GitHub: the choice is kept and nothing is said about it.
                if refusal.code == "github_unavailable" { return }
            }
            sessions.noteRequest(id, failed: Self.isUnanswered(error) && sessions.health(id) != .starting)
        }
    }

    private static func reason(of refusal: APIError) -> String? {
        guard case .object(let errors)? = refusal.details["errors"] else { return nil }
        for field in ["pull_request", "branch"] {
            if case .array(let reasons)? = errors[field], let first = reasons.first?.stringValue { return first }
        }
        return nil
    }

    // MARK: Keeping the lists fresh while the window is open

    private func startWatching() {
        watchTask?.cancel()
        guard isOpen else { return }
        let id = installation.id
        let health = sessions.health(id)
        let failure = lastFailure
        watchTask = Task { [weak self] in await self?.keepListsFresh(id: id, health: health, failure: failure) }
        startSlowTimer()
    }

    private func restartWatching() {
        startWatching()
    }

    /// Asks for the lists again when the Yak becomes ready, while it does not answer, and after a request that gave no
    /// lists once a pause is over: what Yak asked for, else 5, 10, 20, then every 30 seconds. The failure itself does
    /// not end the pause; a change to ready does (so does the return of the network). One request at a time.
    private func keepListsFresh(id: UUID, health: InstallationHealth, failure: APIFailure?) async {
        var health = health
        var failures = failure == nil ? 0 : 1
        var pause = failure.map { Self.retryDelay(after: $0, failures: 0) }
        while !Task.isCancelled, id == installation.id {
            if let delay = pause {
                await Self.pause(delay, clock: clock, sessions: sessions, id: id)
                pause = nil
            }
            guard !Task.isCancelled, id == installation.id else { return }
            let now = sessions.health(id)
            let becameReady = now == .ready && health != .ready
            health = now
            guard health == .ready || health == .notAnswering,
                options == nil || lastFailure != nil || health == .notAnswering || becameReady
            else {
                await Self.waitForChange(sessions: sessions, id: id, from: health)
                continue
            }
            switch await refresh() {
            case .lists:
                failures = 0
            case .none(let failure):
                pause = Self.retryDelay(after: failure, failures: failures)
                failures += 1
            case .dropped:
                pause = Self.retryDelays[0]
            }
        }
    }

    /// Waits for `delay`, or, when the Yak is not ready, for the change to ready.
    private static func pause(_ delay: Duration, clock: any YakClock, sessions: QuickSessions, id: UUID) async {
        let isReady = sessions.health(id) == .ready
        await withTaskGroup(of: Void.self) { group in
            group.addTask { try? await clock.sleep(for: delay) }
            if !isReady {
                group.addTask {
                    while !Task.isCancelled, await sessions.health(id) != .ready {
                        await waitForChange(sessions: sessions, id: id, from: await sessions.health(id))
                    }
                }
            }
            await group.next()
            group.cancelAll()
        }
    }

    /// Returns when the health of the installation is not `health` any more, or when the task is cancelled.
    private static func waitForChange(sessions: QuickSessions, id: UUID, from health: InstallationHealth) async {
        while !Task.isCancelled, sessions.health(id) == health {
            let shot = OneShot()
            await withTaskCancellationHandler {
                await withCheckedContinuation { (continuation: CheckedContinuation<Void, Never>) in
                    shot.install(continuation)
                    withObservationTracking {
                        _ = sessions.health(id)
                    } onChange: {
                        shot.fire()
                    }
                }
            } onCancel: {
                shot.fire()
            }
        }
    }

    /// Resumes a continuation once, whichever of the change and the cancellation comes first.
    private final class OneShot: @unchecked Sendable {
        private let lock = NSLock()
        private var continuation: CheckedContinuation<Void, Never>?
        private var hasFired = false

        func install(_ continuation: CheckedContinuation<Void, Never>) {
            let resumeAtOnce = lock.withLock {
                if !hasFired { self.continuation = continuation }
                return hasFired
            }
            if resumeAtOnce { continuation.resume() }
        }

        func fire() {
            let pending = lock.withLock {
                hasFired = true
                defer { continuation = nil }
                return continuation
            }
            pending?.resume()
        }
    }

    // MARK: Draft

    private func cache(_ id: UUID) -> Cache {
        if let cached = caches[id] { return cached }
        let created = Cache(instance: id, files: files, clock: clock)
        caches[id] = created
        return created
    }

    private func scheduleSave() {
        guard !isApplying else { return }
        saveTask?.cancel()
        let clock = clock
        saveTask = Task { [weak self] in
            do { try await clock.sleep(for: Self.saveDelay) } catch { return }
            await self?.run {
                await $0.ensureLoaded()
                if !(await $0.writeDraft()) { $0.saveFailed = true }
            }
        }
    }

    /// Reads the draft of the installation of the window, once. Text typed before it was read comes after the stored
    /// text, on a new line, and is saved at once.
    private func ensureLoaded() async {
        await reconcile()
        guard loadedFor != installation.id else { return }
        await loadDraft()
    }

    private func show(_ target: Instance) async {
        if target.id != installation.id {
            enter(target)
        } else {
            loadSavedLists()
            buildForm(saved: nil)
        }
        await loadDraft()
    }

    /// A draft loaded before its session existed could not be matched with the outbox. Once the session is there, a
    /// draft that is unchanged since it was submitted and whose task the outbox holds is a leftover: it goes, and the
    /// window empties.
    private func dropLeftoverDraft() async {
        let id = installation.id
        guard loadedFor == id, let digest = submittedDigest, digest == digestOfContent, let key = sendKey,
            await sessions.session(id)?.outbox()?.items().contains(where: { $0.id == key }) == true
        else { return }
        guard await write(id, { nil }), submittedDigest == digest, digest == digestOfContent else { return }
        emptyWindow()
        if hasSetAside { await returnSetAside() }
    }

    private func emptyWindow() {
        isApplying = true
        text = ""
        attachments = []
        isApplying = false
        sendKey = nil
        submittedDigest = nil
        pinned = nil
        lookupRefusal = nil
        buildForm(saved: nil)
    }

    private func loadDraft() async {
        let target = installation
        let cache = cache(target.id)
        var stored = await cache.composerDraft(.newThread)
        hasSetAside = await cache.composerDraft(.setAside) != nil
        var submitted: String?
        var isUnchangedOnDisk = false
        if let draft = stored, let digest = draft.submittedDigest {
            submitted = digest
            isUnchangedOnDisk =
                digest
                == SubmittedDigest.of(text: draft.text, newThread: draft.newThread, attachments: draft.attachments)
            if isUnchangedOnDisk, let key = draft.sendKey,
                await sessions.session(target.id)?.outbox()?.items().contains(where: { $0.id == key }) == true
            {
                // The outbox has it: it is being sent, and the draft is a leftover.
                _ = await write(target.id) { nil }
                stored = nil
                submitted = nil
            }
        }
        // Nothing awaits from here to the end: what was typed while the draft was read is whatever `text` holds now.
        let typed = text
        let saved = stored?.text ?? ""
        isApplying = true
        text = saved.isEmpty ? typed : (typed.isEmpty || typed == saved ? saved : saved + "\n" + typed)
        attachments = (stored?.attachments ?? []) + attachments.filter { !(stored?.attachments ?? []).contains($0) }
        isApplying = false
        sendKey = stored?.sendKey ?? sendKey
        buildForm(saved: stored?.newThread ?? (isWindowEmpty ? nil : form.draft))
        // Unchanged since it was submitted, the draft is judged by what it holds now; otherwise by what it held.
        let isUnchanged = isUnchangedOnDisk && text == saved && attachments == stored?.attachments
        submittedDigest = submitted.map { isUnchanged ? digestOfContent : $0 }
        loadedFor = target.id
        if !typed.isEmpty, stored != nil, !(await writeDraft()) { saveFailed = true }
        if hasSetAside, isWindowEmpty, installation.id == target.id { await returnSetAside() }
    }

    /// Writes the draft of `id` as `draft` gives it, and reports true only when that is on disk and `draft` gives the
    /// same after the write. When the window changed during the write, it is written again.
    private func write(_ id: UUID, _ draft: () -> ComposerDraft?) async -> Bool {
        let cache = cache(id)
        while true {
            let wanted = draft()
            guard await cache.writeComposerDraft(wanted, for: .newThread) else { return false }
            if draft() == wanted { return true }
        }
    }

    /// What the window holds as a draft, or nil when there is nothing to keep.
    private func currentDraft() -> ComposerDraft? {
        let fresh = NewThreadForm(options: options, saved: nil, lastUsedRepo: lastRepository, linkRepo: nil)
        guard !isWindowEmpty || form.draft != fresh.draft else { return nil }
        return ComposerDraft(
            text: text, model: form.model, effort: nil, sendKey: sendKey, attachments: attachments,
            newThread: form.draft, submittedDigest: submittedDigest)
    }

    /// Writes what the window holds to the draft of its installation, or removes the draft when there is nothing to
    /// keep. True when it is on disk and equal to the window. Nothing is written for an installation that was removed.
    @discardableResult
    private func writeDraft() async -> Bool {
        saveTask?.cancel()
        saveTask = nil
        let id = installation.id
        guard loadedFor == id, !isRemoved else { return true }
        let isWritten = await write(id) { [self] in currentDraft() }
        if isWritten, hasSetAside, isWindowEmpty, installation.id == id { await returnSetAside() }
        return isWritten
    }

    /// The window is empty again after a restored task was started or cleared: the text that it pushed aside comes
    /// back. It is in the draft on disk before the set-aside copy goes.
    private func returnSetAside() async {
        let id = installation.id
        let cache = cache(id)
        hasSetAside = false
        guard let aside = await cache.composerDraft(.setAside), await cache.writeComposerDraft(aside, for: .newThread)
        else { return }
        _ = await cache.writeComposerDraft(nil, for: .setAside)
        await loadDraft()
    }

    private var content: Content { Content(text: text, newThread: form.draft, attachments: attachments) }

    private var digestOfContent: String { Self.digest(content) }

    private static func digest(_ content: Content) -> String {
        SubmittedDigest.of(text: content.text, newThread: content.newThread, attachments: content.attachments)
    }

    // MARK: Start

    /// Writes the task to the outbox on disk and reports only then. Its first step writes the draft. Everything it then
    /// waits for together (a session that is still starting, lists, the access checks of extra repositories) gets at
    /// most `settleTimeout`, with the window locked; a Yak that is offline or does not answer is not asked for access,
    /// and a check without an answer does not stop the task: the server decides. It works on the installation, session,
    /// lists, choices, text, files and key of the moment its turn comes, and does nothing when the installation or the
    /// text are not the ones the person saw when pressing. The digest of the content is in the draft before the send,
    /// so a start repeated after a crash uses the same key and the server takes the task once; a content that was
    /// edited since gets a new key.
    public func start() async -> StartResult {
        guard !isStarting else { return .stayedOpen }
        isStarting = true
        isLocked = true
        startWasPressed = true
        saveFailed = false
        startFailure = nil
        let seen = (id: installation.id, text: text, wasLoaded: loadedFor == installation.id)
        let result = await run { await $0.performStart(seen: seen) }
        isStarting = false
        isLocked = false
        return result
    }

    func startAsPressed(_ seen: (id: UUID, text: String, wasLoaded: Bool)) async -> StartResult {
        await run { await $0.performStart(seen: seen) }
    }

    private func performStart(seen: (id: UUID, text: String, wasLoaded: Bool)) async -> StartResult {
        await ensureLoaded()
        guard installation.id == seen.id, !seen.wasLoaded || text == seen.text else {
            startFailure = .windowChanged
            return .stayedOpen
        }
        let deadline = ContinuousClock.now + settleTimeout
        if !(await writeDraft()) { saveFailed = true }
        // Only Yak's own answer may say that a choice is gone, so lists from disk with a missing choice are asked for
        // again before the task is judged.
        if sessions.health(installation.id) != .starting, !listsAreFresh, selectionIsMissing {
            _ = requestLists()
            await wait(until: deadline) { inFlight?.id == installation.id }
        }
        let target = installation
        let id = target.id
        let snapshot = content
        let form = form
        let options = options
        let isFresh = listsAreFresh
        let pinnedNotice = pinned ?? lookupRefusal
        let goneNotice = goneWorkNotice
        guard !isRemoved, let session = sessions.session(id) else {
            startFailure = isRemoved ? nil : .stillLoading
            return .stayedOpen
        }
        await wait(until: deadline) { sessions.health(id) == .starting }
        let health = sessions.health(id)
        if health == .starting {
            startFailure = .stillLoading
            return .stayedOpen
        }
        let blocking = PanelNotice.resolve(
            health: health, installationName: target.name, options: options, hasWaitedLong: false, form: form,
            hasText: !snapshot.text.allSatisfy(\.isWhitespace), startWasPressed: true, saveFailed: false,
            pinned: pinnedNotice, listsAreFresh: isFresh, goneWork: goneNotice)
        if blocking?.blocksStart == true { return .stayedOpen }
        guard let options, let draft = form.draft else { return .stayedOpen }
        let extras = Array(Set(form.extraRepositories.map(\.repo)))
        let access =
            health == .ready ? await accessAnswers(for: extras, session: session, until: deadline) : [:]
        let isListed = options.repos.contains { $0.slug == draft.repo }
        let problem = form.problem(text: snapshot.text, options: isListed || isFresh ? options : nil, access: access)
        if case .extraRepositoryRefused(let slug, let reason)? = problem {
            pinned = .refusedRepository(slug, reason: reason)
            return .stayedOpen
        }
        if problem != nil, isListed || isFresh {
            startFailure = .stillLoading
            return .stayedOpen
        }
        var key = sendKey ?? UUID()
        var files = snapshot.attachments
        if let submittedDigest, submittedDigest != Self.digest(snapshot) {
            // The server may know the old key already, with the old content.
            key = UUID()
            guard let moved = await copyFiles(to: target, as: key, attachments: files) else {
                if files.contains(where: isMissing) { startFailure = .filesMissing } else { saveFailed = true }
                return .stayedOpen
            }
            files = moved
            isApplying = true
            attachments = moved
            isApplying = false
        }
        sendKey = key
        var marked = snapshot
        marked.attachments = files
        submittedDigest = Self.digest(marked)
        let recorded = ComposerDraft(
            text: marked.text, model: form.model, effort: nil, sendKey: key, attachments: files,
            newThread: marked.newThread, submittedDigest: submittedDigest)
        guard await cache(id).writeComposerDraft(recorded, for: .newThread) else {
            saveFailed = true
            return .stayedOpen
        }
        do {
            let item = try await session.send(
                OutboxDraft(
                    target: .newThread(draft), text: snapshot.text.trimmingCharacters(in: .whitespacesAndNewlines),
                    model: form.model, delivery: .steer, attachments: files, sendKey: key))
            await finishStart(repo: draft.repo, session: session, options: options)
            return .started(item.id)
        } catch {
            if error == .notSaved { saveFailed = true } else { startFailure = .notAnswering(target.name) }
            return .stayedOpen
        }
    }

    private func isMissing(_ attachment: OutboxAttachment) -> Bool {
        ((try? files.read(attachment.path)) ?? nil) == nil
    }

    /// How often `wait` looks at its condition again.
    nonisolated static let pollInterval = Duration.milliseconds(20)

    /// Waits while `condition` holds, but not past `deadline`.
    private func wait(until deadline: ContinuousClock.Instant, while condition: () -> Bool) async {
        while condition(), ContinuousClock.now < deadline {
            try? await clock.sleep(for: Self.pollInterval)
        }
    }

    /// The answers to the access checks that come before `deadline`; the others are left out.
    private func accessAnswers(for repos: [String], session: InstanceSession, until deadline: ContinuousClock.Instant)
        async -> [String: RepositoryAccess]
    {
        guard !repos.isEmpty else { return [:] }
        enum Check: Sendable {
            case answered(String, RepositoryAccess?)
            case timedOut
        }
        return await withTaskGroup(of: Check.self) { group in
            for repo in repos {
                group.addTask { .answered(repo, try? await session.repositoryAccess(repo)) }
            }
            group.addTask {
                try? await Task.sleep(until: deadline, clock: .continuous)
                return .timedOut
            }
            var answers: [String: RepositoryAccess] = [:]
            var pending = repos.count
            while pending > 0, let check = await group.next() {
                guard case .answered(let repo, let answer) = check else { break }
                answers[repo] = answer
                pending -= 1
            }
            group.cancelAll()
            return answers
        }
    }

    private func copyFiles(to target: Instance, as key: UUID, attachments: [OutboxAttachment]) async
        -> [OutboxAttachment]?
    {
        var copies: [OutboxAttachment] = []
        for attachment in attachments {
            guard let stored = await copy(attachment, to: target, as: key) else {
                for copy in copies { try? files.remove(copy.path) }
                return nil
            }
            copies.append(stored)
        }
        return copies
    }

    /// The item is on disk: the draft goes, and the next window is empty with the same repository.
    private func finishStart(repo: String, session: InstanceSession, options: NewThreadOptions) async {
        let id = installation.id
        lastRepositories[id] = repo
        await cache(id).saveComposerDraft(nil, for: .newThread)
        await session.noteNewThreadOptions(options, lastRepo: repo)
        emptyWindow()
        startWasPressed = false
        saveTask?.cancel()
        saveTask = nil
        if hasSetAside { await returnSetAside() }
    }

    // MARK: Files

    /// The most files and bytes this Yak takes; nil while it has not said.
    public func attachmentLimits() async -> FileLimits? {
        guard let limits = await sessions.session(installation.id)?.me()?.attachments else { return nil }
        return FileLimits(maxFiles: limits.maxFiles, maxFileBytes: limits.maxFileBytes)
    }

    /// Stores a file with the draft, under its key, and adds it to the window in the same step. The files and the text
    /// of the draft are written together, so the file survives closing the window and a restart.
    public func attach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        stored onStored: @escaping @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult {
        await run { model in
            await model.performAttach(
                data, fileName: fileName, contentType: contentType, isImage: isImage, onStored: onStored)
        }
    }

    private func performAttach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        onStored: @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult {
        await ensureLoaded()
        guard !isRemoved else { return .notSaved }
        guard let session = sessions.session(installation.id) else {
            saveFailed = true
            return .notSaved
        }
        if let limits = await session.me()?.attachments {
            guard attachments.count < limits.maxFiles else { return .tooMany(limits.maxFiles) }
            guard data.count <= limits.maxFileBytes else { return .tooLarge(limits.maxFileBytes) }
        }
        let reference = ComposerAttachments.references(
            isImage: [isImage], next: ComposerAttachments.nextNumber(after: attachments.map(\.reference)))[0]
        let key = sendKey ?? UUID()
        let attachment: OutboxAttachment
        do {
            attachment = try await session.storeAttachment(
                data, fileName: fileName, contentType: contentType, reference: reference, sendKey: key)
        } catch {
            saveFailed = true
            return .notSaved
        }
        // Nothing awaits from here: the file is in the window the moment it is stored. A start that is already waiting
        // takes the file too, because it reads the window when its turn comes. The line keeps the installation the same
        // across the store, but an installation that was removed meanwhile has no draft to hold the file.
        guard !isRemoved else {
            try? files.remove(attachment.path)
            return .notSaved
        }
        sendKey = key
        isApplying = true
        attachments.append(attachment)
        isApplying = false
        forgetRefusalByYak()
        scheduleSave()
        onStored(attachment)
        return .stored
    }

    /// Takes a file out of the window and off the disk.
    public func removeAttachment(_ attachment: OutboxAttachment) async {
        await run { model in
            guard !model.isLocked, model.attachments.contains(attachment) else { return }
            model.attachments.removeAll { $0 == attachment }
            // The draft without the file is on disk before the file goes, so a crash in between loses nothing.
            guard await model.writeDraft() else {
                model.saveFailed = true
                return
            }
            try? model.files.remove(attachment.path)
        }
    }

    /// The bytes of a stored file, for a preview.
    public func attachmentData(_ attachment: OutboxAttachment) -> Data? {
        (try? files.read(attachment.path)) ?? nil
    }

    /// The question about open pull requests and branches of one repository, for the list behind the branch button.
    /// It asks the installation of the window at the moment of the question and tells the sessions how it went; a
    /// GitHub that does not answer is not a Yak that does not answer.
    public func workLoader(repo: String) -> (String, Int?) async throws(APIFailure) -> OpenWorkList {
        let id = installation.id
        return { [weak self] search, number throws(APIFailure) in
            guard let self, let session = self.sessions.session(id) else { throw .network(.notConnectedToInternet) }
            do throws(APIFailure) {
                let list = try await session.openWork(repo: repo, search: search, number: number)
                self.sessions.noteRequest(id, failed: false)
                return list
            } catch {
                if error != .network(.cancelled) {
                    let isGitHubDown: Bool
                    if case .server(let refusal) = error {
                        isGitHubDown = refusal.code == "github_unavailable"
                    } else {
                        isGitHubDown = false
                    }
                    let isDown = Self.isUnanswered(error) && !isGitHubDown
                    self.sessions.noteRequest(id, failed: isDown && self.sessions.health(id) != .starting)
                }
                throw error
            }
        }
    }

    // MARK: Restore

    /// Puts a waiting or refused task of the current installation back into the window. Nothing happens when a start
    /// runs or the item cannot leave the outbox (it may already be on the server).
    @discardableResult
    public func restore(_ item: OutboxItem) async -> Bool {
        await bringBack(item) == .restored
    }

    /// Puts a task of the outbox back into the window, or stops its sending first when `cancelling`. A text that is in
    /// the window is set aside on disk and comes back when the restored task has been started or cleared. The draft of
    /// the task is written before the item leaves the outbox, so a crash in between loses nothing.
    public func bringBack(_ item: OutboxItem, cancelling: Bool = false) async -> RestoreOutcome {
        guard !isStarting else { return .unavailable }
        let outcome = await run { await $0.performRestore(item, cancelling: cancelling) }
        // The lookup is a network request: it does not hold up the line.
        if outcome == .restored { await lookUpWork() }
        return outcome
    }

    private func performRestore(_ item: OutboxItem, cancelling: Bool) async -> RestoreOutcome {
        await ensureLoaded()
        let id = installation.id
        guard !isStarting, !isRemoved, case .newThread(let draft) = item.target, let session = sessions.session(id)
        else { return .unavailable }
        let cache = cache(id)
        let former = await cache.composerDraft(.newThread)
        let formerAside = await cache.composerDraft(.setAside)
        // The window as it is now goes to disk first; what is typed while the rest runs stays after the task's text.
        let aside = isWindowEmpty ? nil : currentDraft()
        if let aside {
            guard await cache.writeComposerDraft(Self.merged(formerAside, aside), for: .setAside) else {
                saveFailed = true
                return .notSaved
            }
        }
        func putBack() async {
            _ = await cache.writeComposerDraft(former, for: .newThread)
            if aside != nil { _ = await cache.writeComposerDraft(formerAside, for: .setAside) }
        }
        let itemDigest = SubmittedDigest.of(text: item.text, newThread: draft, attachments: item.attachments)
        let restored = ComposerDraft(
            text: item.text, model: item.model, effort: nil, sendKey: item.id, attachments: item.attachments,
            newThread: draft, submittedDigest: itemDigest)
        guard await cache.writeComposerDraft(restored, for: .newThread) else {
            await putBack()
            saveFailed = true
            return .notSaved
        }
        let outcome =
            cancelling ? await session.cancelSendingOutboxItem(item.id) : await session.takeOutboxItem(item.id)
        guard case .taken(let taken) = outcome else {
            await putBack()
            if outcome == .notSaved {
                saveFailed = true
                return .notSaved
            }
            if outcome == .mayHaveStarted { return .mayHaveStarted }
            if !cancelling, await mayBeOnTheServer(item.id, session) { return .mayHaveStarted }
            return .unavailable
        }
        // Nothing awaits until the content is in place: what was typed or added during the awaits above stays, after
        // the task's own text and files.
        let setAsideText = aside?.text ?? ""
        let typed = text.hasPrefix(setAsideText) ? String(text.dropFirst(setAsideText.count)) : text
        let newFiles = attachments.filter { file in
            !(aside?.attachments ?? []).contains(file) && !taken.attachments.contains(file)
        }
        isApplying = true
        text = typed.isEmpty ? taken.text : taken.text + "\n" + typed
        attachments = taken.attachments + newFiles
        isApplying = false
        sendKey = taken.id
        buildForm(saved: draft)
        submittedDigest = typed.isEmpty && newFiles.isEmpty ? digestOfContent : itemDigest
        if aside != nil { hasSetAside = true }
        pinned = nil
        lookupRefusal = nil
        if case .refused(let refusal) = taken.state { pinned = Self.notice(for: refusal, repo: draft.repo) }
        if !(await writeDraft()) { saveFailed = true }
        return .restored
    }

    /// True when the task is waiting in the outbox and the server may hold it because it was sent before.
    private func mayBeOnTheServer(_ id: UUID, _ session: InstanceSession) async -> Bool {
        guard let current = await session.outbox()?.items().first(where: { $0.id == id }) else { return false }
        // A retry on the wire may be one the Mac knows never left; the note follows when it fails or is answered.
        let isSent = current.attachments.isEmpty ? false : await session.uploadMayHaveBeenSent(id)
        return current.mayHaveStarted(bodyMayHaveBeenSent: isSent)
    }

    /// The set-aside draft with one more window pushed aside: the texts follow each other, the files add up.
    private static func merged(_ former: ComposerDraft?, _ window: ComposerDraft) -> ComposerDraft {
        guard var base = former else { return window }
        base.text = [base.text, window.text].filter { !$0.isEmpty }.joined(separator: "\n\n")
        base.attachments += window.attachments.filter { !base.attachments.contains($0) }
        base.newThread = base.newThread ?? window.newThread
        base.model = base.model ?? window.model
        base.sendKey = base.sendKey ?? window.sendKey
        base.submittedDigest = nil
        return base
    }

    /// The repository is named only when it was the cause; otherwise the server's own words are shown.
    private static func notice(for refusal: OutboxRefusal, repo: String) -> PanelNotice? {
        let text = refusal.reason ?? refusal.message
        if refusal.field == "repo" || refusal.field?.hasPrefix("repositories") == true {
            return .refusedRepository(repo, reason: refusal.reason)
        }
        return text.isEmpty ? nil : .refusedByYak(text)
    }
}
