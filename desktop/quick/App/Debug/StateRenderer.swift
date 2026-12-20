#if DEBUG
    import AppKit
    import QuickCore
    import YakKit
    import SwiftUI

    /// One window of the app in one state, for the picture files of the debug renderer.
    struct DebugScene {
        let name: String
        let size: CGSize
        let view: AnyView
        /// A scene drawn by AppKit itself, as a real window shows it, with no SwiftUI host around it.
        var appKitView: NSView?
        /// Lets a scene that sizes itself from its content settle, and returns its final size.
        var settle: (@MainActor () -> CGSize)?
    }

    /// Draws every window state, light and dark, to PNG files and quits. It reads no Keychain and uses no network:
    /// the views take plain values. Launch with `-renderStates <folder>`. Later windows add their scenes to `all`.
    @MainActor
    enum StateRenderer {
        static var requestedFolder: URL? {
            UserDefaults.standard.string(forKey: "renderStates").map { URL(fileURLWithPath: $0, isDirectory: true) }
        }

        static var all: [DebugScene] {
            ConnectScenes.all + StateGallery.scenes + MessageScenes.all + MenuScenes.all + SettingsScenes.all
        }

        static func render(into folder: URL) {
            try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            for scene in all {
                for (suffix, appearance) in [("light", NSAppearance.Name.aqua), ("dark", .darkAqua)] {
                    let file = folder.appending(path: "\(scene.name)-\(suffix).png")
                    write(scene, appearance: NSAppearance(named: appearance)!, to: file)
                }
            }
        }

        private static func write(_ scene: DebugScene, appearance: NSAppearance, to file: URL) {
            let host: NSView = scene.appKitView ?? NSHostingView(rootView: scene.view)
            host.frame = NSRect(origin: .zero, size: scene.size)
            let window = NSWindow(
                contentRect: host.frame, styleMask: [.borderless], backing: .buffered, defer: false)
            window.appearance = appearance
            window.contentView = host
            if let settle = scene.settle {
                let size = settle()
                window.setContentSize(size)
                host.frame = NSRect(origin: .zero, size: size)
            }
            window.layoutIfNeeded()
            host.layoutSubtreeIfNeeded()
            host.display()
            guard let bitmap = host.bitmapImageRepForCachingDisplay(in: host.bounds) else { return }
            host.cacheDisplay(in: host.bounds, to: bitmap)
            try? bitmap.representation(using: .png, properties: [:])?.write(to: file)
        }
    }

    /// The messages after Start, each state alone and the three of a busy moment together.
    @MainActor private enum MessageScenes {
        private static let installation = UUID()

        private static func message(
            _ id: String, _ kind: TaskMessage.Kind, _ title: String, _ detail: String,
            action: (TaskMessageAction.Kind, String)? = nil, secondary: (TaskMessageAction.Kind, String)? = nil
        ) -> TaskMessage {
            func make(_ action: (TaskMessageAction.Kind, String)) -> TaskMessageAction {
                TaskMessageAction(kind: action.0, title: action.1, installation: installation, item: UUID())
            }
            return TaskMessage(
                id: id, kind: kind, title: title, detail: detail, action: action.map(make),
                secondaryAction: secondary.map(make))
        }

        static var all: [DebugScene] {
            let started = message(
                "started", .started, "Started in web", "Remove the old banner from the landing page",
                action: (.openThread(path: "/threads/t1"), "Open thread"))
            let starting = message(
                "starting", .starting, "Starting", "Remove the old banner from the landing page")
            let sending = message(
                "sending", .sendingFiles(count: 2, progress: 0.6), "Sending 2 files",
                "Yak starts when they are there. 60% sent", action: (.cancel, "Cancel"))
            let sent = message(
                "sent", .sendingFiles(count: 2, progress: 1), "Sending 2 files", "This task may have started already",
                action: nil)
            let setup = message(
                "setup", .waitingForSetup, "Started, waiting for setup", "docs is being set up. Yak begins after that.",
                action: (.openThread(path: "/threads/t2"), "Open thread"))
            let offline = message(
                "offline", .savedOffline, "Saved, not started yet", "Yak starts it when you are back online",
                action: (.edit, "Edit"))
            let back = message(
                "back", .backOnline(count: 2), "Back online, 2 tasks started", "In web and api",
                action: (.show, "Show"))
            let refused = message(
                "refused", .refused, "Could not start the task", "The Work account has reached its limit",
                action: (.fixAndRetry, "Fix and retry"))
            let uploadFailed = message(
                "upload-failed", .uploadFailed(count: 1), "Could not send 1 file",
                "Yak did not answer. The task is saved.", action: (.tryAgain, "Try again"), secondary: (.edit, "Edit"))
            let noAnswer = message(
                "no-answer", .uploadFailed(count: 1), "No answer from Yak", "This task may have started already",
                action: (.tryAgain, "Try again"))
            let signedOut = message(
                "signed-out", .savedSignedOut, "Saved, not started yet", "Sign in to Example to start it",
                action: (.signIn, "Sign in"))
            let needsUpdate = message(
                "needs-update", .savedNeedsUpdate, "Saved, not started yet",
                "Install the newest version of this app to start it.",
                action: nil)
            let longest = message(
                "longest", .refused, "Could not start the task",
                "The shared account of the whole platform engineering organization has reached its limit for today",
                action: (.fixAndRetry, "Fix and retry"))
            let states: [(String, [TaskMessage])] = [
                ("started", [started]), ("starting", [starting]), ("sending-files", [sending]),
                ("sending-files-sent", [sent]),
                ("waiting-for-setup", [setup]), ("saved-offline", [offline]), ("back-online", [back]),
                ("refused", [refused]), ("upload-failed", [uploadFailed]), ("no-answer", [noAnswer]),
                ("signed-out", [signedOut]), ("needs-update", [needsUpdate]),
                ("longest", [longest]),
                ("three", [refused, started, offline]),
            ]
            return states.map { name, list in
                let width = MessageStackView.cardWidth + 2 * MessageStackView.shadowMargin
                let height =
                    CGFloat(list.count) * 60 + CGFloat(list.count - 1) * MessageStackView.spacing
                    + 2 * MessageStackView.shadowMargin
                return DebugScene(
                    name: "messages-\(name)", size: CGSize(width: width, height: height),
                    view: AnyView(
                        MessageStackView(messages: list)
                            .frame(width: width, height: height, alignment: .top)
                            .background(Color(nsColor: Theme.quickBackdrop))))
            }
        }
    }

    @MainActor private enum ConnectScenes {
        static var all: [DebugScene] {
            let address = "yak.example.com"
            func connected(_ name: String) -> ConnectState {
                .connected(
                    Instance(url: URL(string: "https://\(address)")!, name: name, userName: "Sam", lastUsedAt: Date()))
            }
            let longName = "The engineering team's shared Yak for every repository of the platform group"
            let states: [(name: String, state: ConnectState, address: String, isLocked: Bool)] = [
                ("connect-empty", .empty, "", false),
                ("connect-checking", .checking, address, false),
                ("connect-found", .found(name: "Example"), address, false),
                ("connect-no-answer", .noAnswer, address, false),
                ("connect-not-yak", .notYak, "example.com", false),
                ("connect-insecure", .insecureAddress, "http://yak.example.com", false),
                ("connect-yak-too-old", .tooOld, address, false),
                ("connect-app-too-old", .appTooOld, address, false),
                ("connect-opening", .opening, address, true),
                ("connect-waiting", .waiting(code: "KTRM-4821"), address, true),
                ("connect-finishing", .finishing, address, true),
                ("connect-ended", .ended, address, false),
                ("connect-failed", .failed, address, false),
                ("connect-connected", connected("Example"), address, true),
                ("connect-longest", connected(longName), address, true),
            ]
            return states.map { entry in
                DebugScene(
                    name: entry.name, size: ConnectView.size,
                    view: AnyView(
                        ConnectView(
                            address: .constant(entry.address), state: entry.state, isFieldLocked: entry.isLocked,
                            actions: ConnectActions())))
            }
        }
    }

    private struct FixedLoginItem: LoginItemControl {
        var state: LoginItemState
        func enable() throws {}
        func disable() throws {}
    }

    @MainActor private enum SettingsScenes {
        /// Two installations in a store that lives in memory, read by spinning the run loop until the load is done.
        private static func sessions(names: [(String, String)]) -> QuickSessions {
            let suite = "settings-scenes-\(UUID().uuidString)"
            let defaults = UserDefaults(suiteName: suite)!
            defaults.removePersistentDomain(forName: suite)
            let tokens = InMemoryTokenStore()
            let instances = InstanceStore(defaults: defaults, tokens: tokens, now: { Date() })
            let folder = FileManager.default.temporaryDirectory.appending(path: suite)
            let environment = SessionEnvironment(
                http: URLSessionTransport(), webSockets: URLSessionWebSocketConnector(),
                files: DiskFileStore(root: folder), clock: SystemClock(), makeID: UUID.init, appVersion: "1",
                systemDescription: "render", allowsInsecureRealtime: false)
            let sessions = QuickSessions(
                instances: instances, tokens: tokens, defaults: defaults, makeEnvironment: { environment },
                networkUpdates: { AsyncStream { _ in } })
            var isLoaded = false
            Task { @MainActor in
                for (name, host) in names {
                    _ = try? await instances.add(
                        url: URL(string: "https://\(host)")!, name: name, userName: "Sam", token: "x")
                }
                await sessions.loadInstallations()
                isLoaded = true
            }
            while !isLoaded { RunLoop.main.run(until: Date().addingTimeInterval(0.01)) }
            defaults.removePersistentDomain(forName: suite)
            return sessions
        }

        static var all: [DebugScene] {
            let two = sessions(names: [("Example", "yak.example.com"), ("Side project", "side.example.com")])
            let one = sessions(names: [("Example", "yak.example.com")])
            func scene(
                _ name: String, _ sessions: QuickSessions, login: LoginItemState = .enabled,
                problem: HotkeyProblem? = nil
            ) -> DebugScene {
                let suite = "settings-scenes-\(UUID().uuidString)"
                let defaults = UserDefaults(suiteName: suite)!
                let model = SettingsModel(
                    sessions: sessions, settings: QuickSettings(defaults: defaults),
                    loginItem: FixedLoginItem(state: login), registerHotkey: { _ in nil })
                defaults.removePersistentDomain(forName: suite)
                model.reportHotkeyProblem(problem)
                let view = SettingsView(model: model, addInstallation: {})
                let height = NSHostingView(rootView: view).fittingSize.height
                return DebugScene(
                    name: name, size: CGSize(width: SettingsView.width, height: height), view: AnyView(view))
            }
            return [
                scene("settings", two), scene("settings-one", one),
                scene("settings-hotkey-taken", two, problem: .takenByAnotherApp),
                scene("settings-login-approval", two, login: .needsApproval),
            ]
        }
    }
#endif
