import AppKit
import QuickCore
import SwiftUI

/// The text of the task. It grows to eight lines, then scrolls; paste is plain text; keys that belong to marked text go
/// to the input method and nowhere else; `@` opens the list of repositories through `PanelUIState`.
struct MentionTextView: NSViewRepresentable {
    static let lineHeight: CGFloat = 28
    static let maxLines = 8
    /// The height of one line, the least the field takes.
    static let minHeight: CGFloat = 53

    @Binding var text: String
    let ui: PanelUIState
    let placeholder: String
    let isEditable: Bool
    let canMention: Bool

    func makeCoordinator() -> Coordinator { Coordinator(self) }

    func makeNSView(context: Context) -> NSScrollView {
        let scroll = NSScrollView()
        scroll.drawsBackground = false
        scroll.hasVerticalScroller = true
        scroll.autohidesScrollers = true
        scroll.scrollerStyle = .overlay
        scroll.borderType = .noBorder
        let textView = ListKeyTextView()
        textView.coordinator = context.coordinator
        textView.placeholder = placeholder
        textView.delegate = context.coordinator
        textView.drawsBackground = false
        textView.isRichText = false
        textView.importsGraphics = false
        textView.allowsUndo = true
        textView.font = .systemFont(ofSize: 20)
        textView.textColor = Theme.quickText
        textView.insertionPointColor = Theme.quickCaret
        textView.textContainerInset = .zero
        textView.textContainer?.lineFragmentPadding = 0
        textView.isAutomaticQuoteSubstitutionEnabled = false
        textView.isAutomaticDashSubstitutionEnabled = false
        textView.isAutomaticTextReplacementEnabled = false
        textView.isAutomaticSpellingCorrectionEnabled = false
        textView.isVerticallyResizable = true
        textView.isHorizontallyResizable = false
        textView.autoresizingMask = [.width]
        textView.textContainer?.widthTracksTextView = true
        let style = NSMutableParagraphStyle()
        style.minimumLineHeight = Self.lineHeight
        style.maximumLineHeight = Self.lineHeight
        textView.defaultParagraphStyle = style
        textView.typingAttributes = Self.attributes
        textView.setAccessibilityLabel(String(localized: "Task"))
        textView.string = text
        textView.textStorage?.setAttributes(
            Self.attributes, range: NSRange(location: 0, length: textView.string.utf16.count))
        scroll.documentView = textView
        ui.textView = textView
        return scroll
    }

    static var attributes: [NSAttributedString.Key: Any] {
        let style = NSMutableParagraphStyle()
        style.minimumLineHeight = lineHeight
        style.maximumLineHeight = lineHeight
        return [
            .font: NSFont.systemFont(ofSize: 20), .foregroundColor: Theme.quickText, .paragraphStyle: style,
            .baselineOffset: 2,
        ]
    }

    func updateNSView(_ scroll: NSScrollView, context: Context) {
        context.coordinator.parent = self
        context.coordinator.isUpdating = true
        defer { context.coordinator.isUpdating = false }
        guard let textView = scroll.documentView as? ListKeyTextView else { return }
        textView.isEditable = isEditable
        // An input method that is composing owns the text until it commits.
        guard !textView.hasMarkedText() else { return }
        if textView.string != text {
            textView.string = text
            textView.textStorage?.setAttributes(
                Self.attributes, range: NSRange(location: 0, length: textView.string.utf16.count))
            textView.setSelectedRange(NSRange(location: textView.string.utf16.count, length: 0))
        }
        if let offset = ui.pendingCaretOffset {
            ui.pendingCaretOffset = nil
            textView.setSelectedRange(NSRange(location: min(offset, textView.string.utf16.count), length: 0))
        }
    }

    func sizeThatFits(_ proposal: ProposedViewSize, nsView scroll: NSScrollView, context: Context) -> CGSize? {
        guard let textView = scroll.documentView as? NSTextView, let container = textView.textContainer,
            let layout = textView.layoutManager
        else { return nil }
        let width = proposal.width ?? 400
        container.containerSize = NSSize(width: width, height: .greatestFiniteMagnitude)
        layout.ensureLayout(for: container)
        let lines = max(1, Int((layout.usedRect(for: container).height / Self.lineHeight).rounded()))
        let height = max(Self.minHeight, CGFloat(min(lines, Self.maxLines)) * Self.lineHeight)
        return CGSize(width: width, height: height)
    }

    @MainActor
    final class Coordinator: NSObject, NSTextViewDelegate {
        var parent: MentionTextView
        /// True while SwiftUI sets the text from the model: no list opens for a text that was not typed.
        var isUpdating = false

        init(_ parent: MentionTextView) { self.parent = parent }

        func textDidChange(_ notification: Notification) {
            guard let textView = notification.object as? NSTextView else { return }
            // Text that an input method is still composing is not part of the task until it commits.
            if !textView.hasMarkedText(), parent.text != textView.string { parent.text = textView.string }
            parent.ui.textEdited()
            updateMention(textView)
        }

        func textViewDidChangeSelection(_ notification: Notification) {
            guard let textView = notification.object as? NSTextView else { return }
            parent.ui.caretOffset = textView.selectedRange().location
            updateMention(textView)
        }

        func updateMention(_ textView: NSTextView) {
            guard !isUpdating else { return }
            guard parent.canMention, !textView.hasMarkedText() else {
                parent.ui.updateMention(nil)
                return
            }
            let text = textView.string
            let selection = textView.selectedRange()
            guard selection.length == 0, let caret = Range(NSRange(location: selection.location, length: 0), in: text)
            else {
                parent.ui.updateMention(nil)
                return
            }
            parent.ui.updateMention(RepositoryMention.find(in: text, caret: caret.lowerBound))
        }
    }
}

/// The text view of the window. It asks the window what its keys do while a list is open.
final class ListKeyTextView: NSTextView {
    weak var coordinator: MentionTextView.Coordinator?
    var placeholder = ""

    private var ui: PanelUIState? { coordinator?.parent.ui }

    override func keyDown(with event: NSEvent) {
        // The input method gets every key while it composes: Return commits, arrows choose a candidate.
        if hasMarkedText() {
            super.keyDown(with: event)
            return
        }
        let modifiers = event.modifierFlags.intersection([.shift, .control, .option, .command])
        if event.keyCode == 36 || event.keyCode == 76, modifiers == .command {
            ui?.onStart()
            return
        }
        if let ui, ui.isListOpen, modifiers.isEmpty {
            switch event.keyCode {
            case 125 where ui.hasRows:
                ui.move(by: 1)
                return
            case 126 where ui.hasRows:
                ui.move(by: -1)
                return
            case 36, 76, 48:
                if ui.pickActive() { return }
            default: break
            }
        }
        if event.keyCode == 48, modifiers.isEmpty || modifiers == .shift {
            ui?.moveFocus(backwards: modifiers == .shift)
            return
        }
        super.keyDown(with: event)
    }

    override func becomeFirstResponder() -> Bool {
        let accepted = super.becomeFirstResponder()
        if accepted { ui?.focus = .text }
        return accepted
    }

    override func insertText(_ insertString: Any, replacementRange: NSRange) {
        super.insertText(insertString, replacementRange: replacementRange)
        ui?.onFirstKey()
    }

    /// Files and images on the pasteboard are added to the task; otherwise the text of it goes in as plain text.
    override func paste(_ sender: Any?) {
        if ui?.addContent(of: .general, allowingPromises: false) == true { return }
        pasteAsPlainText(sender)
    }

    // A drop of files or an image is the task's, not text: the path of a file never lands in the text.
    override func draggingEntered(_ sender: any NSDraggingInfo) -> NSDragOperation {
        PasteboardContent.holdsFilesOrImage(sender.draggingPasteboard) ? .copy : super.draggingEntered(sender)
    }

    override func draggingUpdated(_ sender: any NSDraggingInfo) -> NSDragOperation {
        PasteboardContent.holdsFilesOrImage(sender.draggingPasteboard) ? .copy : super.draggingUpdated(sender)
    }

    override func performDragOperation(_ sender: any NSDraggingInfo) -> Bool {
        if ui?.addContent(of: sender.draggingPasteboard) == true { return true }
        return super.performDragOperation(sender)
    }

    override func draw(_ dirtyRect: NSRect) {
        super.draw(dirtyRect)
        guard string.isEmpty, !hasMarkedText() else { return }
        var attributes = MentionTextView.attributes
        attributes[.foregroundColor] = Theme.quickMuted
        NSAttributedString(string: placeholder, attributes: attributes).draw(at: .zero)
    }
}
