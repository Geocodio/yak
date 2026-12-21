import AppKit
import OSLog
import QuickCore
import SwiftUI
import YakKit

@main
struct QuickApp: App {
    @NSApplicationDelegateAdaptor(QuickAppDelegate.self) private var delegate

    var body: some Scene {
        // The menu bar item is an AppKit status item (`MenuBarController`); a scene is still needed.
        Settings { EmptyView() }
            .commands {
                // Command-? would show a system alert and close the hotkey window.
                CommandGroup(replacing: .help) {}
                CommandGroup(replacing: .appSettings) {
                    Button("Settings…") { delegate.showSettings() }
                        .keyboardShortcut(",")
                }
            }
    }
}

/// Keeps one copy of the app running, builds the sessions of every installation and tells them when the Mac wakes.
@MainActor
final class QuickAppDelegate: NSObject, NSApplicationDelegate {
    private var services: AppServices?
    private var connectWindow: ConnectWindowController?
    private var settingsWindow: SettingsWindowController?
    private var panel: TaskPanel?
    private var taskMessages: TaskMessages?
    private var messagePanel: MessagePanel?
    private var menuTasks: MenuTasksModel?
    private var menuBar: MenuBarController?
    private var notifications: DesktopNotifications?
    private let notificationPoster = UserNotificationPoster()
    private let threadOpening: any ThreadOpening = MainWindowThreadOpening()
    private var desktopLink: DesktopLinkServer?
    private var desktopLinkWatcher: Task<Void, Never>?
    private let hotkeyCenter = HotkeyCenter()
    private var galleryWindow: NSWindow?
    private var wakeObserver: (any NSObjectProtocol)?
    private var hasRepliedToTerminate = false

    func applicationDidFinishLaunching(_ notification: Notification) {
        #if DEBUG
            if let folder = StateRenderer.requestedFolder {
                StateRenderer.render(into: folder)
                NSApplication.shared.terminate(nil)
                return
            }
            if StateGallery.isFocusCheckRequested {
                Task {
                    panel = await StateGallery.runFocusCheck()
                    Self.terminateOutsideTask()
                }
                return
            }
            if StateGallery.isRequested {
                galleryWindow = StateGallery.show()
                return
            }
        #endif
        if PanelMeasurement.isRequested {
            let panel = TaskPanel(source: PanelMeasurement.source)
            self.panel = panel
            Task {
                await PanelMeasurement.run(panel: panel)
                Self.terminateOutsideTask()
            }
            return
        }
        guard !activateRunningCopy() else {
            NSApplication.shared.terminate(nil)
            return
        }
        QuickSettings().registerLoginItemOnFirstRun(MainAppLoginItem())
        let services = AppServices.make()
        let sessions = services.sessions
        self.services = services
        let opening = threadOpening
        connectWindow = ConnectWindowController(
            makeModel: { [weak self] in
                services.makeConnectModel(didConnect: { instance in
                    opening.open(path: "/", in: instance)
                    Task { await self?.desktopLink?.announceAfterConnect() }
                })
            })
        let hotkeyCenter = hotkeyCenter
        settingsWindow = SettingsWindowController(
            model: SettingsModel(
                sessions: sessions, settings: QuickSettings(), loginItem: MainAppLoginItem(),
                registerHotkey: { hotkeyCenter.register($0) }, notifications: notificationPoster),
            addInstallation: { [weak self] in self?.showConnect() })
        hotkeyCenter.onPress = { [weak self] in self?.hotkeyPressed() }
        wakeObserver = NSWorkspace.shared.notificationCenter.addObserver(
            forName: NSWorkspace.didWakeNotification, object: nil, queue: .main
        ) { [weak self] _ in
            Task { @MainActor in
                await sessions.wake()
                self?.menuTasks?.refreshNow()
            }
        }
        let messages = TaskMessages(sessions: sessions, files: services.files)
        taskMessages = messages
        messagePanel = MessagePanel(messages: messages, perform: { [weak self] in self?.perform($0) })
        let tasks = MenuTasksModel(sessions: sessions)
        menuTasks = tasks
        let desktopNotifications = DesktopNotifications(
            sessions: sessions, poster: notificationPoster, events: { await $0.desktopEvents() },
            open: { path, installation in opening.open(path: path, in: installation) },
            setNeedsYouCount: { [weak tasks] in tasks?.setNeedsYouCount($0, $1) },
            refresh: { [weak tasks] in tasks?.refreshNow($0) },
            setChannelLive: { [weak tasks] in tasks?.setChannelLive($0, $1) })
        notifications = desktopNotifications
        notificationPoster.onClick = { [weak desktopNotifications] in desktopNotifications?.handleClick(userInfo: $0) }
        menuBar = MenuBarController(model: tasks, actions: menuActions(tasks: tasks))
        Task {
            // The stored installations are known after a read from disk, so the hotkey works while the Yaks answer.
            await sessions.loadInstallations()
            // The messages listen before the sessions start, so a task that goes out at launch is heard.
            messages.start()
            tasks.start()
            desktopNotifications.start()
            makePanelIfNeeded()
            registerHotkey()
            if sessions.installations.isEmpty { showConnect() }
            await startDesktopLink(sessions: sessions, services: services)
            await sessions.start()
        }
    }

    /// Answers the main window app on the desktop socket. A change of the installations or of how one is doing is
    /// passed on to it.
    private func startDesktopLink(sessions: QuickSessions, services: AppServices) async {
        let bundle = Bundle.main
        let logger = Logger(subsystem: bundle.bundleIdentifier ?? "quick", category: "desktopLink")
        let handler = DesktopLinkHandler(
            sessions: sessions, openConnect: { [weak self] in self?.showConnect() },
            flushDrafts: { [weak self] in await self?.panel?.flush() },
            terminate: { Self.terminateOutsideTask() })
        let server = DesktopLinkServer(
            handler: handler,
            peerCheck: PeerCheck(
                teamIdentifier: bundle.object(forInfoDictionaryKey: "YakTeamIdentifier") as? String,
                shellBundleIdentifier: bundle.object(forInfoDictionaryKey: "YakShellBundleIdentifier") as? String),
            folder: services.supportFolder, logger: logger)
        desktopLink = server
        await server.start()
        let changes = sessions.sessionChanges()
        desktopLinkWatcher = Task {
            for await _ in changes { await server.announceIfListChanged() }
        }
    }

    private func registerHotkey() {
        let problem = hotkeyCenter.register(QuickSettings().hotkey)
        settingsWindow?.model.reportHotkeyProblem(problem)
        guard let problem else { return }
        Logger(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "hotkey")
            .error("hotkey not registered: \(String(describing: problem), privacy: .public)")
    }

    /// The window of the hotkey needs an installation to start on, so it is made once there is one: after the stored
    /// installations are read, or after the first sign-in.
    private func makePanelIfNeeded() {
        guard panel == nil, let services, let installation = services.sessions.defaultInstallation else { return }
        let model = TaskPanelModel(sessions: services.sessions, files: services.files, installation: installation)
        panel = TaskPanel(
            source: model, openConnect: { [weak self] in self?.showConnect(for: $0) },
            openSettings: { [weak self] in self?.showSettings() }, threadOpening: threadOpening)
        taskMessages?.restorer = model
    }

    private func menuActions(tasks: MenuTasksModel) -> MenuBarController.Actions {
        MenuBarController.Actions(
            newTask: { [weak self] in self?.openNewTask() },
            openYak: { [weak self] in self?.openYak() },
            openSettings: { [weak self] in self?.showSettings() },
            open: { [weak self] row in self?.open(row) },
            merge: { row in await tasks.merge(row) },
            solve: { [weak self] problem in self?.solve(problem, tasks: tasks) },
            showAll: { [weak self] in self?.openHome(of: $0) },
            hotkeyLabel: { [weak self] in self?.hotkeyCenter.registered?.label },
            isDefaultHotkey: { [weak self] in self?.hotkeyCenter.registered == .default })
    }

    /// Shows the window for a new task, or the Connect window when there is no installation yet.
    private func openNewTask() {
        guard let services else { return }
        makePanelIfNeeded()
        if services.sessions.installations.isEmpty {
            showConnect()
        } else {
            panel?.show()
        }
    }

    private func openYak() {
        guard let installation = services?.sessions.defaultInstallation else {
            showConnect()
            return
        }
        threadOpening.open(path: "/", in: installation)
    }

    private func openHome(of id: UUID) {
        guard let installation = services?.sessions.installations.first(where: { $0.id == id }) else { return }
        threadOpening.open(path: "/", in: installation)
    }

    /// What a click on a row of the menu does: a page of Yak, or the task back in the window.
    private func open(_ row: ActiveTaskRow) {
        guard let opening = row.opening else { return }
        switch opening {
        case .page(let path):
            guard let installation = services?.sessions.installations.first(where: { $0.id == row.installation })
            else { return }
            threadOpening.open(path: path, in: installation)
        case .edit(let item):
            perform(TaskMessageAction(kind: .edit, title: "", installation: row.installation, item: item))
        case .fix(let item):
            perform(TaskMessageAction(kind: .fixAndRetry, title: "", installation: row.installation, item: item))
        case .signIn:
            perform(TaskMessageAction(kind: .signIn, title: "", installation: row.installation, item: nil))
        }
    }

    private func solve(_ problem: InstallationProblem, tasks: MenuTasksModel) {
        switch problem.kind {
        case .signedOut:
            guard let installation = services?.sessions.installations.first(where: { $0.id == problem.installation })
            else { return }
            showConnect(for: installation)
        case .offline: tasks.refreshNow(ignoringPause: true)
        case .notAnswering:
            let sessions = services?.sessions
            Task { @MainActor in
                await sessions?.recheck(problem.installation)
                tasks.refreshNow(problem.installation, ignoringPause: true)
            }
        case .appTooOld, .serverTooOld: break
        }
    }

    /// What the button of a message does.
    private func perform(_ action: TaskMessageAction) {
        guard let services,
            let installation = services.sessions.installations.first(where: { $0.id == action.installation })
        else { return }
        switch action.kind {
        case .openThread(let path): threadOpening.open(path: path, in: installation)
        case .show: threadOpening.open(path: "/", in: installation)
        case .signIn: showConnect(for: installation)
        case .tryAgain: Task { await taskMessages?.tryAgain(action) }
        case .edit, .fixAndRetry, .cancel:
            makePanelIfNeeded()
            Task {
                if await taskMessages?.bringBack(action) == .restored { panel?.show() }
            }
        }
    }

    /// Quits from a later turn of the run loop. Quitting waits for the flush in a task of the main actor, which cannot
    /// run while the quit itself is called from such a task.
    private static func terminateOutsideTask() {
        RunLoop.main.perform { MainActor.assumeIsolated { NSApplication.shared.terminate(nil) } }
    }

    /// Writes the text of the window to disk before the app quits, and quits after at most three seconds. The flush runs
    /// in a task of the main actor, so `terminate` must not be called from a main-actor task: the flush could not run
    /// and only the fallback timer would quit. The timer is a run loop source in the common modes, which the wait for
    /// the reply keeps running even then.
    func applicationShouldTerminate(_ sender: NSApplication) -> NSApplication.TerminateReply {
        guard let panel else { return .terminateNow }
        hasRepliedToTerminate = false
        Task { @MainActor in
            await panel.flush()
            self.replyToTerminate()
        }
        let fallback = Timer(timeInterval: 3, repeats: false) { [weak self] _ in
            MainActor.assumeIsolated { self?.replyToTerminate() }
        }
        RunLoop.main.add(fallback, forMode: .common)
        return .terminateLater
    }

    /// Answers the pending quit once, whichever of the flush and the fallback comes first.
    private func replyToTerminate() {
        guard !hasRepliedToTerminate else { return }
        hasRepliedToTerminate = true
        NSApplication.shared.reply(toApplicationShouldTerminate: true)
    }

    func applicationWillTerminate(_ notification: Notification) {
        hotkeyCenter.unregister()
        menuBar?.remove()
        desktopLinkWatcher?.cancel()
        desktopLink?.stop()
    }

    /// What the hotkey does: closes the open window; otherwise opens the Connect window when there is no installation
    /// or Connect is open, and the hotkey window when not.
    func hotkeyPressed() {
        guard let services else { return }
        makePanelIfNeeded()
        if panel?.isOpen == true {
            panel?.close()
        } else if services.sessions.installations.isEmpty || connectWindow?.isOpen == true {
            showConnect()
        } else {
            panel?.show()
        }
    }

    /// Opens the Settings window, or brings the open one to the front.
    func showSettings() { settingsWindow?.show() }

    /// Opens the Connect window, or brings the open one to the front.
    func showConnect() { connectWindow?.show() }

    /// Opens the Connect window with the address of an installation that needs a new sign-in.
    func showConnect(for installation: Instance) { connectWindow?.show(address: installation.url.absoluteString) }

    /// True when an older copy of this app is running, which is then brought to the front. Of two copies started
    /// together the older one stays, so they never both quit.
    private func activateRunningCopy() -> Bool {
        guard let identifier = Bundle.main.bundleIdentifier else { return false }
        let me = NSRunningApplication.current
        let others = NSRunningApplication.runningApplications(withBundleIdentifier: identifier)
            .filter { $0.processIdentifier != me.processIdentifier && !$0.isTerminated }
        func stamp(_ application: NSRunningApplication) -> LaunchStamp {
            LaunchStamp(date: application.launchDate, processIdentifier: application.processIdentifier)
        }
        guard LaunchStamp.shouldYield(mine: stamp(me), others: others.map(stamp)) else { return false }
        others.first { stamp($0).isOlder(than: stamp(me)) }?.activate()
        return true
    }
}
