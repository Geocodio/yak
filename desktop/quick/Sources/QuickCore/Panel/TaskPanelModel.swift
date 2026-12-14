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
                scheduleSave()
            }
        }
    }
    public private(set) var options: NewThreadOptions?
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

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let files: any FileStore
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private let settings: QuickSettings
    @ObservationIgnored private let settleTimeout: Duration
    @ObservationIgnored private var caches: [UUID: Cache] = [:]
    @ObservationIgnored private var sendKey: UUID?
    /// The installation whose draft is in the window.
    @ObservationIgnored private var loadedFor: UUID?
    /// The content of a draft that came back marked as submitted: unchanged it keeps its key, changed it gets a new one.
    @ObservationIgnored private var submittedContent: Content?
    @ObservationIgnored private var isApplying = false
    @ObservationIgnored private var isStarting = false
    @ObservationIgnored private var isOpen = false
    @ObservationIgnored private var lastRequestFailed = false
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
            await $0.writeDraft()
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
            await $0.writeDraft()
        }
    }

    /// Asks for the lists again now, for "Try again".
    public func retry() async {
        await refresh()
        await lookUpWork()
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
    /// it. If the files cannot be copied nothing changes and `notice` says the task could not be saved.
    private func switchTo(_ target: Instance, sourceRemains: Bool) async {
        let source = installation
        let targetHasDraft = await hasWaitingDraft(target)
        if isWindowEmpty || targetHasDraft {
            if sourceRemains { await writeDraft() }
            isApplying = true
            text = ""
            attachments = []
            isApplying = false
            sendKey = nil
            submittedContent = nil
            enter(target)
            await loadDraft()
            return
        }
        guard let moved = await copyFiles(to: target) else {
            saveFailed = true
            return
        }
        let mode = form.mode
        await cache(target.id).saveComposerDraft(
            ComposerDraft(
                text: text, model: nil, effort: nil, sendKey: moved.key, attachments: moved.attachments,
                newThread: nil, wasSubmitted: nil), for: .newThread)
        let oldFiles = attachments
        // From here to the end of this block nothing awaits: the text is what it is at this moment.
        isApplying = true
        attachments = moved.attachments
        isApplying = false
        sendKey = moved.key
        submittedContent = nil
        enter(target)
        loadedFor = target.id
        buildForm(saved: nil)
        form.mode = mode
        scheduleSave()
        if sourceRemains { await cache(source.id).saveComposerDraft(nil, for: .newThread) }
        for attachment in oldFiles { try? files.remove(attachment.path) }
        await writeDraft()
    }

    private func enter(_ target: Instance) {
        installation = target
        loadedFor = nil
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

    /// Copies the files of the window into the folder of `target`; nil when one cannot be copied.
    private func copyFiles(to target: Instance) async -> (key: UUID?, attachments: [OutboxAttachment])? {
        guard !attachments.isEmpty else { return (nil, []) }
        guard let session = sessions.session(target.id) else { return nil }
        let key = UUID()
        var copies: [OutboxAttachment] = []
        for attachment in attachments {
            guard let data = (try? files.read(attachment.path)) ?? nil,
                let stored = try? await session.storeAttachment(
                    data, fileName: attachment.fileName, contentType: attachment.contentType,
                    reference: attachment.reference, sendKey: key)
            else {
                for copy in copies { try? files.remove(copy.path) }
                return nil
            }
            copies.append(stored)
        }
        return (key, copies)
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

    /// Asks for the lists once. True when Yak answered (or the answer no longer matters).
    @discardableResult
    private func refresh() async -> Bool {
        let id = installation.id
        guard let session = sessions.session(id) else { return false }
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
            guard isCurrent(generation, id) else { return true }
            sessions.noteRequest(id, failed: false)
            lastRequestFailed = false
            apply(fresh)
            await session.noteNewThreadOptions(fresh, lastRepo: lastRepository)
            return true
        } catch {
            guard isCurrent(generation, id) else { return true }
            // A session that has no client yet cannot answer; that is not a Yak that does not answer.
            let failed = Self.isUnanswered(error) && sessions.health(id) != .starting
            sessions.noteRequest(id, failed: failed)
            lastRequestFailed = failed
            return !failed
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
            guard isSame() else { return }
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
        let failed = lastRequestFailed
        watchTask = Task { [weak self] in await self?.keepListsFresh(id: id, health: health, failed: failed) }
        startSlowTimer()
    }

    private func restartWatching() {
        startWatching()
    }

    /// Asks for the lists again when the Yak becomes ready, and after a failure with growing pauses (5, 10, 20, then
    /// every 30 seconds), until the window closes.
    private func keepListsFresh(id: UUID, health: InstallationHealth, failed: Bool) async {
        var health = health
        var failures = 0
        var force = false
        var pause: Duration? = failed ? Self.retryDelays[0] : nil
        failures = failed ? 1 : 0
        while !Task.isCancelled, id == installation.id {
            if let delay = pause {
                await Self.pause(delay, clock: clock, sessions: sessions, id: id, health: health)
                pause = nil
            }
            guard !Task.isCancelled, id == installation.id else { return }
            let now = sessions.health(id)
            if now != health {
                if now == .ready { force = true }
                health = now
            }
            guard health == .ready || health == .notAnswering, options == nil || lastRequestFailed || force else {
                await Self.waitForChange(sessions: sessions, id: id, from: health)
                continue
            }
            force = false
            if await refresh() {
                failures = 0
            } else {
                pause = Self.retryDelays[min(failures, Self.retryDelays.count - 1)]
                failures += 1
            }
        }
    }

    private static func pause(
        _ delay: Duration, clock: any YakClock, sessions: QuickSessions, id: UUID, health: InstallationHealth
    ) async {
        await withTaskGroup(of: Void.self) { group in
            group.addTask { try? await clock.sleep(for: delay) }
            group.addTask { await waitForChange(sessions: sessions, id: id, from: health) }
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
                await $0.writeDraft()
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

    private func loadDraft() async {
        let target = installation
        let cache = cache(target.id)
        var stored = await cache.composerDraft(.newThread)
        var isSubmitted = false
        if let draft = stored, draft.wasSubmitted == true, let key = draft.sendKey {
            let outbox = await sessions.session(target.id)?.outbox()
            if await outbox?.items().contains(where: { $0.id == key }) == true {
                // The outbox has it: it is being sent, and the draft is a leftover.
                await cache.saveComposerDraft(nil, for: .newThread)
                stored = nil
            } else {
                isSubmitted = true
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
        if isSubmitted { submittedContent = content }
        loadedFor = target.id
        if !typed.isEmpty, !saved.isEmpty { await writeDraft() }
    }

    /// Writes what the window holds to the draft of its installation, or removes the draft when there is nothing to
    /// keep. Nothing is written for an installation that was removed.
    private func writeDraft() async {
        saveTask?.cancel()
        saveTask = nil
        guard loadedFor == installation.id, !isRemoved else { return }
        let fresh = NewThreadForm(options: options, saved: nil, lastUsedRepo: lastRepository, linkRepo: nil)
        let hasContent = !isWindowEmpty || form.draft != fresh.draft
        await store(hasContent ? content : nil, key: sendKey, submitted: submittedContent != nil)
    }

    private var content: Content { Content(text: text, newThread: form.draft, attachments: attachments) }

    private func store(_ content: Content?, key: UUID?, submitted: Bool) async {
        let draft = content.map {
            ComposerDraft(
                text: $0.text, model: form.model, effort: nil, sendKey: key, attachments: $0.attachments,
                newThread: $0.newThread, wasSubmitted: submitted ? true : nil)
        }
        await cache(installation.id).saveComposerDraft(draft, for: .newThread)
    }

    // MARK: Start

    /// Writes the task to the outbox on disk and reports only then. It waits at most `settleTimeout` for a session that
    /// is still starting, with the window locked. It works on the installation, session, lists, choices, text, files
    /// and key of the moment its turn comes and nothing read later. The key is in the draft, marked as submitted,
    /// before the send, so a start repeated after a crash uses the same key and the server takes the task once; a
    /// draft that was edited since gets a new key.
    public func start() async -> StartResult {
        guard !isStarting else { return .stayedOpen }
        isStarting = true
        isLocked = true
        startWasPressed = true
        saveFailed = false
        startFailure = nil
        let result = await run { await $0.performStart() }
        isStarting = false
        isLocked = false
        return result
    }

    private func performStart() async -> StartResult {
        await ensureLoaded()
        saveTask?.cancel()
        saveTask = nil
        // Only Yak's own answer may say that a choice is gone, so lists from disk with a missing choice are asked for
        // again before the task is judged.
        if sessions.health(installation.id) != .starting, !listsAreFresh, selectionIsMissing { await refresh() }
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
        var health = sessions.health(id)
        if health == .starting {
            health = await settle(id)
            if health == .starting {
                startFailure = .stillLoading
                return .stayedOpen
            }
        }
        let blocking = PanelNotice.resolve(
            health: health, installationName: target.name, options: options, hasWaitedLong: false, form: form,
            hasText: !snapshot.text.allSatisfy(\.isWhitespace), startWasPressed: true, saveFailed: false,
            pinned: pinnedNotice, listsAreFresh: isFresh, goneWork: goneNotice)
        if blocking?.blocksStart == true { return .stayedOpen }
        guard let options, let draft = form.draft else { return .stayedOpen }
        var access: [String: RepositoryAccess] = [:]
        for extra in form.extraRepositories where access[extra.repo] == nil {
            if let answer = try? await session.repositoryAccess(extra.repo) { access[extra.repo] = answer }
        }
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
        if let submittedContent, submittedContent != snapshot {
            // The server may know the old key already, with the old text.
            key = UUID()
            guard let moved = await copyFiles(to: target, as: key, attachments: files) else {
                saveFailed = true
                return .stayedOpen
            }
            files = moved
            self.submittedContent = nil
        }
        sendKey = key
        var marked = snapshot
        marked.attachments = files
        await store(marked, key: key, submitted: true)
        do {
            let item = try await session.send(
                OutboxDraft(
                    target: .newThread(draft), text: snapshot.text.trimmingCharacters(in: .whitespacesAndNewlines),
                    model: form.model, delivery: .steer, attachments: files, sendKey: key))
            await finishStart(repo: draft.repo, session: session, options: options)
            return .started(item.id)
        } catch {
            await store(marked, key: key, submitted: submittedContent != nil)
            if error == .notSaved { saveFailed = true } else { startFailure = .notAnswering(target.name) }
            return .stayedOpen
        }
    }

    private func copyFiles(to target: Instance, as key: UUID, attachments: [OutboxAttachment]) async
        -> [OutboxAttachment]?
    {
        guard !attachments.isEmpty else { return [] }
        guard let session = sessions.session(target.id) else { return nil }
        var copies: [OutboxAttachment] = []
        for attachment in attachments {
            guard let data = (try? files.read(attachment.path)) ?? nil,
                let stored = try? await session.storeAttachment(
                    data, fileName: attachment.fileName, contentType: attachment.contentType,
                    reference: attachment.reference, sendKey: key)
            else {
                for copy in copies { try? files.remove(copy.path) }
                return nil
            }
            copies.append(stored)
        }
        return copies
    }

    private func settle(_ id: UUID) async -> InstallationHealth {
        let deadline = ContinuousClock.now + settleTimeout
        while sessions.health(id) == .starting, ContinuousClock.now < deadline {
            try? await Task.sleep(for: .milliseconds(20))
        }
        return sessions.health(id)
    }

    /// The item is on disk: the draft goes, and the next window is empty with the same repository.
    private func finishStart(repo: String, session: InstanceSession, options: NewThreadOptions) async {
        let id = installation.id
        lastRepositories[id] = repo
        await cache(id).saveComposerDraft(nil, for: .newThread)
        await session.noteNewThreadOptions(options, lastRepo: repo)
        isApplying = true
        text = ""
        attachments = []
        isApplying = false
        sendKey = nil
        submittedContent = nil
        startWasPressed = false
        pinned = nil
        lookupRefusal = nil
        buildForm(saved: nil)
        saveTask?.cancel()
        saveTask = nil
    }

    // MARK: Restore

    /// Puts a waiting or refused task of the current installation back into the window. Nothing happens when the
    /// window holds a text already, a start runs, or the item cannot leave the outbox (it may already be on the
    /// server). The draft is written before the item leaves the outbox, so a crash in between loses nothing.
    @discardableResult
    public func restore(_ item: OutboxItem) async -> Bool {
        guard !isStarting else { return false }
        return await run { await $0.performRestore(item) }
    }

    private func performRestore(_ item: OutboxItem) async -> Bool {
        await ensureLoaded()
        let id = installation.id
        guard !isStarting, isWindowEmpty, !isRemoved, case .newThread(let draft) = item.target,
            let session = sessions.session(id)
        else { return false }
        let cache = cache(id)
        let former = await cache.composerDraft(.newThread)
        let restored = ComposerDraft(
            text: item.text, model: item.model, effort: nil, sendKey: item.id, attachments: item.attachments,
            newThread: draft, wasSubmitted: true)
        await cache.saveComposerDraft(restored, for: .newThread)
        guard case .taken(let taken) = await session.takeOutboxItem(item.id) else {
            await cache.saveComposerDraft(former, for: .newThread)
            return false
        }
        // Nothing awaits until the content is in place: text typed during the awaits above stays, after the item's.
        let typed = text
        isApplying = true
        text = typed.isEmpty ? taken.text : taken.text + "\n" + typed
        attachments = taken.attachments + attachments.filter { !taken.attachments.contains($0) }
        isApplying = false
        sendKey = taken.id
        buildForm(saved: draft)
        submittedContent = content
        pinned = nil
        lookupRefusal = nil
        if case .refused(let refusal) = taken.state { pinned = Self.notice(for: refusal, repo: draft.repo) }
        await writeDraft()
        await lookUpWork()
        return true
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
