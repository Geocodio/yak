#if DEBUG
    import AppKit
    import QuickCore
    import SwiftUI
    import YakKit

    /// The menu under the menu bar icon and the icon itself in each state, drawn from the same views as the real menu.
    @MainActor enum MenuScenes {
        private static let now = Date()

        private static func ago(_ minutes: Int) -> String {
            Date.ISO8601FormatStyle(timeZone: .gmt).format(now.addingTimeInterval(-Double(minutes) * 60))
        }

        private static func row(
            _ id: String, _ title: String, status: ThreadRowStatus = .running, reason: NeedsYouReason? = nil,
            label: String? = nil, step: String? = nil, minutes: Int
        ) -> ThreadRow {
            ThreadRow(
                id: id, title: title, repo: "example/web", status: status, needsYouReason: reason,
                needsYouLabel: label, isPrivate: false, isShared: false, isUnattended: false, isStarred: false,
                canDelete: true, lastActivityAt: ago(minutes), group: .today, children: [], step: step)
        }

        private static func source(
            _ name: String, health: InstallationHealth = .ready, needsYou: [ThreadRow] = [], threads: [ThreadRow] = [],
            outbox: [OutboxItem] = [], asOf: Date? = nil, needsYouCount: Int? = nil
        ) -> InstallationTasks {
            let list = ThreadList(
                starred: [], needsYou: needsYou.map { .thread($0) }, threads: threads,
                needsYouCount: needsYouCount ?? needsYou.filter { $0.needsYouReason != .unseen }.count,
                hasAnyThreads: true)
            return InstallationTasks(
                id: UUID(), name: name, host: "\(name.lowercased()).example.test", health: health, list: list,
                listAsOf: asOf, outbox: outbox, retryInSeconds: 20)
        }

        private static func waiting(_ text: String, _ state: OutboxState) -> OutboxItem {
            OutboxItem(
                id: UUID(), target: .newThread(NewThreadDraft(repo: "example/web", mode: "fix")), text: text,
                model: nil, delivery: .steer, attachments: [], state: state, createdAt: now)
        }

        private static var busy: [InstallationTasks] {
            [
                source(
                    "Example",
                    needsYou: [
                        row(
                            "1", "Fix sign-up limits", status: .blocked, reason: .question,
                            label: "Asked you a question", minutes: 4),
                        row(
                            "2", "Move the docs search", status: .blocked, reason: .question,
                            label: "Plan is ready for you", minutes: 20),
                        row(
                            "3", "Stripe webhook docs", status: .blocked, reason: .blocked, label: "Failed", minutes: 60
                        ),
                        row(
                            "4", "SSH access on every host", status: .closed, reason: .unseen,
                            label: "Pull request #231, checks passed", minutes: 120),
                    ],
                    threads: [
                        row("5", "Remove the old banner from the landing page", step: "Running the tests", minutes: 6),
                        row("6", "Stable keys survive street renames", step: "Reading the code", minutes: 1),
                    ])
            ]
        }

        private static var waitingAndOffline: [InstallationTasks] {
            [
                source(
                    "Example", health: .offline,
                    needsYou: [
                        row(
                            "1", "Fix sign-up limits", status: .blocked, reason: .question,
                            label: "Asked you a question", minutes: 4)
                    ], threads: [row("2", "Stable keys survive street renames", minutes: 12)],
                    outbox: [
                        waiting("Remove the old banner from the landing page", .waiting),
                        waiting(
                            "Add an FAQ to the pricing page",
                            .refused(OutboxRefusal(code: "x", message: "The Work account has reached its limit"))),
                    ], asOf: now.addingTimeInterval(-12 * 60))
            ]
        }

        private static var two: [InstallationTasks] {
            [
                source(
                    "Garden",
                    needsYou: [
                        row(
                            "1", "Fix sign-up limits", status: .blocked, reason: .question,
                            label: "Asked you a question", minutes: 4)
                    ],
                    threads: [
                        row("3", "Remove the old banner from the landing page", step: "Running the tests", minutes: 6)
                    ]),
                source(
                    "Site",
                    needsYou: [
                        row(
                            "2", "Choose a logo size", status: .blocked, reason: .question,
                            label: "Pick one of two versions", minutes: 180)
                    ]),
                source("Weekend", health: .signedOut),
            ]
        }

        static var all: [DebugScene] {
            func scene(_ name: String, _ sources: [InstallationTasks], highlight: Int? = nil) -> DebugScene {
                let tasks = ActiveTasks.make(sources: sources, now: now)
                let menu = MenuSceneView(tasks: tasks, highlight: highlight)
                return DebugScene(
                    name: "menu-\(name)", size: menu.frame.size, view: AnyView(EmptyView()), appKitView: menu)
            }
            var scenes = [
                scene("busy", busy, highlight: 0), scene("waiting", waitingAndOffline), scene("two", two),
                scene("quiet", []),
            ]
            for (name, icon) in [
                ("count", MenuBarIcon.count(3)), ("quiet", .quiet), ("faded", .faded), ("failed", .failed),
                ("many", .count(120)),
            ] {
                let view = MenuIconSceneView(icon: icon)
                scenes.append(
                    DebugScene(
                        name: "menu-icon-\(name)", size: view.frame.size, view: AnyView(EmptyView()), appKitView: view))
            }
            return scenes
        }
    }

    /// The menu of a board: the card with the entries and the fixed actions, on the desktop color.
    @MainActor private final class MenuSceneView: NSView {
        private static let margin: CGFloat = 30
        private static let fixedRows: [(String, String)] = [
            ("New task", "⌥⌘Y"), ("Open Yak", ""), ("Settings", "⌘,"), ("Quit Yak", "⌘Q"),
        ]

        init(tasks: ActiveTasks, highlight: Int?) {
            var views: [NSView] = []
            var rowIndex = 0
            for entry in tasks.entries() {
                switch entry {
                case .quiet:
                    views.append(MenuQuietView(hotkey: "⌥⌘Y"))
                    views.append(HairlineView())
                case .header(_, let title, let count): views.append(MenuHeaderView(title: title, count: count))
                case .row(let row):
                    let view = MenuRowView(content: .init(row: row))
                    if rowIndex == highlight { view.showHighlighted() }
                    rowIndex += 1
                    views.append(view)
                case .showAll: views.append(PlainRowView(title: "Show all in Yak", shortcut: ""))
                case .problem(let problem): views.append(MenuRowView(content: .init(problem: problem)))
                case .separator: views.append(HairlineView())
                }
            }
            if !(tasks.entries().first == .quiet) { views.append(HairlineView()) }
            views += Self.fixedRows.map { PlainRowView(title: $0.0, shortcut: $0.1) }
            let height = views.reduce(0) { $0 + $1.frame.height } + 16
            let card = NSRect(x: Self.margin, y: Self.margin, width: MenuRowView.width, height: height)
            super.init(
                frame: NSRect(x: 0, y: 0, width: card.width + 2 * Self.margin, height: card.height + 2 * Self.margin))
            let background = CardView(frame: card)
            addSubview(background)
            var top = card.maxY - 8
            for view in views {
                top -= view.frame.height
                view.frame.origin = NSPoint(x: card.minX, y: top)
                addSubview(view)
            }
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

        override func draw(_ dirtyRect: NSRect) {
            Theme.quickBackdrop.setFill()
            bounds.fill()
        }
    }

    private final class CardView: NSView {
        override func draw(_ dirtyRect: NSRect) {
            let path = NSBezierPath(roundedRect: bounds.insetBy(dx: 0.5, dy: 0.5), xRadius: 14, yRadius: 14)
            Theme.quickCard.setFill()
            path.fill()
            Theme.quickRing.setStroke()
            path.stroke()
        }
    }

    private final class HairlineView: NSView {
        init() { super.init(frame: NSRect(x: 0, y: 0, width: MenuRowView.width, height: 13)) }

        @available(*, unavailable)
        required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

        override func draw(_ dirtyRect: NSRect) {
            Theme.quickHairline.setFill()
            NSRect(x: 10, y: bounds.midY, width: bounds.width - 20, height: 1).fill()
        }
    }

    /// A fixed action of the menu as the system draws it, for the picture only.
    private final class PlainRowView: NSView {
        private let title: String
        private let shortcut: String

        init(title: String, shortcut: String) {
            self.title = title
            self.shortcut = shortcut
            super.init(frame: NSRect(x: 0, y: 0, width: MenuRowView.width, height: 32))
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

        override func draw(_ dirtyRect: NSRect) {
            let font = NSFont.menuFont(ofSize: 0)
            (title as NSString).draw(
                at: NSPoint(x: 18, y: bounds.midY - 8),
                withAttributes: [.font: font, .foregroundColor: Theme.quickText])
            let width = (shortcut as NSString).size(withAttributes: [.font: font]).width
            (shortcut as NSString).draw(
                at: NSPoint(x: bounds.maxX - 18 - width, y: bounds.midY - 8),
                withAttributes: [.font: font, .foregroundColor: Theme.quickMuted])
        }
    }

    /// A piece of the menu bar with the icon in one state (board A3d).
    @MainActor private final class MenuIconSceneView: NSView {
        private let icon: MenuBarIcon

        init(icon: MenuBarIcon) {
            self.icon = icon
            super.init(frame: NSRect(x: 0, y: 0, width: 260, height: 60))
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

        override func draw(_ dirtyRect: NSRect) {
            Theme.quickBackdrop.setFill()
            bounds.fill()
            let bar = NSRect(x: 20, y: 14, width: 220, height: 32)
            Theme.quickCard.setFill()
            NSBezierPath(roundedRect: bar, xRadius: 9, yRadius: 9).fill()
            guard let image = NSImage(named: "menubar")?.copy() as? NSImage else { return }
            let label = NSColor.labelColor
            image.lockFocus()
            label.set()
            NSRect(origin: .zero, size: image.size).fill(using: .sourceAtop)
            image.unlockFocus()
            let alpha: CGFloat = icon == .faded ? 0.45 : 1
            image.draw(
                in: NSRect(x: 130, y: 20, width: 20, height: 20), from: .zero, operation: .sourceOver, fraction: alpha)
            if let badge = icon.badge {
                (badge as NSString).draw(
                    at: NSPoint(x: 154, y: 21),
                    withAttributes: [.font: NSFont.menuBarFont(ofSize: 0), .foregroundColor: label])
            }
            ("17:32" as NSString).draw(
                at: NSPoint(x: 188, y: 21),
                withAttributes: [.font: NSFont.menuBarFont(ofSize: 0), .foregroundColor: label])
        }
    }
#endif
