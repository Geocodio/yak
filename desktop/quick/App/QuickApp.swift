import AppKit
import OSLog
import QuickCore
import SwiftUI
import YakKit

@main
struct QuickApp: App {
    @NSApplicationDelegateAdaptor(QuickAppDelegate.self) private var delegate

    var body: some Scene {
        MenuBarExtra("Yak Quick", systemImage: "bubble.left") {
            Button("Quit Yak") { NSApplication.shared.terminate(nil) }
                .keyboardShortcut("q")
        }
        .commands {
            // Command-? would show a system alert and close the hotkey window.
            CommandGroup(replacing: .help) {}
        }
    }
}

/// Keeps one copy of the app running, builds the sessions of every installation and tells them when the Mac wakes.
@MainActor
final class QuickAppDelegate: NSObject, NSApplicationDelegate {
    private var services: AppServices?
    private var connectWindow: ConnectWindowController?
    private var panel: TaskPanel?
    private let hotkeyCenter = HotkeyCenter()
    private var wakeObserver: (any NSObjectProtocol)?

    func applicationDidFinishLaunching(_ notification: Notification) {
        #if DEBUG
            if let folder = StateRenderer.requestedFolder {
                StateRenderer.render(into: folder)
                NSApplication.shared.terminate(nil)
                return
            }
        #endif
        if PanelMeasurement.isRequested {
            let panel = TaskPanel()
            self.panel = panel
            Task {
                await PanelMeasurement.run(panel: panel)
                NSApplication.shared.terminate(nil)
            }
            return
        }
        guard !activateRunningCopy() else {
            NSApplication.shared.terminate(nil)
            return
        }
        let services = AppServices.make()
        let sessions = services.sessions
        self.services = services
        connectWindow = ConnectWindowController(makeModel: { services.makeConnectModel() })
        panel = TaskPanel()
        hotkeyCenter.onPress = { [weak self] in self?.hotkeyPressed() }
        wakeObserver = NSWorkspace.shared.notificationCenter.addObserver(
            forName: NSWorkspace.didWakeNotification, object: nil, queue: .main
        ) { _ in
            Task { @MainActor in await sessions.wake() }
        }
        Task {
            // The stored installations are known after a read from disk, so the hotkey works while the Yaks answer.
            await sessions.loadInstallations()
            registerHotkey()
            if sessions.installations.isEmpty { showConnect() }
            await sessions.start()
        }
    }

    private func registerHotkey() {
        guard let problem = hotkeyCenter.register(QuickSettings().hotkey) else { return }
        // Settings will show the problem; until then the log is the only place.
        Logger(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "hotkey")
            .error("hotkey not registered: \(String(describing: problem), privacy: .public)")
    }

    func applicationWillTerminate(_ notification: Notification) {
        hotkeyCenter.unregister()
    }

    /// What the hotkey does: closes the open window; otherwise opens the Connect window when there is no installation
    /// or Connect is open, and the hotkey window when not.
    func hotkeyPressed() {
        guard let panel, let services else { return }
        if panel.isOpen {
            panel.close()
        } else if services.sessions.installations.isEmpty || connectWindow?.isOpen == true {
            showConnect()
        } else {
            panel.show()
        }
    }

    /// Opens the Connect window, or brings the open one to the front.
    func showConnect() { connectWindow?.show() }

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
