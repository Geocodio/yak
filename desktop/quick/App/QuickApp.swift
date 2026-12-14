import AppKit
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
    }
}

/// Keeps one copy of the app running, builds the sessions of every installation and tells them when the Mac wakes.
@MainActor
final class QuickAppDelegate: NSObject, NSApplicationDelegate {
    private var sessions: QuickSessions?
    private var wakeObserver: (any NSObjectProtocol)?

    func applicationDidFinishLaunching(_ notification: Notification) {
        guard !activateRunningCopy() else {
            NSApplication.shared.terminate(nil)
            return
        }
        let sessions = QuickSessions.makeForApp()
        self.sessions = sessions
        wakeObserver = NSWorkspace.shared.notificationCenter.addObserver(
            forName: NSWorkspace.didWakeNotification, object: nil, queue: .main
        ) { _ in
            Task { @MainActor in await sessions.wake() }
        }
        Task { await sessions.start() }
    }

    /// True when another copy of this app is already running; it is brought to the front.
    private func activateRunningCopy() -> Bool {
        guard let identifier = Bundle.main.bundleIdentifier else { return false }
        let others = NSRunningApplication.runningApplications(withBundleIdentifier: identifier)
            .filter { $0.processIdentifier != ProcessInfo.processInfo.processIdentifier }
        others.first?.activate()
        return !others.isEmpty
    }
}
