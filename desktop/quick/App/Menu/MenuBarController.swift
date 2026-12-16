import AppKit
import Observation
import QuickCore
import YakKit

/// The icon of Yak Quick in the menu bar and the menu under it: the tasks that need the person, then those that
/// work, wait or finished (boards A2 to A3d).
@MainActor
final class MenuBarController: NSObject, NSMenuDelegate {
    struct Actions {
        var newTask: () -> Void
        var openYak: () -> Void
        /// Nil disables the item.
        var openSettings: (() -> Void)?
        var open: (ActiveTaskRow) -> Void
        /// The hover Merge of a "Ready to merge" row; the menu opens the thread when the merge is not clean.
        var merge: (ActiveTaskRow) async -> PullRequestMergeOutcome
        var solve: (InstallationProblem) -> Void
        var showAll: (UUID) -> Void
        var hotkeyLabel: () -> String?
        var isDefaultHotkey: () -> Bool
    }

    private let model: MenuTasksModel
    private let actions: Actions
    private let statusItem: NSStatusItem
    private let menu = NSMenu()
    private var isOpen = false
    private var shown: [String] = []
    private var rowViews: [String: MenuRowView] = [:]
    private var headerViews: [String: MenuHeaderView] = [:]
    private var hoveredID: String?

    init(model: MenuTasksModel, actions: Actions) {
        self.model = model
        self.actions = actions
        model.onMergeStopped = { [actions] row in actions.open(row) }
        statusItem = NSStatusBar.system.statusItem(withLength: NSStatusItem.variableLength)
        super.init()
        menu.delegate = self
        menu.autoenablesItems = false
        statusItem.menu = menu
        statusItem.button?.imagePosition = .imageLeading
        track()
    }

    /// Takes the icon out of the menu bar.
    func remove() { NSStatusBar.system.removeStatusItem(statusItem) }

    /// Follows the model: every change of the tasks updates the icon and, while the menu is open, the menu.
    private func track() {
        withObservationTracking {
            _ = model.mergingRows
            apply(model.tasks)
        } onChange: { [weak self] in
            DispatchQueue.main.async { MainActor.assumeIsolated { self?.track() } }
        }
    }

    private func apply(_ tasks: ActiveTasks) {
        updateIcon(tasks.icon)
        if isOpen { updateOpenMenu(tasks) }
    }

    // MARK: The icon

    private func updateIcon(_ icon: MenuBarIcon) {
        guard let button = statusItem.button else { return }
        let image = NSImage(named: "menubar")
        image?.isTemplate = true
        button.image = image
        button.title = icon.badge.map { " \($0)" } ?? ""
        button.alphaValue = icon == .faded ? 0.45 : 1
        let label =
            switch icon {
            case .quiet, .faded: String(localized: "Yak Quick")
            case .failed: String(localized: "Yak Quick, a task could not start")
            case .count(let number): String(localized: "Yak Quick, \(number) need you")
            }
        button.setAccessibilityLabel(label)
    }

    // MARK: The menu

    func menuWillOpen(_ menu: NSMenu) {
        isOpen = true
        model.setMenuOpen(true)
        rebuild(model.tasks)
    }

    func menuDidClose(_ menu: NSMenu) {
        isOpen = false
        hoveredID = nil
        model.setMenuOpen(false)
        // Nothing is built while the menu is closed; it is made fresh at the next opening.
    }

    private func updateOpenMenu(_ tasks: ActiveTasks) {
        let entries = tasks.entries()
        let next = entries.map(\.id)
        if MenuLayout.shouldRebuild(shown: shown, next: next, hovered: hoveredID) {
            rebuild(tasks)
            return
        }
        // The rows that stay change their text where they are.
        for entry in entries {
            switch entry {
            case .row(let row):
                rowViews[row.id]?.update(
                    .init(row: row, merging: model.mergingRows), isActionable: isActionable(row))
            case .header(let id, let title, let count): headerViews[id]?.update(title: title, count: count)
            case .problem(let problem):
                rowViews[entry.id]?.update(.init(problem: problem), isActionable: problem.actionTitle != nil)
            default: break
            }
        }
    }

    private func rebuild(_ tasks: ActiveTasks) {
        menu.removeAllItems()
        rowViews = [:]
        headerViews = [:]
        let entries = tasks.entries()
        shown = entries.map(\.id)
        for entry in entries {
            switch entry {
            case .quiet:
                menu.addItem(viewItem(MenuQuietView(hotkey: actions.hotkeyLabel())))
                menu.addItem(.separator())
            case .header(let id, let title, let count):
                let view = MenuHeaderView(title: title, count: count)
                headerViews[id] = view
                menu.addItem(viewItem(view, isEnabled: false))
            case .row(let row):
                let view = MenuRowView(
                    content: .init(row: row, merging: model.mergingRows), isActionable: isActionable(row))
                view.onClick = { [actions] in actions.open(row) }
                view.onMerge = { [weak self] in self?.merge(row) }
                register(view, id: row.id)
                menu.addItem(viewItem(view))
            case .showAll(_, let installation, let letter):
                let item = NSMenuItem(
                    title: letter.map { String(localized: "Show all in Yak (\($0))") }
                        ?? String(localized: "Show all in Yak"), action: #selector(showAll(_:)), keyEquivalent: "")
                item.target = self
                item.representedObject = installation
                menu.addItem(item)
            case .problem(let problem):
                let view = MenuRowView(content: .init(problem: problem), isActionable: problem.actionTitle != nil)
                view.onClick = { [actions] in actions.solve(problem) }
                register(view, id: entry.id)
                menu.addItem(viewItem(view))
            case .separator:
                menu.addItem(.separator())
            }
        }
        if entries.first != .quiet { menu.addItem(.separator()) }
        addFixedItems()
    }

    private func merge(_ row: ActiveTaskRow) {
        Task { @MainActor in
            guard await actions.merge(row) == .openThread else { return }
            menu.cancelTracking()
            actions.open(row)
        }
    }

    private func isActionable(_ row: ActiveTaskRow) -> Bool {
        row.opening != nil && row.mergeState(merging: model.mergingRows) != .merging
    }

    private func register(_ view: MenuRowView, id: String) {
        rowViews[id] = view
        view.onHover = { [weak self] isHovered in
            guard let self else { return }
            if isHovered {
                hoveredID = id
            } else if hoveredID == id {
                hoveredID = nil
                // A change that waited for the pointer to leave a row is shown now.
                if isOpen { updateOpenMenu(model.tasks) }
            }
        }
    }

    private func viewItem(_ view: NSView, isEnabled: Bool = true) -> NSMenuItem {
        let item = NSMenuItem()
        item.view = view
        item.isEnabled = isEnabled
        return item
    }

    private func addFixedItems() {
        let newTask = NSMenuItem(title: String(localized: "New task"), action: #selector(newTask), keyEquivalent: "")
        if actions.isDefaultHotkey() {
            newTask.keyEquivalent = "y"
            newTask.keyEquivalentModifierMask = [.option, .command]
        }
        newTask.target = self
        menu.addItem(newTask)
        let open = NSMenuItem(title: String(localized: "Open Yak"), action: #selector(openYak), keyEquivalent: "")
        open.target = self
        menu.addItem(open)
        let settings = NSMenuItem(
            title: String(localized: "Settings"), action: #selector(openSettings), keyEquivalent: ",")
        settings.target = self
        settings.isEnabled = actions.openSettings != nil
        menu.addItem(settings)
        let quit = NSMenuItem(title: String(localized: "Quit Yak"), action: #selector(quit), keyEquivalent: "q")
        quit.target = self
        menu.addItem(quit)
    }

    @objc private func newTask() { actions.newTask() }
    @objc private func openYak() { actions.openYak() }
    @objc private func openSettings() { actions.openSettings?() }
    @objc private func quit() { NSApplication.shared.terminate(nil) }

    @objc private func showAll(_ sender: NSMenuItem) {
        if let installation = sender.representedObject as? UUID { actions.showAll(installation) }
    }
}
