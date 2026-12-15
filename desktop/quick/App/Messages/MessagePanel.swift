import AppKit
import Observation
import QuickCore
import SwiftUI

/// The window of the messages: at the top right below the menu bar, over every app and space, and never the key
/// window, so the app the person works in keeps the keyboard. It is on screen only while there is a message.
@MainActor
final class MessagePanel {
    private let messages: TaskMessages
    private let panel: NSPanel
    private let host: MessageHostingView<MessageHost>
    /// Measures the height of the cards; its root changes, the view stays.
    private let measuring = NSHostingView(rootView: MessageStackView(messages: []))
    private var announced: [String: String] = [:]

    init(messages: TaskMessages, perform: @escaping (TaskMessageAction) -> Void) {
        self.messages = messages
        host = MessageHostingView(rootView: MessageHost(model: messages, perform: perform))
        host.sizingOptions = []
        panel = MessageNSPanel(
            contentRect: .zero, styleMask: [.borderless, .nonactivatingPanel], backing: .buffered, defer: true)
        panel.contentView = host
        panel.isOpaque = false
        panel.backgroundColor = .clear
        panel.hasShadow = false
        panel.level = .statusBar
        panel.hidesOnDeactivate = false
        panel.isFloatingPanel = true
        panel.collectionBehavior = [.canJoinAllSpaces, .fullScreenAuxiliary, .stationary, .ignoresCycle]
        panel.isReleasedWhenClosed = false
        track()
    }

    /// Follows the messages: every change of them shows, resizes or hides the window.
    private func track() {
        withObservationTracking {
            update(messages.messages)
        } onChange: { [weak self] in
            DispatchQueue.main.async { MainActor.assumeIsolated { self?.track() } }
        }
    }

    private func update(_ list: [TaskMessage]) {
        announce(list)
        guard !list.isEmpty else {
            panel.orderOut(nil)
            return
        }
        measuring.rootView = MessageStackView(messages: list)
        let height = measuring.fittingSize.height
        let size = CGSize(width: MessageStackView.cardWidth + 2 * MessageStackView.shadowMargin, height: height)
        guard let visible = Self.screenWithPointer()?.visibleFrame else { return }
        // The cards sit under the menu bar; their shadow margin is outside the card edges.
        let margin = MessageStackView.shadowMargin
        let origin = CGPoint(x: visible.maxX - size.width + margin - 12, y: visible.maxY - size.height + margin - 8)
        panel.setFrame(CGRect(origin: origin, size: size), display: true)
        panel.orderFrontRegardless()
    }

    /// VoiceOver says each message once, when it first shows or its words change.
    private func announce(_ list: [TaskMessage]) {
        announced = announced.filter { entry in list.contains { $0.id == entry.key } }
        for message in list {
            let text = [message.title, message.detail].filter { !$0.isEmpty }.joined(separator: ". ")
            // A change of the detail alone, such as the percent of an upload, is not said again.
            guard announced[message.id] != message.announcementKey else { continue }
            announced[message.id] = message.announcementKey
            NSAccessibility.post(
                element: NSApp as Any, notification: .announcementRequested,
                userInfo: [.announcement: text, .priority: NSAccessibilityPriorityLevel.high.rawValue])
        }
    }

    private static func screenWithPointer() -> NSScreen? {
        let pointer = NSEvent.mouseLocation
        return NSScreen.screens.first { $0.frame.contains(pointer) } ?? NSScreen.main
    }
}

private final class MessageNSPanel: NSPanel {
    override var canBecomeKey: Bool { false }
    override var canBecomeMain: Bool { false }
}

/// Reads the messages, so the cards follow them.
private struct MessageHost: View {
    let model: TaskMessages
    let perform: (TaskMessageAction) -> Void

    var body: some View {
        MessageStackView(
            messages: model.messages, perform: perform,
            hover: { model.setHovering($0, isHovering: $1) })
    }
}

/// The cards take the pointer; their shadow margin does not.
private final class MessageHostingView<Root: View>: NSHostingView<Root> {
    override func hitTest(_ point: NSPoint) -> NSView? {
        let inside = bounds.insetBy(dx: MessageStackView.shadowMargin, dy: MessageStackView.shadowMargin)
        return inside.contains(convert(point, from: superview)) ? super.hitTest(point) : nil
    }
}
