import Foundation
import Observation
import YakKit

/// What the button of a message does.
public struct TaskMessageAction: Equatable, Sendable {
    public enum Kind: Equatable, Sendable {
        /// Opens the thread of a started task; `path` is relative to the installation's address.
        case openThread(path: String)
        /// Stops the files on their way and puts the task back into the window.
        case cancel
        /// Puts a task that waits back into the window.
        case edit
        /// Opens Yak, for the tasks that started after a break.
        case show
        /// Puts a refused task back into the window.
        case fixAndRetry
        /// Sends a task whose files did not go out once more.
        case tryAgain
        /// Opens the sign-in of the installation.
        case signIn
    }

    public let kind: Kind
    public let title: String
    public let installation: UUID
    /// The outbox item the action is about.
    public let item: UUID?

    public init(kind: Kind, title: String, installation: UUID, item: UUID?) {
        self.kind = kind
        self.title = title
        self.installation = installation
        self.item = item
    }
}

/// One message after Start. The words are those of the board "Messages after Start".
public struct TaskMessage: Equatable, Identifiable, Sendable {
    public enum Kind: Equatable, Sendable {
        case starting, started, waitingForSetup
        case sendingFiles(count: Int, progress: Double)
        case savedOffline, savedSignedOut, savedNeedsUpdate, refused
        case uploadFailed(count: Int)
        case backOnline(count: Int)
    }

    public let id: String
    public let kind: Kind
    public let title: String
    public let detail: String
    public let action: TaskMessageAction?
    /// The button before `action`.
    public let secondaryAction: TaskMessageAction?

    /// What VoiceOver tells apart: the task, the sort of message and its title. The detail and the progress change
    /// without a new announcement.
    public var announcementKey: String {
        let name: String =
            switch kind {
            case .starting: "starting"
            case .started: "started"
            case .waitingForSetup: "waitingForSetup"
            case .sendingFiles: "sendingFiles"
            case .savedOffline: "savedOffline"
            case .savedSignedOut: "savedSignedOut"
            case .savedNeedsUpdate: "savedNeedsUpdate"
            case .refused: "refused"
            case .uploadFailed: "uploadFailed"
            case .backOnline: "backOnline"
            }
        return "\(id)|\(name)|\(title)"
    }

    public init(
        id: String, kind: Kind, title: String, detail: String, action: TaskMessageAction?,
        secondaryAction: TaskMessageAction? = nil
    ) {
        self.id = id
        self.kind = kind
        self.title = title
        self.detail = detail
        self.action = action
        self.secondaryAction = secondaryAction
    }
}

/// What the person sees after Start: the tasks that are being sent, wait or were refused, and the ones that started.
/// It follows the outbox of every installation and builds at most three messages from it, newest on top, refused ones
/// and failed ones first. A message that Yak answers within a second is never shown; "Starting" appears only when it takes longer.
@MainActor @Observable
public final class TaskMessages {
    /// How long a send may take before "Starting" is shown.
    public static let startingShownAfter: Duration = .seconds(1)
    /// How long "Started" stays, unless the pointer is on it.
    public static let startedStaysFor: Duration = .seconds(4)
    public static let limit = 3

    /// Puts tasks back into the window; the window of the hotkey.
    @ObservationIgnored public weak var restorer: (any TaskRestoring)?

    private struct Tracked {
        var installation: UUID
        var item: OutboxItem
        var sequence: Int
        /// The send took longer than `startingShownAfter`.
        var isOverdue = false
        /// The person pressed "Try again": the card says at once that the files are on their way.
        var isTriedAgain = false
        /// The task was saved because it could not be sent; it is then told apart as "back online" when it starts.
        var wasWaiting = false
        /// The task waited because the connection was down, not because Yak answered with an error.
        var wasOffline = false
        var mayHaveStarted = false
        /// What the upload ledger last said about the body of this task's files.
        var bodyMayHaveBeenSent = false
        var overdueTimer: Task<Void, Never>?
    }

    private struct Finished {
        var message: TaskMessage
        var sequence: Int
        var isHovered = false
        var isDue = false
        var timer: Task<Void, Never>?
        var backOnline: [(sequence: Int, repository: String)]?
    }

    private var tracked: [UUID: Tracked] = [:]
    private var finished: [Finished] = []
    private var summaries: [UUID: UploadSummary] = [:]

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let files: any FileStore
    @ObservationIgnored private let clock: any YakClock
    @ObservationIgnored private var counter = 0
    @ObservationIgnored private var watcher: Task<Void, Never>?
    @ObservationIgnored private var subscriptions: [UUID: (session: InstanceSession, tasks: [Task<Void, Never>])] = [:]

    public init(sessions: QuickSessions, files: any FileStore, clock: any YakClock = SystemClock()) {
        self.sessions = sessions
        self.files = files
        self.clock = clock
    }

    // MARK: Following the outboxes

    /// Follows the outbox of every installation, and of each one that gets a new session later.
    public func start() {
        guard watcher == nil else { return }
        let changes = sessions.sessionChanges()
        watcher = Task { [weak self] in
            guard let self else { return }
            for installation in self.sessions.installations { await self.subscribe(installation.id) }
            for await id in changes { await self.subscribe(id) }
        }
    }

    public func stop() {
        watcher?.cancel()
        watcher = nil
        for subscription in subscriptions.values { for task in subscription.tasks { task.cancel() } }
        subscriptions = [:]
        for entry in tracked.values { entry.overdueTimer?.cancel() }
        for entry in finished { entry.timer?.cancel() }
    }

    private func subscribe(_ id: UUID) async {
        guard let session = sessions.session(id) else {
            forget(installation: id)
            return
        }
        if let current = subscriptions[id], current.session === session { return }
        for task in subscriptions[id]?.tasks ?? [] { task.cancel() }
        // The stream is taken before the list is read, so nothing falls between them.
        let updates = await session.outboxUpdates()
        let progress = await session.uploadSummaries()
        var tasks = [
            Task { [weak self] in
                for await update in updates {
                    self?.receive(update, installation: id)
                    if case .items = update { await self?.refreshSent(installation: id, session: session) }
                }
            }
        ]
        if let progress {
            tasks.append(
                Task { [weak self] in
                    for await summary in progress {
                        self?.receive(summary, installation: id)
                        await self?.refreshSent(installation: id, session: session)
                    }
                })
        }
        subscriptions[id] = (session, tasks)
        if let items = await sessions.waitingTasks(id) { receive(.items(items), installation: id) }
        await refreshSent(installation: id, session: session)
    }

    /// The progress of an installation's uploads.
    func receive(_ summary: UploadSummary, installation id: UUID) { summaries[id] = summary }

    /// Learns which uploads may have started already, so their card offers no Cancel before anyone clicks.
    private func refreshSent(installation id: UUID, session: InstanceSession) async {
        for entry in Array(tracked.values) where entry.installation == id {
            guard !entry.item.attachments.isEmpty else { continue }
            let isSent = await session.uploadMayHaveBeenSent(entry.item.id)
            guard let current = tracked[entry.item.id] else { continue }
            tracked[entry.item.id]?.bodyMayHaveBeenSent = isSent
            // The ledger decides for an upload on its way: a new attempt that is not all sent offers Cancel again.
            if current.item.mayHaveStarted(bodyMayHaveBeenSent: isSent) {
                tracked[entry.item.id]?.mayHaveStarted = true
            } else if isOnItsWay(current.item) {
                tracked[entry.item.id]?.mayHaveStarted = false
            }
        }
    }

    /// The installation has no session any more: its tasks and finished messages go with it.
    private func forget(installation id: UUID) {
        for task in subscriptions[id]?.tasks ?? [] { task.cancel() }
        subscriptions[id] = nil
        summaries[id] = nil
        for (key, entry) in tracked where entry.installation == id {
            entry.overdueTimer?.cancel()
            tracked[key] = nil
        }
        for entry in finished where entry.message.action?.installation == id { entry.timer?.cancel() }
        finished.removeAll { $0.message.action?.installation == id }
    }

    /// One change of an installation's outbox: its list, or a task that Yak took.
    func receive(_ update: OutboxUpdate, installation id: UUID) {
        switch update {
        case .items(let list): apply(list, installation: id)
        case .delivery(let delivery): apply(delivery, installation: id)
        }
    }

    private func nextSequence() -> Int {
        counter += 1
        return counter
    }

    private func apply(_ list: [OutboxItem], installation id: UUID) {
        let listed = list.filter { if case .newThread = $0.target { true } else { false } }
        let health = sessions.health(id)
        for item in listed {
            var entry = tracked[item.id] ?? Tracked(installation: id, item: item, sequence: nextSequence())
            entry.item = item
            if item.mayHaveStarted(bodyMayHaveBeenSent: entry.bodyMayHaveBeenSent) {
                entry.mayHaveStarted = true
            } else if !item.mayHaveReachedServer {
                entry.mayHaveStarted = false
            }
            switch item.state {
            case .waiting:
                entry.wasWaiting = true
                // A task Yak retried after a server error never lost the connection; it may have reached the server.
                let isDown = health == .offline || health == .notAnswering
                let isFailedUpload = summaries[id]?.failed.contains(item.id) == true
                if isDown || (!item.mayHaveReachedServer && !isFailedUpload) { entry.wasOffline = true }
            case .queued:
                if health == .offline || health == .notAnswering {
                    entry.wasWaiting = true
                    entry.wasOffline = true
                }
            default: break
            }
            updateOverdue(&entry)
            tracked[item.id] = entry
        }
        let kept = Set(listed.map(\.id))
        for (key, entry) in tracked where entry.installation == id && !kept.contains(key) {
            entry.overdueTimer?.cancel()
            tracked[key] = nil
        }
    }

    private func updateOverdue(_ entry: inout Tracked) {
        switch entry.item.state {
        case .sending, .slow:
            guard !entry.isOverdue, entry.overdueTimer == nil else { return }
            let key = entry.item.id
            let clock = clock
            entry.overdueTimer = Task { [weak self] in
                do { try await clock.sleep(for: Self.startingShownAfter) } catch { return }
                self?.markOverdue(key)
            }
        default:
            entry.overdueTimer?.cancel()
            entry.overdueTimer = nil
            entry.isOverdue = false
        }
    }

    private func markOverdue(_ key: UUID) {
        tracked[key]?.isOverdue = true
        tracked[key]?.overdueTimer = nil
    }

    // MARK: Tasks that started

    private func apply(_ delivery: OutboxDelivery, installation id: UUID) {
        guard case .newThread(let draft) = delivery.target else { return }
        let entry = tracked.removeValue(forKey: delivery.sendKey)
        entry?.overdueTimer?.cancel()
        let repository = Self.shortName(of: draft.repo)
        if entry?.wasOffline == true {
            addBackOnline(repository: repository, sequence: entry?.sequence ?? 0, installation: id)
        } else {
            addStarted(delivery, repository: repository, slug: draft.repo, installation: id)
        }
    }

    private func addStarted(_ delivery: OutboxDelivery, repository: String, slug: String, installation id: UUID) {
        let repositories = ShareContextStore.read(instance: id, files: files)?.options?.repos
        let status = repositories?.first { $0.slug == slug }?.setupStatus
        let isSettingUp = status.map { $0 != "ready" && $0 != "failed" } ?? false
        let message = TaskMessage(
            id: delivery.sendKey.uuidString, kind: isSettingUp ? .waitingForSetup : .started,
            title: isSettingUp
                ? String(localized: "Started, waiting for setup") : String(localized: "Started in \(repository)"),
            detail: isSettingUp
                ? String(localized: "\(repository) is being set up. Yak begins after that.")
                : Self.firstLine(of: delivery.text),
            action: TaskMessageAction(
                kind: .openThread(path: "/threads/\(delivery.threadID)"), title: String(localized: "Open thread"),
                installation: id, item: nil))
        add(Finished(message: message, sequence: nextSequence()))
    }

    private func addBackOnline(repository: String, sequence: Int, installation id: UUID) {
        // One message for each installation, so its Show button opens the right one.
        let existing = finished.firstIndex { $0.backOnline != nil && $0.message.action?.installation == id }
        // The names follow the order the tasks were started in.
        let tasks = ((existing.flatMap { finished[$0].backOnline } ?? []) + [(sequence, repository)])
            .sorted { $0.sequence < $1.sequence }
        let count = tasks.count
        var repositories: [String] = []
        for task in tasks where !repositories.contains(task.repository) { repositories.append(task.repository) }
        let countText = String(count)
        let list = Self.sentence(joining: repositories)
        let message = TaskMessage(
            id: "back-online-\(id.uuidString)", kind: .backOnline(count: count),
            title: count == 1
                ? String(localized: "Back online, 1 task started")
                : String(localized: "Back online, \(countText) tasks started"),
            detail: String(localized: "In \(list)"),
            action: TaskMessageAction(kind: .show, title: String(localized: "Show"), installation: id, item: nil))
        var entry = Finished(message: message, sequence: nextSequence(), backOnline: tasks)
        if let existing {
            entry.isHovered = finished[existing].isHovered
            finished[existing].timer?.cancel()
            finished.remove(at: existing)
        }
        add(entry)
    }

    private func add(_ entry: Finished) {
        var entry = entry
        let id = entry.message.id
        finished.removeAll { $0.message.id == id }
        let clock = clock
        entry.timer = Task { [weak self] in
            do { try await clock.sleep(for: Self.startedStaysFor) } catch { return }
            self?.expire(id)
        }
        finished.append(entry)
    }

    private func expire(_ id: String) {
        guard let index = finished.firstIndex(where: { $0.message.id == id }) else { return }
        if finished[index].isHovered {
            finished[index].isDue = true
            finished[index].timer = nil
        } else {
            finished.remove(at: index)
        }
    }

    /// The pointer is on a message or left it. A message that is due goes when the pointer leaves.
    public func setHovering(_ id: String, isHovering: Bool) {
        guard let index = finished.firstIndex(where: { $0.message.id == id }) else { return }
        finished[index].isHovered = isHovering
        if !isHovering, finished[index].isDue { finished.remove(at: index) }
    }

    // MARK: What is shown

    /// At most three: the ones that need the person (refused, or files not sent) first, then the newest first.
    public var messages: [TaskMessage] {
        var all: [(needsPerson: Bool, sequence: Int, message: TaskMessage)] = []
        for entry in tracked.values {
            guard let message = message(for: entry) else { continue }
            let needsPerson =
                switch message.kind {
                case .refused, .uploadFailed: true
                default: false
                }
            all.append((needsPerson, entry.sequence, message))
        }
        for entry in finished { all.append((false, entry.sequence, entry.message)) }
        all.sort { ($0.needsPerson ? 1 : 0, $0.sequence) > ($1.needsPerson ? 1 : 0, $1.sequence) }
        return all.prefix(Self.limit).map(\.message)
    }

    private func message(for entry: Tracked) -> TaskMessage? {
        let item = entry.item
        let id = item.id.uuidString
        let installation = entry.installation
        func action(_ kind: TaskMessageAction.Kind, _ title: String) -> TaskMessageAction {
            TaskMessageAction(kind: kind, title: title, installation: installation, item: item.id)
        }
        let saved = String(localized: "Saved, not started yet")
        if case .refused(let refusal) = item.state {
            let isSignedOut = sessions.health(installation) == .signedOut
            return TaskMessage(
                id: id, kind: .refused, title: String(localized: "Could not start the task"),
                detail: refusal.reason ?? refusal.message,
                action: isSignedOut
                    ? action(.signIn, String(localized: "Sign in"))
                    : action(.fixAndRetry, String(localized: "Fix and retry")))
        }
        let installationHealth = sessions.health(installation)
        if installationHealth == .appTooOld || installationHealth == .serverTooOld, !isOnItsWay(item) {
            let name = sessions.installations.first { $0.id == installation }?.name ?? ""
            return TaskMessage(
                id: id, kind: .savedNeedsUpdate, title: saved,
                detail: installationHealth == .appTooOld
                    ? String(localized: "Install the newest version of this app to start it.")
                    : String(localized: "\(name) needs an update before it can start this."),
                action: nil)
        }
        let health = sessions.health(installation)
        if health == .signedOut {
            let name = sessions.installations.first { $0.id == installation }?.name ?? ""
            return TaskMessage(
                id: id, kind: .savedSignedOut, title: saved,
                detail: String(localized: "Sign in to \(name) to start it"),
                action: action(.signIn, String(localized: "Sign in")))
        }
        if item.state == .waiting, health != .offline, summaries[installation]?.failed.contains(item.id) == true {
            return uploadFailed(entry)
        }
        let isSending: Bool
        switch item.state {
        case .sending, .slow: isSending = true
        case .queued: isSending = entry.isTriedAgain && health != .offline
        default: isSending = false
        }
        let isOverdue = entry.isOverdue || entry.isTriedAgain
        let progress = summaries[installation]?.progress[item.id]
        if isSending, isOverdue, !item.attachments.isEmpty, !entry.wasWaiting || progress != nil {
            let count = item.attachments.count
            let countText = String(count)
            let percentText = "\(Int(((progress ?? 0) * 100).rounded()))%"
            if entry.mayHaveStarted || (progress ?? 0) >= 1 {
                return TaskMessage(
                    id: id, kind: .sendingFiles(count: count, progress: progress ?? 0),
                    title: count == 1
                        ? String(localized: "Sending 1 file") : String(localized: "Sending \(countText) files"),
                    detail: String(localized: "This task may have started already"), action: nil)
            }
            return TaskMessage(
                id: id, kind: .sendingFiles(count: count, progress: progress ?? 0),
                title: count == 1
                    ? String(localized: "Sending 1 file") : String(localized: "Sending \(countText) files"),
                detail: String(localized: "Yak starts when they are there. \(percentText) sent"),
                action: action(.cancel, String(localized: "Cancel")))
        }
        if isSending, isOverdue, !entry.wasWaiting {
            return TaskMessage(
                id: id, kind: .starting, title: String(localized: "Starting"), detail: Self.firstLine(of: item.text),
                action: nil)
        }
        let isWaiting: Bool
        switch item.state {
        case .waiting: isWaiting = true
        case .queued: isWaiting = health == .offline || health == .notAnswering
        default: isWaiting = false
        }
        guard entry.wasWaiting || isWaiting else { return nil }
        if entry.mayHaveStarted {
            return TaskMessage(
                id: id, kind: .savedOffline, title: saved,
                detail: String(localized: "This task may have started already"),
                action: nil)
        }
        return TaskMessage(
            id: id, kind: .savedOffline, title: saved,
            detail: String(localized: "Yak starts it when you are back online"),
            action: action(.edit, String(localized: "Edit")))
    }

    /// The files did not reach Yak. "Try again" is safe also when the task may have started: Yak takes a key once.
    private func uploadFailed(_ entry: Tracked) -> TaskMessage {
        let item = entry.item
        func action(_ kind: TaskMessageAction.Kind, _ title: String) -> TaskMessageAction {
            TaskMessageAction(kind: kind, title: title, installation: entry.installation, item: item.id)
        }
        let count = item.attachments.count
        let countText = String(count)
        let tryAgain = action(.tryAgain, String(localized: "Try again"))
        if entry.mayHaveStarted {
            return TaskMessage(
                id: item.id.uuidString, kind: .uploadFailed(count: count),
                title: String(localized: "No answer from Yak"),
                detail: String(localized: "This task may have started already"), action: tryAgain)
        }
        return TaskMessage(
            id: item.id.uuidString, kind: .uploadFailed(count: count),
            title: count == 1
                ? String(localized: "Could not send 1 file") : String(localized: "Could not send \(countText) files"),
            detail: String(localized: "Yak did not answer. The task is saved."), action: tryAgain,
            secondaryAction: action(.edit, String(localized: "Edit")))
    }

    private func isOnItsWay(_ item: OutboxItem) -> Bool {
        switch item.state {
        case .sending, .slow: true
        default: false
        }
    }

    // MARK: Acting on a message

    /// Puts the task of a message back into the window: "Fix and retry", "Edit" and "Cancel". Nil for any other
    /// action. A task that the server may hold already stays where it is and its message says so.
    public func bringBack(_ action: TaskMessageAction) async -> RestoreOutcome? {
        switch action.kind {
        case .edit, .fixAndRetry, .cancel: break
        default: return nil
        }
        guard let id = action.item, let entry = tracked[id], let restorer else { return .unavailable }
        let outcome = await restorer.bringBack(entry.item, in: action.installation, cancelling: action.kind == .cancel)
        if outcome == .mayHaveStarted { tracked[id]?.mayHaveStarted = true }
        return outcome
    }

    /// "Try again": the files go out once more, under the same key.
    public func tryAgain(_ action: TaskMessageAction) async {
        guard action.kind == .tryAgain, let id = action.item, tracked[id] != nil,
            let session = sessions.session(action.installation)
        else { return }
        tracked[id]?.isTriedAgain = true
        tracked[id]?.wasWaiting = false
        tracked[id]?.wasOffline = false
        await session.outbox()?.retry(id)
    }

    // MARK: Words

    private static func shortName(of slug: String) -> String {
        slug.split(separator: "/").last.map(String.init) ?? slug
    }

    private static func firstLine(of text: String) -> String {
        text.split(whereSeparator: \.isNewline).first(where: { !$0.allSatisfy(\.isWhitespace) })
            .map { $0.trimmingCharacters(in: .whitespaces) } ?? ""
    }

    private static func sentence(joining names: [String]) -> String {
        guard let last = names.last, names.count > 1 else { return names.first ?? "" }
        return names.dropLast().joined(separator: ", ") + " and " + last
    }
}
