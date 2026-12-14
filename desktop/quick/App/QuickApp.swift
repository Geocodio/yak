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
