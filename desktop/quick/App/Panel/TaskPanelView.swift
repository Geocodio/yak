import AppKit
import QuickCore
import SwiftUI
import YakKit

/// What the window of the hotkey shows, drawn from a `PanelSource`: the text, the lists, the notice and the buttons.
struct TaskPanelView: View {
    let source: any PanelSource
    let ui: PanelUIState
    let files: PanelFiles
    @FocusState private var controlFocus: PanelFocus?

    private var availableFocus: Set<PanelFocus> {
        var available: Set<PanelFocus> = [.text, .attach, .start]
        if let notice, notice.isProblem, notice.action != nil { available.insert(.notice) }
        if source.options != nil {
            available.formUnion([.mode, .repository, .branch, .model])
        } else if notice?.action == .tryAgain {
            available.insert(.mode)
        }
        return available
    }

    /// The one line of the window: what the task says, else what the files say.
    private var notice: PanelNotice? { source.notice ?? files.notice }

    private var isSleeping: Bool {
        switch source.notice {
        case .notAnswering?, .noListsNotAnswering?: true
        default: false
        }
    }

    var body: some View {
        VStack(spacing: 0) {
            topRow
            FileStrip(files: files, ui: ui)
            list
            if let notice {
                NoticeLine(notice: notice, focus: $controlFocus, ui: ui)
            }
            toolbar
        }
        .frame(width: PanelCardView.cardWidth)
        .fixedSize(horizontal: false, vertical: true)
        .onGeometryChange(for: CGFloat.self) {
            $0.size.height
        } action: {
            ui.onHeight($0)
        }
        .frame(maxHeight: .infinity, alignment: .top)
        .onChange(of: availableFocus, initial: true) { _, available in ui.availableFocus = available }
        .onChange(of: ui.focus) { _, new in
            guard new == .text else {
                controlFocus = new
                return
            }
            // Clearing the SwiftUI focus also clears the window's first responder, so the text view claims it again.
            controlFocus = nil
            DispatchQueue.main.async { ui.claimKeyboardForText() }
        }
        .onChange(of: controlFocus) { _, new in if let new { ui.focus = new } }
    }

    private var topRow: some View {
        HStack(alignment: .top, spacing: 12) {
            Image(isSleeping ? "sleeping" : "walker")
                .resizable()
                .frame(width: 46, height: 46)
                .frame(width: 32, height: 34, alignment: .topLeading)
                .offset(x: -8, y: -6)
                .accessibilityHidden(true)
            MentionTextView(
                text: Binding(get: { source.text }, set: { source.text = $0 }), ui: ui,
                placeholder: String(localized: "Point Yak at a problem. Type @ for a repository."),
                isEditable: !source.isLocked, canMention: source.options != nil
            )
            .padding(.top, 3)
            InstallationMenu(source: source)
        }
        .padding(EdgeInsets(top: 17, leading: 18, bottom: 12, trailing: 14))
    }

    @ViewBuilder private var list: some View {
        switch ui.openList {
        case .mention?, .repositories?:
            RepositoryPicker(source: source, ui: ui, retry: { ui.onNoticeAction(.tryAgain) })
        case .work?: ExistingWorkPicker(source: source, ui: ui)
        case .accountAndModel?: AccountModelPicker(source: source, ui: ui)
        case nil: EmptyView()
        }
    }

    // MARK: The buttons

    private var toolbar: some View {
        HStack(spacing: 6) {
            controls
            Spacer(minLength: 0)
            Button {
                ui.onAttach()
                ui.focusText()
            } label: {
                Image(systemName: "paperclip").font(.system(size: 17))
            }
            .buttonStyle(.plain)
            .foregroundStyle(Color(nsColor: Theme.quickMuted))
            .frame(width: 32, height: 32)
            .fixedSize()
            .panelFocus(.attach, in: $controlFocus, ui: ui, action: ui.onAttach)
            .accessibilityLabel(Text("Attach a file"))
            startButton
        }
        .padding(EdgeInsets(top: 10, leading: 14, bottom: 12, trailing: 12))
        .overlay(alignment: .top) { Rectangle().fill(Color(nsColor: Theme.quickHairline)).frame(height: 1) }
        .disabled(source.isLocked)
    }

    @ViewBuilder private var controls: some View {
        if let options = source.options {
            modeButton
            repositoryButton
            branchButton
            modelButton(options)
        } else if notice?.action == .tryAgain {
            modeButton
        } else {
            ForEach([92.0, 150, 132, 146], id: \.self) { width in
                RoundedRectangle(cornerRadius: 8).fill(Color(nsColor: Theme.quickSkeleton)).frame(
                    width: width, height: 30)
            }
            .accessibilityHidden(true)
        }
    }

    private var modeButton: some View {
        let isResearch = source.form.mode == .research
        return Button {
            toggleMode()
            ui.focusText()
        } label: {
            chipLabel(
                icon: isResearch ? "magnifyingglass" : "wrench", title: isResearch ? Text("Research") : Text("Change"),
                hasChevron: false)
        }
        .buttonStyle(PanelChipStyle())
        .panelFocus(.mode, in: $controlFocus, ui: ui, action: toggleMode)
        .accessibilityLabel(Text("Mode"))
        .accessibilityValue(isResearch ? Text("Research") : Text("Change"))
    }

    private func toggleMode() {
        var form = source.form
        form.mode = form.mode == .research ? .fix : .research
        source.form = form
    }

    private var repositoryButton: some View {
        let slug = source.form.repo
        return Button {
            ui.toggle(.repositories)
        } label: {
            HStack(spacing: 6) {
                if let slug {
                    RepositoryAvatar(letter: String(slug.prefix(1)).uppercased(), size: 16, fontSize: 9)
                    let name = slug.split(separator: "/").last.map(String.init) ?? slug
                    cappedTitle(name, cap: 150)
                } else {
                    Text("Pick a repository")
                }
                chevron
            }
        }
        .buttonStyle(PanelChipStyle())
        .panelFocus(.repository, in: $controlFocus, ui: ui, action: { ui.toggle(.repositories, from: .repository) })
        .accessibilityLabel(Text("Repository"))
        .accessibilityValue(slug.map { Text(verbatim: $0) } ?? Text("None"))
    }

    private var branchButton: some View {
        let work = source.form.work
        return Button {
            toggleWork()
        } label: {
            HStack(spacing: 6) {
                if work?.pullRequest == nil {
                    Image(systemName: "arrow.triangle.branch")
                        .font(.system(size: 14)).foregroundStyle(Color(nsColor: Theme.quickAccentInk))
                } else {
                    PullRequestGlyph()
                        .stroke(
                            Color(nsColor: Theme.quickAccentInk),
                            style: StrokeStyle(lineWidth: 1.7, lineCap: .round, lineJoin: .round)
                        )
                        .frame(width: 14, height: 14)
                }
                if let work {
                    cappedTitle(
                        work.pullRequest.map { "#\($0) \(work.title ?? work.branch)" } ?? work.branch, cap: 250)
                } else {
                    Text("New branch")
                }
                chevron
            }
        }
        .buttonStyle(PanelChipStyle())
        .panelFocus(.branch, in: $controlFocus, ui: ui, action: { toggleWork(from: .branch) })
        .accessibilityLabel(Text("Branch to work on"))
        .accessibilityValue(work.map { Text(verbatim: $0.branch) } ?? Text("New branch"))
    }

    /// The list of work needs a repository to ask about.
    private func toggleWork(from control: PanelFocus? = nil) {
        guard source.form.repo != nil else { return }
        ui.toggle(.work, from: control)
    }

    private func modelButton(_ options: NewThreadOptions) -> some View {
        let form = source.form
        let model = ModelChoices.label(for: form.model, in: options.models)
        let account = options.picker.accounts.first { $0.id == form.accountID }?.name
        let title = [model, account].compactMap { $0 }.joined(separator: ", ")
        return Button {
            ui.toggle(.accountAndModel)
        } label: {
            HStack(spacing: 6) {
                Image(systemName: "sparkle").font(.system(size: 14)).foregroundStyle(
                    Color(nsColor: Theme.quickAccentInk))
                if title.isEmpty { Text("Model") } else { cappedTitle(title, cap: 200) }
                chevron
            }
        }
        .buttonStyle(PanelChipStyle())
        .panelFocus(.model, in: $controlFocus, ui: ui, action: { ui.toggle(.accountAndModel, from: .model) })
        .accessibilityLabel(Text("Account and model"))
        .accessibilityValue(Text(verbatim: title))
    }

    private func chipLabel(icon: String, title: Text, hasChevron: Bool) -> some View {
        HStack(spacing: 6) {
            Image(systemName: icon).font(.system(size: 14)).foregroundStyle(Color(nsColor: Theme.quickAccentInk))
            title.lineLimit(1).fixedSize()
            if hasChevron { chevron }
        }
    }

    /// A name as wide as its text up to `cap`; when the toolbar is short of room it shrinks and ends in an ellipsis.
    private func cappedTitle(_ text: String, cap: CGFloat) -> some View {
        let width = min(Self.width(of: text), cap)
        return Text(verbatim: text)
            .lineLimit(1)
            .truncationMode(.tail)
            .frame(minWidth: 0, idealWidth: width, maxWidth: width, alignment: .leading)
    }

    /// The width a chip's text needs at its size, so the chip is as wide as its name up to a limit.
    private static func width(of text: String) -> CGFloat {
        ceil(
            NSAttributedString(string: text, attributes: [.font: NSFont.systemFont(ofSize: 13, weight: .medium)]).size()
                .width)
    }

    private var chevron: some View {
        Image(systemName: "chevron.down")
            .font(.system(size: 11, weight: .semibold))
            .foregroundStyle(Color(nsColor: Theme.quickMuted))
    }

    private var startButton: some View {
        let isReady = source.canStart && !source.text.allSatisfy(\.isWhitespace) && !files.hasProblem
        return Button {
            ui.onStart()
            ui.focusText()
        } label: {
            HStack(spacing: 8) {
                source.startLabel == .startLater ? Text("Start later") : Text("Start")
                Text(verbatim: "\u{2318} \u{21A9}")
            }
            .font(.system(size: 13.5, weight: .semibold))
            .foregroundStyle(isReady ? Theme.accentInk : Color(nsColor: Theme.quickMuted))
            .padding(.horizontal, 13)
            .frame(height: 34)
            .background(
                RoundedRectangle(cornerRadius: 9)
                    .fill(isReady ? Theme.accent : Theme.disabledFill))
        }
        .buttonStyle(.plain)
        .fixedSize()
        .layoutPriority(1)
        .panelFocus(.start, in: $controlFocus, ui: ui, action: ui.onStart)
        .keyboardShortcut(.return, modifiers: .command)
        .accessibilityLabel(source.startLabel == .startLater ? Text("Start later") : Text("Start"))
        .accessibilityHint(Text("Command Return"))
    }
}

/// A rounded button of the window: white on the card, a hairline around it.
struct PanelChipStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.system(size: 13, weight: .medium))
            .foregroundStyle(Color(nsColor: Theme.quickText))
            .padding(.horizontal, 9)
            .frame(height: 30)
            .background(RoundedRectangle(cornerRadius: 8).fill(Color(nsColor: Theme.quickChipFill)))
            .overlay(
                RoundedRectangle(cornerRadius: 8).strokeBorder(Color(nsColor: Theme.quickChipBorder), lineWidth: 1)
            )
            .opacity(configuration.isPressed ? 0.7 : 1)
            .contentShape(RoundedRectangle(cornerRadius: 8))
    }
}

extension View {
    /// Lets Tab reach the control whatever the system's keyboard navigation setting is: the window walks
    /// `PanelFocus` itself, and Space or Return presses the focused control.
    func panelFocus(
        _ field: PanelFocus, in focus: FocusState<PanelFocus?>.Binding, ui: PanelUIState, action: @escaping () -> Void
    ) -> some View {
        focusable()
            .focused(focus, equals: field)
            .onKeyPress(keys: [.tab]) { press in
                ui.moveFocus(backwards: press.modifiers.contains(.shift))
                return .handled
            }
            .onKeyPress(keys: [.space, .return]) { press in
                guard press.modifiers.isEmpty else { return .ignored }
                action()
                return .handled
            }
    }
}
