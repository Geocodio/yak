import AppKit
import Observation

/// The state of the window that is not the task: which list is open, which row is on, which control has the focus,
/// and the hooks the window sets for what the views cannot do themselves.
@MainActor @Observable
public final class PanelUIState {
    public enum ListKind: Equatable {
        /// The `@` in the text: the list follows the text.
        case mention(RepositoryMention.Mention)
        case repositories
        /// The pull requests and branches of the repository, behind the branch button.
        case work
        case accountAndModel
    }

    public private(set) var openList: ListKind?
    /// The words typed into the filter of a list that has one.
    public var filter = ""
    public var activeIndex = 0
    /// The rows of the open list in order, and what picking one does. The open list sets both and `close` drops them.
    public var rowIDs: [String] = []
    @ObservationIgnored public var pick: ((String) -> Void)?
    /// Where the caret goes after the text changed from a pick.
    @ObservationIgnored public var pendingCaretOffset: Int?
    /// The caret of the text, as a UTF-16 offset, so a pick finds its mention again in the text of that moment.
    @ObservationIgnored public var caretOffset = 0
    public var expandedFamilies: Set<String> = []
    /// True while the window is on screen.
    @ObservationIgnored public var isVisible = false
    /// The control that has the keyboard, and the ones Tab may visit. SwiftUI buttons are not in the key view loop
    /// unless the system setting asks for it, so the window walks this order itself.
    public var focus: PanelFocus?
    public var availableFocus: Set<PanelFocus> = [.text, .attach, .start]

    /// A mention that Escape closed stays closed until the text changes.
    private var isMentionDismissed = false
    private var returnFocus: PanelFocus?

    @ObservationIgnored public weak var textView: NSTextView?
    @ObservationIgnored public var onStart: () -> Void = {}
    @ObservationIgnored public var onNoticeAction: (PanelAction) -> Void = { _ in }
    @ObservationIgnored public var onAttach: () -> Void = {}
    @ObservationIgnored public var onAddFiles: ([URL]) -> Void = { _ in }
    @ObservationIgnored public var onAddImage: (Data) -> Void = { _ in }
    @ObservationIgnored public var onAddPromises: ([NSFilePromiseReceiver]) -> Void = { _ in }
    /// Opens the thread with this id of the installation in the window, in the browser.
    @ObservationIgnored public var onOpenThread: (String) -> Void = { _ in }
    /// Shows a stored file in Quick Look.
    @ObservationIgnored public var onPreview: (PanelFile) -> Void = { _ in }
    @ObservationIgnored public var onFirstKey: () -> Void = {}
    @ObservationIgnored public var onHeight: (CGFloat) -> Void = { _ in }

    public init() {}

    public var isListOpen: Bool { openList != nil }
    public var hasRows: Bool { !rowIDs.isEmpty }

    /// Opens a list. The text view drives every list with the arrow keys and Return, so the keyboard goes to it; a list
    /// that a control opened gives the keyboard back to that control when it closes.
    public func open(_ list: ListKind, from control: PanelFocus? = nil) {
        if openList == list { return }
        openList = list
        filter = ""
        activeIndex = 0
        returnFocus = control
        focusText()
    }

    public func toggle(_ list: ListKind, from control: PanelFocus? = nil) {
        if openList == list { close() } else { open(list, from: control) }
    }

    /// Closes the list and gives the keyboard back to the text.
    public func close() {
        guard openList != nil else { return }
        if case .mention = openList { isMentionDismissed = true }
        let control = returnFocus
        dropList()
        if let control { focus = control } else { focusText() }
    }

    private func dropList() {
        openList = nil
        filter = ""
        rowIDs = []
        pick = nil
        returnFocus = nil
    }

    public func focusText() {
        focus = .text
        claimKeyboardForText()
    }

    /// Makes the text view the first responder of its window. While a list with a filter is open its filter keeps the
    /// keyboard; once the list closed the text takes it back from the filter at once, before the filter leaves the
    /// window and the keyboard would fall to the window itself.
    public func claimKeyboardForText() {
        guard focus == .text, openList != .repositories, openList != .work, let textView, let window = textView.window
        else { return }
        window.makeFirstResponder(textView)
    }

    /// Commits the text that an input method is still composing and returns the whole text, or nil when nothing was
    /// composing. When the input method took the composition away, it goes back where it was and the caret after it.
    /// The undo actions of the text view no longer match a text that had to be put back, so they are cleared: losing
    /// undo is better than an undo that doubles or cuts the text.
    @discardableResult
    public func commitComposition() -> String? {
        guard let textView, textView.hasMarkedText() else { return nil }
        // A copy: the string of a text view can be its live storage, which the commit changes.
        let composed = NSString(string: textView.string)
        let marked = textView.markedRange()
        textView.inputContext?.discardMarkedText()
        textView.unmarkText()
        guard textView.string != composed as String, let storage = textView.textStorage else {
            return composed as String
        }
        let left = storage.length - (composed.length - marked.length)
        if left >= 0 {
            storage.replaceCharacters(
                in: NSRange(location: marked.location, length: left), with: composed.substring(with: marked))
        }
        // The text is never lost, whatever the input method left behind.
        if textView.string != composed as String { textView.string = composed as String }
        textView.undoManager?.removeAllActions(withTarget: textView)
        textView.undoManager?.removeAllActions(withTarget: storage)
        textView.setSelectedRange(NSRange(location: NSMaxRange(marked), length: 0))
        return composed as String
    }

    /// Takes the files or the image of a paste or a drop; promised files only from a drop. False when the pasteboard holds only text.
    @discardableResult
    public func addContent(of pasteboard: NSPasteboard, allowingPromises: Bool = true) -> Bool {
        switch PasteboardContent.read(pasteboard, allowingPromises: allowingPromises) {
        case .files(let urls)?: onAddFiles(urls)
        case .promises(let receivers)?: onAddPromises(receivers)
        case .image(let data)?: onAddImage(data)
        case nil: return false
        }
        return true
    }

    /// The text was typed into: a mention that was closed may open again.
    public func textEdited() {
        isMentionDismissed = false
    }

    /// The mention the caret is in, set by the text view as the text or the caret changes.
    public func updateMention(_ mention: RepositoryMention.Mention?) {
        switch (mention, openList) {
        case (let mention?, .mention?), (let mention?, nil):
            if isMentionDismissed { return }
            let list = ListKind.mention(mention)
            if openList != list {
                if openList == nil { activeIndex = 0 }
                if case .mention(let old)? = openList, old.query != mention.query { activeIndex = 0 }
                openList = list
            }
        case (nil, .mention?): dropList()
        default: break
        }
    }

    public func move(by step: Int) {
        guard !rowIDs.isEmpty else { return }
        activeIndex = (min(activeIndex, rowIDs.count - 1) + step + rowIDs.count) % rowIDs.count
    }

    /// Picks the row that is on. False when the list has none, so the key keeps its other meaning.
    @discardableResult
    public func pickActive() -> Bool {
        guard !rowIDs.isEmpty, let pick else { return false }
        pick(rowIDs[min(activeIndex, rowIDs.count - 1)])
        return true
    }

    /// Escape: closes the open list. False when there is none, and the window closes instead.
    public func escape() -> Bool {
        guard isListOpen else { return false }
        close()
        return true
    }

    /// Tab and Shift-Tab: the keyboard goes to the next control in reading order.
    public func moveFocus(backwards: Bool) {
        let next = PanelFocus.next(after: focus ?? .text, available: availableFocus, backwards: backwards)
        focus = next
        if next == .text { focusText() }
    }

    public func reset() {
        dropList()
        isMentionDismissed = false
    }
}
