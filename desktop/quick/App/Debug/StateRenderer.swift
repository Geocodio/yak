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
    }

    /// Draws every window state, light and dark, to PNG files and quits. It reads no Keychain and uses no network:
    /// the views take plain values. Launch with `-renderStates <folder>`. Later windows add their scenes to `all`.
    @MainActor
    enum StateRenderer {
        static var requestedFolder: URL? {
            UserDefaults.standard.string(forKey: "renderStates").map { URL(fileURLWithPath: $0, isDirectory: true) }
        }

        static var all: [DebugScene] { ConnectScenes.all + [PanelScene.empty] }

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
            let host = NSHostingView(rootView: scene.view)
            host.frame = NSRect(origin: .zero, size: scene.size)
            let window = NSWindow(
                contentRect: host.frame, styleMask: [.borderless], backing: .buffered, defer: false)
            window.appearance = appearance
            window.contentView = host
            window.layoutIfNeeded()
            host.layoutSubtreeIfNeeded()
            host.display()
            guard let bitmap = host.bitmapImageRepForCachingDisplay(in: host.bounds) else { return }
            host.cacheDisplay(in: host.bounds, to: bitmap)
            try? bitmap.representation(using: .png, properties: [:])?.write(to: file)
        }
    }

    /// The hotkey window as drawn by AppKit, with the size and frame of board W1.
    @MainActor private enum PanelScene {
        static var empty: DebugScene {
            DebugScene(
                name: "quick-window-empty", size: TaskPanel.size,
                view: AnyView(
                    PanelContentView(content: QuickPanelContent(frame: NSRect(origin: .zero, size: TaskPanel.size)))))
        }
    }

    private struct PanelContentView: NSViewRepresentable {
        let content: NSView
        func makeNSView(context: Context) -> NSView { content }
        func updateNSView(_ view: NSView, context: Context) {}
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
#endif
