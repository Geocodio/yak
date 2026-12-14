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

        static var all: [DebugScene] { ConnectScenes.all }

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

    @MainActor private enum ConnectScenes {
        static var all: [DebugScene] {
            let states: [(String, ConnectState, String, Bool, Bool)] = [
                ("connect-empty", .empty, "", false, false),
                ("connect-checking", .checking, "yak.example.com", false, false),
                ("connect-found", .found(name: "Example"), "yak.example.com", false, false),
                ("connect-no-answer", .noAnswer, "yak.example.com", false, false),
                ("connect-not-yak", .notYak, "example.com", false, false),
                ("connect-insecure", .insecureAddress, "http\u{3A}//yak.example.com", false, false),
                ("connect-yak-too-old", .tooOld, "yak.example.com", false, false),
                ("connect-app-too-old", .appTooOld, "yak.example.com", false, false),
                ("connect-waiting", .waiting(code: "KTRM-4821"), "yak.example.com", false, true),
                ("connect-ended", .ended, "yak.example.com", false, false),
                ("connect-failed", .failed, "yak.example.com", false, false),
                (
                    "connect-connected",
                    .connected(
                        Instance(
                            url: URL(string: "https://yak.example.com")!, name: "Example", userName: "Sam",
                            lastUsedAt: Date())),
                    "yak.example.com", false, true
                ),
            ]
            return states.map { name, state, address, isStarting, isLocked in
                DebugScene(
                    name: name, size: CGSize(width: 520, height: 480),
                    view: AnyView(
                        ConnectView(
                            address: .constant(address), state: state, isStarting: isStarting,
                            isFieldLocked: isLocked, actions: ConnectActions())))
            }
        }
    }
#endif
